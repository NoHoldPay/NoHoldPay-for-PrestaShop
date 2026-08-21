<?php
/**
 * The rules behind the four surfaces a person actually sees.
 *
 * The checkout option, the "waiting for confirmations" panel, the front-office
 * resume link and the back-office order panel are all thin renderers. Every
 * decision they make lives here, where it can be exercised with nothing but
 * PHP: whether the method is offered at all, whether a buyer may be sent back
 * to a live checkout, which stage a payment is at, and which crypto figures may
 * be shown.
 *
 * THREE OF THESE RULES ARE LOAD-BEARING RATHER THAN COSMETIC.
 *
 * 1. The availability gate is what decides that a shop which cannot record a
 *    payment does not take one. A missing webhook secret is the sharp case: the
 *    checkout would work perfectly and the confirmation could never be credited,
 *    so the method is withdrawn instead. Returning an empty list makes core
 *    UNSET this module from the payment step entirely - the merchant sees no
 *    NoHoldPay method rather than a broken one, and no buyer is told anything,
 *    which is why the configuration page enumerates every one of these reasons.
 *
 * 2. The resume link is an address a buyer sends real money to. It is only ever
 *    the stored checkout_url, and only after its SCHEME has been proven http or
 *    https - escaping alone leaves a javascript: href harmless in the markup and
 *    perfectly functional when clicked. It is withdrawn the moment the payment
 *    is settled, closed or past its expiry, because a live-looking link to a
 *    dead checkout is how a buyer pays into nothing.
 *
 * 3. Crypto figures come only from the display_ companions the API sends beside
 *    each raw field, and a figure whose companion is absent is OMITTED. Crypto
 *    amounts travel in the smallest unit, so a Bitcoin payment worth about eight
 *    dollars carries a raw amount of 13300 satoshi and rendering it unconverted
 *    reads as 13,300 BTC. The decimal count lives on the coin record where
 *    nothing here can see it, so there is no safe fallback - only omission. The
 *    refunded event is the live trap: it carries the raw figure with no
 *    companion at all.
 *
 * Every sentence in this file is English ASCII with no markup. The pure layer
 * has no translator, and these sentences are chosen by branches the suite has to
 * be able to exercise. The caller escapes at the sink.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPaySurfaces
{
    // -----------------------------------------------------------------------
    // Why the checkout does or does not offer the method
    // -----------------------------------------------------------------------

    /** Nothing refused it. */
    const OFFERED = '';

    /** The module row is off for this shop. */
    const NOT_OFFERED_INACTIVE = 'inactive';

    /** No API key, or one whose prefix names neither mode. */
    const NOT_OFFERED_NO_API_KEY = 'no_api_key';

    /**
     * No webhook secret.
     *
     * Without it a confirmed payment can never be credited, so the method is
     * withdrawn rather than used to take money this shop could not record.
     */
    const NOT_OFFERED_NO_WEBHOOK_SECRET = 'no_webhook_secret';

    /** The awaiting order status could not be resolved, so an order has nowhere to go. */
    const NOT_OFFERED_NO_AWAITING_STATUS = 'no_awaiting_status';

    /**
     * The module's own tables could not be proven to carry their keys.
     *
     * The redirect controller refuses on the same fact, so offering the method
     * here would send every buyer who picked it straight back to the payment
     * step with a neutral apology.
     */
    const NOT_OFFERED_SCHEMA = 'schema_unverified';

    /** The cart total could not be read as an amount. */
    const NOT_OFFERED_NO_QUOTE = 'no_quote';

    /** Under the floor the merchant configured. */
    const NOT_OFFERED_BELOW_MINIMUM = 'below_minimum';

    // -----------------------------------------------------------------------
    // Why a buyer may not be sent back to the hosted checkout
    // -----------------------------------------------------------------------

    /** Nothing refused it. */
    const RESUME_OK = '';

    /** Already settled by this module. */
    const RESUME_APPLIED = 'applied';

    /** The payment closed out. */
    const RESUME_TERMINAL = 'terminal';

    /** The order was paid, by this module or by anything else. */
    const RESUME_ORDER_PAID = 'order_paid';

    /** No address, or one whose scheme is not http or https. */
    const RESUME_NO_CHECKOUT_URL = 'no_checkout_url';

    /** The expiry could not be read, so the link cannot be bounded in time. */
    const RESUME_EXPIRY_UNREADABLE = 'expiry_unreadable';

    /** Past its expiry. */
    const RESUME_EXPIRED = 'expired';

    // -----------------------------------------------------------------------
    // Where a payment has got to
    // -----------------------------------------------------------------------

    /** Nothing has been seen on the blockchain yet. */
    const STAGE_WAITING = 'waiting';

    /** Seen, waiting for confirmations. */
    const STAGE_CONFIRMING = 'confirming';

    /** Less arrived than the order requires. */
    const STAGE_UNDERPAID = 'underpaid';

    /** Recorded against the order. */
    const STAGE_PAID = 'paid';

    /** The payment window closed with nothing recorded. */
    const STAGE_EXPIRED = 'expired';

    /** Cancelled, failed, refunded or reversed. */
    const STAGE_CLOSED = 'closed';

    // -----------------------------------------------------------------------
    // Why the confirmation landing refused a request
    // -----------------------------------------------------------------------

    /** Nothing refused it. */
    const CONFIRM_OK = '';

    /** No usable cart id in the request. */
    const CONFIRM_NO_CART = 'no_cart';

    /** No usable key in the request. */
    const CONFIRM_NO_KEY = 'no_key';

    /** The key does not belong to that cart. */
    const CONFIRM_KEY_MISMATCH = 'key_mismatch';

    /** Longest row identifier considered at all. Both are unsigned int columns. */
    const MAX_ID_DIGITS = 10;

    /** Longest crypto figure echoed into a panel. */
    const MAX_FIGURE = 64;

    /**
     * The statuses this module stamps when a payment closes out unpaid.
     *
     * `confirmed` and `overpaid` are deliberately absent - both mean money was
     * recorded, and they read as the paid stage rather than as a closed one.
     *
     * @return string[]
     */
    public static function closedStatuses()
    {
        return array('cancelled', 'failed', 'refunded', 'expired_reorged');
    }

    /**
     * The statuses that mean this module recorded the money.
     *
     * @return string[]
     */
    public static function paidStatuses()
    {
        return array('confirmed', 'overpaid');
    }

    // -----------------------------------------------------------------------
    // Availability
    // -----------------------------------------------------------------------

    /**
     * Why this cart is not offered the payment method, or the empty string.
     *
     * Recognised facts, all failing closed when absent:
     *
     *   module_active      bool   the module row is on for this shop
     *   api_key            string as stored
     *   webhook_secret     string as stored
     *   awaiting_state_id  int    the resolved awaiting order status
     *   schema_ok          bool   the module tables were proven current
     *   amount             mixed  the cart total, as a decimal string
     *   minimum_total      mixed  the configured floor, as stored
     *
     * The order is cheapest first, and that is not only about speed: a shop with
     * no API key never reaches the fact that costs a database read.
     *
     * @param array $facts
     *
     * @return string one of the NOT_OFFERED_ constants, empty when offered
     */
    public static function availabilityRefusal(array $facts)
    {
        if (self::fact($facts, 'module_active') !== true) {
            return self::NOT_OFFERED_INACTIVE;
        }

        // The prefix is the only thing that decides live or test, here and on
        // the platform, so a key that names neither is no key at all.
        if (NoHoldPayApi::keyMode(self::factString($facts, 'api_key')) === null) {
            return self::NOT_OFFERED_NO_API_KEY;
        }

        if (trim(self::factString($facts, 'webhook_secret')) === '') {
            return self::NOT_OFFERED_NO_WEBHOOK_SECRET;
        }

        if (self::factInt($facts, 'awaiting_state_id') < 1) {
            return self::NOT_OFFERED_NO_AWAITING_STATUS;
        }

        if (self::fact($facts, 'schema_ok') !== true) {
            return self::NOT_OFFERED_SCHEMA;
        }

        $amount = array_key_exists('amount', $facts) ? $facts['amount'] : null;
        if (!NoHoldPayMoney::isAmount($amount)) {
            return self::NOT_OFFERED_NO_QUOTE;
        }

        $minimum = array_key_exists('minimum_total', $facts) ? $facts['minimum_total'] : null;
        if (NoHoldPayCheckout::belowMinimum($amount, $minimum)) {
            return self::NOT_OFFERED_BELOW_MINIMUM;
        }

        return self::OFFERED;
    }

    /**
     * @param array $facts
     *
     * @return bool
     */
    public static function isOffered(array $facts)
    {
        return self::availabilityRefusal($facts) === self::OFFERED;
    }

    // -----------------------------------------------------------------------
    // Resuming a payment
    // -----------------------------------------------------------------------

    /**
     * Why this buyer may not be sent back to the hosted checkout.
     *
     * The expiry test here is STRICTER than the one the redirect controller
     * reuses a payment under, and deliberately so. That one allows a long grace
     * after the expiry, because its question is whether a SECOND payment may be
     * minted beside a first that a late transaction could still revive. This
     * question is different: it is whether to put a link in front of a buyer
     * inviting them to send money now. Past the expiry the hosted checkout no
     * longer takes a fresh payment, so the honest answer is to withdraw the link
     * rather than lead them to a page that will refuse them.
     *
     * @param array $row      a noholdpay_payment row
     * @param mixed $orderPaid has the order already been paid, by anything
     * @param mixed $now      unix timestamp
     *
     * @return string one of the RESUME_ constants, empty when the link may show
     */
    public static function resumeRefusal(array $row, $orderPaid, $now)
    {
        if ($orderPaid === true) {
            return self::RESUME_ORDER_PAID;
        }
        if (self::stamped($row, 'applied_at')) {
            return self::RESUME_APPLIED;
        }
        if (NoHoldPayCheckout::isTerminalStatus(self::rowString($row, 'status'))) {
            return self::RESUME_TERMINAL;
        }

        if (self::resumeUrl($row) === '') {
            return self::RESUME_NO_CHECKOUT_URL;
        }

        $expiry = NoHoldPayCheckout::expiryTimestamp(self::rowString($row, 'expires_at'));
        if ($expiry === null) {
            return self::RESUME_EXPIRY_UNREADABLE;
        }
        if ((int) $now > $expiry) {
            return self::RESUME_EXPIRED;
        }

        return self::RESUME_OK;
    }

    /**
     * @param array $row
     * @param mixed $orderPaid
     * @param mixed $now
     *
     * @return bool
     */
    public static function mayResume(array $row, $orderPaid, $now)
    {
        return self::resumeRefusal($row, $orderPaid, $now) === self::RESUME_OK;
    }

    /**
     * The address the resume link points at.
     *
     * The stored one, verbatim, and only when it parses as http or https. It is
     * never rebuilt from a hostname of ours: a rebuilt address is one we guessed
     * and the buyer sends real money to it.
     *
     * @param array $row
     *
     * @return string '' when there is nothing safe to link to
     */
    public static function resumeUrl(array $row)
    {
        $url = self::rowString($row, 'checkout_url');
        if ($url === '' || !NoHoldPayUrl::isHttpUrl($url)) {
            return '';
        }

        return $url;
    }

    // -----------------------------------------------------------------------
    // Stage
    // -----------------------------------------------------------------------

    /**
     * Where this payment has got to, in the terms a person needs.
     *
     * Two sources, because neither is complete on its own. This module's own
     * status column is written at creation and then only when a payment CLOSES,
     * so it never says "confirming". The order's status carries that, because
     * the pre-confirmation events move the order and record nothing else. The
     * caller passes whichever of this module's four order statuses the order is
     * in, or the empty string.
     *
     * @param array $row       a noholdpay_payment row
     * @param mixed $stateKey  one of the NoHoldPayStates keys, or ''
     * @param mixed $orderPaid has the order been paid, by anything
     * @param mixed $now       unix timestamp
     *
     * @return string one of the STAGE_ constants
     */
    public static function stageFor(array $row, $stateKey, $orderPaid, $now)
    {
        $status = strtolower(trim(self::rowString($row, 'status')));

        if ($orderPaid === true
            || self::stamped($row, 'applied_at')
            || in_array($status, self::paidStatuses(), true)
        ) {
            return self::STAGE_PAID;
        }

        if (in_array($status, self::closedStatuses(), true)) {
            return self::STAGE_CLOSED;
        }

        if ($stateKey === NoHoldPayStates::UNDERPAID) {
            return self::STAGE_UNDERPAID;
        }
        if ($stateKey === NoHoldPayStates::CONFIRMING) {
            return self::STAGE_CONFIRMING;
        }

        if (self::stamped($row, 'expired_at')) {
            return self::STAGE_EXPIRED;
        }

        $expiry = NoHoldPayCheckout::expiryTimestamp(self::rowString($row, 'expires_at'));
        if ($expiry !== null && (int) $now > $expiry) {
            return self::STAGE_EXPIRED;
        }

        return self::STAGE_WAITING;
    }

    /**
     * The one line a MERCHANT reads to find out whether they were paid.
     *
     * Separate from stageTitle, which is written for the buyer and says things
     * like "waiting for your payment" - a sentence that is addressed to the
     * wrong person on an order screen. A merchant opening an order asks one
     * question, so every answer here leads with the answer to it rather than
     * with a description of where the payment has got to.
     *
     * Short on purpose. This is rendered as the heading of the panel, above
     * everything else, and a heading long enough to wrap stops reading as an
     * answer.
     *
     * @param mixed $stage
     *
     * @return string
     */
    public static function merchantAnswer($stage)
    {
        $answers = array(
            self::STAGE_WAITING => 'Not paid yet',
            self::STAGE_CONFIRMING => 'Seen on the blockchain, waiting for confirmations',
            self::STAGE_UNDERPAID => 'Underpaid',
            self::STAGE_PAID => 'Paid',
            self::STAGE_EXPIRED => 'Not paid, the payment window closed',
            self::STAGE_CLOSED => 'Not paid, this payment was closed',
        );

        return isset($answers[$stage]) ? $answers[$stage] : 'Payment status unknown';
    }

    /**
     * A short caption for a stage.
     *
     * @param mixed $stage
     *
     * @return string
     */
    public static function stageTitle($stage)
    {
        $titles = array(
            self::STAGE_WAITING => 'Waiting for your payment',
            self::STAGE_CONFIRMING => 'Payment seen, waiting for confirmations',
            self::STAGE_UNDERPAID => 'Part of the amount arrived',
            self::STAGE_PAID => 'Payment received',
            self::STAGE_EXPIRED => 'The payment window closed',
            self::STAGE_CLOSED => 'This payment was closed',
        );

        return isset($titles[$stage]) ? $titles[$stage] : 'Payment status';
    }

    /**
     * What the buyer is told at each stage.
     *
     * Neutral throughout. None of these names a fault of the store, because a
     * public page is not where a shop's configuration is discussed, and every
     * one of them says plainly what happens next.
     *
     * @param mixed $stage
     *
     * @return string
     */
    public static function buyerGuidance($stage)
    {
        if ($stage === self::STAGE_CONFIRMING) {
            return 'Your payment has been seen on the blockchain and is waiting for confirmations.'
                . ' This usually takes a few minutes. You do not need to pay again, and you can close'
                . ' this page. We will email you when the order is confirmed.';
        }
        if ($stage === self::STAGE_UNDERPAID) {
            return 'Less arrived than this order needs, so it is not paid yet. If you meant to send the'
                . ' rest, use the payment page again. The store will be in touch if anything is needed'
                . ' from you.';
        }
        if ($stage === self::STAGE_PAID) {
            return 'Your payment has been received and recorded against this order. Nothing further is'
                . ' needed from you.';
        }
        if ($stage === self::STAGE_EXPIRED) {
            return 'The payment window for this order has closed. If you sent a payment near the end of'
                . ' it, it can still arrive, so give it a little longer before you try again. Contact'
                . ' the store if you are unsure.';
        }
        if ($stage === self::STAGE_CLOSED) {
            return 'This payment is closed and nothing more can be paid against it. Contact the store if'
                . ' you think that is wrong.';
        }

        return 'Your order is placed and is waiting for your payment. Nothing has arrived yet. Use the'
            . ' payment page to pay, and keep this order reference for any question you send the store.';
    }

    /**
     * What the resume link says at each stage.
     *
     * It has to agree with the guidance printed beside it. The panel that tells
     * a buyer "your payment has been seen, you do not need to pay again" cannot
     * carry a button that says "pay for this order" - between them they say the
     * money is both received and owed, and the buyer resolves that by paying
     * twice.
     *
     * The link itself is still offered at those stages, and deliberately. An
     * underpaid order is topped up at the same address, and a payment that is
     * confirming is one a buyer may reasonably want to look at.
     *
     * @param mixed $stage
     *
     * @return string
     */
    public static function resumeLabel($stage)
    {
        if ($stage === self::STAGE_CONFIRMING) {
            return 'Open the payment page';
        }
        if ($stage === self::STAGE_UNDERPAID) {
            return 'Send the rest of the payment';
        }

        return 'Pay for this order';
    }

    // -----------------------------------------------------------------------
    // Crypto figures
    // -----------------------------------------------------------------------

    /**
     * The crypto figures a panel may show, from a payment object or a webhook
     * data object.
     *
     * ONLY the display companions are read, and a figure whose companion is
     * absent is left out entirely. See the file header for why there is no
     * fallback to the raw field, and why the refunded event is the case that
     * proves it: it carries the raw figure and no companion at all, so this
     * answers an empty list for it rather than a number six orders of magnitude
     * out.
     *
     * Fiat figures are not here. They have no companion, need none, and are
     * rendered by the caller straight from the stored snapshot.
     *
     * @param array $payment
     *
     * @return array caption to value, in a fixed order, empty when there is
     *               nothing safe to show
     */
    public static function displayFigures(array $payment)
    {
        $labels = NoHoldPayEvents::figureCaptions(array(
            'display_amount',
            'display_amount_received',
            'display_overpaid_amount',
            'display_shortfall',
        ));

        $out = array();
        foreach ($labels as $key => $caption) {
            if (!isset($payment[$key])) {
                continue;
            }
            // Strings and integers only. A float renders with whatever the
            // precision setting says, and a boolean true renders as 1, which
            // reads as a perfectly plausible figure in a panel a merchant is
            // about to act on.
            if (!is_string($payment[$key]) && !is_int($payment[$key])) {
                continue;
            }

            $value = NoHoldPayEvents::wireString($payment[$key], self::MAX_FIGURE);
            if ($value !== '') {
                $out[$caption] = $value;
            }
        }

        return $out;
    }

    // -----------------------------------------------------------------------
    // The confirmation landing
    // -----------------------------------------------------------------------

    /**
     * A row identifier a request carries.
     *
     * Refused rather than cast. (int) 'abc' is 0 and (int) '12abc' is 12, and
     * both would send a controller looking up a row nobody named. Used for the
     * cart id the confirmation landing reads and for the order id the
     * back-office panel's action reads, which is one rule rather than two that
     * can drift.
     *
     * An array reaching a bare (int) cast is a warning on modern PHP, and a
     * warning printed before PrestaShop opens its output buffer sends headers.
     *
     * @param mixed $value
     *
     * @return int 0 when there is nothing usable
     */
    public static function requestId($value)
    {
        if (is_int($value)) {
            return $value > 0 ? $value : 0;
        }
        if (!is_string($value)) {
            return 0;
        }

        $value = trim($value);
        if (preg_match('/\A[0-9]{1,' . self::MAX_ID_DIGITS . '}\z/', $value) !== 1) {
            return 0;
        }

        return (int) $value > 0 ? (int) $value : 0;
    }

    /**
     * The cart secure key a request carries.
     *
     * A cart's secure key is a 32-character hex digest, so anything else is not
     * one and is refused before it can be compared.
     *
     * @param mixed $value
     *
     * @return string '' when there is nothing usable
     */
    public static function confirmKey($value)
    {
        if (!is_string($value)) {
            return '';
        }

        $value = trim($value);

        return preg_match('/\A[a-fA-F0-9]{32}\z/', $value) === 1 ? $value : '';
    }

    /**
     * Why the confirmation landing may not act on this request.
     *
     * The key is compared with hash_equals against the one on the cart itself.
     * An empty expected key REFUSES rather than matches: hash_equals('', '') is
     * true, so a cart that could not be read would otherwise admit a request
     * carrying nothing at all.
     *
     * @param mixed $idCart
     * @param mixed $key
     * @param mixed $expectedKey
     *
     * @return string one of the CONFIRM_ constants, empty when the request is good
     */
    public static function confirmRefusal($idCart, $key, $expectedKey)
    {
        if (self::requestId($idCart) < 1) {
            return self::CONFIRM_NO_CART;
        }

        $key = self::confirmKey($key);
        if ($key === '') {
            return self::CONFIRM_NO_KEY;
        }

        $expected = self::confirmKey($expectedKey);
        if ($expected === '' || !hash_equals($expected, $key)) {
            return self::CONFIRM_KEY_MISMATCH;
        }

        return self::CONFIRM_OK;
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * @param array $facts
     * @param mixed $key
     *
     * @return mixed null when absent
     */
    private static function fact(array $facts, $key)
    {
        return array_key_exists($key, $facts) ? $facts[$key] : null;
    }

    /**
     * @param array $facts
     * @param mixed $key
     *
     * @return string
     */
    private static function factString(array $facts, $key)
    {
        $value = self::fact($facts, $key);

        return is_string($value) ? $value : '';
    }

    /**
     * @param array $facts
     * @param mixed $key
     *
     * @return int
     */
    private static function factInt(array $facts, $key)
    {
        $value = self::fact($facts, $key);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]{1,18}\z/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return 0;
    }

    /**
     * Has this DATETIME column actually been stamped?
     *
     * A zero date is NOT a stamp. MySQL accepts one under the empty sql_mode a
     * default merchant host runs, and reading it as a real instant would report
     * an unpaid order as paid on the one panel a buyer reads to find out.
     *
     * @param array $row
     * @param mixed $key
     *
     * @return bool
     */
    private static function stamped(array $row, $key)
    {
        $value = trim(self::rowString($row, $key));

        return $value !== '' && strpos($value, '0000-00-00') !== 0;
    }

    /**
     * Read one column off a stored row as a string.
     *
     * Floats and booleans are refused rather than cast, exactly as the checkout
     * layer refuses them: a float's string form is governed by the precision ini
     * setting, and (string) true is '1', which reads as a plausible identifier.
     * Anything unreadable comes back empty, and empty routes to a refusal at
     * every call site here.
     *
     * @param array $row
     * @param mixed $key
     *
     * @return string
     */
    private static function rowString(array $row, $key)
    {
        if (!is_string($key) || !isset($row[$key])) {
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
}
