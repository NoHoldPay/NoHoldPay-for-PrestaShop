<?php
/**
 * Layer-1 cases for the four surfaces a person actually sees.
 *
 * Everything asserted here is a decision, not a rendering: whether the payment
 * method is offered, whether a buyer may be sent back to a live checkout, which
 * stage a payment is at, which crypto figures may be shown, and what the
 * confirmation landing accepts. The templates that render these answers are
 * dumb on purpose, so this is where the rules are held.
 *
 * The display-companion cases are the ones to read twice. Crypto travels in the
 * smallest unit, so a figure rendered without its companion can be six orders of
 * magnitude out, and the refunded event is the live trap: it carries the raw
 * figure and no companion at all. The case below builds that exact shape and
 * asserts NOTHING comes back.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

return function ($t) {
    // --- the availability gate ----------------------------------------------

    $healthy = array(
        'module_active' => true,
        'api_key' => 'pk_live_' . str_repeat('a', 64),
        'webhook_secret' => 'whsec_' . str_repeat('b', 48),
        'awaiting_state_id' => 41,
        'schema_ok' => true,
        'amount' => '49.99',
        'minimum_total' => '0',
    );
    $without = function (array $overrides) use ($healthy) {
        return array_merge($healthy, $overrides);
    };

    $t->eq(
        'a shop with everything in place offers the method',
        NoHoldPaySurfaces::availabilityRefusal($healthy),
        NoHoldPaySurfaces::OFFERED
    );
    $t->true('and says so through the predicate', NoHoldPaySurfaces::isOffered($healthy));

    $t->eq(
        'a module switched off for the shop is not offered',
        NoHoldPaySurfaces::availabilityRefusal($without(array('module_active' => false))),
        NoHoldPaySurfaces::NOT_OFFERED_INACTIVE
    );
    $t->eq(
        'a missing active flag reads as off rather than as on',
        NoHoldPaySurfaces::availabilityRefusal(array()),
        NoHoldPaySurfaces::NOT_OFFERED_INACTIVE
    );
    $t->eq(
        'no API key at all',
        NoHoldPaySurfaces::availabilityRefusal($without(array('api_key' => ''))),
        NoHoldPaySurfaces::NOT_OFFERED_NO_API_KEY
    );
    $t->eq(
        'a key whose prefix names neither mode is no key',
        NoHoldPaySurfaces::availabilityRefusal($without(array('api_key' => 'sk_live_' . str_repeat('a', 64)))),
        NoHoldPaySurfaces::NOT_OFFERED_NO_API_KEY
    );
    // The one that would otherwise take money it could never credit.
    $t->eq(
        'no webhook secret withdraws the method',
        NoHoldPaySurfaces::availabilityRefusal($without(array('webhook_secret' => ''))),
        NoHoldPaySurfaces::NOT_OFFERED_NO_WEBHOOK_SECRET
    );
    $t->eq(
        'a secret of nothing but spaces is no secret',
        NoHoldPaySurfaces::availabilityRefusal($without(array('webhook_secret' => '   '))),
        NoHoldPaySurfaces::NOT_OFFERED_NO_WEBHOOK_SECRET
    );
    $t->eq(
        'an unresolvable awaiting status leaves an order nowhere to go',
        NoHoldPaySurfaces::availabilityRefusal($without(array('awaiting_state_id' => 0))),
        NoHoldPaySurfaces::NOT_OFFERED_NO_AWAITING_STATUS
    );
    $t->eq(
        'an awaiting status arriving as a numeric string still resolves',
        NoHoldPaySurfaces::availabilityRefusal($without(array('awaiting_state_id' => '41'))),
        NoHoldPaySurfaces::OFFERED
    );
    $t->eq(
        'tables that could not be proven withdraw the method',
        NoHoldPaySurfaces::availabilityRefusal($without(array('schema_ok' => false))),
        NoHoldPaySurfaces::NOT_OFFERED_SCHEMA
    );
    $t->eq(
        'a schema fact the caller could not gather is not read as fine',
        NoHoldPaySurfaces::availabilityRefusal($without(array('schema_ok' => null))),
        NoHoldPaySurfaces::NOT_OFFERED_SCHEMA
    );
    $t->eq(
        'a cart total that is not an amount',
        NoHoldPaySurfaces::availabilityRefusal($without(array('amount' => null))),
        NoHoldPaySurfaces::NOT_OFFERED_NO_QUOTE
    );
    $t->eq(
        'a cart total carrying a trailing newline is not an amount',
        NoHoldPaySurfaces::availabilityRefusal($without(array('amount' => "49.99\n"))),
        NoHoldPaySurfaces::NOT_OFFERED_NO_QUOTE
    );
    $t->eq(
        'a cart under the configured floor',
        NoHoldPaySurfaces::availabilityRefusal($without(array('amount' => '9.99', 'minimum_total' => '10'))),
        NoHoldPaySurfaces::NOT_OFFERED_BELOW_MINIMUM
    );
    $t->eq(
        'a cart exactly at the floor is offered',
        NoHoldPaySurfaces::availabilityRefusal($without(array('amount' => '10', 'minimum_total' => '10.00'))),
        NoHoldPaySurfaces::OFFERED
    );
    $t->eq(
        'an unreadable floor is treated as no floor',
        NoHoldPaySurfaces::availabilityRefusal($without(array('amount' => '9.99', 'minimum_total' => 'ten'))),
        NoHoldPaySurfaces::OFFERED
    );
    // The order is what decides which single reason the merchant is shown, and
    // the most actionable one has to win.
    $t->eq(
        'a shop failing several checks reports the first of them',
        NoHoldPaySurfaces::availabilityRefusal(array(
            'module_active' => true,
            'api_key' => '',
            'webhook_secret' => '',
            'awaiting_state_id' => 0,
            'schema_ok' => false,
            'amount' => null,
        )),
        NoHoldPaySurfaces::NOT_OFFERED_NO_API_KEY
    );

    // --- the resume predicate ------------------------------------------------

    $now = 1800000000;
    $live = array(
        'payment_id' => '6f1d0f6a-6b0e-4a4a-9f2a-3c2b1d0e9f88',
        'status' => 'awaiting_payment',
        'checkout_url' => 'https://pay.example.com/c/6f1d0f6a',
        'expires_at' => date('Y-m-d H:i:s', $now + 900),
        'applied_at' => null,
    );
    $payment = function (array $overrides) use ($live) {
        return array_merge($live, $overrides);
    };

    $t->eq(
        'a live unsettled payment may be resumed',
        NoHoldPaySurfaces::resumeRefusal($live, false, $now),
        NoHoldPaySurfaces::RESUME_OK
    );
    $t->true('and the resume predicate agrees', NoHoldPaySurfaces::mayResume($live, false, $now));
    $t->eq(
        'the link is the stored address, verbatim',
        NoHoldPaySurfaces::resumeUrl($live),
        'https://pay.example.com/c/6f1d0f6a'
    );

    $t->eq(
        'an order already paid by anything withdraws the link',
        NoHoldPaySurfaces::resumeRefusal($live, true, $now),
        NoHoldPaySurfaces::RESUME_ORDER_PAID
    );
    $t->eq(
        'a payment this module already recorded withdraws the link',
        NoHoldPaySurfaces::resumeRefusal(
            $payment(array('applied_at' => '2026-08-17 09:00:00')),
            false,
            $now
        ),
        NoHoldPaySurfaces::RESUME_APPLIED
    );
    // A zero date is not a stamp. Reading one as applied would withdraw the link
    // from a buyer who still has to pay.
    $t->eq(
        'a zero applied date is not a recorded payment',
        NoHoldPaySurfaces::resumeRefusal(
            $payment(array('applied_at' => '0000-00-00 00:00:00')),
            false,
            $now
        ),
        NoHoldPaySurfaces::RESUME_OK
    );
    $t->eq(
        'a closed payment withdraws the link',
        NoHoldPaySurfaces::resumeRefusal($payment(array('status' => 'cancelled')), false, $now),
        NoHoldPaySurfaces::RESUME_TERMINAL
    );
    $t->eq(
        'an underpaid payment keeps it, because a top-up pays the same address',
        NoHoldPaySurfaces::resumeRefusal($payment(array('status' => 'underpaid')), false, $now),
        NoHoldPaySurfaces::RESUME_OK
    );
    $t->eq(
        'no stored address',
        NoHoldPaySurfaces::resumeRefusal($payment(array('checkout_url' => '')), false, $now),
        NoHoldPaySurfaces::RESUME_NO_CHECKOUT_URL
    );
    // Escaping alone leaves this harmless in the markup and perfectly functional
    // when clicked, so the scheme is proven rather than escaped around.
    $t->eq(
        'an address whose scheme is not http refuses the link',
        NoHoldPaySurfaces::resumeRefusal(
            $payment(array('checkout_url' => 'javascript:alert(1)')),
            false,
            $now
        ),
        NoHoldPaySurfaces::RESUME_NO_CHECKOUT_URL
    );
    $t->eq(
        'and no address comes back for it either',
        NoHoldPaySurfaces::resumeUrl($payment(array('checkout_url' => 'javascript:alert(1)'))),
        ''
    );
    $t->eq(
        'an address stored as something other than a string is not an address',
        NoHoldPaySurfaces::resumeUrl($payment(array('checkout_url' => array('https://pay.example.com/')))),
        ''
    );
    $t->eq(
        'an expiry that cannot be read cannot be bounded in time',
        NoHoldPaySurfaces::resumeRefusal($payment(array('expires_at' => null)), false, $now),
        NoHoldPaySurfaces::RESUME_EXPIRY_UNREADABLE
    );
    $t->eq(
        'a zero expiry date is unreadable rather than long past',
        NoHoldPaySurfaces::resumeRefusal(
            $payment(array('expires_at' => '0000-00-00 00:00:00')),
            false,
            $now
        ),
        NoHoldPaySurfaces::RESUME_EXPIRY_UNREADABLE
    );
    $t->eq(
        'the last second of the window still offers the link',
        NoHoldPaySurfaces::resumeRefusal(
            $payment(array('expires_at' => date('Y-m-d H:i:s', $now))),
            false,
            $now
        ),
        NoHoldPaySurfaces::RESUME_OK
    );
    // Stricter than the redirect controller's reuse window on purpose: that one
    // asks whether a second payment may be minted beside a first, this one asks
    // whether to invite a buyer to send money now.
    $t->eq(
        'one second past the window withdraws the link',
        NoHoldPaySurfaces::resumeRefusal(
            $payment(array('expires_at' => date('Y-m-d H:i:s', $now - 1))),
            false,
            $now
        ),
        NoHoldPaySurfaces::RESUME_EXPIRED
    );
    $t->false(
        'and the predicate agrees',
        NoHoldPaySurfaces::mayResume(
            $payment(array('expires_at' => date('Y-m-d H:i:s', $now - 1))),
            false,
            $now
        )
    );

    // --- stage ---------------------------------------------------------------

    $t->eq(
        'a payment nothing has happened to is waiting',
        NoHoldPaySurfaces::stageFor($live, '', false, $now),
        NoHoldPaySurfaces::STAGE_WAITING
    );
    $t->eq(
        'the order status is what says a payment is confirming',
        NoHoldPaySurfaces::stageFor($live, NoHoldPayStates::CONFIRMING, false, $now),
        NoHoldPaySurfaces::STAGE_CONFIRMING
    );
    $t->eq(
        'and what says part of the amount arrived',
        NoHoldPaySurfaces::stageFor($live, NoHoldPayStates::UNDERPAID, false, $now),
        NoHoldPaySurfaces::STAGE_UNDERPAID
    );
    $t->eq(
        'a recorded payment is paid',
        NoHoldPaySurfaces::stageFor(
            $payment(array('applied_at' => '2026-08-17 09:00:00')),
            '',
            false,
            $now
        ),
        NoHoldPaySurfaces::STAGE_PAID
    );
    $t->eq(
        'a confirmed status is paid',
        NoHoldPaySurfaces::stageFor($payment(array('status' => 'confirmed')), '', false, $now),
        NoHoldPaySurfaces::STAGE_PAID
    );
    $t->eq(
        'an overpaid status is paid rather than closed',
        NoHoldPaySurfaces::stageFor($payment(array('status' => 'overpaid')), '', false, $now),
        NoHoldPaySurfaces::STAGE_PAID
    );
    $t->eq(
        'an order paid by another method reads as paid here too',
        NoHoldPaySurfaces::stageFor($live, '', true, $now),
        NoHoldPaySurfaces::STAGE_PAID
    );
    $t->eq(
        'a zero applied date does not make an unpaid order look paid',
        NoHoldPaySurfaces::stageFor(
            $payment(array('applied_at' => '0000-00-00 00:00:00')),
            '',
            false,
            $now
        ),
        NoHoldPaySurfaces::STAGE_WAITING
    );
    $t->eq(
        'a cancelled payment is closed',
        NoHoldPaySurfaces::stageFor($payment(array('status' => 'cancelled')), '', false, $now),
        NoHoldPaySurfaces::STAGE_CLOSED
    );
    $t->eq(
        'a reversed payment is closed',
        NoHoldPaySurfaces::stageFor($payment(array('status' => 'expired_reorged')), '', false, $now),
        NoHoldPaySurfaces::STAGE_CLOSED
    );
    // Paid wins over closed, because a refunded payment was money that arrived
    // and the order carries a recorded payment either way.
    $t->eq(
        'a payment recorded and later refunded still reads as paid',
        NoHoldPaySurfaces::stageFor(
            $payment(array('status' => 'refunded', 'applied_at' => '2026-08-17 09:00:00')),
            '',
            false,
            $now
        ),
        NoHoldPaySurfaces::STAGE_PAID
    );
    $t->eq(
        'a stamped expiry is expired',
        NoHoldPaySurfaces::stageFor(
            $payment(array('expired_at' => '2026-08-17 09:00:00')),
            '',
            false,
            $now
        ),
        NoHoldPaySurfaces::STAGE_EXPIRED
    );
    $t->eq(
        'a window that simply passed is expired without anything stamping it',
        NoHoldPaySurfaces::stageFor(
            $payment(array('expires_at' => date('Y-m-d H:i:s', $now - 1))),
            '',
            false,
            $now
        ),
        NoHoldPaySurfaces::STAGE_EXPIRED
    );
    // The pre-confirmation trail outranks the expiry: a payment seen on chain in
    // the last seconds of its window is confirming, not expired.
    $t->eq(
        'a confirming payment past its window is still confirming',
        NoHoldPaySurfaces::stageFor(
            $payment(array('expires_at' => date('Y-m-d H:i:s', $now - 1))),
            NoHoldPayStates::CONFIRMING,
            false,
            $now
        ),
        NoHoldPaySurfaces::STAGE_CONFIRMING
    );

    $stages = array(
        NoHoldPaySurfaces::STAGE_WAITING,
        NoHoldPaySurfaces::STAGE_CONFIRMING,
        NoHoldPaySurfaces::STAGE_UNDERPAID,
        NoHoldPaySurfaces::STAGE_PAID,
        NoHoldPaySurfaces::STAGE_EXPIRED,
        NoHoldPaySurfaces::STAGE_CLOSED,
    );
    $titles = array();
    $guidance = array();
    foreach ($stages as $stage) {
        $titles[] = NoHoldPaySurfaces::stageTitle($stage);
        $guidance[] = NoHoldPaySurfaces::buyerGuidance($stage);
    }
    $t->eq('every stage has its own caption', count(array_unique($titles)), count($stages));
    $t->eq('every stage has its own guidance', count(array_unique($guidance)), count($stages));
    $t->eq(
        'an unrecognised stage still answers something a page can print',
        NoHoldPaySurfaces::stageTitle('nonsense'),
        'Payment status'
    );
    $t->eq(
        'and falls back to the waiting guidance rather than to nothing',
        NoHoldPaySurfaces::buyerGuidance('nonsense'),
        NoHoldPaySurfaces::buyerGuidance(NoHoldPaySurfaces::STAGE_WAITING)
    );
    // Buyer-facing copy, so the punctuation rule applies: ASCII only, and no
    // semicolon joining two clauses.
    foreach ($guidance as $index => $sentence) {
        $t->eq(
            'stage guidance ' . $index . ' is plain ASCII with no joining semicolon',
            preg_match('/\A[\x20-\x7E]+\z/', $sentence) === 1 && strpos($sentence, ';') === false,
            true
        );
    }

    // The label on the resume link and the guidance beside it are printed
    // together, so a stage where the guidance says the payment has been seen
    // must not carry a button that says to pay for the order. Between them they
    // would say the money is both received and owed, and a buyer resolves that
    // by paying twice.
    $t->eq(
        'a payment nothing arrived for asks the buyer to pay',
        NoHoldPaySurfaces::resumeLabel(NoHoldPaySurfaces::STAGE_WAITING),
        'Pay for this order'
    );
    $t->eq(
        'a confirming payment does not ask for payment again',
        NoHoldPaySurfaces::resumeLabel(NoHoldPaySurfaces::STAGE_CONFIRMING),
        'Open the payment page'
    );
    $t->eq(
        'an underpaid payment asks for the rest',
        NoHoldPaySurfaces::resumeLabel(NoHoldPaySurfaces::STAGE_UNDERPAID),
        'Send the rest of the payment'
    );
    $t->eq(
        'an unrecognised stage still labels the link with something',
        NoHoldPaySurfaces::resumeLabel('nonsense'),
        'Pay for this order'
    );

    // A closed status is one the checkout layer already refuses to reuse. If
    // these two lists ever disagree, a buyer is offered a link to a payment the
    // redirect controller would refuse to hand back.
    foreach (NoHoldPaySurfaces::closedStatuses() as $status) {
        $t->true(
            'the closed status ' . $status . ' is terminal to the checkout layer too',
            NoHoldPayCheckout::isTerminalStatus($status)
        );
    }
    foreach (NoHoldPaySurfaces::paidStatuses() as $status) {
        $t->true(
            'the paid status ' . $status . ' is terminal to the checkout layer too',
            NoHoldPayCheckout::isTerminalStatus($status)
        );
    }
    $t->eq(
        'paid and closed statuses are disjoint',
        array_intersect(NoHoldPaySurfaces::paidStatuses(), NoHoldPaySurfaces::closedStatuses()),
        array()
    );

    // --- which crypto figures may be shown -----------------------------------

    $figures = NoHoldPaySurfaces::displayFigures(array(
        'display_amount' => '0.00042 BTC',
        'display_amount_received' => '0.00042 BTC',
        'fiat_amount' => '49.99',
    ));
    $t->eq(
        'the companions are read',
        $figures,
        array('Amount to pay' => '0.00042 BTC', 'Received' => '0.00042 BTC')
    );

    // THE TRAP. payment.refunded emits the raw smallest-unit figure with no
    // companion beside it. 13300 satoshi is about eight dollars, and rendering
    // it raw reads as 13,300 BTC.
    $t->eq(
        'a refunded payload carrying only the raw figure shows nothing at all',
        NoHoldPaySurfaces::displayFigures(array('amount_received' => '13300')),
        array()
    );
    $t->eq(
        'and neither does a raw shortfall or a raw surplus',
        NoHoldPaySurfaces::displayFigures(array('shortfall' => '13300', 'overpaid_amount' => '500')),
        array()
    );
    $t->eq(
        'a companion carrying a float is refused rather than printed',
        NoHoldPaySurfaces::displayFigures(array('display_amount' => 0.00042)),
        array()
    );
    $t->eq(
        'a companion carrying true is refused, because it would print as 1',
        NoHoldPaySurfaces::displayFigures(array('display_shortfall' => true)),
        array()
    );
    $t->eq(
        'a companion carrying a structure is refused',
        NoHoldPaySurfaces::displayFigures(array('display_amount' => array('0.1 BTC'))),
        array()
    );
    $t->eq(
        'an empty companion produces no row rather than an empty one',
        NoHoldPaySurfaces::displayFigures(array('display_amount' => '   ')),
        array()
    );
    $t->eq(
        'an integer companion is read',
        NoHoldPaySurfaces::displayFigures(array('display_shortfall' => 5)),
        array('Short by' => '5')
    );
    $t->eq(
        'the figures come back in one fixed order whatever order they arrived in',
        array_keys(NoHoldPaySurfaces::displayFigures(array(
            'display_shortfall' => '1 XMR',
            'display_amount' => '2 XMR',
            'display_overpaid_amount' => '3 XMR',
            'display_amount_received' => '4 XMR',
        ))),
        array('Amount to pay', 'Received', 'Surplus', 'Short by')
    );
    $t->eq('nothing at all is nothing at all', NoHoldPaySurfaces::displayFigures(array()), array());

    // --- the token guarding the back-office action ---------------------------
    //
    // It lives with the surfaces because it exists for exactly one of them: the
    // button on the order panel that can record a payment. PrestaShop 9 hands
    // out a RANDOMIZED form of its own token on every call, so the obvious
    // implementation - render the platform's token into the page and compare it
    // with hash_equals when it comes back - can never pass there, and passes
    // perfectly on PrestaShop 8. Measured on 9.1.4: two loads of one order page
    // in one session carried two different tokens.

    $secret = str_repeat('7f3a', 16);
    $token = NoHoldPaySettings::pageToken(1, $secret);

    $t->eq('the page token is a sha256 digest', strlen($token), 64);
    $t->eq(
        'the same employee and secret answer the same token every time',
        NoHoldPaySettings::pageToken(1, $secret),
        $token
    );
    $t->true(
        'a different employee gets a different token',
        NoHoldPaySettings::pageToken(2, $secret) !== $token
    );
    $t->true(
        'a different shop secret gives a different token',
        NoHoldPaySettings::pageToken(1, str_repeat('0a1b', 16)) !== $token
    );
    $t->eq('an employee id arriving as a string is read', NoHoldPaySettings::pageToken('1', $secret), $token);
    // Fail closed, every time. Callers treat the empty string as a refusal, so
    // an unknown employee cannot act at all rather than acting under a token
    // that happens to match nothing.
    $t->eq('no employee produces no token', NoHoldPaySettings::pageToken(0, $secret), '');
    $t->eq('a negative employee produces no token', NoHoldPaySettings::pageToken(-1, $secret), '');
    $t->eq('a structure is not an employee', NoHoldPaySettings::pageToken(array(1), $secret), '');
    $t->eq('no secret produces no token', NoHoldPaySettings::pageToken(1, ''), '');
    $t->eq('a secret too short to key with produces no token', NoHoldPaySettings::pageToken(1, 'abc'), '');
    $t->eq('a secret that is not a string produces no token', NoHoldPaySettings::pageToken(1, null), '');

    // --- the confirmation landing --------------------------------------------

    $key = str_repeat('a1b2', 8);
    $other = str_repeat('c3d4', 8);

    $t->eq('a plain id is read', NoHoldPaySurfaces::requestId('42'), 42);
    $t->eq('an integer id is read', NoHoldPaySurfaces::requestId(42), 42);
    $t->eq('surrounding space is trimmed', NoHoldPaySurfaces::requestId(' 42 '), 42);
    // (int) '12abc' is 12, which would send a controller looking up a row
    // nobody named.
    $t->eq('an id with a tail is refused, not truncated', NoHoldPaySurfaces::requestId('12abc'), 0);
    $t->eq('a negative id is refused', NoHoldPaySurfaces::requestId('-1'), 0);
    $t->eq('a zero id is refused', NoHoldPaySurfaces::requestId('0'), 0);
    $t->eq('an absurdly long id is refused', NoHoldPaySurfaces::requestId(str_repeat('9', 11)), 0);
    // An array reaching a bare (int) cast is a warning, and a warning printed
    // before PrestaShop opens its buffer sends headers.
    $t->eq('a structure is refused', NoHoldPaySurfaces::requestId(array('42')), 0);
    $t->eq('nothing at all is refused', NoHoldPaySurfaces::requestId(null), 0);

    $t->eq('a cart key is read', NoHoldPaySurfaces::confirmKey($key), $key);
    $t->eq('a key with the wrong length is refused', NoHoldPaySurfaces::confirmKey(substr($key, 0, 31)), '');
    $t->eq('a key with a non-hex byte is refused', NoHoldPaySurfaces::confirmKey(str_repeat('g', 32)), '');
    $t->eq('a key arriving with trailing whitespace is trimmed', NoHoldPaySurfaces::confirmKey($key . "\n"), $key);
    $t->eq('a key with a newline inside it is refused', NoHoldPaySurfaces::confirmKey("a1b2\n" . substr($key, 5)), '');
    $t->eq('a structure is not a key', NoHoldPaySurfaces::confirmKey(array($key)), '');

    $t->eq(
        'a request naming a cart and carrying its key is accepted',
        NoHoldPaySurfaces::confirmRefusal('42', $key, $key),
        NoHoldPaySurfaces::CONFIRM_OK
    );
    $t->eq(
        'a request naming no cart is refused first',
        NoHoldPaySurfaces::confirmRefusal('', $key, $key),
        NoHoldPaySurfaces::CONFIRM_NO_CART
    );
    $t->eq(
        'a request carrying no key is refused',
        NoHoldPaySurfaces::confirmRefusal('42', '', $key),
        NoHoldPaySurfaces::CONFIRM_NO_KEY
    );
    $t->eq(
        'a key belonging to another cart is refused',
        NoHoldPaySurfaces::confirmRefusal('42', $other, $key),
        NoHoldPaySurfaces::CONFIRM_KEY_MISMATCH
    );
    // hash_equals('', '') is true, so a cart that could not be read would
    // otherwise admit a request carrying nothing at all.
    $t->eq(
        'a cart with no key of its own admits nobody',
        NoHoldPaySurfaces::confirmRefusal('42', $key, ''),
        NoHoldPaySurfaces::CONFIRM_KEY_MISMATCH
    );
    $t->eq(
        'and cannot be satisfied by sending an empty key either',
        NoHoldPaySurfaces::confirmRefusal('42', '', ''),
        NoHoldPaySurfaces::CONFIRM_NO_KEY
    );
    $t->eq(
        'a key differing only in case is refused, because the stored one is what was written',
        NoHoldPaySurfaces::confirmRefusal('42', strtoupper($key), $key),
        NoHoldPaySurfaces::CONFIRM_KEY_MISMATCH
    );

    // -------------------------------------------------------------------
    // The answer a MERCHANT reads
    //
    // The buyer's caption and the merchant's answer are two different
    // sentences about one stage, and they have to stay two. The buyer is
    // told where their payment has got to. The merchant is answering one
    // question - was I paid - and a caption addressed to the buyer, on the
    // merchant's own order screen, answers somebody else's.
    // -------------------------------------------------------------------

    $answers = array();
    foreach ($stages as $stage) {
        $answers[] = NoHoldPaySurfaces::merchantAnswer($stage);
    }
    $t->eq('every stage has its own merchant answer', count(array_unique($answers)), count($stages));
    $t->eq(
        'an unrecognised stage still answers something a panel can print',
        NoHoldPaySurfaces::merchantAnswer('nonsense'),
        'Payment status unknown'
    );
    // The panel leads with this line, so it is merchant-facing copy and the
    // punctuation rule applies: ASCII only, and no semicolon joining two
    // clauses.
    foreach ($answers as $index => $sentence) {
        $t->eq(
            'merchant answer ' . $index . ' is plain ASCII with no joining semicolon',
            preg_match('/\A[\x20-\x7E]+\z/', $sentence) === 1 && strpos($sentence, ';') === false,
            true
        );
    }
    foreach ($stages as $stage) {
        $t->true(
            'the merchant answer for ' . $stage . ' is not the buyer caption',
            NoHoldPaySurfaces::merchantAnswer($stage) !== NoHoldPaySurfaces::stageTitle($stage)
        );
    }
    // The two stages a merchant most needs to tell apart say so in words
    // rather than only in a colour, because the panel colours this line and
    // a merchant may be the one person on the team who cannot read that.
    $t->true(
        'the paid answer says paid',
        strpos(strtolower(NoHoldPaySurfaces::merchantAnswer(NoHoldPaySurfaces::STAGE_PAID)), 'paid') !== false
    );
    foreach (array(
        NoHoldPaySurfaces::STAGE_WAITING,
        NoHoldPaySurfaces::STAGE_EXPIRED,
        NoHoldPaySurfaces::STAGE_CLOSED,
    ) as $unpaid) {
        $t->true(
            'the ' . $unpaid . ' answer says not paid',
            strpos(strtolower(NoHoldPaySurfaces::merchantAnswer($unpaid)), 'not paid') === 0
        );
    }

    // -------------------------------------------------------------------
    // The back-office order panel
    //
    // A merchant opening an order asks one question, and the answer used to
    // be rows six and nine of a ten-row table, in the same grey as the
    // payment identifier. The panel now leads with the answer and offers the
    // one action, and everything else is reference material behind the
    // browser's own disclosure.
    //
    // Read from the template rather than rendered, because the module class
    // cannot be constructed without a shop. What is asserted is ORDER and
    // GATING, which is exactly what a rendering test of one fixture would
    // not have caught.
    // -------------------------------------------------------------------

    $panelFile = dirname(dirname(__DIR__)) . '/noholdpay/views/templates/hook/admin_order.tpl';
    $panel = is_file($panelFile) ? (string) file_get_contents($panelFile) : '';
    $t->true('the order panel template was read', $panel !== '');

    $answerAt = strpos($panel, 'class="nhp-answer ');
    $actionAt = strpos($panel, 'id="nhp-reverify"');
    $detailsAt = strpos($panel, '<details class="nhp-order-details">');
    $factsAt = strpos($panel, 'class="table nhp-facts"');

    $t->true('the panel prints the answer', $answerAt !== false);
    $t->true('the panel offers the action', $actionAt !== false);
    $t->true('the panel carries a disclosure', $detailsAt !== false);
    $t->true(
        'the answer comes before the action',
        $answerAt !== false && $actionAt !== false && $answerAt < $actionAt
    );
    $t->true(
        'the action comes before the disclosure',
        $actionAt !== false && $detailsAt !== false && $actionAt < $detailsAt
    );
    $t->true(
        'the facts table is inside the disclosure rather than in front of it',
        $factsAt !== false && $detailsAt !== false && $detailsAt < $factsAt
    );
    // The delivery log and the linked orders moved with it. Nothing was
    // deleted from this panel - all of it is one click away.
    foreach (array('nhp-deliveries', 'nhp-orders', 'What NoHoldPay has sent') as $moved) {
        $movedAt = strpos($panel, $moved);
        $t->true(
            $moved . ' is inside the disclosure',
            $movedAt !== false && $detailsAt !== false && $detailsAt < $movedAt
        );
    }
    // NO SCRIPT OPENS IT. A details element is the browser's own disclosure,
    // so the panel still opens and closes on a back office with JavaScript
    // off - which is also the state it is in when a script belonging to
    // something else on the order page has thrown.
    $t->true(
        'nothing on the panel toggles the disclosure by hand',
        strpos($panel, 'onclick') === false && strpos($panel, 'data-toggle') === false
    );

    // ONE ORDER IS THE ORDINARY CASE, and on it the list of orders a payment
    // covers explains a situation the merchant is not in. It renders only
    // when there is genuinely more than one, which is exactly when a payment
    // that correctly credited two orders would otherwise look like a double
    // payment.
    $t->true(
        'the linked-order list is gated on there being more than one',
        strpos($panel, '{if $nhp_orders_count > 1}') !== false
    );
    $multiAt = strpos($panel, '{if $nhp_orders_count > 1}');
    $packagesAt = strpos($panel, 'more than one package');
    $listAt = strpos($panel, 'class="table nhp-orders"');
    $t->true(
        'the several-packages explanation is inside that gate',
        $multiAt !== false && $packagesAt !== false && $multiAt < $packagesAt
    );
    $t->true(
        'and so is the table it explains',
        $multiAt !== false && $listAt !== false && $multiAt < $listAt
    );
    // An EMPTY list is a third case rather than the single-order one: the
    // module reads that list out of its own records, and the only way it
    // comes back empty is that the read failed. That is worth a sentence.
    $t->true(
        'an unreadable list says so instead of rendering as one order',
        strpos($panel, '{elseif !$nhp_orders_count}') !== false
    );

    // Back-office Smarty does NOT autoescape, and this panel prints the
    // order reference a merchant typed as well as everything the API sent.
    // PrestaShop answers its escape modifier with the value untouched
    // wherever the autoescape is already on, so this one spelling is right
    // in both offices and there is no reason for a bare tag anywhere here.
    $panelTags = array();
    $panelMatches = array();
    preg_match_all('/\{\$[^}]*\}/', $panel, $panelMatches);
    if (isset($panelMatches[0]) && is_array($panelMatches[0])) {
        $panelTags = $panelMatches[0];
    }
    $t->true('the order panel prints values', count($panelTags) > 10);
    $barePanel = array();
    foreach ($panelTags as $tag) {
        if (strpos($tag, "escape:'html':'UTF-8'") === false) {
            $barePanel[] = $tag;
        }
    }
    $t->eq('every value the order panel prints is escaped at the sink', $barePanel, array());

    // -------------------------------------------------------------------
    // The webhook address and its Copy button
    //
    // They were two stacked controls with the confirmation floating beside
    // the button, so the layout moved sideways at the moment the merchant
    // was reading it. They are one Bootstrap 3 input-group now - the markup
    // the back office already draws a field-and-button pair with - and the
    // confirmation has a block of its own that holds its height before it
    // says anything.
    // -------------------------------------------------------------------

    $configFile = dirname(dirname(__DIR__)) . '/noholdpay/views/templates/admin/configure.tpl';
    $config = is_file($configFile) ? (string) file_get_contents($configFile) : '';
    $t->true('the configuration panel template was read', $config !== '');
    $t->true(
        'the address and its button are one input group',
        strpos($config, '<div class="input-group nhp-copy-row">') !== false
            && strpos($config, '<span class="input-group-btn">') !== false
    );
    $groupOpensAt = strpos($config, '<div class="input-group nhp-copy-row">');
    $saidAt = strpos($config, 'id="nhp-copy-said"');
    $t->true(
        'the confirmation is outside the group rather than floating in it',
        $groupOpensAt !== false && $saidAt !== false && $groupOpensAt < $saidAt
            && strpos($config, '<span class="nhp-copy-said"') === false
    );
    // It is announced when it fills in, because a merchant who copied by
    // keyboard is not looking at the spot it appears in.
    $t->true(
        'the confirmation announces itself',
        strpos($config, 'role="status"') !== false && strpos($config, 'aria-live="polite"') !== false
    );
    // The height is reserved in the stylesheet, which is the whole point of
    // giving it a block of its own.
    $css = (string) file_get_contents(dirname(dirname(__DIR__)) . '/noholdpay/views/css/admin.css');
    $t->true(
        'the confirmation holds its height before it speaks',
        strpos($css, '.nhp-panel .nhp-copy-said {') !== false && strpos($css, 'min-height: 20px;') !== false
    );
    // The width belongs on the GROUP. An input-group is display:table and
    // its form-control is a table-cell, so a width declared on the field is
    // the thing that left the two of them stacked.
    $ruleBody = function ($selector) use ($css) {
        $at = strpos($css, $selector . ' {');
        if ($at === false) {
            return '';
        }
        $end = strpos($css, '}', $at);

        return $end === false ? '' : substr($css, $at, $end - $at);
    };
    $t->true(
        'the group carries the width',
        strpos($ruleBody('.nhp-panel .nhp-copy-row'), 'width:') !== false
    );
    $t->true(
        'and the field inside it declares none of its own',
        $ruleBody('.nhp-panel .nhp-url') !== ''
            && strpos($ruleBody('.nhp-panel .nhp-url'), 'width') === false
    );
};
