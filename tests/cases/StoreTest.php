<?php
/**
 * The store is the only place in the module that talks to a database, so the
 * suite stands a fake handle in for the driver and reads back the exact bytes
 * the store would have sent.
 *
 * The properties under test are the ones that decide whether a confirmed
 * payment is credited, credited twice, or discarded: that a failure THROWS
 * rather than returning null, that the dedup read never writes, that a
 * duplicate key is distinguishable from a broken server, that an over-length
 * value is refused before the insert, and that no caller value is ever
 * concatenated into a statement.
 */

/**
 * Stands in for PrestaShop's driver.
 *
 * escape() is addslashes rather than the driver's own quoting. The property
 * being tested is that every value reaches SQL through the handle's escaper,
 * not which escaper the driver installs, and addslashes makes the difference
 * between an escaped and an unescaped value visible in an assertion.
 */
class NoHoldPayFakeDb implements NoHoldPayDbHandle
{
    /** @var array every statement issued, in order */
    public $queries = array();

    /**
     * Only the statements that went to the SINGLE-ROW read.
     *
     * Kept apart from $queries because the driver behind selectRow appends its
     * own ' LIMIT 1' and the one behind selectAll does not, so the two are
     * subject to different rules and an assertion over the merged list could
     * only ever express the weaker of them.
     *
     * @var array
     */
    public $rowQueries = array();

    /** @var array every value handed to the escaper */
    public $escaped = array();

    /** @var int how many of the statements were writes */
    public $writes = 0;

    /** @var array queued selectRow results */
    public $rowQueue = array();

    /** @var array queued selectAll results */
    public $allQueue = array();

    /** @var bool what write() reports */
    public $writeResult = true;

    /** @var int */
    public $insertId = 7;

    /** @var int */
    public $affected = 1;

    /** @var int the driver error number reported after each statement */
    public $error = 0;

    /** @var bool make the driver raise, the dev-mode and TypeError shapes */
    public $throw = false;

    /** @var bool make the post-statement reads raise instead of the statement */
    public $throwOnMeta = false;

    /**
     * @param string $value
     *
     * @return string
     */
    public function escape($value)
    {
        $this->escaped[] = $value;

        return addslashes($value);
    }

    /**
     * @param string $sql
     *
     * @return array|false
     */
    public function selectRow($sql)
    {
        // Recorded before record() runs, because record() is what raises when the
        // handle is set to throw, and the statement still has to be visible to
        // the assertion that reads this list.
        $this->rowQueries[] = $sql;
        $this->record($sql);
        $row = array_shift($this->rowQueue);

        return $row === null ? false : $row;
    }

    /**
     * @param string $sql
     *
     * @return array|false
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
        ++$this->writes;
        $this->record($sql);

        return $this->writeResult;
    }

    /**
     * @return int
     */
    public function insertId()
    {
        if ($this->throwOnMeta) {
            throw new \RuntimeException('the driver raised');
        }

        return $this->insertId;
    }

    /**
     * @return int
     */
    public function affectedRows()
    {
        if ($this->throwOnMeta) {
            throw new \RuntimeException('the driver raised');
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
     * @return string the statement issued last
     */
    public function last()
    {
        return $this->queries ? end($this->queries) : '';
    }

    /**
     * @param string $sql
     *
     * @return void
     */
    private function record($sql)
    {
        $this->queries[] = $sql;
        if ($this->throw) {
            // A RuntimeException stands in for PrestaShopDatabaseException in dev
            // mode. The Error shape is exercised separately.
            throw new \RuntimeException('the driver raised');
        }
    }
}

/**
 * The clock pinned, so a statement can be asserted byte for byte.
 *
 * Subclassing also proves now() is reachable from outside the class, which is
 * the only reason it is protected rather than private.
 */
class NoHoldPayFixedClockStore extends NoHoldPayStore
{
    /**
     * @return string
     */
    protected function now()
    {
        return '2026-08-13 10:00:00';
    }
}

return function ($t) {
    $fresh = function () {
        return new NoHoldPayFakeDb();
    };
    $store = function ($db) {
        return new NoHoldPayFixedClockStore($db);
    };

    // Catch a call and report what came out of it: the exception kind, or the
    // literal string 'no throw' when it returned normally.
    $kindOf = function ($call) {
        try {
            $call();
        } catch (\Throwable $e) {
            if (!($e instanceof NoHoldPayStoreException)) {
                return 'wrong class: ' . get_class($e);
            }

            return $e->kind();
        }

        return 'no throw';
    };

    $intent = array(
        'id_shop' => 1,
        'id_cart' => 42,
        'order_id' => 'ps-a1b2c3d4-42',
        'quoted_amount' => '49.990000',
        'quoted_currency' => 'USD',
        'quoted_id_currency' => 3,
        'key_mode' => 'test',
        'id_group' => null,
    );

    $group = array(
        'id_group' => 'btc',
        'name' => 'Bitcoin',
        'description' => null,
        'logo_url' => null,
        'default_token' => 'BTC:BTC',
        'tokens_csv' => 'BTC:BTC',
        'min_amount' => null,
        'enabled' => true,
        'sort_order' => 0,
    );

    // Every method that reaches the database, with arguments that are otherwise
    // valid. Driven as a table so the coverage assertion below can prove nothing
    // was left out.
    $calls = array(
        'findById' => function ($s) {
            return $s->findById(7);
        },
        'findByPaymentId' => function ($s) {
            return $s->findByPaymentId('6f1d0f6a-6b0e-4a4a-9f2a-3c2b1d0e9f88');
        },
        'findByCart' => function ($s) {
            return $s->findByCart(1, 42);
        },
        'reconcileCandidates' => function ($s) {
            return $s->reconcileCandidates(1, '2026-08-13 09:00:00', array('confirmed', 'refunded'), 10);
        },
        'ordersForPayment' => function ($s) {
            return $s->ordersForPayment(7);
        },
        'paymentForOrder' => function ($s) {
            return $s->paymentForOrder(5);
        },
        'paymentsForCustomer' => function ($s) {
            return $s->paymentsForCustomer(12);
        },
        'creditsForTransaction' => function ($s) {
            return $s->creditsForTransaction('nhp_6f1d0f6a');
        },
        'deliveriesForPayment' => function ($s) {
            return $s->deliveriesForPayment('6f1d0f6a-6b0e-4a4a-9f2a-3c2b1d0e9f88', 12);
        },
        'eventSeen' => function ($s) {
            return $s->eventSeen('evt_0001');
        },
        'creditAlreadyRecorded' => function ($s) {
            return $s->creditAlreadyRecorded('nhp_6f1d0f6a', 5);
        },
        'mintAttemptsForCart' => function ($s) {
            return $s->mintAttemptsForCart(1, 42);
        },
        'getState' => function ($s) {
            return $s->getState(1);
        },
        'groupsForShop' => function ($s) {
            return $s->groupsForShop(1, true);
        },
        'findGroup' => function ($s) {
            return $s->findGroup(1, 'btc');
        },
        'insertIntent' => function ($s) use ($intent) {
            return $s->insertIntent($intent);
        },
        'updateIntent' => function ($s) {
            return $s->updateIntent(7, 'pay_1', 'https://example.test/c/1', '2026-08-13 11:00:00', 'awaiting_payment');
        },
        'markApplied' => function ($s) {
            return $s->markApplied(7, 'confirmed');
        },
        'markStatus' => function ($s) {
            return $s->markStatus(7, 'confirming');
        },
        'stampExpired' => function ($s) {
            return $s->stampExpired(7, 'expired');
        },
        'anonymisePayment' => function ($s) {
            return $s->anonymisePayment(7, '2026-08-18 09:00:00');
        },
        'recordFailure' => function ($s) {
            return $s->recordFailure(7, 'http:503');
        },
        'setOrderReference' => function ($s) {
            return $s->setOrderReference(7, 'ABCDEFGHI');
        },
        'claimMintAttempt' => function ($s) {
            return $s->claimMintAttempt(7, 12);
        },
        'linkOrder' => function ($s) {
            return $s->linkOrder(7, 5);
        },
        'recordEvent' => function ($s) {
            return $s->recordEvent('evt_0001', 'payment.confirmed', 'pay_1', 5, 'ok');
        },
        'insertCreditLedgerRow' => function ($s) {
            return $s->insertCreditLedgerRow('nhp_6f1d0f6a', 5, '49.990000');
        },
        'putState' => function ($s) {
            return $s->putState(1, array('last_failure' => 'http:503'));
        },
        'saveGroup' => function ($s) use ($group) {
            return $s->saveGroup(1, $group);
        },
        'deleteGroup' => function ($s) {
            return $s->deleteGroup(1, 'btc');
        },
    );

    // --- a database failure is never an answer -------------------------------
    //
    // The whole reason this class exists. A method that returned null on a
    // failure would let a transient blip look exactly like "this payment is not
    // ours", which the webhook answers 200 - permanently discarding a confirmed
    // payment with no retry left and nobody told.

    // Collected while every method is driven, so the LIMIT assertion at the end
    // of this file sees the statement each of them actually built.
    $singleRowReads = array();

    foreach ($calls as $name => $call) {
        $db = $fresh();
        $db->error = 1054;
        $s = $store($db);
        $t->eq(
            $name . ' throws when the driver reports an error',
            $kindOf(function () use ($call, $s) {
                $call($s);
            }),
            'failure'
        );
        $singleRowReads = array_merge($singleRowReads, $db->rowQueries);
    }

    foreach ($calls as $name => $call) {
        $db = $fresh();
        $db->throw = true;
        $s = $store($db);
        $t->eq(
            $name . ' throws when the driver itself raises',
            $kindOf(function () use ($call, $s) {
                $call($s);
            }),
            'failure'
        );
    }

    // A write that reports false with no error number is still a failure. On a
    // production shop PrestaShop's driver swallows the error and returns false,
    // so the return value is the only signal left.
    $db = $fresh();
    $db->writeResult = false;
    $s = $store($db);
    $t->eq(
        'a write reporting false is a failure even with no error number',
        $kindOf(function () use ($s) {
            $s->markStatus(7, 'confirming');
        }),
        'failure'
    );

    // An Error is not an Exception. Catching only Exception here would let a
    // TypeError out of the webhook handler as a 500.
    $db = $fresh();
    $s = $store($db);
    $t->eq(
        'a driver raising an Error is still a store failure',
        $kindOf(function () use ($s) {
            $s->findById(7);
        }),
        'no throw'
    );

    // The reads that follow a statement are wrapped too. A driver that raises
    // there rather than on the statement would otherwise leave this class
    // throwing something the caller does not catch, which reaches the webhook
    // as a 500 and burns the whole retry ladder.
    $db = $fresh();
    $db->throwOnMeta = true;
    $s = $store($db);
    $t->eq(
        'a driver raising on the new row id is a store failure',
        $kindOf(function () use ($s, $intent) {
            $s->insertIntent($intent);
        }),
        'failure'
    );
    $t->eq(
        'a driver raising on the row count is a store failure',
        $kindOf(function () use ($s) {
            $s->markApplied(7, 'confirmed');
        }),
        'failure'
    );
    $t->eq(
        'a driver raising on the mint row count is a store failure',
        $kindOf(function () use ($s) {
            $s->claimMintAttempt(7, 12);
        }),
        'failure'
    );

    // The coverage gate: a method added to the store without a row in the table
    // above fails here rather than silently going untested.
    // tableFor and its core-table sibling resolve an identifier from a fixed
    // list and never reach the database, so neither has a failure row.
    $exempt = array('__construct', 'stateColumns', 'tableFor', 'coreTableFor', 'coreTables');
    $t->eq(
        'every database method is exercised by the failure table',
        array_values(array_diff(get_class_methods('NoHoldPayStore'), array_keys($calls), $exempt)),
        array()
    );

    // --- the three kinds are told apart --------------------------------------

    $db = $fresh();
    $db->error = 1054;
    $s = $store($db);
    $failure = null;
    try {
        $s->markStatus(7, 'x');
    } catch (\Throwable $e) {
        $failure = $e;
    }
    $t->true('a broken database is retryable', $failure->isRetryable());
    $t->false('a broken database is not a duplicate', $failure->isDuplicate());

    $db = $fresh();
    $db->error = 1062;
    $db->writeResult = false;
    $s = $store($db);
    $duplicate = null;
    try {
        $s->insertCreditLedgerRow('nhp_6f1d0f6a', 5, '49.990000');
    } catch (\Throwable $e) {
        $duplicate = $e;
    }
    $t->eq('the credit ledger reports a duplicate as its own kind', $duplicate->kind(), 'duplicate');
    $t->true('the credit ledger duplicate is flagged as one', $duplicate->isDuplicate());
    $t->false('a duplicate is never retried', $duplicate->isRetryable());
    $t->true(
        'the duplicate message carries no statement text',
        strpos($duplicate->getMessage(), 'INSERT') === false
    );
    $t->true(
        'the duplicate message names the operation',
        strpos($duplicate->getMessage(), 'insertCreditLedgerRow') !== false
    );

    // The second credit of the same order must be refused by the key, not by a
    // SELECT of ours. This is the guard that survives our own bookkeeping
    // failing, so it must never be swallowed.
    $t->eq(
        'a duplicate credit row is surfaced, never swallowed',
        $kindOf(function () use ($s) {
            $s->insertCreditLedgerRow('nhp_6f1d0f6a', 5, '49.990000');
        }),
        'duplicate'
    );

    // The two idempotent writes go the other way. Both run where a duplicate
    // decides nothing about money - one re-links an order, the other records a
    // delivery after the credit already committed, and once money has moved no
    // path may answer non-2xx.
    $t->eq(
        'a duplicate order link is success',
        $kindOf(function () use ($s) {
            $s->linkOrder(7, 5);
        }),
        'no throw'
    );
    $t->eq(
        'a duplicate delivery record is success',
        $kindOf(function () use ($s) {
            $s->recordEvent('evt_0001', 'payment.confirmed', 'pay_1', 5, 'ok');
        }),
        'no throw'
    );

    // The same two still fail on anything that is not a duplicate. This is what
    // separates them from INSERT IGNORE, which would swallow those too.
    $db = $fresh();
    $db->error = 1146;
    $db->writeResult = false;
    $s = $store($db);
    $t->eq(
        'an order link still fails on a missing table',
        $kindOf(function () use ($s) {
            $s->linkOrder(7, 5);
        }),
        'failure'
    );
    $t->eq(
        'a delivery record still fails on a missing table',
        $kindOf(function () use ($s) {
            $s->recordEvent('evt_0001', 'payment.confirmed', 'pay_1', 5, 'ok');
        }),
        'failure'
    );

    // --- the dedup read never writes -----------------------------------------
    //
    // Recording the delivery before the credit commits inverts the guard: the
    // re-verification call times out, we answer 503, and the platform's
    // redelivery of the same envelope id is then dismissed as a duplicate.

    $db = $fresh();
    $s = $store($db);
    $db->rowQueue = array(array('delivery_id' => 'evt_0001'));
    $t->true('a recorded delivery reads as seen', $s->eventSeen('evt_0001'));
    $t->eq('the dedup check issues no write', $db->writes, 0);
    $t->true(
        'the dedup check is a select',
        strpos($db->last(), 'SELECT delivery_id FROM `ps_noholdpay_delivery`') === 0
    );

    $db = $fresh();
    $s = $store($db);
    $t->false('an unseen delivery reads as unseen', $s->eventSeen('evt_0002'));
    $t->eq('an unseen delivery still issues no write', $db->writes, 0);

    // An unusable id answers false without querying at all. It cannot have been
    // recorded, because recordEvent refuses the same shapes.
    $db = $fresh();
    $s = $store($db);
    $t->false('an empty delivery id is not seen', $s->eventSeen(''));
    $t->eq('an empty delivery id issues no statement', count($db->queries), 0);
    $t->false('an over-length delivery id is not seen', $s->eventSeen(str_repeat('e', 192)));
    $t->eq('an over-length delivery id issues no statement', count($db->queries), 0);

    // The independent credit check is a read too, and it does not depend on our
    // own applied_at having been written.
    $db = $fresh();
    $s = $store($db);
    $db->rowQueue = array(array('id_order' => '5'));
    $t->true('a recorded credit reads as recorded', $s->creditAlreadyRecorded('nhp_x', 5));
    $t->eq('the credit check issues no write', $db->writes, 0);
    $t->true(
        'the credit check is keyed on the pair',
        strpos($db->last(), "WHERE transaction_id = 'nhp_x' AND id_order = 5") !== false
    );

    // --- over-length values are refused BEFORE the statement -----------------
    //
    // sql_mode is '' on a default merchant host, verified live, so MySQL cuts an
    // over-length value and says nothing. On a key column that means two
    // distinct ids collapsing into one row, after which a real event is
    // dismissed as a duplicate with no error anywhere.

    $rejections = array(
        array('an over-length order id', function ($s) use ($intent) {
            $intent['order_id'] = str_repeat('o', 97);
            $s->insertIntent($intent);
        }),
        array('an over-length payment id', function ($s) {
            $s->updateIntent(7, str_repeat('p', 192), null, null, null);
        }),
        array('an over-length transaction id', function ($s) {
            $s->insertCreditLedgerRow(str_repeat('n', 186), 5, '1.00');
        }),
        array('an over-length delivery id on the write path', function ($s) {
            $s->recordEvent(str_repeat('e', 192), 'payment.confirmed', null, null, 'ok');
        }),
        array('an over-length checkout url', function ($s) {
            $s->updateIntent(7, 'pay_1', str_repeat('u', 501), null, null);
        }),
        array('an over-length currency', function ($s) use ($intent) {
            $intent['quoted_currency'] = 'USDX';
            $s->insertIntent($intent);
        }),
        array('an over-length group name', function ($s) use ($group) {
            $group['name'] = str_repeat('g', 65);
            $s->saveGroup(1, $group);
        }),
        array('a null byte in a payment id', function ($s) {
            $s->updateIntent(7, "pay\0_1", null, null, null);
        }),
        array('an array where a string belongs', function ($s) use ($intent) {
            $intent['order_id'] = array('ps-a1b2c3d4-42');
            $s->insertIntent($intent);
        }),
    );

    foreach ($rejections as $case) {
        list($what, $call) = $case;
        $db = $fresh();
        $s = $store($db);
        $t->eq(
            $what . ' is refused',
            $kindOf(function () use ($call, $s) {
                $call($s);
            }),
            'input'
        );
        $t->eq($what . ' never reaches the database', count($db->queries), 0);
    }

    // An input refusal is permanent. Answering 503 to one would burn the whole
    // retry ladder against bytes that cannot change.
    $db = $fresh();
    $s = $store($db);
    $refusal = null;
    try {
        $s->insertCreditLedgerRow(str_repeat('n', 186), 5, '1.00');
    } catch (\Throwable $e) {
        $refusal = $e;
    }
    $t->false('an input refusal is not retryable', $refusal->isRetryable());
    $t->false('an input refusal is not a duplicate', $refusal->isDuplicate());

    // The boundaries themselves are storable. 185 is not a squeeze - the id is
    // 'nhp_' plus a 36-character UUID - and it is not forced by an index limit
    // either, since the 767-byte prefix applies per column. It is asserted
    // rather than assumed because the column is written and indexed.
    $db = $fresh();
    $s = $store($db);
    $t->eq(
        'a transaction id at exactly 185 bytes is stored',
        $kindOf(function () use ($s) {
            $s->insertCreditLedgerRow(str_repeat('n', 185), 5, '1.00');
        }),
        'no throw'
    );
    $t->eq(
        'a delivery id at exactly 191 bytes is stored',
        $kindOf(function () use ($s) {
            $s->recordEvent(str_repeat('e', 191), 'payment.confirmed', null, null, 'ok');
        }),
        'no throw'
    );

    // Diagnostics are the deliberate exception: clipped, not refused, because
    // they are written on a path where something has already failed and losing
    // the diagnostic would leave the merchant with neither.
    $db = $fresh();
    $s = $store($db);
    $s->recordFailure(7, str_repeat('z', 200));
    $t->true(
        'an over-length failure reason is clipped to its column',
        strpos($db->last(), "last_failure = '" . str_repeat('z', 64) . "'") !== false
    );
    $db = $fresh();
    $s = $store($db);
    $s->recordEvent('evt_0003', str_repeat('v', 200), null, null, str_repeat('w', 40));
    $t->true(
        'an over-length event name is clipped',
        strpos($db->last(), "'" . str_repeat('v', 64) . "'") !== false
    );
    $t->true(
        'an over-length verdict is clipped',
        strpos($db->last(), "'" . str_repeat('w', 16) . "'") !== false
    );

    // A delivery that names no order carries NULL. Zero is read as absent
    // rather than as order zero: this write runs after the money has moved, so
    // a caller's (int) cast of a null must not become a refusal there.
    $db = $fresh();
    $s = $store($db);
    $s->recordEvent('evt_0004', 'payment.expired', null, 0, null);
    $t->true(
        'a delivery naming no order is written with nulls',
        strpos($db->last(), "'evt_0004', 'payment.expired', NULL, NULL, NULL,") !== false
    );

    // --- money never reaches the column in a shape MySQL would rewrite -------

    $amounts = array(
        array('seven decimal places', '49.9999999', 'input'),
        array('fifteen integer digits', '123456789012345.00', 'input'),
        array('a negative amount', '-49.99', 'input'),
        array('a float', 49.99, 'input'),
        array('text', 'forty nine', 'input'),
        array('an amount with a trailing newline', "49.99\n", 'input'),
        array('six decimal places', '49.999999', 'no throw'),
        array('fourteen integer digits', '12345678901234.00', 'no throw'),
        array('trailing zeros past the scale', '49.99000000', 'no throw'),
        array('an integer amount', '50', 'no throw'),
    );

    foreach ($amounts as $case) {
        list($what, $value, $expected) = $case;
        $db = $fresh();
        $s = $store($db);
        $t->eq(
            'an amount with ' . $what . ' is handled',
            $kindOf(function () use ($s, $value) {
                $s->insertCreditLedgerRow('nhp_x', 5, $value);
            }),
            $expected
        );
    }

    // The figure is written as a quoted decimal string, never through a float.
    $db = $fresh();
    $s = $store($db);
    $s->insertCreditLedgerRow('nhp_x', 5, '49.990000');
    $t->true(
        'the amount is written as a decimal string',
        strpos($db->last(), "'nhp_x', 5, '49.990000', '2026-08-13 10:00:00'") !== false
    );

    // --- identifiers -----------------------------------------------------------
    //
    // (int) null and (int) 'abc' are both 0, and an id of 0 does not fail - it
    // reads a row that matches nothing, or writes a ledger row against order
    // zero, both quietly.

    $badIds = array(
        array('a zero row id', function ($s) {
            $s->findById(0);
        }),
        array('a negative row id', function ($s) {
            $s->findById(-1);
        }),
        array('a null order id on a credit row', function ($s) {
            $s->insertCreditLedgerRow('nhp_x', null, '1.00');
        }),
        array('a non-numeric cart id', function ($s) {
            $s->findByCart(1, 'abc');
        }),
        array('a float row id', function ($s) {
            $s->linkOrder(7.0, 5);
        }),
    );

    foreach ($badIds as $case) {
        list($what, $call) = $case;
        $db = $fresh();
        $s = $store($db);
        $t->eq(
            $what . ' is refused',
            $kindOf(function () use ($call, $s) {
                $call($s);
            }),
            'input'
        );
        $t->eq($what . ' issues no statement', count($db->queries), 0);
    }

    $db = $fresh();
    $s = $store($db);
    $t->eq(
        'a numeric string id is accepted',
        $kindOf(function () use ($s) {
            $s->linkOrder('7', '5');
        }),
        'no throw'
    );

    // --- datetimes -------------------------------------------------------------
    //
    // An unparseable datetime is stored as the zero date under sql_mode '', and
    // both the reuse predicate and the reconciler compare against that column,
    // so a zero date reads as long expired and sweeps every row it names.

    $db = $fresh();
    $s = $store($db);
    $t->eq(
        'a malformed expiry is refused',
        $kindOf(function () use ($s) {
            $s->updateIntent(7, 'pay_1', null, 'tomorrow', null);
        }),
        'input'
    );
    $t->eq(
        'an ISO expiry with a T separator is refused',
        $kindOf(function () use ($s) {
            $s->updateIntent(7, 'pay_1', null, '2026-08-13T11:00:00', null);
        }),
        'input'
    );
    $db = $fresh();
    $s = $store($db);
    $s->updateIntent(7, 'pay_1', null, null, null);
    $t->true(
        'an absent expiry is written as NULL, not as an empty string',
        strpos($db->last(), 'expires_at = NULL, status = NULL') !== false
    );
    $t->true(
        'an absent checkout url is written as NULL',
        strpos($db->last(), 'checkout_url = NULL') !== false
    );

    // --- the statements themselves ---------------------------------------------

    $db = $fresh();
    $s = $store($db);
    $s->insertIntent($intent);
    $t->eq(
        'the intent statement, byte for byte',
        $db->last(),
        'INSERT INTO `ps_noholdpay_payment` (id_shop, id_cart, order_id, quoted_amount,'
            . ' quoted_currency, quoted_id_currency, key_mode, id_group, mint_attempts, date_add,'
            . " date_upd) VALUES (1, 42, 'ps-a1b2c3d4-42', '49.990000', 'USD', 3, 'test', NULL, 0,"
            . " '2026-08-13 10:00:00', '2026-08-13 10:00:00')"
    );
    $t->eq('the intent row id is returned', $s->insertIntent($intent), 7);

    $db = $fresh();
    $db->insertId = 0;
    $s = $store($db);
    $t->eq(
        'an insert that reports no row id is a failure',
        $kindOf(function () use ($s, $intent) {
            $s->insertIntent($intent);
        }),
        'failure'
    );

    // applied_at and the terminal status are stamped together. A status written
    // without applied_at, or the reverse, is a half-armed guard - and applied_at
    // is what the second settle-class event of one payment reads.
    $db = $fresh();
    $s = $store($db);
    $t->true('markApplied reports the row it stamped', $s->markApplied(7, 'confirmed'));
    $t->true(
        'applied_at and the status are one statement',
        strpos($db->last(), "SET applied_at = '2026-08-13 10:00:00', status = 'confirmed'") !== false
    );
    $t->true(
        'markApplied only stamps a row that is not already applied',
        strpos($db->last(), 'AND applied_at IS NULL') !== false
    );

    $db = $fresh();
    $db->affected = 0;
    $s = $store($db);
    $t->false('markApplied reports false when another delivery got there first', $s->markApplied(7, 'confirmed'));

    // The mint bound lives in the WHERE, so the row itself refuses the attempt
    // past the cap rather than a read-then-write pair deciding it.
    $db = $fresh();
    $s = $store($db);
    $t->true('a mint attempt under the cap is claimed', $s->claimMintAttempt(7, 12));
    $t->true(
        'the cap is enforced by the statement',
        strpos($db->last(), 'mint_attempts = mint_attempts + 1') !== false
            && strpos($db->last(), 'AND mint_attempts < 12') !== false
    );
    $db = $fresh();
    $db->affected = 0;
    $s = $store($db);
    $t->false('a mint attempt at the cap is refused', $s->claimMintAttempt(7, 12));
    $t->eq(
        'a cap of zero is refused as input',
        $kindOf(function () use ($s) {
            $s->claimMintAttempt(7, 0);
        }),
        'input'
    );

    // The attempt count is summed across the cart's rows. A conflicting order id
    // produces a new row, and a per-row count would restart the bound each time.
    $db = $fresh();
    $s = $store($db);
    $db->rowQueue = array(array('attempts' => '5'));
    $t->eq('mint attempts are counted across the cart', $s->mintAttemptsForCart(1, 42), 5);
    $t->true(
        'the attempt count is a sum over the cart',
        strpos($db->last(), 'COALESCE(SUM(mint_attempts), 0) AS attempts') !== false
    );
    $db = $fresh();
    $s = $store($db);
    $t->eq('a cart with no rows has made no attempts', $s->mintAttemptsForCart(1, 42), 0);

    // Orders come back as integers from our own table, never from a core helper
    // that caches.
    $db = $fresh();
    $s = $store($db);
    $db->allQueue = array(array(array('id_order' => '5'), array('id_order' => '6')));
    $t->eq('the order set is returned as integers', $s->ordersForPayment(7), array(5, 6));
    $db = $fresh();
    $s = $store($db);
    $t->eq('a payment with no orders returns an empty set', $s->ordersForPayment(7), array());

    // A miss is null, and null is only ever a miss.
    $db = $fresh();
    $s = $store($db);
    $t->null('an unknown payment id is a miss', $s->findByPaymentId('nope'));
    $db->rowQueue = array(array('id_nhp_payment' => '7'));
    $t->eq('a known payment id returns the row', $s->findByPaymentId('pay_1'), array('id_nhp_payment' => '7'));

    // An empty payment id would otherwise match every intent row that never
    // reached the API, all of which carry an empty payment_id.
    $db = $fresh();
    $s = $store($db);
    $t->null('an empty payment id is a miss', $s->findByPaymentId(''));
    $t->null('a non-string payment id is a miss', $s->findByPaymentId(null));
    $t->null('an over-length payment id is a miss', $s->findByPaymentId(str_repeat('p', 192)));
    $t->eq('none of those issued a statement', count($db->queries), 0);

    $db = $fresh();
    $s = $store($db);
    $t->null('an unresolved group is a miss', $s->findGroup(1, 'ghost'));
    $t->null('an empty group slug is a miss', $s->findGroup(1, ''));
    $t->null('an over-length group slug is a miss', $s->findGroup(1, str_repeat('g', 33)));
    $t->eq('an unusable slug issues no statement', count($db->queries), 1);

    // --- the shop state row -----------------------------------------------------

    $db = $fresh();
    $s = $store($db);
    $t->eq(
        'an unknown state column is refused',
        $kindOf(function () use ($s) {
            $s->putState(1, array('id_shop' => 2));
        }),
        'input'
    );
    $t->eq('an unknown state column issues no statement', count($db->queries), 0);

    $s->putState(1, array());
    $t->eq('an empty state write issues no statement', count($db->queries), 0);

    $db = $fresh();
    $s = $store($db);
    $s->putState(1, array('last_failure' => 'http:503', 'last_failure_at' => '2026-08-13 09:00:00'));
    $t->eq(
        'the state upsert, byte for byte',
        $db->last(),
        'INSERT INTO `ps_noholdpay_state` (id_shop, last_failure, last_failure_at, last_escalated,'
            . " escalated_at, pruned_at) VALUES (1, 'http:503', '2026-08-13 09:00:00', NULL, NULL,"
            . " NULL) ON DUPLICATE KEY UPDATE last_failure = 'http:503',"
            . " last_failure_at = '2026-08-13 09:00:00', last_escalated = last_escalated,"
            . ' escalated_at = escalated_at, pruned_at = pruned_at'
    );

    // A key present with a null value is a deliberate clear, which is not the
    // same thing as the key being absent.
    $db = $fresh();
    $s = $store($db);
    $s->putState(1, array('last_failure' => null));
    $t->true(
        'an explicit null clears the column',
        strpos($db->last(), 'ON DUPLICATE KEY UPDATE last_failure = NULL,') !== false
    );
    $t->true(
        'the untouched columns keep their values',
        strpos($db->last(), 'pruned_at = pruned_at') !== false
    );

    // --- coin groups ------------------------------------------------------------

    $db = $fresh();
    $s = $store($db);
    $s->saveGroup(1, $group);
    $t->true(
        'a group stored without a restrict flag is restricted',
        strpos($db->last(), "'BTC:BTC', NULL, 1, 1, 0)") !== false
    );
    $t->true(
        'the reserved column name is quoted',
        strpos($db->last(), '`restrict`') !== false
    );

    $db = $fresh();
    $s = $store($db);
    $group['restrict'] = false;
    $s->saveGroup(1, $group);
    $t->true(
        'an explicitly unrestricted group is stored unrestricted',
        strpos($db->last(), '`restrict` = 0') !== false
    );

    $db = $fresh();
    $s = $store($db);
    $t->eq(
        'the enabled-only listing filters in the statement',
        $kindOf(function () use ($s) {
            $s->groupsForShop(1, true);
        }),
        'no throw'
    );
    $t->true('the enabled filter is present', strpos($db->last(), 'AND enabled = 1') !== false);
    $s->groupsForShop(1, false);
    $t->false('the full listing carries no enabled filter', strpos($db->last(), 'AND enabled = 1') !== false);

    // The table map refuses a name it does not know, so a table name can never
    // be derived from anything a caller passes.
    $t->eq(
        'an unknown table is refused',
        $kindOf(function () {
            NoHoldPayStore::tableFor('orders');
        }),
        'input'
    );
    $t->eq('the payment table is prefixed', NoHoldPayStore::tableFor('payment'), '`ps_noholdpay_payment`');
    $t->eq(
        'a non-string table name is refused',
        $kindOf(function () {
            NoHoldPayStore::tableFor(array('payment'));
        }),
        'input'
    );

    // Every table the schema installs is reachable, and nothing else is. The
    // list comes from the schema rather than from a copy of it here, so a table
    // added there cannot be silently unaddressable.
    $unreachable = array();
    foreach (NoHoldPaySchema::tables() as $logical) {
        if (NoHoldPayStore::tableFor($logical) !== '`' . NoHoldPaySchema::tableName($logical) . '`') {
            $unreachable[] = $logical;
        }
    }
    $t->eq('every installed table is addressable', $unreachable, array());

    // --- the width checks agree with the columns that exist ---------------------
    //
    // A length check that is wider than its column is not a check at all: MySQL
    // cuts the value under sql_mode '' and reports nothing, which on a key
    // column collapses two distinct ids into one row.

    $ddl = NoHoldPaySchema::createStatements();
    $widthOf = function ($table, $column) use ($ddl) {
        if (!isset($ddl[$table])) {
            return -1;
        }
        if (preg_match('/`' . $column . '`\s+(?:VAR)?CHAR\(([0-9]+)\)/', $ddl[$table], $m) === 1) {
            return (int) $m[1];
        }

        return -1;
    };

    $widths = array(
        array('order_id', NoHoldPayStore::LEN_ORDER_ID, 'payment', 'order_id'),
        array('payment_id', NoHoldPayStore::LEN_PAYMENT_ID, 'payment', 'payment_id'),
        array('order_reference', NoHoldPayStore::LEN_ORDER_REFERENCE, 'payment', 'order_reference'),
        array('quoted_currency', NoHoldPayStore::LEN_CURRENCY, 'payment', 'quoted_currency'),
        array('key_mode', NoHoldPayStore::LEN_KEY_MODE, 'payment', 'key_mode'),
        array('checkout_url', NoHoldPayStore::LEN_CHECKOUT_URL, 'payment', 'checkout_url'),
        array('status', NoHoldPayStore::LEN_STATUS, 'payment', 'status'),
        array('last_failure', NoHoldPayStore::LEN_FAILURE, 'payment', 'last_failure'),
        array('transaction_id', NoHoldPayStore::LEN_TRANSACTION_ID, 'credit', 'transaction_id'),
        array('delivery_id', NoHoldPayStore::LEN_DELIVERY_ID, 'delivery', 'delivery_id'),
        array('event', NoHoldPayStore::LEN_EVENT, 'delivery', 'event'),
        array('verdict', NoHoldPayStore::LEN_VERDICT, 'delivery', 'verdict'),
        array('group id', NoHoldPayStore::LEN_GROUP_ID, 'group', 'id_group'),
        array('group name', NoHoldPayStore::LEN_GROUP_NAME, 'group', 'name'),
        array('group description', NoHoldPayStore::LEN_GROUP_DESCRIPTION, 'group', 'description'),
        array('group logo url', NoHoldPayStore::LEN_GROUP_LOGO_URL, 'group', 'logo_url'),
        array('group default token', NoHoldPayStore::LEN_GROUP_DEFAULT_TOKEN, 'group', 'default_token'),
        array('group token list', NoHoldPayStore::LEN_GROUP_TOKENS_CSV, 'group', 'tokens_csv'),
    );

    foreach ($widths as $case) {
        list($what, $checked, $table, $column) = $case;
        $t->eq('the ' . $what . ' check matches the installed column', $checked, $widthOf($table, $column));
    }

    // The credit key is the pair. The 767-byte index prefix the older InnoDB
    // row formats enforce applies PER COLUMN, so it is the transaction id on
    // its own that has to fit, not the pair. 191 would have been legal too;
    // 185 is chosen for headroom over the 40-character id the platform issues.
    $t->true(
        'the transaction id column fits a 767-byte index prefix on its own',
        (NoHoldPayStore::LEN_TRANSACTION_ID * 4) <= 767
    );
    $t->true(
        'the delivery id at 191 would have fit that same per-column prefix',
        (NoHoldPayStore::LEN_DELIVERY_ID * 4) <= 767
    );
    $t->true(
        'the credit key is the narrower of the two indexed string widths',
        NoHoldPayStore::LEN_TRANSACTION_ID < NoHoldPayStore::LEN_DELIVERY_ID
    );

    // Because the credit key is the narrower rule, the MINT has to enforce it
    // and not merely the payment column's own width. An id accepted at the mint
    // but refused by the key mints a payment the buyer can pay and the credit
    // path can never key on, and that refusal lands after the money has moved.
    // Two instances, and the length one is the less interesting of the two.
    $unkeyable = array(
        array('an id longer than the credit key allows', str_repeat('a', NoHoldPayStore::LEN_TRANSACTION_ID)),
        array('an id carrying a control byte', "6f1d0f6a-6b0e-4a4a-9f2a\x013c2b1d0e9f88"),
        array('an id carrying a double space', '6f1d0f6a-6b0e  4a4a-9f2a-3c2b1d0e9f88'),
    );
    foreach ($unkeyable as $case) {
        list($what, $badId) = $case;
        $t->null(
            'the credit key refuses ' . $what,
            NoHoldPaySettle::transactionId($badId)
        );
        $t->null(
            'so the mint refuses it too rather than issuing a checkout: ' . $what,
            NoHoldPayCheckout::readPayment(array(
                'id' => $badId,
                'checkout_url' => 'https://pay.example.com/c/1',
            ))
        );
    }

    // And the id the platform actually issues is accepted by both, so the
    // tightening did not close the ordinary path.
    $realShape = '6f1d0f6a-6b0e-4a4a-9f2a-3c2b1d0e9f88';
    $t->true('a platform uuid is keyable', NoHoldPaySettle::transactionId($realShape) !== null);
    $minted = NoHoldPayCheckout::readPayment(array(
        'id' => $realShape,
        'checkout_url' => 'https://pay.example.com/c/1',
    ));
    $t->eq('and the mint still accepts it', is_array($minted) ? $minted['id'] : null, $realShape);

    // --- no caller value is ever concatenated into a statement -------------------

    $hostile = "x' OR '1'='1";
    $hostileCalls = array(
        array('a payment id lookup', function ($s) use ($hostile) {
            $s->findByPaymentId($hostile);
        }),
        array('a delivery dedup read', function ($s) use ($hostile) {
            $s->eventSeen($hostile);
        }),
        array('a credit ledger read', function ($s) use ($hostile) {
            $s->creditAlreadyRecorded($hostile, 5);
        }),
        array('a group lookup', function ($s) use ($hostile) {
            $s->findGroup(1, $hostile);
        }),
        array('an intent insert', function ($s) use ($hostile, $intent) {
            $intent['order_id'] = $hostile;
            $s->insertIntent($intent);
        }),
        array('an intent update', function ($s) use ($hostile) {
            $s->updateIntent(7, $hostile, null, null, null);
        }),
        array('a status write', function ($s) use ($hostile) {
            $s->markStatus(7, $hostile);
        }),
        array('a failure record', function ($s) use ($hostile) {
            $s->recordFailure(7, $hostile);
        }),
        array('a delivery record', function ($s) use ($hostile) {
            $s->recordEvent($hostile, $hostile, $hostile, null, $hostile);
        }),
        array('a credit ledger insert', function ($s) use ($hostile) {
            $s->insertCreditLedgerRow($hostile, 5, '1.00');
        }),
        array('a state write', function ($s) use ($hostile) {
            $s->putState(1, array('last_failure' => $hostile));
        }),
        array('a group save', function ($s) use ($hostile, $group) {
            $group['name'] = $hostile;
            $s->saveGroup(1, $group);
        }),
        array('a group delete', function ($s) use ($hostile) {
            $s->deleteGroup(1, $hostile);
        }),
    );

    foreach ($hostileCalls as $case) {
        list($what, $call) = $case;
        $db = $fresh();
        $s = $store($db);
        $call($s);
        $sql = $db->last();
        $t->true($what . ' escapes the value', strpos($sql, "x\\' OR \\'1\\'=\\'1") !== false);
        $t->true($what . ' never carries the raw value', strpos($sql, "x' OR '1'='1") === false);
        $t->true($what . ' passed the value through the handle', in_array($hostile, $db->escaped, true));
    }

    // Every placeholder is consumed. A leftover one would reach MySQL as a
    // literal and either error or, worse, compare against the wrong thing.
    $db = $fresh();
    $s = $store($db);
    foreach ($calls as $name => $call) {
        $db->rowQueue = array();
        $call($s);
    }
    $leftovers = array();
    foreach ($db->queries as $sql) {
        if (preg_match('/:[a-z_]/', $sql) === 1) {
            $leftovers[] = $sql;
        }
    }
    $t->eq('no statement leaves a placeholder unbound', $leftovers, array());

    // --- the two data-subject answers ----------------------------------------
    //
    // The export and the erasure both start from one query, and the property
    // that matters is not the SELECT list: it is that ownership comes from the
    // core cart table rather than from a column of ours that could have been
    // written once and then diverged.

    $db = $fresh();
    $db->allQueue = array(
        array(
            array('id_nhp_payment' => '7', 'id_cart' => '42', 'id_customer' => '12', 'payment_id' => 'pay_1'),
            array('id_nhp_payment' => '9', 'id_cart' => '43', 'id_customer' => '12', 'payment_id' => 'pay_2'),
        ),
        array(
            array('id_nhp_payment' => '7', 'id_order' => '5'),
            array('id_nhp_payment' => '7', 'id_order' => '6'),
        ),
    );
    $s = $store($db);
    $owned = $s->paymentsForCustomer(12);

    $t->eq('both of the customer rows come back', count($owned), 2);
    $t->eq('a cart that became two orders reports both', $owned[0]['orders'], array(5, 6));
    $t->eq('a payment with no order keeps the key with an empty list', $owned[1]['orders'], array());
    $t->eq('the row carries the customer it was proved against', $owned[0]['id_customer'], '12');

    $customerSql = $db->queries[0];
    $t->true(
        'ownership is proved by joining the core cart table',
        strpos($customerSql, '`ps_cart`') !== false
            && strpos($customerSql, 'c.id_cart = p.id_cart') !== false
    );
    $t->true(
        'the customer is matched on the cart, never on a column of ours',
        strpos($customerSql, 'WHERE c.id_customer = 12') !== false
    );
    $t->true(
        'the pool is not scoped to a shop, so a sibling shop is erased too',
        strpos($customerSql, 'id_shop') === false
    );
    $t->true(
        'the whole set is answered, never a page of it',
        stripos($customerSql, 'LIMIT') === false
    );
    $t->true(
        'the order links are read in one statement for the whole set',
        strpos($db->queries[1], 'IN (7,9)') !== false
    );

    // A row the driver hands back without a usable key cannot be addressed, and
    // the id() guard is what refuses it rather than reading it as row zero.
    $db = $fresh();
    $db->allQueue = array(array(array('id_nhp_payment' => '0', 'payment_id' => 'pay_1')));
    $s = $store($db);
    $t->eq(
        'a row with an unusable key is a store failure, never row zero',
        $kindOf(function () use ($s) {
            $s->paymentsForCustomer(12);
        }),
        'input'
    );

    // Erasure. The columns it touches are the erasure decision, which lives in
    // the GDPR class, and this pins the statement to that decision so the two
    // cannot drift apart.
    $db = $fresh();
    $s = $store($db);
    $s->anonymisePayment(7, '2026-08-18 09:00:00');
    $erase = $db->last();

    $t->true(
        'erasure clears exactly the column the erasure decision names',
        strpos($erase, NoHoldPayGdpr::CLEARED_COLUMN . ' = NULL') !== false
    );
    $t->true(
        'erasure stamps the column the erasure decision names',
        strpos($erase, NoHoldPayGdpr::STAMP_COLUMN . ' = COALESCE(') !== false
    );
    $t->true(
        'a second erasure keeps the date of the first',
        strpos($erase, 'COALESCE(anonymised_at,') !== false
    );
    $t->true('erasure is an update, never a delete', strpos($erase, 'DELETE') === false);
    // The two columns that answer "which order does this payment belong to".
    // Losing either mid-payment is the failure the whole anonymise-never-delete
    // rule exists to prevent.
    $t->true('erasure leaves the payment id alone', strpos($erase, 'payment_id =') === false);
    $t->true('erasure leaves the cart alone', strpos($erase, 'id_cart =') === false);
    $t->eq(
        'an unstorable erasure stamp is refused rather than written as a zero date',
        $kindOf(function () use ($s) {
            $s->anonymisePayment(7, 'yesterday');
        }),
        'input'
    );

    // The core-table namespace is a fixed list, for the same reason the module's
    // own one is: a table name cannot be quoted the way a value can.
    $t->eq('the core table list is one entry', NoHoldPayStore::coreTables(), array('cart'));
    $t->eq('a core table resolves through the prefix', NoHoldPayStore::coreTableFor('cart'), '`ps_cart`');
    $t->eq(
        'a core table nobody declared is refused',
        $kindOf(function () {
            NoHoldPayStore::coreTableFor('customer');
        }),
        'input'
    );
    $t->eq(
        'a core table named by something that is not a string is refused',
        $kindOf(function () {
            NoHoldPayStore::coreTableFor(null);
        }),
        'input'
    );

    // --- the source itself -------------------------------------------------------

    $source = file_get_contents(dirname(dirname(__DIR__)) . '/noholdpay/lib/Store.php');
    $t->true('the store source is readable', is_string($source) && $source !== '');

    // Scanned with the comments removed. The comments in that file quote the
    // exact core calls they warn against, so a scan over the raw text would
    // report the warning as the offence.
    $code = '';
    foreach (token_get_all($source) as $token) {
        if (is_array($token)) {
            if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                continue;
            }
            $code .= $token[1];
            continue;
        }
        $code .= $token;
    }
    $t->true('the store source tokenised', strlen($code) > 0 && strlen($code) < strlen($source));

    // Every quoted literal that carries SQL must be a constant. A '$' inside one
    // is a value interpolated into a statement, which is the defect this whole
    // layer exists to prevent.
    $interpolated = array();
    if (preg_match_all("/'([^'\\\\]*)'/", $code, $matches) > 0) {
        foreach ($matches[1] as $literal) {
            if (preg_match('/(SELECT |INSERT INTO|UPDATE |DELETE FROM|WHERE |VALUES )/', $literal) !== 1) {
                continue;
            }
            if (strpos($literal, '$') !== false) {
                $interpolated[] = $literal;
            }
        }
    }
    $t->eq('no statement literal interpolates a variable', $interpolated, array());

    // pSQL's second argument decides whether the value survives. With the
    // default, false, PrestaShop runs strip_tags() over it and a group named
    // "Fast <30 min" comes back severed - measured on a live shop, where a
    // 253-byte payload stored 25 bytes.
    $t->true(
        'values are escaped with html_ok true',
        strpos($code, 'pSQL((string) $value, true)') !== false
    );
    $t->true('the store never strips tags', strpos($code, 'strip_tags') === false);

    // Reads that matter must opt out of the query cache explicitly. A GET_LOCK
    // result or an applied_at re-read served from cache is a stale answer on the
    // one question that decides whether money moves.
    $t->true(
        'the row read opts out of the query cache',
        strpos($code, 'getRow($sql, false)') !== false
    );
    $t->true(
        'the set read opts out of the query cache',
        strpos($code, 'executeS($sql, true, false)') !== false
    );

    // The master connection is not a preference. A slave is a different MySQL
    // session, and the settle lock does not exist on it.
    $t->true(
        'every statement goes to the master connection',
        substr_count($code, 'Db::getInstance(true)') === 6
            && strpos($code, 'Db::getInstance()') === false
    );

    // Core's own insert and update helpers escape the column keys and
    // interpolate the values raw, so using them would hide the statement without
    // removing the obligation.
    $t->true('core insert and update helpers are unused', strpos($code, '->insert(') === false);

    // Db::getRow() appends ' LIMIT 1' unconditionally - literally
    // rtrim($sql, ...) . ' LIMIT 1', identical on 8.0.5, 8.2.7 and 9.1.4 - so a
    // statement that carries its own arrives as "... LIMIT 1 LIMIT 1" and is a
    // syntax error. That is invisible to every case above, because they run
    // against an in-memory handle that does no such thing, and it was found by
    // running the module on a real shop. The reads that would break are the
    // webhook's ownership oracle and the duplicate-credit guard.
    //
    // Checked against the statements that REACHED the single-row read, and not
    // by scanning this file for the word. Db::executeS() appends nothing, so a
    // set read is allowed to bound itself and one of them has to - the
    // maintenance pool would otherwise read a shop's whole history of abandoned
    // checkouts into memory inside a webhook. A text scan cannot tell the two
    // reads apart, so it could only either forbid that bound or, once it was
    // relaxed, stop guarding the reads that actually break.
    //
    // This sees every read the class makes: the table above drives every public
    // method, and the coverage assertion earlier refuses a method that is not in
    // it. The statement is recorded before the handle raises, so the throwing
    // pass contributes its statements too.
    $t->true('the single-row reads were actually captured', count($singleRowReads) > 0);
    $t->eq(
        'no statement handed to the single-row read carries a LIMIT of its own',
        array_values(array_filter($singleRowReads, function ($sql) {
            return stripos($sql, 'LIMIT') !== false;
        })),
        array()
    );
};
