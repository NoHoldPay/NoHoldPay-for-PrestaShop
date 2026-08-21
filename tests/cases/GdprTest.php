<?php
/**
 * The export answer, the erasure plan and the processing statement.
 *
 * The two assertions that matter most here are negative ones: that another
 * customer's payment never reaches an export, and that no shape of input row
 * puts a credential into either answer. Both are properties of the allowlist
 * rather than of any single branch, so they are asserted against rows that
 * deliberately carry the things that must not come out.
 */

return function ($t) {
    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    // A complete payment row as the database returns it: every column a string,
    // because that is what a driver hands back whatever the column type says.
    $row = function (array $over) {
        return array_merge(
            array(
                'id_nhp_payment' => '7',
                'id_shop' => '1',
                'id_cart' => '42',
                'id_customer' => '12',
                'order_id' => '1-42',
                'payment_id' => 'nhp_11111111-2222-3333-4444-555555555555',
                'order_reference' => 'ABCDEFGHI',
                'quoted_amount' => '49.990000',
                'quoted_currency' => 'EUR',
                'quoted_id_currency' => '2',
                'key_mode' => 'live',
                'id_group' => 'stablecoins',
                'checkout_url' => 'https://pay.example.test/nhp_1111',
                'status' => 'confirmed',
                'mint_attempts' => '1',
                'expires_at' => '2026-08-18 10:00:00',
                'expired_at' => null,
                'applied_at' => '2026-08-18 09:31:00',
                'last_failure' => null,
                'last_failure_at' => null,
                'anonymised_at' => null,
                'date_add' => '2026-08-18 09:00:00',
                'date_upd' => '2026-08-18 09:31:00',
                'id_order' => '55',
            ),
            $over
        );
    };

    $customer = array('id' => 12, 'email' => 'buyer@example.test');

    $decode = function ($json) {
        $out = json_decode($json, true);

        return is_array($out) ? $out : array();
    };

    // Every credential shape the module handles, fed in where it must not be
    // echoed. The first four are stored values, the last two are wire shapes.
    $credentials = array(
        'api_key' => 'pk_live_abcdefghijklmnopqrstuvwxyz012345',
        'test_key' => 'pk_test_abcdefghijklmnopqrstuvwxyz012345',
        'webhook_secret' => 'whsec_0123456789abcdef0123456789abcdef',
        'url_token' => '0123456789abcdef0123456789abcdef',
        'signature' => 't=1755500000,v1=' . str_repeat('a', 64),
        'authorization' => 'Bearer pk_live_abcdefghijklmnopqrstuvwxyz012345',
    );

    // ------------------------------------------------------------------
    // The envelope
    // ------------------------------------------------------------------

    $json = NoHoldPayGdpr::exportFor($customer, array($row(array())));
    $t->true('the export is a string', is_string($json));
    $t->true('the export is not empty', $json !== '');

    $out = $decode($json);
    $t->true('the export decodes as JSON', $out !== array());
    $t->eq('the export names the module', isset($out['module']) ? $out['module'] : null, 'noholdpay');
    $t->eq('the export names the customer', isset($out['customer']['id']) ? $out['customer']['id'] : null, 12);
    $t->eq(
        'the export echoes the customer address',
        isset($out['customer']['email']) ? $out['customer']['email'] : null,
        'buyer@example.test'
    );
    $t->eq('the export counts its records', isset($out['payment_count']) ? $out['payment_count'] : null, 1);
    $t->eq(
        'the export carries the processing statement',
        isset($out['processing_notice']) ? $out['processing_notice'] : null,
        NoHoldPayGdpr::consentText()
    );

    // The customer array the GDPR module supplies can be a whole customer
    // record. Nothing but the id and the address may survive it.
    $fat = NoHoldPayGdpr::exportFor(
        array_merge($customer, array(
            'passwd' => '$2y$10$abcdefghijklmnopqrstuv',
            'secure_key' => 'd41d8cd98f00b204e9800998ecf8427e',
            'note' => 'internal customer note',
        )),
        array()
    );
    $t->false('a customer password never reaches the export', strpos($fat, '$2y$10$') !== false);
    $t->false('a customer secure key never reaches the export', strpos($fat, 'd41d8cd98f00b204e9800998ecf8427e') !== false);
    $t->false('an internal customer note never reaches the export', strpos($fat, 'internal customer note') !== false);

    // ------------------------------------------------------------------
    // One record: what is in it, and what is not
    // ------------------------------------------------------------------

    $payload = NoHoldPayGdpr::exportPayload($customer, array($row(array())));
    $record = $payload['payments'][0];

    $t->eq('the record carries the payment id', $record['payment_id'], 'nhp_11111111-2222-3333-4444-555555555555');
    $t->eq('the record carries the transmitted order reference', $record['order_id'], '1-42');
    $t->eq('the record carries the shop order reference', $record['order_reference'], 'ABCDEFGHI');
    $t->eq('the record carries the cart', $record['id_cart'], 42);
    $t->eq('the record carries the order set', $record['id_order'], array(55));
    $t->eq('the record carries the chosen coin group', $record['coin_group'], 'stablecoins');
    $t->eq('the record carries the status', $record['status'], 'confirmed');
    $t->eq('the record normalises the fiat quote', $record['quoted_amount'], '49.99');
    $t->eq('the record carries the quote currency', $record['quoted_currency'], 'EUR');
    $t->eq('the record carries the credit time', $record['credited_at'], '2026-08-18 09:31:00');
    $t->eq('the record carries the creation time', $record['created_at'], '2026-08-18 09:00:00');
    $t->null('an absent column reads as null and not as an empty string', $record['expired_at']);

    $t->false('the surrogate key is omitted', array_key_exists('id_nhp_payment', $record));
    $t->false('the shop id is omitted', array_key_exists('id_shop', $record));
    $t->false('the internal currency id is omitted', array_key_exists('quoted_id_currency', $record));
    $t->false('the credential mode is omitted', array_key_exists('key_mode', $record));
    $t->false('the hosted checkout link is omitted', array_key_exists('checkout_url', $record));
    $t->false('the retry counter is omitted', array_key_exists('mint_attempts', $record));
    $t->false('the internal failure class is omitted', array_key_exists('last_failure', $record));
    $t->false('the owning customer is not repeated on the record', array_key_exists('id_customer', $record));

    // ------------------------------------------------------------------
    // Ownership. The one assertion nothing else can substitute for.
    // ------------------------------------------------------------------

    $mixed = array(
        $row(array('id_customer' => '12', 'payment_id' => 'nhp_mine_one')),
        $row(array('id_customer' => '13', 'payment_id' => 'nhp_theirs')),
        $row(array('id_customer' => '12', 'payment_id' => 'nhp_mine_two', 'id_nhp_payment' => '8')),
        $row(array('id_customer' => '999', 'payment_id' => 'nhp_someone_else')),
    );

    $mixedJson = NoHoldPayGdpr::exportFor($customer, $mixed);
    $mixedOut = $decode($mixedJson);

    $t->eq('only the requested customer rows are exported', $mixedOut['payment_count'], 2);
    $t->eq('the first exported record is theirs', $mixedOut['payments'][0]['payment_id'], 'nhp_mine_one');
    $t->eq('the second exported record is theirs', $mixedOut['payments'][1]['payment_id'], 'nhp_mine_two');
    $t->false('another customer payment id never appears', strpos($mixedJson, 'nhp_theirs') !== false);
    $t->false('a third customer payment id never appears', strpos($mixedJson, 'nhp_someone_else') !== false);

    // A row that does not say who it belongs to is dropped, not adopted.
    $unowned = NoHoldPayGdpr::exportPayload($customer, array($row(array('id_customer' => null))));
    $t->eq('a row with no owner is dropped', $unowned['payment_count'], 0);

    $blankOwner = NoHoldPayGdpr::exportPayload($customer, array($row(array('id_customer' => ''))));
    $t->eq('a row with an empty owner is dropped', $blankOwner['payment_count'], 0);

    // "12abc" casts to 12 in PHP. That cast is the whole risk.
    $trailing = NoHoldPayGdpr::exportPayload($customer, array($row(array('id_customer' => '12abc'))));
    $t->eq('an owner id with a trailing suffix is dropped', $trailing['payment_count'], 0);

    // PCRE's dollar also matches before a final newline.
    $newline = NoHoldPayGdpr::exportPayload($customer, array($row(array('id_customer' => "12\n"))));
    $t->eq('an owner id with a trailing newline is dropped', $newline['payment_count'], 0);

    $spaced = NoHoldPayGdpr::exportPayload($customer, array($row(array('id_customer' => ' 12'))));
    $t->eq('an owner id with a leading space is dropped', $spaced['payment_count'], 0);

    $floatOwner = NoHoldPayGdpr::exportPayload($customer, array($row(array('id_customer' => 12.0))));
    $t->eq('a float owner id is dropped', $floatOwner['payment_count'], 0);

    $boolOwner = NoHoldPayGdpr::exportPayload($customer, array($row(array('id_customer' => true))));
    $t->eq('a boolean owner id is dropped', $boolOwner['payment_count'], 0);

    // An unusable requester proves nothing about anybody, so nothing comes out.
    $noId = NoHoldPayGdpr::exportPayload(array('email' => 'buyer@example.test'), $mixed);
    $t->eq('a customer with no id exports no rows', $noId['payment_count'], 0);
    $t->null('a customer with no id is reported as null', $noId['customer']['id']);

    $zeroId = NoHoldPayGdpr::exportPayload(array('id' => 0), $mixed);
    $t->eq('a zero customer id exports no rows', $zeroId['payment_count'], 0);

    $negativeId = NoHoldPayGdpr::exportPayload(array('id' => -12), $mixed);
    $t->eq('a negative customer id exports no rows', $negativeId['payment_count'], 0);

    $altKey = NoHoldPayGdpr::exportPayload(array('id_customer' => 12), $mixed);
    $t->eq('the id_customer spelling of the requester is accepted', $altKey['payment_count'], 2);

    // ------------------------------------------------------------------
    // Credentials, fed in on purpose
    // ------------------------------------------------------------------

    $poisoned = $row($credentials);
    $poisonedJson = NoHoldPayGdpr::exportFor($customer, array($poisoned));

    $t->false('a live api key never reaches the export', strpos($poisonedJson, 'pk_live_') !== false);
    $t->false('a test api key never reaches the export', strpos($poisonedJson, 'pk_test_') !== false);
    $t->false('a webhook secret never reaches the export', strpos($poisonedJson, 'whsec_') !== false);
    $t->false('a page token never reaches the export', strpos($poisonedJson, $credentials['url_token']) !== false);
    $t->false('a signature never reaches the export', strpos($poisonedJson, 'v1=') !== false);
    $t->false('an authorization header never reaches the export', strpos($poisonedJson, 'Bearer') !== false);
    $t->eq('the poisoned row still exports its own fields', $decode($poisonedJson)['payment_count'], 1);

    $poisonedPlan = NoHoldPayGdpr::anonymiseFor($customer, array($poisoned), '2026-08-18 12:00:00');
    $planJson = json_encode($poisonedPlan);
    $t->false('a live api key never reaches the erasure plan', strpos($planJson, 'pk_live_') !== false);
    $t->false('a test api key never reaches the erasure plan', strpos($planJson, 'pk_test_') !== false);
    $t->false('a webhook secret never reaches the erasure plan', strpos($planJson, 'whsec_') !== false);
    $t->false('a page token never reaches the erasure plan', strpos($planJson, $credentials['url_token']) !== false);
    $t->false('a signature never reaches the erasure plan', strpos($planJson, 'v1=') !== false);
    $t->false('an authorization header never reaches the erasure plan', strpos($planJson, 'Bearer') !== false);

    // The checkout url is API supplied and appears in neither answer.
    $t->false('the checkout url never reaches the export', strpos($poisonedJson, 'pay.example.test') !== false);
    $t->false('the checkout url never reaches the erasure plan', strpos($planJson, 'pay.example.test') !== false);

    // ------------------------------------------------------------------
    // The erasure plan
    // ------------------------------------------------------------------

    $plan = NoHoldPayGdpr::anonymiseFor($customer, array($row(array())), '2026-08-18 12:00:00');

    $t->eq('the plan names the customer', $plan['customer_id'], 12);
    $t->eq('the plan carries the supplied stamp', $plan['anonymised_at'], '2026-08-18 12:00:00');
    $t->eq('the plan updates one row', $plan['update_count'], 1);
    $t->eq('the plan deletes nothing', $plan['deletes'], array());
    $t->eq('the plan skips nothing', $plan['skipped'], 0);

    $update = $plan['updates'][0];
    $t->eq('the plan addresses the row by its primary key', $update['id_nhp_payment'], 7);
    $t->eq(
        'the plan keeps the payment id as an accounting record',
        $update['payment_id'],
        'nhp_11111111-2222-3333-4444-555555555555'
    );
    $t->eq('the plan keeps the order set as an accounting record', $update['id_order'], array(55));
    $t->true('the plan clears the checkout url', array_key_exists('checkout_url', $update['set']));
    $t->null('the checkout url is cleared to null and not to a placeholder', $update['set']['checkout_url']);
    $t->eq('the plan stamps the erasure time', $update['set']['anonymised_at'], '2026-08-18 12:00:00');
    $t->eq('the plan changes exactly two columns', count($update['set']), 2);

    // The accounting columns are never nominated for change. Named one by one,
    // because a plan that quietly grew a key is the failure this guards.
    $mustSurvive = array(
        'payment_id',
        'order_id',
        'order_reference',
        'id_cart',
        'id_shop',
        'quoted_amount',
        'quoted_currency',
        'status',
        'applied_at',
        'date_add',
    );
    foreach ($mustSurvive as $column) {
        $t->false(
            'the plan never touches ' . $column,
            array_key_exists($column, $update['set'])
        );
    }

    // A row already anonymised keeps its original stamp.
    $done = $row(array('anonymised_at' => '2026-01-01 00:00:00', 'checkout_url' => null));
    $donePlan = NoHoldPayGdpr::anonymiseFor($customer, array($done), '2026-08-18 12:00:00');
    $t->eq('an already anonymised row is not updated again', $donePlan['update_count'], 0);
    $t->eq('an already anonymised row is counted', $donePlan['already_anonymised'], 1);

    // A stamped row that somehow still holds a url is repaired, and the
    // original stamp is left alone.
    $partial = $row(array('anonymised_at' => '2026-01-01 00:00:00'));
    $partialPlan = NoHoldPayGdpr::anonymiseFor($customer, array($partial), '2026-08-18 12:00:00');
    $t->eq('a stamped row still holding a url is repaired', $partialPlan['update_count'], 1);
    $t->eq(
        'the repair clears only the url',
        array_keys($partialPlan['updates'][0]['set']),
        array('checkout_url')
    );
    $t->eq('the repair does not move the original stamp', $partialPlan['already_anonymised'], 0);

    // Another customer's rows are never in the plan.
    $mixedPlan = NoHoldPayGdpr::anonymiseFor($customer, $mixed, '2026-08-18 12:00:00');
    $t->eq('the plan covers only the requested customer rows', $mixedPlan['update_count'], 2);
    $t->eq('the plan counts the rows it refused', $mixedPlan['skipped'], 2);

    // A row with no addressable primary key cannot be planned for.
    $keyless = NoHoldPayGdpr::anonymiseFor($customer, array($row(array('id_nhp_payment' => null))), '2026-08-18 12:00:00');
    $t->eq('a row with no primary key is not planned for', $keyless['update_count'], 0);
    $t->eq('a row with no primary key is counted as skipped', $keyless['skipped'], 1);

    // An unusable requester erases nothing at all. Fail closed both ways.
    $noIdPlan = NoHoldPayGdpr::anonymiseFor(array('email' => 'buyer@example.test'), $mixed, '2026-08-18 12:00:00');
    $t->eq('a customer with no id erases nothing', $noIdPlan['update_count'], 0);
    $t->eq('a customer with no id skips every row', $noIdPlan['skipped'], 4);
    $t->null('a customer with no id is reported as null in the plan', $noIdPlan['customer_id']);

    // The stamp fallback. A malformed stamp must never reach a DATETIME column.
    $badStamps = array(
        'yesterday',
        '2026-08-18',
        '2026-08-18T12:00:00',
        '2026-08-18 12:00:00 ',
        "2026-08-18 12:00:00\n",
        '',
    );
    foreach ($badStamps as $bad) {
        $stampPlan = NoHoldPayGdpr::anonymiseFor($customer, array($row(array())), $bad);
        $t->eq(
            'a malformed stamp falls back to the clock: ' . str_replace("\n", '\n', $bad === '' ? '(empty)' : $bad),
            preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $stampPlan['anonymised_at']),
            1
        );
    }

    $defaulted = NoHoldPayGdpr::anonymiseFor($customer, array($row(array())));
    $t->eq(
        'an omitted stamp falls back to the clock',
        preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $defaulted['anonymised_at']),
        1
    );

    // And it falls back to the LOCAL clock, the one every other DATETIME this
    // module writes is stamped with. The store stamps date_add and date_upd
    // with date(), and the retention cutoff compares against those columns, so
    // a UTC stamp here would put anonymised_at hours away from the created_at
    // and updated_at rendered beside it in the same export. Driven under a
    // fixed non-UTC zone because the two clocks are indistinguishable on a
    // server running UTC, which is what let the divergence sit unnoticed.
    $zoneBefore = date_default_timezone_get();
    date_default_timezone_set('Europe/Paris');
    $local = NoHoldPayGdpr::anonymiseFor($customer, array($row(array())));
    $t->eq(
        'the erasure stamp is on the local clock, not UTC',
        substr($local['anonymised_at'], 0, 13),
        substr(date('Y-m-d H:i:s'), 0, 13)
    );
    $t->false(
        'a shop off UTC does not get a stamp two hours from its own row timestamps',
        substr($local['anonymised_at'], 0, 13) === substr(gmdate('Y-m-d H:i:s'), 0, 13)
    );
    date_default_timezone_set($zoneBefore);

    // ------------------------------------------------------------------
    // Empty and absent
    // ------------------------------------------------------------------

    $emptyOut = $decode(NoHoldPayGdpr::exportFor($customer, array()));
    $t->eq('an empty row set exports no records', $emptyOut['payment_count'], 0);
    $t->eq('an empty row set still exports a list', $emptyOut['payments'], array());
    $t->eq(
        'an empty row set still carries the processing statement',
        $emptyOut['processing_notice'],
        NoHoldPayGdpr::consentText()
    );

    $emptyPlan = NoHoldPayGdpr::anonymiseFor($customer, array(), '2026-08-18 12:00:00');
    $t->eq('an empty row set plans no updates', $emptyPlan['update_count'], 0);
    $t->eq('an empty row set plans no deletes', $emptyPlan['deletes'], array());
    $t->eq('an empty row set skips nothing', $emptyPlan['skipped'], 0);

    // A customer the module has never seen. Same shape, zero records.
    $stranger = NoHoldPayGdpr::exportPayload(array('id' => 4242, 'email' => 'nobody@example.test'), $mixed);
    $t->eq('a customer with no rows exports none of anyone elses', $stranger['payment_count'], 0);
    $t->eq('a customer with no rows is still named', $stranger['customer']['id'], 4242);
    $strangerPlan = NoHoldPayGdpr::anonymiseFor(array('id' => 4242), $mixed, '2026-08-18 12:00:00');
    $t->eq('a customer with no rows erases nothing', $strangerPlan['update_count'], 0);

    // ------------------------------------------------------------------
    // Malformed rows do not throw
    // ------------------------------------------------------------------

    $garbage = array(
        null,
        'a string row',
        42,
        1.5,
        true,
        false,
        array(),
        array('id_customer' => 12),
        array('id_customer' => 12, 'payment_id' => array('nested')),
        array('id_customer' => 12, 'quoted_amount' => 'not a number'),
        array('id_customer' => 12, 'id_order' => array('not', 'ints')),
        array('id_customer' => 12, 'orders' => 'not a list'),
        array('id_customer' => array(12)),
    );

    $garbageJson = NoHoldPayGdpr::exportFor($customer, $garbage);
    $t->true('a malformed row set still exports a string', is_string($garbageJson));
    $t->true('a malformed row set still decodes', $decode($garbageJson) !== array());

    $garbagePlan = NoHoldPayGdpr::anonymiseFor($customer, $garbage, '2026-08-18 12:00:00');
    $t->true('a malformed row set still plans', is_array($garbagePlan['updates']));
    $t->eq('no malformed row is addressable, so none is planned for', $garbagePlan['update_count'], 0);
    $t->eq('every malformed row is counted as skipped', $garbagePlan['skipped'], count($garbage));

    // A row carrying the owner but nothing else exports a full-shaped record of
    // nulls rather than a ragged one.
    $bare = NoHoldPayGdpr::exportPayload($customer, array(array('id_customer' => 12)));
    $t->eq('a bare row still exports one record', $bare['payment_count'], 1);
    $t->eq('a bare record still has the fixed key set', count($bare['payments'][0]), 15);
    $t->null('a bare record reports no payment id', $bare['payments'][0]['payment_id']);
    $t->eq('a bare record reports an empty order set', $bare['payments'][0]['id_order'], array());
    $t->null('a bare record reports no quote', $bare['payments'][0]['quoted_amount']);

    // A nested value where a scalar belongs is read as absent, not cast.
    $nested = NoHoldPayGdpr::exportPayload(
        $customer,
        array(array('id_customer' => 12, 'status' => array('confirmed'), 'quoted_amount' => array('49.99')))
    );
    $t->null('a nested status is read as absent', $nested['payments'][0]['status']);
    $t->null('a nested amount is read as absent', $nested['payments'][0]['quoted_amount']);

    // An unparseable figure is omitted rather than shown raw.
    $badAmount = NoHoldPayGdpr::exportPayload($customer, array($row(array('quoted_amount' => 'forty nine'))));
    $t->null('an unparseable quote is omitted', $badAmount['payments'][0]['quoted_amount']);

    $negativeAmount = NoHoldPayGdpr::exportPayload($customer, array($row(array('quoted_amount' => '-49.99'))));
    $t->null('a negative quote is omitted', $negativeAmount['payments'][0]['quoted_amount']);

    // ------------------------------------------------------------------
    // The order set
    // ------------------------------------------------------------------

    $multi = NoHoldPayGdpr::exportPayload(
        $customer,
        array($row(array('orders' => array('57', 55, '56', 55), 'id_order' => '55')))
    );
    $t->eq(
        'a multi order cart reports every order once and in order',
        $multi['payments'][0]['id_order'],
        array(55, 56, 57)
    );

    $multiJson = NoHoldPayGdpr::exportFor(
        $customer,
        array($row(array('orders' => array('57', '55', '56'), 'id_order' => null)))
    );
    $t->true(
        'the order set serialises as a JSON array and not as an object',
        strpos($multiJson, '"id_order":[55,56,57]') !== false
    );

    $dirtyOrders = NoHoldPayGdpr::exportPayload(
        $customer,
        array($row(array('orders' => array('55', 'x', 0, -3, null, array(9)), 'id_order' => null)))
    );
    $t->eq('unusable order ids are dropped from the set', $dirtyOrders['payments'][0]['id_order'], array(55));

    // ------------------------------------------------------------------
    // Encoding safety
    // ------------------------------------------------------------------

    // A column truncated mid character by a server running with sql_mode ''.
    $broken = NoHoldPayGdpr::exportFor(
        $customer,
        array($row(array('order_reference' => "REF\xC3", 'status' => "conf\xFFirmed")))
    );
    $t->true('an invalid utf8 byte does not break the encoder', is_string($broken) && $broken !== '');
    $t->true('an invalid utf8 export still decodes', $decode($broken) !== array());

    $control = NoHoldPayGdpr::exportPayload($customer, array($row(array('status' => "conf\x00irmed"))));
    $t->false(
        'a null byte is stripped rather than carried',
        strpos((string) $control['payments'][0]['status'], "\x00") !== false
    );

    // ------------------------------------------------------------------
    // The processing statement
    // ------------------------------------------------------------------

    $consent = NoHoldPayGdpr::consentText();
    $t->true('the statement is a non empty string', is_string($consent) && $consent !== '');
    $t->eq(
        'the statement is ASCII only',
        preg_match('/\A[\x20-\x7E]+\z/', $consent),
        1
    );
    $t->false('the statement joins no clauses with a semicolon', strpos($consent, ';') !== false);
    $t->true('the statement names the processor', strpos($consent, 'NoHoldPay') !== false);
    $t->true('the statement names the IP address', strpos($consent, 'IP address') !== false);
    $t->true('the statement names the email address', strpos($consent, 'email address') !== false);
    $t->true('the statement says what is not sent', strpos($consent, 'are not sent') !== false);
    $t->true('the statement says records are anonymised rather than deleted', strpos($consent, 'anonymised rather than deleted') !== false);
    $t->false('the statement carries no api key', strpos($consent, 'pk_') !== false);
    $t->eq('the statement is stable across calls', NoHoldPayGdpr::consentText(), $consent);
};
