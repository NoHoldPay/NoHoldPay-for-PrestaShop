<?php
/**
 * Every decision the redirect path makes, with no PrestaShop in any of them.
 *
 * The controller next door owns the order of operations and the two things only
 * PrestaShop can do - create the order, and read what it created. Everything
 * that is a JUDGEMENT lives here: what reference to send, whether a stored
 * payment may be handed back to the buyer, whether a payment the platform
 * already holds may be adopted, how many times one cart may mint, and what the
 * create-payment body looks like. A judgement reachable only through a live shop
 * is a judgement nothing can test, and each of these decides whether a buyer is
 * sent to a checkout that can settle, to one that cannot, or to a second live
 * address for an order they may already have paid.
 *
 * THREE RULES IN HERE ARE FUND-SAFETY RULES RATHER THAN POLICY.
 *
 * 1. A reference is compared as a STRING, through hash_equals, never as a
 *    number. (int) 'ps-a1b2c3d4-42' is 0, so an integer comparison collapses
 *    every reference in the system to 0 === 0 and matches all of them. The
 *    install token exists for the same reason from the other direction: two
 *    shops sharing one API key both number a cart 42, and without the token one
 *    shop's conflict recovery adopts the other shop's payment.
 *
 * 2. Reuse is refused unless the stored row can be BOUNDED IN TIME. A payment
 *    stays payable for a late-grace window after its own clock runs out, so a
 *    row whose expiry cannot be read is a row that might still be collecting
 *    money at an address we would be minting a second one alongside.
 *
 * 3. Adoption requires the exact reference we sent, and a price that still
 *    matches what would be quoted now. The reason a payment is being re-quoted
 *    may be that the amount changed, and handing back the old checkout in that
 *    case sends the buyer to precisely the stale price the re-quote existed to
 *    replace.
 *
 * Every predicate answers with a REASON rather than a bool. The controller logs
 * it, the suite pins each conjunct failing on its own, and one of the reasons -
 * a row that is reusable in every respect except that no PrestaShop order names
 * it - is not a refusal at all but an instruction to finish the job.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayCheckout
{
    /**
     * How long after its own expiry a payment is still treated as live.
     *
     * The real window is per-chain, tunable on the platform side, and exposed by
     * no endpoint, so this is a deliberately generous fixed value. Minting
     * inside it would give one cart two simultaneously payable addresses, and a
     * buyer who pays the older one has sent real money to an address nothing is
     * watching for that order.
     */
    const GRACE_SECONDS = 43200;

    /**
     * Create calls allowed against one cart, ever.
     *
     * ATTEMPTS, not stored rows. A create that fails stores nothing, so counting
     * rows leaves the path unbounded against a crawler walking cart URLs, and
     * every attempt holds capacity against the merchant's in-flight limit and on
     * some chains consumes a per-payment reference from a small pool.
     */
    const MAX_MINT_ATTEMPTS = 12;

    /**
     * Create calls allowed in ONE request, which is a different bound from the
     * one above and exists for a different reason.
     *
     * The cart budget stops a crawler minting without end. This stops one buyer
     * spending that whole budget in a single request: a conflict this shop
     * cannot adopt escalates to the next reference and calls again, each call
     * bounded by the client's own timeouts but all of them made while the cart
     * lock is held. Left unbounded, a platform answering slowly and conflicting
     * on every reference would hold that lock past the request's own execution
     * limit, and a request killed by that limit runs no finally block, so the
     * lock would sit held until the database connection closed.
     *
     * Nothing is lost by stopping early. The budget is per cart, so what this
     * request did not spend is still there for the next one, and a re-quote in
     * between is the thing most likely to make the conflict adoptable.
     */
    const MAX_CREATE_CALLS_PER_REQUEST = 4;

    /** Bytes of entropy behind the per-install token. */
    const INSTALL_TOKEN_BYTES = 4;

    /** Hex characters the token is rendered as. */
    const INSTALL_TOKEN_LENGTH = 8;

    /** Leading marker on every reference this module sends. */
    const ORDER_ID_PREFIX = 'ps-';

    /** Matches the order_id column, which is what has to hold the value. */
    const MAX_ORDER_ID_BYTES = 96;

    /** The platform's own cap on the description field. */
    const DESCRIPTION_MAX_BYTES = 200;

    /** Longest customer_email the platform will take. */
    const MAX_EMAIL_BYTES = 254;

    /** Enough coin pairs for any real group, and a bound on a tampered one. */
    const MAX_TOKENS = 64;

    /**
     * The orders table validates its payment-method column with a pattern that
     * refuses the three bracket characters and, because the pattern carries the
     * unicode modifier, refuses invalid UTF-8 outright. The column is 255 bytes.
     * Every state change re-validates the whole order object, so a name that
     * fails this is not a cosmetic problem: it makes every later transition on
     * that order refuse.
     */
    const MAX_PAYMENT_METHOD_BYTES = 255;

    /**
     * What the buyer is told when the shop cannot offer crypto at all.
     *
     * Buyer-facing copy lives in this layer, in English, for the same reason the
     * verification layer's explanations do: it is decided by rules the suite has
     * to be able to exercise, and the pure layer has no translator. Naming the
     * store's actual fault here would leak operational detail onto a public page
     * and read as a broken shop, so the exact cause goes to the log and to the
     * merchant's own surfaces instead.
     */
    const BUYER_UNAVAILABLE = 'Crypto payment is not available on this store right now.'
        . ' Please choose another payment method.';

    /** Another request is already preparing this same cart. */
    const BUYER_BUSY = 'This order is already being prepared for payment.'
        . ' Please wait a moment and try again.';

    /** The cart total is under the floor the merchant configured. */
    const BUYER_BELOW_MINIMUM = 'Crypto payment is not available for an amount this small.'
        . ' Please choose another payment method.';

    /** Longest timestamp string considered at all. */
    const MAX_TIMESTAMP_BYTES = 64;

    /** Nothing refused it. */
    const REFUSAL_NONE = '';

    /** Already settled. Handing this back sends the buyer to a paid order. */
    const REFUSAL_APPLIED = 'applied';

    /** The payment closed out. */
    const REFUSAL_TERMINAL = 'terminal';

    /** No platform payment id, so nothing a webhook could ever name. */
    const REFUSAL_NO_PAYMENT_ID = 'no_payment_id';

    /** No address to send the buyer to. */
    const REFUSAL_NO_CHECKOUT_URL = 'no_checkout_url';

    /** The stored key mode is not the mode the configured key is in. */
    const REFUSAL_MODE = 'mode';

    /** The quote is denominated in something else now. */
    const REFUSAL_CURRENCY = 'currency';

    /** The quote is a different figure now. */
    const REFUSAL_AMOUNT = 'amount';

    /** The expiry could not be read, so the row cannot be bounded in time. */
    const REFUSAL_EXPIRY_UNREADABLE = 'expiry_unreadable';

    /** Past its expiry plus the late-grace window. */
    const REFUSAL_EXPIRED = 'expired';

    /** The candidate is not the reference this shop sent. */
    const REFUSAL_ORDER_ID = 'order_id';

    /**
     * Live and correctly priced, but no PrestaShop order names it.
     *
     * NOT a refusal to the caller. Five core paths leave validateOrder having
     * created no order at all, and the row that records the link is written
     * afterwards, so this is the shape a payment takes when the platform side
     * succeeded and the shop side did not. Minting a second payment for it would
     * leave the first one live and payable. The controller finishes the job
     * instead: it creates the order against THIS payment and links it.
     */
    const REFUSAL_NO_ORDER = 'no_order';

    /**
     * Statuses that close a payment out.
     *
     * `expired` is deliberately absent. A transaction inside the chain's late
     * grace window revives an expired payment, so the bound that matters is the
     * expiry plus the grace window, and treating the status as terminal would
     * mint a second payment while the first is still collecting. `underpaid` is
     * absent for the same shape of reason: a top-up confirms it, and the address
     * the buyer already has is the one they must top up.
     *
     * `overpaid` is ours rather than the platform's - the platform reports an
     * overpaid payment as confirmed - and it is here because a row carrying it
     * has been settled by this module.
     *
     * WRITTEN OUT, and deliberately NOT derived from the event table, even
     * though the reconciler's own terminal list is and the two answer the same
     * six values today. They are two different vocabularies that happen to
     * overlap. This one is asked about a status read straight off a PLATFORM
     * payment object during adoption, so it has to answer for values the event
     * table cannot enumerate: `overpaid` is in this list precisely because the
     * platform never emits it, and platform statuses the platform does emit but
     * no event of ours mirrors have to be answerable here too. The reconciler's
     * list is asked only about a value this module wrote into its own column,
     * where deriving from the event table is exactly right. Deriving this one
     * from that table would couple a platform-vocabulary question to our own
     * event map, and the failure would be silent in the direction that costs
     * money: a status the platform adds and we have not caught up with would
     * stop being treatable as closed, so a settled payment could be minted
     * alongside. The normalisation differs for the same reason - this trims and
     * lowercases because it is reading a wire value, the reconciler compares
     * exactly because it is reading a column we wrote.
     *
     * @return string[]
     */
    public static function terminalStatuses()
    {
        return array('confirmed', 'overpaid', 'cancelled', 'failed', 'refunded', 'expired_reorged');
    }

    /**
     * @param mixed $status
     *
     * @return bool
     */
    public static function isTerminalStatus($status)
    {
        if (!is_string($status)) {
            return false;
        }

        return in_array(strtolower(trim($status)), self::terminalStatuses(), true);
    }

    // -----------------------------------------------------------------------
    // The reference
    // -----------------------------------------------------------------------

    /**
     * @param mixed $value
     *
     * @return bool
     */
    public static function isInstallToken($value)
    {
        if (!is_string($value)) {
            return false;
        }

        // Anchored \A..\z, never ^..$. PCRE's $ also matches immediately before
        // a final newline, so a token carrying one would pass a ^..$ form and
        // then be concatenated into an outbound reference.
        return (bool) preg_match('/\A[0-9a-f]{' . self::INSTALL_TOKEN_LENGTH . '}\z/', $value);
    }

    /**
     * Render random bytes as the per-install token.
     *
     * Hex rather than base64, because the value is stored in the configuration
     * table and travels inside a reference, and hex is a fixed point under the
     * shop's sanitizer while base64 is not.
     *
     * @param mixed $bytes
     *
     * @return string|null null when the caller could not produce enough entropy
     */
    public static function installTokenFromBytes($bytes)
    {
        if (!is_string($bytes) || strlen($bytes) !== self::INSTALL_TOKEN_BYTES) {
            return null;
        }

        $token = bin2hex($bytes);

        return self::isInstallToken($token) ? $token : null;
    }

    /**
     * The reference sent to the platform for one cart on one attempt.
     *
     * Attempt 1 is the bare reference. Later attempts append their number, which
     * is what a conflict escalates to when the payment already holding the bare
     * reference is one this shop may not adopt.
     *
     * @param mixed $token   the per-install token
     * @param mixed $idCart
     * @param mixed $attempt 1 for the bare form
     *
     * @return string|null null when the inputs cannot produce a usable reference
     */
    public static function orderId($token, $idCart, $attempt = 1)
    {
        if (!self::isInstallToken($token)) {
            return null;
        }

        $idCart = (int) $idCart;
        if ($idCart < 1) {
            return null;
        }

        $attempt = (int) $attempt;
        if ($attempt < 1 || $attempt > self::MAX_MINT_ATTEMPTS) {
            return null;
        }

        $orderId = self::ORDER_ID_PREFIX . $token . '-' . $idCart;
        if ($attempt > 1) {
            $orderId .= '-' . $attempt;
        }

        // The column is what has to hold this. sql_mode is empty on a default
        // merchant host, so an over-length value is TRUNCATED silently, and a
        // truncated reference is one the webhook can never bind back to a row.
        return strlen($orderId) > self::MAX_ORDER_ID_BYTES ? null : $orderId;
    }

    /**
     * Are these the same reference?
     *
     * hash_equals on two strings, and nothing else will do.
     *
     * An integer comparison is the catastrophic version of this function:
     * (int) 'ps-a1b2c3d4-42' is 0 and so is (int) 'ps-99999999-7', so casting
     * both sides makes every reference in the system equal to every other and
     * binds a confirmed payment to whichever order happened to be asked about.
     *
     * An empty operand is refused before the comparison, because
     * hash_equals('', '') is true and an absent reference would then match
     * another absent one.
     *
     * @param mixed $stored
     * @param mixed $candidate
     *
     * @return bool
     */
    public static function sameOrderId($stored, $candidate)
    {
        if (!is_string($stored) || !is_string($candidate)) {
            return false;
        }
        if ($stored === '' || $candidate === '') {
            return false;
        }

        return hash_equals($stored, $candidate);
    }

    // -----------------------------------------------------------------------
    // The quote
    // -----------------------------------------------------------------------

    /**
     * The figure this cart is charged, carried with the currency it is in.
     *
     * The two are returned together and are never separated. A bare amount that
     * has lost its currency is a number that can be compared against another
     * currency's number, which picks a winner by exchange rate rather than by
     * correctness.
     *
     * The caller has already rounded the cart total at the shop's own computing
     * precision. Rounding is not repeated here: this module compares decimal
     * strings at a fixed scale precisely so that no comparison on the money path
     * ever depends on which precision the ambient currency happens to carry.
     *
     * @param mixed $total      the rounded cart total
     * @param mixed $isoCode    ISO 4217 code
     * @param mixed $idCurrency the shop's own currency row id
     *
     * @return array|null amount, currency, id_currency
     */
    public static function quote($total, $isoCode, $idCurrency)
    {
        $amount = NoHoldPayMoney::normalise($total);
        if ($amount === null) {
            return null;
        }

        // A zero quote is refused rather than sent. The platform has nothing to
        // do with it, and a zero snapshot reaching the settle path is refused
        // there too, so sending one only produces a payment that can never be
        // credited. A cart that really totals zero never reaches this module:
        // PrestaShop short-circuits a free cart to its own free-order path.
        if (NoHoldPayMoney::cmp($amount, '0') !== 1) {
            return null;
        }

        $currency = is_string($isoCode) ? strtoupper(trim($isoCode)) : '';
        if (preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
            return null;
        }

        $idCurrency = (int) $idCurrency;
        if ($idCurrency < 1) {
            return null;
        }

        return array('amount' => $amount, 'currency' => $currency, 'id_currency' => $idCurrency);
    }

    /**
     * Is this cart under the floor the merchant configured?
     *
     * An unreadable floor is treated as no floor. The figure is a merchant
     * preference about which carts see the method and not a safety gate, and a
     * value that cannot be read would otherwise hide the payment method from
     * every buyer with nothing anywhere saying why.
     *
     * The comparison is made in the cart's own currency with no conversion,
     * which is what the configuration page tells the merchant it does.
     *
     * @param mixed $amount
     * @param mixed $minimum
     *
     * @return bool
     */
    public static function belowMinimum($amount, $minimum)
    {
        $minimum = NoHoldPayMoney::normalise($minimum);
        if ($minimum === null) {
            return false;
        }

        return NoHoldPayMoney::cmp($amount, $minimum) === -1;
    }

    /**
     * @param mixed $quote
     *
     * @return bool
     */
    public static function isQuote($quote)
    {
        if (!is_array($quote)) {
            return false;
        }
        if (!isset($quote['amount']) || !isset($quote['currency']) || !isset($quote['id_currency'])) {
            return false;
        }

        return self::quote($quote['amount'], $quote['currency'], $quote['id_currency']) !== null;
    }

    // -----------------------------------------------------------------------
    // Reuse
    // -----------------------------------------------------------------------

    /**
     * Why this stored row may not be handed straight back to the buyer.
     *
     * The order of the conjuncts is load-bearing at one point: the order-exists
     * check runs LAST, so REFUSAL_NO_ORDER can only ever be returned for a row
     * that is right in every other respect. That is what lets the controller
     * treat it as an instruction to finish the job rather than as a reason to
     * mint a second payment.
     *
     * The expiry is required, not optional. A row whose expiry cannot be read
     * cannot be bounded in time, and the whole purpose of the grace window is to
     * stop a second payment being minted while the first is still collecting.
     * Refusing costs one round trip through the platform, which answers the
     * repeat reference with a conflict and hands the same payment straight back
     * through the adoption path, so the cost is bounded and self-correcting.
     *
     * @param array $row      a noholdpay_payment row
     * @param array $quote    what would be quoted now
     * @param mixed $keyMode  mode of the API key configured now
     * @param mixed $hasOrder does at least one PrestaShop order name this row
     * @param mixed $now      unix timestamp
     *
     * @return string one of the REFUSAL_ constants, empty when nothing refused
     */
    public static function reuseRefusal(array $row, array $quote, $keyMode, $hasOrder, $now)
    {
        if (!self::isQuote($quote)) {
            return self::REFUSAL_AMOUNT;
        }

        if (self::rowString($row, 'applied_at') !== '') {
            return self::REFUSAL_APPLIED;
        }
        if (self::isTerminalStatus(self::rowString($row, 'status'))) {
            return self::REFUSAL_TERMINAL;
        }
        if (self::rowString($row, 'payment_id') === '') {
            return self::REFUSAL_NO_PAYMENT_ID;
        }

        $checkoutUrl = self::rowString($row, 'checkout_url');
        if ($checkoutUrl === '' || !NoHoldPayUrl::isHttpUrl($checkoutUrl)) {
            return self::REFUSAL_NO_CHECKOUT_URL;
        }

        $refusal = self::priceRefusal($row, $quote, $keyMode);
        if ($refusal !== self::REFUSAL_NONE) {
            return $refusal;
        }

        $expiry = self::expiryTimestamp(self::rowString($row, 'expires_at'));
        if ($expiry === null) {
            return self::REFUSAL_EXPIRY_UNREADABLE;
        }
        if ((int) $now > $expiry + self::GRACE_SECONDS) {
            return self::REFUSAL_EXPIRED;
        }

        // Last, and only ever reached by a row that is right about everything
        // else. See the docblock.
        if ($hasOrder !== true) {
            return self::REFUSAL_NO_ORDER;
        }

        return self::REFUSAL_NONE;
    }

    /**
     * @param array $row
     * @param array $quote
     * @param mixed $keyMode
     * @param mixed $hasOrder
     * @param mixed $now
     *
     * @return bool
     */
    public static function isReusable(array $row, array $quote, $keyMode, $hasOrder, $now)
    {
        return self::reuseRefusal($row, $quote, $keyMode, $hasOrder, $now) === self::REFUSAL_NONE;
    }

    // -----------------------------------------------------------------------
    // Adoption after a reference conflict
    // -----------------------------------------------------------------------

    /**
     * Why this payment the platform is holding may not be adopted.
     *
     * A conflict means the platform already has a payment under a reference this
     * shop sent. It is only OURS if it carries the exact reference from our own
     * row, which is on disk because the intent row is written before the create
     * call. A pattern match over the reference is not an ownership proof and is
     * not used: the platform search is a substring match across several fields,
     * so a candidate can arrive that merely looks like one of ours.
     *
     * The price conjuncts are not tidiness either. The reason a payment is being
     * re-quoted may be that the amount changed, in which case handing back the
     * old checkout sends the buyer to exactly the stale price the re-quote
     * existed to replace.
     *
     * @param array $candidate a payment object from the platform search
     * @param array $row       our own intent row, carrying the reference we sent
     * @param array $quote     what would be quoted now
     * @param mixed $now       unix timestamp
     *
     * @return string one of the REFUSAL_ constants, empty when nothing refused
     */
    public static function adoptRefusal(array $candidate, array $row, array $quote, $now)
    {
        if (!self::isQuote($quote)) {
            return self::REFUSAL_AMOUNT;
        }

        if (!self::sameOrderId(self::rowString($row, 'order_id'), self::wireString($candidate, 'order_id'))) {
            return self::REFUSAL_ORDER_ID;
        }
        if (self::wireString($candidate, 'id') === '') {
            return self::REFUSAL_NO_PAYMENT_ID;
        }
        if (self::isTerminalStatus(self::wireString($candidate, 'status'))) {
            return self::REFUSAL_TERMINAL;
        }

        $currency = self::wireString($candidate, 'fiat_currency');
        if ($currency === '' || strcasecmp($currency, (string) $quote['currency']) !== 0) {
            return self::REFUSAL_CURRENCY;
        }
        if (NoHoldPayMoney::cmp(self::wireString($candidate, 'fiat_amount'), $quote['amount']) !== 0) {
            return self::REFUSAL_AMOUNT;
        }

        $checkoutUrl = self::wireString($candidate, 'checkout_url');
        if ($checkoutUrl === '' || !NoHoldPayUrl::isHttpUrl($checkoutUrl)) {
            return self::REFUSAL_NO_CHECKOUT_URL;
        }

        $expiry = self::expiryTimestamp(self::wireString($candidate, 'expires_at'));
        if ($expiry === null) {
            return self::REFUSAL_EXPIRY_UNREADABLE;
        }
        if ((int) $now > $expiry + self::GRACE_SECONDS) {
            return self::REFUSAL_EXPIRED;
        }

        return self::REFUSAL_NONE;
    }

    /**
     * @param array $candidate
     * @param array $row
     * @param array $quote
     * @param mixed $now
     *
     * @return bool
     */
    public static function mayAdopt(array $candidate, array $row, array $quote, $now)
    {
        return self::adoptRefusal($candidate, $row, $quote, $now) === self::REFUSAL_NONE;
    }

    /**
     * The first adoptable candidate in a platform search result.
     *
     * @param mixed $candidates the decoded `data` list
     * @param array $row
     * @param array $quote
     * @param mixed $now
     *
     * @return array|null
     */
    public static function pickAdoptable($candidates, array $row, array $quote, $now)
    {
        if (!is_array($candidates)) {
            return null;
        }

        foreach ($candidates as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            if (self::mayAdopt($candidate, $row, $quote, $now)) {
                return $candidate;
            }
        }

        return null;
    }

    // -----------------------------------------------------------------------
    // Minting
    // -----------------------------------------------------------------------

    /**
     * @param mixed $attempts how many attempts this cart has already spent
     *
     * @return bool
     */
    public static function mayMint($attempts)
    {
        return (int) $attempts < self::MAX_MINT_ATTEMPTS;
    }

    /**
     * Which reference the next create call should carry, and which row holds it.
     *
     * The reference goes on disk BEFORE the create call, so the intent row and
     * the reference are one fact rather than two. A transport failure therefore
     * leaves the exact string that was sent on disk, and the next attempt can
     * compare against it byte for byte instead of guessing from a pattern.
     *
     * Which means a repeat attempt must not blindly insert: the reference column
     * is unique per shop, so the same string a second time is a duplicate key.
     * An abandoned intent row - one carrying no platform payment id at all - is
     * ADOPTED as the row for this attempt when it is still priced at what would
     * be quoted now. When it is priced at anything else the attempt moves to the
     * next reference instead, because that stale row may name a payment the
     * platform did create and whose response never reached us.
     *
     * A reference already held by a row carrying a payment id is never touched
     * here. The reuse path has already looked at that row and declined it, so
     * reusing its reference would either collide or resurrect exactly what reuse
     * refused.
     *
     * The caller advances `$from` past a reference the platform answered with a
     * conflict it could not adopt. Without that the same reference would be
     * chosen again on the next pass, because the row behind it is still an
     * intent row priced at the current quote, and the loop would never end.
     *
     * @param array $rows    every noholdpay_payment row for this cart
     * @param mixed $token   the per-install token
     * @param mixed $idCart
     * @param array $quote   what would be quoted now
     * @param mixed $keyMode mode of the API key configured now
     * @param mixed $from    first attempt number to consider
     *
     * @return array|null order_id, id_nhp_payment (0 means insert a new row),
     *                    attempt. null when every reference within the cap is
     *                    held by a row this attempt may not touch.
     */
    public static function planMint(array $rows, $token, $idCart, array $quote, $keyMode, $from = 1)
    {
        if (!self::isQuote($quote)) {
            return null;
        }

        $from = (int) $from;
        if ($from < 1) {
            return null;
        }

        for ($attempt = $from; $attempt <= self::MAX_MINT_ATTEMPTS; ++$attempt) {
            $orderId = self::orderId($token, $idCart, $attempt);
            if ($orderId === null) {
                return null;
            }

            $row = self::rowWithOrderId($rows, $orderId);
            if ($row === null) {
                return array('order_id' => $orderId, 'id_nhp_payment' => 0, 'attempt' => $attempt);
            }

            if (self::isIntentOnly($row) && self::priceRefusal($row, $quote, $keyMode) === self::REFUSAL_NONE) {
                return array(
                    'order_id' => $orderId,
                    'id_nhp_payment' => (int) self::rowString($row, 'id_nhp_payment'),
                    'attempt' => $attempt,
                );
            }
        }

        return null;
    }

    /**
     * Has this row never reached the platform?
     *
     * All three columns are written by one statement, so in practice they move
     * together. All three are checked anyway: this decides whether a row may be
     * re-pointed at a fresh create call, and re-pointing a row that already
     * names a live payment would orphan that payment.
     *
     * @param array $row
     *
     * @return bool
     */
    public static function isIntentOnly(array $row)
    {
        return self::rowString($row, 'payment_id') === ''
            && self::rowString($row, 'checkout_url') === ''
            && self::rowString($row, 'applied_at') === '';
    }

    /**
     * The row carrying exactly this reference.
     *
     * @param array $rows
     * @param mixed $orderId
     *
     * @return array|null
     */
    public static function rowWithOrderId(array $rows, $orderId)
    {
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (self::sameOrderId(self::rowString($row, 'order_id'), $orderId)) {
                return $row;
            }
        }

        return null;
    }

    // -----------------------------------------------------------------------
    // The create-payment body
    // -----------------------------------------------------------------------

    /**
     * Build the create-payment body.
     *
     * Read keys: amount, currency, order_id, description, customer_email,
     * customer_ip, accepted_tokens, restrict, success_url, cancel_url.
     *
     * The three required fields are validated here rather than trusted, because
     * a body missing one of them produces a 422 that spends a mint attempt and
     * tells the merchant nothing.
     *
     * The two return URLs are OMITTED when the store is not publicly reachable.
     * The platform rejects a URL it cannot reach and that rejection fails the
     * WHOLE create call, so a dev store on an intranet host would not merely
     * lose the automatic return to the shop, it would be unable to sell at all.
     *
     * @param array $spec
     *
     * @return array|null null when a required field is unusable
     */
    public static function buildPayload(array $spec)
    {
        $rawCurrency = self::field($spec, 'currency');
        $rawOrderId = self::field($spec, 'order_id');

        $amount = NoHoldPayMoney::normalise(self::field($spec, 'amount'));
        $currency = is_string($rawCurrency) ? strtoupper(trim($rawCurrency)) : '';
        $orderId = is_string($rawOrderId) ? trim($rawOrderId) : '';

        if ($amount === null || NoHoldPayMoney::cmp($amount, '0') !== 1) {
            return null;
        }
        if (preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
            return null;
        }
        if ($orderId === '' || strlen($orderId) > self::MAX_ORDER_ID_BYTES) {
            return null;
        }

        $payload = array(
            'fiat_amount' => $amount,
            'fiat_currency' => $currency,
            'order_id' => $orderId,
        );

        $description = NoHoldPayEvents::wireString(self::field($spec, 'description'), self::DESCRIPTION_MAX_BYTES);
        if ($description !== '') {
            $payload['description'] = $description;
        }

        $email = self::field($spec, 'customer_email');
        if (is_string($email) && strlen($email) <= self::MAX_EMAIL_BYTES
            && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $payload['customer_email'] = $email;
        }

        // Attribution data, never an authenticated fact. The caller decides what
        // a public address is, and hands over an empty string when it has none.
        $ip = self::field($spec, 'customer_ip');
        if (is_string($ip) && $ip !== '') {
            $payload['customer_ip'] = $ip;
        }

        $tokens = self::acceptedTokens(self::field($spec, 'accepted_tokens'));
        if ($tokens !== array()) {
            $payload['accepted_tokens'] = $tokens;
            // The flag is only ever sent alongside a non-empty list. The
            // platform refuses it with an empty set, and that refusal fails the
            // whole create call rather than dropping the flag.
            if (self::field($spec, 'restrict') === true) {
                $payload['restrict_to_accepted'] = true;
            }
        }

        foreach (array('success_url', 'cancel_url') as $key) {
            $url = self::field($spec, $key);
            if (is_string($url) && NoHoldPayUrl::isPublicUrl($url)) {
                $payload[$key] = $url;
            }
        }

        return $payload;
    }

    /**
     * Coin pairs, validated element by element.
     *
     * The charset is inert under every sanitizer in the path, so a pair that
     * passes here is one that survives storage and transmission unchanged.
     *
     * @param mixed $value a list, or a comma-separated string
     *
     * @return array
     */
    public static function acceptedTokens($value)
    {
        if (is_string($value)) {
            $value = $value === '' ? array() : explode(',', $value);
        }
        if (!is_array($value)) {
            return array();
        }

        $tokens = array();
        foreach ($value as $token) {
            if (!is_string($token)) {
                continue;
            }
            $token = strtoupper(trim($token));
            if (preg_match('/\A[A-Z0-9_]{1,32}:[A-Z0-9_]{1,32}\z/', $token) !== 1) {
                continue;
            }
            if (!in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }
            if (count($tokens) >= self::MAX_TOKENS) {
                break;
            }
        }

        return $tokens;
    }

    /**
     * The short line shown on the hosted checkout.
     *
     * It names the CART and not the order reference, because the order does not
     * exist yet: creating it is what freezes the quote, so it deliberately
     * happens after the payment is minted. The reference is stored on our own
     * row once it exists and is surfaced to the merchant from there.
     *
     * @param mixed $shopName
     * @param mixed $idCart
     *
     * @return string
     */
    public static function description($shopName, $idCart)
    {
        $idCart = (int) $idCart;
        if ($idCart < 1) {
            return '';
        }

        $shopName = NoHoldPayEvents::wireString($shopName, self::DESCRIPTION_MAX_BYTES);
        $text = $shopName === '' ? 'Cart ' . $idCart : 'Cart ' . $idCart . ' at ' . $shopName;

        return NoHoldPayEvents::wireString($text, self::DESCRIPTION_MAX_BYTES);
    }

    // -----------------------------------------------------------------------
    // Create-call outcomes
    // -----------------------------------------------------------------------

    /**
     * Did the platform refuse the reference because it already holds one?
     *
     * @param array $apiResult
     *
     * @return bool
     */
    public static function isOrderIdConflict(array $apiResult)
    {
        if (!empty($apiResult['ok'])) {
            return false;
        }

        return isset($apiResult['code']) && $apiResult['code'] === 'ORDER_ID_CONFLICT';
    }

    /**
     * Does this failure look like the store URL being rejected?
     *
     * Narrow on purpose. The retry it triggers spends a mint attempt, so a
     * broader match would burn the cart's budget on a validation failure that
     * would fail identically the second time.
     *
     * @param array $apiResult
     *
     * @return bool
     */
    public static function isUrlRejection(array $apiResult)
    {
        if (!empty($apiResult['ok'])) {
            return false;
        }
        $status = isset($apiResult['status']) ? (int) $apiResult['status'] : 0;
        $code = isset($apiResult['code']) && is_string($apiResult['code']) ? $apiResult['code'] : '';

        return $status === 422 && $code === 'VALIDATION_ERROR';
    }

    /**
     * Is dropping the two return URLs worth one more attempt?
     *
     * The public-host test this module applies is a deliberate subset of the
     * platform's, which also resolves DNS. A store on a domain that resolves
     * publicly only from outside its own network passes here and is still
     * refused upstream, so the URLs come off and the call is made once more. The
     * payment then works and only the automatic return to the store is lost.
     *
     * @param array $apiResult
     * @param array $payload
     *
     * @return bool
     */
    public static function shouldRetryWithoutUrls(array $apiResult, array $payload)
    {
        if (!self::isUrlRejection($apiResult)) {
            return false;
        }

        return isset($payload['success_url']) || isset($payload['cancel_url']);
    }

    /**
     * @param array $payload
     *
     * @return array
     */
    public static function withoutReturnUrls(array $payload)
    {
        unset($payload['success_url'], $payload['cancel_url']);

        return $payload;
    }

    /**
     * What the create response tells us, or null when it told us nothing usable.
     *
     * A 2xx that carries no payment id or no checkout address is treated as a
     * failure rather than stored. Storing a row with no payment id would leave a
     * payment the merchant is holding that no webhook could ever bind back, and
     * redirecting to an empty address sends the buyer nowhere.
     *
     * @param array $apiResult
     *
     * @return array|null id, checkout_url, expires_at, status
     */
    public static function readCreated(array $apiResult)
    {
        if (empty($apiResult['ok']) || !isset($apiResult['data']) || !is_array($apiResult['data'])) {
            return null;
        }

        return self::readPayment($apiResult['data']);
    }

    /**
     * The four fields this module stores about a platform payment.
     *
     * The id has to satisfy the CREDIT KEY, not merely the column it is stored
     * in. Those are two different rules and the payment column is the wider of
     * them: the credit ledger keys on a prefixed form of this id in a narrower
     * column, and it additionally refuses any value the scrubber would alter,
     * because a key that was quietly repaired no longer identifies the row it
     * was found by. An id accepted here but refused there mints a payment the
     * buyer can pay and the credit path can never key on, and the refusal then
     * lands after the money has moved, where the only outcomes left are an
     * order note and a merchant alert. Asking the credit key itself, rather
     * than restating its arithmetic, is what keeps the two from drifting.
     *
     * The platform serialises this id as a UUID, so nothing it sends can fail
     * here. The check is for the case where that stops being true.
     *
     * @param array $payment
     *
     * @return array|null
     */
    public static function readPayment(array $payment)
    {
        $id = self::wireString($payment, 'id');
        $checkoutUrl = self::wireString($payment, 'checkout_url');

        if ($id === '' || strlen($id) > NoHoldPayStore::LEN_PAYMENT_ID) {
            return null;
        }
        if (NoHoldPaySettle::transactionId($id) === null) {
            return null;
        }
        if ($checkoutUrl === '' || !NoHoldPayUrl::isHttpUrl($checkoutUrl)) {
            return null;
        }
        if (strlen($checkoutUrl) > NoHoldPayStore::LEN_CHECKOUT_URL) {
            return null;
        }

        return array(
            'id' => $id,
            'checkout_url' => $checkoutUrl,
            'expires_at' => self::storedExpiry(self::wireString($payment, 'expires_at')),
            'status' => self::wireString($payment, 'status'),
        );
    }

    // -----------------------------------------------------------------------
    // Time
    // -----------------------------------------------------------------------

    /**
     * A timestamp from the wire or from our own column, as a unix time.
     *
     * The wire form carries its own offset, so it is unambiguous. Our own column
     * does not, and is read back in the same clock it was written in - see
     * storedExpiry() for why that clock is the shop's and not UTC.
     *
     * A zero date answers null. MySQL accepts one under the empty sql_mode a
     * default merchant host runs, and reading it as a real instant would place
     * every row carrying one thousands of years in the past, which every
     * expiry comparison in this module reads as long dead.
     *
     * @param mixed $value
     *
     * @return int|null
     */
    public static function expiryTimestamp($value)
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || strlen($value) > self::MAX_TIMESTAMP_BYTES) {
            return null;
        }
        if (strpos($value, '0000-00-00') === 0) {
            return null;
        }

        $timestamp = strtotime($value);
        if ($timestamp === false || $timestamp <= 0) {
            return null;
        }

        return $timestamp;
    }

    /**
     * A wire timestamp in the form our own DATETIME columns hold.
     *
     * date() and not gmdate(), deliberately. Every other timestamp this module
     * writes comes from the store's own clock, which is PHP's local time in the
     * shop's configured timezone, and a single column written in UTC while its
     * neighbours are written in local time is a column that reads correctly in
     * isolation and wrongly against everything beside it. One clock for the
     * whole table.
     *
     * @param mixed $value
     *
     * @return string|null null when there was nothing readable to convert
     */
    public static function storedExpiry($value)
    {
        $timestamp = self::expiryTimestamp($value);

        return $timestamp === null ? null : date('Y-m-d H:i:s', $timestamp);
    }

    // -----------------------------------------------------------------------
    // After the order is created
    // -----------------------------------------------------------------------

    /**
     * Which of these order rows really belong to this cart.
     *
     * One cart legitimately becomes SEVERAL orders sharing one reference, which
     * is why the caller resolves them by reference at all. The reference alone
     * is not enough to bind them: the orders table carries a plain index on it
     * and not a unique one, so two carts can collide on one reference, and
     * without the cart filter this payment would adopt a stranger's order and
     * every later state change would move it.
     *
     * A row that does not state its cart is dropped rather than assumed. It
     * cannot be proven to be ours, and binding it would be the same failure
     * arrived at more politely.
     *
     * @param array $rows   rows carrying id_order and id_cart
     * @param mixed $idCart
     *
     * @return int[] ascending, no duplicates
     */
    public static function filterOrdersForCart(array $rows, $idCart)
    {
        $idCart = (int) $idCart;
        $out = array();
        if ($idCart < 1) {
            return $out;
        }

        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id_order']) || !isset($row['id_cart'])) {
                continue;
            }
            if ((int) $row['id_cart'] !== $idCart) {
                continue;
            }
            $idOrder = (int) $row['id_order'];
            if ($idOrder > 0 && !in_array($idOrder, $out, true)) {
                $out[] = $idOrder;
            }
        }

        sort($out);

        return $out;
    }

    /**
     * Which orders did NOT end up in the state this module asked for.
     *
     * Two core behaviours put an order somewhere else, both without failing.
     * A back-order configuration moves an out-of-stock order to its own status
     * from inside the call that created it, and a third-party module can rewrite
     * the requested status by reference before the order is loaded. Neither is
     * an error to raise at the buyer: the order exists and the payment is live.
     * It is recorded loudly instead, because a sweep keyed on the status this
     * module expected would never see those orders again.
     *
     * A row that does not state its status counts as drifted. Unverifiable and
     * verified-good must not collapse into the same answer.
     *
     * @param array $rows     rows carrying id_order and current_state
     * @param mixed $expected the state id that was asked for
     *
     * @return int[] the order ids that drifted
     */
    public static function stateDrift(array $rows, $expected)
    {
        $expected = (int) $expected;
        $out = array();

        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id_order'])) {
                continue;
            }
            $idOrder = (int) $row['id_order'];
            if ($idOrder < 1) {
                continue;
            }
            $state = isset($row['current_state']) ? (int) $row['current_state'] : 0;
            if ($expected < 1 || $state !== $expected) {
                $out[] = $idOrder;
            }
        }

        return $out;
    }

    /**
     * The payment-method string written onto every order this payment creates.
     *
     * It is not decoration. The column is re-validated on the whole order object
     * every time the order changes state, with a pattern that refuses the three
     * bracket characters and, because it carries the unicode modifier, refuses
     * invalid UTF-8 outright. A name that fails it does not fail at checkout, it
     * fails on the state change that would mark the order paid, which is the
     * worst possible moment for it to surface.
     *
     * @param mixed $displayName
     *
     * @return string never empty
     */
    public static function paymentMethodName($displayName)
    {
        $name = NoHoldPayEvents::wireString($displayName, self::MAX_PAYMENT_METHOD_BYTES);
        $name = trim(str_replace(array('<', '>', '{', '}'), '', $name));

        return $name === '' ? 'NoHoldPay' : $name;
    }

    // -----------------------------------------------------------------------
    // Buyer-facing copy
    // -----------------------------------------------------------------------

    /**
     * What the buyer is told when a create call failed.
     *
     * Deliberately neutral for everything except the two conditions a buyer can
     * actually act on. Naming a store's configuration fault on a public page
     * leaks operational detail and reads as a broken shop, and the exact cause
     * always reaches the log and the merchant's own surfaces.
     *
     * @param mixed $code
     *
     * @return string
     */
    public static function buyerErrorFor($code)
    {
        $code = is_string($code) ? $code : '';

        if ($code === 'INVOICE_BELOW_CHAIN_MINIMUM') {
            return self::BUYER_BELOW_MINIMUM;
        }
        if ($code === 'INSUFFICIENT_BALANCE') {
            return 'Crypto payment is temporarily unavailable. Please choose another payment method.';
        }

        return 'We could not start the crypto checkout. Please try again or choose another payment method.';
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * The mode, currency and amount conjuncts, shared by reuse and by minting.
     *
     * One implementation because the two paths must agree. A row the mint path
     * considered correctly priced and the reuse path did not would be re-pointed
     * at a fresh create call while its own payment was still live.
     *
     * @param array $row
     * @param array $quote
     * @param mixed $keyMode
     *
     * @return string
     */
    private static function priceRefusal(array $row, array $quote, $keyMode)
    {
        $rowMode = strtolower(trim(self::rowString($row, 'key_mode')));
        $currentMode = is_string($keyMode) ? strtolower(trim($keyMode)) : '';
        if ($rowMode === '' || $currentMode === '' || $rowMode !== $currentMode) {
            return self::REFUSAL_MODE;
        }

        $rowCurrency = self::rowString($row, 'quoted_currency');
        if ($rowCurrency === '' || strcasecmp($rowCurrency, (string) $quote['currency']) !== 0) {
            return self::REFUSAL_CURRENCY;
        }

        // null from cmp() means a malformed operand and it means MISMATCH. It is
        // compared with !== rather than != because null == 0 is true in PHP,
        // which would read "unreadable" as "exactly equal".
        if (NoHoldPayMoney::cmp(self::rowString($row, 'quoted_amount'), $quote['amount']) !== 0) {
            return self::REFUSAL_AMOUNT;
        }

        return self::REFUSAL_NONE;
    }

    /**
     * Read one column off a stored row as a string.
     *
     * Floats and booleans are refused rather than cast. A float's string form is
     * governed by the `precision` ini setting, which is the exact dependency the
     * money layer exists to keep off this path, and (string) true is '1', which
     * reads as a plausible identifier. Anything unreadable comes back empty, and
     * empty routes to a refusal at every call site.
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

    /**
     * The same policy, applied to a decoded platform payload.
     *
     * @param array $data
     * @param mixed $key
     *
     * @return string
     */
    private static function wireString(array $data, $key)
    {
        return self::rowString($data, $key);
    }

    /**
     * @param array $source
     * @param mixed $key
     *
     * @return mixed null when absent
     */
    private static function field(array $source, $key)
    {
        return array_key_exists($key, $source) ? $source[$key] : null;
    }
}
