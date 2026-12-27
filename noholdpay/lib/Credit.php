<?php
/**
 * How much to credit a PrestaShop order, given a verified payment.
 *
 * A state machine rather than one number, because the platform settles in
 * shapes that are wrong to credit identically, and the two failure directions
 * are both silent:
 *
 *   - Credit the quote for a merchant-accepted arbitrary underpayment and the
 *     order is marked paid for money nobody received, then every automation
 *     hanging off the paid state fires on it.
 *   - Credit only what arrived on a within-tolerance confirmation and the order
 *     never reaches a paid state, so it never ships, and every rounding-level
 *     underpayment becomes a manual write-off.
 *
 * Whatever this returns is written into an append-only ledger the platform
 * cannot reverse. `order_payment` has no delete path in core and the paid-state
 * transition burns a legal invoice number, so a wrong answer here is not a bug
 * that can be corrected by re-running anything.
 *
 * Every refusal answers the same way - record nothing, hold for a human - and
 * that is expressed structurally (one builder) rather than by four branches
 * that each have to remember to set `credit` false and `amount` null.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayCredit
{
    /** Exact, or an underpayment inside the merchant's configured tolerance. */
    const OUTCOME_FULL = 'FULL';

    /** More arrived than was quoted. The quote is credited, the surplus is not. */
    const OUTCOME_OVERPAID = 'OVERPAID';

    /** Nothing recorded. A human decides. */
    const OUTCOME_MANUAL_REVIEW = 'MANUAL_REVIEW';

    /** Substituted for any label that did not survive the format check. */
    const UNRECOGNISED = 'unrecognised';

    /**
     * The only two events that may move money.
     *
     * Routing is on the envelope event, never on a status field: an overpaid
     * payment reports its status as confirmed, so a status-keyed decision fires
     * the credit path twice for one order.
     */
    private static $settleEvents = ['payment.confirmed', 'payment.overpaid'];

    /**
     * Confirmation kinds that may pay an order.
     *
     * An ALLOWLIST. A blocklist that only rejected the one known bad value
     * would credit the full quote for any future confirmation kind the platform
     * introduces, sight unseen, and the first anyone would know of it is an
     * order shipped against money that never arrived.
     *
     * The empty string is a member because the field is nullable on the payment
     * object and is deliberately left unset on some settlement paths. An absent
     * value on a payment that has already passed re-verification carries no
     * evidence of an underpayment, so refusing it would hold every one of those
     * payments for a human forever.
     */
    private static $creditableConfirmationTypes = ['full', 'tolerance', ''];

    /**
     * Decide what may be recorded against the order set for this payment.
     *
     * Read keys:
     *   event                    envelope event, the routing fact
     *   quoted_amount            the snapshot taken before the API call
     *   confirmation_type        settlement shape, from the payment object
     *   display_amount_received  merchant-facing figures, optional
     *   display_overpaid_amount
     *   display_shortfall
     *
     * @param array $context
     *
     * @return array credit bool, amount ?string, outcome string, note string.
     *               `amount` is an explicit decimal string whenever `credit` is
     *               true, and null otherwise. It is never an empty string: an
     *               empty amount is read downstream as a sentinel meaning "the
     *               balance", which resolves at call time and can have moved
     *               since the quote was taken.
     *
     *               `amount` is the figure for the PAYMENT, not for one order.
     *               One cart can become several orders, and each of those is
     *               credited its own total. Passing this figure into a per-order
     *               call in that loop credits the whole quote once per sibling.
     */
    public static function resolve(array $context)
    {
        $event = self::wireString($context, 'event');

        // Checked FIRST so that "payment.underpaid records nothing" holds
        // unconditionally, rather than being contingent on fields read later.
        //
        // Two independent reasons it records nothing, both about PrestaShop
        // rather than about the amount. Entering any paid state loops the
        // order's invoices and, for every one still owing, fabricates a second
        // OrderPayment for the difference, settling it for money nobody sent.
        // And our transaction id is per-payment, so a later top-up arriving as
        // payment.confirmed carries the same id and our own duplicate guard
        // would skip the real credit. Partial recording needs a per-event
        // transaction id first; it is not a matter of passing a smaller number.
        if (!in_array($event, self::$settleEvents, true)) {
            if ($event === 'payment.underpaid') {
                return self::hold(
                    'NoHoldPay: less arrived than this order requires, so nothing was recorded '
                    . 'and the order was left unpaid. The funds are in your own wallet. Accept the '
                    . 'shortfall in your NoHoldPay dashboard, or wait for the customer to top up.'
                    . self::figures($context)
                );
            }

            return self::hold(
                'NoHoldPay: the event ' . self::label($event) . ' does not settle a payment, so '
                . 'nothing was recorded against this order.'
            );
        }

        $quoted = NoHoldPayMoney::normalise(
            array_key_exists('quoted_amount', $context) ? $context['quoted_amount'] : null
        );

        if ($quoted === null) {
            return self::hold(
                'NoHoldPay: this payment has no readable quote, so there is no amount that can '
                . 'safely be recorded. The order was NOT marked paid and needs manual review.'
            );
        }

        // A zero quote is refused rather than recorded as a harmless zero. If
        // the snapshot is zero while the order is not, recording zero and then
        // moving to a paid state hands the order to the invoice loop described
        // above, which invents the whole total as a second payment. Anything at
        // or below the smallest tracked unit is zero for this purpose.
        if (NoHoldPayMoney::cmp($quoted, '0') !== 1) {
            return self::hold(
                'NoHoldPay: the recorded quote for this payment is zero, which cannot be a real '
                . 'settlement. The order was NOT marked paid and needs manual review.'
            );
        }

        $raw = array_key_exists('confirmation_type', $context) ? $context['confirmation_type'] : null;

        // A value that is present but is not a string is NOT read as missing.
        // Missing means "this payment predates the field or the path does not
        // set it", which is evidence of nothing; a structured value there means
        // the wire contract changed under us, which is exactly the case the
        // allowlist exists to refuse. Booleans are the sharp edge: casting
        // false to a string produces the empty string, which is allowlisted.
        if ($raw !== null && !is_string($raw)) {
            return self::hold(self::unknownShapeNote(self::UNRECOGNISED, $context));
        }

        $confirmationType = $raw === null ? '' : $raw;

        // Deliberately not trimmed and deliberately case-sensitive. A padded or
        // recased value is not a kind we have read, and widening the match to
        // absorb it is how a future kind gets credited by accident.
        if (!in_array($confirmationType, self::$creditableConfirmationTypes, true)) {
            // A kind we do know, and still never credit: the merchant accepted
            // less than the quote, and only they know what to record for it.
            if ($confirmationType === 'manual') {
                return self::hold(
                    'NoHoldPay: you accepted this payment by hand (manual) although less arrived than this '
                    . 'order requires. The order was NOT marked paid. Record the amount you actually '
                    . 'received, then mark the order paid yourself.' . self::figures($context)
                );
            }

            return self::hold(self::unknownShapeNote(self::label($confirmationType), $context));
        }

        // Overpayment is identified by the EVENT, never by comparing amounts:
        // the payment object reports the amount that was invoiced, not the
        // amount that arrived, so an amount comparison here cannot see a
        // surplus at all. The quote is credited and the surplus is not - it
        // stays in the merchant's own wallet, and turning it into store credit
        // would hand a customer spendable value the merchant never agreed to.
        if ($event === 'payment.overpaid') {
            return [
                'credit' => true,
                'amount' => $quoted,
                'outcome' => self::OUTCOME_OVERPAID,
                'note' => 'NoHoldPay: more arrived than this order required. Only the order total was '
                    . 'recorded. The surplus is in your own wallet and was not turned into store credit.'
                    . self::figures($context),
            ];
        }

        $note = 'NoHoldPay: payment confirmed. The order total was recorded against this order.';
        if ($confirmationType === 'tolerance') {
            $note .= ' It settled within the underpayment tolerance configured in your NoHoldPay '
                . 'dashboard, so a small shortfall was absorbed.';
        }

        // The platform fee is not subtracted from what is recorded. It is taken
        // from the merchant's prepaid balance, not from this settlement, so
        // netting it out here would understate revenue in every report the
        // merchant runs. Any fee figure in the context is read by nothing.
        return [
            'credit' => true,
            'amount' => $quoted,
            'outcome' => self::OUTCOME_FULL,
            'note' => $note . self::figures($context),
        ];
    }

    /**
     * The one shape every refusal takes.
     *
     * Written once so that "a refusal records nothing" is a property of the
     * class rather than something four separate branches each remember.
     *
     * @param string $note
     *
     * @return array
     */
    private static function hold($note)
    {
        return [
            'credit' => false,
            'amount' => null,
            'outcome' => self::OUTCOME_MANUAL_REVIEW,
            'note' => (string) $note,
        ];
    }

    /**
     * @param string $shape already passed through label()
     * @param array  $context
     *
     * @return string
     */
    private static function unknownShapeNote($shape, array $context)
    {
        return 'NoHoldPay: this payment settled in a way this module does not recognise (' . $shape
            . '), which includes a shortfall accepted by hand. The order was NOT marked paid. '
            . 'Record the amount you actually received, then mark the order paid yourself.'
            . self::figures($context);
    }

    /**
     * Merchant-facing figures, appended to a note when they exist.
     *
     * Only the display companions are read. Crypto is transmitted in the
     * smallest unit, so the raw field for a Bitcoin payment of about eight
     * dollars reads as thirteen thousand coins, and the decimal count lives on
     * the coin record where nothing here can see it. When the companion is
     * absent the figure is omitted entirely; there is no fallback.
     *
     * @param array $context
     *
     * @return string leading space included, or the empty string
     */
    private static function figures(array $context)
    {
        $labels = NoHoldPayEvents::figureCaptions([
            'display_amount_received',
            'display_overpaid_amount',
            'display_shortfall',
        ]);
        $bits = [];

        foreach ($labels as $key => $caption) {
            $value = self::wireString($context, $key);
            if ($value !== '') {
                $bits[] = $caption . ': ' . $value;
            }
        }

        if (count($bits) === 0) {
            return '';
        }

        return ' ' . implode('. ', $bits) . '.';
    }

    /**
     * A wire value safe to drop into a merchant-facing sentence.
     *
     * The caller escapes at the rendering boundary, but a note is also read in
     * logs and mail where nothing escapes anything, so an unexpected value is
     * replaced rather than carried.
     *
     * Anchored \A..\z, never ^..$. PCRE's $ also matches before a final
     * newline, so "tolerance\n" satisfies ^[A-Za-z0-9_.:-]{1,64}$ and is
     * returned verbatim - putting a newline into an order note, a mail body and
     * a log line, all read by a human deciding what to do about money, and none
     * of which escape anything. The value reaches here straight off the decoded
     * payment object.
     *
     * @param string $value
     *
     * @return string
     */
    private static function label($value)
    {
        $value = (string) $value;
        if ($value === '' || !preg_match('/\A[A-Za-z0-9_.:-]{1,64}\z/', $value)) {
            return self::UNRECOGNISED;
        }

        return $value;
    }

    /**
     * Read one wire value off the decoded payload as a string.
     *
     * Anything absent is missing. A JSON null or a nested object reaching a
     * string cast raises a conversion notice on modern PHP, and a notice
     * printed on the callback endpoint corrupts the response body the platform
     * parses. This mirrors the rule the rest of the module applies to wire
     * reads; it does not decide anything on its own, and the one field where a
     * non-scalar must REFUSE rather than be read as missing is handled at its
     * own call site instead.
     *
     * Floats are missing too, not cast. Two of the three fields read through
     * here are display companions - merchant-facing money - and (string) on a
     * float is governed by the `precision` ini setting, which is the exact
     * dependency the money layer exists to keep off this path. The platform
     * serialises every one of these as a JSON string, so a float means the body
     * is not what we think it is, and a merchant-visible crypto figure is
     * omitted entirely when its display companion is absent rather than
     * reconstructed from the raw field.
     *
     * Booleans go with them: (string) true is '1', which reads as a perfectly
     * plausible amount in a note a human is about to act on.
     *
     * @param array  $context
     * @param string $key
     *
     * @return string
     */
    private static function wireString(array $context, $key)
    {
        if (!isset($context[$key])) {
            return '';
        }

        $value = $context[$key];
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }

        return '';
    }
}
