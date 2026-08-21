<?php
/**
 * The settle layer is where money stops being reversible, so every decision it
 * makes is a pure static or runs against an injected collaborator, and this file
 * exercises all of them with no database, no network and no PrestaShop.
 *
 * The properties under test are the ones that decide whether a confirmed
 * payment is credited once, credited twice, or discarded: that a multi-order
 * cart is validated as a SET before anything is written, that each order is then
 * credited its OWN total rather than the cart quote, that the reconciliation is
 * a two-sided tolerance rather than an equality, that a currency divergence
 * refuses rather than converts, that the credit flag is armed BEFORE the
 * irreversible call and not after, and that every condition on the endpoint maps
 * to the status its retryability demands.
 */

/**
 * Stands in for PrestaShop's driver, so the real store builds and issues real
 * statements and the test reads back the exact bytes.
 *
 * A failure is injected by SQL substring rather than by call index, so a test
 * says "the credit ledger insert fails" instead of "the third statement fails"
 * and stays readable when a statement is added somewhere earlier.
 */
class NoHoldPaySettleFakeDb implements NoHoldPayDbHandle
{
    /** @var array every statement issued, in order */
    public $queries = array();

    /** @var array queued selectRow results */
    public $rowQueue = array();

    /** @var array queued selectAll results */
    public $allQueue = array();

    /** @var array pending array('needle' => string, 'error' => int), first match consumed */
    public $failures = array();

    /** @var array queued affected-row counts */
    public $affectedQueue = array();

    /** @var int the affected-row count when nothing is queued */
    public $affected = 1;

    /** @var int */
    public $insertId = 1;

    /** @var int the driver error number reported for the statement just issued */
    private $error = 0;

    /**
     * @param string $value
     *
     * @return string
     */
    public function escape($value)
    {
        return addslashes($value);
    }

    /**
     * @param string $sql
     *
     * @return array|false
     */
    public function selectRow($sql)
    {
        $this->record($sql);
        $row = array_shift($this->rowQueue);

        return $row === null ? false : $row;
    }

    /**
     * @param string $sql
     *
     * @return array
     */
    public function selectAll($sql)
    {
        $this->record($sql);
        $rows = array_shift($this->allQueue);

        return $rows === null ? array() : $rows;
    }

    /**
     * @param string $sql
     *
     * @return bool
     */
    public function write($sql)
    {
        $this->record($sql);

        return true;
    }

    /**
     * @return int
     */
    public function insertId()
    {
        return $this->insertId;
    }

    /**
     * @return int
     */
    public function affectedRows()
    {
        if ($this->affectedQueue !== array()) {
            return (int) array_shift($this->affectedQueue);
        }

        return $this->affected;
    }

    /**
     * @return int
     */
    public function errorNumber()
    {
        return $this->error;
    }

    /**
     * How many statements carried this fragment.
     *
     * @param string $needle
     *
     * @return int
     */
    public function countContaining($needle)
    {
        $found = 0;
        foreach ($this->queries as $sql) {
            if (strpos($sql, $needle) !== false) {
                ++$found;
            }
        }

        return $found;
    }

    /**
     * @param string $needle
     *
     * @return string '' when nothing matched
     */
    public function firstContaining($needle)
    {
        foreach ($this->queries as $sql) {
            if (strpos($sql, $needle) !== false) {
                return $sql;
            }
        }

        return '';
    }

    /**
     * @param string $sql
     *
     * @return void
     */
    private function record($sql)
    {
        $this->queries[] = $sql;
        $this->error = 0;

        foreach ($this->failures as $index => $failure) {
            if (strpos($sql, $failure['needle']) !== false) {
                $this->error = (int) $failure['error'];
                unset($this->failures[$index]);
                break;
            }
        }
    }
}

/**
 * Stands in for everything this module does to a PrestaShop order.
 *
 * The observer is the point of the class: it is invoked at the TOP of the two
 * irreversible calls, so a test can read the credit flag at the instant the
 * platform is entered rather than after it returns. A flag armed after the call
 * would look identical from the outside once the call succeeded.
 */
class NoHoldPaySettleFakeGateway implements NoHoldPayOrderGateway
{
    /** @var array id => snapshot, or id => null for an order that cannot be read */
    public $snapshots = array();

    /** @var array ids passed to load(), in order */
    public $loads = array();

    /** @var array one entry per credit attempt */
    public $credits = array();

    /** @var array one entry per state move */
    public $advances = array();

    /** @var array one entry per note */
    public $notes = array();

    /** @var int the order id whose credit raises, 0 for none */
    public $throwOnCredit = 0;

    /** @var int the order id whose state move raises, 0 for none */
    public $throwOnAdvance = 0;

    /** @var mixed callable($stage), invoked before either irreversible call records anything */
    public $observe = null;

    /**
     * @param int $idOrder
     *
     * @return array|null
     */
    public function load($idOrder)
    {
        $idOrder = (int) $idOrder;
        $this->loads[] = $idOrder;

        return array_key_exists($idOrder, $this->snapshots) ? $this->snapshots[$idOrder] : null;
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
        $this->watch('credit');
        $this->credits[] = array(
            'id' => (int) $idOrder,
            'amount' => $amount,
            'method' => $method,
            'tx' => $txId,
        );

        if ($this->throwOnCredit === (int) $idOrder) {
            throw new NoHoldPaySettleException('the order refused the payment record');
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
        $this->watch('advance');
        $this->advances[] = array(
            'id' => (int) $idOrder,
            'state' => (int) $idOrderState,
            'vars' => $templateVars,
        );

        if ($this->throwOnAdvance === (int) $idOrder) {
            throw new NoHoldPaySettleException('the order refused the state change');
        }
    }

    /**
     * @param int    $idOrder
     * @param string $text
     *
     * @return void
     */
    public function note($idOrder, $text)
    {
        $this->notes[] = array('id' => (int) $idOrder, 'text' => (string) $text);
    }

    /**
     * @param string $stage
     *
     * @return void
     */
    private function watch($stage)
    {
        if (is_callable($this->observe)) {
            call_user_func($this->observe, $stage);
        }
    }
}

return function ($t) {
    // ------------------------------------------------------------------
    // Builders. Written as closures so every case reads as a table row.
    // ------------------------------------------------------------------

    $snapshot = function ($id, $total, $currency = 1, $settled = false, $state = 3) {
        return array(
            'id' => $id,
            'id_currency' => $currency,
            'total_paid' => $total,
            'current_state' => $state,
            'reference' => 'ABCDEFGHI',
            'settled' => $settled,
        );
    };

    $row = function (array $over = array()) {
        return array_merge(array(
            'id_nhp_payment' => 42,
            'payment_id' => 'pay_a1b2c3d4',
            'quoted_amount' => '30.80',
            'quoted_currency' => 'EUR',
            'quoted_id_currency' => 1,
            'applied_at' => null,
        ), $over);
    };

    // A settle object wired to fakes, handed back with both of them so a case
    // can read what the platform was actually asked to do.
    $rig = function (array $snapshots, $precision = 2, $stateId = 2) {
        $db = new NoHoldPaySettleFakeDb();
        $gateway = new NoHoldPaySettleFakeGateway();
        $gateway->snapshots = $snapshots;
        $store = new NoHoldPayStore($db);
        $settle = new NoHoldPaySettle($store, $gateway, 'NoHoldPay', $precision, $stateId);

        return array('db' => $db, 'gateway' => $gateway, 'store' => $store, 'settle' => $settle);
    };

    // ==================================================================
    // orderAmount - the float hop PrestaShop forces on us
    // ==================================================================
    $t->eq('a float order total is rendered at the column scale', NoHoldPaySettle::orderAmount(45.6), '45.6');
    $t->eq('a float carrying binary noise is not carried into the ledger', NoHoldPaySettle::orderAmount(0.1 + 0.2), '0.3');
    $t->eq('an integer order total is accepted', NoHoldPaySettle::orderAmount(19), '19');
    $t->eq('a zero order total is a readable zero', NoHoldPaySettle::orderAmount(0.0), '0');
    $t->eq('a six-decimal string survives unchanged', NoHoldPaySettle::orderAmount('11.123456'), '11.123456');
    $t->eq('a trailing-zero string is canonicalised', NoHoldPaySettle::orderAmount('11.100000'), '11.1');
    $t->null('a seven-decimal string is not from this column', NoHoldPaySettle::orderAmount('11.1234567'));
    $t->null('a negative float is refused', NoHoldPaySettle::orderAmount(-1.0));
    $t->null('a negative string is refused', NoHoldPaySettle::orderAmount('-1.00'));
    $t->null('an infinite float is refused', NoHoldPaySettle::orderAmount(INF));
    $t->null('a NaN order total is refused', NoHoldPaySettle::orderAmount(NAN));
    $t->null('a null order total is refused', NoHoldPaySettle::orderAmount(null));
    $t->null('an array order total is refused', NoHoldPaySettle::orderAmount(array('45.60')));
    $t->null('a boolean order total is refused', NoHoldPaySettle::orderAmount(true));
    $t->null('an order total with a trailing newline is refused', NoHoldPaySettle::orderAmount("45.60\n"));

    // ==================================================================
    // paymentMethodLabel - revalidated by PrestaShop on every state change
    // ==================================================================
    $t->eq('an ordinary label is left alone', NoHoldPaySettle::paymentMethodLabel('NoHoldPay'), 'NoHoldPay');
    $t->eq('angle brackets are removed', NoHoldPaySettle::paymentMethodLabel('Pay <b>now</b>'), 'Pay b now /b');
    $t->eq('braces are removed', NoHoldPaySettle::paymentMethodLabel('Pay {now}'), 'Pay now');
    $t->eq('an empty label falls back rather than failing validation', NoHoldPaySettle::paymentMethodLabel(''), 'NoHoldPay');
    $t->eq('a label of only brackets falls back', NoHoldPaySettle::paymentMethodLabel('<>{}'), 'NoHoldPay');
    $t->eq('a non-string label falls back', NoHoldPaySettle::paymentMethodLabel(array('x')), 'NoHoldPay');
    $t->eq('a newline in a label becomes a space', NoHoldPaySettle::paymentMethodLabel("Pay\nnow"), 'Pay now');
    $t->eq('invalid UTF-8 is scrubbed rather than stored', NoHoldPaySettle::paymentMethodLabel("Pay\xC3\x28now"), 'Pay(now');
    $t->eq('a label is capped at the column width', strlen(NoHoldPaySettle::paymentMethodLabel(str_repeat('a', 400))), 255);

    // ==================================================================
    // transactionId - per PAYMENT, so every sibling order shares it
    // ==================================================================
    $t->eq('a payment id becomes a prefixed transaction id', NoHoldPaySettle::transactionId('pay_1'), 'nhp_pay_1');
    $t->null('an empty payment id has no transaction id', NoHoldPaySettle::transactionId(''));
    $t->null('a non-string payment id has no transaction id', NoHoldPaySettle::transactionId(1234));
    $t->null('a null payment id has no transaction id', NoHoldPaySettle::transactionId(null));
    // Not repaired. A trailing space is what the scrubber would silently
    // remove, and a key it altered is one that no longer identifies the payment
    // the row was found by, so it is refused instead.
    $t->null('a payment id with a trailing space is refused rather than trimmed', NoHoldPaySettle::transactionId('pay_1 '));
    $t->null('a payment id with a trailing newline is refused', NoHoldPaySettle::transactionId("pay_1\n"));
    // A space INSIDE the id survives the scrubber untouched, so it is carried
    // verbatim. Refusing it would be normalising by another name.
    $t->eq('a payment id with an inner space is carried verbatim', NoHoldPaySettle::transactionId('pay 1'), 'nhp_pay 1');
    $t->null('a payment id carrying a control byte is refused', NoHoldPaySettle::transactionId("pay\x01_1"));
    $t->null('a payment id longer than the ledger key is refused', NoHoldPaySettle::transactionId(str_repeat('p', 200)));
    $t->eq(
        'a payment id that exactly fills the ledger key is accepted',
        NoHoldPaySettle::transactionId(str_repeat('p', NoHoldPayStore::LEN_TRANSACTION_ID - 4)),
        'nhp_' . str_repeat('p', NoHoldPayStore::LEN_TRANSACTION_ID - 4)
    );

    // ==================================================================
    // reconcile - the whole order set, before any write
    // ==================================================================
    $one = array($snapshot(11, '30.80'));
    $two = array($snapshot(11, '11.90'), $snapshot(12, '18.90'));

    $exact = NoHoldPaySettle::reconcile($one, $row(), 2);
    $t->true('a single order matching the quote reconciles', $exact['ok']);
    $t->null('a reconciled set has no refusal', $exact['refusal']);
    $t->eq('a reconciled set reports its sum', $exact['sum'], '30.8');

    $pair = NoHoldPaySettle::reconcile($two, $row(), 2);
    $t->true('two orders summing to the quote reconcile', $pair['ok']);
    $t->eq('two orders report the summed total', $pair['sum'], '30.8');

    // The measured case: a percentage cart rule applied per package, under the
    // DEFAULT rounding mode, on both PrestaShop majors. The drift is signed, so
    // both directions have to pass.
    $short = NoHoldPaySettle::reconcile(
        array($snapshot(11, '11.47'), $snapshot(12, '11.47')),
        $row(array('quoted_amount' => '22.95')),
        2
    );
    $t->true('a one-unit shortfall across two orders is inside tolerance', $short['ok']);
    $t->eq('the shortfall case still reports its sum', $short['sum'], '22.94');

    $over = NoHoldPaySettle::reconcile(
        array($snapshot(11, '11.48'), $snapshot(12, '11.48')),
        $row(array('quoted_amount' => '22.95')),
        2
    );
    $t->true('a one-unit overshoot across two orders is inside tolerance', $over['ok']);
    $t->eq('the overshoot case reports its sum', $over['sum'], '22.96');

    $wide = NoHoldPaySettle::reconcile(
        array($snapshot(11, '11.46'), $snapshot(12, '11.46')),
        $row(array('quoted_amount' => '22.95')),
        2
    );
    $t->false('three units of drift across two orders is outside tolerance', $wide['ok']);
    $t->eq('a set outside tolerance names the reconciliation', $wide['refusal'], NoHoldPaySettle::REFUSED_RECONCILE);
    $t->eq('a refused reconciliation still reports the sum it reached', $wide['sum'], '22.92');

    $lone = NoHoldPaySettle::reconcile(
        array($snapshot(11, '30.78')),
        $row(),
        2
    );
    $t->false('a single order gets a single unit of allowance and no more', $lone['ok']);

    $loneEdge = NoHoldPaySettle::reconcile(array($snapshot(11, '30.79')), $row(), 2);
    $t->true('a single order one unit under the quote reconciles', $loneEdge['ok']);

    $three = NoHoldPaySettle::reconcile(
        array($snapshot(11, '10.26'), $snapshot(12, '10.26'), $snapshot(13, '10.25')),
        $row(),
        2
    );
    $t->true('three orders get three units of allowance', $three['ok']);

    $zeroPrecision = NoHoldPaySettle::reconcile(
        array($snapshot(11, '30'), $snapshot(12, '1')),
        $row(array('quoted_amount' => '30')),
        0
    );
    $t->true('a zero-decimal currency allows a whole unit per order', $zeroPrecision['ok']);

    // The precision is an ARGUMENT, so sizing it is the caller's job, and the
    // only right source is the currency the payment was quoted in - which this
    // function already proves every order of the set shares. The four
    // assertions below are that rule written as its consequence: one order set,
    // one quote, two precisions, opposite answers. Both directions are
    // reachable on a shop selling in currencies with different decimal counts,
    // and only one of them is loud.
    $twoDecimalSet = array($snapshot(11, '15.65'), $snapshot(12, '15.65'));
    $t->false(
        'a two-decimal set half a unit adrift is refused at its own precision',
        NoHoldPaySettle::reconcile($twoDecimalSet, $row(array('quoted_amount' => '30.80')), 2)['ok']
    );
    // Sized from a no-decimal currency instead, the allowance is a hundred
    // times wider and the same set is admitted - about one and a half percent
    // of the order here, and proportionally far more on a low-ticket cart.
    $t->true(
        'and admitted when a no-decimal precision is used to size it',
        NoHoldPaySettle::reconcile($twoDecimalSet, $row(array('quoted_amount' => '30.80')), 0)['ok']
    );

    $noDecimalSet = array($snapshot(11, '15000'), $snapshot(12, '15001'));
    $t->true(
        'a one-unit-per-order divergence in a no-decimal currency reconciles at its own precision',
        NoHoldPaySettle::reconcile($noDecimalSet, $row(array('quoted_amount' => '30000')), 0)['ok']
    );
    $t->false(
        'and a two-decimal precision refuses that legitimate multi-package set',
        NoHoldPaySettle::reconcile($noDecimalSet, $row(array('quoted_amount' => '30000')), 2)['ok']
    );

    // Currency divergence is a refusal, never a conversion. A numeric
    // comparison across two currencies picks a winner by exchange rate.
    $mixed = NoHoldPaySettle::reconcile(
        array($snapshot(11, '11.90', 1), $snapshot(12, '18.90', 2)),
        $row(),
        2
    );
    $t->false('an order in another currency refuses the whole set', $mixed['ok']);
    $t->eq('a currency divergence is named as one', $mixed['refusal'], NoHoldPaySettle::REFUSED_CURRENCY);
    $t->null('a currency divergence reports no sum', $mixed['sum']);

    $firstMixed = NoHoldPaySettle::reconcile(
        array($snapshot(11, '11.90', 9)),
        $row(),
        2
    );
    $t->eq('the divergence is caught on the first order too', $firstMixed['refusal'], NoHoldPaySettle::REFUSED_CURRENCY);

    $empty = NoHoldPaySettle::reconcile(array(), $row(), 2);
    $t->false('an empty order set does not reconcile', $empty['ok']);
    $t->eq('an empty order set is named', $empty['refusal'], NoHoldPaySettle::REFUSED_NO_ORDERS);

    $dupe = NoHoldPaySettle::reconcile(
        array($snapshot(11, '15.40'), $snapshot(11, '15.40')),
        $row(),
        2
    );
    $t->false('the same order twice does not reconcile even though the sum matches', $dupe['ok']);
    $t->eq('a repeated order id is named', $dupe['refusal'], NoHoldPaySettle::REFUSED_ORDER_DUPLICATED);

    $noId = NoHoldPaySettle::reconcile(array(array('id_currency' => 1, 'total_paid' => '30.80')), $row(), 2);
    $t->eq('an order with no id is unreadable', $noId['refusal'], NoHoldPaySettle::REFUSED_ORDER_UNREADABLE);

    $zeroId = NoHoldPaySettle::reconcile(array($snapshot(0, '30.80')), $row(), 2);
    $t->eq('an order id of zero is unreadable', $zeroId['refusal'], NoHoldPaySettle::REFUSED_ORDER_UNREADABLE);

    $noCurrency = NoHoldPaySettle::reconcile(array(array('id' => 11, 'total_paid' => '30.80')), $row(), 2);
    $t->eq('an order with no currency is unreadable', $noCurrency['refusal'], NoHoldPaySettle::REFUSED_ORDER_UNREADABLE);

    $badTotal = NoHoldPaySettle::reconcile(array($snapshot(11, 'thirty')), $row(), 2);
    $t->eq('an unreadable order total refuses the set', $badTotal['refusal'], NoHoldPaySettle::REFUSED_ORDER_UNREADABLE);

    $notArray = NoHoldPaySettle::reconcile(array('11'), $row(), 2);
    $t->eq('a non-array order entry is unreadable', $notArray['refusal'], NoHoldPaySettle::REFUSED_ORDER_UNREADABLE);

    $noQuote = NoHoldPaySettle::reconcile($one, $row(array('quoted_amount' => null)), 2);
    $t->eq('a missing quote refuses', $noQuote['refusal'], NoHoldPaySettle::REFUSED_QUOTE);

    $zeroQuote = NoHoldPaySettle::reconcile(array($snapshot(11, '0')), $row(array('quoted_amount' => '0')), 2);
    $t->false('a zero quote is not a settlement', $zeroQuote['ok']);
    $t->eq('a zero quote is refused as unreadable', $zeroQuote['refusal'], NoHoldPaySettle::REFUSED_QUOTE);

    $junkQuote = NoHoldPaySettle::reconcile($one, $row(array('quoted_amount' => '30.80abc')), 2);
    $t->eq('a malformed quote refuses', $junkQuote['refusal'], NoHoldPaySettle::REFUSED_QUOTE);

    $noQuoteCurrency = NoHoldPaySettle::reconcile($one, $row(array('quoted_id_currency' => 0)), 2);
    $t->eq('a quote with no currency refuses', $noQuoteCurrency['refusal'], NoHoldPaySettle::REFUSED_QUOTE);

    // The precision is never guessed. Guessing low would widen the allowance to
    // a whole currency unit per order.
    $badPrecision = NoHoldPaySettle::reconcile($one, $row(), '2');
    $t->false('a precision that is not an integer refuses', $badPrecision['ok']);
    $t->eq('an unusable precision is named', $badPrecision['refusal'], NoHoldPaySettle::REFUSED_PRECISION);
    $t->eq(
        'a negative precision refuses',
        NoHoldPaySettle::reconcile($one, $row(), -1),
        array('ok' => false, 'refusal' => NoHoldPaySettle::REFUSED_PRECISION, 'sum' => null)
    );
    $t->eq(
        'a precision past the money scale refuses',
        NoHoldPaySettle::reconcile($one, $row(), 9),
        array('ok' => false, 'refusal' => NoHoldPaySettle::REFUSED_PRECISION, 'sum' => null)
    );

    // ==================================================================
    // blockedBySettledOrder
    // ==================================================================
    $paid = array($snapshot(11, '11.90', 1, true), $snapshot(12, '18.90'));
    $unpaid = array($snapshot(11, '11.90'), $snapshot(12, '18.90'));

    $t->true('a confirmed event is refused on a settled order', NoHoldPaySettle::blockedBySettledOrder('payment.confirmed', $paid));
    $t->true('an expired event is refused on a settled order', NoHoldPaySettle::blockedBySettledOrder('payment.expired', $paid));
    $t->true('a cancelled event is refused on a settled order', NoHoldPaySettle::blockedBySettledOrder('payment.cancelled', $paid));
    $t->true('a settled sibling blocks the whole set', NoHoldPaySettle::blockedBySettledOrder('payment.failed', $paid));
    $t->false('a refund may supersede a settled order', NoHoldPaySettle::blockedBySettledOrder('payment.refunded', $paid));
    $t->false('a reorg may supersede a settled order', NoHoldPaySettle::blockedBySettledOrder('payment.expired_reorged', $paid));
    $t->false('nothing is blocked when no order is settled', NoHoldPaySettle::blockedBySettledOrder('payment.confirmed', $unpaid));
    $t->false('an empty set blocks nothing', NoHoldPaySettle::blockedBySettledOrder('payment.confirmed', array()));
    $t->false('a malformed snapshot is not read as settled', NoHoldPaySettle::blockedBySettledOrder('payment.confirmed', array('11')));

    // ==================================================================
    // The status table, condition by condition
    // ==================================================================
    $expectedStatuses = array(
        NoHoldPaySettle::COND_METHOD_NOT_ALLOWED => 405,
        NoHoldPaySettle::COND_TOKEN_MISMATCH => 404,
        NoHoldPaySettle::COND_TOKEN_UNREADABLE => 503,
        NoHoldPaySettle::COND_BODY_TOO_LARGE => 400,
        NoHoldPaySettle::COND_INVALID_JSON => 400,
        NoHoldPaySettle::COND_NO_DELIVERY_ID => 400,
        NoHoldPaySettle::COND_DUPLICATE => 200,
        NoHoldPaySettle::COND_NOT_OUR_PAYMENT => 200,
        NoHoldPaySettle::COND_UNKNOWN_EVENT => 200,
        NoHoldPaySettle::COND_LOOKUP_FAILED => 503,
        NoHoldPaySettle::COND_INPUT_REFUSED => 400,
        NoHoldPaySettle::COND_LOCK_UNAVAILABLE => 503,
        NoHoldPaySettle::COND_SCHEMA_UNVERIFIED => 503,
        NoHoldPaySettle::COND_ALREADY_APPLIED => 200,
        NoHoldPaySettle::COND_REFUSED => 200,
        NoHoldPaySettle::COND_HANDLED => 200,
        NoHoldPaySettle::COND_CREDITED => 200,
    );
    foreach ($expectedStatuses as $condition => $status) {
        $t->eq('the status for ' . $condition, NoHoldPaySettle::statusForCondition($condition), $status);
    }
    $t->eq(
        'every condition in the table is covered by this file',
        count(NoHoldPaySettle::statusTable()),
        count($expectedStatuses)
    );

    // An unmapped condition keeps the delivery alive rather than discarding it.
    // The post-credit answer never comes through here, so this can never turn a
    // settled payment into a retry.
    $t->eq('an unknown condition is retryable', NoHoldPaySettle::statusForCondition('something_new'), 503);
    $t->eq('a non-string condition is retryable', NoHoldPaySettle::statusForCondition(null), 503);
    $t->eq('an integer condition is retryable', NoHoldPaySettle::statusForCondition(200), 503);

    // ==================================================================
    // Signature refusals - the divergence that matters
    // ==================================================================
    $t->null('an authentic delivery has no status yet', NoHoldPaySettle::statusForSignatureReason(null));
    $t->eq('a missing signature header is a scanner', NoHoldPaySettle::statusForSignatureReason('no_signature_header'), 401);
    $t->eq('a malformed header is a scanner', NoHoldPaySettle::statusForSignatureReason('malformed_header'), 401);
    $t->eq('a clock skew says exactly what is wrong', NoHoldPaySettle::statusForSignatureReason('timestamp_skew:331s'), 408);
    $t->eq('a zero skew is still a skew', NoHoldPaySettle::statusForSignatureReason('timestamp_skew:0s'), 408);
    $t->eq(
        'a signature mismatch is retryable, not a 401',
        NoHoldPaySettle::statusForSignatureReason('signature_mismatch:bodylen=412'),
        500
    );
    $t->eq('a missing secret is a merchant mid-setup', NoHoldPaySettle::statusForSignatureReason('no_secret'), 500);
    $t->eq('an empty body is a receive-side condition', NoHoldPaySettle::statusForSignatureReason('empty_body'), 500);
    $t->eq('a reason this module does not know is not proof of forgery', NoHoldPaySettle::statusForSignatureReason('something_else'), 500);
    $t->eq('an empty reason is retryable', NoHoldPaySettle::statusForSignatureReason(''), 500);
    $t->eq('a non-string reason is retryable', NoHoldPaySettle::statusForSignatureReason(array()), 500);
    // The word alone is not the prefix. A reason has to carry its colon.
    $t->eq('a bare skew word is not read as a skew', NoHoldPaySettle::statusForSignatureReason('timestamp_skew'), 500);

    // Every reason the verifier can actually produce is mapped.
    $reasons = array(
        'no_secret',
        'no_signature_header',
        'empty_body',
        'malformed_header',
        'timestamp_skew:5s',
        'signature_mismatch:bodylen=1',
    );
    foreach ($reasons as $reason) {
        $status = NoHoldPaySettle::statusForSignatureReason($reason);
        $t->true('the reason ' . $reason . ' maps to a real status', is_int($status) && $status >= 400);
    }

    // ==================================================================
    // Verdicts and store refusals
    // ==================================================================
    $t->eq('an ok verdict is answered 200', NoHoldPaySettle::statusForVerdict(NoHoldPayVerify::OK), 200);
    $t->eq('a mismatch verdict stops the ladder', NoHoldPaySettle::statusForVerdict(NoHoldPayVerify::MISMATCH), 200);
    $t->eq('a config verdict stops the ladder', NoHoldPaySettle::statusForVerdict(NoHoldPayVerify::CONFIG), 200);
    $t->eq('a mode mismatch stops the ladder', NoHoldPaySettle::statusForVerdict(NoHoldPayVerify::MODE_MISMATCH), 200);
    $t->eq('only a transient verdict is retried', NoHoldPaySettle::statusForVerdict(NoHoldPayVerify::TRANSIENT), 503);
    $t->eq('an unknown verdict is not retried', NoHoldPaySettle::statusForVerdict('something'), 200);

    $failure = new NoHoldPayStoreException('down', NoHoldPayStoreException::KIND_FAILURE);
    $input = new NoHoldPayStoreException('too long', NoHoldPayStoreException::KIND_INPUT);
    $duplicate = new NoHoldPayStoreException('dupe', NoHoldPayStoreException::KIND_DUPLICATE);
    $t->eq('a database that could not answer is retryable', NoHoldPaySettle::statusForStoreException($failure), 503);
    $t->eq('a value the store refused is not retryable', NoHoldPaySettle::statusForStoreException($input), 400);
    $t->eq('a duplicate key is the guard firing, not a fault', NoHoldPaySettle::statusForStoreException($duplicate), 200);
    $t->eq('anything else is retryable', NoHoldPaySettle::statusForStoreException(new \RuntimeException('x')), 503);

    // ==================================================================
    // Merchant-facing copy
    // ==================================================================
    $currencyNote = NoHoldPaySettle::refusalNote(NoHoldPaySettle::REFUSED_CURRENCY, null, $row());
    $t->true('the currency note names the currency', strpos($currencyNote, 'different currency') !== false);
    $t->true('the currency note says nothing was recorded', strpos($currencyNote, 'Nothing was recorded') !== false);
    $t->true('the currency note says no order was marked paid', strpos($currencyNote, 'no order was marked paid') !== false);

    $reconcileNote = NoHoldPaySettle::refusalNote(NoHoldPaySettle::REFUSED_RECONCILE, '22.94', $row(array('quoted_amount' => '22.95')));
    $t->true('the reconciliation note carries the quote', strpos($reconcileNote, '22.95 EUR') !== false);
    $t->true('the reconciliation note carries the order total', strpos($reconcileNote, '22.94 EUR') !== false);

    $noSumNote = NoHoldPaySettle::refusalNote(NoHoldPaySettle::REFUSED_RECONCILE, null, $row());
    $t->true('a reconciliation note with no sum omits the figures', strpos($noSumNote, 'the orders total') === false);
    $t->true('a reconciliation note with no sum still says nothing was recorded', strpos($noSumNote, 'Nothing was recorded') !== false);

    $settledNote = NoHoldPaySettle::refusalNote(NoHoldPaySettle::REFUSED_ORDER_SETTLED, null, $row());
    $t->true('the settled note says the order was not paid again', strpos($settledNote, 'not paid again') !== false);

    $unknownNote = NoHoldPaySettle::refusalNote('something_odd', null, $row());
    $t->true('an unmapped refusal still names itself', strpos($unknownNote, 'something_odd') !== false);
    $badNameNote = NoHoldPaySettle::refusalNote("bad name\n", null, $row());
    $t->true('a refusal name that is not a name is replaced', strpos($badNameNote, 'unrecognised') !== false);

    // Every note this class writes is plain ASCII with no prose semicolon.
    $notes = array($currencyNote, $reconcileNote, $noSumNote, $settledNote, $unknownNote, $badNameNote);
    foreach ($notes as $index => $text) {
        $t->eq('note ' . $index . ' is plain ASCII', preg_match('/[^\x20-\x7E]/', $text), 0);
        $t->eq('note ' . $index . ' carries no semicolon', strpos($text, ';'), false);
    }

    // ==================================================================
    // displayFigures - the smallest-unit trap
    // ==================================================================
    $t->eq('an empty payload renders no figures', NoHoldPaySettle::displayFigures(array()), '');
    $t->eq(
        'a display companion is rendered',
        NoHoldPaySettle::displayFigures(array('display_amount_received' => '0.00013300 BTC')),
        ' Received: 0.00013300 BTC.'
    );
    $t->eq(
        'the surplus companion is rendered',
        NoHoldPaySettle::displayFigures(array('display_overpaid_amount' => '0.5 SOL')),
        ' Surplus: 0.5 SOL.'
    );
    $t->eq(
        'all three companions are rendered in order',
        NoHoldPaySettle::displayFigures(array(
            'display_amount_received' => '1 A',
            'display_overpaid_amount' => '2 B',
            'display_shortfall' => '3 C',
        )),
        ' Received: 1 A. Surplus: 2 B. Short by: 3 C.'
    );
    // The raw smallest-unit field is never a fallback. 13300 satoshi is about
    // eight dollars, and rendering it raw reads as 13,300 BTC.
    $t->eq(
        'a raw smallest-unit field is not rendered when its companion is absent',
        NoHoldPaySettle::displayFigures(array('amount_' . 'received' => '13300')),
        ''
    );
    $t->eq(
        'a float companion is omitted rather than cast',
        NoHoldPaySettle::displayFigures(array('display_amount_received' => 0.1 + 0.2)),
        ''
    );
    $t->eq(
        'a boolean companion is omitted rather than rendered as one',
        NoHoldPaySettle::displayFigures(array('display_shortfall' => true)),
        ''
    );
    $t->eq(
        'an integer companion is still rendered',
        NoHoldPaySettle::displayFigures(array('display_shortfall' => 3)),
        ' Short by: 3.'
    );
    $t->eq(
        'a null companion is absent',
        NoHoldPaySettle::displayFigures(array('display_amount_received' => null)),
        ''
    );
    $t->eq(
        'a companion carrying a newline is folded rather than carried into a note',
        NoHoldPaySettle::displayFigures(array('display_amount_received' => "1\nBTC")),
        ' Received: 1 BTC.'
    );

    // ==================================================================
    // apply - the tolerance is sized PER PAYMENT, not per settle object
    // ==================================================================
    //
    // The tolerance is one minor unit per order, so the unit it counts decides
    // how much divergence between the order totals and the quote is admitted.
    // It was taken from a precision frozen when the settle object was BUILT,
    // and one object legitimately outlives one payment: the reconciler holds a
    // single instance and loops rows through it, and the webhook hands its own
    // instance to that sweep. So every payment after the first was sized from
    // whichever payment happened to build the object, and the two credit-capable
    // paths that were not the webhook took the shop's AMBIENT currency for all
    // of them.
    //
    // On a shop defaulting to a 0-decimal currency while selling in a 2-decimal
    // one, that widens the allowance from 0.01 to 1.00 per order - enough to
    // record a payment that arrived short and advance the order to paid.

    // Currency 9 carries no decimals, currency 1 carries two.
    $perRowPrecision = function (array $paymentRow) {
        return ((int) $paymentRow['quoted_id_currency'] === 9) ? 0 : 2;
    };

    $mixed = $rig(
        array(
            11 => $snapshot(11, 100.99, 1),
            21 => $snapshot(21, 100.99, 9),
        ),
        $perRowPrecision
    );

    // Two decimals: 0.99 of divergence is far outside one minor unit.
    $twoDecimal = $mixed['settle']->apply(
        $row(array('id_nhp_payment' => 42, 'quoted_amount' => '100.00', 'quoted_id_currency' => 1)),
        array(11),
        'confirmed',
        array()
    );
    $t->false('a 0.99 divergence is refused at two decimals', $twoDecimal['applied']);
    $t->eq(
        'and is refused for not reconciling rather than for anything else',
        $twoDecimal['refusal'],
        NoHoldPaySettle::REFUSED_RECONCILE
    );

    // THE SAME OBJECT, a payment quoted in a currency with no decimals, where
    // one minor unit really is 1.00. If the precision were still frozen from the
    // call above this would be refused too - and before the fix, on the paths
    // that are not the webhook, the freeze went the other way and admitted it.
    $zeroDecimal = $mixed['settle']->apply(
        $row(array('id_nhp_payment' => 43, 'quoted_amount' => '100.00', 'quoted_id_currency' => 9)),
        array(21),
        'confirmed',
        array()
    );
    $t->true('the same settle object admits it at zero decimals', $zeroDecimal['applied']);

    // And the other order round, so the test cannot pass by the object simply
    // taking the LAST row rather than the right one.
    $mixedAgain = $rig(
        array(
            31 => $snapshot(31, 100.99, 9),
            41 => $snapshot(41, 100.99, 1),
        ),
        $perRowPrecision
    );
    $t->true(
        'zero decimals first is still admitted',
        $mixedAgain['settle']->apply(
            $row(array('id_nhp_payment' => 44, 'quoted_amount' => '100.00', 'quoted_id_currency' => 9)),
            array(31),
            'confirmed',
            array()
        )['applied']
    );
    $t->false(
        'and two decimals after it is still refused',
        $mixedAgain['settle']->apply(
            $row(array('id_nhp_payment' => 45, 'quoted_amount' => '100.00', 'quoted_id_currency' => 1)),
            array(41),
            'confirmed',
            array()
        )['applied']
    );

    // A resolver that answers something unusable must refuse rather than fall
    // back to a guess. reconcile() already refuses a non-int precision; this
    // proves the resolver seam does not quietly turn one into a default.
    $unusable = $rig(
        array(51 => $snapshot(51, 30.80, 1)),
        function (array $paymentRow) {
            return 'not an int';
        }
    );
    $broken = $unusable['settle']->apply($row(array('id_nhp_payment' => 46)), array(51), 'confirmed', array());
    $t->false('an unusable resolver answer refuses', $broken['applied']);
    $t->eq(
        'and names the precision as the fault',
        $broken['refusal'],
        NoHoldPaySettle::REFUSED_PRECISION
    );

    // A plain int is still a plain int. Every other case in this file relies on
    // it, so the resolver seam must not have changed what they mean.
    $fixed = $rig(array(61 => $snapshot(61, 30.80, 1)), 2);
    $t->true(
        'a fixed integer precision still works',
        $fixed['settle']->apply($row(array('id_nhp_payment' => 47)), array(61), 'confirmed', array())['applied']
    );

    // ==================================================================
    // apply - the happy multi-order path
    // ==================================================================
    $happy = $rig(array(
        11 => $snapshot(11, 11.90),
        12 => $snapshot(12, 18.90),
    ));
    $result = $happy['settle']->apply($row(), array(11, 12), 'confirmed', array('{nhp_amount}' => '30.80 EUR'));

    $t->true('a reconciled multi-order cart applies', $result['applied']);
    $t->null('a reconciled cart has no refusal', $result['refusal']);
    $t->eq('every order was credited', $result['credited'], array(11, 12));
    $t->eq('no order was skipped', $result['skipped'], array());
    $t->eq('the applied stamp was taken by this call', $result['stamped'], true);
    $t->eq('the summed total is reported', $result['sum'], '30.8');

    $t->eq('both orders were read before anything was written', $happy['gateway']->loads, array(11, 12));
    $t->eq('one credit per order', count($happy['gateway']->credits), 2);
    // THE regression this whole class exists to prevent. Passing the cart quote
    // into this loop credits the whole quote once per sibling.
    $t->eq('the first order was credited its own total', $happy['gateway']->credits[0]['amount'], '11.9');
    $t->eq('the second order was credited its own total', $happy['gateway']->credits[1]['amount'], '18.9');
    $t->eq('the first credit names its own order', $happy['gateway']->credits[0]['id'], 11);
    $t->eq('the second credit names its own order', $happy['gateway']->credits[1]['id'], 12);
    $t->eq('both siblings carry the same transaction id', $happy['gateway']->credits[0]['tx'], 'nhp_pay_a1b2c3d4');
    $t->eq('the second sibling carries it too', $happy['gateway']->credits[1]['tx'], 'nhp_pay_a1b2c3d4');
    $t->eq('the payment method label reaches the platform', $happy['gateway']->credits[0]['method'], 'NoHoldPay');

    $t->eq('one state move per order', count($happy['gateway']->advances), 2);
    $t->eq('the first order was moved into the paid state', $happy['gateway']->advances[0]['state'], 2);
    $t->eq('the second order was moved into the paid state', $happy['gateway']->advances[1]['state'], 2);
    $t->eq('the mail variables reach the state change', $happy['gateway']->advances[0]['vars'], array('{nhp_amount}' => '30.80 EUR'));
    $t->eq('a settled order set is not noted by this class', $happy['gateway']->notes, array());

    $t->eq('one ledger row per order', $happy['db']->countContaining('noholdpay_credit'), 2);
    $t->eq('the applied stamp was written once', $happy['db']->countContaining('applied_at'), 1);
    $t->true(
        'the ledger row carries this order own total',
        strpos($happy['db']->firstContaining('noholdpay_credit'), "'11.9'") !== false
    );
    $t->true(
        'the applied stamp carries the routed status',
        strpos($happy['db']->firstContaining('applied_at'), "'confirmed'") !== false
    );
    $t->true(
        'the applied stamp only fires on a row that has none',
        strpos($happy['db']->firstContaining('applied_at'), 'applied_at IS NULL') !== false
    );
    $t->false('the happy path leaves no armed flag to explain', $happy['settle']->creditInFlight() !== true);

    // The overpaid arm stamps its own status, so a later report can tell an
    // overpayment apart from a clean settlement.
    $overpaid = $rig(array(11 => $snapshot(11, 30.80)));
    $overpaid['settle']->apply($row(), array(11), 'overpaid', array());
    $t->true(
        'an overpaid settlement stamps its own status',
        strpos($overpaid['db']->firstContaining('applied_at'), "'overpaid'") !== false
    );

    // ==================================================================
    // apply - the flag is armed BEFORE the irreversible call
    // ==================================================================
    $armed = $rig(array(11 => $snapshot(11, 30.80)));
    $seen = array();
    $armedSettle = $armed['settle'];
    $armed['gateway']->observe = function ($stage) use (&$seen, $armedSettle) {
        $seen[$stage] = $armedSettle->creditInFlight();
    };
    $t->false('nothing is in flight before apply runs', $armed['settle']->creditInFlight());
    $armed['settle']->apply($row(), array(11), 'confirmed', array());
    $t->true('the flag was already armed when the platform was entered', isset($seen['credit']) && $seen['credit'] === true);
    $t->true('the flag was still armed at the state change', isset($seen['advance']) && $seen['advance'] === true);
    $t->true('the flag is never cleared', $armed['settle']->creditInFlight());

    // A throw from inside the platform call leaves money possibly moved, and
    // the flag has to say so.
    $thrown = $rig(array(11 => $snapshot(11, 30.80)));
    $thrown['gateway']->throwOnCredit = 11;
    $caught = '';
    try {
        $thrown['settle']->apply($row(), array(11), 'confirmed', array());
    } catch (\Throwable $e) {
        $caught = get_class($e);
    }
    $t->eq('a refused platform write is raised', $caught, 'NoHoldPaySettleException');
    $t->true('a throw from inside the credit leaves the flag armed', $thrown['settle']->creditInFlight());
    $t->eq('the ledger row was written before the credit was attempted', $thrown['db']->countContaining('noholdpay_credit'), 1);
    $t->eq('the applied stamp was never reached', $thrown['db']->countContaining('applied_at'), 0);

    // A throw from the state change is just as irreversible: the platform has
    // already written the payment row by then.
    $thrownState = $rig(array(11 => $snapshot(11, 30.80)));
    $thrownState['gateway']->throwOnAdvance = 11;
    $caughtState = '';
    try {
        $thrownState['settle']->apply($row(), array(11), 'confirmed', array());
    } catch (\Throwable $e) {
        $caughtState = get_class($e);
    }
    $t->eq('a refused state change is raised', $caughtState, 'NoHoldPaySettleException');
    $t->true('a throw from the state change leaves the flag armed', $thrownState['settle']->creditInFlight());

    // ==================================================================
    // apply - an unusable paid state refuses BEFORE anything is credited
    // ==================================================================
    // The gateway raises on a state id below 1, which is a correct refusal. The
    // point of these cases is WHERE it is refused. Caught inside the loop, the
    // first order's credit has already committed an append-only payment row the
    // platform cannot delete, and the merchant is left holding a paid order
    // stuck in the awaiting state. Caught before the loop, the delivery simply
    // retries and nothing irreversible has happened.
    foreach (array(0, -1) as $unusable) {
        $noState = $rig(array(
            11 => $snapshot(11, 11.90),
            12 => $snapshot(12, 18.90),
        ), 2, $unusable);
        $noStateResult = $noState['settle']->apply($row(), array(11, 12), 'confirmed', array());

        $t->false('an unusable paid state (' . $unusable . ') does not apply', $noStateResult['applied']);
        $t->eq(
            'an unusable paid state (' . $unusable . ') is reported as its own reason',
            $noStateResult['refusal'],
            NoHoldPaySettle::REFUSED_PAID_STATE
        );
        $t->eq('no order was credited (' . $unusable . ')', count($noState['gateway']->credits), 0);
        $t->eq('no order was advanced (' . $unusable . ')', count($noState['gateway']->advances), 0);
        $t->eq(
            'no ledger row was written (' . $unusable . ')',
            $noState['db']->countContaining('noholdpay_credit'),
            0
        );
        $t->false(
            'the credit-in-flight flag was never armed (' . $unusable . ')',
            $noState['settle']->creditInFlight()
        );
        $t->eq('the applied stamp was never written (' . $unusable . ')', $noState['db']->countContaining('applied_at'), 0);
    }

    // The merchant-facing note names the fix rather than the internals.
    $paidStateNote = NoHoldPaySettle::refusalNote(NoHoldPaySettle::REFUSED_PAID_STATE, null, array());
    $t->true('the paid-state note tells the merchant where to look', strpos($paidStateNote, 'settings') !== false);
    $t->true('the paid-state note says nothing was recorded', strpos($paidStateNote, 'nothing was') !== false);

    // ==================================================================
    // apply - refusals record nothing at all
    // ==================================================================
    $diverged = $rig(array(
        11 => $snapshot(11, 11.90, 1),
        12 => $snapshot(12, 18.90, 2),
    ));
    $divergedResult = $diverged['settle']->apply($row(), array(11, 12), 'confirmed', array());
    $t->false('a currency divergence does not apply', $divergedResult['applied']);
    $t->eq('a currency divergence is reported', $divergedResult['refusal'], NoHoldPaySettle::REFUSED_CURRENCY);
    $t->eq('a currency divergence credits nothing', $diverged['gateway']->credits, array());
    $t->eq('a currency divergence moves no order', $diverged['gateway']->advances, array());
    $t->eq('a currency divergence writes no statement at all', $diverged['db']->queries, array());
    $t->eq('a currency divergence notes every order', count($diverged['gateway']->notes), 2);
    $t->eq('the first note goes to the first order', $diverged['gateway']->notes[0]['id'], 11);
    $t->eq('the second note goes to the sibling', $diverged['gateway']->notes[1]['id'], 12);
    $t->false('a refusal arms nothing', $diverged['settle']->creditInFlight());
    $t->true('the refusal note is the merchant-facing one', strpos($divergedResult['note'], 'different currency') !== false);

    $wontAdd = $rig(array(
        11 => $snapshot(11, 11.00),
        12 => $snapshot(12, 18.00),
    ));
    $wontAddResult = $wontAdd['settle']->apply($row(), array(11, 12), 'confirmed', array());
    $t->eq('a set that does not add up refuses', $wontAddResult['refusal'], NoHoldPaySettle::REFUSED_RECONCILE);
    $t->eq('a set that does not add up writes nothing', $wontAdd['db']->queries, array());
    $t->eq('a set that does not add up reports what it summed', $wontAddResult['sum'], '29');

    $unreadable = $rig(array(11 => $snapshot(11, 11.90)));
    $unreadableResult = $unreadable['settle']->apply($row(), array(11, 12), 'confirmed', array());
    $t->eq('an order that cannot be read refuses', $unreadableResult['refusal'], NoHoldPaySettle::REFUSED_ORDER_MISSING);
    $t->eq('an unreadable order writes nothing', $unreadable['db']->queries, array());
    $t->eq('the readable sibling is still told why', count($unreadable['gateway']->notes), 1);

    $alreadyPaid = $rig(array(
        11 => $snapshot(11, 11.90, 1, true),
        12 => $snapshot(12, 18.90),
    ));
    $alreadyPaidResult = $alreadyPaid['settle']->apply($row(), array(11, 12), 'confirmed', array());
    $t->eq('a settled order refuses the settlement', $alreadyPaidResult['refusal'], NoHoldPaySettle::REFUSED_ORDER_SETTLED);
    $t->eq('a settled order is not credited again', $alreadyPaid['gateway']->credits, array());
    $t->eq('a settled order writes no ledger row', $alreadyPaid['db']->queries, array());
    $t->eq('a settled order set is noted on every order', count($alreadyPaid['gateway']->notes), 2);

    $noTx = $rig(array(11 => $snapshot(11, 30.80)));
    $noTxResult = $noTx['settle']->apply($row(array('payment_id' => '')), array(11), 'confirmed', array());
    $t->eq('a payment with no usable id refuses', $noTxResult['refusal'], NoHoldPaySettle::REFUSED_TX_ID);
    $t->eq('an unusable transaction id reads no order at all', $noTx['gateway']->loads, array());
    $t->eq('an unusable transaction id writes nothing', $noTx['db']->queries, array());

    $noPaymentRow = $rig(array(11 => $snapshot(11, 30.80)));
    $noPaymentRowResult = $noPaymentRow['settle']->apply(
        $row(array('id_nhp_payment' => 0)),
        array(11),
        'confirmed',
        array()
    );
    $t->eq('a row with no key refuses', $noPaymentRowResult['refusal'], NoHoldPaySettle::REFUSED_TX_ID);

    $badPrecisionRig = $rig(array(11 => $snapshot(11, 30.80)), '2');
    $badPrecisionResult = $badPrecisionRig['settle']->apply($row(), array(11), 'confirmed', array());
    $t->eq('a precision the shop could not report refuses', $badPrecisionResult['refusal'], NoHoldPaySettle::REFUSED_PRECISION);
    $t->eq('an unusable precision writes nothing', $badPrecisionRig['db']->queries, array());

    $noOrders = $rig(array());
    $noOrdersResult = $noOrders['settle']->apply($row(), array(), 'confirmed', array());
    $t->eq('a payment with no orders refuses', $noOrdersResult['refusal'], NoHoldPaySettle::REFUSED_NO_ORDERS);
    $t->eq('a payment with no orders has nobody to tell', $noOrders['gateway']->notes, array());

    // ==================================================================
    // apply - the ledger key is the second guard, and it is the PAIR
    // ==================================================================
    // Keyed on the transaction id alone it would refuse the FIRST credit of
    // every sibling, which is the same defect wearing the opposite mask. Here
    // order 11 was credited by an earlier attempt that then failed, and order 12
    // still has to be credited.
    $partial = $rig(array(
        11 => $snapshot(11, 11.90),
        12 => $snapshot(12, 18.90),
    ));
    $partial['db']->failures = array(
        array('needle' => "', 11, ", 'error' => NoHoldPayStore::ERR_DUPLICATE_ENTRY),
    );
    $partialResult = $partial['settle']->apply($row(), array(11, 12), 'confirmed', array());
    $t->true('a partly credited cart still applies', $partialResult['applied']);
    $t->eq('the already credited order is skipped', $partialResult['skipped'], array(11));
    $t->eq('the uncredited sibling is still credited', $partialResult['credited'], array(12));
    $t->eq('only the uncredited sibling reaches the platform', count($partial['gateway']->credits), 1);
    $t->eq('and it is the right one', $partial['gateway']->credits[0]['id'], 12);
    $t->eq('a partly credited cart is still stamped applied', $partial['db']->countContaining('applied_at'), 1);
    $t->true('a partly credited cart still armed the flag', $partial['settle']->creditInFlight());

    // The state move is decided SEPARATELY from the credit. An attempt can die
    // between recording the money and moving the order, and the order then
    // carries a full payment while still sitting in the awaiting state. Skipping
    // the whole order on the ledger key alone would leave it there for good: the
    // paid-state hook never fires, so the shop's accounting and fulfilment
    // integrations never see the order, and the applied stamp taken at the end
    // of the method stops any later event from revisiting it. Reproduced against
    // a real shop by throwing between the two calls.
    $t->eq('the already credited order is still moved into the paid state', count($partial['gateway']->advances), 2);
    $t->eq('the recovered order is moved first', $partial['gateway']->advances[0]['id'], 11);
    $t->eq('and it is moved into the paid state', $partial['gateway']->advances[0]['state'], 2);

    // Every order already credited AND already in the paid state: nothing moves
    // at all, but the stamp is still taken so the payment stops re-entering.
    $allDone = $rig(array(
        11 => $snapshot(11, 11.90, 1, false, 2),
        12 => $snapshot(12, 18.90, 1, false, 2),
    ));
    $allDone['db']->failures = array(
        array('needle' => "', 11, ", 'error' => NoHoldPayStore::ERR_DUPLICATE_ENTRY),
        array('needle' => "', 12, ", 'error' => NoHoldPayStore::ERR_DUPLICATE_ENTRY),
    );
    $allDoneResult = $allDone['settle']->apply($row(), array(11, 12), 'confirmed', array());
    $t->true('a fully credited cart still reports applied', $allDoneResult['applied']);
    $t->eq('a fully credited cart credits nothing again', $allDoneResult['credited'], array());
    $t->eq('a fully credited cart skips both orders', $allDoneResult['skipped'], array(11, 12));
    $t->eq('a fully credited cart touches no order', $allDone['gateway']->credits, array());
    $t->eq('a fully settled cart does not move an order it is already on', $allDone['gateway']->advances, array());
    $t->eq('a fully credited cart is stamped so it stops re-entering', $allDone['db']->countContaining('applied_at'), 1);
    $t->false('a fully credited cart arms nothing in this request', $allDone['settle']->creditInFlight());

    // The half-done order on its own: money recorded, state never moved. The
    // retry must finish the job rather than treat the ledger row as proof that
    // the whole order was handled.
    $halfDone = $rig(array(11 => $snapshot(11, 30.80, 1, false, 3)));
    $halfDone['db']->failures = array(
        array('needle' => "', 11, ", 'error' => NoHoldPayStore::ERR_DUPLICATE_ENTRY),
    );
    $halfDoneResult = $halfDone['settle']->apply($row(), array(11), 'confirmed', array());
    $t->true('a half done order still reports applied', $halfDoneResult['applied']);
    $t->eq('a half done order is not credited a second time', $halfDone['gateway']->credits, array());
    $t->eq('a half done order is reported as skipped', $halfDoneResult['skipped'], array(11));
    $t->eq('a half done order is finally moved', count($halfDone['gateway']->advances), 1);
    $t->true('finishing a half done order arms the flag', $halfDone['settle']->creditInFlight());

    // And the same order once it HAS been moved: the retry after that must be a
    // complete no-op, or a repeat delivery piles up history rows and mails the
    // buyer again on every attempt.
    $settledAlready = $rig(array(11 => $snapshot(11, 30.80, 1, false, 2)));
    $settledAlready['db']->failures = array(
        array('needle' => "', 11, ", 'error' => NoHoldPayStore::ERR_DUPLICATE_ENTRY),
    );
    $settledAlready['settle']->apply($row(), array(11), 'confirmed', array());
    $t->eq('a finished order is not moved again', $settledAlready['gateway']->advances, array());
    $t->false('a finished order arms nothing', $settledAlready['settle']->creditInFlight());

    // An unusable paid state is refused BEFORE the loop, so it can no longer be
    // absorbed by the already-in-that-state comparison AND no longer costs an
    // irreversible write to discover.
    //
    // These three assertions previously pinned the opposite contract: that the
    // move was still attempted so the gateway could raise on it. That refusal
    // was correct but landed one line too late, after this order's credit had
    // committed a payment row the platform cannot delete. The order in front of
    // the merchant was then paid and stuck in the awaiting state. Rewritten to
    // the contract that replaced it rather than deleted, so the difference stays
    // visible to whoever reads this next.
    //
    // The snapshot is deliberately the nastiest shape: an order carrying no
    // history at all, on a shop whose paid state cannot be read, which is the
    // case where a zero would otherwise compare equal to a zero.
    $noPaidState = $rig(array(11 => $snapshot(11, 30.80, 1, false, 0)), 2, 0);
    $noPaidStateResult = $noPaidState['settle']->apply($row(), array(11), 'confirmed', array());
    $t->false('an unusable paid state does not apply', $noPaidStateResult['applied']);
    $t->eq(
        'an unusable paid state is refused before the loop',
        $noPaidStateResult['refusal'],
        NoHoldPaySettle::REFUSED_PAID_STATE
    );
    $t->eq('the state move is never attempted', count($noPaidState['gateway']->advances), 0);
    $t->eq('and nothing is credited on the way to finding out', count($noPaidState['gateway']->credits), 0);
    $t->false('an unusable paid state arms nothing', $noPaidState['settle']->creditInFlight());

    // A database that stopped answering is NOT a duplicate, and must not be
    // read as one: skipping on it would leave the order permanently unpaid.
    $broken = $rig(array(11 => $snapshot(11, 30.80)));
    $broken['db']->failures = array(array('needle' => 'noholdpay_credit', 'error' => 2006));
    $brokenCaught = '';
    $brokenRetryable = null;
    try {
        $broken['settle']->apply($row(), array(11), 'confirmed', array());
    } catch (\Throwable $e) {
        $brokenCaught = get_class($e);
        $brokenRetryable = $e instanceof NoHoldPayStoreException ? $e->isRetryable() : null;
    }
    $t->eq('a broken database raises rather than skipping', $brokenCaught, 'NoHoldPayStoreException');
    $t->true('a broken database is retryable', $brokenRetryable === true);
    $t->false('a broken ledger insert arms nothing', $broken['settle']->creditInFlight());
    $t->eq('a broken ledger insert reaches no platform call', $broken['gateway']->credits, array());

    // A concurrent delivery took the stamp first. The money still moved here,
    // so this is not a failure - it is reported and the caller answers 200.
    $raced = $rig(array(11 => $snapshot(11, 30.80)));
    $raced['db']->affected = 0;
    $racedResult = $raced['settle']->apply($row(), array(11), 'confirmed', array());
    $t->true('a raced stamp still reports applied', $racedResult['applied']);
    $t->false('a raced stamp reports that it did not stamp', $racedResult['stamped']);
    $t->eq('a raced stamp still credited the order', $racedResult['credited'], array(11));

    // ==================================================================
    // apply - a single-order cart, the ordinary case
    // ==================================================================
    $single = $rig(array(11 => $snapshot(11, 30.80)));
    $singleResult = $single['settle']->apply($row(), array(11), 'confirmed', array());
    $t->true('a single-order cart applies', $singleResult['applied']);
    $t->eq('a single-order cart credits once', count($single['gateway']->credits), 1);
    $t->eq('a single-order cart credits the whole total', $single['gateway']->credits[0]['amount'], '30.8');
    $t->eq('a single-order cart moves one order', count($single['gateway']->advances), 1);

    // A shop whose currency has no decimals at all.
    $yen = $rig(array(11 => $snapshot(11, 3080.0)), 0);
    $yenResult = $yen['settle']->apply($row(array('quoted_amount' => '3080')), array(11), 'confirmed', array());
    $t->true('a zero-decimal shop applies', $yenResult['applied']);
    $t->eq('a zero-decimal shop credits a whole number', $yen['gateway']->credits[0]['amount'], '3080');
};
