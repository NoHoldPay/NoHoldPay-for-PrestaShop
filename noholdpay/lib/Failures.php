<?php
/**
 * The merchant-visible failure channel for the NoHoldPay PrestaShop module.
 *
 * WHY THIS EXISTS. A mistyped or half-rotated webhook secret produces nine 500s
 * per payment and then exhaustion, and every one of those is invisible to the
 * merchant. This module's own log entries for a refusal sit at severity 2, below
 * any sane PS_LOGS_BY_EMAIL threshold, deliberately - severity 3 and above mails
 * the merchant BEFORE PrestaShop's duplicate guard runs, so an endpoint a
 * stranger can POST to must not write one per request. The only symptom on the
 * shop is orders quietly stuck in the awaiting state, and from there a merchant
 * cannot tell a misconfigured secret from a buyer who never paid.
 *
 * THE CONSTRAINT THAT SHAPES ALL OF IT: the failures that matter most happen
 * BEFORE we know which payment the delivery belongs to. The signature gate runs
 * before the body is decoded and long before the ownership lookup, so on a
 * missing secret and on a signature mismatch there is no payment row to stamp.
 * The sink is therefore the SHOP-scoped state row, whose last_failure and
 * last_failure_at columns exist for exactly this. The per-payment recordFailure()
 * stays for verdict-level failures that do have a payment.
 *
 * A CLOSED VOCABULARY, NOT FREE TEXT. Reason strings in this module carry
 * variable tails and are assembled at a dozen call sites. Two things follow.
 * First, "signature verification failed" tells a merchant nothing, whereas
 * naming the secret and the page it is set on tells them everything - so each
 * class owns its own sentence and that sentence is the feature. Second, and this
 * is the fund-safety half: nothing free-form is ever written to the shop row or
 * rendered into the banner. Every value in and out of here is mapped onto one of
 * the classes below, so a reason string that one day interpolates a header value
 * cannot put a credential on a page the merchant screenshots for support.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayFailures
{
    /** Payments cannot be recorded until the merchant does something. */
    const SEVERITY_CRITICAL = 'critical';

    /** Something was refused, and the retry ladder or the platform may still fix it. */
    const SEVERITY_WARNING = 'warning';

    /** Nothing is wrong. Only healthProbe() reports this. */
    const SEVERITY_NONE = '';

    // The vocabulary. Every one of these has its own merchant-facing sentence in
    // catalog(), because the whole point of the channel is naming the right
    // cause. A reason that maps to none of them becomes CLASS_UNKNOWN, which has
    // a sentence of its own rather than being dropped.
    const CLASS_NO_SECRET = 'no_secret';
    const CLASS_SIGNATURE_MISMATCH = 'signature_mismatch';
    const CLASS_TIMESTAMP_SKEW = 'timestamp_skew';
    const CLASS_NO_SIGNATURE_HEADER = 'no_signature_header';
    const CLASS_MALFORMED_HEADER = 'malformed_header';
    const CLASS_EMPTY_BODY = 'empty_body';
    const CLASS_NO_DELIVERY_ID = 'no_delivery_id';
    const CLASS_SCHEMA_UNVERIFIED = 'schema_unverified';
    const CLASS_HEADERS_SENT = 'headers_already_sent';
    const CLASS_API_UNREACHABLE = 'api_unreachable';
    const CLASS_API_REJECTED = 'api_rejected';
    const CLASS_KEY_MODE_MISMATCH = 'key_mode_mismatch';
    const CLASS_AMOUNT_MISMATCH = 'amount_mismatch';
    const CLASS_SETTLE_REFUSED = 'settle_refused';
    const CLASS_MANUAL_REVIEW = 'manual_review';
    const CLASS_CREDIT_INCOMPLETE = 'credit_incomplete';
    const CLASS_PAYMENT_REVERSED = 'payment_reversed';
    const CLASS_UNKNOWN = 'unknown';

    /**
     * How long a recorded failure keeps reading as current.
     *
     * Comfortably past the delivery ladder, which gives up after about 35 hours,
     * so a banner never goes stale while the platform is still retrying the
     * thing it describes.
     */
    const STALE_AFTER = 604800;

    /** One escalated entry per failure class per hour. */
    const ESCALATION_WINDOW = 3600;

    /**
     * The floor between ANY two escalations, whatever their classes.
     *
     * The state row has ONE escalation slot, so a strict per-class throttle is
     * not expressible: after class B escalates, the slot no longer remembers A
     * and A may escalate again inside its own hour. Left at that, a caller
     * alternating two classes would mail the merchant on every request, which is
     * the exact flood the throttle exists to stop. The gap bounds that without a
     * schema change, and it costs a real second cause at most one minute of
     * delay - by which time the merchant has already been mailed about the first.
     */
    const ESCALATION_MIN_GAP = 60;

    /** Longest window an escalation may be throttled for, so a bad cast cannot silence the channel. */
    const ESCALATION_MAX_WINDOW = 86400;

    /**
     * Longest class name.
     *
     * The shop row stores it in a VARCHAR(64) and MySQL runs with sql_mode ''
     * on a default merchant host, so an over-length class would be TRUNCATED
     * silently there - and two classes truncating to the same 64 bytes would
     * share one throttle slot, silencing the second for an hour.
     */
    const MAX_CLASS = 64;

    /** Longest host echoed back into the health-probe payload. */
    const MAX_HOST = 120;

    // What healthProbe() concluded about the webhook address.
    const URL_OK = 'ok';
    const URL_MISSING = 'missing';
    const URL_UNUSABLE = 'unusable';
    const URL_NOT_PUBLIC = 'not_public';

    // -----------------------------------------------------------------------
    // The vocabulary
    // -----------------------------------------------------------------------

    /**
     * Every failure class, in the order they are most likely to be seen.
     *
     * Derived from catalog() so the list and the copy cannot drift apart, and so
     * the suite can assert that every class has a sentence rather than a branch
     * quietly returning an empty string.
     *
     * @return string[]
     */
    public static function classes()
    {
        return array_keys(self::catalog());
    }

    /**
     * Map any reason string this module can produce onto one class.
     *
     * The input vocabulary is deliberately open: reason strings carry tails
     * (timestamp_skew:331s), carry call-site prefixes (webhook_, settle_,
     * reverify_) and grow as the platform grows. The output vocabulary is
     * deliberately closed. This function is the only bridge between them, and
     * everything downstream - the stored class, the banner, the throttle key -
     * reads the closed side.
     *
     * Fails to CLASS_UNKNOWN rather than to the input. That is what stops a
     * credential, a signature or anything else opaque from surviving into the
     * shop row or onto the configuration page.
     *
     * @param mixed $reason
     *
     * @return string one of classes()
     */
    public static function classify($reason)
    {
        $reason = self::normalise($reason);
        if ($reason === '') {
            return self::CLASS_UNKNOWN;
        }

        $catalog = self::catalog();
        if (isset($catalog[$reason])) {
            return $reason;
        }

        $aliases = self::aliases();
        if (isset($aliases[$reason])) {
            return $aliases[$reason];
        }

        foreach (self::prefixes() as $prefix) {
            if (strpos($reason, $prefix) !== 0) {
                continue;
            }

            $tail = substr($reason, strlen($prefix));
            if ($tail !== '' && isset($catalog[$tail])) {
                return $tail;
            }
            if ($tail !== '' && isset($aliases[$tail])) {
                return $aliases[$tail];
            }

            // Only the settle prefix carries a meaning on its own: everything
            // behind it refused to record money that has already moved, whatever
            // the specific refusal was named. Guessing that hard from the other
            // two prefixes would be inventing a diagnosis, so they fall through.
            if ($prefix === 'settle_') {
                return self::CLASS_SETTLE_REFUSED;
            }

            return self::CLASS_UNKNOWN;
        }

        return self::CLASS_UNKNOWN;
    }

    /**
     * @param mixed $class a class, or any reason string
     *
     * @return string SEVERITY_CRITICAL or SEVERITY_WARNING
     */
    public static function severityFor($class)
    {
        $entry = self::entryFor($class);

        return $entry['severity'];
    }

    /**
     * @param mixed $class
     *
     * @return string short heading for the banner
     */
    public static function titleFor($class)
    {
        $entry = self::entryFor($class);

        return $entry['title'];
    }

    /**
     * The merchant-facing sentence for a class.
     *
     * English ASCII, no markup and no translator. These sentences are what a
     * merchant pastes into a support conversation, so one language keeps them
     * legible to whoever reads them, and every one of them names both what is
     * wrong AND what to do about it. A sentence that only describes the fault
     * reads as informational and the merchant ships the goods.
     *
     * @param mixed $class
     *
     * @return string
     */
    public static function adviceFor($class)
    {
        $entry = self::entryFor($class);

        return $entry['message'];
    }

    // -----------------------------------------------------------------------
    // Recording
    // -----------------------------------------------------------------------

    /**
     * Stamp the shop row with a failure class and the time it happened.
     *
     * SHOP-scoped and not payment-scoped, because a missing secret and a wrong
     * one are decided before any payment has been identified and those are
     * precisely the failures the banner exists to surface.
     *
     * Never throws and never propagates a store refusal. A banner that could not
     * be written is not a reason to fail the delivery it was describing, and this
     * is called from the webhook path where an escaping Throwable becomes a 500
     * the platform then retries for 35 hours.
     *
     * The store is checked with instanceof rather than type-hinted so that a
     * caller handing us the wrong shape gets a false rather than a TypeError. On
     * this path a TypeError raised at call time is not catchable here, and an
     * uncaught one on the webhook endpoint prints a diagnostic that sends headers
     * before PrestaShop opens its output buffer - after which every deliberate
     * 503 degrades to a 200 and a confirmed payment is discarded with no retry.
     *
     * @param mixed $store        a NoHoldPayStore
     * @param mixed $idShop       validated by the store, never cast here
     * @param mixed $failureClass a class or any reason string
     * @param mixed $now          unix seconds, or null for the system clock
     *
     * @return bool true only when the row was actually written
     */
    public static function record($store, $idShop, $failureClass, $now = null)
    {
        try {
            if (!($store instanceof NoHoldPayStore)) {
                return false;
            }

            $store->putState($idShop, array(
                'last_failure' => self::classify($failureClass),
                'last_failure_at' => self::stamp($now),
            ));

            return true;
        } catch (\Throwable $e) {
            // \Throwable, not \Exception. The store raises its own exception, but
            // a caller handing putState an unexpected shape raises an Error, and
            // an Error is not an Exception.
            return false;
        }
    }

    /**
     * Clear the banner.
     *
     * Separate from record() rather than a null class, so that clearing is
     * always a deliberate call and never the result of a reason string that
     * happened to sanitise to nothing.
     *
     * @param mixed $store
     * @param mixed $idShop
     *
     * @return bool
     */
    public static function clear($store, $idShop)
    {
        try {
            if (!($store instanceof NoHoldPayStore)) {
                return false;
            }

            $store->putState($idShop, array(
                'last_failure' => null,
                'last_failure_at' => null,
            ));

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    // -----------------------------------------------------------------------
    // The banner
    // -----------------------------------------------------------------------

    /**
     * What the configuration page should tell the merchant, or nothing.
     *
     * PURE. Takes the shop state row and the current time and reads no database,
     * no configuration and no request, so every branch is reachable from a table.
     *
     * Nothing here is echoed back verbatim. The stored class is re-classified
     * rather than trusted, so a row written by an older module version, by a
     * future caller, or by a reason string that interpolated something opaque
     * still renders as one of the known sentences and never as its own bytes.
     * The timestamp is echoed only when it matches the exact shape this module
     * writes, which is a grammar no credential can satisfy.
     *
     * A row that could not be read at all is NOT this function's problem and
     * comes back as null: the configuration self-check reports an unreadable
     * state row as its own failure, and reporting it twice in two voices would
     * send the merchant looking for two faults.
     *
     * The stale flag is a field AND a clause inside the sentence. Carrying it
     * only as a field would let a caller doing "if (banner()) render it" show a
     * month-old failure as though it were happening now, and the honest reading
     * of that is the one the merchant sees, so it travels with the text.
     *
     * @param mixed $state the row from Store::getState(), or null
     * @param mixed $now   unix seconds, or null for the system clock
     *
     * @return array|null class, severity, title, message, recorded_at,
     *                    age_seconds, stale
     */
    public static function banner($state, $now = null)
    {
        if (!is_array($state)) {
            return null;
        }

        $stored = isset($state['last_failure']) ? $state['last_failure'] : null;
        if (self::normalise($stored) === '') {
            return null;
        }

        $class = self::classify($stored);
        $entry = self::entryFor($class);

        $recordedAt = self::storedDatetime(isset($state['last_failure_at']) ? $state['last_failure_at'] : null);
        $age = self::ageOf($recordedAt, self::clock($now));
        $stale = $age !== null && $age >= self::STALE_AFTER;

        $message = $entry['message'];
        if ($stale) {
            $days = (int) floor($age / 86400);
            $message .= ' This was last recorded ' . $days . ' days ago, so it may already be fixed.';
        }

        return array(
            'class' => $class,
            'severity' => $entry['severity'],
            'title' => $entry['title'],
            'message' => $message,
            'recorded_at' => $recordedAt,
            'age_seconds' => $age,
            'stale' => $stale,
        );
    }

    // -----------------------------------------------------------------------
    // Escalation
    // -----------------------------------------------------------------------

    /**
     * May this failure class be escalated, and what should be written if it is?
     *
     * PURE, and separate from the write for that reason. This is the decision
     * that stands between a public endpoint and one merchant email per request,
     * so it has to be reachable from a table rather than only from a database.
     *
     * Everything ambiguous refuses. A future timestamp, which is exactly what a
     * shop with the clock fault this module reports would produce, refuses rather
     * than reading as "long ago". An unparseable timestamp with no usable class
     * beside it is treated as no memory at all and allowed once, because the
     * alternative is a corrupt row that silences the channel for good - and the
     * allow is still bounded, since escalate() only reports true when the
     * replacement stamp was actually committed.
     *
     * @param mixed $state  the row from Store::getState(), or null
     * @param mixed $class  a class or any reason string
     * @param mixed $window seconds, clamped
     * @param mixed $now    unix seconds
     *
     * @return array escalate (bool), class (string), state (array) - the state
     *               being the exact putState payload, empty when refusing
     */
    public static function escalateDecision($state, $class, $window = null, $now = null)
    {
        $class = self::classify($class);
        $now = self::clock($now);
        $window = self::normaliseWindow($window);

        $refuse = array('escalate' => false, 'class' => $class, 'state' => array());
        $allow = array(
            'escalate' => true,
            'class' => $class,
            'state' => array(
                'last_escalated' => $class,
                'escalated_at' => date('Y-m-d H:i:s', $now),
            ),
        );

        if (!is_array($state)) {
            return $allow;
        }

        $last = self::normalise(isset($state['last_escalated']) ? $state['last_escalated'] : null);
        if ($last === '') {
            return $allow;
        }

        $since = self::storedDatetime(isset($state['escalated_at']) ? $state['escalated_at'] : null);
        if ($since === '') {
            return $allow;
        }

        $elapsed = self::ageOf($since, $now);
        if ($elapsed === null) {
            return $allow;
        }
        if ($elapsed < 0) {
            return $refuse;
        }

        // The same class inside its own window is the one-shot rule.
        if ($last === $class && $elapsed < $window) {
            return $refuse;
        }
        // A different class is not suppressed, it is only spaced out.
        if ($last !== $class && $elapsed < self::ESCALATION_MIN_GAP) {
            return $refuse;
        }

        return $allow;
    }

    /**
     * The escalation gate itself, memory included.
     *
     * Installed with NoHoldPayLog::setEscalationGate(), which calls it as
     * gate(class, window, now) and treats anything other than exactly true as a
     * refusal. Returning true here is a promise that the refusal for the next
     * hour has been RECORDED, so the write is part of the answer and not a side
     * effect of it: a true with an uncommitted stamp escalates on every request.
     *
     * @param mixed $store
     * @param mixed $idShop
     * @param mixed $class
     * @param mixed $window
     * @param mixed $now
     *
     * @return bool
     */
    public static function escalate($store, $idShop, $class, $window = null, $now = null)
    {
        try {
            if (!($store instanceof NoHoldPayStore)) {
                return false;
            }

            $decision = self::escalateDecision($store->getState($idShop), $class, $window, $now);
            if ($decision['escalate'] !== true) {
                return false;
            }

            $store->putState($idShop, $decision['state']);

            return true;
        } catch (\Throwable $e) {
            // An ambiguous answer from the gate must never mean yes.
            return false;
        }
    }

    // -----------------------------------------------------------------------
    // The health probe
    // -----------------------------------------------------------------------

    /**
     * What the Test-webhook-URL button reports.
     *
     * The button exists because the commonest integration failure by far is a
     * webhook address that was never reachable at all - a staging host, a private
     * address, a firewall, a token that was never generated - and every one of
     * those looks identical to a wrong secret from inside the shop.
     *
     * The public-host decision is NoHoldPayUrl's, called and not restated. That
     * class already carries the range table, the PHP-version divergences in
     * filter_var's reserved flags, and the reasoning for each. A second opinion
     * here would be a second thing to keep in step with the platform.
     *
     * Nothing sensitive comes back. The webhook address carries the URL token in
     * its query string, and this payload is the thing a merchant screenshots into
     * a support conversation, so the address is reported as its HOST alone. The
     * host is what the verdict is about, and a hostname cannot be a credential.
     * It still goes through the module's own scrubber on the way out, because
     * reusing the one scrubber is cheaper than being sure by inspection.
     *
     * Recognised facts, all optional and all failing closed when absent:
     *
     *   webhook_url          string  the address the module built
     *   module_version       string
     *   ps_version           string
     *   php_version          string
     *   secret_configured    bool
     *   url_token_configured bool
     *
     * @param array $facts
     *
     * @return array module, version, ps_version, php_version,
     *               secret_configured, url_token_ok, host, url_status, ok,
     *               severity, message
     */
    public static function healthProbe(array $facts)
    {
        $url = self::factText($facts, 'webhook_url');
        $secret = self::factFlag($facts, 'secret_configured');
        $token = self::factFlag($facts, 'url_token_configured');

        $status = self::classifyUrl($url);
        $host = $status === self::URL_MISSING || $status === self::URL_UNUSABLE
            ? ''
            : self::safeText(self::hostOf($url), self::MAX_HOST);

        $severity = self::SEVERITY_CRITICAL;

        if ($status === self::URL_MISSING) {
            $message = 'This shop has no webhook address yet, so there is nothing for NoHoldPay to deliver'
                . ' a payment notification to. Save this page once to generate the address, then copy it'
                . ' into your NoHoldPay dashboard.';
        } elseif ($status === self::URL_UNUSABLE) {
            $message = 'The webhook address this shop built is not a usable http or https address, so'
                . ' NoHoldPay has nowhere to deliver a payment notification. Check the shop address under'
                . ' Shop Parameters, then Traffic and SEO, and save this page again.';
        } elseif ($status === self::URL_NOT_PUBLIC) {
            $message = 'This shop webhook address points at ' . ($host === '' ? 'a host' : $host)
                . ', which is not reachable from the internet, so NoHoldPay cannot deliver a payment'
                . ' notification to it. That is not a fault in this module and no setting on this page'
                . ' can work around it. It is normal on a local or staging install. Put the shop on a'
                . ' public address before taking live payments.';
        } elseif (!$token) {
            $message = 'No webhook URL token is stored, so every delivery is refused before it is even'
                . ' read and no order can be marked paid. Save this page once to generate one, then copy'
                . ' the webhook address into your NoHoldPay dashboard again.';
        } elseif (!$secret) {
            $message = 'The webhook address is reachable, but no webhook secret is stored, so a payment'
                . ' notification cannot be checked and no order can be marked paid. Copy the secret from'
                . ' your NoHoldPay dashboard into the Webhook section of this page and save.';
        } elseif (self::isPlainHttp($url)) {
            $severity = self::SEVERITY_WARNING;
            $message = 'The webhook address is reachable and both the URL token and the webhook secret'
                . ' are stored, but the address is plain http, so every notification travels unencrypted.'
                . ' Install a certificate and switch this shop to https. Send a test delivery from your'
                . ' NoHoldPay dashboard to confirm nothing in between is blocking it.';
        } else {
            $severity = self::SEVERITY_NONE;
            $message = 'The webhook address is reachable and both the URL token and the webhook secret'
                . ' are stored. Send a test delivery from your NoHoldPay dashboard to confirm that'
                . ' nothing between the internet and this shop is blocking it.';
        }

        return array(
            'module' => 'noholdpay',
            'version' => self::safeText(self::factText($facts, 'module_version'), self::MAX_HOST),
            'ps_version' => self::safeText(self::factText($facts, 'ps_version'), self::MAX_HOST),
            'php_version' => self::safeText(self::factText($facts, 'php_version'), self::MAX_HOST),
            'secret_configured' => $secret,
            'url_token_ok' => $token,
            'host' => $host,
            'url_status' => $status,
            'ok' => $status === self::URL_OK && $token && $secret,
            'severity' => $severity,
            'message' => $message,
        );
    }

    // -----------------------------------------------------------------------
    // The copy
    // -----------------------------------------------------------------------

    /**
     * Every class, with the severity, heading and sentence that belongs to it.
     *
     * One table rather than a switch, so classes() cannot list a class the copy
     * has no entry for and the suite can walk the whole thing.
     *
     * @return array
     */
    private static function catalog()
    {
        return array(
            self::CLASS_NO_SECRET => array(
                'severity' => self::SEVERITY_CRITICAL,
                'title' => 'Webhook secret missing',
                'message' => 'No webhook secret is stored on this shop, so NoHoldPay payment notifications'
                    . ' cannot be checked and no order can be marked paid. Copy the webhook secret from your'
                    . ' NoHoldPay dashboard into the Webhook section of this page and save. NoHoldPay retries'
                    . ' each notification for about a day and a half, so payments confirmed recently will'
                    . ' still settle once the secret is in place.',
            ),
            self::CLASS_SIGNATURE_MISMATCH => array(
                'severity' => self::SEVERITY_CRITICAL,
                'title' => 'Webhook secret does not match',
                'message' => 'A payment notification arrived but it did not match the webhook secret stored'
                    . ' on this shop, so it was refused and no order was marked paid. The usual causes are a'
                    . ' secret that was pasted incompletely and a secret that was replaced in the NoHoldPay'
                    . ' dashboard without being updated here. Copy it again from your NoHoldPay dashboard'
                    . ' into the Webhook section of this page and save.',
            ),
            self::CLASS_TIMESTAMP_SKEW => array(
                'severity' => self::SEVERITY_CRITICAL,
                'title' => 'Server clock is wrong',
                'message' => 'A payment notification was refused because this server clock is too far from'
                    . ' real time to tell a fresh notification apart from a replayed one. Ask your host to'
                    . ' turn on time synchronisation for the server. Widening the replay window on this page'
                    . ' hides the problem instead of fixing it and weakens the replay defence.',
            ),
            self::CLASS_NO_SIGNATURE_HEADER => array(
                'severity' => self::SEVERITY_CRITICAL,
                'title' => 'Signature header is being stripped',
                'message' => 'A payment notification arrived with no signature header at all, which almost'
                    . ' always means a proxy or a web application firewall in front of this shop is removing'
                    . ' custom headers. Ask your host to let the X-Webhook-Signature header through to PHP.'
                    . ' Nothing on this page can work around it.',
            ),
            self::CLASS_MALFORMED_HEADER => array(
                'severity' => self::SEVERITY_WARNING,
                'title' => 'Unreadable signature header',
                'message' => 'A request reached the webhook address carrying a signature header this module'
                    . ' could not read. If your orders are settling normally this is usually a scanner rather'
                    . ' than NoHoldPay and can be ignored. If they are not, copy the webhook address from'
                    . ' this page into your NoHoldPay dashboard again.',
            ),
            self::CLASS_EMPTY_BODY => array(
                'severity' => self::SEVERITY_CRITICAL,
                'title' => 'Notification body is being stripped',
                'message' => 'A payment notification arrived with an empty body, which almost always means a'
                    . ' proxy in front of this shop is removing the request body. Ask your host about any'
                    . ' request filtering on the webhook address. NoHoldPay keeps retrying, so nothing is'
                    . ' lost yet.',
            ),
            self::CLASS_NO_DELIVERY_ID => array(
                'severity' => self::SEVERITY_WARNING,
                'title' => 'Notification could not be identified',
                'message' => 'A payment notification arrived without the id that tells it apart from a repeat'
                    . ' of itself, so it was refused rather than risk recording the same payment twice.'
                    . ' Nothing was recorded and nothing was lost. Contact NoHoldPay support if this keeps'
                    . ' happening.',
            ),
            self::CLASS_SCHEMA_UNVERIFIED => array(
                'severity' => self::SEVERITY_CRITICAL,
                'title' => 'Database structure cannot be verified',
                'message' => 'This module could not prove that its own database tables still carry the keys'
                    . ' that stop one payment being recorded twice, so it is refusing to record any payment'
                    . ' until they are back. The Database structure row in the self-check above names what'
                    . ' is wrong and what repairs it, which is not the same answer in every case: a table'
                    . ' that is missing is rebuilt by reinstalling, a table that is present with a key'
                    . ' dropped is not, and a structure that could not be read at all is neither. Your'
                    . ' orders and your payment history are kept whatever the cause.',
            ),
            self::CLASS_HEADERS_SENT => array(
                'severity' => self::SEVERITY_CRITICAL,
                'title' => 'Something writes output too early',
                'message' => 'Something on this shop wrote output before PrestaShop started building the'
                    . ' page, so this module can no longer set the response status on the webhook address.'
                    . ' Every refusal now answers as a success and NoHoldPay stops retrying it. The usual'
                    . ' cause is a blank line after the closing PHP tag in a theme file or in another module.'
                    . ' Fix that, then re-send the affected payments from your NoHoldPay dashboard.',
            ),
            self::CLASS_API_UNREACHABLE => array(
                'severity' => self::SEVERITY_WARNING,
                'title' => 'NoHoldPay could not be reached',
                'message' => 'A confirmed payment could not be re-checked against NoHoldPay because the API'
                    . ' did not answer, so the order was not marked paid yet. Check that this server can make'
                    . ' outgoing https requests. NoHoldPay keeps retrying, so this usually clears without any'
                    . ' action.',
            ),
            self::CLASS_API_REJECTED => array(
                'severity' => self::SEVERITY_CRITICAL,
                'title' => 'API key was rejected',
                'message' => 'NoHoldPay refused the API key stored on this shop while re-checking a confirmed'
                    . ' payment, so the order was not marked paid. Copy the API key again from your NoHoldPay'
                    . ' dashboard into the API section of this page and save. Payments that are already'
                    . ' confirmed will settle once the key works.',
            ),
            self::CLASS_KEY_MODE_MISMATCH => array(
                'severity' => self::SEVERITY_CRITICAL,
                'title' => 'Live and test keys were swapped',
                'message' => 'A payment was created with an API key for a different mode than the key stored'
                    . ' here now, so NoHoldPay cannot see it and the order cannot be marked paid. Live and'
                    . ' test payments are separate and cannot be settled across modes. Put the original key'
                    . ' back to settle the orders that are waiting, or cancel them.',
            ),
            self::CLASS_AMOUNT_MISMATCH => array(
                'severity' => self::SEVERITY_CRITICAL,
                'title' => 'Payment does not match the order',
                'message' => 'A payment reported as confirmed did not match the amount, the currency or the'
                    . ' order reference this shop quoted, so nothing was recorded and the order was'
                    . ' deliberately left unpaid. Open the order and compare it against the payment in your'
                    . ' NoHoldPay dashboard before shipping anything.',
            ),
            self::CLASS_SETTLE_REFUSED => array(
                'severity' => self::SEVERITY_CRITICAL,
                'title' => 'Payment could not be recorded',
                'message' => 'A payment was confirmed and re-checked, but this shop could not record it'
                    . ' against the orders it belongs to. Nothing was recorded and those orders still read as'
                    . ' unpaid, while the money has already moved. Open the affected orders, read the'
                    . ' NoHoldPay panel on each one, and contact NoHoldPay support with the order reference'
                    . ' before shipping.',
            ),
            self::CLASS_MANUAL_REVIEW => array(
                'severity' => self::SEVERITY_CRITICAL,
                'title' => 'Payment needs a human',
                'message' => 'A payment settled in a shape this module will not record on its own, so it has'
                    . ' been left for you to decide and the orders were not marked paid. Open the orders,'
                    . ' read the NoHoldPay note on each one, and compare it against the payment in your'
                    . ' NoHoldPay dashboard before shipping.',
            ),
            self::CLASS_CREDIT_INCOMPLETE => array(
                'severity' => self::SEVERITY_CRITICAL,
                'title' => 'Payment recorded but the order did not finish',
                'message' => 'A payment was recorded against an order, but the rest of that order could not'
                    . ' be brought up to date, so it may still read as unpaid while the money has moved. Do'
                    . ' not ship until you have checked it. Open the order, read the NoHoldPay panel on it,'
                    . ' and contact NoHoldPay support with the order reference.',
            ),
            self::CLASS_PAYMENT_REVERSED => array(
                'severity' => self::SEVERITY_CRITICAL,
                'title' => 'A recorded payment was reversed',
                'message' => 'A payment this shop had already recorded was later reversed on the blockchain.'
                    . ' The order has been moved to a NoHoldPay status that says so, and the goods must not'
                    . ' be shipped. Check the payment in your NoHoldPay dashboard before taking any action on'
                    . ' the order.',
            ),
            self::CLASS_UNKNOWN => array(
                'severity' => self::SEVERITY_WARNING,
                'title' => 'A notification was refused',
                'message' => 'This shop refused a NoHoldPay payment notification for a reason this version of'
                    . ' the module has no specific advice for. If orders are sitting in the awaiting state,'
                    . ' check the webhook secret and the webhook address on this page first. Send NoHoldPay'
                    . ' support the module log entry for this failure if it keeps happening.',
            ),
        );
    }

    /**
     * Reason strings that mean one of the classes under another name.
     *
     * The keys are taken from the constants that define them rather than
     * restated, so a refusal renamed at its source cannot silently start
     * arriving here as an unknown.
     *
     * @return array
     */
    private static function aliases()
    {
        return array(
            // Re-verification verdicts.
            NoHoldPayVerify::MISMATCH => self::CLASS_AMOUNT_MISMATCH,
            NoHoldPayVerify::TRANSIENT => self::CLASS_API_UNREACHABLE,
            NoHoldPayVerify::CONFIG => self::CLASS_API_REJECTED,
            NoHoldPayVerify::MODE_MISMATCH => self::CLASS_KEY_MODE_MISMATCH,

            // Settle refusals. Every one of them records nothing and holds for a
            // human, which is one merchant instruction, so they share a sentence.
            NoHoldPaySettle::REFUSED_NO_ORDERS => self::CLASS_SETTLE_REFUSED,
            NoHoldPaySettle::REFUSED_ORDER_UNREADABLE => self::CLASS_SETTLE_REFUSED,
            NoHoldPaySettle::REFUSED_ORDER_DUPLICATED => self::CLASS_SETTLE_REFUSED,
            NoHoldPaySettle::REFUSED_ORDER_MISSING => self::CLASS_SETTLE_REFUSED,
            NoHoldPaySettle::REFUSED_ORDER_SETTLED => self::CLASS_SETTLE_REFUSED,
            NoHoldPaySettle::REFUSED_CURRENCY => self::CLASS_SETTLE_REFUSED,
            NoHoldPaySettle::REFUSED_QUOTE => self::CLASS_SETTLE_REFUSED,
            NoHoldPaySettle::REFUSED_PRECISION => self::CLASS_SETTLE_REFUSED,
            NoHoldPaySettle::REFUSED_RECONCILE => self::CLASS_SETTLE_REFUSED,
            NoHoldPaySettle::REFUSED_TX_ID => self::CLASS_SETTLE_REFUSED,
            NoHoldPaySettle::REFUSED_PAID_STATE => self::CLASS_SETTLE_REFUSED,

            // Conditions the webhook answers with a status, where one of them
            // also deserves a banner.
            NoHoldPaySettle::COND_SCHEMA_UNVERIFIED => self::CLASS_SCHEMA_UNVERIFIED,
            NoHoldPaySettle::COND_NO_DELIVERY_ID => self::CLASS_NO_DELIVERY_ID,

            // Spellings the call sites use.
            'manual_review' => self::CLASS_MANUAL_REVIEW,
            'post_credit_failure' => self::CLASS_CREDIT_INCOMPLETE,
            'credit_failed' => self::CLASS_CREDIT_INCOMPLETE,
            'headers_sent' => self::CLASS_HEADERS_SENT,
            'reorged' => self::CLASS_PAYMENT_REVERSED,
            'expired_reorged' => self::CLASS_PAYMENT_REVERSED,
            'reversed' => self::CLASS_PAYMENT_REVERSED,
        );
    }

    /**
     * Call-site prefixes that a reason may arrive wearing.
     *
     * @return string[]
     */
    private static function prefixes()
    {
        return array('webhook_', 'reverify_', 'settle_');
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * @param mixed $class
     *
     * @return array the catalog entry, never missing
     */
    private static function entryFor($class)
    {
        $catalog = self::catalog();
        $key = self::classify($class);

        return isset($catalog[$key]) ? $catalog[$key] : $catalog[self::CLASS_UNKNOWN];
    }

    /**
     * A reason string reduced to the form the vocabulary is written in.
     *
     * Lowercased, cut at the first colon so a variable tail cannot make two
     * occurrences of one failure look like two failures, and narrowed to the
     * characters the vocabulary itself uses. The narrowing is what keeps this
     * from being a place a credential could pass through, because everything
     * that survives it is still checked against a fixed list afterwards.
     *
     * @param mixed $value
     *
     * @return string
     */
    private static function normalise($value)
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            return '';
        }

        $value = strtolower(trim($value));
        $colon = strpos($value, ':');
        if ($colon !== false) {
            $value = substr($value, 0, $colon);
        }

        $clean = preg_replace('/[^a-z0-9_]/', '', $value);
        if (!is_string($clean) || $clean === '') {
            return '';
        }

        return substr($clean, 0, self::MAX_CLASS);
    }

    /**
     * A stored datetime, echoed only when it is exactly the shape we write.
     *
     * An allowlist and not a sanitiser. The value is rendered on a page and read
     * back by a human, and the only thing this module ever writes into these
     * columns is date('Y-m-d H:i:s'), so anything else is either corruption or
     * something that did not come from here. Neither belongs on the page.
     *
     * @param mixed $value
     *
     * @return string '' when it is not one
     */
    private static function storedDatetime($value)
    {
        if (!is_string($value)) {
            return '';
        }
        $value = trim($value);
        if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $value) !== 1) {
            return '';
        }

        return $value;
    }

    /**
     * Seconds between a stored datetime and now.
     *
     * strtotime() reads the string in the same default timezone date() wrote it
     * in, so the round trip is exact. The one place it is not is the repeated
     * hour of a daylight-saving change, which can shift the answer by an hour -
     * harmless against a threshold measured in days, and the reason nothing here
     * uses this value for anything finer.
     *
     * @param string $stored
     * @param int    $now
     *
     * @return int|null null when the value cannot be read at all
     */
    private static function ageOf($stored, $now)
    {
        if ($stored === '') {
            return null;
        }

        $since = strtotime($stored);
        if ($since === false) {
            return null;
        }

        return (int) $now - (int) $since;
    }

    /**
     * @param mixed $now
     *
     * @return int
     */
    private static function clock($now)
    {
        if (is_int($now)) {
            return $now;
        }
        if (is_float($now) && is_finite($now)) {
            return (int) $now;
        }
        if (is_string($now) && preg_match('/\A-?[0-9]{1,18}\z/', trim($now)) === 1) {
            return (int) trim($now);
        }

        return time();
    }

    /**
     * @param mixed $now
     *
     * @return string
     */
    private static function stamp($now)
    {
        return date('Y-m-d H:i:s', self::clock($now));
    }

    /**
     * Clamp the throttle window.
     *
     * Bounded on both sides. A window of zero would let every occurrence mail the
     * merchant, and an enormous one, which is what a bad cast produces, would
     * silence the channel for good.
     *
     * @param mixed $window
     *
     * @return int
     */
    private static function normaliseWindow($window)
    {
        if (is_int($window)) {
            $seconds = $window;
        } elseif (is_float($window) && is_finite($window)) {
            $seconds = (int) $window;
        } elseif (is_string($window) && is_numeric($window)) {
            $seconds = (int) $window;
        } else {
            return self::ESCALATION_WINDOW;
        }

        if ($seconds < self::ESCALATION_MIN_GAP) {
            return self::ESCALATION_MIN_GAP;
        }
        if ($seconds > self::ESCALATION_MAX_WINDOW) {
            return self::ESCALATION_MAX_WINDOW;
        }

        return $seconds;
    }

    /**
     * What the webhook address is, as far as it can be told without a request.
     *
     * @param string $url
     *
     * @return string one of the URL_ constants
     */
    private static function classifyUrl($url)
    {
        if ($url === '') {
            return self::URL_MISSING;
        }
        if (!NoHoldPayUrl::isHttpUrl($url)) {
            return self::URL_UNUSABLE;
        }
        if (!NoHoldPayUrl::isPublicUrl($url)) {
            return self::URL_NOT_PUBLIC;
        }

        return self::URL_OK;
    }

    /**
     * The host, for the copy that names it. The verdict is never taken from here.
     *
     * @param string $url already known to parse as http(s)
     *
     * @return string
     */
    private static function hostOf($url)
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    /**
     * @param string $url already known to parse as http(s)
     *
     * @return bool
     */
    private static function isPlainHttp($url)
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);

        return is_string($scheme) && strtolower($scheme) === 'http';
    }

    /**
     * Make a value safe to put on a page, and remove any credential in it.
     *
     * The scrubbing is the logger's, called and not restated. It carries the
     * registered exact secrets as well as the credential shapes, which is more
     * than a pattern written here could know, and reusing it means there is one
     * definition of what a credential looks like in this module rather than two.
     *
     * @param mixed $value
     * @param int   $max
     *
     * @return string
     */
    private static function safeText($value, $max)
    {
        if (!is_string($value) && !is_int($value)) {
            return '';
        }

        $clean = preg_replace('/[^\x20-\x7E]/', '', (string) $value);
        if (!is_string($clean) || $clean === '') {
            return '';
        }

        $scrubbed = NoHoldPayLog::scrub($clean);
        if (!is_string($scrubbed)) {
            return '';
        }

        $max = (int) $max;
        if ($max < 1) {
            return '';
        }

        return substr($scrubbed, 0, $max);
    }

    /**
     * @param array  $facts
     * @param string $key
     *
     * @return string
     */
    private static function factText(array $facts, $key)
    {
        if (!isset($facts[$key])) {
            return '';
        }
        if (is_int($facts[$key])) {
            return (string) $facts[$key];
        }

        return is_string($facts[$key]) ? trim($facts[$key]) : '';
    }

    /**
     * @param array  $facts
     * @param string $key
     *
     * @return bool false for anything that is not exactly true, so a fact the
     *              caller could not gather never reads as configured
     */
    private static function factFlag(array $facts, $key)
    {
        return isset($facts[$key]) && $facts[$key] === true;
    }
}
