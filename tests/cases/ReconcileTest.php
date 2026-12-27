<?php
/**
 * The reconciler is the only thing in this module that can act on a payment
 * with no delivery to act on, so the property every case below is really
 * testing is the same one: age selects a candidate and NOTHING else, and only
 * the platform's own answer may settle an order or close one out.
 *
 * The failure this file exists to make impossible is a reconciler that cancels
 * because a clock ran out. That reconciler cancels the orders that were paid
 * while the shop was unreachable, restores the stock of goods that were sold,
 * and does it silently - so the transient cases here assert on the ABSENCE of
 * every write, not merely on the returned outcome.
 *
 * Every collaborator is a double. No database, no network, no PrestaShop.
 */

/**
 * The API client. Never throws, always answers an envelope, exactly like the
 * shipped one.
 */
class NoHoldPayReconcileFakeClient
{
    /** @var array queued answers, one per getPayment() call */
    public $answers = array();

    /** @var array payment ids asked about, in order */
    public $asked = array();

    /** @var string */
    public $mode = 'live';

    /** @var mixed answered when the queue is empty */
    public $fallback = null;

    /** @var bool when true, getPayment() throws */
    public $throws = false;

    /**
     * @param mixed $paymentId
     *
     * @return mixed
     */
    public function getPayment($paymentId)
    {
        $this->asked[] = $paymentId;

        if ($this->throws) {
            throw new \RuntimeException('client exploded');
        }

        if ($this->answers === array()) {
            return $this->fallback;
        }

        return array_shift($this->answers);
    }

    /**
     * @return string
     */
    public function mode()
    {
        return $this->mode;
    }
}

/**
 * The store. Records every write so a case can assert that a branch wrote
 * nothing at all, which is the assertion that matters most here.
 *
 * EXTENDS the shipped store, and every method below overrides one of its own.
 * Nothing inherited is ever reached, and no database is touched. The reason for
 * the inheritance is that the shared banner writer refuses any store it cannot
 * prove is the real one - it answers false rather than raising, so a plain
 * double would make a banner this file asserts on silently never written, and
 * the case would then pass whether the reconciler raised one or not.
 */
class NoHoldPayReconcileFakeStore extends NoHoldPayStore
{
    /**
     * The shipped store is handed a database handle. This one has none.
     */
    public function __construct()
    {
    }

    /** @var array every mutating call, in order */
    public $writes = array();

    /** @var array every read, in order */
    public $reads = array();

    /** @var mixed answered by findById() */
    public $fresh = null;

    /** @var array queued findById() answers, consumed before $fresh */
    public $freshQueue = array();

    /** @var array answered by ordersForPayment() */
    public $orderIds = array();

    /** @var mixed answered by getState() */
    public $state = null;

    /** @var array queued getState() answers, consumed before $state */
    public $stateQueue = array();

    /** @var bool when true every method throws */
    public $throws = false;

    /**
     * @param mixed $idNhpPayment
     *
     * @return mixed
     */
    public function findById($idNhpPayment)
    {
        $this->guard();
        $this->reads[] = array('findById', (int) $idNhpPayment);

        if ($this->freshQueue !== array()) {
            return array_shift($this->freshQueue);
        }

        return $this->fresh;
    }

    /**
     * @param mixed $idShop
     *
     * @return mixed
     */
    public function getState($idShop)
    {
        $this->guard();
        $this->reads[] = array('getState', (int) $idShop);

        if ($this->stateQueue !== array()) {
            return array_shift($this->stateQueue);
        }

        return $this->state;
    }

    /**
     * @param mixed $idShop
     * @param array $fields
     *
     * @return void
     */
    public function putState($idShop, array $fields)
    {
        $this->guard();
        $this->writes[] = array('putState', (int) $idShop, $fields);
    }

    /**
     * @param mixed $idNhpPayment
     *
     * @return array
     */
    public function ordersForPayment($idNhpPayment)
    {
        $this->guard();
        $this->reads[] = array('ordersForPayment', (int) $idNhpPayment);

        return $this->orderIds;
    }

    /**
     * @param mixed $idNhpPayment
     * @param mixed $status
     *
     * @return void
     */
    public function markStatus($idNhpPayment, $status)
    {
        $this->guard();
        $this->writes[] = array('markStatus', (int) $idNhpPayment, $status);
    }

    /**
     * @param mixed $idNhpPayment
     * @param mixed $status
     *
     * @return void
     */
    public function stampExpired($idNhpPayment, $status)
    {
        $this->guard();
        $this->writes[] = array('stampExpired', (int) $idNhpPayment, $status);
    }

    /**
     * @param mixed $idNhpPayment
     * @param mixed $failure
     *
     * @return void
     */
    public function recordFailure($idNhpPayment, $failure)
    {
        $this->guard();
        $this->writes[] = array('recordFailure', (int) $idNhpPayment, $failure);
    }

    /**
     * @return void
     */
    private function guard()
    {
        if ($this->throws) {
            throw new \RuntimeException('store unavailable');
        }
    }
}

/**
 * The settle object. The real one is never replaced in production - this stands
 * in for it so a case can prove it was or was not entered, and with what.
 */
class NoHoldPayReconcileFakeSettle
{
    /** @var array every apply() call */
    public $applied = array();

    /** @var array queued apply() results */
    public $results = array();

    /** @var bool */
    public $inFlight = false;

    /** @var bool */
    public $throws = false;

    /**
     * @param array $row
     * @param array $idOrders
     * @param mixed $status
     * @param array $templateVars
     *
     * @return array
     */
    public function apply(array $row, array $idOrders, $status, array $templateVars)
    {
        $this->applied[] = array($row, $idOrders, $status, $templateVars);

        if ($this->throws) {
            throw new \RuntimeException('settle exploded');
        }

        if ($this->results === array()) {
            return array(
                'applied' => true,
                'refusal' => null,
                'credited' => $idOrders,
                'skipped' => array(),
                'sum' => '10.00',
                'note' => '',
                'stamped' => true,
            );
        }

        return array_shift($this->results);
    }

    /**
     * @return bool
     */
    public function creditInFlight()
    {
        return $this->inFlight;
    }
}

/**
 * The order gateway.
 */
class NoHoldPayReconcileFakeOrders
{
    /** @var array snapshots by id */
    public $snapshots = array();

    /** @var array every advance() */
    public $advanced = array();

    /** @var array every note() */
    public $notes = array();

    /**
     * @param mixed $idOrder
     *
     * @return array|null
     */
    public function load($idOrder)
    {
        $idOrder = (int) $idOrder;

        return isset($this->snapshots[$idOrder]) ? $this->snapshots[$idOrder] : null;
    }

    /**
     * @param mixed $idOrder
     * @param mixed $idOrderState
     * @param array $templateVars
     *
     * @return void
     */
    public function advance($idOrder, $idOrderState, array $templateVars)
    {
        $this->advanced[] = array((int) $idOrder, (int) $idOrderState);
    }

    /**
     * @param mixed $idOrder
     * @param mixed $text
     *
     * @return void
     */
    public function note($idOrder, $text)
    {
        $this->notes[] = array((int) $idOrder, (string) $text);
    }
}

/**
 * The order-state helper. Only the abandonment allowlist matters here.
 */
class NoHoldPayReconcileFakeStates
{
    /** @var int[] */
    public $allowed = array(6, 8);

    /**
     * @param mixed $id
     *
     * @return bool
     */
    public function isAbandonmentStateId($id)
    {
        return in_array((int) $id, $this->allowed, true);
    }
}

/**
 * The advisory locks.
 */
class NoHoldPayReconcileFakeLocks implements NoHoldPayReconcileLocks
{
    /** @var bool */
    public $grantPayment = true;

    /** @var bool */
    public $grantPass = true;

    /** @var array every acquire and release, in order */
    public $calls = array();

    /**
     * @param mixed $paymentId
     *
     * @return bool
     */
    public function acquirePayment($paymentId)
    {
        $this->calls[] = array('acquirePayment', (string) $paymentId, $this->grantPayment);

        return $this->grantPayment;
    }

    /**
     * @param mixed $paymentId
     *
     * @return bool
     */
    public function releasePayment($paymentId)
    {
        $this->calls[] = array('releasePayment', (string) $paymentId, true);

        return true;
    }

    /**
     * @param mixed $idShop
     *
     * @return bool
     */
    public function acquirePass($idShop)
    {
        $this->calls[] = array('acquirePass', (string) (int) $idShop, $this->grantPass);

        return $this->grantPass;
    }

    /**
     * @param mixed $idShop
     *
     * @return bool
     */
    public function releasePass($idShop)
    {
        $this->calls[] = array('releasePass', (string) (int) $idShop, true);

        return true;
    }
}

/**
 * The clock. Whole seconds, driven by the case.
 */
class NoHoldPayReconcileFakeClock implements NoHoldPayReconcileClock
{
    /** @var int */
    public $at = 1000000;

    /** @var int added to the clock after every reading */
    public $step = 0;

    /** @var int */
    public $readings = 0;

    /**
     * @return int
     */
    public function now()
    {
        ++$this->readings;
        $value = $this->at;
        $this->at += $this->step;

        return $value;
    }
}

/**
 * A database handle exposing only what the retention delete needs.
 */
class NoHoldPayReconcileFakeDb
{
    /** @var array statements issued */
    public $statements = array();

    /** @var bool */
    public $throws = false;

    /** @var bool */
    public $result = true;

    /**
     * @param string $sql
     *
     * @return bool
     */
    public function execute($sql)
    {
        if ($this->throws) {
            throw new \RuntimeException('delete refused');
        }
        $this->statements[] = (string) $sql;

        return $this->result;
    }
}

/**
 * A collaborator that is an object but cannot be driven.
 */
class NoHoldPayReconcileFakeStranger
{
}

return function ($t) {
    // -------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------

    $stamp = function ($ts) {
        return date('Y-m-d H:i:s', (int) $ts);
    };

    $row = function (array $overrides = array()) use ($stamp) {
        return array_merge(array(
            'id_nhp_payment' => 7,
            'id_shop' => 1,
            'id_cart' => 42,
            'order_id' => 'ps-a1b2c3d4-42',
            'payment_id' => 'pay-abc',
            'quoted_amount' => '10.000000',
            'quoted_currency' => 'EUR',
            'quoted_id_currency' => 2,
            'key_mode' => 'live',
            'status' => 'awaiting_payment',
            'applied_at' => null,
            'expires_at' => $stamp(500000),
            'expired_at' => null,
            'last_failure_at' => null,
            'date_add' => $stamp(400000),
        ), $overrides);
    };

    $confirmed = function (array $overrides = array()) {
        return array(
            'ok' => true,
            'status' => 200,
            'code' => null,
            'data' => array_merge(array(
                'id' => 'pay-abc',
                'status' => 'confirmed',
                'order_id' => 'ps-a1b2c3d4-42',
                'fiat_currency' => 'EUR',
                'fiat_amount' => '10.00',
                'confirmation_type' => 'full',
            ), $overrides),
        );
    };

    $withStatus = function ($status) {
        return array(
            'ok' => true,
            'status' => 200,
            'code' => null,
            'data' => array(
                'id' => 'pay-abc',
                'status' => $status,
                'order_id' => 'ps-a1b2c3d4-42',
                'fiat_currency' => 'EUR',
                'fiat_amount' => '10.00',
            ),
        );
    };

    // A reconciler with every collaborator exposed, so a case can arrange one
    // and assert on the others.
    $build = function ($cancelStateId = 6) {
        $parts = array(
            'client' => new NoHoldPayReconcileFakeClient(),
            'store' => new NoHoldPayReconcileFakeStore(),
            'settle' => new NoHoldPayReconcileFakeSettle(),
            'orders' => new NoHoldPayReconcileFakeOrders(),
            'states' => new NoHoldPayReconcileFakeStates(),
            'locks' => new NoHoldPayReconcileFakeLocks(),
            'clock' => new NoHoldPayReconcileFakeClock(),
        );
        $parts['reconciler'] = new NoHoldPayReconcile(
            $parts['client'],
            $parts['store'],
            $parts['settle'],
            $parts['orders'],
            $parts['states'],
            $parts['locks'],
            $parts['clock'],
            $cancelStateId
        );

        return $parts;
    };

    $names = function (array $calls) {
        $out = array();
        foreach ($calls as $call) {
            $out[] = $call[0];
        }

        return $out;
    };

    // -------------------------------------------------------------------
    // Terminal and cancellable vocabularies
    // -------------------------------------------------------------------

    $terminal = NoHoldPayReconcile::terminalStatuses();

    $t->true('confirmed is a terminal status', in_array('confirmed', $terminal, true));
    $t->true('overpaid is a terminal status', in_array('overpaid', $terminal, true));
    $t->true('cancelled is a terminal status', in_array('cancelled', $terminal, true));
    $t->true('failed is a terminal status', in_array('failed', $terminal, true));
    $t->true('refunded is a terminal status', in_array('refunded', $terminal, true));
    $t->true('expired_reorged is a terminal status', in_array('expired_reorged', $terminal, true));

    // Late grace can revive an expired payment, so our bookkeeping never calls
    // it final and neither may the selector.
    $t->false('expired is NOT a terminal status', in_array('expired', $terminal, true));
    $t->false('underpaid is NOT a terminal status', in_array('underpaid', $terminal, true));

    $t->true('isTerminalStatus reads confirmed', NoHoldPayReconcile::isTerminalStatus('confirmed'));
    $t->false('isTerminalStatus refuses expired', NoHoldPayReconcile::isTerminalStatus('expired'));
    $t->false('isTerminalStatus refuses a non-string', NoHoldPayReconcile::isTerminalStatus(array()));

    $t->eq(
        'exactly three statuses may close an order out',
        NoHoldPayReconcile::cancellableStatuses(),
        array('cancelled', 'failed', 'expired')
    );

    $t->true('cancelled may close out', NoHoldPayReconcile::isCancellableStatus('cancelled'));
    $t->true('failed may close out', NoHoldPayReconcile::isCancellableStatus('failed'));
    $t->true('expired may close out', NoHoldPayReconcile::isCancellableStatus('expired'));

    // Money arrived under every one of these. Closing the order out would be
    // deciding a refund or an acceptance question that belongs to the merchant.
    $t->false('underpaid never closes out', NoHoldPayReconcile::isCancellableStatus('underpaid'));
    $t->false(
        'expired_underpaid never closes out',
        NoHoldPayReconcile::isCancellableStatus('expired_underpaid')
    );
    $t->false('refunded never closes out', NoHoldPayReconcile::isCancellableStatus('refunded'));
    $t->false(
        'expired_reorged never closes out',
        NoHoldPayReconcile::isCancellableStatus('expired_reorged')
    );
    $t->false('a non-string never closes out', NoHoldPayReconcile::isCancellableStatus(null));

    // -------------------------------------------------------------------
    // The window arithmetic
    // -------------------------------------------------------------------

    // Ten seconds, thirty seconds, two minutes, ten minutes, thirty minutes,
    // two hours, eight hours and twenty-four hours: the eight waits between the
    // platform's nine attempts.
    $t->eq(
        'the ladder constant is the sum of its eight rungs',
        NoHoldPayReconcile::LADDER_SECONDS,
        10 + 30 + 120 + 600 + 1800 + 7200 + 28800 + 86400
    );

    // Each rung can run up to a quarter long.
    $t->eq(
        'the jitter constant is a quarter of the ladder',
        NoHoldPayReconcile::JITTER_SECONDS,
        (int) (NoHoldPayReconcile::LADDER_SECONDS / 4)
    );

    $t->true(
        'the margin is generous enough to clear all-high jitter',
        NoHoldPayReconcile::DEFAULT_MARGIN_SECONDS > NoHoldPayReconcile::JITTER_SECONDS
    );

    $t->true(
        'the default window outlasts a ladder that jitters high on every rung',
        NoHoldPayReconcile::defaultWindowSeconds()
            > (NoHoldPayReconcile::LADDER_SECONDS + NoHoldPayReconcile::JITTER_SECONDS)
    );

    $t->eq(
        'the default window is the ladder plus the margin',
        NoHoldPayReconcile::defaultWindowSeconds(),
        NoHoldPayReconcile::LADDER_SECONDS + NoHoldPayReconcile::DEFAULT_MARGIN_SECONDS
    );

    $t->eq(
        'windowSeconds with no arguments takes the shipped pair',
        NoHoldPayReconcile::windowSeconds(),
        NoHoldPayReconcile::defaultWindowSeconds()
    );

    $t->eq('windowSeconds adds its two arguments', NoHoldPayReconcile::windowSeconds(100, 25), 125);
    $t->eq('windowSeconds folds a negative ladder to zero', NoHoldPayReconcile::windowSeconds(-500, 25), 25);
    $t->eq('windowSeconds folds a negative margin to zero', NoHoldPayReconcile::windowSeconds(100, -5), 100);
    $t->eq(
        'windowSeconds falls back on an unusable ladder',
        NoHoldPayReconcile::windowSeconds('not a number', 0),
        NoHoldPayReconcile::LADDER_SECONDS
    );
    $t->eq('windowSeconds reads a numeric string', NoHoldPayReconcile::windowSeconds('60', '40'), 100);

    // -------------------------------------------------------------------
    // The age anchor
    // -------------------------------------------------------------------

    $t->eq(
        'the anchor is the creation stamp when it is the only one',
        NoHoldPayReconcile::ladderAnchor(array('date_add' => $stamp(400000))),
        400000
    );

    $t->eq(
        'the anchor takes the LATEST stamp on the row, not the earliest',
        NoHoldPayReconcile::ladderAnchor(array(
            'date_add' => $stamp(400000),
            'expires_at' => $stamp(500000),
            'expired_at' => $stamp(700000),
            'last_failure_at' => $stamp(600000),
        )),
        700000
    );

    $t->eq(
        'a failure stamp can be the anchor on its own',
        NoHoldPayReconcile::ladderAnchor(array(
            'date_add' => $stamp(400000),
            'last_failure_at' => $stamp(900000),
        )),
        900000
    );

    $t->null(
        'a row with nothing datable has no anchor',
        NoHoldPayReconcile::ladderAnchor(array('date_add' => null, 'expires_at' => ''))
    );

    // Without a strict sql_mode MySQL stores this happily, and it parses to the
    // year zero rather than failing, which would make every row carrying one
    // look infinitely old and select it at once.
    $t->null(
        'the zero date is not an anchor',
        NoHoldPayReconcile::ladderAnchor(array('date_add' => '0000-00-00 00:00:00'))
    );

    $t->null(
        'a malformed stamp is not an anchor',
        NoHoldPayReconcile::ladderAnchor(array('date_add' => 'yesterday'))
    );

    $t->null(
        'a non-string stamp is not an anchor',
        NoHoldPayReconcile::ladderAnchor(array('date_add' => 1234567))
    );

    // -------------------------------------------------------------------
    // Candidate selection, at and around the boundary
    // -------------------------------------------------------------------

    $anchor = 1000000;
    $window = NoHoldPayReconcile::defaultWindowSeconds();
    $boundaryRow = $row(array(
        'date_add' => $stamp($anchor),
        'expires_at' => null,
    ));

    $t->false(
        'one second before the window closes the row is not a candidate',
        NoHoldPayReconcile::isCandidate($boundaryRow, $anchor + $window - 1)
    );
    $t->true(
        'exactly at the window the row becomes a candidate',
        NoHoldPayReconcile::isCandidate($boundaryRow, $anchor + $window)
    );
    $t->true(
        'one second past the window the row is still a candidate',
        NoHoldPayReconcile::isCandidate($boundaryRow, $anchor + $window + 1)
    );

    // The jitter margin is what keeps the reconciler off the platform's last
    // legitimate attempt. A row aged past the nominal ladder alone must not be
    // selected yet.
    $t->false(
        'a row aged only past the nominal ladder is not yet a candidate',
        NoHoldPayReconcile::isCandidate($boundaryRow, $anchor + NoHoldPayReconcile::LADDER_SECONDS)
    );
    $t->false(
        'a row aged past ladder plus all-high jitter is still not a candidate',
        NoHoldPayReconcile::isCandidate(
            $boundaryRow,
            $anchor + NoHoldPayReconcile::LADDER_SECONDS + NoHoldPayReconcile::JITTER_SECONDS
        )
    );

    $t->true(
        'a caller-supplied window moves the boundary',
        NoHoldPayReconcile::isCandidate($boundaryRow, $anchor + 30, 20, 10)
    );
    $t->false(
        'a caller-supplied window is still exclusive below its boundary',
        NoHoldPayReconcile::isCandidate($boundaryRow, $anchor + 29, 20, 10)
    );

    $far = $anchor + $window + 10;

    $t->false(
        'an applied row is never a candidate',
        NoHoldPayReconcile::isCandidate(
            $row(array('date_add' => $stamp($anchor), 'expires_at' => null, 'applied_at' => $stamp($anchor))),
            $far
        )
    );
    $t->true(
        'an empty applied stamp reads as unapplied',
        NoHoldPayReconcile::isCandidate(
            $row(array('date_add' => $stamp($anchor), 'expires_at' => null, 'applied_at' => '')),
            $far
        )
    );
    $t->false(
        'a confirmed row is never a candidate',
        NoHoldPayReconcile::isCandidate(
            $row(array('date_add' => $stamp($anchor), 'expires_at' => null, 'status' => 'confirmed')),
            $far
        )
    );
    $t->false(
        'a refunded row is never a candidate',
        NoHoldPayReconcile::isCandidate(
            $row(array('date_add' => $stamp($anchor), 'expires_at' => null, 'status' => 'refunded')),
            $far
        )
    );
    $t->true(
        'an expired row IS still a candidate',
        NoHoldPayReconcile::isCandidate(
            $row(array('date_add' => $stamp($anchor), 'expires_at' => null, 'status' => 'expired')),
            $far
        )
    );
    $t->false(
        'a row with no payment id is never a candidate',
        NoHoldPayReconcile::isCandidate(
            $row(array('date_add' => $stamp($anchor), 'expires_at' => null, 'payment_id' => null)),
            $far
        )
    );
    $t->false(
        'a row with a blank payment id is never a candidate',
        NoHoldPayReconcile::isCandidate(
            $row(array('date_add' => $stamp($anchor), 'expires_at' => null, 'payment_id' => '   ')),
            $far
        )
    );
    $t->false(
        'a row with no usable id is never a candidate',
        NoHoldPayReconcile::isCandidate(
            $row(array('date_add' => $stamp($anchor), 'expires_at' => null, 'id_nhp_payment' => 0)),
            $far
        )
    );
    $t->false(
        'a row that cannot be dated is never a candidate',
        NoHoldPayReconcile::isCandidate(
            $row(array('date_add' => null, 'expires_at' => null)),
            $far
        )
    );

    // -------------------------------------------------------------------
    // candidates(): ordering, re-filtering and the batch bound
    // -------------------------------------------------------------------

    $pool = array(
        $row(array('id_nhp_payment' => 3, 'payment_id' => 'p3', 'date_add' => $stamp($anchor + 200), 'expires_at' => null)),
        $row(array('id_nhp_payment' => 1, 'payment_id' => 'p1', 'date_add' => $stamp($anchor), 'expires_at' => null)),
        $row(array('id_nhp_payment' => 2, 'payment_id' => 'p2', 'date_add' => $stamp($anchor + 100), 'expires_at' => null)),
    );

    $ordered = NoHoldPayReconcile::candidates($pool, $far + 200);
    $t->eq('candidates returns every eligible row', count($ordered), 3);
    $t->eq('candidates puts the oldest first', $ordered[0]['payment_id'], 'p1');
    $t->eq('candidates orders by age, not by input order', $ordered[1]['payment_id'], 'p2');
    $t->eq('candidates puts the newest last', $ordered[2]['payment_id'], 'p3');

    $tied = array(
        $row(array('id_nhp_payment' => 9, 'payment_id' => 'p9', 'date_add' => $stamp($anchor), 'expires_at' => null)),
        $row(array('id_nhp_payment' => 4, 'payment_id' => 'p4', 'date_add' => $stamp($anchor), 'expires_at' => null)),
    );
    $tiedOut = NoHoldPayReconcile::candidates($tied, $far);
    $t->eq('a tie on age is broken by the row id', $tiedOut[0]['payment_id'], 'p4');
    $t->eq('the tie-break is total, not partial', $tiedOut[1]['payment_id'], 'p9');

    // The pool comes from a query somewhere else. The guarantee that a terminal
    // or already-settled row is never touched has to belong to this class.
    $polluted = array(
        $row(array('id_nhp_payment' => 5, 'payment_id' => 'p5', 'status' => 'confirmed', 'date_add' => $stamp($anchor), 'expires_at' => null)),
        $row(array('id_nhp_payment' => 6, 'payment_id' => 'p6', 'applied_at' => $stamp($anchor), 'date_add' => $stamp($anchor), 'expires_at' => null)),
        $row(array('id_nhp_payment' => 8, 'payment_id' => 'p8', 'date_add' => $stamp($anchor), 'expires_at' => null)),
        'not a row',
    );
    $cleaned = NoHoldPayReconcile::candidates($polluted, $far);
    $t->eq('a polluted pool is re-filtered down to the eligible rows', count($cleaned), 1);
    $t->eq('the survivor is the only eligible row', $cleaned[0]['payment_id'], 'p8');

    $t->eq(
        'the batch bound slices the selection',
        count(NoHoldPayReconcile::candidates($pool, $far + 200, null, null, 2)),
        2
    );
    $t->eq(
        'a zero batch selects nothing',
        count(NoHoldPayReconcile::candidates($pool, $far + 200, null, null, 0)),
        0
    );

    $t->eq('clampBatch folds a negative to zero', NoHoldPayReconcile::clampBatch(-4), 0);
    $t->eq(
        'clampBatch caps at the ceiling',
        NoHoldPayReconcile::clampBatch(9999),
        NoHoldPayReconcile::MAX_BATCH
    );
    $t->eq('clampBatch passes a usable value through', NoHoldPayReconcile::clampBatch(7), 7);

    $t->eq(
        'clampBudget lifts zero to the floor',
        NoHoldPayReconcile::clampBudget(0),
        NoHoldPayReconcile::MIN_BUDGET_SECONDS
    );
    $t->eq(
        'clampBudget caps at the ceiling',
        NoHoldPayReconcile::clampBudget(9999),
        NoHoldPayReconcile::MAX_BUDGET_SECONDS
    );
    $t->eq('clampBudget passes a usable value through', NoHoldPayReconcile::clampBudget(4), 4);

    // -------------------------------------------------------------------
    // Construction refuses a collaborator it cannot drive
    // -------------------------------------------------------------------

    $constructed = null;
    try {
        $parts = $build();
        $constructed = get_class($parts['reconciler']);
    } catch (\Throwable $e) {
        $constructed = 'threw: ' . $e->getMessage();
    }
    $t->eq('a full set of collaborators constructs', $constructed, 'NoHoldPayReconcile');

    $refusedStranger = '';
    try {
        new NoHoldPayReconcile(
            new NoHoldPayReconcileFakeStranger(),
            new NoHoldPayReconcileFakeStore(),
            new NoHoldPayReconcileFakeSettle(),
            new NoHoldPayReconcileFakeOrders(),
            new NoHoldPayReconcileFakeStates(),
            new NoHoldPayReconcileFakeLocks(),
            new NoHoldPayReconcileFakeClock(),
            6
        );
    } catch (\Throwable $e) {
        $refusedStranger = get_class($e);
    }
    $t->eq(
        'a client missing its methods is refused at construction',
        $refusedStranger,
        'NoHoldPayReconcileException'
    );

    $refusedScalar = '';
    try {
        new NoHoldPayReconcile(
            new NoHoldPayReconcileFakeClient(),
            'not an object',
            new NoHoldPayReconcileFakeSettle(),
            new NoHoldPayReconcileFakeOrders(),
            new NoHoldPayReconcileFakeStates(),
            new NoHoldPayReconcileFakeLocks(),
            new NoHoldPayReconcileFakeClock(),
            6
        );
    } catch (\Throwable $e) {
        $refusedScalar = get_class($e);
    }
    $t->eq(
        'a store that is not an object is refused at construction',
        $refusedScalar,
        'NoHoldPayReconcileException'
    );

    // -------------------------------------------------------------------
    // ok -> settle, through the one settle path
    // -------------------------------------------------------------------

    $p = $build();
    $candidate = $row();
    $p['client']->answers = array($confirmed());
    // Deliberately NOT the row handed in. The settle path must use the copy
    // re-read under the lock, because the one selected minutes ago is exactly
    // the copy a concurrent delivery has been changing.
    $p['store']->fresh = $row(array('order_reference' => 'FRESHONE'));
    $p['store']->orderIds = array(11, 12);

    $settled = $p['reconciler']->reconcileOne($candidate);

    $t->eq('a confirmed payment settles', $settled['outcome'], NoHoldPayReconcile::OUTCOME_SETTLED);
    $t->eq('the settle verdict is recorded', $settled['verdict'], NoHoldPayVerify::OK);
    $t->eq('the settle path saw the platform status', $settled['status'], 'confirmed');
    $t->eq('the platform was asked about this payment', $p['client']->asked, array('pay-abc'));
    $t->eq('the settle object was entered exactly once', count($p['settle']->applied), 1);
    $t->eq(
        'settle was handed the row re-read under the lock',
        $p['settle']->applied[0][0]['order_reference'],
        'FRESHONE'
    );
    $t->eq(
        'settle was handed the whole order set',
        $p['settle']->applied[0][1],
        array(11, 12)
    );
    $t->eq('settle stamps the confirmed status', $p['settle']->applied[0][2], 'confirmed');
    $t->eq(
        'the mail carries no envelope variables, because no envelope arrived',
        $p['settle']->applied[0][3],
        array()
    );
    $t->eq('the payment lock was taken and released', $names($p['locks']->calls), array(
        'acquirePayment',
        'releasePayment',
    ));
    $t->eq('every credited order was noted', count($p['orders']->notes), 2);
    $t->true(
        'the note tells the merchant the notification never arrived',
        strpos($p['orders']->notes[0][1], 'never reached this store') !== false
    );
    $t->eq('a settled payment writes no failure', $p['store']->writes, array());

    // -------------------------------------------------------------------
    // ok, but the settlement shape is one this module must not credit
    // -------------------------------------------------------------------

    $p = $build();
    $candidate = $row();
    $p['client']->answers = array($confirmed(array('confirmation_type' => 'merchant_accepted')));
    $p['store']->fresh = $candidate;
    $p['store']->orderIds = array(11);

    $shape = $p['reconciler']->reconcileOne($candidate);

    $t->eq(
        'a settlement shape outside the allowlist is held',
        $shape['outcome'],
        NoHoldPayReconcile::OUTCOME_HELD
    );
    $t->eq('an unrecognised shape never reaches the settle object', count($p['settle']->applied), 0);
    $t->eq('an unrecognised shape never takes the payment lock', $p['locks']->calls, array());
    $t->eq('an unrecognised shape stamps the row', count($p['store']->writes), 1);
    $t->eq('the stamp is a failure record', $p['store']->writes[0][0], 'recordFailure');
    $t->true(
        'the merchant is told the order was not marked paid',
        strpos($p['orders']->notes[0][1], 'NOT marked paid') !== false
    );

    // A shortfall accepted by hand. The stamp is the one the order page turns into
    // "Payment needs a human", the same as when the webhook makes this decision.
    $p = $build();
    $candidate = $row();
    $p['client']->answers = array($confirmed(array('confirmation_type' => 'manual')));
    $p['store']->fresh = $candidate;
    $p['store']->orderIds = array(11);
    $byHand = $p['reconciler']->reconcileOne($candidate);
    $t->eq('a shortfall accepted by hand is held', $byHand['outcome'], NoHoldPayReconcile::OUTCOME_HELD);
    $t->eq('and never credited', count($p['settle']->applied), 0);
    $t->true('its note says who accepted it', strpos($p['orders']->notes[0][1], 'accepted this payment by hand') !== false);
    $t->eq('its stamp is the manual review one', $p['store']->writes[0][2], 'settle_manual_review');
    $t->eq(
        'which the order page shows as a payment that needs a human',
        NoHoldPayFailures::classify($p['store']->writes[0][2]),
        NoHoldPayFailures::CLASS_MANUAL_REVIEW
    );

    // A customer who paid in full, only late: confirmed, no transaction listed,
    // expiry long past. It settles like any other payment.
    $p = $build();
    $candidate = $row(array('expired_at' => $stamp(900000)));
    $p['client']->answers = array($confirmed(array('confirmation_type' => 'full', 'transactions' => array())));
    $p['store']->fresh = $candidate;
    $p['store']->orderIds = array(11);
    $late = $p['reconciler']->reconcileOne($candidate);
    $t->eq('a late payment in full settles', $late['outcome'], NoHoldPayReconcile::OUTCOME_SETTLED);

    // -------------------------------------------------------------------
    // transient -> nothing happens. Not one write, not one call.
    // -------------------------------------------------------------------

    $p = $build();
    $candidate = $row();
    $p['client']->answers = array(array('ok' => false, 'status' => 0, 'code' => null, 'data' => null));
    $p['store']->fresh = $candidate;
    $p['store']->orderIds = array(11, 12);

    $waiting = $p['reconciler']->reconcileOne($candidate);

    $t->eq(
        'an unreachable platform leaves the payment waiting',
        $waiting['outcome'],
        NoHoldPayReconcile::OUTCOME_WAITING
    );
    $t->eq('the transient verdict is carried out', $waiting['verdict'], NoHoldPayVerify::TRANSIENT);
    $t->eq('a transient answer writes NOTHING to the store', $p['store']->writes, array());
    $t->eq('a transient answer takes no lock', $p['locks']->calls, array());
    $t->eq('a transient answer never enters the settle object', count($p['settle']->applied), 0);
    $t->eq('a transient answer moves no order', $p['orders']->advanced, array());
    $t->eq('a transient answer writes no note', $p['orders']->notes, array());
    $t->eq('a transient answer reads nothing back', $p['store']->reads, array());

    // A 503 is the same story told by a reachable server.
    $p = $build();
    $p['client']->answers = array(array('ok' => false, 'status' => 503, 'code' => null, 'data' => null));
    $p['store']->fresh = $row();
    $serverDown = $p['reconciler']->reconcileOne($row());
    $t->eq(
        'a server error also leaves the payment waiting',
        $serverDown['outcome'],
        NoHoldPayReconcile::OUTCOME_WAITING
    );
    $t->eq('a server error changes nothing', $p['store']->writes, array());

    // An answer that is not an envelope at all is treated the same way.
    $p = $build();
    $p['client']->fallback = 'not an envelope';
    $unreadable = $p['reconciler']->reconcileOne($row());
    $t->eq(
        'an unreadable client answer leaves the payment waiting',
        $unreadable['outcome'],
        NoHoldPayReconcile::OUTCOME_WAITING
    );
    $t->eq('an unreadable client answer changes nothing', $p['store']->writes, array());

    // -------------------------------------------------------------------
    // terminal -> close out, and only into an allowlisted state
    // -------------------------------------------------------------------

    $p = $build(6);
    $candidate = $row(array('status' => 'awaiting_payment'));
    $p['client']->answers = array($withStatus('cancelled'));
    $p['store']->fresh = $candidate;
    $p['store']->orderIds = array(11);
    $p['orders']->snapshots = array(11 => array(
        'id' => 11,
        'id_currency' => 2,
        'total_paid' => '10.00',
        'current_state' => 3,
        'reference' => 'ABCDEFGHI',
        'settled' => false,
    ));

    $closed = $p['reconciler']->reconcileOne($candidate);

    $t->eq('a cancelled payment closes the order out', $closed['outcome'], NoHoldPayReconcile::OUTCOME_CANCELLED);
    $t->eq('the closing reason names the platform status', $closed['reason'], 'closed:cancelled');
    $t->eq('the order was moved once', count($p['orders']->advanced), 1);
    $t->eq('the order was moved into the allowlisted state', $p['orders']->advanced[0], array(11, 6));
    $t->eq('the payment lock was taken for the close', $names($p['locks']->calls), array(
        'acquirePayment',
        'releasePayment',
    ));
    $t->eq('our own row records the platform status', $p['store']->writes[0][0], 'markStatus');
    $t->eq('the recorded status is the routed one', $p['store']->writes[0][2], 'cancelled');
    $t->true(
        'the note says the decision came from asking, not from a timer',
        strpos($p['orders']->notes[0][1], 'not by a time limit') !== false
    );

    // failed takes the same path with its own status.
    $p = $build(8);
    $p['client']->answers = array($withStatus('failed'));
    $p['store']->fresh = $row();
    $p['store']->orderIds = array(11);
    $p['orders']->snapshots = array(11 => array(
        'id' => 11, 'id_currency' => 2, 'total_paid' => '10.00',
        'current_state' => 3, 'reference' => 'ABCDEFGHI', 'settled' => false,
    ));
    $failedOut = $p['reconciler']->reconcileOne($row());
    $t->eq('a failed payment closes the order out', $failedOut['outcome'], NoHoldPayReconcile::OUTCOME_CANCELLED);
    $t->eq('the error state is also allowlisted', $p['orders']->advanced[0], array(11, 8));
    $t->eq('a failed payment records the failed status', $p['store']->writes[0][2], 'failed');

    // expired closes the order out but keeps our own status revivable.
    $p = $build(6);
    $expiredRow = $row(array('status' => 'awaiting_payment'));
    $p['client']->answers = array($withStatus('expired'));
    $p['store']->fresh = $expiredRow;
    $p['store']->orderIds = array(11);
    $p['orders']->snapshots = array(11 => array(
        'id' => 11, 'id_currency' => 2, 'total_paid' => '10.00',
        'current_state' => 3, 'reference' => 'ABCDEFGHI', 'settled' => false,
    ));
    $expiredOut = $p['reconciler']->reconcileOne($expiredRow);
    $t->eq('an expired payment closes the order out', $expiredOut['outcome'], NoHoldPayReconcile::OUTCOME_CANCELLED);
    $t->eq('an expired payment takes the expiry stamp', $p['store']->writes[0][0], 'stampExpired');
    $t->eq(
        'the expiry stamp keeps whatever status the row already carried',
        $p['store']->writes[0][2],
        'awaiting_payment'
    );
    $t->eq('an expired payment writes exactly one row stamp', count($p['store']->writes), 1);

    // -------------------------------------------------------------------
    // A state outside the allowlist strands stock, so it is refused
    // -------------------------------------------------------------------

    $p = $build(7);
    $p['client']->answers = array($withStatus('cancelled'));
    $p['store']->fresh = $row();
    $p['store']->orderIds = array(11);
    $p['orders']->snapshots = array(11 => array(
        'id' => 11, 'id_currency' => 2, 'total_paid' => '10.00',
        'current_state' => 3, 'reference' => 'ABCDEFGHI', 'settled' => false,
    ));

    $stranded = $p['reconciler']->reconcileOne($row());

    $t->eq(
        'a state outside the allowlist holds instead of closing out',
        $stranded['outcome'],
        NoHoldPayReconcile::OUTCOME_HELD
    );
    $t->eq('the reason names the unusable state', $stranded['reason'], 'cancel_state_unusable');
    $t->eq('no order is moved into an unusable state', $p['orders']->advanced, array());
    $t->eq('an unusable state takes no lock', $p['locks']->calls, array());
    $t->eq('an unusable state stamps the row', $p['store']->writes[0][0], 'recordFailure');
    $t->eq(
        'the failure names the misconfiguration',
        $p['store']->writes[0][2],
        'reconcile_cancel_state_unusable'
    );
    $t->true(
        'the merchant is told which setting to fix',
        strpos($p['orders']->notes[0][1], 'NoHoldPay settings page') !== false
    );

    $p = $build(0);
    $p['client']->answers = array($withStatus('cancelled'));
    $p['store']->fresh = $row();
    $p['store']->orderIds = array(11);
    $unset = $p['reconciler']->reconcileOne($row());
    $t->eq(
        'an unresolved cancelled state holds instead of closing out',
        $unset['outcome'],
        NoHoldPayReconcile::OUTCOME_HELD
    );
    $t->eq('an unresolved state moves no order', $unset['reason'], 'cancel_state_unusable');

    // -------------------------------------------------------------------
    // Every other non-ok answer is noted and left alone
    // -------------------------------------------------------------------

    $held = array(
        'underpaid' => 'a partly paid payment is never closed out',
        'expired_underpaid' => 'a partly paid expired payment is never closed out',
        'refunded' => 'a refunded payment is never closed out',
        'expired_reorged' => 'a reversed payment is never closed out',
    );

    foreach ($held as $status => $label) {
        $p = $build(6);
        $p['client']->answers = array($withStatus($status));
        $p['store']->fresh = $row();
        $p['store']->orderIds = array(11);
        $p['orders']->snapshots = array(11 => array(
            'id' => 11, 'id_currency' => 2, 'total_paid' => '10.00',
            'current_state' => 3, 'reference' => 'ABCDEFGHI', 'settled' => false,
        ));

        $outcome = $p['reconciler']->reconcileOne($row());
        $t->eq($label, $outcome['outcome'], NoHoldPayReconcile::OUTCOME_HELD);
        $t->eq($label . ' and moves no order', $p['orders']->advanced, array());
    }

    // A confirmed payment for less than we quoted is wrong, not unresolved.
    $p = $build(6);
    $p['client']->answers = array($confirmed(array('fiat_amount' => '4.00')));
    $p['store']->fresh = $row();
    $p['store']->orderIds = array(11);
    $short = $p['reconciler']->reconcileOne($row());
    $t->eq('a short amount is held for a human', $short['outcome'], NoHoldPayReconcile::OUTCOME_HELD);
    $t->eq('a short amount never enters the settle object', count($p['settle']->applied), 0);
    $t->eq('a short amount moves no order', $p['orders']->advanced, array());

    // A configuration failure carries no payment status at all, so there is
    // nothing to close out on.
    $p = $build(6);
    $p['client']->answers = array(array('ok' => false, 'status' => 401, 'code' => null, 'data' => null));
    $p['store']->fresh = $row();
    $p['store']->orderIds = array(11);
    $badKey = $p['reconciler']->reconcileOne($row());
    $t->eq('a configuration failure is held', $badKey['outcome'], NoHoldPayReconcile::OUTCOME_HELD);
    $t->eq('a configuration failure carries the config verdict', $badKey['verdict'], NoHoldPayVerify::CONFIG);
    $t->eq('a configuration failure moves no order', $p['orders']->advanced, array());

    // A 200 carrying a payment object with no id is not a statement about a
    // payment, so no status is read off it.
    $p = $build(6);
    $p['client']->answers = array(array(
        'ok' => true,
        'status' => 200,
        'code' => null,
        'data' => array('status' => 'cancelled'),
    ));
    $p['store']->fresh = $row();
    $p['store']->orderIds = array(11);
    $noId = $p['reconciler']->reconcileOne($row());
    $t->eq('a body with no payment id is not evidence', $noId['status'], '');
    $t->eq('a body with no payment id moves no order', $p['orders']->advanced, array());

    // -------------------------------------------------------------------
    // A paid order is never closed out, whatever the payment now says
    // -------------------------------------------------------------------

    $p = $build(6);
    $p['client']->answers = array($withStatus('cancelled'));
    $p['store']->fresh = $row();
    $p['store']->orderIds = array(11);
    $p['orders']->snapshots = array(11 => array(
        'id' => 11, 'id_currency' => 2, 'total_paid' => '10.00',
        'current_state' => 2, 'reference' => 'ABCDEFGHI', 'settled' => true,
    ));

    $paidAlready = $p['reconciler']->reconcileOne($row());

    $t->eq(
        'a paid order is held rather than closed out',
        $paidAlready['outcome'],
        NoHoldPayReconcile::OUTCOME_HELD
    );
    $t->eq('a paid order is never moved', $p['orders']->advanced, array());
    $t->eq('the guard stamps the row', $p['store']->writes[0][0], 'recordFailure');
    $t->eq(
        'the guard names the reason',
        $p['store']->writes[0][2],
        'reconcile_order_already_paid'
    );
    $t->true(
        'the merchant is told to check for a second payment',
        strpos($p['orders']->notes[0][1], 'paid a second way') !== false
    );

    // A set that could not be read is held. The settled-order guard answers
    // false for an empty set, so without this a payment whose orders all failed
    // to load would be stamped closed with nobody having established that those
    // orders are not paid.
    $p = $build(6);
    $p['client']->answers = array($withStatus('cancelled'));
    $p['store']->fresh = $row();
    $p['store']->orderIds = array(11, 12);
    $p['orders']->snapshots = array();

    $unreadable = $p['reconciler']->reconcileOne($row());

    $t->eq(
        'an unreadable order set is held rather than closed out',
        $unreadable['outcome'],
        NoHoldPayReconcile::OUTCOME_HELD
    );
    $t->eq('an unreadable order set names its reason', $unreadable['reason'], 'orders_unreadable');
    $t->eq('an unreadable order set stamps no status', $p['store']->writes[0][0], 'recordFailure');
    $t->eq(
        'an unreadable order set writes only the failure',
        count($p['store']->writes),
        1
    );
    $t->eq('an unreadable order set moves nothing', $p['orders']->advanced, array());

    // An order already sitting in the target state is noted but not re-moved.
    $p = $build(6);
    $p['client']->answers = array($withStatus('cancelled'));
    $p['store']->fresh = $row();
    $p['store']->orderIds = array(11);
    $p['orders']->snapshots = array(11 => array(
        'id' => 11, 'id_currency' => 2, 'total_paid' => '10.00',
        'current_state' => 6, 'reference' => 'ABCDEFGHI', 'settled' => false,
    ));
    $already = $p['reconciler']->reconcileOne($row());
    $t->eq('a repeat close still reports closed', $already['outcome'], NoHoldPayReconcile::OUTCOME_CANCELLED);
    $t->eq('a repeat close piles up no history rows', $p['orders']->advanced, array());
    $t->eq('a repeat close still notes the order', count($p['orders']->notes), 1);

    // -------------------------------------------------------------------
    // A lock that is not granted leaves the row untouched
    // -------------------------------------------------------------------

    $p = $build(6);
    $p['locks']->grantPayment = false;
    $p['client']->answers = array($confirmed());
    $p['store']->fresh = $row();
    $p['store']->orderIds = array(11);

    $lockedSettle = $p['reconciler']->reconcileOne($row());

    $t->eq(
        'a refused lock stops the settle',
        $lockedSettle['outcome'],
        NoHoldPayReconcile::OUTCOME_LOCKED
    );
    $t->eq('a refused lock writes nothing', $p['store']->writes, array());
    $t->eq('a refused lock never enters the settle object', count($p['settle']->applied), 0);
    $t->eq('a refused lock reads no row back', $p['store']->reads, array());
    $t->eq('a refused lock notes nothing', $p['orders']->notes, array());
    $t->eq('a refused lock is not released', $names($p['locks']->calls), array('acquirePayment'));

    $p = $build(6);
    $p['locks']->grantPayment = false;
    $p['client']->answers = array($withStatus('cancelled'));
    $p['store']->fresh = $row();
    $p['store']->orderIds = array(11);
    $p['orders']->snapshots = array(11 => array(
        'id' => 11, 'id_currency' => 2, 'total_paid' => '10.00',
        'current_state' => 3, 'reference' => 'ABCDEFGHI', 'settled' => false,
    ));

    $lockedCancel = $p['reconciler']->reconcileOne($row());

    $t->eq(
        'a refused lock stops the close',
        $lockedCancel['outcome'],
        NoHoldPayReconcile::OUTCOME_LOCKED
    );
    $t->eq('a refused lock moves no order', $p['orders']->advanced, array());
    $t->eq('a refused lock stamps no status', $p['store']->writes, array());

    // -------------------------------------------------------------------
    // What the lock is FOR: the row is re-read after it is granted
    // -------------------------------------------------------------------

    $p = $build(6);
    $p['client']->answers = array($confirmed());
    // A delivery settled this payment while the reconciler was on the network.
    $p['store']->fresh = $row(array('applied_at' => $stamp(2000000)));
    $p['store']->orderIds = array(11);

    $raced = $p['reconciler']->reconcileOne($row());

    $t->eq(
        'a payment settled under the lock is skipped',
        $raced['outcome'],
        NoHoldPayReconcile::OUTCOME_SKIPPED
    );
    $t->eq('the reason names the race', $raced['reason'], 'already_applied');
    $t->eq('the raced payment is never credited a second time', count($p['settle']->applied), 0);
    $t->eq('the lock is still released after a skip', $names($p['locks']->calls), array(
        'acquirePayment',
        'releasePayment',
    ));

    $p = $build(6);
    $p['client']->answers = array($confirmed());
    $p['store']->fresh = null;
    $vanished = $p['reconciler']->reconcileOne($row());
    $t->eq(
        'a row that vanished under the lock is skipped',
        $vanished['outcome'],
        NoHoldPayReconcile::OUTCOME_SKIPPED
    );
    $t->eq('the vanished row is never credited', count($p['settle']->applied), 0);

    // -------------------------------------------------------------------
    // A settle that refuses records nothing about money
    // -------------------------------------------------------------------

    $p = $build(6);
    $p['client']->answers = array($confirmed());
    $p['store']->fresh = $row();
    $p['store']->orderIds = array(11);
    $p['settle']->results = array(array(
        'applied' => false,
        'refusal' => 'order_set_does_not_reconcile',
        'credited' => array(),
        'skipped' => array(),
        'sum' => '9.00',
        'note' => 'refused',
        'stamped' => false,
    ));

    $refused = $p['reconciler']->reconcileOne($row());

    $t->eq('a refused settle is reported as refused', $refused['outcome'], NoHoldPayReconcile::OUTCOME_REFUSED);
    $t->eq('the refusal is carried out', $refused['reason'], 'order_set_does_not_reconcile');
    $t->eq('a refused settle stamps the row', $p['store']->writes[0][0], 'recordFailure');
    $t->eq(
        'the stamp is the settle refusal',
        $p['store']->writes[0][2],
        'order_set_does_not_reconcile'
    );

    // -------------------------------------------------------------------
    // An unusable row is skipped before anything is asked
    // -------------------------------------------------------------------

    $p = $build(6);
    $skipped = $p['reconciler']->reconcileOne(array('id_nhp_payment' => 0, 'payment_id' => ''));
    $t->eq('an unusable row is skipped', $skipped['outcome'], NoHoldPayReconcile::OUTCOME_SKIPPED);
    $t->eq('an unusable row is never sent to the platform', $p['client']->asked, array());

    // -------------------------------------------------------------------
    // run(): the batch and the wall clock actually bound the pass
    // -------------------------------------------------------------------

    $manyRows = array();
    for ($i = 1; $i <= 5; ++$i) {
        $manyRows[] = $row(array(
            'id_nhp_payment' => $i,
            'payment_id' => 'pay-' . $i,
            'date_add' => $stamp($anchor),
            'expires_at' => null,
        ));
    }

    $p = $build(6);
    $p['clock']->at = $far;
    $p['client']->fallback = array('ok' => false, 'status' => 0, 'code' => null, 'data' => null);
    $batched = $p['reconciler']->run($manyRows, 2, 30);

    $t->eq('the batch bound selects only two rows', $batched['selected'], 2);
    $t->eq('the batch bound examines only two rows', $batched['examined'], 2);
    $t->eq('the batch bound reaches the platform twice', count($p['client']->asked), 2);
    $t->eq('a pass that finished its batch reports exhausted', $batched['stopped'], 'exhausted');
    $t->eq('the counts are tallied by outcome', $batched['counts'], array(
        NoHoldPayReconcile::OUTCOME_WAITING => 2,
    ));

    // Each clock reading advances two seconds, so a three second budget stops
    // the pass well before the batch runs out.
    $p = $build(6);
    $p['clock']->at = $far;
    $p['clock']->step = 2;
    $p['client']->fallback = array('ok' => false, 'status' => 0, 'code' => null, 'data' => null);
    $budgeted = $p['reconciler']->run($manyRows, 5, 3);

    $t->eq('the budget selected the whole batch', $budgeted['selected'], 5);
    $t->eq('the budget stopped the pass after one payment', $budgeted['examined'], 1);
    $t->eq('the budget stopped it mid-batch, not before it started', count($p['client']->asked), 1);
    $t->eq('a pass that ran out of time says so', $budgeted['stopped'], 'budget');

    // A pass entered with no time left starts nothing.
    $p = $build(6);
    $p['clock']->at = $far;
    $p['clock']->step = 60;
    $p['client']->fallback = array('ok' => false, 'status' => 0, 'code' => null, 'data' => null);
    $starved = $p['reconciler']->run($manyRows, 5, 1);
    $t->eq('a pass with no time left examines nothing', $starved['examined'], 0);
    $t->eq('a starved pass reaches the platform not at all', count($p['client']->asked), 0);
    $t->eq('a starved pass reports the budget', $starved['stopped'], 'budget');

    // A pool full of rows this class may not touch produces no work at all.
    $p = $build(6);
    $p['clock']->at = $far;
    $ineligible = $p['reconciler']->run(array(
        $row(array('status' => 'confirmed', 'date_add' => $stamp($anchor), 'expires_at' => null)),
        $row(array('applied_at' => $stamp($anchor), 'date_add' => $stamp($anchor), 'expires_at' => null)),
    ), 10, 30);
    $t->eq('an ineligible pool selects nothing', $ineligible['selected'], 0);
    $t->eq('an ineligible pool asks the platform nothing', count($p['client']->asked), 0);

    // A collaborator that throws stops the pass instead of reaching the page.
    $p = $build(6);
    $p['clock']->at = $far;
    $p['client']->throws = true;
    $exploded = $p['reconciler']->run($manyRows, 5, 30);
    $t->eq('a throwing collaborator stops the pass', $exploded['stopped'], 'error');
    $t->eq('the failing row is counted once', $exploded['examined'], 1);
    $t->eq(
        'the failing row is reported as an error',
        $exploded['outcomes'][1],
        NoHoldPayReconcile::OUTCOME_ERROR
    );

    // The armed credit flag is reported so the caller can answer on it.
    $p = $build(6);
    $p['clock']->at = $far;
    $p['settle']->inFlight = true;
    $p['client']->fallback = array('ok' => false, 'status' => 0, 'code' => null, 'data' => null);
    $flagged = $p['reconciler']->run($manyRows, 1, 30);
    $t->true('the pass reports whether anything irreversible was attempted', $flagged['credit_in_flight']);

    // -------------------------------------------------------------------
    // A pass that threw AFTER money moved is a merchant-visible fault
    // -------------------------------------------------------------------
    //
    // The webhook answers 2xx on its armed flag rather than a retryable status,
    // so the platform never sends that delivery again. When the throw happens
    // inside this pass instead, the same thing is true of the same money and
    // the merchant has to be told the same thing: an order may carry a credit
    // whose bookkeeping never finished. The log line that already exists is not
    // that - it is written at a severity no merchant is mailed at and lands in
    // a file most never open.

    $bannerWrites = function (array $writes) {
        $out = array();
        foreach ($writes as $write) {
            if ($write[0] === 'putState' && array_key_exists('last_failure', $write[2])) {
                $out[] = $write;
            }
        }

        return $out;
    };

    $p = $build(6);
    $p['clock']->at = $far;
    // Reaches the settle object, which arms its flag and then throws - the
    // exact shape of a credit whose caller never got to finish.
    $p['client']->fallback = $confirmed();
    $p['store']->fresh = $row();
    $p['store']->orderIds = array(11);
    $p['settle']->inFlight = true;
    $p['settle']->throws = true;

    $partial = $p['reconciler']->run($manyRows, 5, 30);
    $banners = $bannerWrites($p['store']->writes);

    $t->eq('a pass that threw after a credit still stops the pass', $partial['stopped'], 'error');
    $t->eq('and raises exactly one banner', count($banners), 1);
    $t->eq(
        'the banner is the class the webhook raises for the same condition',
        $banners[0][2]['last_failure'],
        NoHoldPayFailures::CLASS_CREDIT_INCOMPLETE
    );
    $t->eq('the banner is written against the shop of the row that threw', $banners[0][1], 1);
    $t->true(
        'the banner is stamped, so the configuration page can age it',
        isset($banners[0][2]['last_failure_at']) && $banners[0][2]['last_failure_at'] !== ''
    );
    $t->eq(
        'the merchant is told to check the order before shipping',
        NoHoldPayFailures::severityFor(NoHoldPayFailures::CLASS_CREDIT_INCOMPLETE),
        NoHoldPayFailures::SEVERITY_CRITICAL
    );

    // The other three quadrants. The banner takes BOTH halves of the condition,
    // because a banner raised on the armed flag alone would fire on every shop
    // that ever settles through this pass and occupy the one slot the real
    // failures need.
    $p = $build(6);
    $p['clock']->at = $far;
    $p['client']->throws = true;
    $noCredit = $p['reconciler']->run($manyRows, 5, 30);
    $t->eq('a throw before any credit still stops the pass', $noCredit['stopped'], 'error');
    $t->eq('but raises no banner', $bannerWrites($p['store']->writes), array());

    $p = $build(6);
    $p['clock']->at = $far;
    $p['settle']->inFlight = true;
    $p['client']->fallback = array('ok' => false, 'status' => 0, 'code' => null, 'data' => null);
    $healthy = $p['reconciler']->run($manyRows, 5, 30);
    $t->eq('a healthy pass reports the armed flag', $healthy['credit_in_flight'], true);
    $t->eq('and raises no banner for it', $bannerWrites($p['store']->writes), array());

    // A row with no shop to write against is left alone rather than written
    // somewhere arbitrary: shop 0 is not shop 1, and a banner on the wrong shop
    // is one the merchant never sees while it hides the one they need.
    $p = $build(6);
    $p['clock']->at = $far;
    $p['client']->fallback = $confirmed();
    $p['store']->fresh = $row();
    $p['store']->orderIds = array(11);
    $p['settle']->inFlight = true;
    $p['settle']->throws = true;
    $shopless = array();
    foreach ($manyRows as $one) {
        $one['id_shop'] = 0;
        $shopless[] = $one;
    }
    $p['reconciler']->run($shopless, 5, 30);
    $t->eq('a row naming no shop raises no banner', $bannerWrites($p['store']->writes), array());

    // -------------------------------------------------------------------
    // shouldRun(): the throttle, and two callers that cannot both win
    // -------------------------------------------------------------------

    $p = $build(6);
    $p['clock']->at = 2000000;
    $p['store']->state = null;

    $t->true('a shop with no maintenance stamp is due', $p['reconciler']->shouldRun(1, 3600));
    $t->eq('the stamp is written before the work', $p['store']->writes[0][0], 'putState');
    $t->eq('the stamp names the maintenance column', array_keys($p['store']->writes[0][2]), array('pruned_at'));
    $t->eq(
        'the stamp is the clock, rendered for the column',
        $p['store']->writes[0][2]['pruned_at'],
        $stamp(2000000)
    );
    $t->eq('the pass lock is taken and released', $names($p['locks']->calls), array(
        'acquirePass',
        'releasePass',
    ));

    $p = $build(6);
    $p['clock']->at = 2000000;
    $p['store']->state = array('pruned_at' => $stamp(1999000));
    $t->false('a shop stamped inside the interval is not due', $p['reconciler']->shouldRun(1, 3600));
    $t->eq('a shop that is not due writes nothing', $p['store']->writes, array());
    $t->eq('a shop that is not due takes no lock', $p['locks']->calls, array());

    $p = $build(6);
    $p['clock']->at = 2000000;
    $p['store']->state = array('pruned_at' => $stamp(1990000));
    $t->true('a shop stamped outside the interval is due', $p['reconciler']->shouldRun(1, 3600));

    // The concurrent caller. The winner holds the lock, so the loser is refused
    // it and stands down without writing anything.
    $p = $build(6);
    $p['clock']->at = 2000000;
    $p['store']->state = null;
    $p['locks']->grantPass = false;
    $t->false('a caller refused the pass lock stands down', $p['reconciler']->shouldRun(1, 3600));
    $t->eq('the caller that lost the lock writes nothing', $p['store']->writes, array());

    // And the sharper race: the lock IS granted, because the winner already
    // released it, and the re-read under the lock finds the winner's stamp.
    $p = $build(6);
    $p['clock']->at = 2000000;
    $p['store']->stateQueue = array(
        null,
        array('pruned_at' => $stamp(2000000)),
    );
    $t->false(
        'a caller that wins the lock late is refused by the re-read',
        $p['reconciler']->shouldRun(1, 3600)
    );
    $t->eq('the late caller writes nothing', $p['store']->writes, array());
    $t->eq('the late caller still releases the lock', $names($p['locks']->calls), array(
        'acquirePass',
        'releasePass',
    ));
    $t->eq('the late caller read the stamp twice', count($p['store']->reads), 2);

    // A stamp in the future is not due, which is the right answer under a clock
    // that jumped.
    $p = $build(6);
    $p['clock']->at = 2000000;
    $p['store']->state = array('pruned_at' => $stamp(2500000));
    $t->false('a stamp in the future is not due', $p['reconciler']->shouldRun(1, 3600));

    // A store that cannot answer must not break the page this rides on.
    $p = $build(6);
    $p['store']->throws = true;
    $t->false('a store failure refuses the pass rather than raising', $p['reconciler']->shouldRun(1, 3600));

    $p = $build(6);
    $p['clock']->at = 2000000;
    $p['store']->state = null;
    $t->true('an unusable interval falls back to the default', $p['reconciler']->shouldRun(1, 'nonsense'));

    // -------------------------------------------------------------------
    // prune(): retention, delegated
    // -------------------------------------------------------------------

    // The floor is three orders of magnitude clear of the delivery ladder, so a
    // mis-set retention value can only ever keep more rows than needed.
    $t->true(
        'the shortest retention window dwarfs the delivery ladder',
        (NoHoldPaySchema::MIN_RETENTION_DAYS * 86400) > (NoHoldPayReconcile::LADDER_SECONDS * 10)
    );

    $p = $build(6);
    $db = new NoHoldPayReconcileFakeDb();
    $report = $p['reconciler']->prune(5, 2000000, $db);

    $t->true('a prune with a usable handle runs', $report['ran']);
    $t->eq(
        'a retention value below the floor is lifted to it',
        $report['days'],
        NoHoldPaySchema::MIN_RETENTION_DAYS
    );
    $t->eq(
        'the cutoff is the schema helper own arithmetic',
        $report['cutoff'],
        NoHoldPaySchema::pruneCutoff(2000000, NoHoldPaySchema::MIN_RETENTION_DAYS)
    );
    $t->eq('the prune issues one statement', count($db->statements), 1);
    $t->true(
        'the statement deletes delivery rows below the cutoff',
        strpos($db->statements[0], $report['cutoff']) !== false
    );
    $t->true(
        'the statement never touches the credit ledger',
        strpos($db->statements[0], 'noholdpay_credit') === false
    );

    $p = $build(6);
    $report = $p['reconciler']->prune(null, 2000000, new NoHoldPayReconcileFakeDb());
    $t->eq(
        'an unset retention value takes the shipped default',
        $report['days'],
        NoHoldPaySchema::RETENTION_DAYS
    );

    $p = $build(6);
    $failing = new NoHoldPayReconcileFakeDb();
    $failing->throws = true;
    $report = $p['reconciler']->prune(90, 2000000, $failing);
    $t->false('a failing prune reports that it did not run', $report['ran']);
    $t->true('a failing prune reports why', $report['error'] !== '');

    $p = $build(6);
    $p['clock']->at = 2000000;
    $db = new NoHoldPayReconcileFakeDb();
    $report = $p['reconciler']->prune(90, null, $db);
    $t->eq(
        'a prune with no timestamp asks the injected clock',
        $report['cutoff'],
        NoHoldPaySchema::pruneCutoff(2000000, 90)
    );
};
