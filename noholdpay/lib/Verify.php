<?php
/**
 * Independent re-verification of a settle-class webhook before any money moves.
 *
 * An HMAC-authentic webhook is NOT sufficient on its own. fiat_amount is absent
 * from 8 of the 13 event payloads, including payment.overpaid - the one event
 * where the amount is guaranteed to differ from what we quoted. A check that
 * reads the amount off the webhook therefore has nothing to read on exactly the
 * events that need it most, and fails OPEN. So the settle path re-reads the
 * payment from the API and this class decides, from that reading alone, whether
 * the store may record the money.
 *
 * Every non-ok verdict fails CLOSED. There is deliberately no "if the re-check
 * fails, trust the webhook" fallback, because that fallback would restore the
 * exact hole this step exists to close.
 *
 * Pure by construction. The single HTTP call lives in the caller, which hands us
 * its normalised envelope, so every branch below is reachable from a table with
 * no network, no clock and no globals.
 *
 * The comparison is against the figure we QUOTED and the currency we quoted it
 * in, carried in the stored row - never against the order's live total. The live
 * total is mutable while the buyer is paying (a back-office edit rewrites it),
 * and comparing against it would classify a buyer who paid exactly what we asked
 * as a mismatch, recording nothing for funds already in the merchant's wallet.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayVerify
{
    /** Safe to settle. Caller answers 200 and records the money. */
    const OK = 'ok';

    /** The payment is not what we quoted. Caller answers 200, records nothing, writes a private Message. */
    const MISMATCH = 'mismatch';

    /**
     * Unresolved, not wrong. The only verdict that may answer non-2xx, and the
     * only one under which the caller must record NOTHING - not the delivery id,
     * not a note - so that the platform's redelivery is still able to settle.
     */
    const TRANSIENT = 'transient';

    /** Our own configuration is wrong. Never credit, but stop retrying. */
    const CONFIG = 'config';

    /** The configured key's mode no longer matches the mode this payment was created under. */
    const MODE_MISMATCH = 'mode_mismatch';

    /**
     * Reason strings are stored in a VARCHAR(64) column, and MySQL runs with
     * sql_mode '' on a default merchant host, so an over-length reason is
     * TRUNCATED silently rather than refused. Truncate here, deliberately, so
     * the stored value is one we chose rather than one MySQL cut for us.
     */
    const MAX_REASON = 64;

    /** Longest sanitised fragment interpolated into a reason. */
    const MAX_FRAGMENT = 16;

    /**
     * Cap for a platform status that is printed as PROSE rather than as a
     * diagnostic fragment.
     *
     * MAX_FRAGMENT is 16 and was sized for a fragment inside a Diagnostic
     * suffix, where a clipped tail is ugly but harmless. Once the status became
     * the sentence - "Payment status: expired." - that cap started mangling the
     * two longest real statuses: expired_underpaid is 17 bytes and rendered to
     * merchants as "expired_underpai", a status that does not exist, on the
     * arm that reports a payment which arrived short and then ran out of time.
     *
     * Sized off the longest status the platform defines (expired_underpaid,
     * 17) with room for one it adds later, and still bounded so a hostile or
     * corrupt value cannot run away into merchant-facing text.
     */
    const MAX_STATUS = 24;

    /**
     * The reason prefix that marks the IN-FLIGHT arm of transient.
     *
     * ONE definition, shared by the line that writes it and the explanation
     * that reads it back. Two copies would drift, and the drift is silent in
     * the expensive direction: the explanation would fall through to the
     * call-failed text, which opens by telling the merchant the payment was
     * confirmed.
     */
    const REASON_UNRESOLVED = 'unresolved:';

    /**
     * The reason prefix for "the platform answered, and the status is not
     * confirmed" - expired, cancelled, refunded, failed.
     *
     * Shared with the line that writes it for the same reason as the one above.
     * This arm classifies as MISMATCH alongside the field comparisons, and the
     * two need different sentences: nothing about the amount, the currency or
     * the order reference was even reached.
     */
    const REASON_STATUS = 'status:';

    /**
     * A settle-class WEBHOOK DELIVERY asked for this verdict.
     *
     * The delivery itself carried a confirmation, so "NoHoldPay reported this
     * payment confirmed" is a true premise here and nowhere else.
     */
    const ORIGIN_DELIVERY = 'delivery';

    /**
     * THIS STORE asked, unprompted: the button on the order page, or the
     * reconciler picking up an order that has waited too long.
     *
     * Nothing reported anything. Telling a merchant that NoHoldPay "reported
     * this payment confirmed" because they pressed a button is the same class
     * of false statement as the in-flight arm below, and it points the same
     * dangerous way: it reads as "the money is there, this is a technical
     * hiccup" over an order nobody has paid for.
     */
    const ORIGIN_ASKED = 'asked';

    /**
     * Platform statuses that mean "not resolved yet", not "wrong".
     *
     * These map to transient and not to mismatch: the same delivery, retried,
     * can legitimately succeed once the platform advances the payment. Calling
     * them a mismatch would record a permanent refusal against a payment that
     * was about to confirm.
     *
     * @var string[]
     */
    private static $inFlight = array('pending', 'awaiting_payment', 'payment_detected', 'confirming');

    /**
     * The in-flight statuses under which a transaction HAS already been seen.
     *
     * A strict subset of $inFlight, and it decides WORDING and nothing else.
     * verdict() never consults it: both halves are equally unresolved, both
     * classify as transient, and the same delivery retried can settle either
     * of them. Splitting the list for the classifier would change which
     * deliveries the platform retries, which is not what this list is for.
     *
     * @var string[]
     */
    private static $inFlightFundsSeen = array('payment_detected', 'confirming');

    /**
     * Decide whether a settle-class delivery may be credited.
     *
     * @param array  $apiResult normalised envelope from the API client:
     *                          ok (bool), status (int), code (string|null), data (array|null)
     * @param array  $row       stored noholdpay_payment row
     * @param string $keyMode   mode of the CURRENTLY configured API key, 'test' or 'live'
     *
     * @return array array('verdict' => <ok|mismatch|transient|config|mode_mismatch>, 'reason' => string)
     */
    public static function verdict(array $apiResult, array $row, $keyMode)
    {
        // Truthy rather than === true on purpose: any envelope that does not
        // positively assert success is routed to the failure classifier, which
        // can only return a non-ok verdict. Being lenient here can never credit.
        if (empty($apiResult['ok'])) {
            return self::classifyFailure($apiResult, $row, $keyMode);
        }

        $payment = isset($apiResult['data']) && is_array($apiResult['data']) ? $apiResult['data'] : array();
        if (!$payment) {
            // A 2xx carrying no payment object is a body-level failure, not a
            // statement about this payment. Retryable; see the non-4xx arm of
            // classifyFailure() for the full argument.
            return self::result(self::TRANSIENT, 'no_payment_body');
        }

        if (self::wireString($payment, 'id') === '') {
            return self::result(self::TRANSIENT, 'no_payment_id');
        }

        $status = self::wireString($payment, 'status');
        if ($status !== 'confirmed') {
            if (in_array($status, self::$inFlight, true)) {
                return self::result(self::TRANSIENT, self::REASON_UNRESOLVED . self::label($status));
            }

            return self::result(
                self::MISMATCH,
                $status === '' ? 'status_unknown' : 'status:' . self::label($status)
            );
        }

        // Byte-for-byte, as a STRING. An integer cast here would be catastrophic:
        // our references look like "ps-a1b2c3d4-42" and (int) "ps-a1b2c3d4-42" is
        // 0, so every comparison would collapse to 0 === 0 and bind a confirmed
        // payment to whichever order the webhook happened to name.
        $storedOrderId = self::rowString($row, 'order_id');
        $apiOrderId = self::wireString($payment, 'order_id');
        if ($storedOrderId === '') {
            // hash_equals('', '') is true, so an empty stored reference would
            // bind to an empty API reference and pass. Refuse it before the call.
            return self::result(self::MISMATCH, 'order_id_missing');
        }
        if (!hash_equals($storedOrderId, $apiOrderId)) {
            return self::result(self::MISMATCH, 'order_id_mismatch');
        }

        $quotedCurrency = self::rowString($row, 'quoted_currency');
        $apiCurrency = self::wireString($payment, 'fiat_currency');
        if ($quotedCurrency === '') {
            return self::result(self::MISMATCH, 'currency_missing');
        }
        if (strcasecmp($quotedCurrency, $apiCurrency) !== 0) {
            return self::result(
                self::MISMATCH,
                'currency_mismatch:quoted=' . self::label($quotedCurrency, 8)
                    . ',api=' . self::label($apiCurrency, 8)
            );
        }

        $quotedAmount = self::rowString($row, 'quoted_amount');
        $apiAmount = self::wireString($payment, 'fiat_amount');

        // >= 0, never === 0. Equality would reject a legitimate overpayment,
        // refusing to record money the merchant has already received.
        $comparison = NoHoldPayMoney::cmp($apiAmount, $quotedAmount);
        if ($comparison === null) {
            // null is Money's malformed-operand signal. It means MISMATCH, and
            // it must never be compared loosely: null == 0 is true in PHP, so a
            // == here would read "unparseable" as "exactly equal".
            return self::result(self::MISMATCH, 'amount_unreadable');
        }
        if ($comparison < 0) {
            return self::result(
                self::MISMATCH,
                'amount_short:quoted=' . self::label($quotedAmount) . ',api=' . self::label($apiAmount)
            );
        }

        return self::result(self::OK, 'confirmed');
    }

    /**
     * Classify an API call that did not succeed.
     *
     * The question this answers is never whose fault the failure is, it is only
     * whether this same delivery could succeed if it were retried. That is what
     * separates transient (retry) from config and mode_mismatch (stop).
     *
     * @param array  $apiResult
     * @param array  $row
     * @param string $keyMode
     *
     * @return array
     */
    public static function classifyFailure(array $apiResult, array $row, $keyMode)
    {
        $code = isset($apiResult['code']) && is_string($apiResult['code']) ? $apiResult['code'] : '';
        $status = isset($apiResult['status']) ? (int) $apiResult['status'] : 0;

        // Checked before the status arms. Every one of these is decided by the
        // client before anything goes on the wire, so it carries status 0 - and
        // the status arm below reads status 0 as a transport error, which is
        // wrong for all of them: the identical call fails identically on every
        // retry. Left to fall through, a key carrying a control byte
        // (INVALID_API_KEY) or an empty payment id (INVALID_PAYMENT_ID), both of
        // which the settle path can produce, would answer 503 and be retried for
        // 35 hours, recording nothing and alerting nobody, because a transient
        // verdict deliberately writes no row.
        //
        // The list comes from the client rather than being restated here. That
        // is the whole reason the client exposes it as data, and this ladder was
        // the one caller it was exposed for: a code added there must not be able
        // to start silently being retried here.
        if ($code !== '' && in_array($code, NoHoldPayApi::clientRefusalCodes(), true)) {
            return self::result(self::CONFIG, strtolower($code));
        }

        if ($status === 0) {
            return self::result(self::TRANSIENT, 'transport_error');
        }
        if ($status === 429 || $status >= 500) {
            return self::result(self::TRANSIENT, 'http:' . $status);
        }

        // Swapping a test key for a live one while test payments are still open
        // 404s every one of them. Reported as its own verdict because a generic
        // "configuration error" sends the merchant to debug the API URL, the
        // secret and the endpoint before they think of the key they just changed.
        if ($status === 404) {
            $rowMode = self::mode(isset($row['key_mode']) ? $row['key_mode'] : null);
            $currentMode = self::mode($keyMode);
            if ($rowMode !== '' && $currentMode !== '' && $rowMode !== $currentMode) {
                return self::result(
                    self::MODE_MISMATCH,
                    'not_found:row=' . self::label($rowMode, 8) . ',key=' . self::label($currentMode, 8)
                );
            }
        }

        if ($status >= 400 && $status < 500) {
            return self::result(self::CONFIG, 'http:' . $status);
        }

        // Everything left is a 2xx or 3xx the client could not turn into an
        // envelope: an unparseable body, an unfollowed redirect, a captive proxy
        // page. The status says the request itself was answered, so nothing here
        // proves the failure is permanent, and treating it as transient records
        // nothing and lets the redelivery try again. Config would instead stop
        // the ladder on a payment that may well be confirmed.
        return self::result(self::TRANSIENT, 'http:' . $status);
    }

    /**
     * Only transient may answer non-2xx. Everything else is answered 200.
     *
     * Exposed so callers ask this question instead of writing their own
     * comparison, which is how a fifth verdict added later would silently start
     * being retried.
     *
     * @param string $verdict
     *
     * @return bool
     */
    public static function isRetryable($verdict)
    {
        return $verdict === self::TRANSIENT;
    }

    /**
     * The platform statuses that mean "not resolved yet".
     *
     * Exposed so a caller asks the real list instead of restating it. A status
     * added to the list is then covered everywhere it is asked about, rather
     * than in the places somebody remembered to update.
     *
     * @return string[]
     */
    public static function inFlightStatuses()
    {
        return self::$inFlight;
    }

    /**
     * Merchant-facing explanation for a non-ok verdict.
     *
     * English ASCII, no markup. The pure layer has no translator, so the caller
     * translates if it wants to.
     *
     * EVERY message makes clear the order was not paid, because a note that
     * only describes the fault reads as informational and the merchant ships
     * the goods. That is satisfied in one of three ways and not by one fixed
     * phrase: most arms say "not marked paid" outright, the unpaid in-flight
     * arm leads with "No payment has arrived for this order yet", and the
     * unreachable arms say "Nothing about this order was changed". Bolting the
     * boilerplate onto the arms whose own lead already states it more plainly
     * is what turned these notes into padding a merchant learns to skip. The
     * suite pins the rule as that closed set, over every message this can
     * return, rather than as any one of the three.
     *
     * TRANSIENT BRANCHES ON THE REASON, and it is the one place in here where
     * the verdict alone is not enough to write a true sentence. Transient
     * carries two structurally different things. One is that the CALL FAILED -
     * a timeout, a 500, a transport error - where nothing is known about the
     * payment and the settle-class webhook that started this did say confirmed.
     * The other is the IN-FLIGHT arm, where the call SUCCEEDED and the platform
     * answered that the payment has not resolved. Writing the call-failed
     * sentence for both produces the mirror of the harm above: it tells a
     * merchant a payment WAS confirmed and that no action is needed, on an
     * order nobody has paid for. The true answer is already in the reason.
     *
     * The CLASSIFICATION is deliberately untouched by this. Both arms stay
     * transient, because the webhook status ladder keys on that vocabulary and
     * transient is what answers a retryable 503. A verdict of its own here
     * would decide whether a delivery is retried or discarded forever.
     *
     * THE LEAD CLAUSE ALSO BRANCHES ON WHO ASKED. Only a settle-class DELIVERY
     * arrives carrying a confirmation, so only there is "NoHoldPay reported
     * this payment confirmed" a true premise. The order-page button and the
     * reconciler ask unprompted, about payments in any state at all, and
     * inheriting the delivery's premise tells a merchant the money is there on
     * an order nobody has paid for. Same defect as the in-flight arm above,
     * same direction.
     *
     * @param string      $verdict
     * @param string|null $reason  the reason from verdict(), appended as a diagnostic
     * @param string      $origin  ORIGIN_DELIVERY or ORIGIN_ASKED
     *
     * @return string empty for ok and for an unrecognised verdict
     */
    public static function explain($verdict, $reason = null, $origin = self::ORIGIN_DELIVERY)
    {
        // Normalised before the switch rather than after it, because the
        // mismatch and transient arms both read it.
        $reason = is_string($reason) ? trim($reason) : '';
        $asked = ($origin === self::ORIGIN_ASKED);

        // Set by the arms that print the platform status inside the sentence.
        // The diagnostic exists to carry the internal token behind a message
        // that does not otherwise state it; appended to a sentence that already
        // named the status it just makes the merchant read the same word a
        // third time, which is what "status:expired" did to "expired".
        $selfDescribing = false;

        switch ($verdict) {
            case self::MISMATCH:
                if (self::isStatusReason($reason)) {
                    // The platform answered and the answer was a terminal
                    // status that is not confirmed. Nothing was compared, so
                    // naming the amount, the currency and the order reference
                    // sends the merchant to audit three things that are fine.
                    $resolved = self::statusOf($reason);
                    $text = self::rejectedText($resolved, $asked);
                    $selfDescribing = ($resolved !== '');
                } elseif ($asked) {
                    $text = 'NoHoldPay reports this payment as confirmed, but the amount, currency or'
                        . ' order reference does not match what this store quoted. The order was NOT'
                        . ' marked paid and needs manual review.';
                } else {
                    $text = 'NoHoldPay reported this payment confirmed, but the amount, currency or order'
                        . ' reference did not match what this store quoted. The order was NOT marked paid'
                        . ' and needs manual review.';
                }
                break;
            case self::TRANSIENT:
                if (self::isUnresolvedReason($reason)) {
                    $pending = self::unresolvedStatus($reason);
                    $text = self::unresolvedText($pending);
                    $selfDescribing = ($pending !== '');
                } elseif ($asked) {
                    // No delivery is owed, so there is nothing to wait for and
                    // the merchant is told to press the button again instead.
                    $text = 'NoHoldPay could not be reached. Nothing about this order was changed.'
                        . ' Try again in a moment.';
                } else {
                    $text = 'NoHoldPay reported this payment confirmed, but it could not be re-verified yet.'
                        . ' The order was NOT marked paid. NoHoldPay will deliver this event again, so no'
                        . ' action is needed unless it keeps repeating.';
                }
                break;
            case self::CONFIG:
                $text = $asked
                    ? 'NoHoldPay refused this request, so nothing about this order was changed.'
                        . ' Check the API key on the NoHoldPay configuration page.'
                    : 'NoHoldPay reported this payment confirmed, but it could not be re-verified.'
                        . ' Check the API key on the NoHoldPay configuration page. The order was NOT marked'
                        . ' paid.';
                break;
            case self::MODE_MISMATCH:
                $text = 'This payment was created under a different API key mode, so NoHoldPay cannot'
                    . ' see it and the order was not marked paid. Restore the original key to settle it.';
                break;
            default:
                return '';
        }

        if ($reason === '' || $selfDescribing) {
            return $text;
        }

        return $text . ' Diagnostic: ' . self::label($reason, self::MAX_REASON) . '.';
    }

    /**
     * Does this reason come from the NOT-CONFIRMED-STATUS arm of mismatch?
     *
     * strncmp and not a 7.3 builtin: this module's floor is PHP 7.2.
     *
     * @param string $reason already trimmed
     *
     * @return bool
     */
    private static function isStatusReason($reason)
    {
        return strncmp($reason, self::REASON_STATUS, strlen(self::REASON_STATUS)) === 0;
    }

    /**
     * The platform status a not-confirmed reason names.
     *
     * Re-sanitised rather than trusted, for the same reason as its in-flight
     * counterpart: explain() is public and this value reaches merchant-facing
     * text.
     *
     * @param string $reason already trimmed, already known to carry the prefix
     *
     * @return string '' when the reason named nothing usable
     */
    private static function statusOf($reason)
    {
        $status = self::label(substr($reason, strlen(self::REASON_STATUS)), self::MAX_STATUS);

        return $status === '?' ? '' : $status;
    }

    /**
     * What the merchant is told about a payment the platform RESOLVED to
     * something other than confirmed: expired, cancelled, refunded, failed.
     *
     * THE TWO ORIGINS DESERVE DIFFERENT LEVELS OF ALARM, not just a different
     * opening clause. A merchant who pressed the button asked a question and
     * wants the answer: an expired payment is the ordinary end of an unpaid
     * invoice, and dressing it up as needing manual review teaches them to
     * ignore the wording that means it. A settle-class DELIVERY is the opposite
     * case: something told this shop the payment confirmed and the re-read says
     * expired, and that contradiction is worth stopping on.
     *
     * The status is printed verbatim rather than translated into a sentence,
     * which keeps this true for statuses this module has never heard of and
     * lets explain() drop the diagnostic that would otherwise repeat it.
     *
     * @param string $status already sanitised, empty when the reason named none
     * @param bool   $asked  true when this store asked rather than being told
     *
     * @return string
     */
    private static function rejectedText($status, $asked)
    {
        if ($asked) {
            return $status === ''
                ? 'NoHoldPay did not report a status for this payment. The order was not marked paid.'
                : 'Payment status: ' . $status . '. The order was not marked paid.';
        }

        $named = $status === '' ? 'no status for it' : 'it as ' . $status;

        return 'NoHoldPay sent a confirmation for this payment but now reports ' . $named . '.'
            . ' The order was NOT marked paid and needs manual review.';
    }

    /**
     * Is this reason the ordinary life of an unpaid invoice rather than a fault?
     *
     * Public because the DIAGNOSTIC columns need it as much as the sentences do.
     * A payment that is pending, awaiting_payment, payment_detected or
     * confirming has nothing wrong with it: the buyer has simply not finished
     * paying. Stamped into last_failure it surfaces on the order page as
     * "Last problem: unresolved:awaiting_payment ... The NoHoldPay configuration
     * page explains what to check", which names an internal token as a problem,
     * calls a healthy invoice broken, and sends the merchant to audit a
     * configuration that is fine. A banner that cries wolf on every unpaid order
     * is worse than no banner, because it is the same banner that has to be
     * believed when the secret really is wrong.
     *
     * @param mixed $reason a reason string from verdict()
     *
     * @return bool
     */
    public static function isInFlightReason($reason)
    {
        if (!is_string($reason)) {
            return false;
        }

        return self::isUnresolvedReason(trim($reason));
    }

    /**
     * Does this reason come from the IN-FLIGHT arm?
     *
     * strncmp and not a 7.3 builtin: this module's floor is PHP 7.2.
     *
     * @param string $reason already trimmed
     *
     * @return bool
     */
    private static function isUnresolvedReason($reason)
    {
        return strncmp($reason, self::REASON_UNRESOLVED, strlen(self::REASON_UNRESOLVED)) === 0;
    }

    /**
     * The platform status an in-flight reason names.
     *
     * Re-sanitised rather than trusted. explain() is public, takes an arbitrary
     * reason, and this value is interpolated into merchant-facing text.
     *
     * @param string $reason already trimmed, already known to carry the prefix
     *
     * @return string '' when the reason named nothing usable
     */
    private static function unresolvedStatus($reason)
    {
        $status = self::label(substr($reason, strlen(self::REASON_UNRESOLVED)), self::MAX_STATUS);

        // label() answers a question mark when nothing survived sanitising. A
        // question mark is not a status and must not be printed as one.
        return $status === '?' ? '' : $status;
    }

    /**
     * What the merchant is told about a payment the platform has not resolved.
     *
     * NEVER the word confirmed. Nothing was confirmed: the platform was asked
     * and answered that this payment is still in flight.
     *
     * THE LEAD SENTENCE IS CHOSEN BY WHETHER A TRANSACTION HAS BEEN SEEN,
     * because the two halves of the in-flight list are opposite answers to the
     * only question the merchant is asking. "No payment has arrived" over a
     * `confirming` payment would be this same defect pointed the other way: it
     * invites the merchant to cancel the order and release the stock of a
     * payment that is minutes from settling. An in-flight status this class
     * does not recognise takes the neutral lead, which is true of all of them,
     * rather than an assumption about money that has or has not moved.
     *
     * @param string $status already sanitised, empty when the reason named none
     *
     * @return string
     */
    private static function unresolvedText($status)
    {
        // The not-paid assurance is carried by the LEAD on the not-seen arm and
        // has to be added back on the other two. The unknown arm is the one
        // that matters most: a status this module does not recognise is exactly
        // where a merchant is likeliest to guess, so it must never be the arm
        // that says least.
        if (in_array($status, self::$inFlightFundsSeen, true)) {
            $lead = 'A payment has been seen for this order but is not final yet.';
            $notPaid = ' The order is not marked paid.';
        } elseif (in_array($status, self::$inFlight, true)) {
            $lead = 'No payment has arrived for this order yet.';
            $notPaid = '';
        } else {
            $lead = 'This payment has not finished yet.';
            $notPaid = ' The order is not marked paid.';
        }

        $named = $status === '' ? '' : ' Status: ' . $status . '.';

        return $lead . $named . $notPaid . ' NoHoldPay will tell this store when it completes.';
    }

    /**
     * @param string $verdict
     * @param string $reason
     *
     * @return array
     */
    private static function result($verdict, $reason)
    {
        return array(
            'verdict' => $verdict,
            'reason' => substr((string) $reason, 0, self::MAX_REASON),
        );
    }

    /**
     * Read a wire field as a string.
     *
     * Floats are rejected rather than cast. Their string form is governed by the
     * `precision` ini setting, which is the exact dependency the money layer
     * refuses to take, and a fiat_amount arriving as a float would be compared
     * against a value that host settings chose. The platform serialises every
     * money field as a JSON string, so a float here means the body is not what we
     * think it is, and an empty result routes it to a fail-closed verdict.
     *
     * Booleans are rejected for the same reason: (string) true is '1', which
     * would read as a plausible amount or a plausible id.
     *
     * @param array  $data
     * @param string $key
     *
     * @return string '' when absent or not a usable scalar
     */
    private static function wireString(array $data, $key)
    {
        if (!isset($data[$key])) {
            return '';
        }

        $value = $data[$key];
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }

        return '';
    }

    /**
     * Read one column off the stored row as a string.
     *
     * The same policy as wireString() and for the same reason, even though a
     * row comes from our own table rather than from the wire. verdict() is a
     * public static that takes an arbitrary array, it is called from the
     * webhook handler, and a bare (string) cast on a value that turns out to be
     * an array raises "Array to string conversion". On this endpoint that
     * notice is not cosmetic: it is printed before PrestaShop opens its output
     * buffer, which sends headers, after which http_response_code() is a silent
     * no-op and every deliberate 503 below degrades to a 200. A 200 means
     * "delivered", so the payment is discarded with no retry.
     *
     * Rejecting rather than casting also fails closed at the three call sites:
     * an unreadable column reads as absent, and absent already routes to
     * order_id_missing / currency_missing / amount_unreadable.
     *
     * @param array  $row
     * @param string $key
     *
     * @return string
     */
    private static function rowString(array $row, $key)
    {
        if (!isset($row[$key])) {
            return '';
        }

        $value = $row[$key];
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }

        return '';
    }

    /**
     * Sanitise and cap a fragment before it goes into a reason string.
     *
     * Reasons are read back by humans from a database column and an order note,
     * and the fragments are wire values, so the character set is narrowed to the
     * one the reason grammar itself uses.
     *
     * @param mixed $value
     * @param int   $max
     *
     * @return string '?' when nothing usable survives
     */
    private static function label($value, $max = self::MAX_FRAGMENT)
    {
        if (!is_string($value) && !is_int($value)) {
            return '?';
        }

        $clean = preg_replace('/[^A-Za-z0-9_.:=,\-]/', '', (string) $value);
        if (!is_string($clean) || $clean === '') {
            return '?';
        }

        $max = (int) $max;
        if ($max < 1) {
            return '?';
        }

        return substr($clean, 0, $max);
    }

    /**
     * Normalise a key mode for comparison.
     *
     * Case and surrounding whitespace are stripped before the modes are compared,
     * so a row carrying 'Test' against a key carrying 'test' does not report a
     * mode mismatch. That false positive would be worse than a generic
     * configuration error: it tells the merchant to restore a key they never
     * changed.
     *
     * @param mixed $value
     *
     * @return string
     */
    private static function mode($value)
    {
        if (!is_string($value)) {
            return '';
        }

        return strtolower(trim($value));
    }
}
