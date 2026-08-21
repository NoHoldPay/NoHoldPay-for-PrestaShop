<?php

return function ($t) {
    // Built from bytes rather than written literally: the source is ASCII-only,
    // and a gate enforces it. These are U+00E9 (2 bytes), U+20AC (3 bytes) and
    // U+1F4B0 (4 bytes), so every multibyte width is exercised.
    $two = "\xC3\xA9";
    $three = "\xE2\x82\xAC";
    $four = "\xF0\x9F\x92\xB0";

    // ------------------------------------------------------------------
    // routeFor - all thirteen events, and nothing else exists
    // ------------------------------------------------------------------
    $routeCases = [
        ['awaiting is recognised and deliberately silent', 'payment.awaiting', NoHoldPayEvents::ACTION_IGNORE],
        ['detected moves the order forward without money', 'payment.detected', NoHoldPayEvents::ACTION_PROGRESS],
        ['confirming moves the order forward without money', 'payment.confirming', NoHoldPayEvents::ACTION_PROGRESS],
        ['confirmed is the credit arm', 'payment.confirmed', NoHoldPayEvents::ACTION_SETTLE],
        ['overpaid has its own credit arm', 'payment.overpaid', NoHoldPayEvents::ACTION_SETTLE_OVERPAID],
        ['underpaid records nothing', 'payment.underpaid', NoHoldPayEvents::ACTION_UNDERPAID],
        ['expired_underpaid lands on the same arm as underpaid', 'payment.expired_underpaid', NoHoldPayEvents::ACTION_UNDERPAID],
        ['expired has its own arm because it is not terminal', 'payment.expired', NoHoldPayEvents::ACTION_EXPIRED],
        ['cancelled is terminal', 'payment.cancelled', NoHoldPayEvents::ACTION_TERMINAL],
        ['failed is terminal', 'payment.failed', NoHoldPayEvents::ACTION_TERMINAL],
        ['refund_requested is a note and nothing more', 'payment.refund_requested', NoHoldPayEvents::ACTION_NOTE],
        ['refunded has its own arm, it may move a paid order', 'payment.refunded', NoHoldPayEvents::ACTION_REFUND],
        ['expired_reorged is the reversal arm', 'payment.expired_reorged', NoHoldPayEvents::ACTION_REVERSAL],
    ];
    foreach ($routeCases as $case) {
        list($label, $event, $expected) = $case;
        $t->eq($label, NoHoldPayEvents::routeFor($event), $expected);
    }

    // ------------------------------------------------------------------
    // routeFor - everything that is not one of the thirteen
    //
    // null, not ACTION_IGNORE. An unrecognised event is a platform we have not
    // caught up with and the caller has to record it; a recognised one we
    // choose to skip is a different fact and must not wear the same answer.
    // ------------------------------------------------------------------
    $unknownCases = [
        ['an event we have never heard of routes nowhere', 'payment.teleported'],
        ['the empty string routes nowhere', ''],
        ['null routes nowhere', null],
        ['the right suffix on the wrong prefix routes nowhere', 'order.confirmed'],
        ['a bare status word routes nowhere', 'confirmed'],
        ['an uppercased event routes nowhere', 'PAYMENT.CONFIRMED'],
        ['a trailing space defeats the lookup rather than being trimmed into it', 'payment.confirmed '],
        ['a leading space defeats the lookup', ' payment.confirmed'],
        ['an array routes nowhere instead of being cast', []],
        ['an integer routes nowhere', 7],
        ['a boolean routes nowhere', true],
        ['a float routes nowhere', 1.5],
    ];
    foreach ($unknownCases as $case) {
        list($label, $event) = $case;
        $t->null($label, NoHoldPayEvents::routeFor($event));
    }

    $t->true(
        'an unrecognised event is distinguishable from a recognised silent one',
        NoHoldPayEvents::routeFor('payment.teleported') === null
            && NoHoldPayEvents::routeFor('payment.awaiting') === NoHoldPayEvents::ACTION_IGNORE
    );

    // ------------------------------------------------------------------
    // isKnown
    // ------------------------------------------------------------------
    $t->true('isKnown accepts the credit event', NoHoldPayEvents::isKnown('payment.confirmed'));
    $t->true('isKnown accepts the silent event', NoHoldPayEvents::isKnown('payment.awaiting'));
    $t->false('isKnown rejects an invented event', NoHoldPayEvents::isKnown('payment.settled'));
    $t->false('isKnown rejects the empty string', NoHoldPayEvents::isKnown(''));
    $t->false('isKnown rejects null', NoHoldPayEvents::isKnown(null));
    $t->false('isKnown rejects an array without casting it', NoHoldPayEvents::isKnown(['payment.confirmed']));
    $t->false('isKnown rejects the wrong prefix', NoHoldPayEvents::isKnown('order.confirmed'));

    $known = NoHoldPayEvents::known();
    $t->eq('the platform emits exactly thirteen events', count($known), 13);
    $t->eq('the event list has no duplicates', count(array_unique($known)), 13);

    $everyKnownRoutes = true;
    foreach ($known as $event) {
        if (NoHoldPayEvents::routeFor($event) === null || !NoHoldPayEvents::isKnown($event)) {
            $everyKnownRoutes = false;
        }
    }
    $t->true('every listed event has an action', $everyKnownRoutes);

    // ------------------------------------------------------------------
    // The overpaid trap
    //
    // A real overpaid envelope. data.status is "confirmed", which is exactly
    // what makes a status-keyed switch credit the order twice.
    // ------------------------------------------------------------------
    $overpaidEnvelope = [
        'id' => 'evt_7f3a',
        'event' => 'payment.overpaid',
        'data' => [
            'payment_id' => 'pay_123',
            'status' => 'confirmed',
            'display_overpaid_amount' => '0.00021 BTC',
        ],
    ];

    $t->eq(
        'an overpaid envelope routes on its event, not on the confirmed status it carries',
        NoHoldPayEvents::routeFor($overpaidEnvelope['event']),
        NoHoldPayEvents::ACTION_SETTLE_OVERPAID
    );
    $t->true(
        'an overpaid envelope never reaches the plain credit arm',
        NoHoldPayEvents::routeFor($overpaidEnvelope['event']) !== NoHoldPayEvents::ACTION_SETTLE
    );
    $t->eq(
        'the status that same envelope carries would have reached the credit arm',
        NoHoldPayEvents::routeFor('payment.' . $overpaidEnvelope['data']['status']),
        NoHoldPayEvents::ACTION_SETTLE
    );
    $t->eq(
        'an overpaid envelope persists its own status, never the one it carries',
        NoHoldPayEvents::terminalStatusFor($overpaidEnvelope['event']),
        'overpaid'
    );

    $settleArms = 0;
    $overpaidArms = 0;
    $settleClass = 0;
    foreach ($known as $event) {
        $action = NoHoldPayEvents::routeFor($event);
        if ($action === NoHoldPayEvents::ACTION_SETTLE) {
            ++$settleArms;
        }
        if ($action === NoHoldPayEvents::ACTION_SETTLE_OVERPAID) {
            ++$overpaidArms;
        }
        if (NoHoldPayEvents::isSettleClass($event)) {
            ++$settleClass;
        }
    }
    $t->eq('exactly one event reaches the plain credit arm', $settleArms, 1);
    $t->eq('exactly one event reaches the overpaid arm', $overpaidArms, 1);
    $t->eq('exactly two events move money at all', $settleClass, 2);
    $t->true(
        'the two credit arms are different values, so one cannot be mistaken for the other',
        NoHoldPayEvents::ACTION_SETTLE !== NoHoldPayEvents::ACTION_SETTLE_OVERPAID
    );

    // ------------------------------------------------------------------
    // isSettleClass
    // ------------------------------------------------------------------
    $t->true('confirmed moves money', NoHoldPayEvents::isSettleClass('payment.confirmed'));
    $t->true('overpaid moves money', NoHoldPayEvents::isSettleClass('payment.overpaid'));
    $t->false('underpaid moves no money', NoHoldPayEvents::isSettleClass('payment.underpaid'));
    $t->false('expired_underpaid moves no money', NoHoldPayEvents::isSettleClass('payment.expired_underpaid'));
    $t->false('a reversal moves no money, it escalates', NoHoldPayEvents::isSettleClass('payment.expired_reorged'));
    $t->false('a refund moves no money, we never unwind', NoHoldPayEvents::isSettleClass('payment.refunded'));
    $t->false('detected moves no money', NoHoldPayEvents::isSettleClass('payment.detected'));
    $t->false('an unknown event moves no money', NoHoldPayEvents::isSettleClass('payment.teleported'));
    $t->false('null moves no money', NoHoldPayEvents::isSettleClass(null));
    $t->false('a bare confirmed status moves no money', NoHoldPayEvents::isSettleClass('confirmed'));

    // ------------------------------------------------------------------
    // terminalStatusFor
    //
    // Terminal is a fund-safety decision in both directions. Too early and the
    // reuse predicate hands the buyer a second payment while the first is still
    // live; too late and a dead checkout is offered back to them.
    // ------------------------------------------------------------------
    $terminalCases = [
        ['confirmed closes the payment out', 'payment.confirmed', 'confirmed'],
        ['overpaid closes it out under its own name', 'payment.overpaid', 'overpaid'],
        ['cancelled closes it out', 'payment.cancelled', 'cancelled'],
        ['failed closes it out', 'payment.failed', 'failed'],
        ['refunded closes it out', 'payment.refunded', 'refunded'],
        ['expired_reorged closes it out', 'payment.expired_reorged', 'expired_reorged'],
    ];
    foreach ($terminalCases as $case) {
        list($label, $event, $expected) = $case;
        $t->eq($label, NoHoldPayEvents::terminalStatusFor($event), $expected);
    }

    $nonTerminalCases = [
        ['awaiting is not terminal', 'payment.awaiting'],
        ['detected is not terminal', 'payment.detected'],
        ['confirming is not terminal', 'payment.confirming'],
        ['underpaid is not terminal, a top-up can still confirm it', 'payment.underpaid'],
        ['expired_underpaid is not terminal', 'payment.expired_underpaid'],
        ['expired is not terminal, late grace can revive it', 'payment.expired'],
        ['refund_requested is not terminal, nothing has happened yet', 'payment.refund_requested'],
        ['an unknown event is not terminal', 'payment.teleported'],
        ['the empty string is not terminal', ''],
        ['null is not terminal', null],
        ['an array is not terminal and is not cast', []],
    ];
    foreach ($nonTerminalCases as $case) {
        list($label, $event) = $case;
        $t->null($label, NoHoldPayEvents::terminalStatusFor($event));
    }

    $t->true(
        'no terminal status is the empty string, which would read as reusable',
        NoHoldPayEvents::terminalStatusFor('payment.cancelled') !== ''
            && NoHoldPayEvents::terminalStatusFor('payment.failed') !== ''
    );

    // ------------------------------------------------------------------
    // maySupersedeSettledOrder
    // ------------------------------------------------------------------
    $t->true('a refund may move an order that was already paid', NoHoldPayEvents::maySupersedeSettledOrder('payment.refunded'));
    $t->true('a reorg may move an order that was already paid', NoHoldPayEvents::maySupersedeSettledOrder('payment.expired_reorged'));
    $t->false('a late expiry may not cancel a paid order', NoHoldPayEvents::maySupersedeSettledOrder('payment.expired'));
    $t->false('a late cancellation may not cancel a paid order', NoHoldPayEvents::maySupersedeSettledOrder('payment.cancelled'));
    $t->false('a late failure may not touch a paid order', NoHoldPayEvents::maySupersedeSettledOrder('payment.failed'));
    $t->false('a late underpayment may not touch a paid order', NoHoldPayEvents::maySupersedeSettledOrder('payment.underpaid'));
    $t->false('an unknown event may not touch a paid order', NoHoldPayEvents::maySupersedeSettledOrder('payment.teleported'));
    $t->false('null may not touch a paid order', NoHoldPayEvents::maySupersedeSettledOrder(null));

    // ------------------------------------------------------------------
    // recordsNote
    // ------------------------------------------------------------------
    $t->false('awaiting leaves no note, it restates the redirect', NoHoldPayEvents::recordsNote('payment.awaiting'));
    $t->true('a repeated detected still leaves the trail visible', NoHoldPayEvents::recordsNote('payment.detected'));
    $t->true('a repeated underpaid still leaves the shortfall visible', NoHoldPayEvents::recordsNote('payment.underpaid'));
    $t->true('a refund request is recorded', NoHoldPayEvents::recordsNote('payment.refund_requested'));
    $t->false('an unknown event has no routed note', NoHoldPayEvents::recordsNote('payment.teleported'));

    // ------------------------------------------------------------------
    // wireString - the cap
    //
    // The boundary row is the regression: capping exactly where a character
    // ends must keep that character. Walking back unconditionally drops it,
    // which is the bug the sibling module shipped.
    // ------------------------------------------------------------------
    $t->eq('an ascii string under budget is returned unchanged', NoHoldPayEvents::wireString('hello', 200), 'hello');
    $t->eq('an ascii string is cut at the byte budget', NoHoldPayEvents::wireString('hello', 3), 'hel');
    $t->eq('a budget equal to the length cuts nothing', NoHoldPayEvents::wireString('hello', 5), 'hello');
    $t->eq(
        'a cut landing exactly where a two-byte character ends keeps that character',
        NoHoldPayEvents::wireString($two . $two, 2),
        $two
    );
    $t->eq(
        'a cut landing inside a two-byte character drops it whole',
        NoHoldPayEvents::wireString($two . $two, 3),
        $two
    );
    $t->eq(
        'a budget that fits both two-byte characters keeps both',
        NoHoldPayEvents::wireString($two . $two, 4),
        $two . $two
    );
    $t->eq(
        'a cut landing exactly where a three-byte character ends keeps that character',
        NoHoldPayEvents::wireString($three . $three, 3),
        $three
    );
    $t->eq(
        'a cut one byte into a three-byte character drops it whole',
        NoHoldPayEvents::wireString($three . $three, 4),
        $three
    );
    $t->eq(
        'a cut two bytes into a three-byte character drops it whole',
        NoHoldPayEvents::wireString($three . $three, 5),
        $three
    );
    $t->eq(
        'a cut landing exactly after ascii keeps the ascii and drops the character that follows',
        NoHoldPayEvents::wireString('ab' . $two, 2),
        'ab'
    );
    $t->eq(
        'a four-byte character that does not fit is dropped whole',
        NoHoldPayEvents::wireString('a' . $four, 4),
        'a'
    );
    $t->eq(
        'a four-byte character that fits exactly is kept',
        NoHoldPayEvents::wireString('a' . $four, 5),
        'a' . $four
    );
    $t->eq(
        'a budget smaller than the only character yields nothing rather than half a character',
        NoHoldPayEvents::wireString($four, 3),
        ''
    );
    $t->eq('a four-byte character passes through untouched', NoHoldPayEvents::wireString($four, 200), $four);
    $t->eq(
        'the cap counts bytes, not characters',
        strlen(NoHoldPayEvents::wireString($three . $three . $three, 7)),
        6
    );

    // ------------------------------------------------------------------
    // wireString - control characters and whitespace
    // ------------------------------------------------------------------
    $t->eq('a newline becomes a space so the words stay apart', NoHoldPayEvents::wireString("line1\nline2", 200), 'line1 line2');
    $t->eq('a carriage return and newline pair collapse to one space', NoHoldPayEvents::wireString("line1\r\nline2", 200), 'line1 line2');
    $t->eq('a NUL becomes a space rather than truncating the value', NoHoldPayEvents::wireString("a\x00b", 200), 'a b');
    $t->eq('a tab becomes a space', NoHoldPayEvents::wireString("a\tb", 200), 'a b');
    $t->eq('a DEL byte becomes a space', NoHoldPayEvents::wireString("a\x7Fb", 200), 'a b');
    $t->eq('a two-byte C1 control becomes a single space', NoHoldPayEvents::wireString("a\xC2\x85b", 200), 'a b');
    $t->eq('leading and trailing whitespace is trimmed', NoHoldPayEvents::wireString('  padded  ', 200), 'padded');
    $t->eq('leading control bytes are trimmed away', NoHoldPayEvents::wireString("\n\n\tx", 200), 'x');
    $t->eq('a run of controls collapses to one space', NoHoldPayEvents::wireString("a\n\r\t \x00b", 200), 'a b');
    $t->eq('a value that is only whitespace yields nothing', NoHoldPayEvents::wireString("\n\t  ", 200), '');
    $t->eq('a value that is only controls yields nothing', NoHoldPayEvents::wireString("\x00\x01\x02", 200), '');
    $t->eq(
        'a control folded to a space is trimmed off the end after the cut',
        NoHoldPayEvents::wireString("ab\ncd", 3),
        'ab'
    );

    // ------------------------------------------------------------------
    // wireString - invalid UTF-8
    //
    // Scrubbed, not rejected: one bad byte in a store name should cost that
    // byte, not the whole note. Overlongs and surrogate halves go too, because
    // utf8mb4 refuses them and the write would fail where nobody is watching.
    // ------------------------------------------------------------------
    $t->eq('a byte that can never appear in UTF-8 is dropped', NoHoldPayEvents::wireString("a\xFFb", 200), 'ab');
    $t->eq('a lone continuation byte is dropped', NoHoldPayEvents::wireString("a\x80b", 200), 'ab');
    $t->eq('a truncated sequence at the end is dropped', NoHoldPayEvents::wireString("a\xC3", 200), 'a');
    $t->eq('a sequence missing its last byte is dropped', NoHoldPayEvents::wireString("a\xE2\x82b", 200), 'ab');
    $t->eq('an overlong two-byte encoding is dropped', NoHoldPayEvents::wireString("\xC0\xAF", 200), '');
    $t->eq('an overlong three-byte encoding is dropped', NoHoldPayEvents::wireString("\xE0\x80\xAF", 200), '');
    $t->eq('a surrogate half is dropped', NoHoldPayEvents::wireString("a\xED\xA0\x80b", 200), 'ab');
    $t->eq('a code point past the Unicode range is dropped', NoHoldPayEvents::wireString("a\xF5\x80\x80\x80b", 200), 'ab');
    $t->eq('a valid sequence after an invalid byte survives', NoHoldPayEvents::wireString("\xFF" . $three, 200), $three);

    // ------------------------------------------------------------------
    // wireString - inputs that are not strings, and budgets that are not sane
    // ------------------------------------------------------------------
    $t->eq('an integer is cast', NoHoldPayEvents::wireString(42, 200), '42');
    $t->eq('a float is cast', NoHoldPayEvents::wireString(1.5, 200), '1.5');
    $t->eq('true casts to one', NoHoldPayEvents::wireString(true, 200), '1');
    $t->eq('false casts to nothing', NoHoldPayEvents::wireString(false, 200), '');
    $t->eq('null yields nothing rather than raising a conversion notice', NoHoldPayEvents::wireString(null, 200), '');
    $t->eq('an array yields nothing rather than a fatal cast', NoHoldPayEvents::wireString(['a'], 200), '');
    $t->eq('an object yields nothing', NoHoldPayEvents::wireString((object) ['a' => 1], 200), '');
    $t->eq('the empty string yields the empty string', NoHoldPayEvents::wireString('', 200), '');
    $t->eq('a zero budget yields nothing', NoHoldPayEvents::wireString('abc', 0), '');
    $t->eq('a negative budget yields nothing', NoHoldPayEvents::wireString('abc', -5), '');
    $t->eq('a numeric-string budget is honoured', NoHoldPayEvents::wireString('abcdef', '3'), 'abc');
    $t->eq('a fractional budget truncates rather than rounding up', NoHoldPayEvents::wireString('abcdef', 3.9), 'abc');
    $t->eq('a null budget yields nothing', NoHoldPayEvents::wireString('abc', null), '');

    // ------------------------------------------------------------------
    // payloadString
    // ------------------------------------------------------------------
    $t->eq('a present scalar is read', NoHoldPayEvents::payloadString(['coin_symbol' => 'BTC'], 'coin_symbol', 32), 'BTC');
    $t->eq('an absent key reads as nothing', NoHoldPayEvents::payloadString(['coin_symbol' => 'BTC'], 'chain_id', 32), '');
    $t->eq('a JSON null reads as absent', NoHoldPayEvents::payloadString(['coin_symbol' => null], 'coin_symbol', 32), '');
    $t->eq('a nested object reads as absent', NoHoldPayEvents::payloadString(['coin_symbol' => ['BTC']], 'coin_symbol', 32), '');
    $t->eq('a numeric value is read as a string', NoHoldPayEvents::payloadString(['chain_id' => 1], 'chain_id', 32), '1');
    $t->eq('a value is capped to the budget', NoHoldPayEvents::payloadString(['note' => 'abcdef'], 'note', 3), 'abc');
    $t->eq('a value is scrubbed on the way out', NoHoldPayEvents::payloadString(['note' => "a\nb"], 'note', 32), 'a b');
    $t->eq('an array key that is not a string or int reads as nothing', NoHoldPayEvents::payloadString(['a' => 'b'], [], 32), '');
    $t->eq('an empty payload reads as nothing', NoHoldPayEvents::payloadString([], 'tx_hash', 32), '');

    // ------------------------------------------------------------------
    // transactionHash - both payload shapes
    // ------------------------------------------------------------------
    $t->eq(
        'a webhook data object carries the hash at the top level',
        NoHoldPayEvents::transactionHash(['payment_id' => 'pay_1', 'tx_hash' => '0xabc123']),
        '0xabc123'
    );
    $t->eq(
        'a full payment object carries it in the transactions list',
        NoHoldPayEvents::transactionHash(['transactions' => [['tx_hash' => '0xdef456']]]),
        '0xdef456'
    );
    $t->eq(
        'the top-level hash wins over the list',
        NoHoldPayEvents::transactionHash(['tx_hash' => '0xtop', 'transactions' => [['tx_hash' => '0xlist']]]),
        '0xtop'
    );
    $t->eq(
        'the first entry carrying a hash is taken',
        NoHoldPayEvents::transactionHash(['transactions' => [['output_index' => 0], ['tx_hash' => '0xsecond']]]),
        '0xsecond'
    );
    $t->eq(
        'an entry that is not an array is skipped rather than cast',
        NoHoldPayEvents::transactionHash(['transactions' => ['0xloose', ['tx_hash' => '0xreal']]]),
        '0xreal'
    );
    $t->eq(
        'a hash longer than any real one is capped',
        strlen(NoHoldPayEvents::transactionHash(['tx_hash' => str_repeat('a', 500)])),
        NoHoldPayEvents::TX_HASH_MAX_BYTES
    );
    $t->null('a payload with no hash anywhere answers null', NoHoldPayEvents::transactionHash(['payment_id' => 'pay_1']));
    $t->null('an empty payload answers null', NoHoldPayEvents::transactionHash([]));
    $t->null('a null hash answers null', NoHoldPayEvents::transactionHash(['tx_hash' => null]));
    $t->null('a hash that is an array answers null', NoHoldPayEvents::transactionHash(['tx_hash' => ['0xabc']]));
    $t->null('an empty hash string answers null', NoHoldPayEvents::transactionHash(['tx_hash' => '']));
    $t->null('a whitespace-only hash answers null', NoHoldPayEvents::transactionHash(['tx_hash' => "  \n "]));
    $t->null('a transactions value that is a string answers null', NoHoldPayEvents::transactionHash(['transactions' => 'none']));
    $t->null('an empty transactions list answers null', NoHoldPayEvents::transactionHash(['transactions' => []]));
    $t->null('a transactions list of scalars answers null', NoHoldPayEvents::transactionHash(['transactions' => ['a', 1, null]]));
    $t->null(
        'a transactions list whose entries carry no hash answers null',
        NoHoldPayEvents::transactionHash(['transactions' => [['confirmations' => 3]]])
    );
    $t->eq(
        'an empty top-level hash falls through to the list',
        NoHoldPayEvents::transactionHash(['tx_hash' => '', 'transactions' => [['tx_hash' => '0xfallback']]]),
        '0xfallback'
    );
    $t->true(
        'a missing hash answers null and not the empty string, so a note never prints a bare label',
        NoHoldPayEvents::transactionHash([]) === null
    );
};
