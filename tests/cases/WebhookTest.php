<?php

return function ($t) {
    $secret = 'whsec_prestashop_test';
    $body = '{"id":"evt_01","event":"payment.confirmed","data":{"payment_id":"pay_1"}}';
    $stamp = '1750000000';
    $clock = 1750000000;
    $len = strlen($body);

    // Every expectation is derived from the scheme rather than pasted, so a
    // change to the signed string fails here instead of quietly passing.
    $good = hash_hmac('sha256', $stamp . '.' . $body, $secret);

    // Well-formed lowercase hex of digest length that will never match.
    $decoyA = str_repeat('a', 64);
    $decoyB = str_repeat('b', 64);
    $wrongSecret = hash_hmac('sha256', $stamp . '.' . $body, 'a_different_secret');

    // The single most likely implementation error: hashing the body alone and
    // leaving the timestamp unsigned, which turns the skew check into theatre.
    $noPrefix = hash_hmac('sha256', $body, $secret);

    // Right scheme, wrong timestamp.
    $wrongStamp = hash_hmac('sha256', '1750000001.' . $body, $secret);

    $mismatch = 'signature_mismatch:bodylen=' . $len;

    // ------------------------------------------------------------------
    // parseSignatureHeader
    //
    // The rotation cases are the load-bearing ones. The platform emits several
    // v1 values while a secret is being replaced, in either the repeated-key or
    // the bare-continuation shape, and a parser that keeps only the first
    // rejects every delivery for the whole window.
    // ------------------------------------------------------------------
    $parseCases = [
        ['parse refuses a non-string header', null, null],
        ['parse refuses an array header', ['t' => 1], null],
        ['parse refuses an empty header', '', null],
        ['parse refuses a whitespace-only header', "  \t ", null],
        ['parse refuses a bare word', 'hello', null],
        ['parse refuses an unknown key on its own', 'foo=bar', null],
        ['parse refuses a header whose only candidate is not hex', 'v1=zzz', null],
        ['parse returns a t with no candidates', 't=' . $stamp, ['t' => $stamp, 'v1' => []]],
        ['parse returns candidates with no t', 'v1=' . $good, ['t' => null, 'v1' => [$good]]],
        [
            'parse reports a blank t as an empty string, not as absent',
            't=,v1=' . $good,
            ['t' => '', 'v1' => [$good]],
        ],
        [
            'parse reads the ordinary single-signature header',
            't=' . $stamp . ',v1=' . $good,
            ['t' => $stamp, 'v1' => [$good]],
        ],
        [
            'parse keeps every candidate in the repeated-key shape',
            't=' . $stamp . ',v1=' . $decoyA . ',v1=' . $good,
            ['t' => $stamp, 'v1' => [$decoyA, $good]],
        ],
        [
            'parse keeps every candidate in the bare-continuation shape',
            't=' . $stamp . ',v1=' . $decoyA . ',' . $good,
            ['t' => $stamp, 'v1' => [$decoyA, $good]],
        ],
        [
            'parse keeps candidates when both shapes appear in one header',
            't=' . $stamp . ',v1=' . $decoyA . ',' . $decoyB . ',v1=' . $good,
            ['t' => $stamp, 'v1' => [$decoyA, $decoyB, $good]],
        ],
        [
            'parse tolerates whitespace around the commas and the equals',
            '  t = ' . $stamp . ' ,  v1 =  ' . $good . '  ',
            ['t' => $stamp, 'v1' => [$good]],
        ],
        [
            'parse tolerates a trailing comma',
            't=' . $stamp . ',v1=' . $good . ',',
            ['t' => $stamp, 'v1' => [$good]],
        ],
        [
            'parse takes the last t when the header carries two',
            't=1,t=' . $stamp . ',v1=' . $good,
            ['t' => $stamp, 'v1' => [$good]],
        ],
        [
            'parse rejects an uppercase-hex candidate',
            't=' . $stamp . ',v1=' . strtoupper($good),
            ['t' => $stamp, 'v1' => []],
        ],
        [
            'parse rejects a candidate one character short',
            't=' . $stamp . ',v1=' . substr($good, 0, 63),
            ['t' => $stamp, 'v1' => []],
        ],
        [
            'parse rejects a candidate one character long',
            't=' . $stamp . ',v1=' . $good . '0',
            ['t' => $stamp, 'v1' => []],
        ],
        [
            'parse rejects a non-hex candidate of the right length',
            't=' . $stamp . ',v1=' . str_repeat('g', 64),
            ['t' => $stamp, 'v1' => []],
        ],
        ['parse rejects an empty v1 value', 't=' . $stamp . ',v1=', ['t' => $stamp, 'v1' => []]],
        [
            'parse does not continue a run started by an unknown key',
            't=' . $stamp . ',v0=x,' . $good,
            ['t' => $stamp, 'v1' => []],
        ],
        [
            'parse still continues the run after a rejected v1 value',
            't=' . $stamp . ',v1=zz,' . $good,
            ['t' => $stamp, 'v1' => [$good]],
        ],
        [
            'parse ignores a bare value that precedes any v1',
            't=' . $stamp . ',' . $good,
            ['t' => $stamp, 'v1' => []],
        ],
    ];
    foreach ($parseCases as $case) {
        list($label, $header, $expected) = $case;
        $t->eq($label, NoHoldPayWebhook::parseSignatureHeader($header), $expected);
    }

    // ------------------------------------------------------------------
    // failureReason
    //
    // Columns: body, header, secret, tolerance, now, expected reason.
    // A null expectation means the delivery is authentic.
    //
    // Check order is asserted, not assumed. The reason string is the only
    // thing the merchant sees, so reporting our own missing secret as the
    // caller's malformed header sends them to debug the wrong screen.
    // ------------------------------------------------------------------
    $reasonCases = [
        ['a correctly signed delivery verifies', $body, 't=' . $stamp . ',v1=' . $good, $secret, 300, $clock, null],

        ['an empty secret is no_secret', $body, 't=' . $stamp . ',v1=' . $good, '', 300, $clock, 'no_secret'],
        ['a null secret is no_secret', $body, 't=' . $stamp . ',v1=' . $good, null, 300, $clock, 'no_secret'],
        [
            'a whitespace-only secret is no_secret',
            $body, 't=' . $stamp . ',v1=' . $good, "  \n ", 300, $clock, 'no_secret',
        ],
        ['a missing secret outranks a malformed header', $body, 'garbage', '', 300, $clock, 'no_secret'],
        ['a missing secret outranks an empty body', '', 't=' . $stamp, '', 300, $clock, 'no_secret'],

        ['an empty header is no_signature_header', $body, '', $secret, 300, $clock, 'no_signature_header'],
        ['a null header is no_signature_header', $body, null, $secret, 300, $clock, 'no_signature_header'],
        [
            'a whitespace-only header is no_signature_header',
            $body, '   ', $secret, 300, $clock, 'no_signature_header',
        ],
        ['a missing header outranks an empty body', '', '', $secret, 300, $clock, 'no_signature_header'],

        [
            'an empty body is refused even when the signature over it verifies',
            '',
            't=' . $stamp . ',v1=' . hash_hmac('sha256', $stamp . '.', $secret),
            $secret, 300, $clock, 'empty_body',
        ],
        ['a null body is empty_body', null, 't=' . $stamp . ',v1=' . $good, $secret, 300, $clock, 'empty_body'],
        ['an array body is empty_body', [], 't=' . $stamp . ',v1=' . $good, $secret, 300, $clock, 'empty_body'],
        [
            'an empty body outranks a malformed header',
            '', 'garbage', $secret, 300, $clock, 'empty_body',
        ],

        ['an unparseable header is malformed_header', $body, 'not-a-signature', $secret, 300, $clock, 'malformed_header'],
        ['a header with no t is malformed_header', $body, 'v1=' . $good, $secret, 300, $clock, 'malformed_header'],
        ['a header with no v1 is malformed_header', $body, 't=' . $stamp, $secret, 300, $clock, 'malformed_header'],
        [
            'a non-numeric t is malformed_header',
            $body, 't=yesterday,v1=' . $good, $secret, 300, $clock, 'malformed_header',
        ],
        [
            'a negative t is malformed_header',
            $body, 't=-1750000000,v1=' . $good, $secret, 300, $clock, 'malformed_header',
        ],
        [
            'a t too long to be a unix second is malformed_header',
            $body, 't=' . str_repeat('9', 25) . ',v1=' . $good, $secret, 300, $clock, 'malformed_header',
        ],
        [
            'an uppercase-hex candidate leaves nothing to compare',
            $body, 't=' . $stamp . ',v1=' . strtoupper($good), $secret, 300, $clock, 'malformed_header',
        ],
        [
            'a wrong-length candidate leaves nothing to compare',
            $body, 't=' . $stamp . ',v1=' . substr($good, 0, 40), $secret, 300, $clock, 'malformed_header',
        ],

        [
            'a skew of exactly the tolerance verifies',
            $body, 't=' . $stamp . ',v1=' . $good, $secret, 300, $clock + 300, null,
        ],
        [
            'a skew one second past the tolerance is reported',
            $body, 't=' . $stamp . ',v1=' . $good, $secret, 300, $clock + 301, 'timestamp_skew:301s',
        ],
        [
            'a future skew of exactly the tolerance verifies',
            $body, 't=' . $stamp . ',v1=' . $good, $secret, 300, $clock - 300, null,
        ],
        [
            'a future skew past the tolerance is reported as an absolute value',
            $body, 't=' . $stamp . ',v1=' . $good, $secret, 300, $clock - 301, 'timestamp_skew:301s',
        ],
        ['a zero skew verifies', $body, 't=' . $stamp . ',v1=' . $good, $secret, 300, $clock, null],
        [
            'the OpenCart incident reproduces as a 331 second skew',
            $body, 't=' . $stamp . ',v1=' . $good, $secret, 300, $clock + 331, 'timestamp_skew:331s',
        ],
        [
            'a tighter configured tolerance narrows the window',
            $body, 't=' . $stamp . ',v1=' . $good, $secret, 60, $clock + 61, 'timestamp_skew:61s',
        ],
        [
            'a wider configured tolerance widens the window',
            $body, 't=' . $stamp . ',v1=' . $good, $secret, 900, $clock + 900, null,
        ],
        [
            'an over-range tolerance is clamped before the comparison',
            $body, 't=' . $stamp . ',v1=' . $good, $secret, 100000, $clock + 901, 'timestamp_skew:901s',
        ],
        [
            'an unset tolerance falls back to the default window',
            $body, 't=' . $stamp . ',v1=' . $good, $secret, null, $clock + 301, 'timestamp_skew:301s',
        ],
        [
            'the skew is checked before the signature',
            $body, 't=' . $stamp . ',v1=' . $decoyA, $secret, 300, $clock + 400, 'timestamp_skew:400s',
        ],

        [
            'a signature over the body WITHOUT the timestamp prefix is rejected',
            $body, 't=' . $stamp . ',v1=' . $noPrefix, $secret, 300, $clock, $mismatch,
        ],
        [
            'a signature bound to another timestamp is rejected',
            $body, 't=' . $stamp . ',v1=' . $wrongStamp, $secret, 300, $clock, $mismatch,
        ],
        [
            'a signature made with another secret is rejected',
            $body, 't=' . $stamp . ',v1=' . $wrongSecret, $secret, 300, $clock, $mismatch,
        ],
        [
            'one altered body byte is rejected and the new length is reported',
            $body . ' ', 't=' . $stamp . ',v1=' . $good, $secret, 300, $clock,
            'signature_mismatch:bodylen=' . ($len + 1),
        ],
        [
            'a rotation window where no candidate matches is a mismatch',
            $body,
            't=' . $stamp . ',v1=' . $decoyA . ',v1=' . $decoyB . ',v1=' . $wrongSecret,
            $secret, 300, $clock, $mismatch,
        ],
        [
            'a rotation window matching on the first repeated key verifies',
            $body,
            't=' . $stamp . ',v1=' . $good . ',v1=' . $decoyA . ',v1=' . $decoyB,
            $secret, 300, $clock, null,
        ],
        [
            'a rotation window matching on a middle repeated key verifies',
            $body,
            't=' . $stamp . ',v1=' . $decoyA . ',v1=' . $good . ',v1=' . $decoyB,
            $secret, 300, $clock, null,
        ],
        [
            'a rotation window matching on the last repeated key verifies',
            $body,
            't=' . $stamp . ',v1=' . $decoyA . ',v1=' . $decoyB . ',v1=' . $good,
            $secret, 300, $clock, null,
        ],
        [
            'a continuation-shaped rotation matching first verifies',
            $body,
            't=' . $stamp . ',v1=' . $good . ',' . $decoyA . ',' . $decoyB,
            $secret, 300, $clock, null,
        ],
        [
            'a continuation-shaped rotation matching in the middle verifies',
            $body,
            't=' . $stamp . ',v1=' . $decoyA . ',' . $good . ',' . $decoyB,
            $secret, 300, $clock, null,
        ],
        [
            'a continuation-shaped rotation matching last verifies',
            $body,
            't=' . $stamp . ',v1=' . $decoyA . ',' . $decoyB . ',' . $good,
            $secret, 300, $clock, null,
        ],
        [
            'header whitespace does not break verification',
            $body, ' t = ' . $stamp . ' , v1 = ' . $good . ' ', $secret, 300, $clock, null,
        ],
        [
            'a secret stored with surrounding whitespace still verifies',
            $body, 't=' . $stamp . ',v1=' . $good, ' ' . $secret . ' ', 300, $clock, null,
        ],
        [
            'a body carrying a NUL byte is hashed over its raw bytes',
            "{\"a\":\"\0\"}",
            't=' . $stamp . ',v1=' . hash_hmac('sha256', $stamp . ".{\"a\":\"\0\"}", $secret),
            $secret, 300, $clock, null,
        ],
    ];
    foreach ($reasonCases as $case) {
        list($label, $raw, $header, $key, $tolerance, $now, $expected) = $case;
        $t->eq($label, NoHoldPayWebhook::failureReason($raw, $header, $key, $tolerance, $now), $expected);
    }

    // A caller that omits the clock must still verify, otherwise the production
    // path is the one code path the suite never exercises.
    $liveStamp = time();
    $t->null(
        'an omitted now falls back to the system clock',
        NoHoldPayWebhook::failureReason(
            $body,
            't=' . $liveStamp . ',v1=' . hash_hmac('sha256', $liveStamp . '.' . $body, $secret),
            $secret,
            300
        )
    );

    // null means AUTHENTIC and every other value means refuse, so the two must
    // never be confused by a caller written with a loose comparison.
    $t->true(
        'an authentic verdict is null and not an empty string',
        NoHoldPayWebhook::failureReason($body, 't=' . $stamp . ',v1=' . $good, $secret, 300, $clock) === null
    );
    $t->false(
        'a refusal is a non-empty string',
        NoHoldPayWebhook::failureReason($body, 'garbage', $secret, 300, $clock) === ''
    );

    // ------------------------------------------------------------------
    // normaliseTolerance
    //
    // Missing gives the default; present but out of range clamps. "Unset" and
    // "as tight as allowed" are different statements from the merchant.
    // ------------------------------------------------------------------
    $toleranceCases = [
        ['tolerance defaults when unset', null, 300],
        ['tolerance defaults on a non-numeric string', 'abc', 300],
        ['tolerance defaults on an empty string', '', 300],
        ['tolerance defaults on a boolean', true, 300],
        ['tolerance defaults on an array', [300], 300],
        ['tolerance defaults on NAN', NAN, 300],
        ['tolerance defaults on INF', INF, 300],
        ['tolerance clamps one below the floor up to the floor', 59, 60],
        ['tolerance passes the floor through', 60, 60],
        ['tolerance passes the default through', 300, 300],
        ['tolerance passes the ceiling through', 900, 900],
        ['tolerance clamps one above the ceiling down to the ceiling', 901, 900],
        ['tolerance clamps a whole day down to the ceiling', 86400, 900],
        ['tolerance clamps zero up to the floor', 0, 60],
        ['tolerance clamps a negative up to the floor', -5, 60],
        ['tolerance accepts a numeric string', '300', 300],
        ['tolerance clamps a numeric string below the floor', '10', 60],
        ['tolerance truncates a float toward zero', 300.9, 300],
    ];
    foreach ($toleranceCases as $case) {
        list($label, $input, $expected) = $case;
        $t->eq($label, NoHoldPayWebhook::normaliseTolerance($input), $expected);
    }

    // ------------------------------------------------------------------
    // bodyTooLarge
    //
    // Measured on the bytes we received. CONTENT_LENGTH is attacker-supplied,
    // and gating on it lets a caller declare one byte and send a megabyte.
    // ------------------------------------------------------------------
    $bodyCases = [
        ['an empty body is not too large', '', false],
        ['a null body is not too large', null, false],
        ['an ordinary payload is not too large', $body, false],
        ['exactly the cap is allowed', str_repeat('x', 262144), false],
        ['one byte over the cap is refused', str_repeat('x', 262145), true],
        ['the cap counts bytes, not characters', str_repeat("\xC3\xA9", 131072), false],
        ['two bytes over the cap as multibyte characters is refused', str_repeat("\xC3\xA9", 131073), true],
    ];
    foreach ($bodyCases as $case) {
        list($label, $input, $expected) = $case;
        $t->eq($label, NoHoldPayWebhook::bodyTooLarge($input), $expected);
    }

    // The candidate filter is anchored \A..\z, because PCRE's $ also matches
    // before a final newline and would read a 65-byte value as a 64-hex digest.
    // Both call sites trim() before the filter sees anything, so that value
    // cannot reach it today; what is pinned here is the pair of facts that make
    // that true - a candidate of the wrong length is refused, and the trimming
    // that keeps a newline from ever being the wrong length still happens.
    $t->eq(
        'a candidate one byte over digest length is not a candidate',
        NoHoldPayWebhook::failureReason($body, 't=' . $stamp . ',v1=' . $good . 'a', $secret, 300, $clock),
        'malformed_header'
    );
    $t->eq(
        'a candidate carrying a trailing control byte is not a candidate',
        NoHoldPayWebhook::failureReason($body, 't=' . $stamp . ',v1=' . $good . "\x01", $secret, 300, $clock),
        'malformed_header'
    );
    $t->null(
        'a real candidate padded with spaces and newlines still authenticates',
        NoHoldPayWebhook::failureReason($body, "t=" . $stamp . " ,\n v1= " . $good . " \n", $secret, 300, $clock)
    );

    // ------------------------------------------------------------------
    // The controller, read as source
    // ------------------------------------------------------------------
    //
    // It extends a PrestaShop base class, so nothing here can instantiate it.
    // The three properties below are all decided by which value a call site
    // hands to a helper, which is exactly what source can be read for, and each
    // of them is a fund-safety or availability property that no assertion
    // against the pure layer above can reach.
    $webhookFile = dirname(dirname(__DIR__)) . '/noholdpay/controllers/front/webhook.php';
    $webhook = is_file($webhookFile) ? (string) file_get_contents($webhookFile) : '';
    $t->true('the webhook controller was read', $webhook !== '');

    // The body is read ONCE and never past the cap. post_max_size does not
    // truncate php://input, so an unbounded read materialises whatever the web
    // server let through - a gigabyte under a stock Apache - before the cap is
    // ever consulted.
    $t->true(
        'the body read is bounded by the cap it is about to be measured against',
        strpos($webhook, 'stream_get_contents($handle, NoHoldPayWebhook::MAX_BODY_BYTES + 1)') !== false
    );
    $t->true(
        'and nothing reads the input stream without a bound',
        strpos($webhook, "file_get_contents('php://input')") === false
    );
    // One byte past is the whole reason the bound is MAX + 1: the cap stays
    // measured on the real received length rather than on a declared one.
    $t->true(
        'reading one byte past the cap is enough to still detect a body past it',
        NoHoldPayWebhook::bodyTooLarge(str_repeat('x', NoHoldPayWebhook::MAX_BODY_BYTES + 1))
    );
    $t->false(
        'and a body of exactly the cap read whole is still allowed',
        NoHoldPayWebhook::bodyTooLarge(str_repeat('x', NoHoldPayWebhook::MAX_BODY_BYTES))
    );

    // A cancelled or failed event moves the order into the merchant's chosen
    // state. Only the cancelled and error states run core's branch that puts
    // stock back, so that choice is asked of the shared allowlist rather than
    // trusted - an id outside the pair looks closed in the back office while
    // holding the merchant's inventory forever.
    $terminalAt = strpos($webhook, 'NoHoldPayEvents::ACTION_TERMINAL)');
    $refundAt = strpos($webhook, 'NoHoldPayEvents::ACTION_REFUND)');
    $elseAt = $refundAt === false ? false : strpos($webhook, '} else {', $refundAt);
    $t->true(
        'the terminal and refund arms were both located',
        $terminalAt !== false && $refundAt !== false && $elseAt !== false && $terminalAt < $refundAt
    );

    $terminalArm = substr($webhook, $terminalAt, $refundAt - $terminalAt);
    $refundArm = substr($webhook, $refundAt, $elseAt - $refundAt);

    $t->true(
        'the terminal arm admits only a state that may hold an abandoned order',
        strpos($terminalArm, 'abandonmentStateId(') !== false
    );
    $t->true(
        'and never resolves that state without asking',
        strpos($terminalArm, '$this->configuredStateId(') === false
    );
    // The refund arm is deliberately NOT held to the same allowlist. Core's own
    // refunded state is by design not one of the two that restore stock, so
    // asking the abandonment predicate there would refuse every refund move.
    //
    // It is held to an EXCLUSION instead, and the two mechanisms must stay
    // apart. What it refuses is this module's own four crypto states: those are
    // states this module sets while a payment is in progress, so a refunded
    // order moved into one of them would have the module reporting a payment it
    // is no longer waiting for. A shop that stored one before the settings list
    // stopped offering them reaches this line, which is why the refusal is in
    // the controller and not only on the form.
    $t->true(
        'the refund arm admits only a state this module does not drive itself',
        strpos($refundArm, 'refundStateId(') !== false
    );
    $t->true(
        'and never resolves the refunded state without asking',
        strpos($refundArm, '$this->configuredStateId(') === false
    );
    $t->true(
        'and is not held to the abandonment allowlist',
        strpos($refundArm, 'abandonmentStateId(') === false
    );
    // The exclusion is the shared predicate rather than a second copy of the
    // list. A rule about which four states are ours, written twice, is a rule
    // that goes out of step the first time a fifth one is added.
    $refundHelperAt = strpos($webhook, 'private function refundStateId(');
    $t->true('the refund helper was located', $refundHelperAt !== false);
    $refundHelper = $refundHelperAt === false ? '' : substr($webhook, $refundHelperAt, 400);
    $t->true(
        'the refund helper asks the shared predicate for what is ours',
        strpos($refundHelper, 'isOurStateId(') !== false
    );
    $t->true(
        'and answers move-no-state rather than guessing another one',
        strpos($refundHelper, '? 0 : $id') !== false
    );
    // One rule, and the reconciler's cancel arm - the other place in this
    // module that moves an order into an abandonment state - asks the very same
    // predicate rather than restating it.
    $reconcileFile = dirname(dirname(__DIR__)) . '/noholdpay/lib/Reconcile.php';
    $reconcile = is_file($reconcileFile) ? (string) file_get_contents($reconcileFile) : '';
    $t->true(
        'the reconciler asks the same allowlist predicate',
        strpos($reconcile, 'isAbandonmentStateId(') !== false
    );

    // The settle tolerance is one minor unit per order, so the unit it counts
    // decides how much divergence is admitted. That unit belongs to the currency
    // the payment was QUOTED in, which the row carries. The ambient computing
    // precision is the shop DEFAULT currency's - a machine callback has no
    // session, and the back office sets it to the default - so it is right only
    // by coincidence.
    //
    // THIS RULE USED TO BE CHECKED IN THIS FILE ALONE, and that is exactly how
    // the other two credit-capable paths came to break it: the order-page
    // Re-verify button and the reconciler's sweep both sized their tolerance
    // from the ambient currency for as long as they existed, while the docblock
    // explaining the hazard sat here. The rule belongs to every file that builds
    // a settle object, so the cross-file form is a static gate
    // (gate_settle_precision) and what is left here is the local half.
    $t->true(
        'the precision is resolved per row and not frozen at construction',
        strpos($webhook, "array('NoHoldPay', 'settlePrecisionFor')") !== false
    );
    $t->false(
        'the ambient precision is never handed to the settle object',
        strpos($webhook, 'computingPrecision()') !== false
    );
    // One settle object serves BOTH this delivery and the sweep it hands off to,
    // and the sweep loops other payments through it. A precision frozen when the
    // object was built therefore sized every one of those from whichever payment
    // this delivery happened to be for.
    $t->true(
        'the same object is handed to the sweep',
        strpos($webhook, '$this->settle(),') !== false
    );

    // The resolver itself lives on the module class so all three paths share one
    // implementation rather than three copies of a rule that already drifted.
    $moduleFile = dirname(dirname(__DIR__)) . '/noholdpay/noholdpay.php';
    $moduleSource = is_file($moduleFile) ? (string) file_get_contents($moduleFile) : '';
    $t->true(
        'the shared resolver exists on the module class',
        strpos($moduleSource, 'public static function settlePrecisionFor(array $row)') !== false
    );
    $t->true(
        'and reads the currency the payment was quoted in',
        strpos($moduleSource, "\$row['quoted_id_currency']") !== false
    );
    $t->true(
        'and converts it through the same converter core uses',
        strpos($moduleSource, 'Localization\\CLDR\\ComputingPrecision()') !== false
    );

    // A payment held for a human must show on the order page, which reads the
    // payment row and never the order notes. It must also stop showing there once
    // the merchant has marked the order paid, because applied_at stays empty.
    $held = substr($webhook, (int) strpos($webhook, 'private function holdForHuman('), 1600);
    $t->true(
        'a payment held for a human is stamped on its row',
        strpos($held, "recordFailure((int) \$row['id_nhp_payment'], 'settle_manual_review')") !== false
    );
    $t->eq(
        'with a stamp the order page has words for',
        NoHoldPayFailures::classify('settle_manual_review'),
        NoHoldPayFailures::CLASS_MANUAL_REVIEW
    );
    $t->true(
        'and the order page drops it once the order is paid',
        strpos($moduleSource, 'if ($paid && $failureClass === NoHoldPayFailures::CLASS_MANUAL_REVIEW) {') !== false
    );
};
