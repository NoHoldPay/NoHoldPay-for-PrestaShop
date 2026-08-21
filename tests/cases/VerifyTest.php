<?php

return function ($t) {
    // A successful envelope from the API client. The single HTTP call lives in
    // the caller, so every branch below is reached by handing verdict() a shape,
    // never by talking to anything.
    $envelope = function (array $data) {
        return array('ok' => true, 'status' => 200, 'code' => null, 'data' => $data);
    };
    $failed = function ($status, $code = null) {
        return array('ok' => false, 'status' => $status, 'code' => $code, 'data' => null);
    };

    // The stored row. quoted_amount arrives from DECIMAL(20,6), so it carries
    // trailing zeros the API's 8-decimal serialisation does not.
    $row = array(
        'order_id' => 'ps-a1b2c3d4-42',
        'quoted_amount' => '49.990000',
        'quoted_currency' => 'USD',
        'key_mode' => 'test',
    );
    $payment = function (array $overrides) {
        return array_merge(
            array(
                'id' => '6f1d0f6a-6b0e-4a4a-9f2a-3c2b1d0e9f88',
                'status' => 'confirmed',
                'order_id' => 'ps-a1b2c3d4-42',
                'fiat_currency' => 'USD',
                'fiat_amount' => '49.99000000',
            ),
            $overrides
        );
    };

    $verdictOf = function ($apiResult, $r, $mode) {
        $out = NoHoldPayVerify::verdict($apiResult, $r, $mode);

        return $out['verdict'];
    };
    $reasonOf = function ($apiResult, $r, $mode) {
        $out = NoHoldPayVerify::verdict($apiResult, $r, $mode);

        return $out['reason'];
    };

    // --- ok, reached by several different routes -----------------------------

    $t->eq(
        'exact quote, differing serialisation scale',
        $verdictOf($envelope($payment(array())), $row, 'test'),
        'ok'
    );
    $t->eq(
        'reason on the settle path',
        $reasonOf($envelope($payment(array())), $row, 'test'),
        'confirmed'
    );
    $t->eq(
        'the returned shape is exactly verdict plus reason',
        array_keys(NoHoldPayVerify::verdict($envelope($payment(array())), $row, 'test')),
        array('verdict', 'reason')
    );
    $t->eq(
        'quote "49.99" against api "49.99000000"',
        $verdictOf($envelope($payment(array('fiat_amount' => '49.99000000'))), array(
            'order_id' => 'ps-a1b2c3d4-42',
            'quoted_amount' => '49.99',
            'quoted_currency' => 'USD',
            'key_mode' => 'test',
        ), 'test'),
        'ok'
    );
    $t->eq(
        'overpayment is credited, not refused',
        $verdictOf($envelope($payment(array('fiat_amount' => '60.00000000'))), $row, 'test'),
        'ok'
    );
    $t->eq(
        'overpayment by one satoshi-scale unit',
        $verdictOf($envelope($payment(array('fiat_amount' => '49.99000001'))), $row, 'test'),
        'ok'
    );
    $t->eq(
        'api currency in lower case',
        $verdictOf($envelope($payment(array('fiat_currency' => 'usd'))), $row, 'test'),
        'ok'
    );
    $t->eq(
        'stored currency in mixed case',
        $verdictOf($envelope($payment(array('fiat_currency' => 'USD'))), array(
            'order_id' => 'ps-a1b2c3d4-42',
            'quoted_amount' => '49.99',
            'quoted_currency' => 'uSd',
            'key_mode' => 'test',
        ), 'test'),
        'ok'
    );
    $t->eq(
        'zero-decimal currency quoted and paid whole',
        $verdictOf($envelope($payment(array('fiat_currency' => 'JPY', 'fiat_amount' => '5000.00000000'))), array(
            'order_id' => 'ps-a1b2c3d4-42',
            'quoted_amount' => '5000.000000',
            'quoted_currency' => 'JPY',
            'key_mode' => 'live',
        ), 'live'),
        'ok'
    );
    $t->eq(
        'api amount arriving as a json integer',
        $verdictOf($envelope($payment(array('fiat_amount' => 50))), $row, 'test'),
        'ok'
    );

    // --- the order_id integer-cast trap -------------------------------------

    // Standing note, not a behaviour test: this is WHY the comparison is a
    // string one. If the value ever stops casting to 0 the trap has changed
    // shape and the guard below needs re-reading.
    $t->eq('an order reference casts to integer zero', (int) 'ps-a1b2c3d4-42', 0);
    $t->eq(
        'two unrelated references, both casting to zero',
        $verdictOf($envelope($payment(array('order_id' => 'ps-bbbbbbbb-99'))), array(
            'order_id' => 'ps-aaaaaaaa-42',
            'quoted_amount' => '49.99',
            'quoted_currency' => 'USD',
            'key_mode' => 'test',
        ), 'test'),
        'mismatch'
    );
    $t->eq(
        'reason names the reference, not the amount',
        $reasonOf($envelope($payment(array('order_id' => 'ps-bbbbbbbb-99'))), array(
            'order_id' => 'ps-aaaaaaaa-42',
            'quoted_amount' => '49.99',
            'quoted_currency' => 'USD',
            'key_mode' => 'test',
        ), 'test'),
        'order_id_mismatch'
    );
    $t->eq(
        'references differing only in the trailing order number',
        $verdictOf($envelope($payment(array('order_id' => 'ps-a1b2c3d4-43'))), $row, 'test'),
        'mismatch'
    );
    $t->eq(
        'api reference absent',
        $verdictOf($envelope(array(
            'id' => 'x',
            'status' => 'confirmed',
            'fiat_currency' => 'USD',
            'fiat_amount' => '49.99',
        )), $row, 'test'),
        'mismatch'
    );
    $t->eq(
        'api reference arriving as a boolean',
        $verdictOf($envelope($payment(array('order_id' => true))), $row, 'test'),
        'mismatch'
    );
    $t->eq(
        'stored reference empty against an empty api reference',
        $verdictOf($envelope($payment(array('order_id' => ''))), array(
            'order_id' => '',
            'quoted_amount' => '49.99',
            'quoted_currency' => 'USD',
            'key_mode' => 'test',
        ), 'test'),
        'mismatch'
    );
    $t->eq(
        'reason when the stored reference is empty',
        $reasonOf($envelope($payment(array('order_id' => ''))), array(
            'order_id' => '',
            'quoted_amount' => '49.99',
            'quoted_currency' => 'USD',
            'key_mode' => 'test',
        ), 'test'),
        'order_id_missing'
    );
    $t->eq(
        'an entirely empty stored row',
        $verdictOf($envelope($payment(array())), array(), 'test'),
        'mismatch'
    );

    // --- mismatch by money and currency --------------------------------------

    $t->eq(
        'one minor unit short of the quote',
        $verdictOf($envelope($payment(array('fiat_amount' => '49.98000000'))), $row, 'test'),
        'mismatch'
    );
    $t->eq(
        'reason carries both figures on a shortfall',
        $reasonOf($envelope($payment(array('fiat_amount' => '10.00000000'))), $row, 'test'),
        'amount_short:quoted=49.990000,api=10.00000000'
    );
    $t->eq(
        'fiat_amount key absent, the payment.overpaid shape',
        $verdictOf($envelope(array(
            'id' => 'x',
            'status' => 'confirmed',
            'order_id' => 'ps-a1b2c3d4-42',
            'fiat_currency' => 'USD',
        )), $row, 'test'),
        'mismatch'
    );
    $t->eq(
        'reason when the amount cannot be read',
        $reasonOf($envelope(array(
            'id' => 'x',
            'status' => 'confirmed',
            'order_id' => 'ps-a1b2c3d4-42',
            'fiat_currency' => 'USD',
        )), $row, 'test'),
        'amount_unreadable'
    );
    $t->eq(
        'fiat_amount as an empty string',
        $verdictOf($envelope($payment(array('fiat_amount' => ''))), $row, 'test'),
        'mismatch'
    );
    $t->eq(
        'fiat_amount as a float, whose string form is ini-governed',
        $verdictOf($envelope($payment(array('fiat_amount' => 49.99))), $row, 'test'),
        'mismatch'
    );
    $t->eq(
        'fiat_amount negative',
        $verdictOf($envelope($payment(array('fiat_amount' => '-49.99'))), $row, 'test'),
        'mismatch'
    );
    $t->eq(
        'fiat_amount not a number at all',
        $verdictOf($envelope($payment(array('fiat_amount' => 'forty nine'))), $row, 'test'),
        'mismatch'
    );
    $t->eq(
        'stored quote missing from the row',
        $verdictOf($envelope($payment(array())), array(
            'order_id' => 'ps-a1b2c3d4-42',
            'quoted_currency' => 'USD',
            'key_mode' => 'test',
        ), 'test'),
        'mismatch'
    );
    $t->eq(
        'paid in a different currency',
        $verdictOf($envelope($payment(array('fiat_currency' => 'EUR'))), $row, 'test'),
        'mismatch'
    );
    $t->eq(
        'reason names both currencies',
        $reasonOf($envelope($payment(array('fiat_currency' => 'EUR'))), $row, 'test'),
        'currency_mismatch:quoted=USD,api=EUR'
    );
    $t->eq(
        'api currency arriving as an array',
        $reasonOf($envelope($payment(array('fiat_currency' => array('USD')))), $row, 'test'),
        'currency_mismatch:quoted=USD,api=?'
    );
    $t->eq(
        'stored currency missing from the row',
        $reasonOf($envelope($payment(array())), array(
            'order_id' => 'ps-a1b2c3d4-42',
            'quoted_amount' => '49.99',
            'key_mode' => 'test',
        ), 'test'),
        'currency_missing'
    );

    // --- mismatch by terminal status -----------------------------------------

    $t->eq(
        'api says expired while the webhook said confirmed',
        $verdictOf($envelope($payment(array('status' => 'expired'))), $row, 'test'),
        'mismatch'
    );
    $t->eq(
        'reason names the api status',
        $reasonOf($envelope($payment(array('status' => 'expired'))), $row, 'test'),
        'status:expired'
    );
    $t->eq(
        'api says cancelled',
        $verdictOf($envelope($payment(array('status' => 'cancelled'))), $row, 'test'),
        'mismatch'
    );
    $t->eq(
        'api says underpaid',
        $verdictOf($envelope($payment(array('status' => 'underpaid'))), $row, 'test'),
        'mismatch'
    );
    $t->eq(
        'status key absent',
        $reasonOf($envelope(array(
            'id' => 'x',
            'order_id' => 'ps-a1b2c3d4-42',
            'fiat_currency' => 'USD',
            'fiat_amount' => '49.99',
        )), $row, 'test'),
        'status_unknown'
    );
    $t->eq(
        'a long unknown status is capped and sanitised into the reason',
        $reasonOf($envelope($payment(array('status' => 'wei rd_status_that_runs_on_and_on'))), $row, 'test'),
        'status:weird_status_tha'
    );

    // --- transient by in-flight status ---------------------------------------

    $t->eq(
        'still pending',
        $verdictOf($envelope($payment(array('status' => 'pending'))), $row, 'test'),
        'transient'
    );
    $t->eq(
        'still awaiting payment',
        $verdictOf($envelope($payment(array('status' => 'awaiting_payment'))), $row, 'test'),
        'transient'
    );
    $t->eq(
        'payment detected but not yet confirmed',
        $verdictOf($envelope($payment(array('status' => 'payment_detected'))), $row, 'test'),
        'transient'
    );
    $t->eq(
        'confirming',
        $verdictOf($envelope($payment(array('status' => 'confirming'))), $row, 'test'),
        'transient'
    );
    $t->eq(
        'reason names the unresolved status',
        $reasonOf($envelope($payment(array('status' => 'confirming'))), $row, 'test'),
        'unresolved:confirming'
    );
    $t->eq(
        'an unresolved payment whose amount is also short stays retryable',
        $verdictOf($envelope($payment(array('status' => 'confirming', 'fiat_amount' => '1.00'))), $row, 'test'),
        'transient'
    );
    $t->eq(
        'an unresolved payment is not bound to the reference first',
        $verdictOf($envelope($payment(array('status' => 'pending', 'order_id' => 'ps-zzzz-1'))), $row, 'test'),
        'transient'
    );

    // --- transient by body and by transport ----------------------------------

    $t->eq(
        'a 200 carrying a null data member',
        $verdictOf(array('ok' => true, 'status' => 200, 'code' => null, 'data' => null), $row, 'test'),
        'transient'
    );
    $t->eq(
        'reason for a 200 with no payment object',
        $reasonOf(array('ok' => true, 'status' => 200, 'code' => null, 'data' => array()), $row, 'test'),
        'no_payment_body'
    );
    $t->eq(
        'a payment object with no id',
        $reasonOf($envelope(array(
            'status' => 'confirmed',
            'order_id' => 'ps-a1b2c3d4-42',
            'fiat_currency' => 'USD',
            'fiat_amount' => '49.99',
        )), $row, 'test'),
        'no_payment_id'
    );
    $t->eq(
        'a payment object whose id is an empty string',
        $verdictOf($envelope($payment(array('id' => ''))), $row, 'test'),
        'transient'
    );
    $t->eq(
        'no connection at all',
        $verdictOf($failed(0, null), $row, 'test'),
        'transient'
    );
    $t->eq(
        'reason for a transport failure',
        $reasonOf($failed(0, 'TRANSPORT'), $row, 'test'),
        'transport_error'
    );
    $t->eq(
        'rate limited',
        $reasonOf($failed(429, 'RATE_LIMITED'), $row, 'test'),
        'http:429'
    );
    $t->eq(
        'upstream 500',
        $verdictOf($failed(500, null), $row, 'test'),
        'transient'
    );
    $t->eq(
        'upstream 503',
        $reasonOf($failed(503, null), $row, 'test'),
        'http:503'
    );
    $t->eq(
        'a 200 the client could not turn into an envelope',
        $verdictOf($failed(200, 'BAD_JSON'), $row, 'test'),
        'transient'
    );
    $t->eq(
        'an unfollowed redirect',
        $verdictOf($failed(302, null), $row, 'test'),
        'transient'
    );
    $t->eq(
        'an envelope with no ok member at all',
        $verdictOf(array(), $row, 'test'),
        'transient'
    );

    // --- config ---------------------------------------------------------------

    $t->eq(
        'no api key configured, and therefore no status',
        $verdictOf($failed(0, 'NO_API_KEY'), $row, 'test'),
        'config'
    );
    $t->eq(
        'reason when no api key is configured',
        $reasonOf($failed(0, 'NO_API_KEY'), $row, 'test'),
        'no_api_key'
    );
    $t->eq(
        'a missing key outranks a 500 on the same envelope',
        $verdictOf($failed(500, 'NO_API_KEY'), $row, 'test'),
        'config'
    );
    $t->eq(
        'key rejected',
        $reasonOf($failed(401, 'UNAUTHORIZED'), $row, 'test'),
        'http:401'
    );
    $t->eq(
        'key forbidden for this resource',
        $verdictOf($failed(403, 'FORBIDDEN'), $row, 'test'),
        'config'
    );
    $t->eq(
        'request refused as invalid',
        $verdictOf($failed(422, 'VALIDATION_ERROR'), $row, 'test'),
        'config'
    );
    $t->eq(
        'not found while the modes agree',
        $reasonOf($failed(404, 'NOT_FOUND'), $row, 'test'),
        'http:404'
    );
    $t->eq(
        'not found with no stored mode to compare',
        $verdictOf($failed(404, 'NOT_FOUND'), array('order_id' => 'ps-a1b2c3d4-42'), 'live'),
        'config'
    );
    $t->eq(
        'not found with no configured mode to compare',
        $verdictOf($failed(404, 'NOT_FOUND'), $row, ''),
        'config'
    );
    $t->eq(
        'not found with a non-string configured mode',
        $verdictOf($failed(404, 'NOT_FOUND'), $row, null),
        'config'
    );

    // --- mode_mismatch --------------------------------------------------------

    $t->eq(
        'a live key looking for a test payment',
        $verdictOf($failed(404, 'NOT_FOUND'), $row, 'live'),
        'mode_mismatch'
    );
    $t->eq(
        'reason names both modes',
        $reasonOf($failed(404, 'NOT_FOUND'), $row, 'live'),
        'not_found:row=test,key=live'
    );
    $t->eq(
        'a test key looking for a live payment',
        $verdictOf($failed(404, 'NOT_FOUND'), array(
            'order_id' => 'ps-a1b2c3d4-42',
            'key_mode' => 'live',
        ), 'test'),
        'mode_mismatch'
    );
    $t->eq(
        'modes differing only in case are the same mode',
        $verdictOf($failed(404, 'NOT_FOUND'), array(
            'order_id' => 'ps-a1b2c3d4-42',
            'key_mode' => 'Test',
        ), 'test'),
        'config'
    );
    $t->eq(
        'modes differing only in surrounding whitespace are the same mode',
        $verdictOf($failed(404, 'NOT_FOUND'), array(
            'order_id' => 'ps-a1b2c3d4-42',
            'key_mode' => ' live ',
        ), 'LIVE'),
        'config'
    );
    $t->eq(
        'differing modes on a 401 are still just a configuration error',
        $verdictOf($failed(401, 'UNAUTHORIZED'), $row, 'live'),
        'config'
    );
    $t->eq(
        'differing modes on a 500 stay retryable',
        $verdictOf($failed(500, null), $row, 'live'),
        'transient'
    );

    // --- classifyFailure reached directly -------------------------------------

    $t->eq(
        'the classifier is callable on its own',
        NoHoldPayVerify::classifyFailure($failed(429, null), $row, 'test'),
        array('verdict' => 'transient', 'reason' => 'http:429')
    );

    // --- retryability ---------------------------------------------------------

    $t->true('only transient may answer non-2xx', NoHoldPayVerify::isRetryable('transient'));
    $t->false('a settled verdict is not retried', NoHoldPayVerify::isRetryable('ok'));
    $t->false('a mismatch is not retried', NoHoldPayVerify::isRetryable('mismatch'));
    $t->false('a configuration error is not retried', NoHoldPayVerify::isRetryable('config'));
    $t->false('a mode mismatch is not retried', NoHoldPayVerify::isRetryable('mode_mismatch'));
    $t->false('an unrecognised verdict is not retried', NoHoldPayVerify::isRetryable('ok '));

    // --- explain --------------------------------------------------------------

    $t->eq('a settled payment needs no explanation', NoHoldPayVerify::explain('ok'), '');
    $t->eq('an unrecognised verdict explains nothing', NoHoldPayVerify::explain('banana'), '');
    $t->true(
        'a mismatch note says the order was not marked paid',
        strpos(NoHoldPayVerify::explain('mismatch'), 'NOT marked paid') !== false
    );
    $t->true(
        'a config note points at the api key',
        strpos(NoHoldPayVerify::explain('config'), 'API key') !== false
    );
    $t->true(
        'a mode mismatch note tells the merchant to restore the key',
        strpos(NoHoldPayVerify::explain('mode_mismatch'), 'Restore') !== false
    );
    $t->true(
        'a transient note tells the merchant to wait',
        strpos(NoHoldPayVerify::explain('transient'), 'again') !== false
    );
    $t->true(
        'the reason is appended as a diagnostic',
        strpos(
            NoHoldPayVerify::explain('mismatch', 'amount_short:quoted=49.99,api=10.00'),
            'Diagnostic: amount_short:quoted=49.99,api=10.00.'
        ) !== false
    );
    $t->eq(
        'an empty reason appends nothing',
        NoHoldPayVerify::explain('config', '   '),
        NoHoldPayVerify::explain('config')
    );
    $t->eq(
        'a non-string reason appends nothing',
        NoHoldPayVerify::explain('config', array('x')),
        NoHoldPayVerify::explain('config')
    );
    $t->eq(
        'merchant copy is ascii only',
        preg_match(
            '/[^\x20-\x7E]/',
            NoHoldPayVerify::explain('mismatch') . NoHoldPayVerify::explain('config')
                . NoHoldPayVerify::explain('transient') . NoHoldPayVerify::explain('mode_mismatch')
                . NoHoldPayVerify::explain('transient', 'unresolved:awaiting_payment')
        ),
        0
    );

    // --- the not-paid assurance, restated -------------------------------------
    //
    // Every message explain() can return has to make clear the order was not
    // paid, because a note that only describes a fault reads as informational
    // and the merchant ships the goods.
    //
    // This was tested as the literal string "NOT marked paid", which pinned a
    // PHRASING rather than the rule, and the phrasing was wrong often enough to
    // matter: a message whose own lead says "No payment has arrived for this
    // order yet" states the fact more plainly than the boilerplate does, and
    // bolting the boilerplate on as well is what made these notes read as
    // padding. A CLOSED allowlist keeps the rule enforceable - a new message
    // must deliberately pick one of these, and cannot quietly carry none.
    $saysNotPaid = function ($message) {
        $phrases = array(
            'not marked paid',
            'no payment has arrived',
            'nothing about this order was changed',
        );
        foreach ($phrases as $phrase) {
            if (stripos($message, $phrase) !== false) {
                return true;
            }
        }

        return false;
    };

    // --- explain: the in-flight arm of transient ------------------------------
    //
    // Transient carries two structurally different things. One is that the CALL
    // FAILED, where nothing is known about the payment and the settle-class
    // webhook that started this did report it confirmed. The other is the
    // in-flight arm, where the call SUCCEEDED and NoHoldPay answered that the
    // payment has not resolved. Writing the call-failed sentence for both is the
    // mirror of the harm explain() exists to avoid: it told a merchant a payment
    // WAS confirmed and that no action was needed, on an order nobody had paid.
    //
    // Driven through verdict() rather than by hand, so the reason under test is
    // the one the classifier really writes, and iterated over the REAL list, so
    // a status added to it is covered without anyone remembering to come here.

    $inFlight = NoHoldPayVerify::inFlightStatuses();
    $t->true('there are in-flight statuses to explain', count($inFlight) > 0);

    foreach ($inFlight as $inFlightStatus) {
        $inFlightResult = NoHoldPayVerify::verdict(
            $envelope($payment(array('status' => $inFlightStatus))),
            $row,
            'test'
        );

        // The CLASSIFICATION is untouched, and must stay untouched. The webhook
        // status ladder keys on this vocabulary, and transient is the only
        // verdict that answers a retryable 503. A verdict of its own for the
        // in-flight arm would decide whether a delivery is retried or discarded.
        $t->eq(
            'an in-flight ' . $inFlightStatus . ' still classifies as transient',
            $inFlightResult['verdict'],
            'transient'
        );
        $t->eq(
            'an in-flight ' . $inFlightStatus . ' still answers a retryable status',
            NoHoldPaySettle::statusForVerdict($inFlightResult['verdict']),
            503
        );
        $t->eq(
            'the reason for an in-flight ' . $inFlightStatus . ' carries the shared prefix',
            $inFlightResult['reason'],
            NoHoldPayVerify::REASON_UNRESOLVED . $inFlightStatus
        );

        $inFlightNote = NoHoldPayVerify::explain($inFlightResult['verdict'], $inFlightResult['reason']);

        // The whole point of the branch.
        $t->false(
            'the note for an in-flight ' . $inFlightStatus . ' never claims anything was confirmed',
            strpos($inFlightNote, 'confirmed') !== false
        );
        $t->true(
            'the note for an in-flight ' . $inFlightStatus . ' names the status',
            strpos($inFlightNote, $inFlightStatus) !== false
        );
        $t->true(
            'the note for an in-flight ' . $inFlightStatus . ' still says the order was not paid',
            $saysNotPaid($inFlightNote)
        );
        $t->eq(
            'the note for an in-flight ' . $inFlightStatus . ' is ascii only',
            preg_match('/[^\x20-\x7E]/', $inFlightNote),
            0
        );
    }

    // The reported case, spelled out rather than only generated.
    $awaiting = NoHoldPayVerify::explain('transient', 'unresolved:awaiting_payment');
    $t->true(
        'an unpaid order is told plainly that no payment has arrived',
        strpos($awaiting, 'No payment has arrived for this order yet') !== false
    );
    $t->true(
        'and that the store will be told when it completes, so nothing is owed of the merchant',
        strpos($awaiting, 'will tell this store when it completes') !== false
    );
    // THE DIAGNOSTIC IS SUPPRESSED WHEN THE SENTENCE ALREADY NAMED THE STATUS.
    // It exists to carry the internal token behind a message that does not
    // otherwise state it. Appended here it produced "... Status: awaiting_payment.
    // Diagnostic: unresolved:awaiting_payment." - the same word three times in
    // one line, which is what made these notes read as noise.
    $t->true(
        'the status is named once, in the sentence',
        substr_count($awaiting, 'awaiting_payment') === 1
    );
    $t->false(
        'and the diagnostic does not repeat it',
        strpos($awaiting, 'Diagnostic:') !== false
    );
    $t->false(
        'and an unpaid order is never told that no action is needed',
        strpos($awaiting, 'no action is needed') !== false
    );

    // payment_detected and confirming mean a transaction HAS been seen. Telling
    // the merchant no payment arrived would be the same defect pointed the other
    // way: it invites cancelling the order and releasing the stock of a payment
    // that is minutes from settling.
    foreach (array('payment_detected', 'confirming') as $seenStatus) {
        $seenNote = NoHoldPayVerify::explain(
            'transient',
            NoHoldPayVerify::REASON_UNRESOLVED . $seenStatus
        );
        $t->true(
            'a ' . $seenStatus . ' payment is reported as seen',
            strpos($seenNote, 'A payment has been seen for this order') !== false
        );
        $t->false(
            'a ' . $seenStatus . ' payment is never reported as unpaid',
            strpos($seenNote, 'No payment has arrived') !== false
        );
    }

    foreach (array('pending', 'awaiting_payment') as $unpaidStatus) {
        $unpaidNote = NoHoldPayVerify::explain(
            'transient',
            NoHoldPayVerify::REASON_UNRESOLVED . $unpaidStatus
        );
        $t->true(
            'a ' . $unpaidStatus . ' payment is reported as unpaid',
            strpos($unpaidNote, 'No payment has arrived for this order yet') !== false
        );
        $t->false(
            'a ' . $unpaidStatus . ' payment is never reported as seen',
            strpos($unpaidNote, 'has been seen') !== false
        );
    }

    // A reason carrying the prefix and nothing readable behind it is still the
    // in-flight arm, because the prefix is what says so. It must still refuse to
    // claim anything was confirmed, and it must not print a placeholder where a
    // status would go.
    $bare = NoHoldPayVerify::explain('transient', 'unresolved:');
    $t->false(
        'a nameless in-flight reason claims nothing was confirmed',
        strpos($bare, 'confirmed') !== false
    );
    $t->false(
        'a nameless in-flight reason prints no status sentence',
        strpos($bare, 'The payment status is') !== false
    );
    $t->true(
        'a nameless in-flight reason still says the order was not paid',
        $saysNotPaid($bare)
    );

    $unreadable = NoHoldPayVerify::explain('transient', 'unresolved:<<<>>>');
    $t->false(
        'an unreadable in-flight status prints no placeholder',
        strpos($unreadable, 'status is ?') !== false
    );
    $t->false(
        'an unreadable in-flight status claims nothing was confirmed',
        strpos($unreadable, 'confirmed') !== false
    );

    // The other half of transient is untouched. A call that FAILED knows nothing
    // about the payment, and the settle-class webhook that started it did report
    // it confirmed, so that sentence is true there and stays.
    foreach (array('transport_error', 'http:503', 'no_payment_body', 'no_payment_id') as $failedReason) {
        $t->true(
            'a failed call keeps the redelivery wording for ' . $failedReason,
            strpos(
                NoHoldPayVerify::explain('transient', $failedReason),
                'could not be re-verified yet'
            ) !== false
        );
    }
    $t->true(
        'a reason that merely contains the prefix is not the in-flight arm',
        strpos(
            NoHoldPayVerify::explain('transient', 'http:500-unresolved:pending'),
            'could not be re-verified yet'
        ) !== false
    );

    // --- explain: who asked ---------------------------------------------------
    //
    // Only a settle-class DELIVERY arrives carrying a confirmation. The button
    // on the order page and the reconciler ask unprompted, about payments in
    // any state, and the delivery premise there tells a merchant the money is
    // there over an order nobody has paid for.

    $asked = NoHoldPayVerify::ORIGIN_ASKED;

    // The blanket guard. Whatever the verdict and whatever the reason, an
    // asked-for answer may never open by claiming NoHoldPay reported a
    // confirmation, because nothing reported anything.
    $askedReasons = array(
        '', 'transport_error', 'http:500', 'http:401', 'http:422', 'no_payment_body', 'no_payment_id',
        'unauthorized', 'order_id_mismatch', 'order_id_missing', 'currency_missing', 'amount_unreadable',
        'amount_short:quoted=49.99,api=10.00', 'status_unknown', 'status:expired', 'status:cancelled',
        'status:refunded', 'status:failed', 'unresolved:awaiting_payment', 'unresolved:confirming',
        'not_found:row=test,key=live',
    );
    foreach (array('mismatch', 'transient', 'config', 'mode_mismatch') as $askedVerdict) {
        foreach ($askedReasons as $askedReason) {
            $askedNote = NoHoldPayVerify::explain($askedVerdict, $askedReason, $asked);
            $t->false(
                'an asked ' . $askedVerdict . ' on ' . ($askedReason === '' ? 'no reason' : $askedReason)
                    . ' never claims NoHoldPay reported a confirmation',
                strpos($askedNote, 'reported this payment confirmed') !== false
            );
            $t->true(
                'an asked ' . $askedVerdict . ' on ' . ($askedReason === '' ? 'no reason' : $askedReason)
                    . ' still says the order was not paid',
                $saysNotPaid($askedNote)
            );
            $t->eq(
                'an asked ' . $askedVerdict . ' on ' . ($askedReason === '' ? 'no reason' : $askedReason)
                    . ' is ascii only',
                preg_match('/[^\x20-\x7E]/', $askedNote),
                0
            );
        }
    }

    // An asked call that failed is not owed a redelivery, so it must not tell
    // the merchant to sit and wait for one.
    $askedDown = NoHoldPayVerify::explain('transient', 'transport_error', $asked);
    $t->true(
        'an asked failed call says NoHoldPay could not be reached',
        strpos($askedDown, 'could not be reached') !== false
    );
    $t->false(
        'an asked failed call never promises another delivery',
        strpos($askedDown, 'deliver this event again') !== false
    );

    $askedConfig = NoHoldPayVerify::explain('config', 'http:401', $asked);
    $t->true(
        'an asked refusal still points at the API key',
        strpos($askedConfig, 'API key') !== false
    );
    $t->true(
        'an asked refusal says the request was refused, not that a payment was confirmed',
        strpos($askedConfig, 'refused this request') !== false
    );

    // The in-flight arm was already true for both callers and must not have
    // been forked by the origin parameter.
    $t->eq(
        'the in-flight wording does not depend on who asked',
        NoHoldPayVerify::explain('transient', 'unresolved:awaiting_payment', $asked),
        NoHoldPayVerify::explain('transient', 'unresolved:awaiting_payment')
    );
    $t->eq(
        'the mode-mismatch wording does not depend on who asked',
        NoHoldPayVerify::explain('mode_mismatch', 'not_found:row=test,key=live', $asked),
        NoHoldPayVerify::explain('mode_mismatch', 'not_found:row=test,key=live')
    );

    // The delivery wording is the default and is unchanged by the parameter
    // existing, because the webhook caller passes nothing.
    foreach (array('mismatch', 'transient', 'config', 'mode_mismatch') as $defaultVerdict) {
        $t->eq(
            'the default origin for ' . $defaultVerdict . ' is still the delivery wording',
            NoHoldPayVerify::explain($defaultVerdict, 'http:500'),
            NoHoldPayVerify::explain($defaultVerdict, 'http:500', NoHoldPayVerify::ORIGIN_DELIVERY)
        );
    }

    // --- explain: mismatch on a status, not on a field ------------------------
    //
    // verdict() returns MISMATCH for a payment the platform RESOLVED to
    // something other than confirmed - expired, cancelled, refunded, failed.
    // Nothing about the amount, the currency or the order reference was reached,
    // so naming those three sends the merchant to audit what is fine, and on the
    // delivery side the old sentence claimed a confirmation the re-read had just
    // contradicted.
    foreach (array('expired', 'cancelled', 'refunded', 'failed') as $deadStatus) {
        $deadReason = NoHoldPayVerify::REASON_STATUS . $deadStatus;

        foreach (array(NoHoldPayVerify::ORIGIN_DELIVERY, $asked) as $deadOrigin) {
            $deadNote = NoHoldPayVerify::explain('mismatch', $deadReason, $deadOrigin);
            $t->true(
                'a ' . $deadStatus . ' payment is named in the note (' . $deadOrigin . ')',
                strpos($deadNote, $deadStatus) !== false
            );
            $t->false(
                'a ' . $deadStatus . ' payment is not blamed on the amount or currency (' . $deadOrigin . ')',
                strpos($deadNote, 'amount, currency or order') !== false
            );
            $t->true(
                'a ' . $deadStatus . ' payment still says the order was not paid (' . $deadOrigin . ')',
                $saysNotPaid($deadNote)
            );
            // Same suppression as the in-flight arm: the sentence prints the
            // status verbatim, so "Diagnostic: status:expired." would be the
            // third time the merchant reads the word "expired" in one line.
            $t->eq(
                'a ' . $deadStatus . ' payment names its status once (' . $deadOrigin . ')',
                substr_count($deadNote, $deadStatus),
                1
            );
            $t->false(
                'a ' . $deadStatus . ' payment carries no diagnostic repeating it ('
                    . $deadOrigin . ')',
                strpos($deadNote, 'Diagnostic:') !== false
            );
        }
    }

    // The FIELD arm keeps the field sentence. Splitting the status arm off must
    // not have taken the comparison failures with it.
    foreach (
        array('order_id_mismatch', 'currency_mismatch:quoted=EUR,api=USD', 'amount_short:quoted=49.99,api=10.00')
        as $fieldReason
    ) {
        $t->true(
            'a ' . $fieldReason . ' still names the amount, currency and order reference',
            strpos(
                NoHoldPayVerify::explain('mismatch', $fieldReason),
                'amount, currency or order'
            ) !== false
        );
    }

    // A reason that merely CONTAINS the prefix is not the status arm, the same
    // way it is not the in-flight arm.
    $t->true(
        'a reason that merely contains the status prefix keeps the field wording',
        strpos(
            NoHoldPayVerify::explain('mismatch', 'amount_short:quoted=status:expired,api=1'),
            'amount, currency or order'
        ) !== false
    );

    // A prefix with nothing readable behind it must not print a placeholder.
    $namelessDead = NoHoldPayVerify::explain('mismatch', NoHoldPayVerify::REASON_STATUS . '<<<>>>', $asked);
    $t->false(
        'a nameless resolved status prints no placeholder',
        strpos($namelessDead, '?') !== false
    );
    $t->true(
        'a nameless resolved status still says the order was not paid',
        $saysNotPaid($namelessDead)
    );

    // --- every message the class can produce, swept ---------------------------
    //
    // The per-case tests above each pin one sentence. This sweeps the whole
    // product of verdicts, reasons and origins and asserts the invariants that
    // must hold for ALL of them. It earns its place: it is what caught the
    // unrecognised-in-flight arm, which said only "This payment has not finished
    // yet" and carried no not-paid assurance at all - the one arm where the
    // module does not know what the status means, and therefore the one where a
    // merchant is likeliest to guess.
    $sweepReasons = array(
        '', 'transport_error', 'http:500', 'http:401', 'http:422', 'no_payment_body', 'no_payment_id',
        'unauthorized', 'order_id_mismatch', 'order_id_missing', 'currency_missing',
        'currency_mismatch:quoted=EUR,api=USD', 'amount_unreadable',
        'amount_short:quoted=49.99,api=10.00', 'status_unknown', 'status:expired', 'status:cancelled',
        'status:refunded', 'status:failed', 'status:<<<>>>', 'unresolved:', 'unresolved:pending',
        'unresolved:awaiting_payment', 'unresolved:payment_detected', 'unresolved:confirming',
        'unresolved:<<<>>>', 'not_found:row=test,key=live',
    );

    $sweptCount = 0;
    $missingAssurance = array();
    $nonAscii = array();
    $falseConfirmed = array();

    foreach (array('mismatch', 'transient', 'config', 'mode_mismatch') as $sweepVerdict) {
        foreach ($sweepReasons as $sweepReason) {
            foreach (
                array(NoHoldPayVerify::ORIGIN_ASKED, NoHoldPayVerify::ORIGIN_DELIVERY)
                as $sweepOrigin
            ) {
                $swept = NoHoldPayVerify::explain($sweepVerdict, $sweepReason, $sweepOrigin);
                if ($swept === '') {
                    continue;
                }
                ++$sweptCount;

                $where = $sweepVerdict . '/' . $sweepReason . '/' . $sweepOrigin;
                if (!$saysNotPaid($swept)) {
                    $missingAssurance[] = $where;
                }
                if (preg_match('/[^\x20-\x7E]/', $swept)) {
                    $nonAscii[] = $where;
                }
                // Only a DELIVERY may say a confirmation arrived, because only a
                // delivery carries one.
                if (
                    $sweepOrigin === NoHoldPayVerify::ORIGIN_ASKED
                    && strpos($swept, 'reported this payment confirmed') !== false
                ) {
                    $falseConfirmed[] = $where;
                }
            }
        }
    }

    $t->true('the sweep covered the whole message space', $sweptCount > 200);
    $t->eq('every message states the order was not paid', $missingAssurance, array());
    $t->eq('every message is ascii only', $nonAscii, array());
    $t->eq('no asked message claims a confirmation arrived', $falseConfirmed, array());

    // --- a status printed as prose is never clipped ---------------------------
    //
    // Both arms that print a status put it in the SENTENCE, so the cap they
    // truncate at is the difference between a merchant reading a real status
    // and reading one that does not exist. MAX_FRAGMENT is 16 and was sized for
    // a fragment inside the Diagnostic suffix, where a clipped tail is ugly and
    // harmless. Carried into prose it rendered expired_underpaid - 17 bytes,
    // and the status of a payment that arrived short and then ran out of time -
    // as "expired_underpai".
    //
    // Driven over the platform's whole status vocabulary rather than the two
    // that are long today, so a longer one added later fails here instead of on
    // a merchant's order page.
    $platformStatuses = array(
        'pending', 'awaiting_payment', 'payment_detected', 'confirming', 'confirmed', 'underpaid',
        'refund_requested', 'expired', 'expired_underpaid', 'expired_reorged', 'cancelled', 'refunded',
        'failed',
    );

    $clipped = array();
    foreach ($platformStatuses as $platformStatus) {
        $resolvedNote = NoHoldPayVerify::explain(
            'mismatch',
            NoHoldPayVerify::REASON_STATUS . $platformStatus,
            NoHoldPayVerify::ORIGIN_ASKED
        );
        if (strpos($resolvedNote, $platformStatus) === false) {
            $clipped[] = 'status:' . $platformStatus;
        }

        $pendingNote = NoHoldPayVerify::explain(
            'transient',
            NoHoldPayVerify::REASON_UNRESOLVED . $platformStatus,
            NoHoldPayVerify::ORIGIN_ASKED
        );
        // Only the arms that actually print a status are under test; the
        // unrecognised arm deliberately prints none.
        if (strpos($pendingNote, 'Status:') !== false && strpos($pendingNote, $platformStatus) === false) {
            $clipped[] = 'unresolved:' . $platformStatus;
        }
    }
    $t->eq('no platform status is clipped in a sentence', $clipped, array());

    // The cap still bounds a hostile value, so widening it did not turn the
    // sentence into somewhere arbitrary text can be pasted.
    $runaway = NoHoldPayVerify::explain(
        'mismatch',
        NoHoldPayVerify::REASON_STATUS . str_repeat('z', 400),
        NoHoldPayVerify::ORIGIN_ASKED
    );
    $t->true(
        'a runaway status is still bounded',
        strlen($runaway) < 200 && substr_count($runaway, 'z') <= NoHoldPayVerify::MAX_STATUS
    );
    $t->true(
        'and the longest real status fits inside that bound',
        strlen('expired_underpaid') <= NoHoldPayVerify::MAX_STATUS
    );

    // --- an unpaid invoice is not a FAILURE -----------------------------------
    //
    // The diagnostic columns need this as much as the sentences do. Stamped into
    // last_failure, an in-flight reason surfaced on the order page as
    // "Last problem: unresolved:awaiting_payment ... The NoHoldPay configuration
    // page explains what to check": an internal token presented as English, a
    // healthy order called broken, and the merchant sent to audit a
    // configuration with nothing wrong on it.

    foreach (NoHoldPayVerify::inFlightStatuses() as $liveStatus) {
        $t->true(
            'an in-flight ' . $liveStatus . ' is not treated as a failure',
            NoHoldPayVerify::isInFlightReason(NoHoldPayVerify::REASON_UNRESOLVED . $liveStatus)
        );
    }

    $notInFlight = array(
        'transport_error', 'http:500', 'http:401', 'status:expired', 'amount_unreadable',
        'not_found:row=test,key=live', 'webhook_signature_mismatch', 'reconcile_orders_unreadable',
        // Merely CONTAINING the prefix is not the in-flight arm, the same way it
        // is not for the sentence that reads it.
        'http:500-unresolved:pending',
    );
    foreach ($notInFlight as $realFailure) {
        $t->false(
            'a ' . $realFailure . ' is still treated as a failure worth recording',
            NoHoldPayVerify::isInFlightReason($realFailure)
        );
    }

    $t->false('a non-string reason is not in flight', NoHoldPayVerify::isInFlightReason(null));
    $t->false('an array reason is not in flight', NoHoldPayVerify::isInFlightReason(array()));
    $t->false('an empty reason is not in flight', NoHoldPayVerify::isInFlightReason(''));
    $t->true(
        'a padded in-flight reason is still in flight',
        NoHoldPayVerify::isInFlightReason('  unresolved:confirming  ')
    );

    // --- the reason never exceeds its column ----------------------------------

    $long = str_repeat('9', 40) . '.' . str_repeat('9', 20);
    $t->true(
        'a pathological pair of amounts still fits the stored column',
        strlen($reasonOf($envelope($payment(array('fiat_amount' => '0.01'))), array(
            'order_id' => 'ps-a1b2c3d4-42',
            'quoted_amount' => $long,
            'quoted_currency' => 'USD',
            'key_mode' => 'test',
        ), 'test')) <= 64
    );
    $t->true(
        'every verdict string is one of the five',
        in_array(
            $verdictOf($envelope($payment(array('status' => 'refunded'))), $row, 'test'),
            array('ok', 'mismatch', 'transient', 'config', 'mode_mismatch'),
            true
        )
    );

    // A fiat_amount that is well formed apart from a trailing newline must be
    // a mismatch, not a throw. On a host with bcmath the operand used to raise
    // a ValueError that escaped this function, and the webhook handler above it
    // answered 500 to a request that could never succeed.
    $t->eq(
        'a fiat_amount with a trailing newline is a mismatch, not a throw',
        $verdictOf($envelope($payment(array('fiat_amount' => "49.99000000\n"))), $row, 'test'),
        'mismatch'
    );
    $t->eq(
        'a fiat_amount with a trailing newline reports the amount unreadable',
        $reasonOf($envelope($payment(array('fiat_amount' => "49.99000000\n"))), $row, 'test'),
        'amount_unreadable'
    );

    // --- the stored row is read as strictly as the wire ----------------------
    //
    // verdict() is a public static that takes an arbitrary array and it runs on
    // the webhook path. A bare (string) cast on a column that turns out to be
    // an array raises "Array to string conversion", and a notice printed there
    // is emitted before PrestaShop opens its output buffer. That sends headers,
    // after which http_response_code() is a silent no-op, every deliberate 503
    // below degrades to a 200, and a 200 means delivered - so the payment is
    // discarded with no retry. Every shape here must fail closed AND stay
    // silent, so both are asserted.
    $hostileRows = array(
        array('an array order_id', 'order_id', array('ps-a1b2c3d4-42'), 'order_id_missing'),
        array('a boolean order_id', 'order_id', true, 'order_id_missing'),
        array('a float order_id', 'order_id', 42.0, 'order_id_missing'),
        array('a null order_id', 'order_id', null, 'order_id_missing'),
        array('an array quoted_currency', 'quoted_currency', array('USD'), 'currency_missing'),
        array('a boolean quoted_currency', 'quoted_currency', false, 'currency_missing'),
        array('a float quoted_currency', 'quoted_currency', 1.0, 'currency_missing'),
        array('an array quoted_amount', 'quoted_amount', array('49.99'), 'amount_unreadable'),
        array('a boolean quoted_amount', 'quoted_amount', true, 'amount_unreadable'),
        array('a float quoted_amount', 'quoted_amount', 49.99, 'amount_unreadable'),
    );

    $diagnostics = array();
    set_error_handler(function ($no, $message) use (&$diagnostics) {
        $diagnostics[] = $message;

        return true;
    });
    try {
        foreach ($hostileRows as $case) {
            list($what, $column, $value, $expectedReason) = $case;
            $hostile = $row;
            $hostile[$column] = $value;
            $t->eq(
                $what . ' in the stored row is a mismatch',
                $verdictOf($envelope($payment(array())), $hostile, 'test'),
                'mismatch'
            );
            $t->eq(
                $what . ' in the stored row reads as absent',
                $reasonOf($envelope($payment(array())), $hostile, 'test'),
                $expectedReason
            );
        }
    } catch (\Throwable $e) {
        $t->eq('no hostile row shape throws', get_class($e) . ': ' . $e->getMessage(), 'nothing thrown');
    }
    restore_error_handler();

    $t->eq('no hostile row shape raises a PHP diagnostic', $diagnostics, array());

    // --- every client refusal code stops the ladder ---------------------------
    //
    // These are decided by the API client before anything reaches the network,
    // so they all carry status 0, and status 0 otherwise means "transport
    // error, retry". For a refusal it means the opposite: the identical call
    // will fail identically nine more times. INVALID_API_KEY and
    // INVALID_PAYMENT_ID are both reachable from getPayment() on the settle
    // path, and a transient verdict records nothing at all, so misreading them
    // costs 35 hours of retries against a payment nobody is ever told about.
    //
    // Driven off the client's own list rather than a copy of it, so a code
    // added to the client fails here until it is classified.
    foreach (NoHoldPayApi::clientRefusalCodes() as $refusalCode) {
        $refusal = array('ok' => false, 'status' => 0, 'code' => $refusalCode, 'data' => null);
        $t->eq(
            'the client refusal ' . $refusalCode . ' is a configuration fault',
            $verdictOf($refusal, $row, 'test'),
            'config'
        );
        $t->false(
            'the client refusal ' . $refusalCode . ' is not retried',
            NoHoldPayVerify::isRetryable($verdictOf($refusal, $row, 'test'))
        );
        $t->eq(
            'the client refusal ' . $refusalCode . ' names itself in the reason',
            $reasonOf($refusal, $row, 'test'),
            strtolower($refusalCode)
        );
    }

    // A genuine transport failure still carries status 0 and still retries, so
    // the arm above narrowed the status-0 case rather than replacing it.
    $t->eq(
        'a status 0 with no code is still a retryable transport error',
        $verdictOf(array('ok' => false, 'status' => 0, 'code' => null, 'data' => null), $row, 'test'),
        'transient'
    );
    $t->eq(
        'a status 0 with an unrecognised code is still a retryable transport error',
        $reasonOf(array('ok' => false, 'status' => 0, 'code' => 'SOMETHING_ELSE', 'data' => null), $row, 'test'),
        'transport_error'
    );
    // A refusal code arriving with a real HTTP status is still the client's
    // refusal: the code is the authority, not the status.
    $t->eq(
        'a refusal code is classified before the status arms',
        $verdictOf(array('ok' => false, 'status' => 500, 'code' => 'INVALID_API_KEY', 'data' => null), $row, 'test'),
        'config'
    );
};
