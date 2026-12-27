<?php

return function ($t) {
    // A context carrying only the two fields every call needs. Nothing else is
    // pre-seeded, so a case that omits confirmation_type really does omit it -
    // which is the common wire shape, not an edge case.
    $ctx = function (array $over) {
        return array_merge(
            ['event' => 'payment.confirmed', 'quoted_amount' => '49.99'],
            $over
        );
    };

    $FULL = NoHoldPayCredit::OUTCOME_FULL;
    $OVER = NoHoldPayCredit::OUTCOME_OVERPAID;
    $HOLD = NoHoldPayCredit::OUTCOME_MANUAL_REVIEW;

    // ------------------------------------------------------------------
    // The whole decision table. Each row asserts all three money-bearing
    // fields, because a row that got the outcome right and the amount wrong
    // is the failure this class exists to prevent.
    // ------------------------------------------------------------------
    $cases = [
        // --- the confirmation_type allowlist, members ---
        ['an exact confirmation credits the quote', $ctx(['confirmation_type' => 'full']), true, '49.99', $FULL],
        ['a within-tolerance confirmation credits the quote', $ctx(['confirmation_type' => 'tolerance']), true, '49.99', $FULL],
        ['an empty confirmation type credits the quote', $ctx(['confirmation_type' => '']), true, '49.99', $FULL],
        ['an absent confirmation type credits the quote', $ctx([]), true, '49.99', $FULL],
        ['a null confirmation type credits the quote', $ctx(['confirmation_type' => null]), true, '49.99', $FULL],

        // --- the allowlist, everything else. Nothing recorded, ever. ---
        ['a merchant-accepted shortfall records nothing', $ctx(['confirmation_type' => 'manual']), false, null, $HOLD],
        ['a merchant-accepted shortfall on the other settle event records nothing', $ctx(['event' => 'payment.overpaid', 'confirmation_type' => 'manual', 'display_shortfall' => '1 USDT']), false, null, $HOLD],
        ['a plausible-looking unknown kind records nothing', $ctx(['confirmation_type' => 'partial']), false, null, $HOLD],
        ['a future versioned kind records nothing', $ctx(['confirmation_type' => 'partial_settlement_v2']), false, null, $HOLD],
        ['a single space is not the empty string', $ctx(['confirmation_type' => ' ']), false, null, $HOLD],
        ['a tab is not the empty string', $ctx(['confirmation_type' => "\t"]), false, null, $HOLD],
        ['a leading space on an allowed kind records nothing', $ctx(['confirmation_type' => ' full']), false, null, $HOLD],
        ['a trailing space on an allowed kind records nothing', $ctx(['confirmation_type' => 'full ']), false, null, $HOLD],
        ['an allowed kind in title case records nothing', $ctx(['confirmation_type' => 'Full']), false, null, $HOLD],
        ['an allowed kind in upper case records nothing', $ctx(['confirmation_type' => 'FULL']), false, null, $HOLD],
        ['an allowed kind with a suffix records nothing', $ctx(['confirmation_type' => 'tolerance2']), false, null, $HOLD],
        ['a zero-length lookalike with a null byte records nothing', $ctx(['confirmation_type' => "full\0"]), false, null, $HOLD],

        // --- present but not a string. Not read as missing. ---
        ['a boolean false confirmation type records nothing', $ctx(['confirmation_type' => false]), false, null, $HOLD],
        ['a boolean true confirmation type records nothing', $ctx(['confirmation_type' => true]), false, null, $HOLD],
        ['an integer confirmation type records nothing', $ctx(['confirmation_type' => 0]), false, null, $HOLD],
        ['a float confirmation type records nothing', $ctx(['confirmation_type' => 1.0]), false, null, $HOLD],
        ['an array confirmation type records nothing', $ctx(['confirmation_type' => ['kind' => 'manual']]), false, null, $HOLD],
        ['an empty array confirmation type records nothing', $ctx(['confirmation_type' => []]), false, null, $HOLD],

        // --- the overpaid arm ---
        ['an overpaid event credits the quote only', $ctx(['event' => 'payment.overpaid', 'confirmation_type' => 'full']), true, '49.99', $OVER],
        ['an overpaid event with no confirmation type credits the quote', $ctx(['event' => 'payment.overpaid']), true, '49.99', $OVER],
        ['an overpaid event still obeys the allowlist', $ctx(['event' => 'payment.overpaid', 'confirmation_type' => 'manual']), false, null, $HOLD],

        // --- payment.underpaid records nothing, whatever else is true ---
        ['an underpaid event records nothing', $ctx(['event' => 'payment.underpaid']), false, null, $HOLD],
        ['an underpaid event records nothing on a full confirmation', $ctx(['event' => 'payment.underpaid', 'confirmation_type' => 'full']), false, null, $HOLD],
        ['an underpaid event records nothing on a tolerance confirmation', $ctx(['event' => 'payment.underpaid', 'confirmation_type' => 'tolerance']), false, null, $HOLD],
        ['an expired underpaid event records nothing', $ctx(['event' => 'payment.expired_underpaid', 'confirmation_type' => 'full']), false, null, $HOLD],

        // --- every other event is not a settle event ---
        ['a detected event records nothing', $ctx(['event' => 'payment.detected', 'confirmation_type' => 'full']), false, null, $HOLD],
        ['a confirming event records nothing', $ctx(['event' => 'payment.confirming', 'confirmation_type' => 'full']), false, null, $HOLD],
        ['an awaiting event records nothing', $ctx(['event' => 'payment.awaiting', 'confirmation_type' => 'full']), false, null, $HOLD],
        ['a refunded event records nothing', $ctx(['event' => 'payment.refunded', 'confirmation_type' => 'full']), false, null, $HOLD],
        ['a reorged event records nothing', $ctx(['event' => 'payment.expired_reorged', 'confirmation_type' => 'full']), false, null, $HOLD],
        ['a cancelled event records nothing', $ctx(['event' => 'payment.cancelled', 'confirmation_type' => 'full']), false, null, $HOLD],
        ['a failed event records nothing', $ctx(['event' => 'payment.failed', 'confirmation_type' => 'full']), false, null, $HOLD],

        // --- the event is matched exactly, and it is the routing fact ---
        ['an empty event records nothing', $ctx(['event' => '', 'confirmation_type' => 'full']), false, null, $HOLD],
        ['an absent event records nothing', ['quoted_amount' => '49.99', 'confirmation_type' => 'full'], false, null, $HOLD],
        ['a null event records nothing', $ctx(['event' => null, 'confirmation_type' => 'full']), false, null, $HOLD],
        ['an array event records nothing', $ctx(['event' => ['payment.confirmed'], 'confirmation_type' => 'full']), false, null, $HOLD],
        ['a trailing space on the settle event records nothing', $ctx(['event' => 'payment.confirmed ', 'confirmation_type' => 'full']), false, null, $HOLD],
        ['an upper-case settle event records nothing', $ctx(['event' => 'PAYMENT.CONFIRMED', 'confirmation_type' => 'full']), false, null, $HOLD],
        ['a bare status value is not an event', $ctx(['event' => 'confirmed', 'confirmation_type' => 'full']), false, null, $HOLD],

        // --- a status field can never route. Only the event does. ---
        ['a confirmed status on a non-settle event records nothing', $ctx(['event' => 'payment.underpaid', 'status' => 'confirmed']), false, null, $HOLD],

        // --- the quote ---
        ['a canonical quote is credited verbatim', $ctx(['confirmation_type' => 'full']), true, '49.99', $FULL],
        ['a full-scale quote is credited normalised', $ctx(['quoted_amount' => '49.99000000']), true, '49.99', $FULL],
        ['a float quote is credited normalised', $ctx(['quoted_amount' => 49.99]), true, '49.99', $FULL],
        ['an integer quote is credited normalised', $ctx(['quoted_amount' => 50]), true, '50', $FULL],
        ['a quote at the smallest tracked unit is credited', $ctx(['quoted_amount' => '0.00000001']), true, '0.00000001', $FULL],
        ['a quote in a three-decimal currency is credited', $ctx(['quoted_amount' => '1.505']), true, '1.505', $FULL],
        ['a quote in a zero-decimal currency is credited', $ctx(['quoted_amount' => '5000']), true, '5000', $FULL],
        ['a missing quote records nothing', ['event' => 'payment.confirmed', 'confirmation_type' => 'full'], false, null, $HOLD],
        ['a null quote records nothing', $ctx(['quoted_amount' => null]), false, null, $HOLD],
        ['an empty quote records nothing', $ctx(['quoted_amount' => '']), false, null, $HOLD],
        ['a non-numeric quote records nothing', $ctx(['quoted_amount' => 'abc']), false, null, $HOLD],
        ['a negative quote records nothing', $ctx(['quoted_amount' => '-49.99']), false, null, $HOLD],
        ['an array quote records nothing', $ctx(['quoted_amount' => ['49.99']]), false, null, $HOLD],
        ['a boolean quote records nothing', $ctx(['quoted_amount' => true]), false, null, $HOLD],
        ['a quote with a thousands separator records nothing', $ctx(['quoted_amount' => '1,049.99']), false, null, $HOLD],
        ['a quote in exponent notation records nothing', $ctx(['quoted_amount' => '4.999e1']), false, null, $HOLD],
        ['a zero quote records nothing', $ctx(['quoted_amount' => '0']), false, null, $HOLD],
        ['a full-scale zero quote records nothing', $ctx(['quoted_amount' => '0.00000000']), false, null, $HOLD],
        ['a quote below the smallest tracked unit records nothing', $ctx(['quoted_amount' => '0.000000001']), false, null, $HOLD],
        ['a zero quote on an overpaid event records nothing', $ctx(['event' => 'payment.overpaid', 'quoted_amount' => '0']), false, null, $HOLD],

        // --- the platform fee is never netted out of what is recorded ---
        ['a fee alongside the quote does not reduce the credit', $ctx(['confirmation_type' => 'full', 'fee_amount' => '0.25']), true, '49.99', $FULL],
        ['a fee larger than the quote does not reduce the credit', $ctx(['confirmation_type' => 'full', 'fee_amount' => '999.00']), true, '49.99', $FULL],
        ['a fee on the overpaid arm does not reduce the credit', $ctx(['event' => 'payment.overpaid', 'fee_amount' => '0.25']), true, '49.99', $OVER],

        // --- the amount received never becomes the amount credited ---
        ['an overpaid event ignores the fiat amount on the payment', $ctx(['event' => 'payment.overpaid', 'fiat_amount' => '75.00', 'display_amount_received' => '0.00200000 BTC']), true, '49.99', $OVER],
        ['a confirmed event ignores the fiat amount on the payment', $ctx(['confirmation_type' => 'full', 'fiat_amount' => '75.00']), true, '49.99', $FULL],
    ];

    foreach ($cases as $case) {
        list($label, $context, $credit, $amount, $outcome) = $case;
        $result = NoHoldPayCredit::resolve($context);
        $t->eq($label . ' [credit]', $result['credit'], $credit);
        $t->eq($label . ' [amount]', $result['amount'], $amount);
        $t->eq($label . ' [outcome]', $result['outcome'], $outcome);
    }

    // ------------------------------------------------------------------
    // Properties that must hold across the whole table, asserted as one
    // sweep so a row added later cannot quietly break them.
    // ------------------------------------------------------------------
    $shapeOk = true;
    $holdNeverCredits = true;
    $creditAlwaysExplicit = true;
    $noteAlwaysUseful = true;

    foreach ($cases as $case) {
        $result = NoHoldPayCredit::resolve($case[1]);

        if (array_keys($result) !== ['credit', 'amount', 'outcome', 'note']) {
            $shapeOk = false;
        }
        if (!is_bool($result['credit']) || !is_string($result['outcome']) || !is_string($result['note'])) {
            $shapeOk = false;
        }
        if ($result['outcome'] === NoHoldPayCredit::OUTCOME_MANUAL_REVIEW
            && ($result['credit'] !== false || $result['amount'] !== null)
        ) {
            $holdNeverCredits = false;
        }
        // An empty amount is read downstream as "whatever is owed right now",
        // which is exactly the sentinel this class refuses to emit.
        if ($result['credit'] === true
            && (!is_string($result['amount']) || $result['amount'] === '' || $result['amount'] === '0')
        ) {
            $creditAlwaysExplicit = false;
        }
        if ($result['note'] === '' || strpos($result['note'], 'NoHoldPay') !== 0) {
            $noteAlwaysUseful = false;
        }
    }

    $t->true('every result carries exactly the four documented keys', $shapeOk);
    $t->true('a manual-review outcome never credits and never names an amount', $holdNeverCredits);
    $t->true('a crediting outcome always names an explicit non-zero amount', $creditAlwaysExplicit);
    $t->true('every outcome carries a merchant-facing note', $noteAlwaysUseful);

    // ------------------------------------------------------------------
    // The overpaid arm credits the quote and NOT what arrived. Asserted on
    // its own because it is the one place a reasonable-looking amount
    // comparison would silently turn a surplus into store credit.
    // ------------------------------------------------------------------
    $overpaid = NoHoldPayCredit::resolve([
        'event' => 'payment.overpaid',
        'quoted_amount' => '49.99',
        'confirmation_type' => 'full',
        'fiat_amount' => '61.20',
        'amount_received' => '13300',
        'display_overpaid_amount' => '0.00002400 BTC',
    ]);
    $t->eq('the overpaid credit is the quote', $overpaid['amount'], '49.99');
    $t->true('the overpaid credit is not the fiat amount on the payment', $overpaid['amount'] !== '61.20');
    $t->true('the overpaid note explains that the surplus was not credited', strpos($overpaid['note'], 'surplus') !== false);
    $t->true('the overpaid note names the surplus in display units', strpos($overpaid['note'], '0.00002400 BTC') !== false);
    $t->true('the overpaid note never prints a smallest-unit figure', strpos($overpaid['note'], '13300') === false);
    $t->true('the overpaid note omits a received figure with no companion', strpos($overpaid['note'], 'Received') === false);

    // ------------------------------------------------------------------
    // Notes. These carry the reason a merchant has to act on, so they are
    // asserted rather than left to inspection.
    // ------------------------------------------------------------------
    $manual = NoHoldPayCredit::resolve([
        'event' => 'payment.confirmed',
        'quoted_amount' => '49.99',
        'confirmation_type' => 'manual',
        'display_shortfall' => '0.00000400 BTC',
    ]);
    $t->true('the unrecognised-kind note names the kind', strpos($manual['note'], 'manual') !== false);
    $t->true('the unrecognised-kind note says the order was not marked paid', strpos($manual['note'], 'NOT marked paid') !== false);
    $t->true('the unrecognised-kind note names the shortfall in display units', strpos($manual['note'], '0.00000400 BTC') !== false);

    // A wire value that is not a plain label is replaced, not carried into a
    // sentence that also ends up in logs and mail where nothing escapes it.
    $injected = NoHoldPayCredit::resolve([
        'event' => 'payment.confirmed',
        'quoted_amount' => '49.99',
        'confirmation_type' => '<script>alert(1)</script>',
    ]);
    $t->true('an unprintable confirmation kind is replaced in the note', strpos($injected['note'], '<script>') === false);
    $t->true('an unprintable confirmation kind is reported as unrecognised', strpos($injected['note'], 'unrecognised') !== false);

    $injectedEvent = NoHoldPayCredit::resolve([
        'event' => 'payment.<b>confirmed</b>',
        'quoted_amount' => '49.99',
    ]);
    $t->true('an unprintable event is replaced in the note', strpos($injectedEvent['note'], '<b>') === false);

    // The display companion is the only figure that may be printed. When it is
    // absent the figure is omitted entirely - there is no fallback to the raw
    // field, which is a smallest-unit integer.
    $rawOnly = NoHoldPayCredit::resolve([
        'event' => 'payment.confirmed',
        'quoted_amount' => '49.99',
        'confirmation_type' => 'full',
        'amount_received' => '13300',
        'shortfall' => '400',
    ]);
    $t->true('a raw received figure is never printed', strpos($rawOnly['note'], '13300') === false);
    $t->true('a raw shortfall figure is never printed', strpos($rawOnly['note'], '400') === false);
    $t->true('a note with no display companion still reads as a sentence', substr($rawOnly['note'], -1) === '.');

    $withCompanion = NoHoldPayCredit::resolve([
        'event' => 'payment.confirmed',
        'quoted_amount' => '49.99',
        'confirmation_type' => 'full',
        'display_amount_received' => '0.00013300 BTC',
    ]);
    $t->true('a display companion is printed', strpos($withCompanion['note'], '0.00013300 BTC') !== false);

    // A non-scalar display value must not reach a string cast: the conversion
    // notice would print into the response body the platform parses.
    $nestedCompanion = NoHoldPayCredit::resolve([
        'event' => 'payment.confirmed',
        'quoted_amount' => '49.99',
        'confirmation_type' => 'full',
        'display_amount_received' => ['0.00013300 BTC'],
    ]);
    $t->true('a nested display value is skipped rather than cast', strpos($nestedCompanion['note'], 'Received') === false);

    $tolerance = NoHoldPayCredit::resolve([
        'event' => 'payment.confirmed',
        'quoted_amount' => '49.99',
        'confirmation_type' => 'tolerance',
    ]);
    $exact = NoHoldPayCredit::resolve([
        'event' => 'payment.confirmed',
        'quoted_amount' => '49.99',
        'confirmation_type' => 'full',
    ]);
    $t->true('the tolerance note says a shortfall was absorbed', strpos($tolerance['note'], 'tolerance') !== false);
    $t->true('the exact note does not claim a shortfall was absorbed', strpos($exact['note'], 'tolerance') === false);
    $t->eq('a tolerance settlement credits the same amount as an exact one', $tolerance['amount'], $exact['amount']);

    $underpaid = NoHoldPayCredit::resolve([
        'event' => 'payment.underpaid',
        'quoted_amount' => '49.99',
        'confirmation_type' => 'full',
        'display_shortfall' => '0.00000400 BTC',
    ]);
    $t->true('the underpaid note says the order was left unpaid', strpos($underpaid['note'], 'left unpaid') !== false);
    $t->true('the underpaid note names the shortfall in display units', strpos($underpaid['note'], '0.00000400 BTC') !== false);
    $t->null('the underpaid arm names no amount at all', $underpaid['amount']);

    $noQuote = NoHoldPayCredit::resolve(['event' => 'payment.confirmed']);
    $zeroQuote = NoHoldPayCredit::resolve(['event' => 'payment.confirmed', 'quoted_amount' => '0']);
    $t->true('the missing-quote note asks for manual review', strpos($noQuote['note'], 'manual review') !== false);
    $t->true('the zero-quote note says the quote is zero', strpos($zeroQuote['note'], 'zero') !== false);

    // ------------------------------------------------------------------
    // The outcome vocabulary is exactly three values, and they are the
    // strings the rest of the module branches on.
    // ------------------------------------------------------------------
    $t->eq('the crediting outcome is spelled FULL', NoHoldPayCredit::OUTCOME_FULL, 'FULL');
    $t->eq('the surplus outcome is spelled OVERPAID', NoHoldPayCredit::OUTCOME_OVERPAID, 'OVERPAID');
    $t->eq('the holding outcome is spelled MANUAL_REVIEW', NoHoldPayCredit::OUTCOME_MANUAL_REVIEW, 'MANUAL_REVIEW');

    // resolve() is pure: the same context answers the same way, and the array
    // handed in is not modified.
    $stable = ['event' => 'payment.confirmed', 'quoted_amount' => '49.99', 'confirmation_type' => 'full'];
    $before = $stable;
    $first = NoHoldPayCredit::resolve($stable);
    $second = NoHoldPayCredit::resolve($stable);
    $t->eq('resolve answers identically for an identical context', $first, $second);
    $t->eq('resolve does not mutate the context it was handed', $stable, $before);

    // ------------------------------------------------------------------
    // A stray byte in a routed value.
    //
    // label() is the only thing between a payload value and an order note, a
    // mail body and a log line, none of which escape anything and all of which
    // a human reads while deciding what to do about money. Anchored ^...$ it
    // returned "tolerance\n" verbatim, because PCRE's $ also matches before a
    // final newline.
    // ------------------------------------------------------------------
    $newlineEvent = NoHoldPayCredit::resolve(['event' => "payment.confirmed\n", 'quoted_amount' => '49.99']);
    $t->false('an event with a trailing newline does not settle', $newlineEvent['credit']);
    $t->true('an event with a trailing newline puts no newline in the note', strpos($newlineEvent['note'], "\n") === false);
    $t->true('an event with a trailing newline is named unrecognised', strpos($newlineEvent['note'], NoHoldPayCredit::UNRECOGNISED) !== false);

    $newlineType = NoHoldPayCredit::resolve($ctx(['confirmation_type' => "full\n"]));
    $t->false('a confirmation type with a trailing newline does not settle', $newlineType['credit']);
    $t->true('a confirmation type with a trailing newline puts no newline in the note', strpos($newlineType['note'], "\n") === false);

    // The quote is the figure written into the append-only ledger. Before the
    // anchor was fixed this answered credit true with the newline still inside
    // the amount on a host without bcmath, and threw a ValueError on one with.
    $newlineQuote = NoHoldPayCredit::resolve($ctx(['quoted_amount' => "49.99\n"]));
    $t->false('a quote with a trailing newline does not settle', $newlineQuote['credit']);
    $t->null('a quote with a trailing newline records no amount', $newlineQuote['amount']);
    $t->eq('a quote with a trailing newline holds for a human', $newlineQuote['outcome'], $HOLD);

    // ------------------------------------------------------------------
    // Display companions are merchant-facing money, so the wire read is as
    // strict as the one in the verification layer. (string) on a float is
    // governed by the precision ini setting, and (string) true is '1', which
    // reads as a perfectly plausible figure. Both are omitted instead, which is
    // already what an absent companion requires.
    // ------------------------------------------------------------------
    $floatFigure = NoHoldPayCredit::resolve($ctx(['display_amount_received' => 0.1 + 0.2]));
    $t->true('a float display figure is omitted rather than cast', strpos($floatFigure['note'], 'Received') === false);
    $boolFigure = NoHoldPayCredit::resolve($ctx(['display_overpaid_amount' => true]));
    $t->true('a boolean display figure is omitted rather than rendered as 1', strpos($boolFigure['note'], 'Surplus') === false);
    $stringFigure = NoHoldPayCredit::resolve($ctx(['display_amount_received' => '0.00013300 BTC']));
    $t->true('a string display figure is still rendered', strpos($stringFigure['note'], 'Received: 0.00013300 BTC') !== false);
    $intFigure = NoHoldPayCredit::resolve($ctx(['display_shortfall' => 3]));
    $t->true('an integer display figure is still rendered', strpos($intFigure['note'], 'Short by: 3') !== false);
    $t->true('a float display figure does not settle differently', $floatFigure['credit']);

    // The caption is the shared one, not a local literal. A merchant can meet
    // this note and the back-office panel for the same payment on the same
    // screen in the same request, and this arm used to caption the shortfall
    // differently from the other two renderers, which reads as two facts rather
    // than one figure. Asserted against the shared table rather than against
    // the string, so the pin cannot survive the table moving on.
    $shortfallCaption = NoHoldPayEvents::figureCaptions(['display_shortfall'])['display_shortfall'];
    $t->true(
        'the shortfall caption comes from the shared table',
        strpos($intFigure['note'], $shortfallCaption . ': 3') !== false
    );
    $t->true(
        'the webhook note captions the same figure the same way',
        strpos(NoHoldPaySettle::displayFigures(['display_shortfall' => '3']), $shortfallCaption . ': 3') !== false
    );
    $t->true(
        'and so does the back-office panel',
        isset(NoHoldPaySurfaces::displayFigures(['display_shortfall' => '3'])[$shortfallCaption])
    );

    $boolEvent = NoHoldPayCredit::resolve(['event' => true, 'quoted_amount' => '49.99']);
    $t->false('a boolean event does not settle', $boolEvent['credit']);
    $t->true('a boolean event is named unrecognised rather than 1', strpos($boolEvent['note'], NoHoldPayCredit::UNRECOGNISED) !== false);
    $floatEvent = NoHoldPayCredit::resolve(['event' => 1.0, 'quoted_amount' => '49.99']);
    $t->false('a float event does not settle', $floatEvent['credit']);
    $t->true('a float event is named unrecognised rather than 1', strpos($floatEvent['note'], NoHoldPayCredit::UNRECOGNISED) !== false);
};
