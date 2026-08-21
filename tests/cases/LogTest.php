<?php

return function ($t) {
    // The sink stands in for PrestaShopLogger::addLog. Injecting it is the only
    // way to assert what a merchant's log table would actually contain, and the
    // severity it would contain it at, which is the field that decides whether
    // the entry also lands in the merchant's inbox.
    $entries = array();
    $sink = function ($message, $severity) use (&$entries) {
        $entries[] = array('message' => $message, 'severity' => $severity);
    };

    $reset = function () use (&$entries, $sink) {
        NoHoldPayLog::reset();
        NoHoldPayLog::setSink($sink);
        NoHoldPayLog::setDebug(false);
        NoHoldPayLog::setClock(1770000000);
        $entries = array();
    };
    $lastMessage = function () use (&$entries) {
        if (count($entries) === 0) {
            return '';
        }
        $last = end($entries);

        return $last['message'];
    };
    $lastSeverity = function () use (&$entries) {
        if (count($entries) === 0) {
            return 0;
        }
        $last = end($entries);

        return $last['severity'];
    };

    // A key of the shape the platform actually issues. Its tail is what must
    // never appear, so every assertion below looks for the tail, not for the
    // prefix.
    $liveKey = 'pk_live_9f8e7d6c5b4a39281706f5e4d3c2b1a0';
    $testKey = 'pk_test_0a1b2c3d4e5f60718293a4b5c6d7e8f9';
    $keyTail = '706f5e4d3c2b1a0';

    $reset();

    // --- the severity scale ---------------------------------------------------

    $t->eq(
        'the four severities are prestashops own scale',
        array(
            NoHoldPayLog::SEVERITY_INFO,
            NoHoldPayLog::SEVERITY_WARNING,
            NoHoldPayLog::SEVERITY_ERROR,
            NoHoldPayLog::SEVERITY_MAJOR,
        ),
        array(1, 2, 3, 4)
    );

    // --- the debug toggle gates informational and nothing else ---------------

    $reset();
    $t->false('informational is dropped with the toggle off', NoHoldPayLog::info('routine trace'));
    $t->eq('nothing reached the sink with the toggle off', count($entries), 0);

    $reset();
    NoHoldPayLog::setDebug(true);
    $t->true('informational is written with the toggle on', NoHoldPayLog::info('routine trace'));
    $t->eq('the informational entry carries severity 1', $lastSeverity(), 1);

    $reset();
    $t->true('a warning is written with the toggle off', NoHoldPayLog::warning('delivery refused'));
    $t->eq('a warning carries severity 2', $lastSeverity(), 2);

    $reset();
    $t->true('an error is written with the toggle off', NoHoldPayLog::error('settle_failed', 'could not record'));
    $t->eq('the toggle never suppresses an error', count($entries), 1);

    $reset();
    NoHoldPayLog::setDebug(null);
    $t->false('the toggle defaults off with no configuration present', NoHoldPayLog::debugEnabled());
    $t->false('and an informational entry is therefore dropped', NoHoldPayLog::info('routine trace'));

    // --- the api key is redacted wherever it appears --------------------------

    $reset();
    $t->eq(
        'a live key in the message keeps only its mode prefix',
        NoHoldPayLog::format('minting with ' . $liveKey, array()),
        'minting with pk_live_[redacted]'
    );
    $t->false(
        'no byte of the live key survives',
        strpos(NoHoldPayLog::format('minting with ' . $liveKey, array()), $keyTail) !== false
    );
    $t->eq(
        'a test key keeps its own mode prefix',
        NoHoldPayLog::format('minting with ' . $testKey, array()),
        'minting with pk_test_[redacted]'
    );
    $t->eq(
        'a key embedded mid-sentence in an exception message',
        NoHoldPayLog::format('cURL error 7 while sending ' . $liveKey . ' to the api', array()),
        'cURL error 7 while sending pk_live_[redacted] to the api'
    );
    $t->eq(
        'two keys in one string are both replaced',
        NoHoldPayLog::format($liveKey . ' then ' . $testKey, array()),
        'pk_live_[redacted] then pk_test_[redacted]'
    );
    $t->eq(
        'a bare mode prefix carries no secret and is left alone',
        NoHoldPayLog::format('configured value was pk_live_', array()),
        'configured value was pk_live_'
    );
    $t->eq(
        'a key nested three levels down an array',
        NoHoldPayLog::scrub(array('request' => array('headers' => array('x' => 'sent ' . $liveKey)))),
        array('request' => array('headers' => array('x' => 'sent pk_live_[redacted]')))
    );
    $t->eq(
        'a key nested in an array reaches the finished line redacted',
        NoHoldPayLog::format('call failed', array('request' => array('body' => $liveKey))),
        'call failed request.body=pk_live_[redacted]'
    );

    // --- the Authorization header ---------------------------------------------

    $t->eq(
        'a bearer token is replaced',
        NoHoldPayLog::format('sent Bearer sometokenvalue123', array()),
        'sent Bearer [redacted]'
    );
    $t->eq(
        'a bearer carrying our own key is replaced once, not twice',
        NoHoldPayLog::format('Bearer ' . $liveKey, array()),
        'Bearer [redacted]'
    );
    $t->eq(
        'a full Authorization line is replaced to its end',
        NoHoldPayLog::format('header was Authorization: Bearer ' . $liveKey, array()),
        'header was Authorization: [redacted]'
    );
    $t->eq(
        'an Authorization line using a scheme we do not issue',
        NoHoldPayLog::format('Authorization: Basic dXNlcjpwYXNzd29yZA', array()),
        'Authorization: [redacted]'
    );
    $t->eq(
        'the word Bearer with nothing after it is not a credential',
        NoHoldPayLog::format('scheme is Bearer', array()),
        'scheme is Bearer'
    );
    $t->eq(
        'a signature candidate in the header form is replaced',
        NoHoldPayLog::format('rejected t=1770000000,v1=b1946ac92492d2347c6235b4d2611184', array()),
        'rejected t=1770000000,v1=[redacted]'
    );
    $t->eq(
        'a transaction hash is NOT mistaken for a signature',
        NoHoldPayLog::format('tx 4bc1a9d0e7f2c3b5a6978051423f6d8e9c0b1a2d3e4f50617283945a6b7c8d9e', array()),
        'tx 4bc1a9d0e7f2c3b5a6978051423f6d8e9c0b1a2d3e4f50617283945a6b7c8d9e'
    );

    // --- a value is redacted by the name it was passed under ------------------

    $t->eq(
        'a webhook secret passed by key name',
        NoHoldPayLog::format('config', array('webhook_secret' => 'whatever-the-merchant-pasted')),
        'config webhook_secret=[redacted]'
    );
    $t->eq(
        'an api key passed by key name',
        NoHoldPayLog::format('config', array('api_key' => 'anything')),
        'config api_key=[redacted]'
    );
    $t->eq(
        'a signature passed by key name',
        NoHoldPayLog::format('delivery', array('signature' => 'b1946ac92492d2347c')),
        'delivery signature=[redacted]'
    );
    $t->eq(
        'a server header name',
        NoHoldPayLog::format('probe', array('HTTP_AUTHORIZATION' => 'Basic x')),
        'probe HTTP_AUTHORIZATION=[redacted]'
    );
    $t->eq(
        'a whole structure under a credential-shaped key goes at once',
        NoHoldPayLog::scrub(array('credentials' => array('a' => '1', 'b' => '2'))),
        array('credentials' => '[redacted]')
    );
    $t->eq(
        'an ordinary key is left readable',
        NoHoldPayLog::format('settled', array('order_id' => 'ps-a1b2c3d4-42', 'verdict' => 'ok')),
        'settled order_id=ps-a1b2c3d4-42 verdict=ok'
    );
    $t->eq(
        'a numeric key is not a credential name',
        NoHoldPayLog::scrub(array('plain')),
        array('plain')
    );

    // --- explicitly registered secrets ---------------------------------------
    //
    // A webhook secret has no recognisable shape, so the only defence is knowing
    // its bytes. Registered once at boot, removed from every line thereafter.

    $reset();
    NoHoldPayLog::addSecret('s3cr3t-webhook-shared-value');
    $t->eq(
        'a registered secret is removed from a message',
        NoHoldPayLog::format('hmac keyed with s3cr3t-webhook-shared-value failed', array()),
        'hmac keyed with [redacted] failed'
    );
    $t->eq(
        'a registered secret is removed from a context value',
        NoHoldPayLog::format('check', array('detail' => 'used s3cr3t-webhook-shared-value')),
        'check detail="used [redacted]"'
    );
    NoHoldPayLog::addSecret('abc');
    $t->eq(
        'a secret too short to scrub safely is ignored',
        NoHoldPayLog::format('the abc of it', array()),
        'the abc of it'
    );

    $reset();
    $t->eq(
        'resetting clears the registered secrets',
        NoHoldPayLog::format('hmac keyed with s3cr3t-webhook-shared-value failed', array()),
        'hmac keyed with s3cr3t-webhook-shared-value failed'
    );

    // --- truncation -----------------------------------------------------------

    $long = str_repeat('a', 400);
    $scrubbedLong = NoHoldPayLog::scrub(array('detail' => $long));
    $t->eq('a long value is cut to its cap', strlen($scrubbedLong['detail']), 120);
    $t->eq('a cut value says so', substr($scrubbedLong['detail'], -3), '...');
    $t->eq('a cut value keeps its head', substr($scrubbedLong['detail'], 0, 10), 'aaaaaaaaaa');

    $t->eq(
        'a long message is cut to its own cap',
        strlen(NoHoldPayLog::format(str_repeat('m', 900), array())),
        400
    );

    $wide = array();
    for ($i = 0; $i < 25; ++$i) {
        $wide['field' . $i] = str_repeat('w', 200);
    }
    $t->eq(
        'a whole line never exceeds the line cap',
        strlen(NoHoldPayLog::format(str_repeat('m', 900), $wide)),
        1000
    );

    // --- control bytes cannot forge a second log line -------------------------

    $t->eq(
        'a newline in a value becomes a printable placeholder',
        NoHoldPayLog::format('note', array('detail' => "first\nSEVERITY 4 forged")),
        'note detail="first?SEVERITY 4 forged"'
    );
    $t->eq(
        'a nul byte in a value is neutralised',
        NoHoldPayLog::scrub("head\0tail"),
        'head?tail'
    );
    $t->eq(
        'a multi-byte character is replaced rather than cut in half',
        preg_match('/[^\x20-\x7E]/', NoHoldPayLog::scrub(str_repeat("\xc3\xa9", 200))),
        0
    );
    $t->eq(
        'the reserved quote character is swapped for an apostrophe',
        NoHoldPayLog::scrub('he said "no"'),
        "he said 'no'"
    );

    // --- how a non-string value is rendered -----------------------------------

    $t->eq(
        'null, booleans and numbers each render distinctly',
        NoHoldPayLog::scrub(array('a' => null, 'b' => true, 'c' => false, 'd' => 0, 'e' => 1.5, 'f' => 2.0)),
        array('a' => 'null', 'b' => 'true', 'c' => 'false', 'd' => '0', 'e' => '1.5', 'f' => '2')
    );

    $hostile = new class() {
        public function __toString()
        {
            throw new \RuntimeException('a dumper should never have called this');
        }
    };
    $rendered = NoHoldPayLog::scrub(array('obj' => $hostile));
    $t->eq(
        'an object is rendered by class, never through __toString',
        strpos($rendered['obj'], 'object(class@anonymous'),
        0
    );

    $handle = fopen('php://memory', 'r');
    $t->eq(
        'a resource does not stop the line being built',
        NoHoldPayLog::scrub(array('fh' => $handle)),
        array('fh' => 'resource')
    );
    if (is_resource($handle)) {
        fclose($handle);
    }

    $t->eq(
        'nesting past the walk depth is summarised, not followed',
        NoHoldPayLog::scrub(array('a' => array('b' => array('c' => array('d' => 'x'))))),
        array('a' => array('b' => array('c' => '[nested]')))
    );
    $t->eq(
        'a wide array is capped and says it was capped',
        count(NoHoldPayLog::scrub(array_fill(0, 40, 'v'))),
        26
    );

    // --- the shape of the finished line ---------------------------------------

    $t->eq(
        'a value with a space is quoted so the pairs stay readable',
        NoHoldPayLog::format('note', array('reason' => 'two words')),
        'note reason="two words"'
    );
    $t->eq(
        'an empty value is quoted so it is visibly empty',
        NoHoldPayLog::format('note', array('reason' => '')),
        'note reason=""'
    );
    $t->eq(
        'an empty context leaves the message alone',
        NoHoldPayLog::format('nothing to add', array()),
        'nothing to add'
    );
    $reset();
    $t->false('an entry with nothing in it is not written', NoHoldPayLog::warning('', array()));

    // --- the escalation gate --------------------------------------------------
    //
    // addLog() mails the merchant BEFORE it consults the duplicate guard, gated
    // only on the shop's PS_LOGS_BY_EMAIL threshold. So severity 3 on a public
    // endpoint is a mail per request unless something with memory across
    // requests says otherwise. Everything ambiguous here must fail to the
    // downgrade, never to the escalation.

    $gateCalls = array();
    $allow = function ($class, $window, $now) use (&$gateCalls) {
        $gateCalls[] = array($class, $window, $now);

        return true;
    };
    $deny = function ($class, $window, $now) use (&$gateCalls) {
        $gateCalls[] = array($class, $window, $now);

        return false;
    };
    $throwingGate = function ($class, $window, $now) use (&$gateCalls) {
        $gateCalls[] = array($class, $window, $now);

        throw new \RuntimeException('the state row was unreachable');
    };
    $truthyGate = function () {
        return 1;
    };

    $reset();
    $gateCalls = array();
    $t->true('an error with no gate installed is still written', NoHoldPayLog::error('settle_failed', 'x'));
    $t->eq('an error with no gate installed is written as a warning', $lastSeverity(), 2);
    $t->eq('no gate installed means no gate call', count($gateCalls), 0);

    $reset();
    $gateCalls = array();
    NoHoldPayLog::setEscalationGate($allow);
    $t->true('an allowed error is written', NoHoldPayLog::error('settle_failed', 'x'));
    $t->eq('an allowed error keeps severity 3', $lastSeverity(), 3);
    $t->eq(
        'the gate is asked about the class, the window and the clock',
        $gateCalls,
        array(array('settle_failed', 3600, 1770000000))
    );
    $t->eq('an allowed major keeps severity 4', array(
        NoHoldPayLog::major('orphan_payment', 'x'),
        $lastSeverity(),
    ), array(true, 4));

    $reset();
    $gateCalls = array();
    NoHoldPayLog::setEscalationGate($allow);
    $t->true('a warning is written without consulting the gate', NoHoldPayLog::warning('refused'));
    $t->eq('a warning never reaches the gate', count($gateCalls), 0);

    $reset();
    NoHoldPayLog::setEscalationGate($deny);
    $t->true('a denied error is recorded, not dropped', NoHoldPayLog::error('settle_failed', 'x'));
    $t->eq('a denied error is downgraded to a warning', $lastSeverity(), 2);

    $reset();
    NoHoldPayLog::setEscalationGate($throwingGate);
    $t->true('a gate that throws does not lose the entry', NoHoldPayLog::error('settle_failed', 'x'));
    $t->eq('a gate that throws downgrades', $lastSeverity(), 2);

    $reset();
    NoHoldPayLog::setEscalationGate($truthyGate);
    $t->eq('a gate answering anything but true downgrades', array(
        NoHoldPayLog::error('settle_failed', 'x'),
        $lastSeverity(),
    ), array(true, 2));

    $reset();
    NoHoldPayLog::setEscalationGate($allow);
    $t->eq('an error with no failure class cannot be escalated', array(
        NoHoldPayLog::error('', 'x'),
        $lastSeverity(),
    ), array(true, 2));
    $t->eq('a failure class of punctuation alone is no class at all', array(
        NoHoldPayLog::error('///', 'x'),
        $lastSeverity(),
    ), array(true, 2));

    $reset();
    $gateCalls = array();
    NoHoldPayLog::setEscalationGate($allow);
    NoHoldPayLog::error('Settle Failed On Order', 'x');
    $t->eq(
        'the throttle key is normalised so one class cannot split into several',
        $gateCalls[0][0],
        'settlefailedonorder'
    );

    $reset();
    $gateCalls = array();
    NoHoldPayLog::setEscalationGate($allow);
    NoHoldPayLog::error(str_repeat('c', 90), 'x');
    $t->eq(
        'the throttle key fits the column that stores it',
        strlen($gateCalls[0][0]),
        64
    );

    // --- severity is clamped into the scale -----------------------------------

    $reset();
    NoHoldPayLog::setEscalationGate($allow);
    NoHoldPayLog::write(99, 'out of range upwards', array(), 'weird');
    $t->eq('a severity above the scale clamps to major', $lastSeverity(), 4);

    $reset();
    NoHoldPayLog::setDebug(true);
    NoHoldPayLog::write(0, 'out of range downwards');
    $t->eq('a severity below the scale clamps to informational', $lastSeverity(), 1);

    $reset();
    NoHoldPayLog::write('not a number', 'unreadable severity');
    $t->eq('an unreadable severity becomes a warning', $lastSeverity(), 2);

    // --- the logger never throws ----------------------------------------------
    //
    // This runs inside the webhook handler. A throw here becomes a 500, and the
    // delivery ladder then retries for 35 hours against a request that can never
    // succeed, so a broken sink must cost one log line and nothing else.

    $reset();
    $threw = false;
    NoHoldPayLog::setSink(function ($message, $severity) {
        throw new \RuntimeException('the log table is missing');
    });
    try {
        $result = NoHoldPayLog::warning('delivery refused', array('reason' => 'signature_mismatch'));
    } catch (\Throwable $e) {
        $threw = true;
        $result = null;
    }
    $t->false('a sink that throws does not propagate', $threw);
    $t->false('a sink that throws reports the entry as unwritten', $result);

    $reset();
    NoHoldPayLog::setSink(function ($message, $severity) {
        throw new \Error('a TypeError is an Error, not an Exception');
    });
    $t->false('a sink that raises an Error is caught too', NoHoldPayLog::error('settle_failed', 'x'));

    // With no sink installed and no PrestaShop present, there is nowhere to
    // write. That must be a quiet false, not a fatal on an undefined class.
    NoHoldPayLog::reset();
    NoHoldPayLog::setDebug(false);
    $t->false('no sink and no PrestaShop is a quiet refusal', NoHoldPayLog::warning('nowhere to go'));

    // --- nothing this class emits can carry a non-ASCII byte ------------------

    $reset();
    $t->eq(
        'every finished line is ascii',
        preg_match(
            '/[^\x20-\x7E]/',
            NoHoldPayLog::format(
                "message with \xe2\x80\x94 an em dash",
                array('detail' => "value with \xc2\xa0 a hard space")
            )
        ),
        0
    );

    // Leave no injected state behind for the next case file.
    NoHoldPayLog::reset();
    $t->false('the sink is removed when the suite is done with it', NoHoldPayLog::warning('after reset'));
};
