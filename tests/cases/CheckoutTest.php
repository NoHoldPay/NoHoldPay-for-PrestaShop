<?php
/**
 * Layer-1 cases for the mint decisions.
 *
 * The redirect controller needs a shop, so every judgement it makes was put
 * where it can be reached with nothing but PHP. What is left in the controller
 * is the order of operations and the two things only PrestaShop can do, and what
 * is exercised here is everything that decides WHETHER a buyer is sent to a
 * checkout, WHICH one, and under WHICH reference.
 *
 * Three of these cases exist because of a specific loss rather than for
 * coverage: the integer-cast trap on the reference, which makes every reference
 * in the system compare equal to every other; the order-exists conjunct, without
 * which a buyer is handed a hosted checkout that no order names and no webhook
 * can settle; and the expiry bound, without which a second payable address is
 * minted alongside one that is still collecting.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

/**
 * A stored row that nothing refuses.
 *
 * Every case below starts from this and breaks exactly one thing, so a failure
 * names the conjunct rather than the fixture.
 *
 * @param array $overrides
 *
 * @return array
 */
function nhpCheckoutRow(array $overrides = array())
{
    $row = array(
        'id_nhp_payment' => 7,
        'id_shop' => 1,
        'id_cart' => 42,
        'order_id' => 'ps-a1b2c3d4-42',
        'payment_id' => '6f1d0f6a-6b0e-4a4a-9f2a-3c2b1d0e9f88',
        'order_reference' => 'ABCDEFGHI',
        'quoted_amount' => '49.990000',
        'quoted_currency' => 'USD',
        'quoted_id_currency' => '3',
        'key_mode' => 'test',
        'checkout_url' => 'https://pay.example.com/c/1',
        'status' => 'awaiting_payment',
        'expires_at' => '2026-08-13 11:00:00',
        'applied_at' => null,
    );

    foreach ($overrides as $key => $value) {
        $row[$key] = $value;
    }

    return $row;
}

/**
 * A payment object from the platform search that nothing refuses.
 *
 * The currency is lower case and the amount carries eight decimal places on
 * purpose. The platform echoes "49.99" on creation and returns "49.99000000" on
 * a read, so a string comparison here would fail every single time.
 *
 * @param array $overrides
 *
 * @return array
 */
function nhpCheckoutCandidate(array $overrides = array())
{
    $candidate = array(
        'id' => '6f1d0f6a-6b0e-4a4a-9f2a-3c2b1d0e9f88',
        'order_id' => 'ps-a1b2c3d4-42',
        'status' => 'awaiting_payment',
        'fiat_amount' => '49.99000000',
        'fiat_currency' => 'usd',
        'checkout_url' => 'https://pay.example.com/c/1',
        'expires_at' => '2026-08-13T11:00:00Z',
    );

    foreach ($overrides as $key => $value) {
        $candidate[$key] = $value;
    }

    return $candidate;
}

/**
 * @return array
 */
function nhpCheckoutQuote()
{
    return array('amount' => '49.99', 'currency' => 'USD', 'id_currency' => 3);
}

return function ($t) {
    $quote = nhpCheckoutQuote();
    $token = 'a1b2c3d4';

    // The stored column has no offset and is read back in the clock it was
    // written in, so the fixture's instant is computed rather than hardcoded.
    // The wire form carries its own offset and needs no such care.
    $rowExpiry = strtotime('2026-08-13 11:00:00');
    $wireExpiry = strtotime('2026-08-13T11:00:00Z');
    $grace = NoHoldPayCheckout::GRACE_SECONDS;

    // -------------------------------------------------------------------
    // The install token
    // -------------------------------------------------------------------

    $t->true('eight lower-case hex is a token', NoHoldPayCheckout::isInstallToken('a1b2c3d4'));
    $t->false('upper-case hex is not a token', NoHoldPayCheckout::isInstallToken('A1B2C3D4'));
    $t->false('seven characters is not a token', NoHoldPayCheckout::isInstallToken('a1b2c3d'));
    $t->false('nine characters is not a token', NoHoldPayCheckout::isInstallToken('a1b2c3d4e'));
    $t->false('a non-hex character is not a token', NoHoldPayCheckout::isInstallToken('a1b2c3dg'));
    $t->false('a token is not an integer', NoHoldPayCheckout::isInstallToken(12345678));
    // \A..\z and not ^..$. A trailing newline would otherwise pass and then be
    // concatenated into an outbound reference.
    $t->false('a trailing newline does not pass the token check', NoHoldPayCheckout::isInstallToken("a1b2c3d4\n"));

    $t->eq(
        'four bytes render as eight hex characters',
        NoHoldPayCheckout::installTokenFromBytes(str_repeat("\x2a", NoHoldPayCheckout::INSTALL_TOKEN_BYTES)),
        '2a2a2a2a'
    );
    $t->null('three bytes are refused', NoHoldPayCheckout::installTokenFromBytes('abc'));
    $t->null('a non-string is refused', NoHoldPayCheckout::installTokenFromBytes(42));

    // -------------------------------------------------------------------
    // The reference
    // -------------------------------------------------------------------

    $t->eq('attempt one is the bare reference', NoHoldPayCheckout::orderId($token, 42, 1), 'ps-a1b2c3d4-42');
    $t->eq('attempt two appends its number', NoHoldPayCheckout::orderId($token, 42, 2), 'ps-a1b2c3d4-42-2');
    $t->eq(
        'the last attempt is still a reference',
        NoHoldPayCheckout::orderId($token, 42, NoHoldPayCheckout::MAX_MINT_ATTEMPTS),
        'ps-a1b2c3d4-42-12'
    );
    $t->null(
        'one past the cap is not a reference',
        NoHoldPayCheckout::orderId($token, 42, NoHoldPayCheckout::MAX_MINT_ATTEMPTS + 1)
    );
    $t->null('attempt zero is not a reference', NoHoldPayCheckout::orderId($token, 42, 0));
    $t->null('cart zero is not a reference', NoHoldPayCheckout::orderId($token, 0, 1));
    $t->null('a bad token produces no reference', NoHoldPayCheckout::orderId('nope', 42, 1));
    $t->true(
        'a reference fits the column that has to hold it',
        strlen(NoHoldPayCheckout::orderId($token, PHP_INT_MAX > 2147483647 ? 2147483647 : 999999, 12))
            <= NoHoldPayCheckout::MAX_ORDER_ID_BYTES
    );

    // -------------------------------------------------------------------
    // The integer-cast trap
    // -------------------------------------------------------------------
    //
    // This is the one that costs money. (int) 'ps-a1b2c3d4-42' is 0 and so is
    // (int) 'ps-99999999-7', so a comparison that casts collapses every
    // reference in the system to 0 === 0 and binds a confirmed payment to
    // whichever order the caller happened to ask about.

    $mine = 'ps-a1b2c3d4-42';
    $theirs = 'ps-99999999-7';

    $t->eq('the trap: casting one reference gives zero', (int) $mine, 0);
    $t->eq('the trap: casting the other gives zero too', (int) $theirs, 0);
    $t->true('the trap: the two casts are equal', (int) $mine === (int) $theirs);
    $t->false('two different references are not the same reference', NoHoldPayCheckout::sameOrderId($mine, $theirs));
    $t->true('a reference matches itself', NoHoldPayCheckout::sameOrderId($mine, $mine));
    $t->false(
        'one cart does not match its own suffixed reference',
        NoHoldPayCheckout::sameOrderId($mine, $mine . '-2')
    );
    // hash_equals('', '') is true, so an absent reference would otherwise match
    // another absent one and bind two unrelated things together.
    $t->false('an empty stored reference matches nothing', NoHoldPayCheckout::sameOrderId('', ''));
    $t->false('an empty candidate matches nothing', NoHoldPayCheckout::sameOrderId($mine, ''));
    $t->false('a non-string never matches', NoHoldPayCheckout::sameOrderId($mine, 42));
    $t->false('a null never matches', NoHoldPayCheckout::sameOrderId(null, null));

    // -------------------------------------------------------------------
    // Terminal statuses
    // -------------------------------------------------------------------

    $t->true('confirmed is terminal', NoHoldPayCheckout::isTerminalStatus('confirmed'));
    $t->true('overpaid is terminal', NoHoldPayCheckout::isTerminalStatus('overpaid'));
    $t->true('cancelled is terminal', NoHoldPayCheckout::isTerminalStatus('cancelled'));
    $t->true('failed is terminal', NoHoldPayCheckout::isTerminalStatus('failed'));
    $t->true('refunded is terminal', NoHoldPayCheckout::isTerminalStatus('refunded'));
    $t->true('a reorged payment is terminal', NoHoldPayCheckout::isTerminalStatus('expired_reorged'));
    $t->true('case and padding do not change the answer', NoHoldPayCheckout::isTerminalStatus('  Confirmed '));
    // expired is NOT terminal. A transaction inside the chain's late grace
    // window revives it, and treating the status as terminal would mint a
    // second payment while the first is still collecting. The expiry plus the
    // grace window is what bounds it instead.
    $t->false('expired is not terminal', NoHoldPayCheckout::isTerminalStatus('expired'));
    $t->false('an underpaid payment is not terminal', NoHoldPayCheckout::isTerminalStatus('underpaid'));
    $t->false('a payment awaiting funds is not terminal', NoHoldPayCheckout::isTerminalStatus('awaiting_payment'));
    $t->false('a non-string status is not terminal', NoHoldPayCheckout::isTerminalStatus(null));

    // -------------------------------------------------------------------
    // The quote
    // -------------------------------------------------------------------

    $t->eq(
        'a float total becomes a canonical decimal string',
        NoHoldPayCheckout::quote(49.99, 'usd', 3),
        array('amount' => '49.99', 'currency' => 'USD', 'id_currency' => 3)
    );
    $t->eq(
        'a string total is taken as it stands',
        NoHoldPayCheckout::quote('30.80', 'EUR', 1),
        array('amount' => '30.8', 'currency' => 'EUR', 'id_currency' => 1)
    );
    $t->null('a zero quote is refused', NoHoldPayCheckout::quote('0', 'USD', 3));
    $t->null('a negative quote is refused', NoHoldPayCheckout::quote('-5.00', 'USD', 3));
    $t->null('a two-letter currency is refused', NoHoldPayCheckout::quote('49.99', 'US', 3));
    $t->null('a numeric currency is refused', NoHoldPayCheckout::quote('49.99', '840', 3));
    $t->null('a currency with no shop row is refused', NoHoldPayCheckout::quote('49.99', 'USD', 0));
    $t->null('an unreadable total is refused', NoHoldPayCheckout::quote('forty', 'USD', 3));
    $t->true('the fixture quote is a quote', NoHoldPayCheckout::isQuote($quote));
    $t->false('an amount on its own is not a quote', NoHoldPayCheckout::isQuote(array('amount' => '49.99')));
    $t->false('a string is not a quote', NoHoldPayCheckout::isQuote('49.99'));

    // -------------------------------------------------------------------
    // The merchant's floor
    // -------------------------------------------------------------------

    $t->true('a cart under the floor is under it', NoHoldPayCheckout::belowMinimum('9.99', '10'));
    $t->false('a cart exactly on the floor is not under it', NoHoldPayCheckout::belowMinimum('10.00', '10'));
    $t->false('a cart over the floor is not under it', NoHoldPayCheckout::belowMinimum('10.01', '10'));
    $t->false('no floor lets everything through', NoHoldPayCheckout::belowMinimum('0.01', '0'));
    // A floor nobody can read is a merchant preference that failed, not a safety
    // gate. Hiding the payment method for it would be a shop that stopped
    // selling with nothing anywhere saying why.
    $t->false('an unreadable floor is no floor', NoHoldPayCheckout::belowMinimum('9.99', 'ten'));
    $t->false('a null floor is no floor', NoHoldPayCheckout::belowMinimum('9.99', null));

    // -------------------------------------------------------------------
    // Reuse, one conjunct at a time
    // -------------------------------------------------------------------

    $reuse = function ($overrides, $hasOrder, $now) use ($quote) {
        return NoHoldPayCheckout::reuseRefusal(nhpCheckoutRow($overrides), $quote, 'test', $hasOrder, $now);
    };

    $t->eq('a healthy row is reusable', $reuse(array(), true, $rowExpiry), NoHoldPayCheckout::REFUSAL_NONE);
    $t->true(
        'the wrapper agrees with the predicate',
        NoHoldPayCheckout::isReusable(nhpCheckoutRow(), $quote, 'test', true, $rowExpiry)
    );
    $t->eq(
        'a settled row is refused',
        $reuse(array('applied_at' => '2026-08-13 10:30:00'), true, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_APPLIED
    );
    $t->eq(
        'a closed-out row is refused',
        $reuse(array('status' => 'cancelled'), true, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_TERMINAL
    );
    $t->eq(
        'a row with no platform payment id is refused',
        $reuse(array('payment_id' => ''), true, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_NO_PAYMENT_ID
    );
    $t->eq(
        'a row with no checkout address is refused',
        $reuse(array('checkout_url' => ''), true, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_NO_CHECKOUT_URL
    );
    // Escaping a javascript: address makes it harmless to the markup and
    // perfectly functional when clicked, so the scheme is checked as well.
    $t->eq(
        'a checkout address that is not http is refused',
        $reuse(array('checkout_url' => 'javascript:alert(1)'), true, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_NO_CHECKOUT_URL
    );
    $t->eq(
        'a row minted under the other key mode is refused',
        $reuse(array('key_mode' => 'live'), true, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_MODE
    );
    $t->eq(
        'a row with no key mode at all is refused',
        $reuse(array('key_mode' => ''), true, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_MODE
    );
    $t->eq(
        'a row in another currency is refused',
        $reuse(array('quoted_currency' => 'EUR'), true, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_CURRENCY
    );
    $t->eq(
        'a row priced at something else is refused',
        $reuse(array('quoted_amount' => '39.990000'), true, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_AMOUNT
    );
    $t->eq(
        'a row whose amount cannot be read is refused',
        $reuse(array('quoted_amount' => 'forty'), true, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_AMOUNT
    );
    // The row cannot be bounded in time, so it might still be collecting at an
    // address a second payment would be minted alongside.
    $t->eq(
        'a row with no expiry is refused',
        $reuse(array('expires_at' => null), true, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_EXPIRY_UNREADABLE
    );
    $t->eq(
        'a zero date is not an expiry',
        $reuse(array('expires_at' => '0000-00-00 00:00:00'), true, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_EXPIRY_UNREADABLE
    );
    $t->eq(
        'a row inside the grace window is still reusable',
        $reuse(array(), true, $rowExpiry + $grace),
        NoHoldPayCheckout::REFUSAL_NONE
    );
    $t->eq(
        'a row one second past the grace window is refused',
        $reuse(array(), true, $rowExpiry + $grace + 1),
        NoHoldPayCheckout::REFUSAL_EXPIRED
    );
    $t->eq(
        'an unusable quote refuses every row',
        NoHoldPayCheckout::reuseRefusal(nhpCheckoutRow(), array('amount' => '49.99'), 'test', true, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_AMOUNT
    );

    // The order-exists conjunct. Five core paths leave the order-creating call
    // having created no order at all, and the row that records the link is
    // written afterwards, so without this the buyer's next attempt short
    // circuits straight to a hosted checkout that no order names and no webhook
    // can ever settle.
    $t->eq(
        'a row no order names is not reusable',
        $reuse(array(), false, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_NO_ORDER
    );
    // Strictly true, because the caller answers this from a database read and a
    // row count arriving as 1 rather than as true must not be read as proof.
    $t->eq(
        'a truthy answer that is not true does not prove an order exists',
        $reuse(array(), 1, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_NO_ORDER
    );
    // Checked LAST, so this reason can only ever be returned for a row that is
    // right about everything else. That is what lets the caller treat it as an
    // instruction to finish the job rather than as a reason to mint again.
    $t->eq(
        'a row that is wrong about something else reports that instead',
        $reuse(array('status' => 'cancelled'), false, $rowExpiry),
        NoHoldPayCheckout::REFUSAL_TERMINAL
    );

    // -------------------------------------------------------------------
    // Adoption after a reference conflict, one conjunct at a time
    // -------------------------------------------------------------------

    $adopt = function ($overrides, $now) use ($quote) {
        return NoHoldPayCheckout::adoptRefusal(nhpCheckoutCandidate($overrides), nhpCheckoutRow(), $quote, $now);
    };

    $t->eq('a matching candidate is adoptable', $adopt(array(), $wireExpiry), NoHoldPayCheckout::REFUSAL_NONE);
    $t->true(
        'the adopt wrapper agrees with the predicate',
        NoHoldPayCheckout::mayAdopt(nhpCheckoutCandidate(), nhpCheckoutRow(), $quote, $wireExpiry)
    );
    // The ownership proof. The platform search is a substring match across
    // several fields, so a payment that merely looks like one of ours can come
    // back in the same page of results.
    $t->eq(
        'a candidate under another reference is refused',
        $adopt(array('order_id' => 'ps-99999999-42'), $wireExpiry),
        NoHoldPayCheckout::REFUSAL_ORDER_ID
    );
    $t->eq(
        'a candidate under our suffixed reference is refused',
        $adopt(array('order_id' => 'ps-a1b2c3d4-42-2'), $wireExpiry),
        NoHoldPayCheckout::REFUSAL_ORDER_ID
    );
    $t->eq(
        'a candidate with no reference is refused',
        $adopt(array('order_id' => ''), $wireExpiry),
        NoHoldPayCheckout::REFUSAL_ORDER_ID
    );
    $t->eq(
        'a candidate with no id is refused',
        $adopt(array('id' => ''), $wireExpiry),
        NoHoldPayCheckout::REFUSAL_NO_PAYMENT_ID
    );
    $t->eq(
        'a closed-out candidate is refused',
        $adopt(array('status' => 'confirmed'), $wireExpiry),
        NoHoldPayCheckout::REFUSAL_TERMINAL
    );
    $t->eq(
        'a candidate in another currency is refused',
        $adopt(array('fiat_currency' => 'EUR'), $wireExpiry),
        NoHoldPayCheckout::REFUSAL_CURRENCY
    );
    $t->eq(
        'a candidate with no currency is refused',
        $adopt(array('fiat_currency' => ''), $wireExpiry),
        NoHoldPayCheckout::REFUSAL_CURRENCY
    );
    // The reason this payment is being re-quoted may be that the amount changed,
    // and handing back the old checkout sends the buyer to exactly the stale
    // price the re-quote existed to replace.
    $t->eq(
        'a candidate priced at the old amount is refused',
        $adopt(array('fiat_amount' => '39.99000000'), $wireExpiry),
        NoHoldPayCheckout::REFUSAL_AMOUNT
    );
    $t->eq(
        'a candidate priced above the quote is refused',
        $adopt(array('fiat_amount' => '59.99000000'), $wireExpiry),
        NoHoldPayCheckout::REFUSAL_AMOUNT
    );
    // A float on the money path is read with whatever the precision ini setting
    // says, which is the dependency the money layer exists to keep out.
    $t->eq(
        'a candidate whose amount arrived as a float is refused',
        $adopt(array('fiat_amount' => 49.99), $wireExpiry),
        NoHoldPayCheckout::REFUSAL_AMOUNT
    );
    $t->eq(
        'a candidate with no checkout address is refused',
        $adopt(array('checkout_url' => ''), $wireExpiry),
        NoHoldPayCheckout::REFUSAL_NO_CHECKOUT_URL
    );
    $t->eq(
        'a candidate whose address is not http is refused',
        $adopt(array('checkout_url' => 'ftp://pay.example.com/c/1'), $wireExpiry),
        NoHoldPayCheckout::REFUSAL_NO_CHECKOUT_URL
    );
    $t->eq(
        'a candidate with no expiry is refused',
        $adopt(array('expires_at' => ''), $wireExpiry),
        NoHoldPayCheckout::REFUSAL_EXPIRY_UNREADABLE
    );
    $t->eq(
        'a candidate inside the grace window is adoptable',
        $adopt(array(), $wireExpiry + $grace),
        NoHoldPayCheckout::REFUSAL_NONE
    );
    $t->eq(
        'a candidate one second past the grace window is refused',
        $adopt(array(), $wireExpiry + $grace + 1),
        NoHoldPayCheckout::REFUSAL_EXPIRED
    );
    $t->eq(
        'an unusable quote refuses every candidate',
        NoHoldPayCheckout::adoptRefusal(nhpCheckoutCandidate(), nhpCheckoutRow(), array(), $wireExpiry),
        NoHoldPayCheckout::REFUSAL_AMOUNT
    );

    $picked = NoHoldPayCheckout::pickAdoptable(
        array(
            'not an array',
            nhpCheckoutCandidate(array('order_id' => 'ps-99999999-42')),
            nhpCheckoutCandidate(array('id' => 'the-right-one')),
        ),
        nhpCheckoutRow(),
        $quote,
        $wireExpiry
    );
    $t->eq('the first adoptable candidate is picked', isset($picked['id']) ? $picked['id'] : null, 'the-right-one');
    $t->null(
        'a page with nothing adoptable in it picks nothing',
        NoHoldPayCheckout::pickAdoptable(
            array(nhpCheckoutCandidate(array('status' => 'confirmed'))),
            nhpCheckoutRow(),
            $quote,
            $wireExpiry
        )
    );
    $t->null(
        'a non-list picks nothing',
        NoHoldPayCheckout::pickAdoptable('nope', nhpCheckoutRow(), $quote, $wireExpiry)
    );

    // -------------------------------------------------------------------
    // The mint cap
    // -------------------------------------------------------------------

    $t->true('a fresh cart may mint', NoHoldPayCheckout::mayMint(0));
    $t->true('the last attempt is allowed', NoHoldPayCheckout::mayMint(NoHoldPayCheckout::MAX_MINT_ATTEMPTS - 1));
    $t->false('the attempt past the cap is refused', NoHoldPayCheckout::mayMint(NoHoldPayCheckout::MAX_MINT_ATTEMPTS));
    $t->false('a cart already over the cap is refused', NoHoldPayCheckout::mayMint(99));
    // Two bounds, and the per-request one has to be the smaller of the pair or
    // it is not a bound at all. It exists so a platform conflicting on every
    // reference cannot hold the cart lock for as long as it takes to walk the
    // whole budget, in a request that runs no finally block if its own
    // execution limit kills it first.
    $t->true(
        'one request cannot spend the whole cart budget',
        NoHoldPayCheckout::MAX_CREATE_CALLS_PER_REQUEST < NoHoldPayCheckout::MAX_MINT_ATTEMPTS
    );
    $t->true('a request may make at least one call', NoHoldPayCheckout::MAX_CREATE_CALLS_PER_REQUEST >= 1);

    // -------------------------------------------------------------------
    // Which reference the next call carries
    // -------------------------------------------------------------------

    $t->eq(
        'a cart with no rows takes the bare reference and a new row',
        NoHoldPayCheckout::planMint(array(), $token, 42, $quote, 'test'),
        array('order_id' => 'ps-a1b2c3d4-42', 'id_nhp_payment' => 0, 'attempt' => 1)
    );

    // A transport failure left the exact reference on disk and no payment
    // behind it. The next attempt adopts that row rather than inserting a
    // second one, because the reference column is unique per shop and the same
    // string a second time is a duplicate key.
    $abandoned = nhpCheckoutRow(array(
        'id_nhp_payment' => 11,
        'payment_id' => null,
        'checkout_url' => null,
        'expires_at' => null,
        'status' => null,
    ));
    $t->eq(
        'an abandoned row carrying the reference is adopted',
        NoHoldPayCheckout::planMint(array($abandoned), $token, 42, $quote, 'test'),
        array('order_id' => 'ps-a1b2c3d4-42', 'id_nhp_payment' => 11, 'attempt' => 1)
    );
    $t->true('an abandoned row is intent only', NoHoldPayCheckout::isIntentOnly($abandoned));
    $t->false('a row naming a payment is not intent only', NoHoldPayCheckout::isIntentOnly(nhpCheckoutRow()));

    // Priced at something else. That row may name a payment the platform did
    // create and whose answer never reached us, so its reference is left alone.
    $t->eq(
        'an abandoned row priced at the old amount moves to the next reference',
        NoHoldPayCheckout::planMint(
            array(nhpCheckoutRow(array(
                'payment_id' => null,
                'checkout_url' => null,
                'quoted_amount' => '39.990000',
            ))),
            $token,
            42,
            $quote,
            'test'
        ),
        array('order_id' => 'ps-a1b2c3d4-42-2', 'id_nhp_payment' => 0, 'attempt' => 2)
    );
    $t->eq(
        'a reference already naming a payment moves to the next one',
        NoHoldPayCheckout::planMint(array(nhpCheckoutRow()), $token, 42, $quote, 'test'),
        array('order_id' => 'ps-a1b2c3d4-42-2', 'id_nhp_payment' => 0, 'attempt' => 2)
    );
    // The caller advances past a reference the platform answered with a conflict
    // it could not adopt. Without that the same reference would be chosen again
    // and the loop would never end.
    $t->eq(
        'the caller can start past a burnt reference',
        NoHoldPayCheckout::planMint(array(), $token, 42, $quote, 'test', 3),
        array('order_id' => 'ps-a1b2c3d4-42-3', 'id_nhp_payment' => 0, 'attempt' => 3)
    );

    $allTaken = array();
    for ($n = 1; $n <= NoHoldPayCheckout::MAX_MINT_ATTEMPTS; ++$n) {
        $allTaken[] = nhpCheckoutRow(array(
            'id_nhp_payment' => 100 + $n,
            'order_id' => NoHoldPayCheckout::orderId($token, 42, $n),
        ));
    }
    $t->null(
        'a cart whose every reference names a payment is out of references',
        NoHoldPayCheckout::planMint($allTaken, $token, 42, $quote, 'test')
    );
    $t->null(
        'a cart with no usable token has no plan',
        NoHoldPayCheckout::planMint(array(), 'nope', 42, $quote, 'test')
    );
    $t->null(
        'a cart with no usable quote has no plan',
        NoHoldPayCheckout::planMint(array(), $token, 42, array(), 'test')
    );
    $t->null(
        'a start below one has no plan',
        NoHoldPayCheckout::planMint(array(), $token, 42, $quote, 'test', 0)
    );

    $t->eq(
        'the row carrying a reference is found by string, not by pattern',
        NoHoldPayCheckout::rowWithOrderId(
            array(nhpCheckoutRow(array('order_id' => 'ps-a1b2c3d4-42-2')), nhpCheckoutRow()),
            'ps-a1b2c3d4-42'
        ),
        nhpCheckoutRow()
    );
    $t->null(
        'no row carries an unknown reference',
        NoHoldPayCheckout::rowWithOrderId(array(nhpCheckoutRow()), 'ps-a1b2c3d4-99')
    );

    // -------------------------------------------------------------------
    // The create-payment body
    // -------------------------------------------------------------------

    $spec = array(
        'amount' => '49.99',
        'currency' => 'usd',
        'order_id' => 'ps-a1b2c3d4-42',
        'description' => 'Cart 42 at Example Shop',
        'customer_email' => 'buyer@example.com',
        'customer_ip' => '203.0.113.7',
        'success_url' => 'https://shop.example.com/order-confirmation',
        'cancel_url' => 'https://shop.example.com/order-confirmation',
    );

    $payload = NoHoldPayCheckout::buildPayload($spec);
    $t->eq('the amount is a canonical decimal string', $payload['fiat_amount'], '49.99');
    $t->eq('the currency is upper case', $payload['fiat_currency'], 'USD');
    $t->eq('the reference is sent as it stands', $payload['order_id'], 'ps-a1b2c3d4-42');
    $t->eq('the description rides along', $payload['description'], 'Cart 42 at Example Shop');
    $t->eq('a usable email rides along', $payload['customer_email'], 'buyer@example.com');
    $t->eq('a public buyer address rides along', $payload['customer_ip'], '203.0.113.7');
    $t->eq('a public success address rides along', $payload['success_url'], 'https://shop.example.com/order-confirmation');
    $t->false('no coin restriction is sent without a list', isset($payload['restrict_to_accepted']));
    $t->false('no coin list is sent when there is none', isset($payload['accepted_tokens']));

    $t->null('a body with no amount is refused', NoHoldPayCheckout::buildPayload(array(
        'currency' => 'USD',
        'order_id' => 'ps-a1b2c3d4-42',
    )));
    $t->null('a body with a zero amount is refused', NoHoldPayCheckout::buildPayload(array(
        'amount' => '0',
        'currency' => 'USD',
        'order_id' => 'ps-a1b2c3d4-42',
    )));
    $t->null('a body with no currency is refused', NoHoldPayCheckout::buildPayload(array(
        'amount' => '49.99',
        'order_id' => 'ps-a1b2c3d4-42',
    )));
    $t->null('a body with no reference is refused', NoHoldPayCheckout::buildPayload(array(
        'amount' => '49.99',
        'currency' => 'USD',
        'order_id' => '',
    )));

    $noEmail = NoHoldPayCheckout::buildPayload(array(
        'amount' => '49.99',
        'currency' => 'USD',
        'order_id' => 'ps-a1b2c3d4-42',
        'customer_email' => 'not an email',
        'customer_ip' => '',
    ));
    $t->false('an unusable email is left out', isset($noEmail['customer_email']));
    $t->false('an empty buyer address is left out', isset($noEmail['customer_ip']));

    // The platform rejects an address it cannot reach and that rejection fails
    // the WHOLE create call, so a store nobody outside can reach would not
    // merely lose its return links, it would be unable to sell at all.
    $localUrls = NoHoldPayCheckout::buildPayload(array(
        'amount' => '49.99',
        'currency' => 'USD',
        'order_id' => 'ps-a1b2c3d4-42',
        'success_url' => 'http://shop.local/back',
        'cancel_url' => 'http://localhost/back',
    ));
    $t->false('a success address on a private host is left out', isset($localUrls['success_url']));
    $t->false('a cancel address on a private host is left out', isset($localUrls['cancel_url']));

    $restricted = NoHoldPayCheckout::buildPayload(array(
        'amount' => '49.99',
        'currency' => 'USD',
        'order_id' => 'ps-a1b2c3d4-42',
        'accepted_tokens' => array('base:usdc', 'BTC:BTC', 'BASE:USDC', 'nonsense'),
        'restrict' => true,
    ));
    $t->eq(
        'coin pairs are upper cased and de-duplicated',
        $restricted['accepted_tokens'],
        array('BASE:USDC', 'BTC:BTC')
    );
    $t->true('the restriction flag rides with a list', $restricted['restrict_to_accepted']);

    // The platform refuses the flag outright with an empty set, and that
    // refusal fails the whole create call rather than dropping the flag.
    $restrictedNothing = NoHoldPayCheckout::buildPayload(array(
        'amount' => '49.99',
        'currency' => 'USD',
        'order_id' => 'ps-a1b2c3d4-42',
        'accepted_tokens' => array('nonsense'),
        'restrict' => true,
    ));
    $t->false('the restriction flag never rides alone', isset($restrictedNothing['restrict_to_accepted']));

    $t->eq(
        'a comma separated list is accepted',
        NoHoldPayCheckout::acceptedTokens('BASE:USDC, BTC:BTC'),
        array('BASE:USDC', 'BTC:BTC')
    );
    $t->eq('an empty list stays empty', NoHoldPayCheckout::acceptedTokens(''), array());
    $t->eq('a non-list is empty', NoHoldPayCheckout::acceptedTokens(42), array());
    $t->eq(
        'a pair with a bad character is dropped',
        NoHoldPayCheckout::acceptedTokens(array('BASE:USD-C')),
        array()
    );

    // -------------------------------------------------------------------
    // The URL-rejection retry
    // -------------------------------------------------------------------

    $rejected = array('ok' => false, 'status' => 422, 'code' => 'VALIDATION_ERROR', 'data' => null);

    $t->true('a validation refusal looks like a rejected address', NoHoldPayCheckout::isUrlRejection($rejected));
    $t->false(
        'a success is never a rejected address',
        NoHoldPayCheckout::isUrlRejection(array('ok' => true, 'status' => 200, 'code' => null))
    );
    $t->false(
        'a server error is not a rejected address',
        NoHoldPayCheckout::isUrlRejection(array('ok' => false, 'status' => 500, 'code' => 'API_ERROR'))
    );
    // Narrow on purpose. The retry it triggers spends one of the cart's twelve
    // attempts, so a broader match would burn the budget on a failure that would
    // fail identically the second time.
    $t->false(
        'another kind of validation failure is not a rejected address',
        NoHoldPayCheckout::isUrlRejection(array(
            'ok' => false,
            'status' => 422,
            'code' => 'RESTRICT_TO_ACCEPTED_REQUIRES_ALLOWLIST',
        ))
    );

    $withUrls = array(
        'fiat_amount' => '49.99',
        'fiat_currency' => 'USD',
        'order_id' => 'ps-a1b2c3d4-42',
        'success_url' => 'https://shop.example.com/back',
        'cancel_url' => 'https://shop.example.com/back',
    );
    $t->true(
        'dropping the return links is worth one more attempt',
        NoHoldPayCheckout::shouldRetryWithoutUrls($rejected, $withUrls)
    );
    $t->false(
        'there is nothing to drop when no links were sent',
        NoHoldPayCheckout::shouldRetryWithoutUrls($rejected, NoHoldPayCheckout::withoutReturnUrls($withUrls))
    );
    $t->true(
        'one link on its own is still worth dropping',
        NoHoldPayCheckout::shouldRetryWithoutUrls(
            $rejected,
            array('order_id' => 'x', 'cancel_url' => 'https://shop.example.com/back')
        )
    );

    $dropped = NoHoldPayCheckout::withoutReturnUrls($withUrls);
    $t->false('the success link comes off', isset($dropped['success_url']));
    $t->false('the cancel link comes off', isset($dropped['cancel_url']));
    $t->eq('nothing else comes off with them', $dropped['order_id'], 'ps-a1b2c3d4-42');

    $t->true(
        'a conflict is recognised',
        NoHoldPayCheckout::isOrderIdConflict(array('ok' => false, 'status' => 409, 'code' => 'ORDER_ID_CONFLICT'))
    );
    $t->false(
        'a success is never a conflict',
        NoHoldPayCheckout::isOrderIdConflict(array('ok' => true, 'status' => 200, 'code' => 'ORDER_ID_CONFLICT'))
    );
    $t->false(
        'another refusal is not a conflict',
        NoHoldPayCheckout::isOrderIdConflict(array('ok' => false, 'status' => 400, 'code' => 'API_ERROR'))
    );

    // -------------------------------------------------------------------
    // Reading the create answer
    // -------------------------------------------------------------------

    $created = NoHoldPayCheckout::readCreated(array(
        'ok' => true,
        'status' => 201,
        'data' => array(
            'id' => 'pay_1',
            'checkout_url' => 'https://pay.example.com/c/1',
            'expires_at' => '2026-08-13T11:00:00Z',
            'status' => 'awaiting_payment',
        ),
    ));
    $t->eq('the payment id is read', $created['id'], 'pay_1');
    $t->eq('the checkout address is read', $created['checkout_url'], 'https://pay.example.com/c/1');
    $t->eq('the platform status is read', $created['status'], 'awaiting_payment');
    $t->eq(
        'the expiry is stored in the clock the rest of the row uses',
        NoHoldPayCheckout::expiryTimestamp($created['expires_at']),
        $wireExpiry
    );

    $t->null(
        'a refusal carries nothing to store',
        NoHoldPayCheckout::readCreated(array('ok' => false, 'status' => 500, 'data' => null))
    );
    // A payment with no id is one no webhook could ever bind back to this shop,
    // and an empty address sends the buyer nowhere.
    $t->null(
        'an answer with no payment id is unusable',
        NoHoldPayCheckout::readPayment(array('checkout_url' => 'https://pay.example.com/c/1'))
    );
    $t->null(
        'an answer with no checkout address is unusable',
        NoHoldPayCheckout::readPayment(array('id' => 'pay_1'))
    );
    $t->null(
        'an answer whose address is not http is unusable',
        NoHoldPayCheckout::readPayment(array('id' => 'pay_1', 'checkout_url' => 'javascript:alert(1)'))
    );
    $noExpiry = NoHoldPayCheckout::readPayment(array(
        'id' => 'pay_1',
        'checkout_url' => 'https://pay.example.com/c/1',
    ));
    $t->null('an answer with no expiry stores none', $noExpiry['expires_at']);

    // -------------------------------------------------------------------
    // Time
    // -------------------------------------------------------------------

    $t->eq('a wire timestamp is read', NoHoldPayCheckout::expiryTimestamp('2026-08-13T11:00:00Z'), $wireExpiry);
    $t->eq('a stored timestamp is read', NoHoldPayCheckout::expiryTimestamp('2026-08-13 11:00:00'), $rowExpiry);
    $t->null('an empty timestamp is unreadable', NoHoldPayCheckout::expiryTimestamp(''));
    $t->null('a non-string timestamp is unreadable', NoHoldPayCheckout::expiryTimestamp(1234567890));
    $t->null('nonsense is unreadable', NoHoldPayCheckout::expiryTimestamp('tomorrow-ish'));
    // MySQL accepts a zero date under the empty sql_mode a default merchant host
    // runs, and reading it as a real instant places the row thousands of years
    // in the past, which every expiry comparison here reads as long dead.
    $t->null('a zero date is unreadable', NoHoldPayCheckout::expiryTimestamp('0000-00-00 00:00:00'));
    $t->eq(
        'a stored expiry round trips to the same instant',
        NoHoldPayCheckout::expiryTimestamp(NoHoldPayCheckout::storedExpiry('2026-08-13T11:00:00Z')),
        $wireExpiry
    );
    $t->eq(
        'a stored expiry is in the form the column holds',
        preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', NoHoldPayCheckout::storedExpiry('2026-08-13T11:00:00Z')),
        1
    );
    $t->null('nothing readable stores nothing', NoHoldPayCheckout::storedExpiry('nonsense'));

    // -------------------------------------------------------------------
    // After the order is created
    // -------------------------------------------------------------------
    //
    // One cart legitimately becomes SEVERAL orders sharing one reference, so
    // the reference is how they are found and the cart is how they are proven.
    // The reference column is indexed without a unique constraint, so two carts
    // can collide on one, and a payment that adopted a stranger's order would
    // move that order's status on every later event.

    $orderRows = array(
        array('id_order' => 9, 'id_cart' => 42, 'current_state' => 40),
        array('id_order' => 8, 'id_cart' => 42, 'current_state' => 40),
        array('id_order' => 7, 'id_cart' => 99, 'current_state' => 40),
        array('id_order' => 8, 'id_cart' => 42, 'current_state' => 40),
        array('id_order' => 0, 'id_cart' => 42, 'current_state' => 40),
        array('id_cart' => 42, 'current_state' => 40),
        'not a row',
    );

    $t->eq(
        'every order of this cart is bound, once each, in order',
        NoHoldPayCheckout::filterOrdersForCart($orderRows, 42),
        array(8, 9)
    );
    $t->eq(
        'a stranger cart binds nothing of ours',
        NoHoldPayCheckout::filterOrdersForCart($orderRows, 99),
        array(7)
    );
    $t->eq('cart zero binds nothing', NoHoldPayCheckout::filterOrdersForCart($orderRows, 0), array());
    // A row that does not state its cart cannot be proven to be ours, and
    // binding it would be the same failure arrived at more politely.
    $t->eq(
        'a row with no cart is dropped',
        NoHoldPayCheckout::filterOrdersForCart(array(array('id_order' => 5)), 42),
        array()
    );

    $t->eq(
        'orders left in the status we asked for have not drifted',
        NoHoldPayCheckout::stateDrift(
            array(array('id_order' => 8, 'current_state' => 40), array('id_order' => 9, 'current_state' => 40)),
            40
        ),
        array()
    );
    $t->eq(
        'an order core moved elsewhere is reported',
        NoHoldPayCheckout::stateDrift(
            array(array('id_order' => 8, 'current_state' => 40), array('id_order' => 9, 'current_state' => 12)),
            40
        ),
        array(9)
    );
    // Unverifiable and verified-good must never collapse into one answer.
    $t->eq(
        'an order with no status counts as drifted',
        NoHoldPayCheckout::stateDrift(array(array('id_order' => 9)), 40),
        array(9)
    );
    $t->eq(
        'an unresolvable status makes everything drift',
        NoHoldPayCheckout::stateDrift(array(array('id_order' => 9, 'current_state' => 40)), 0),
        array(9)
    );

    // -------------------------------------------------------------------
    // The payment-method string
    // -------------------------------------------------------------------
    //
    // The column it lands in is re-validated on the whole order object every
    // time the order changes status, with a pattern that refuses the three
    // bracket characters, so a name that fails it does not fail at checkout, it
    // fails on the change that would mark the order paid.

    $t->eq('a plain name is left alone', NoHoldPayCheckout::paymentMethodName('NoHoldPay'), 'NoHoldPay');
    $t->eq(
        'brackets are removed rather than escaped',
        NoHoldPayCheckout::paymentMethodName('No<Hold>Pay{}'),
        'NoHoldPay'
    );
    $t->eq('an empty name falls back', NoHoldPayCheckout::paymentMethodName(''), 'NoHoldPay');
    $t->eq('a non-string name falls back', NoHoldPayCheckout::paymentMethodName(array()), 'NoHoldPay');
    $t->true(
        'a long name is capped to what the column holds',
        strlen(NoHoldPayCheckout::paymentMethodName(str_repeat('a', 400)))
            <= NoHoldPayCheckout::MAX_PAYMENT_METHOD_BYTES
    );

    // -------------------------------------------------------------------
    // Buyer-facing copy
    // -------------------------------------------------------------------

    $t->eq(
        'a cart under a chain minimum says so',
        NoHoldPayCheckout::buyerErrorFor('INVOICE_BELOW_CHAIN_MINIMUM'),
        NoHoldPayCheckout::BUYER_BELOW_MINIMUM
    );
    $t->true(
        'an exhausted prepaid balance reads as temporary',
        strpos(NoHoldPayCheckout::buyerErrorFor('INSUFFICIENT_BALANCE'), 'temporarily unavailable') !== false
    );
    // Naming a store's configuration fault on a public page leaks operational
    // detail and reads as a broken shop.
    $t->eq(
        'every other failure reads the same to the buyer',
        NoHoldPayCheckout::buyerErrorFor('X402_MERCHANT_ID_SALT_NOT_CONFIGURED'),
        NoHoldPayCheckout::buyerErrorFor('')
    );
    $t->eq(
        'a non-string code reads the same to the buyer',
        NoHoldPayCheckout::buyerErrorFor(null),
        NoHoldPayCheckout::buyerErrorFor('')
    );

    $copy = array(
        NoHoldPayCheckout::BUYER_UNAVAILABLE,
        NoHoldPayCheckout::BUYER_BUSY,
        NoHoldPayCheckout::BUYER_BELOW_MINIMUM,
        NoHoldPayCheckout::buyerErrorFor(''),
    );
    foreach ($copy as $index => $sentence) {
        $t->eq(
            'buyer sentence ' . $index . ' is plain ASCII with no prose semicolon',
            preg_match('/\A[ -~]+\z/', $sentence) === 1 && strpos($sentence, ';') === false,
            true
        );
    }

    $t->eq(
        'the description names the cart, because no order exists yet',
        NoHoldPayCheckout::description('Example Shop', 42),
        'Cart 42 at Example Shop'
    );
    $t->eq('a shop with no name still names the cart', NoHoldPayCheckout::description('', 42), 'Cart 42');
    $t->eq('there is nothing to describe without a cart', NoHoldPayCheckout::description('Example Shop', 0), '');
    $t->true(
        'a long shop name is capped to what the platform takes',
        strlen(NoHoldPayCheckout::description(str_repeat('a', 400), 42))
            <= NoHoldPayCheckout::DESCRIPTION_MAX_BYTES
    );
};
