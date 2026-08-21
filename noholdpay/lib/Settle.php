<?php
/**
 * The irreversible sequence: recording money against a PrestaShop order set.
 *
 * ONE CART CAN BE SEVERAL ORDERS. PrestaShop's own PaymentModule loops the
 * package list by delivery address and carrier and calls createOrderFromCart
 * once per package, all sharing ONE reference, and a two-carrier cart is enough
 * to reach it. Each sibling's total_paid is an independent rounding of its own
 * package subtotal while our snapshot is one rounding of the whole cart, so
 * sum(round(part)) legitimately differs from round(sum). That is why the whole
 * order set is validated before ANY write, why the reconciliation is a
 * tolerance rather than an equality, and why each order is then credited its
 * OWN total rather than the cart quote.
 *
 * TWO THINGS HERE CANNOT BE UNDONE by anything in PrestaShop. addOrderPayment()
 * inserts a row into an append-only ledger with no delete path in core and
 * increments total_paid_real. Advancing into a paid state fires
 * actionPaymentConfirmation, mails the customer, and burns a legal invoice
 * number that is never reclaimed. So this class guards STATE, not statements:
 * $creditInFlight is armed on the line BEFORE the first irreversible call and
 * is never cleared, and the webhook handler branches on that flag rather than
 * on a list of wrapped statements. Three consecutive fix passes on the sibling
 * WHMCS plugin each left a defect in exactly this place, because each of them
 * guarded the statements after the credit one at a time and each time one was
 * missed.
 *
 * The flag is armed BEFORE rather than after because the platform call writes
 * its own rows, fires hooks and sends mail, so a throw from inside it can leave
 * money moved just as surely as a throw after it returns.
 *
 * Everything that decides anything is a pure static or runs against an injected
 * gateway, so the whole decision surface is reachable from a table with no
 * database, no network and no PrestaShop.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * A platform call on the money path refused.
 *
 * Distinct from NoHoldPayStoreException because it carries no retryability: by
 * the time one of these can be raised the credit flag is already armed, and the
 * handler answers 200 off the flag rather than off any classification here.
 */
class NoHoldPaySettleException extends \Exception
{
}

/**
 * Everything this module does to a PrestaShop order.
 *
 * Small on purpose, for the same reason the database handle is: every method
 * here is one a test has to be able to stand in for, and each of the middle two
 * moves money that cannot be moved back.
 *
 * The implementation must use ONE Order object per id across load, credit and
 * advance. addOrderPayment() increments total_paid_real on the object it was
 * called on, and changeIdOrderState() then reads that same object to decide
 * whether an invoice still owes anything. Handing the second call a freshly
 * constructed object re-reads a row the first call has not finished writing.
 */
interface NoHoldPayOrderGateway
{
    /**
     * Read one order, once.
     *
     * The settled flag is read HERE and nowhere else, because
     * Order::hasBeenPaid() resolves through a history cache that PrestaShop
     * memoises into a static, so a re-read after a write answers with the state
     * from before it.
     *
     * @param int $idOrder
     *
     * @return array|null id, id_currency, total_paid, current_state, reference,
     *                    settled. null means the order could not be read, which
     *                    is a refusal and never an empty set.
     */
    public function load($idOrder);

    /**
     * Record money against this order. IRREVERSIBLE.
     *
     * @param int    $idOrder
     * @param string $amount  decimal string, THIS order's own total
     * @param string $method  payment method label
     * @param string $txId    'nhp_' . paymentId, the same for every sibling
     *
     * @return void
     *
     * @throws NoHoldPaySettleException when the platform refused the write
     */
    public function credit($idOrder, $amount, $method, $txId);

    /**
     * Move the order into a paid state and mail the customer. IRREVERSIBLE.
     *
     * Returns nothing on purpose. The platform's own return value reports
     * whether the MAIL was sent, long after the state change committed, and a
     * caller that read it as the outcome would answer a retryable status and
     * re-run the state change on every redelivery.
     *
     * @param int   $idOrder
     * @param int   $idOrderState
     * @param array $templateVars
     *
     * @return void
     *
     * @throws NoHoldPaySettleException
     */
    public function advance($idOrder, $idOrderState, array $templateVars);

    /**
     * Attach a private merchant-visible note. Best effort, never throws.
     *
     * @param int    $idOrder
     * @param string $text
     *
     * @return void
     */
    public function note($idOrder, $text);
}

/**
 * The production gateway.
 *
 * Every PrestaShop class this module touches on the money path is reached from
 * here and from nowhere else.
 */
class NoHoldPaySettleOrders implements NoHoldPayOrderGateway
{
    /** Longest note body written. The column holds far more; a human reads this. */
    const MAX_NOTE = 1200;

    /**
     * Loaded orders, by id. See the interface docblock for why the object is
     * reused rather than reloaded.
     *
     * @var array
     */
    private $loaded = array();

    /**
     * @param int $idOrder
     *
     * @return array|null
     */
    public function load($idOrder)
    {
        $idOrder = (int) $idOrder;
        if ($idOrder < 1) {
            return null;
        }

        try {
            $order = new Order($idOrder);
            if (!Validate::isLoadedObject($order)) {
                return null;
            }

            $currentState = (int) $order->getCurrentState();
            $state = new OrderState($currentState);

            // Read ONCE, before any write. Both halves are needed: an order can
            // carry a paid state without a history row the cache knows about,
            // and it can carry a history row for a paid state it has since
            // moved out of.
            $settled = (bool) $order->hasBeenPaid() || (bool) $state->paid;

            $this->loaded[$idOrder] = $order;

            return array(
                'id' => $idOrder,
                'id_currency' => (int) $order->id_currency,
                'total_paid' => NoHoldPaySettle::orderAmount($order->total_paid),
                'current_state' => $currentState,
                'reference' => (string) $order->reference,
                'settled' => $settled,
            );
        } catch (\Throwable $e) {
            // A refusal, not an empty answer. The caller records nothing and
            // holds the payment for a human rather than crediting an order it
            // could not read.
            return null;
        }
    }

    /**
     * @param int    $idOrder
     * @param string $amount
     * @param string $method
     * @param string $txId
     *
     * @return void
     */
    public function credit($idOrder, $amount, $method, $txId)
    {
        $order = $this->order($idOrder);

        // NEVER Context::getContext()->currency. In a sessionless webhook that
        // is the shop default, and recording a payment against the wrong
        // currency writes a conversion rate that silently rescales the figure.
        $currency = new Currency((int) $order->id_currency);

        $recorded = $order->addOrderPayment($amount, $method, $txId, $currency);

        // False means the platform refused its own insert or the order update
        // that follows it. Money may or may not have moved, so this is raised
        // rather than retried: the handler answers 200 off the armed flag and
        // says so plainly, and the ledger row already written stops any later
        // delivery crediting the same order a second time.
        if ($recorded === false) {
            throw new NoHoldPaySettleException('noholdpay settle: the order refused the payment record');
        }
    }

    /**
     * @param int   $idOrder
     * @param int   $idOrderState
     * @param array $templateVars
     *
     * @return void
     */
    public function advance($idOrder, $idOrderState, array $templateVars)
    {
        $idOrderState = (int) $idOrderState;
        if ($idOrderState < 1) {
            // changeIdOrderState() returns silently on a falsy state and leaves
            // the history object without one, after which addWithemail() writes
            // a row that fails validation. Refuse before that instead.
            throw new NoHoldPaySettleException('noholdpay settle: no order state to move into');
        }

        $order = $this->order($idOrder);

        $history = new OrderHistory();
        $history->id_order = (int) $order->id;

        // The third argument is NOT optional. With it false, setInvoice(false)
        // leaves our payment unlinked from the invoice, the invoice still
        // reports the whole total outstanding, and PrestaShop silently records
        // a SECOND full-amount payment to settle it.
        $history->changeIdOrderState($idOrderState, $order, true);

        // ADVISORY. It reports the mail and nothing else, and the state change
        // has already committed by the time the mail is attempted. Assigning it
        // to a variable would be an invitation to read it.
        $history->addWithemail(true, $templateVars);
    }

    /**
     * @param int    $idOrder
     * @param string $text
     *
     * @return void
     */
    public function note($idOrder, $text)
    {
        try {
            $idOrder = (int) $idOrder;
            $text = NoHoldPayEvents::wireString($text, self::MAX_NOTE);
            if ($idOrder < 1 || $text === '') {
                return;
            }

            $message = new Message();
            $message->message = $text;
            $message->id_order = $idOrder;
            $message->private = 1;
            $message->add();
        } catch (\Throwable $e) {
            // A note is a diagnostic. Losing one must never be the thing that
            // turns a settled payment into a failed request.
            return;
        }
    }

    /**
     * The one object for this order, or a refusal.
     *
     * @param int $idOrder
     *
     * @return Order
     *
     * @throws NoHoldPaySettleException
     */
    private function order($idOrder)
    {
        $idOrder = (int) $idOrder;
        if (!isset($this->loaded[$idOrder])) {
            throw new NoHoldPaySettleException('noholdpay settle: this order was not loaded first');
        }

        return $this->loaded[$idOrder];
    }
}

class NoHoldPaySettle
{
    /** Prefix of the transaction id. Per PAYMENT, so every sibling order shares it. */
    const TX_PREFIX = 'nhp_';

    /**
     * Decimal places both PrestaShop's own total_paid column and our credit
     * ledger carry. Reading a float back at any wider scale produces digits the
     * column cannot hold, which the store refuses rather than rounds.
     */
    const ORDER_AMOUNT_SCALE = 6;

    /** Longest payment-method label. The column is 255 and is revalidated on every state change. */
    const MAX_PAYMENT_METHOD = 255;

    /** Substituted when the label is empty after sanitising. */
    const DEFAULT_PAYMENT_METHOD = 'NoHoldPay';

    // Refusals. Every one of them records NOTHING and holds for a human. They
    // are stored in a VARCHAR(64) diagnostic column, so they stay short.
    const REFUSED_NO_ORDERS = 'no_orders';
    const REFUSED_ORDER_UNREADABLE = 'order_unreadable';
    const REFUSED_ORDER_DUPLICATED = 'order_duplicated';
    const REFUSED_ORDER_MISSING = 'order_not_loadable';
    const REFUSED_ORDER_SETTLED = 'order_already_settled';
    const REFUSED_CURRENCY = 'currency_divergence';
    const REFUSED_QUOTE = 'quote_unreadable';
    const REFUSED_PRECISION = 'precision_unusable';
    const REFUSED_RECONCILE = 'order_set_does_not_reconcile';
    const REFUSED_TX_ID = 'transaction_id_unusable';
    const REFUSED_PAID_STATE = 'paid_state_unusable';

    // Conditions the webhook handler answers with a status. Named rather than
    // written as bare integers at the call sites, so the whole table is one
    // readable list and every arm of it is reachable from a test.
    const COND_METHOD_NOT_ALLOWED = 'method_not_allowed';
    const COND_TOKEN_UNREADABLE = 'url_token_unreadable';
    const COND_TOKEN_MISMATCH = 'url_token_mismatch';
    const COND_BODY_TOO_LARGE = 'body_too_large';
    const COND_INVALID_JSON = 'invalid_json';
    const COND_NO_DELIVERY_ID = 'no_delivery_id';
    const COND_DUPLICATE = 'duplicate';
    const COND_NOT_OUR_PAYMENT = 'not_our_payment';
    const COND_UNKNOWN_EVENT = 'unknown_event';
    const COND_LOOKUP_FAILED = 'lookup_failed';
    const COND_INPUT_REFUSED = 'input_refused';
    const COND_LOCK_UNAVAILABLE = 'lock_unavailable';
    const COND_SCHEMA_UNVERIFIED = 'schema_unverified';
    const COND_ALREADY_APPLIED = 'already_applied';
    const COND_REFUSED = 'refused';
    const COND_HANDLED = 'handled';
    const COND_CREDITED = 'credited';

    /**
     * The status table, by condition.
     *
     * The question each row answers is never whose fault the condition is, it
     * is only whether THIS SAME DELIVERY could succeed if it arrived again.
     * That is what separates 503 from 200, and it is why a database lookup that
     * could not answer is 503 while a payment that is genuinely not ours is
     * 200: collapsing "not found" and "could not look up" into one answer
     * discards a confirmed payment the first time the database hiccups.
     *
     * @return array condition => HTTP status
     */
    public static function statusTable()
    {
        return array(
            // A genuine delivery is a POST. Nothing else can become one later.
            self::COND_METHOD_NOT_ALLOWED => 405,
            // The token is configured and did not match: nothing here for this
            // caller, and no later attempt changes that.
            self::COND_TOKEN_MISMATCH => 404,
            // The token could not be READ. Answering 404 to that would discard
            // every delivery for as long as the configuration table is
            // unreachable, which is the same collapse as the lookup one below.
            self::COND_TOKEN_UNREADABLE => 503,
            self::COND_BODY_TOO_LARGE => 400,
            // The signature verified, so the bytes are what was meant and the
            // parse failure is deterministic.
            self::COND_INVALID_JSON => 400,
            // A delivery that cannot be deduplicated is refused before any
            // work, because re-applying it on every retry is worse.
            self::COND_NO_DELIVERY_ID => 400,
            // A 409 would be classified a permanent client error and the
            // delivery discarded outright on the FIRST attempt.
            self::COND_DUPLICATE => 200,
            self::COND_NOT_OUR_PAYMENT => 200,
            self::COND_UNKNOWN_EVENT => 200,
            self::COND_LOOKUP_FAILED => 503,
            // A value the store refused fails identically on every redelivery.
            self::COND_INPUT_REFUSED => 400,
            // Racing two credits is not an acceptable degraded mode.
            self::COND_LOCK_UNAVAILABLE => 503,
            self::COND_SCHEMA_UNVERIFIED => 503,
            self::COND_ALREADY_APPLIED => 200,
            self::COND_REFUSED => 200,
            self::COND_HANDLED => 200,
            self::COND_CREDITED => 200,
        );
    }

    /**
     * @param mixed $condition
     *
     * @return int 503 for anything unmapped. A condition nobody wrote a row for
     *             is a path nobody reasoned about, and keeping the delivery
     *             alive is the only answer that cannot lose money. Post-credit
     *             answers never come through here - they come off the armed
     *             flag - so this fallback can never turn a settled payment into
     *             a retry.
     */
    public static function statusForCondition($condition)
    {
        $table = self::statusTable();
        if (!is_string($condition) || !isset($table[$condition])) {
            return 503;
        }

        return $table[$condition];
    }

    /**
     * The status for a signature refusal.
     *
     * The load-bearing divergence from the WooCommerce and OpenCart siblings is
     * signature_mismatch. They answer 401, which our dispatcher classifies as a
     * permanent client error and terminalizes on the FIRST attempt - so a
     * mistyped or half-rotated secret permanently discards a confirmed payment
     * during setup, which is exactly when a secret is most likely to be wrong.
     * A forger granted nine pointless retries costs nothing. A merchant losing
     * a confirmed payment costs real money.
     *
     * @param mixed $reason from NoHoldPayWebhook::failureReason()
     *
     * @return int|null null when the delivery is authentic and there is nothing
     *                  to answer yet
     */
    public static function statusForSignatureReason($reason)
    {
        if ($reason === null) {
            return null;
        }
        if (!is_string($reason) || $reason === '') {
            return 500;
        }

        // A well-formed header is something only a caller speaking this
        // protocol produces, so its absence is a scanner rather than a delivery.
        if ($reason === 'no_signature_header' || $reason === 'malformed_header') {
            return 401;
        }
        // Says exactly what is wrong, and the next attempt carries a fresh
        // timestamp. A production incident on the OpenCart sibling was a server
        // clock 331 seconds out of sync.
        if (strpos($reason, 'timestamp_skew:') === 0) {
            return 408;
        }

        // no_secret, empty_body, signature_mismatch and anything the reason
        // vocabulary grows later. All retryable: a missing secret means the
        // merchant is mid-setup, a truncated body is a receive-side condition,
        // and a reason this module does not recognise is not evidence of
        // forgery.
        return 500;
    }

    /**
     * The status for a re-verification verdict.
     *
     * Only transient may answer non-2xx, and it is also the only verdict under
     * which the caller must record NOTHING - not the delivery id, not a note -
     * so that the platform's redelivery is still able to settle.
     *
     * @param mixed $verdict
     *
     * @return int
     */
    public static function statusForVerdict($verdict)
    {
        return NoHoldPayVerify::isRetryable($verdict) ? 503 : 200;
    }

    /**
     * The status for a store refusal.
     *
     * @param mixed $e
     *
     * @return int
     */
    public static function statusForStoreException($e)
    {
        if (!($e instanceof NoHoldPayStoreException)) {
            return 503;
        }
        if ($e->isDuplicate()) {
            return self::statusForCondition(self::COND_DUPLICATE);
        }
        if ($e->isRetryable()) {
            return self::statusForCondition(self::COND_LOOKUP_FAILED);
        }

        return self::statusForCondition(self::COND_INPUT_REFUSED);
    }

    /**
     * The transaction id for a payment.
     *
     * Keyed on the PAYMENT id and stable for its whole lifecycle. An envelope
     * id would differ for every event and defeat any duplicate detection that
     * keys on it. Because it is per-payment and not per-order, the ledger key
     * is the PAIR (transaction_id, id_order), and the same value is handed to
     * every sibling order's credit - which is correct, because it is one
     * payment.
     *
     * @param mixed $paymentId
     *
     * @return string|null null when the id is not one we are willing to key on.
     *                     Deliberately NOT trimmed or otherwise repaired: a
     *                     normalised key is one that no longer matches what the
     *                     row was found by.
     */
    public static function transactionId($paymentId)
    {
        if (!is_string($paymentId) || $paymentId === '') {
            return null;
        }

        $txId = self::TX_PREFIX . $paymentId;
        if (strlen($txId) > NoHoldPayStore::LEN_TRANSACTION_ID) {
            return null;
        }

        // Must survive the scrubber UNCHANGED, which is a test and not a fix.
        // Anything the scrubber would alter carries a control byte, invalid
        // UTF-8, a run of spaces or whitespace at an end, and a key that was
        // quietly repaired is a key that no longer identifies the payment the
        // row was found by. An ordinary character the scrubber leaves alone,
        // an inner space included, is carried verbatim.
        if (NoHoldPayEvents::wireString($txId, NoHoldPayStore::LEN_TRANSACTION_ID) !== $txId) {
            return null;
        }

        return $txId;
    }

    /**
     * An order total, as a decimal string.
     *
     * PrestaShop hands total_paid back as a float, because its own object
     * definition types the DECIMAL(20,6) column that way. Rendering that float
     * at the money layer's own scale of eight produces digits the column cannot
     * hold, and the store refuses them rather than rounding - a refusal on a
     * perfectly ordinary order. So a float is rendered at the column's own
     * scale, and a string carrying more places than the column has is treated
     * as unreadable, because it did not come from that column.
     *
     * @param mixed $value
     *
     * @return string|null
     */
    public static function orderAmount($value)
    {
        if (is_float($value) || is_int($value)) {
            if (!is_finite((float) $value) || (float) $value < 0) {
                return null;
            }

            return NoHoldPayMoney::normalise(sprintf('%.' . self::ORDER_AMOUNT_SCALE . 'F', $value));
        }

        $normalised = NoHoldPayMoney::normalise($value);
        if ($normalised === null) {
            return null;
        }

        $dot = strpos($normalised, '.');
        if ($dot !== false && strlen($normalised) - $dot - 1 > self::ORDER_AMOUNT_SCALE) {
            return null;
        }

        return $normalised;
    }

    /**
     * The payment-method label, sanitised for a column PrestaShop revalidates
     * on every single state change.
     *
     * orders.payment is validated by a pattern that rejects angle brackets and
     * braces and, because the pattern carries the unicode modifier, returns
     * false outright on invalid UTF-8. Every state change re-runs it over the
     * whole object, so a label that passed once would start failing the day a
     * merchant's shop name changed.
     *
     * @param mixed $raw
     *
     * @return string never empty
     */
    public static function paymentMethodLabel($raw)
    {
        $text = NoHoldPayEvents::wireString($raw, self::MAX_PAYMENT_METHOD);
        $text = str_replace(array('<', '>', '{', '}'), ' ', $text);

        $collapsed = preg_replace('/ {2,}/', ' ', $text);
        $text = is_string($collapsed) ? trim($collapsed) : '';

        return $text === '' ? self::DEFAULT_PAYMENT_METHOD : $text;
    }

    /**
     * May this event act on an order set that has already been paid?
     *
     * Read once, before any write. The reachable failure without it: an expired
     * event is delivered and hits a transient 503, a confirmed event settles
     * ten minutes later, and the expired retry lands inside the retry ladder,
     * cancels a paid order and restores its stock, with the merchant holding
     * the crypto.
     *
     * @param mixed $event
     * @param array $orders snapshots from the gateway
     *
     * @return bool true when the event must be refused
     */
    public static function blockedBySettledOrder($event, array $orders)
    {
        if (NoHoldPayEvents::maySupersedeSettledOrder($event)) {
            return false;
        }

        foreach ($orders as $order) {
            if (is_array($order) && !empty($order['settled'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does this order set add up to what we quoted?
     *
     * Pure. The whole set is checked BEFORE any write, so a set that does not
     * reconcile records nothing at all rather than crediting the siblings that
     * happened to come first.
     *
     * The gate is a TOLERANCE and not an equality, and that is not laxity. Each
     * sibling's total is an independent rounding of its own package subtotal
     * while the snapshot is one rounding of the whole cart, so the difference
     * is reachable on a default install through per-package rounding of a cart
     * rule. It is also SIGNED - measured at both plus and minus one minor unit
     * across a sweep of discount percentages - so a shortfall-only gate would
     * refuse every overshooting cart. One minor unit per order, either way.
     *
     * @param array $orders    snapshots from the gateway
     * @param array $row       the stored payment row
     * @param mixed $precision the shop's computing precision
     *
     * @return array ok bool, refusal string|null, sum string|null
     */
    public static function reconcile(array $orders, array $row, $precision)
    {
        // Not clamped to a default. A precision this module could not read is
        // one it cannot size a tolerance from, and guessing low would widen the
        // allowance to a whole currency unit per order.
        if (!is_int($precision) || $precision < 0 || $precision > NoHoldPayMoney::SCALE) {
            return self::reconcileResult(false, self::REFUSED_PRECISION, null);
        }

        if (count($orders) === 0) {
            return self::reconcileResult(false, self::REFUSED_NO_ORDERS, null);
        }

        $quoted = NoHoldPayMoney::normalise(
            array_key_exists('quoted_amount', $row) ? $row['quoted_amount'] : null
        );
        // A zero snapshot is refused rather than recorded as a harmless zero.
        // Recording zero and then entering a paid state hands the order to the
        // invoice loop, which invents the whole outstanding total as a second
        // payment nobody sent.
        if ($quoted === null || NoHoldPayMoney::cmp($quoted, '0') !== 1) {
            return self::reconcileResult(false, self::REFUSED_QUOTE, null);
        }

        $quotedCurrency = array_key_exists('quoted_id_currency', $row) ? (int) $row['quoted_id_currency'] : 0;
        if ($quotedCurrency < 1) {
            return self::reconcileResult(false, self::REFUSED_QUOTE, null);
        }

        $sum = '0';
        $seen = array();

        foreach ($orders as $order) {
            if (!is_array($order) || !isset($order['id']) || !isset($order['id_currency'])) {
                return self::reconcileResult(false, self::REFUSED_ORDER_UNREADABLE, null);
            }

            $idOrder = (int) $order['id'];
            if ($idOrder < 1) {
                return self::reconcileResult(false, self::REFUSED_ORDER_UNREADABLE, null);
            }
            // Not reachable from our own table, whose key is the pair, but this
            // is a public entry point and a repeated id would both double the
            // sum and credit the same order twice.
            if (isset($seen[$idOrder])) {
                return self::reconcileResult(false, self::REFUSED_ORDER_DUPLICATED, null);
            }
            $seen[$idOrder] = true;

            // Refuse rather than reconcile across currencies. A numeric
            // comparison between two currencies picks a winner by exchange rate
            // rather than by correctness.
            if ((int) $order['id_currency'] !== $quotedCurrency) {
                return self::reconcileResult(false, self::REFUSED_CURRENCY, null);
            }

            $amount = self::orderAmount(isset($order['total_paid']) ? $order['total_paid'] : null);
            if ($amount === null) {
                return self::reconcileResult(false, self::REFUSED_ORDER_UNREADABLE, null);
            }

            $sum = NoHoldPayMoney::add($sum, $amount);
            if ($sum === null) {
                return self::reconcileResult(false, self::REFUSED_ORDER_UNREADABLE, null);
            }
        }

        if (!NoHoldPayMoney::withinTolerance($sum, $quoted, count($orders), $precision)) {
            return self::reconcileResult(false, self::REFUSED_RECONCILE, $sum);
        }

        return self::reconcileResult(true, null, $sum);
    }

    /**
     * The crypto figures from a webhook payload, ready to append to a note.
     *
     * ONLY the display companions are read, and when one is absent the figure
     * is omitted entirely rather than falling back to the raw field. Crypto is
     * transmitted in the smallest unit, so the raw field for a Bitcoin payment
     * worth about eight dollars reads as thirteen thousand coins, and the
     * decimal count lives on the coin record where nothing here can see it. The
     * refunded event is the live trap: it carries the raw amount with no
     * companion at all.
     *
     * The pure credit layer applies the same rule to the note it builds for the
     * settle path. This copy serves the arms that record no money, which never
     * reach that layer. Both are held to it by a static gate that rejects the
     * raw field names anywhere in the module.
     *
     * @param array $data the webhook data object
     *
     * @return string leading space included, or the empty string
     */
    public static function displayFigures(array $data)
    {
        $labels = NoHoldPayEvents::figureCaptions(array(
            'display_amount_received',
            'display_overpaid_amount',
            'display_shortfall',
        ));
        $bits = array();

        foreach ($labels as $key => $caption) {
            if (!isset($data[$key])) {
                continue;
            }
            // Strings and integers only. A float is rendered with whatever the
            // precision setting says, and a boolean true renders as 1, which
            // reads as a perfectly plausible figure in a sentence a human is
            // about to act on.
            if (!is_string($data[$key]) && !is_int($data[$key])) {
                continue;
            }

            $value = NoHoldPayEvents::wireString($data[$key], 64);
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
     * The merchant-facing sentence for a refusal.
     *
     * Every one of them states plainly that nothing was recorded and no order
     * was marked paid, because a note that only describes the fault reads as
     * informational and the merchant ships the goods. The figures are fiat and
     * are rendered directly - a fiat amount has no display companion and needs
     * none.
     *
     * @param mixed $reason
     * @param mixed $sum    the summed order totals, when one was reached
     * @param array $row    the stored payment row
     *
     * @return string
     */
    public static function refusalNote($reason, $sum, array $row)
    {
        $tail = ' Nothing was recorded and no order was marked paid. The funds are in your own wallet.'
            . ' Check this against the payment in your NoHoldPay dashboard before you ship.';

        if ($reason === self::REFUSED_CURRENCY) {
            return 'NoHoldPay: an order for this payment is in a different currency than the one the'
                . ' payment was quoted in.' . $tail;
        }

        if ($reason === self::REFUSED_RECONCILE) {
            return 'NoHoldPay: this checkout produced order totals that do not add up to what NoHoldPay'
                . ' was asked to collect.' . self::amounts($sum, $row) . $tail;
        }

        if ($reason === self::REFUSED_ORDER_SETTLED) {
            return 'NoHoldPay: an order for this payment was already marked paid before this confirmation'
                . ' arrived, so it was not paid again. Nothing further was recorded. Check that the order'
                . ' was not also paid by another method.';
        }

        if ($reason === self::REFUSED_ORDER_MISSING || $reason === self::REFUSED_NO_ORDERS) {
            return 'NoHoldPay: the orders this payment belongs to could not be read, so there was nothing'
                . ' safe to record against.' . $tail;
        }

        if ($reason === self::REFUSED_PAID_STATE) {
            return 'NoHoldPay: the order status to mark a paid order with could not be read, so nothing was'
                . ' recorded rather than taking the money and leaving the order unpaid. Open the NoHoldPay'
                . ' settings page and check the status settings, then use Re-verify on the order.' . $tail;
        }

        return 'NoHoldPay: this payment could not be reconciled against its orders (' . self::label($reason)
            . ').' . $tail;
    }

    /** @var NoHoldPayStore */
    private $store;

    /** @var NoHoldPayOrderGateway */
    private $orders;

    /** @var string */
    private $methodLabel;

    /** @var int */
    private $precision;

    /** @var int */
    private $confirmedStateId;

    /**
     * Armed on the line before the first irreversible call and NEVER cleared.
     *
     * @var bool
     */
    private $creditInFlight = false;

    /**
     * A callable that answers the precision for ONE payment row, or null when a
     * fixed precision was supplied instead.
     *
     * @var callable|null
     */
    private $precisionResolver = null;

    /**
     * @param NoHoldPayStore        $store
     * @param NoHoldPayOrderGateway $orders
     * @param mixed                 $methodLabel      shown on the order payment row
     * @param mixed                 $precision        an int, or a callable taking the
     *                                                payment row and answering one
     * @param mixed                 $confirmedStateId the paid state to move into
     */
    public function __construct(
        NoHoldPayStore $store,
        NoHoldPayOrderGateway $orders,
        $methodLabel,
        $precision,
        $confirmedStateId
    ) {
        $this->store = $store;
        $this->orders = $orders;
        $this->methodLabel = self::paymentMethodLabel($methodLabel);
        $this->confirmedStateId = (int) $confirmedStateId;

        // A CALLABLE, not just an int, because one settle object legitimately
        // outlives one payment. The reconciler holds a single instance and
        // loops rows through it, so a precision frozen at construction sizes
        // every later payment's tolerance from whichever payment happened to
        // build the object. An int is still accepted and still means exactly
        // what it meant.
        if (is_callable($precision)) {
            $this->precisionResolver = $precision;
            $this->precision = -1;
        } else {
            $this->precision = is_int($precision) ? $precision : -1;
        }
    }

    /**
     * The computing precision this payment's tolerance must be sized in.
     *
     * THE TOLERANCE IS ONE MINOR UNIT PER ORDER, so the unit it counts decides
     * how much divergence between the order totals and the quote is admitted.
     * That unit belongs to the currency the payment was QUOTED in, which the
     * row carries. Sizing it from the shop's ambient currency instead widens
     * the allowance a hundredfold on a shop whose default carries no decimals
     * while its orders carry two, and refuses legitimate multi-package carts on
     * the reverse pairing.
     *
     * @param array $row the payment row being settled
     *
     * @return int -1 when it could not be read, which reconcile() refuses on
     */
    private function precisionFor(array $row)
    {
        if ($this->precisionResolver === null) {
            return $this->precision;
        }

        $resolved = call_user_func($this->precisionResolver, $row);

        return is_int($resolved) ? $resolved : -1;
    }

    /**
     * Has anything irreversible been attempted in this request?
     *
     * The webhook handler's outermost catch branches on THIS, not on a list of
     * wrapped statements.
     *
     * @return bool
     */
    public function creditInFlight()
    {
        return $this->creditInFlight;
    }

    /**
     * Record the money and advance every order of this payment.
     *
     * @param array $row           the stored payment row, re-read under the lock
     * @param array $idOrders      every id_order this payment created
     * @param mixed $status        the terminal status to stamp
     * @param array $templateVars  variables for the state-change mail
     *
     * @return array applied bool, refusal string|null, credited int[],
     *               skipped int[], sum string|null, note string, stamped bool
     */
    public function apply(array $row, array $idOrders, $status, array $templateVars)
    {
        $idPayment = array_key_exists('id_nhp_payment', $row) ? (int) $row['id_nhp_payment'] : 0;
        $paymentId = array_key_exists('payment_id', $row) && is_string($row['payment_id'])
            ? $row['payment_id']
            : '';

        $txId = self::transactionId($paymentId);
        if ($idPayment < 1 || $txId === null) {
            return $this->refuse(self::REFUSED_TX_ID, array(), null, $row);
        }

        // The whole set is read before anything is written, so a set that
        // cannot be read records nothing at all.
        $snapshots = array();
        foreach ($idOrders as $idOrder) {
            $snapshot = $this->orders->load($idOrder);
            if ($snapshot === null) {
                return $this->refuse(self::REFUSED_ORDER_MISSING, $snapshots, null, $row);
            }
            $snapshots[] = $snapshot;
        }

        // Whether we may act at all comes before whether the money adds up.
        if (self::blockedBySettledOrder(self::settleEventFor($status), $snapshots)) {
            return $this->refuse(self::REFUSED_ORDER_SETTLED, $snapshots, null, $row);
        }

        $check = self::reconcile($snapshots, $row, $this->precisionFor($row));
        if ($check['ok'] !== true) {
            return $this->refuse($check['refusal'], $snapshots, $check['sum'], $row);
        }

        // Every precondition that can be known before the loop is checked before
        // the loop. An unusable paid state used to be caught inside it, by the
        // gateway raising on the move - which is a correct refusal in the wrong
        // place, because the credit for that order had already committed and the
        // append-only payment row core cannot delete was already written. The
        // merchant was then left holding a paid order stuck in the awaiting
        // state, which is the exact shape of the defect this ordering exists to
        // prevent. Refusing here costs a delivery that retries. Refusing one
        // line later costs an irreversible write.
        //
        // The gateway keeps its own guard on the same condition. That one is
        // now unreachable through this path and is deliberately left in place:
        // it is the last defence for any future caller that does not come
        // through here.
        if ($this->confirmedStateId < 1) {
            return $this->refuse(self::REFUSED_PAID_STATE, $snapshots, $check['sum'], $row);
        }

        $credited = array();
        $skipped = array();

        foreach ($snapshots as $snapshot) {
            // THIS order's own total, never the cart quote. Passing the quote
            // into this loop credits the whole quote once per sibling.
            $amount = self::orderAmount($snapshot['total_paid']);
            $idOrder = (int) $snapshot['id'];
            $recordedAlready = false;

            try {
                // The database refuses the second credit of this order, rather
                // than a SELECT of ours deciding it. The row goes in BEFORE the
                // money moves, so the guard survives our own bookkeeping
                // failing afterwards.
                $this->store->insertCreditLedgerRow($txId, $idOrder, $amount);
            } catch (\Throwable $e) {
                if ($e instanceof NoHoldPayStoreException && $e->isDuplicate()) {
                    // A previous attempt already recorded the money for THIS
                    // order. Not crediting it again is what makes a retry
                    // converge rather than pay twice, and the sibling that was
                    // never credited is still reached by the rest of this loop.
                    $recordedAlready = true;
                } else {
                    throw $e;
                }
            }

            // The state move is decided SEPARATELY from the credit, because the
            // attempt that recorded the money can have died between the two.
            // The order then carries a full payment while still sitting in the
            // awaiting state, and a retry that skipped the whole order on the
            // ledger key alone would leave it there permanently: the paid-state
            // hook never fires, so every accounting and fulfilment integration
            // on the shop misses the order, the buyer is never told, and the
            // applied stamp written at the end of this method stops any later
            // event from revisiting it. Measured, not imagined - a throw
            // injected between the credit and the advance produced exactly that
            // order, and the next settle-class event left it exactly that way.
            // Skipped when the order is already there, so a repeat delivery does
            // not pile up history rows or mail the buyer twice.
            //
            // The first clause is now unreachable from this method: an unusable
            // paid state is refused above, before anything is credited. It is
            // kept because without it a zero would compare equal to a zero and
            // the order would be credited and never advanced with nothing said,
            // and because a future caller reaching this loop by another route
            // would meet that hazard again. Defence in depth, not the guard.
            $needsAdvance = $this->confirmedStateId < 1
                || (int) $snapshot['current_state'] !== $this->confirmedStateId;

            if (!$recordedAlready || $needsAdvance) {
                // ARMED HERE, on the line before the first irreversible call for
                // this order, and never cleared. Both calls below are
                // irreversible - one writes an append-only payment row core
                // cannot delete, the other fires hooks, mails the buyer and
                // burns an invoice number - so the flag is armed once, from
                // whether ANY of them is about to run, rather than restated in
                // front of each. A third irreversible call added between them
                // stays covered.
                $this->creditInFlight = true;
            }

            if (!$recordedAlready) {
                $this->orders->credit($idOrder, $amount, $this->methodLabel, $txId);
            }
            if ($needsAdvance) {
                $this->orders->advance($idOrder, $this->confirmedStateId, $templateVars);
            }

            if ($recordedAlready) {
                $skipped[] = $idOrder;
            } else {
                $credited[] = $idOrder;
            }
        }

        // Stamped inside the caller's lock, in one statement with the status.
        // It is the sole guard the second settle-class event of a payment reads,
        // and a payment left unstamped is one that re-enters this method.
        $stamped = $this->store->markApplied($idPayment, $status);

        return array(
            'applied' => true,
            'refusal' => null,
            'credited' => $credited,
            'skipped' => $skipped,
            'sum' => $check['sum'],
            'note' => '',
            'stamped' => $stamped,
        );
    }

    /**
     * Record nothing, tell every order why, and report it.
     *
     * Written once so that "a refusal records nothing" is a property of this
     * class rather than something each branch remembers.
     *
     * @param mixed $reason
     * @param array $snapshots
     * @param mixed $sum
     * @param array $row
     *
     * @return array
     */
    private function refuse($reason, array $snapshots, $sum, array $row)
    {
        $note = self::refusalNote($reason, $sum, $row);

        foreach ($snapshots as $snapshot) {
            if (is_array($snapshot) && isset($snapshot['id'])) {
                $this->orders->note((int) $snapshot['id'], $note);
            }
        }

        return array(
            'applied' => false,
            'refusal' => (string) $reason,
            'credited' => array(),
            'skipped' => array(),
            'sum' => $sum,
            'note' => $note,
            'stamped' => false,
        );
    }

    /**
     * Which settle-class event produced this stamped status.
     *
     * Only used to ask the settled-order predicate its question in the same
     * vocabulary the non-settle arms ask it in. Neither settle-class event may
     * supersede a settled order, so the answer is the same either way - what
     * this avoids is a second, differently worded copy of that rule.
     *
     * @param mixed $status
     *
     * @return string
     */
    private static function settleEventFor($status)
    {
        return $status === 'overpaid' ? 'payment.overpaid' : 'payment.confirmed';
    }

    /**
     * @param bool        $ok
     * @param string|null $refusal
     * @param string|null $sum
     *
     * @return array
     */
    private static function reconcileResult($ok, $refusal, $sum)
    {
        return array('ok' => $ok === true, 'refusal' => $refusal, 'sum' => $sum);
    }

    /**
     * The two fiat figures, when both are readable.
     *
     * @param mixed $sum
     * @param array $row
     *
     * @return string leading space included, or the empty string
     */
    private static function amounts($sum, array $row)
    {
        $quoted = NoHoldPayMoney::normalise(
            array_key_exists('quoted_amount', $row) ? $row['quoted_amount'] : null
        );
        if ($quoted === null || !is_string($sum) || $sum === '') {
            return '';
        }

        $currency = NoHoldPayEvents::wireString(
            array_key_exists('quoted_currency', $row) ? $row['quoted_currency'] : '',
            8
        );
        $suffix = $currency === '' ? '' : ' ' . $currency;

        return ' NoHoldPay was asked to collect ' . $quoted . $suffix . ' and the orders total '
            . $sum . $suffix . '.';
    }

    /**
     * A refusal name safe to drop into a sentence a human reads.
     *
     * @param mixed $value
     *
     * @return string
     */
    private static function label($value)
    {
        if (!is_string($value) || !preg_match('/\A[a-z0-9_]{1,64}\z/', $value)) {
            return 'unrecognised';
        }

        return $value;
    }
}
