<?php

return function ($t) {
    // ------------------------------------------------------------------
    // cmp
    //
    // The asymmetry in the first two rows is the entire reason this class
    // exists: POST /payments echoes "49.99" and GET /payments/{id} returns
    // "49.99000000", so string equality fails 100% of the time on the
    // mandatory re-verification.
    // ------------------------------------------------------------------
    $cmpCases = [
        ['cmp equates the POST echo with the GET representation', '49.99', '49.99000000', 0],
        ['cmp equates the GET representation with the POST echo', '49.99000000', '49.99', 0],
        ['cmp equates zero written at full scale', '0', '0.00000000', 0],
        ['cmp equates a value with a redundant trailing zero', '1.5', '1.50', 0],
        ['cmp equates a value with a redundant leading zero', '01', '1', 0],
        ['cmp reports greater for a whole unit above', '50', '49.99', 1],
        ['cmp reports lesser for a whole unit below', '49.99', '50', -1],
        ['cmp reports greater at the smallest tracked unit', '0.00000001', '0', 1],
        ['cmp reports lesser at the smallest tracked unit', '0', '0.00000001', -1],
        ['cmp truncates below the working scale rather than rounding up', '0.000000001', '0', 0],
        ['cmp equates two operands differing only below the working scale', '1.999999995', '1.999999999', 0],
        ['cmp handles the longest accepted integer part', '999999999999999999999999999999', '999999999999999999999999999999', 0],
        ['cmp orders two values at the longest accepted integer part', '999999999999999999999999999999', '999999999999999999999999999998', 1],
        ['cmp refuses an integer part one digit too long', '1000000000000000000000000000000', '1', null],
        ['cmp accepts an integer operand', 0, '0', 0],
        ['cmp accepts a positive integer operand', 7, '7.00', 0],
        ['cmp refuses a negative integer operand', -1, '0', null],
        ['cmp refuses a float operand outright', 49.99, '49.99', null],
        ['cmp refuses a boolean operand', true, '1', null],
        ['cmp refuses null on the left', null, '1', null],
        ['cmp refuses null on the right', '1', null, null],
        ['cmp refuses an empty string on the left', '', '1', null],
        ['cmp refuses an empty string on the right', '1', '', null],
        ['cmp refuses a non-numeric operand', 'abc', '1', null],
        ['cmp refuses a negative operand', '-1', '1', null],
        ['cmp refuses an explicit plus sign', '+1', '1', null],
        ['cmp refuses exponent notation', '1e2', '100', null],
        ['cmp refuses a leading space', ' 1', '1', null],
        ['cmp refuses a trailing space', '1 ', '1', null],
        ['cmp refuses a bare trailing dot', '1.', '1', null],
        ['cmp refuses a missing integer part', '.5', '1', null],
        ['cmp refuses a thousands separator', '1,000', '1000', null],
        ['cmp refuses an array operand', [], '1', null],
    ];
    foreach ($cmpCases as $case) {
        list($label, $a, $b, $expected) = $case;
        $t->eq($label, NoHoldPayMoney::cmp($a, $b), $expected);
    }

    // null means MISMATCH, and must never be confused with equality. PHP would
    // happily tell you null == 0, so both halves are asserted together.
    $t->true(
        'a null verdict is distinguishable from an equal verdict',
        NoHoldPayMoney::cmp('abc', '0') === null && NoHoldPayMoney::cmp('0', '0') === 0
    );
    $t->true(
        'a null verdict is not the integer zero',
        NoHoldPayMoney::cmp('abc', '0') !== 0
    );
    $t->true(
        'a null verdict is not false',
        NoHoldPayMoney::cmp('abc', '0') !== false
    );

    // The received-versus-quoted test is >=, never ==, because an overpayment
    // is a legitimate settlement. These pin the two verdicts that satisfy it.
    $t->true(
        'an exact payment satisfies the received-at-least-quoted test',
        NoHoldPayMoney::cmp('49.99000000', '49.99') >= 0
    );
    $t->true(
        'an overpayment satisfies the received-at-least-quoted test',
        NoHoldPayMoney::cmp('50.00000000', '49.99') >= 0
    );
    $t->false(
        'an underpayment fails the received-at-least-quoted test',
        NoHoldPayMoney::cmp('49.98000000', '49.99') >= 0
    );

    // ------------------------------------------------------------------
    // normalise
    // ------------------------------------------------------------------
    $normaliseCases = [
        ['normalise strips a trailing zero', '1.500', '1.5'],
        ['normalise strips every trailing zero and the dot', '10.000', '10'],
        ['normalise strips one trailing zero from a hundreds value', '100.10', '100.1'],
        ['normalise strips leading zeros from an integer', '0001', '1'],
        ['normalise collapses an all-zero fraction to zero', '0.00', '0'],
        ['normalise collapses an all-zero integer to zero', '000', '0'],
        ['normalise leaves a canonical zero alone', '0', '0'],
        ['normalise leaves a canonical integer alone', '100', '100'],
        ['normalise strips leading zeros but keeps the fraction', '007.50', '7.5'],
        ['normalise keeps a fraction at the smallest tracked unit', '0.10000000', '0.1'],
        ['normalise keeps all eighteen accepted fraction digits', '1.000000000000000001', '1.000000000000000001'],
        ['normalise converts a float to its decimal string', 49.99, '49.99'],
        ['normalise converts the integer zero', 0, '0'],
        ['normalise converts a positive integer', 1, '1'],
        ['normalise converts the float zero', 0.0, '0'],
        ['normalise refuses a negative integer', -1, null],
        ['normalise refuses a negative float', -0.5, null],
        ['normalise refuses a negative string', '-1', null],
        ['normalise refuses a non-numeric string', 'abc', null],
        ['normalise refuses an empty string', '', null],
        ['normalise refuses null', null, null],
        ['normalise refuses false', false, null],
        ['normalise refuses true', true, null],
        ['normalise refuses an array', [], null],
        ['normalise refuses a leading space', ' 1', null],
        ['normalise refuses exponent notation in a string', '1e5', null],
        ['normalise refuses infinity', INF, null],
        ['normalise refuses not-a-number', NAN, null],
    ];
    foreach ($normaliseCases as $case) {
        list($label, $value, $expected) = $case;
        $t->eq($label, NoHoldPayMoney::normalise($value), $expected);
    }

    // (string) $float is governed by the precision ini setting and flips to
    // exponent notation on large values, which would then fail isAmount and
    // silently turn a real figure into a refusal.
    $big = NoHoldPayMoney::normalise(1.0E+25);
    $t->true('normalise of a large float returns a string', is_string($big));
    $t->true('normalise of a large float never emits exponent notation', strpos((string) $big, 'E') === false);
    $t->true('normalise of a large float never emits a lowercase exponent', strpos((string) $big, 'e') === false);

    // ------------------------------------------------------------------
    // display
    //
    // The counterpart to normalise, and the reason both exist: normalise
    // answers "are these the same amount", display answers "what does a person
    // read". Using the first where the second belongs printed "18.9 EUR" on the
    // order panel of an 18.90 EUR order.
    // ------------------------------------------------------------------
    $displayCases = [
        ['display pads a stripped trailing zero back', '18.9', 2, '18.90'],
        ['display pads a whole number to the currency scale', '1200', 2, '1200.00'],
        ['display pads an all-zero fraction back', '10.000', 2, '10.00'],
        ['display pads a bare zero', '0', 2, '0.00'],
        ['display pads the stored six-decimal form', '18.900000', 2, '18.90'],
        ['display leaves an already-padded amount alone', '49.99', 2, '49.99'],
        ['display keeps a third decimal place rather than hiding it', '1.005', 2, '1.005'],
        ['display keeps every digit of an eighteen-place fraction', '1.000000000000000001', 2, '1.000000000000000001'],
        ['display honours a zero-decimal currency', '1200', 0, '1200'],
        ['display honours a zero-decimal currency without inventing a dot', '1200.00', 0, '1200'],
        ['display honours a three-decimal currency', '1.5', 3, '1.500'],
        ['display clamps a negative decimal count to none', '1.5', -1, '1.5'],
        ['display clamps a decimal count past the working scale', '1', 99, '1.00000000'],
        ['display refuses a negative amount', '-1', 2, null],
        ['display refuses a non-numeric string', 'abc', 2, null],
        ['display refuses an empty string', '', 2, null],
        ['display refuses null', null, 2, null],
        ['display refuses an array', [], 2, null],
        ['display refuses a trailing newline the way isAmount does', "18.90\n", 2, null],
    ];
    foreach ($displayCases as $case) {
        list($label, $value, $decimals, $expected) = $case;
        $t->eq($label, NoHoldPayMoney::display($value, $decimals), $expected);
    }

    $t->eq('display defaults to two decimal places', NoHoldPayMoney::display('18.9'), '18.90');

    // display must never change what an amount IS. Whatever it returns has to
    // compare equal to what went in, or the panel and the settle path would be
    // reading two different figures.
    foreach (['18.9', '1200', '0', '49.99', '1.005', '10.000'] as $round) {
        $t->eq(
            'display of ' . $round . ' still compares equal to it',
            NoHoldPayMoney::cmp(NoHoldPayMoney::display($round, 2), $round),
            0
        );
    }

    // ------------------------------------------------------------------
    // isAmount
    //
    // Non-fractional currencies are the reason nothing here assumes two decimal
    // places: JPY, KRW, HUF, ISK and CLP quote whole units, and assuming a
    // fraction is a clean hundredfold error.
    // ------------------------------------------------------------------
    $isAmountCases = [
        ['isAmount accepts a whole-unit amount as a non-fractional currency would quote it', '4980', true],
        ['isAmount accepts a two-place amount', '49.99', true],
        ['isAmount accepts an amount at the full working scale', '49.99000000', true],
        ['isAmount accepts zero', '0', true],
        ['isAmount accepts a zero fraction', '0.0', true],
        ['isAmount accepts the longest permitted integer part', '999999999999999999999999999999', true],
        ['isAmount refuses one digit beyond the longest permitted integer part', '9999999999999999999999999999999', false],
        ['isAmount accepts eighteen fraction digits', '1.000000000000000000', true],
        ['isAmount refuses nineteen fraction digits', '1.0000000000000000000', false],
        ['isAmount accepts the integer zero', 0, true],
        ['isAmount accepts a positive integer', 42, true],
        ['isAmount refuses a negative integer', -1, false],
        ['isAmount refuses a negative string', '-0.01', false],
        ['isAmount refuses a leading plus', '+1', false],
        ['isAmount refuses exponent notation', '1e5', false],
        ['isAmount refuses a bare dot', '.', false],
        ['isAmount refuses a trailing dot', '1.', false],
        ['isAmount refuses a leading dot', '.5', false],
        ['isAmount refuses two dots', '1.2.3', false],
        ['isAmount refuses an empty string', '', false],
        ['isAmount refuses a whitespace string', ' ', false],
        ['isAmount refuses null', null, false],
        ['isAmount refuses false', false, false],
        ['isAmount refuses true', true, false],
        ['isAmount refuses a float', 1.5, false],
        ['isAmount refuses an array', [], false],
        ['isAmount refuses a currency symbol', '$1.00', false],
    ];
    foreach ($isAmountCases as $case) {
        list($label, $value, $expected) = $case;
        $t->eq($label, NoHoldPayMoney::isAmount($value), $expected);
    }

    // ------------------------------------------------------------------
    // add
    //
    // Every operand here sits at or inside the working scale of eight places.
    // The bcmath path truncates the SUM to that scale while the pure-string
    // path truncates each OPERAND first, so a case with nine fraction digits
    // would assert one implementation against the other rather than asserting
    // the contract.
    // ------------------------------------------------------------------
    $addCases = [
        ['add sums two fractions without float drift', '0.1', '0.2', '0.3'],
        ['add carries across the decimal point', '49.99', '0.01', '50'],
        ['add carries across several places', '9.99', '0.01', '10'],
        ['add sums two zeros', '0', '0', '0'],
        ['add leaves a value unchanged when adding zero', '10', '0', '10'],
        ['add leaves a value unchanged when adding zero on the left', '0', '10', '10'],
        ['add sums at the smallest tracked unit', '0.00000001', '0.00000001', '0.00000002'],
        ['add sums two whole numbers', '1', '2', '3'],
        ['add sums two integer operands', 0, 0, '0'],
        ['add sums a large pair inside the permitted integer width', '999999999999999999999999999998', '1', '999999999999999999999999999999'],
        ['add refuses a sum that overflows the permitted integer width', '999999999999999999999999999999', '1', null],
        ['add refuses a non-numeric left operand', 'abc', '1', null],
        ['add refuses a non-numeric right operand', '1', 'abc', null],
        ['add refuses a negative left operand', '-1', '1', null],
        ['add refuses a negative right operand', '1', '-1', null],
        ['add refuses null on the left', null, '1', null],
        ['add refuses null on the right', '1', null, null],
        ['add refuses an empty string', '', '1', null],
        ['add refuses a float operand', 1.5, '1', null],
    ];
    foreach ($addCases as $case) {
        list($label, $a, $b, $expected) = $case;
        $t->eq($label, NoHoldPayMoney::add($a, $b), $expected);
    }

    // ------------------------------------------------------------------
    // withinTolerance
    //
    // PrestaShop rounds each order of a multi-carrier cart independently, so
    // sum(round(part)) can legitimately differ from round(sum). The allowance
    // is one minor unit per order at the shop's computing precision - wide
    // enough that a legitimate multi-carrier order does not need a human, and
    // narrow enough that a real shortfall still refuses.
    // ------------------------------------------------------------------
    $toleranceCases = [
        ['tolerance accepts an exact match on one order', '49.99', '49.99', 1, 2, true],
        ['tolerance accepts an exact match written at a different scale', '49.99000000', '49.99', 1, 2, true],
        ['tolerance accepts one minor unit of drift above on one order', '50.00', '49.99', 1, 2, true],
        ['tolerance accepts one minor unit of drift below on one order', '49.98', '49.99', 1, 2, true],
        ['tolerance refuses two minor units of drift on one order', '50.01', '49.99', 1, 2, false],
        ['tolerance refuses two minor units of shortfall on one order', '49.97', '49.99', 1, 2, false],
        ['tolerance accepts two minor units of drift across two orders', '50.01', '49.99', 2, 2, true],
        ['tolerance accepts two minor units of shortfall across two orders', '49.97', '49.99', 2, 2, true],
        ['tolerance refuses three minor units of drift across two orders', '50.02', '49.99', 2, 2, false],
        ['tolerance refuses three minor units of shortfall across two orders', '49.96', '49.99', 2, 2, false],
        ['tolerance accepts three minor units across three orders', '50.02', '49.99', 3, 2, true],
        ['tolerance scales the allowance with the order count', '49.90', '49.99', 9, 2, true],
        ['tolerance still refuses beyond the scaled allowance', '49.89', '49.99', 9, 2, false],
        ['tolerance carries the allowance across a digit boundary at ten orders', '50.09', '49.99', 10, 2, true],
        ['tolerance refuses one unit past the allowance at ten orders', '50.10', '49.99', 10, 2, false],
        ['tolerance accepts a whole unit of drift at precision zero', '50', '49', 1, 0, true],
        ['tolerance refuses two whole units of drift at precision zero', '51', '49', 1, 0, false],
        ['tolerance accepts one unit of drift at the working scale', '1.00000001', '1', 1, 8, true],
        ['tolerance refuses two units of drift at the working scale', '1.00000002', '1', 1, 8, false],
        ['tolerance holds on a large total', '1000000.01', '1000000.00', 1, 2, true],
        ['tolerance refuses on a large total beyond the allowance', '1000000.02', '1000000.00', 1, 2, false],
        ['tolerance casts a numeric-string order count', '50.01', '49.99', '2', '2', true],
        ['tolerance refuses a malformed sum', 'abc', '49.99', 1, 2, false],
        ['tolerance refuses a malformed quote', '49.99', 'abc', 1, 2, false],
        ['tolerance refuses a null sum', null, '49.99', 1, 2, false],
        ['tolerance refuses a null quote', '49.99', null, 1, 2, false],
        ['tolerance refuses an empty sum', '', '49.99', 1, 2, false],
        ['tolerance refuses a negative sum', '-1', '1', 1, 2, false],
        ['tolerance refuses a negative quote', '1', '-1', 1, 2, false],
        ['tolerance refuses a float sum', 49.99, '49.99', 1, 2, false],
        ['tolerance refuses an order count of zero', '49.99', '49.99', 0, 2, false],
        ['tolerance refuses a negative order count', '49.99', '49.99', -1, 2, false],
        ['tolerance refuses a non-numeric order count', '49.99', '49.99', 'two', 2, false],
        ['tolerance refuses a negative precision', '49.99', '49.99', 1, -1, false],
        ['tolerance refuses a precision beyond the working scale', '49.99', '49.99', 1, 9, false],
        ['tolerance accepts a precision at the working scale', '49.99', '49.99', 1, 8, true],
        ['tolerance accepts a precision of zero', '49', '49', 1, 0, true],
    ];
    foreach ($toleranceCases as $case) {
        list($label, $sum, $quoted, $orderCount, $precision, $expected) = $case;
        $t->eq($label, NoHoldPayMoney::withinTolerance($sum, $quoted, $orderCount, $precision), $expected);
    }

    // A parse failure must refuse rather than pass, so the answer is a hard
    // boolean and never a null that a caller could read as "no objection".
    $t->false('tolerance answers a hard false on a malformed operand, not null', NoHoldPayMoney::withinTolerance('abc', '1', 1, 2));
    $t->true('tolerance never answers null', NoHoldPayMoney::withinTolerance('abc', '1', 1, 2) !== null);

    // ------------------------------------------------------------------
    // Amounts that are well formed apart from one stray byte.
    //
    // PCRE's $ matches at the end of the subject AND immediately before a
    // final newline, so a pattern anchored ^...$ accepts "49.99\n". isAmount
    // is the ONE gate this class puts in front of bccomp, and what a leak
    // through it costs depends on the host. With bcmath, bccomp() raises a
    // ValueError on the operand, the throw escapes the webhook handler as a
    // 500, and the delivery ladder retries that request for 35 hours. Without
    // bcmath there is no throw at all: the fallback reads the newline as a
    // digit position, reports a correct payment as an underpayment, and
    // normalise() hands the newline back as a canonical amount that is then
    // credited verbatim into an append-only ledger column.
    //
    // Every value below is an otherwise perfectly good amount, which is the
    // point - a case that used obvious junk would pass with the anchor broken.
    // ------------------------------------------------------------------
    $strayByteCases = [
        ['a trailing newline', "49.99\n"],
        ['a trailing newline on a whole number', "1\n"],
        ['a trailing carriage return and newline', "49.99\r\n"],
        ['a trailing carriage return', "49.99\r"],
        ['a leading newline', "\n49.99"],
        ['an embedded newline', "49\n.99"],
        ['a trailing NUL', "49.99\x00"],
        ['a trailing tab', "49.99\t"],
        ['a trailing space', '49.99 '],
        ['two trailing newlines', "49.99\n\n"],
    ];
    foreach ($strayByteCases as $case) {
        list($what, $value) = $case;
        $t->false('isAmount refuses ' . $what, NoHoldPayMoney::isAmount($value));
        $t->null('normalise refuses ' . $what, NoHoldPayMoney::normalise($value));
        $t->null('cmp refuses ' . $what . ' as the left operand', NoHoldPayMoney::cmp($value, '49.99'));
        $t->null('cmp refuses ' . $what . ' as the right operand', NoHoldPayMoney::cmp('49.99', $value));
        $t->null('add refuses ' . $what, NoHoldPayMoney::add($value, '0'));
        $t->false('tolerance refuses ' . $what, NoHoldPayMoney::withinTolerance($value, '49.99', 1, 2));
    }

    // The accepted input domain is 18 decimal places and the comparison scale
    // is 8, so two amounts normalise() renders differently can compare equal.
    // That asymmetry is pinned in both directions on purpose: it is unreachable
    // from the real money path (the quote column is DECIMAL(20,6) and the
    // platform serialises fiat at 8), and a future edit that tightens one side
    // without the other would either start refusing real amounts or start
    // letting a string comparison and cmp() disagree.
    $t->eq('cmp is exact at the eighth decimal place', NoHoldPayMoney::cmp('1.00000001', '1.00000002'), -1);
    $t->eq('cmp reads a difference past the eighth decimal place as equal', NoHoldPayMoney::cmp('1.000000001', '1.000000002'), 0);
    $t->eq('cmp reads a sub-scale amount as zero', NoHoldPayMoney::cmp('0.000000001', '0'), 0);
    $t->eq('normalise keeps decimal places the comparison scale ignores', NoHoldPayMoney::normalise('1.000000001'), '1.000000001');

    // The same asymmetry reaches add(), where the two implementations resolved
    // it differently until they were made to agree: bcadd truncates the SUM, so
    // two operands each carrying half a unit below the working scale produced a
    // whole unit that neither of them held, while the fallback truncates each
    // operand first and produced none. A reconciliation gate that answers
    // differently depending on whether the merchant's host has bcmath is the
    // one thing running this suite twice exists to catch.
    $t->eq('add truncates each operand to the working scale, not the sum', NoHoldPayMoney::add('100.000000005', '100.000000005'), '200');
    $t->eq('add carries a whole unit that is really there', NoHoldPayMoney::add('100.00000005', '100.00000005'), '200.0000001');
    $t->eq('add is exact at the smallest tracked unit', NoHoldPayMoney::add('0.00000001', '0.00000001'), '0.00000002');
    $t->eq('add drops a sub-scale operand entirely', NoHoldPayMoney::add('0.000000001', '0'), '0');
};
