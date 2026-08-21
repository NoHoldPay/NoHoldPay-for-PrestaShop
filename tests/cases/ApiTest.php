<?php

return function ($t) {
    // The double is declared inside the closure because a case file carries
    // nothing at file scope. It replaces the transport only: everything above it
    // - header assembly, path building, envelope unwrapping, redaction - is the
    // real code, so a regression in any of those fails here rather than only
    // against a live endpoint.
    class NoHoldPayApiTestClient extends NoHoldPayApi
    {
        /** @var array the response the stubbed transport hands back */
        public $next = ['status' => 0, 'body' => false, 'error' => ''];

        /** @var array every call the client attempted */
        public $calls = [];

        /** @var mixed null, or a Throwable the transport raises instead of answering */
        public $raise = null;

        protected function transport($method, $url, array $headers, $body)
        {
            $this->calls[] = [
                'method' => $method,
                'url' => $url,
                'headers' => $headers,
                'body' => $body,
            ];

            if ($this->raise !== null) {
                throw $this->raise;
            }

            return $this->next;
        }

        /** Exposes the option builder so the TLS and timeout pins are assertable. */
        public function options($method, $url, array $headers, $body)
        {
            return $this->curlOptions($method, $url, $headers, $body);
        }
    }

    $key = 'pk_test_c0ffee00c0ffee00c0ffee00c0ffee00';
    $base = 'https://api.example.test';

    $build = function ($status, $body) use ($key, $base) {
        $client = new NoHoldPayApiTestClient($base, $key);
        $client->next = ['status' => $status, 'body' => $body, 'error' => ''];

        return $client;
    };

    // Every envelope produced below is collected here and swept for the API key
    // at the end of the file.
    $sweep = [];

    // ------------------------------------------------------------------
    // The normalised envelope.
    //
    // status 0 means the request never completed, and the caller's ladder reads
    // 0 and >= 500 as transient. A row that reports the wrong status here is a
    // confirmed payment either discarded or retried for 35 hours.
    // ------------------------------------------------------------------
    $created = '{"data":{"id":"pay_1","checkout_url":"https://host/c/abc","status":"pending"}}';
    $listed = '{"data":[{"id":"pay_1"}],"meta":{"page":1,"per_page":100,"total":1,"total_pages":1}}';

    $envelopeCases = [
        ['a 201 create success', 201, $created, true, 201, null],
        ['a 200 list with pagination', 200, $listed, true, 200, null],
        ['a 400 error envelope', 400, '{"error":{"code":"BAD_REQUEST","message":"bad"}}', false, 400, 'BAD_REQUEST'],
        ['a 402 with no prepaid balance', 402, '{"error":{"code":"INSUFFICIENT_BALANCE","message":"Top up."}}', false, 402, 'INSUFFICIENT_BALANCE'],
        ['a 409 order id conflict', 409, '{"error":{"code":"ORDER_ID_CONFLICT","message":"taken"}}', false, 409, 'ORDER_ID_CONFLICT'],
        ['a 422 validation failure', 422, '{"error":{"code":"VALIDATION_ERROR","message":"success_url"}}', false, 422, 'VALIDATION_ERROR'],
        ['a 429 rate limit', 429, '{"error":{"code":"RATE_LIMITED","message":"slow down"}}', false, 429, 'RATE_LIMITED'],
        ['a 500 carrying the error envelope', 500, '{"error":{"code":"INTERNAL_ERROR","message":"boom"}}', false, 500, 'INTERNAL_ERROR'],
        ['a 502 proxy page that is not JSON', 502, '<html>bad gateway</html>', false, 502, 'API_ERROR'],
        ['a 403 with an empty error code', 403, '{"error":{"code":"","message":""}}', false, 403, 'API_ERROR'],
        ['a 401 whose error member is a string', 401, '{"error":"nope"}', false, 401, 'API_ERROR'],
        ['a 200 body that is not JSON at all', 200, '<html>hello</html>', false, 200, 'INVALID_RESPONSE'],
        ['a 200 body that is JSON but not an object', 200, '[1,2,3]', false, 200, 'INVALID_RESPONSE'],
        ['a 200 body that is a bare JSON string', 200, '"pay_1"', false, 200, 'INVALID_RESPONSE'],
        ['a 200 body that is a bare JSON number', 200, '7', false, 200, 'INVALID_RESPONSE'],
        ['a 200 with an empty body', 200, '', false, 200, 'INVALID_RESPONSE'],
        ['a 204 with an empty body', 204, '', false, 204, 'INVALID_RESPONSE'],
        ['a 200 object with no data member', 200, '{"ok":true}', false, 200, 'INVALID_RESPONSE'],
        ['a 200 whose data member is a scalar', 200, '{"data":"pay_1"}', false, 200, 'INVALID_RESPONSE'],
        ['a 200 whose data member is null', 200, '{"data":null}', false, 200, 'INVALID_RESPONSE'],
        ['a 200 with truncated JSON', 200, '{"data":{"id":"pay_1"', false, 200, 'INVALID_RESPONSE'],
        ['a transport failure reporting no status', 0, false, false, 0, 'TRANSPORT_ERROR'],
        ['a transfer that broke after the status line', 200, false, false, 0, 'TRANSPORT_ERROR'],
        ['a transport that returned a null body', 200, null, false, 0, 'TRANSPORT_ERROR'],
    ];

    foreach ($envelopeCases as $case) {
        list($label, $status, $body, $expectOk, $expectStatus, $expectCode) = $case;

        $client = $build($status, $body);
        $result = $client->getPayment('pay_1');
        $sweep[] = $result;

        $t->eq($label . ' reports ok', $result['ok'], $expectOk);
        $t->eq($label . ' reports the status', $result['status'], $expectStatus);
        $t->eq($label . ' reports the code', $result['code'], $expectCode);
    }

    // ------------------------------------------------------------------
    // Unwrapping. The platform wraps success in {"data": ...} and failure in
    // {"error": {"code", "message"}}; a paginated read adds {"meta": ...}.
    // ------------------------------------------------------------------
    $client = $build(201, $created);
    $result = $client->createPayment(['fiat_amount' => '49.99']);
    $sweep[] = $result;
    $t->eq(
        'a create success unwraps the data member',
        $result['data'],
        ['id' => 'pay_1', 'checkout_url' => 'https://host/c/abc', 'status' => 'pending']
    );
    $t->null('a create success carries no meta', $result['meta']);
    $t->null('a create success carries no message', $result['message']);

    $client = $build(200, $listed);
    $result = $client->searchPayments('ps-a1b2c3d4-42');
    $sweep[] = $result;
    $t->eq('a paginated read unwraps the data member', $result['data'], [['id' => 'pay_1']]);
    $t->eq(
        'a paginated read preserves meta',
        $result['meta'],
        ['page' => 1, 'per_page' => 100, 'total' => 1, 'total_pages' => 1]
    );

    $client = $build(200, '{"data":{"id":"pay_1"},"meta":"nope"}');
    $result = $client->getPayment('pay_1');
    $sweep[] = $result;
    $t->true('a scalar meta still leaves the read successful', $result['ok']);
    $t->null('a scalar meta is dropped rather than passed through', $result['meta']);

    $client = $build(400, '{"error":{"code":"BAD_REQUEST","message":"bad"}}');
    $result = $client->getPayment('pay_1');
    $sweep[] = $result;
    $t->eq('an error envelope surfaces the message', $result['message'], 'bad');
    $t->null('an error envelope leaves data null', $result['data']);
    $t->null('an error envelope leaves meta null', $result['meta']);

    $client = $build(500, '<html>oops</html>');
    $result = $client->getPayment('pay_1');
    $sweep[] = $result;
    $t->eq(
        'an unreadable failure body still yields a usable message',
        $result['message'],
        'NoHoldPay returned HTTP 500.'
    );

    // ------------------------------------------------------------------
    // Never throws. A throw out of this class inside the webhook handler is a
    // 500 that the delivery ladder retries for 35 hours.
    // ------------------------------------------------------------------
    $client = $build(200, $created);
    $client->raise = new \RuntimeException('connection reset');
    $result = $client->getPayment('pay_1');
    $sweep[] = $result;
    $t->eq('a transport exception becomes a transport error', $result['code'], 'TRANSPORT_ERROR');
    $t->eq('a transport exception reports no status', $result['status'], 0);

    $client = $build(200, $created);
    $client->raise = new \Error('type error inside the transport');
    $result = $client->getPayment('pay_1');
    $sweep[] = $result;
    $t->eq('a transport Error is caught as well as an Exception', $result['code'], 'TRANSPORT_ERROR');

    $client = $build(200, $created);
    $client->next = 'not an array';
    $result = $client->getPayment('pay_1');
    $sweep[] = $result;
    $t->eq('a transport that answered with the wrong shape', $result['code'], 'TRANSPORT_ERROR');

    // ------------------------------------------------------------------
    // Refusals decided before anything goes on the wire. Each one must leave the
    // transport untouched, because the reason to refuse is that the request
    // itself would be wrong.
    // ------------------------------------------------------------------
    $client = new NoHoldPayApiTestClient($base, '');
    $result = $client->getPayment('pay_1');
    $sweep[] = $result;
    $t->eq('an unconfigured key refuses with NO_API_KEY', $result['code'], 'NO_API_KEY');
    $t->eq('an unconfigured key sends no request', count($client->calls), 0);
    $t->eq('an unconfigured key reports no status', $result['status'], 0);

    $client = new NoHoldPayApiTestClient($base, "pk_test_abc\r\nX-Injected: 1");
    $result = $client->getPayment('pay_1');
    $sweep[] = $result;
    $t->eq('a key carrying a control byte is refused', $result['code'], 'INVALID_API_KEY');
    $t->eq('a key carrying a control byte sends no request', count($client->calls), 0);

    $client = $build(200, $created);
    $result = $client->getPayment('');
    $sweep[] = $result;
    $t->eq('an empty payment id is refused', $result['code'], 'INVALID_PAYMENT_ID');
    $t->eq('an empty payment id never reaches the list route', count($client->calls), 0);

    $client = $build(200, $created);
    $result = $client->getPayment('   ');
    $sweep[] = $result;
    $t->eq('a whitespace-only payment id is refused', $result['code'], 'INVALID_PAYMENT_ID');

    $client = $build(200, $created);
    $result = $client->getPayment(null);
    $sweep[] = $result;
    $t->eq('a null payment id is refused', $result['code'], 'INVALID_PAYMENT_ID');

    $client = $build(200, $created);
    $result = $client->getPayment(42);
    $sweep[] = $result;
    $t->eq('a non-string payment id is refused', $result['code'], 'INVALID_PAYMENT_ID');

    $client = $build(200, $listed);
    $result = $client->searchPayments('');
    $sweep[] = $result;
    $t->eq('an empty search query is refused', $result['code'], 'INVALID_QUERY');
    $t->eq('an empty search query never lists the whole account', count($client->calls), 0);

    $client = $build(200, $listed);
    $result = $client->searchPayments('ab');
    $sweep[] = $result;
    $t->eq('a search query below the floor is refused', $result['code'], 'INVALID_QUERY');

    $client = $build(200, $listed);
    $result = $client->searchPayments(str_repeat('a', 201));
    $sweep[] = $result;
    $t->eq('a search query above the ceiling is refused', $result['code'], 'INVALID_QUERY');

    $client = $build(200, $listed);
    $result = $client->searchPayments(null);
    $sweep[] = $result;
    $t->eq('a null search query is refused', $result['code'], 'INVALID_QUERY');

    $client = $build(200, $listed);
    $result = $client->searchPayments('abc');
    $t->true('a search query at exactly the floor is sent', $result['ok']);

    $client = $build(201, $created);
    $result = $client->createPayment(['description' => "\xB1\x31 invalid utf8"]);
    $sweep[] = $result;
    $t->eq('an unencodable body is refused', $result['code'], 'REQUEST_ENCODE_FAILED');
    $t->eq('an unencodable body sends no request', count($client->calls), 0);

    $refusals = NoHoldPayApi::clientRefusalCodes();
    $t->true('the refusal list names the missing key', in_array('NO_API_KEY', $refusals, true));
    $t->true('the refusal list names the unencodable body', in_array('REQUEST_ENCODE_FAILED', $refusals, true));
    $t->eq('the refusal list has no other members', count($refusals), 5);

    // ------------------------------------------------------------------
    // Request shaping. The path, the method and the headers are all built here,
    // so they are asserted here.
    // ------------------------------------------------------------------
    $client = $build(201, $created);
    $client->createPayment(['fiat_amount' => '49.99', 'fiat_currency' => 'EUR']);
    $call = $client->calls[0];
    $t->eq('create posts to the payments collection', $call['url'], $base . '/api/v1/payments');
    $t->eq('create uses POST', $call['method'], 'POST');
    $t->eq('create sends the body as JSON', $call['body'], '{"fiat_amount":"49.99","fiat_currency":"EUR"}');
    $t->true('create authenticates with the bearer key', in_array('Authorization: Bearer ' . $key, $call['headers'], true));
    $t->true('create declares a JSON body', in_array('Content-Type: application/json', $call['headers'], true));
    $t->true('create suppresses the 100-continue handshake', in_array('Expect:', $call['headers'], true));
    $t->true('create accepts JSON back', in_array('Accept: application/json', $call['headers'], true));

    $client = $build(200, $created);
    $client->getPayment('pay_1');
    $call = $client->calls[0];
    $t->eq('a read addresses the single payment', $call['url'], $base . '/api/v1/payments/pay_1');
    $t->eq('a read uses GET', $call['method'], 'GET');
    $t->null('a read sends no body', $call['body']);
    $t->false('a read declares no content type', in_array('Content-Type: application/json', $call['headers'], true));

    $client = $build(200, $created);
    $client->getPayment('pay/../chains');
    $t->eq(
        'a payment id cannot escape its path segment',
        $client->calls[0]['url'],
        $base . '/api/v1/payments/pay%2F..%2Fchains'
    );

    $client = $build(200, $listed);
    $client->searchPayments('ps-a1b2c3d4-42');
    $t->eq(
        'a search is bounded and encoded',
        $client->calls[0]['url'],
        $base . '/api/v1/payments?per_page=100&q=ps-a1b2c3d4-42'
    );

    $client = $build(200, $listed);
    $client->searchPayments('a b&c=d');
    $t->eq(
        'a search query cannot inject another parameter',
        $client->calls[0]['url'],
        $base . '/api/v1/payments?per_page=100&q=a%20b%26c%3Dd'
    );

    $client = $build(200, '{"data":[]}');
    $result = $client->ping();
    $sweep[] = $result;
    $t->eq('the self check reads the chain list', $client->calls[0]['url'], $base . '/api/v1/chains');
    $t->eq('the self check uses GET', $client->calls[0]['method'], 'GET');
    $t->true('the self check succeeds on an empty catalogue', $result['ok']);

    // ------------------------------------------------------------------
    // cURL options. Peer verification, host verification and the redirect
    // refusal are what stop the merchant's live key leaving for a host nobody
    // named; the timeouts are what stop a hung request holding the cart lock.
    // ------------------------------------------------------------------
    $optionClient = new NoHoldPayApiTestClient($base, $key);
    $options = $optionClient->options('POST', $base . '/api/v1/payments', ['Accept: application/json'], '{}');

    if (function_exists('curl_init')) {
        $t->true(
            'the options verify the TLS peer',
            isset($options[CURLOPT_SSL_VERIFYPEER]) && $options[CURLOPT_SSL_VERIFYPEER] === true
        );
        $t->true(
            'the options verify the TLS host name',
            isset($options[CURLOPT_SSL_VERIFYHOST]) && $options[CURLOPT_SSL_VERIFYHOST] === 2
        );
        $t->true(
            'the options refuse to follow a redirect',
            isset($options[CURLOPT_FOLLOWLOCATION]) && $options[CURLOPT_FOLLOWLOCATION] === false
        );
        $t->true(
            'the options bound the connect phase',
            isset($options[CURLOPT_CONNECTTIMEOUT]) && $options[CURLOPT_CONNECTTIMEOUT] === 5
        );
        $t->true(
            'the options bound the whole request',
            isset($options[CURLOPT_TIMEOUT]) && $options[CURLOPT_TIMEOUT] === 15
        );
        $t->true(
            'the options carry the encoded body',
            isset($options[CURLOPT_POSTFIELDS]) && $options[CURLOPT_POSTFIELDS] === '{}'
        );
        $bodyless = $optionClient->options('GET', $base . '/api/v1/chains', [], null);
        $t->false(
            'the options omit the body member on a read',
            array_key_exists(CURLOPT_POSTFIELDS, $bodyless)
        );
    } else {
        $t->eq('the options are empty without the cURL extension', $options, []);
    }

    // ------------------------------------------------------------------
    // Base URL. An override that fails the syntax check is IGNORED rather than
    // obeyed, so a mistyped setting degrades to the correct endpoint instead of
    // sending a live key somewhere else.
    // ------------------------------------------------------------------
    $baseCases = [
        ['a plain https base is kept', 'https://api.example.test', 'https://api.example.test'],
        ['a trailing slash is dropped', 'https://api.example.test/', 'https://api.example.test'],
        ['several trailing slashes are dropped', 'https://api.example.test///', 'https://api.example.test'],
        ['a path prefix is kept', 'https://api.example.test/v2', 'https://api.example.test/v2'],
        ['surrounding whitespace is trimmed', '  https://api.example.test  ', 'https://api.example.test'],
        ['a plain http base is kept for the caller to judge', 'http://nhp.internal', 'http://nhp.internal'],
        ['an empty override falls back', '', 'https://api.noholdpay.com'],
        ['a null override falls back', null, 'https://api.noholdpay.com'],
        ['a non-string override falls back', ['https://api.example.test'], 'https://api.noholdpay.com'],
        ['a scheme-less override falls back', 'api.example.test', 'https://api.noholdpay.com'],
        ['a non-http scheme falls back', 'ftp://api.example.test', 'https://api.noholdpay.com'],
        ['a scheme with no host falls back', 'https://', 'https://api.noholdpay.com'],
        ['an override carrying a query falls back', 'https://api.example.test/?x=1', 'https://api.noholdpay.com'],
        ['an override carrying a fragment falls back', 'https://api.example.test/#x', 'https://api.noholdpay.com'],
        ['an override carrying whitespace falls back', 'https://api.example.test /x', 'https://api.noholdpay.com'],
        ['a single-character host is kept', 'https://x/', 'https://x'],
        ['an override that is only a scheme and slashes falls back', 'https:///', 'https://api.noholdpay.com'],
        ['an override hiding the real host in userinfo falls back', 'https://api.noholdpay.com@evil.example/', 'https://api.noholdpay.com'],
    ];

    foreach ($baseCases as $case) {
        list($label, $input, $expected) = $case;
        $client = new NoHoldPayApiTestClient($input, $key);
        $t->eq($label, $client->baseUrl(), $expected);
    }

    $client = $build(200, $created);
    $client->getPayment('pay_1');
    $t->eq(
        'the request is built against the resolved base',
        $client->calls[0]['url'],
        'https://api.example.test/api/v1/payments/pay_1'
    );

    // ------------------------------------------------------------------
    // Mode. The key prefix is the only authority; there is no separate switch.
    // ------------------------------------------------------------------
    $modeCases = [
        ['a live key is live mode', 'pk_live_c0ffee00c0ffee00', 'live'],
        ['a test key is test mode', 'pk_test_c0ffee00c0ffee00', 'test'],
        ['a bare live prefix is still live mode', 'pk_live_', 'live'],
        ['a bare test prefix is still test mode', 'pk_test_', 'test'],
        ['a padded key is read after trimming', "  pk_live_c0ffee00\n", 'live'],
        ['an empty key has no mode', '', null],
        ['a whitespace-only key has no mode', '   ', null],
        ['a null key has no mode', null, null],
        ['a non-string key has no mode', 12345, null],
        ['an array key has no mode', ['pk_live_x'], null],
        ['an unknown prefix has no mode', 'sk_live_c0ffee00', null],
        ['an uppercase prefix has no mode', 'PK_LIVE_C0FFEE00', null],
        ['a prefix that is not at the start has no mode', 'xpk_live_c0ffee00', null],
        ['a truncated prefix has no mode', 'pk_liv', null],
    ];

    foreach ($modeCases as $case) {
        list($label, $input, $expected) = $case;
        $t->eq($label, NoHoldPayApi::keyMode($input), $expected);
    }

    $client = new NoHoldPayApiTestClient($base, $key);
    $t->eq('the client reports the mode of its own key', $client->mode(), 'test');
    $t->true('the client reports that a key is present', $client->hasApiKey());

    $client = new NoHoldPayApiTestClient($base, '   ');
    $t->null('a whitespace-only key leaves the client with no mode', $client->mode());
    $t->false('a whitespace-only key counts as no key', $client->hasApiKey());

    // ------------------------------------------------------------------
    // Scrubbing. The key must never reach a log, a message or a panel.
    // ------------------------------------------------------------------
    $t->eq(
        'a secret is replaced wherever it appears',
        NoHoldPayApi::scrub('key ' . $key . ' used, ' . $key . ' again', [$key]),
        'key [redacted] used, [redacted] again'
    );
    $t->eq(
        'text without the secret is untouched',
        NoHoldPayApi::scrub('nothing sensitive here', [$key]),
        'nothing sensitive here'
    );
    $t->eq(
        'a needle below the minimum length is ignored',
        NoHoldPayApi::scrub('a short secret', ['a']),
        'a short secret'
    );
    $t->eq(
        'an empty needle is ignored',
        NoHoldPayApi::scrub('unchanged text', ['']),
        'unchanged text'
    );
    $t->eq(
        'a non-string needle is ignored',
        NoHoldPayApi::scrub('unchanged too', [null, 123, ['x']]),
        'unchanged too'
    );
    $t->eq(
        'an empty secret list leaves the subject alone',
        NoHoldPayApi::scrub('still here', []),
        'still here'
    );
    $t->eq('a non-string subject scrubs to an empty string', NoHoldPayApi::scrub(null, [$key]), '');
    $t->eq('an array subject scrubs to an empty string', NoHoldPayApi::scrub([$key], [$key]), '');

    $client = $build(401, '{"error":{"code":"UNAUTHORIZED","message":"key ' . $key . ' is revoked"}}');
    $result = $client->getPayment('pay_1');
    $sweep[] = $result;
    $t->eq(
        'an error message echoing the key is redacted',
        $result['message'],
        'key [redacted] is revoked'
    );

    $client = $build(403, '{"error":{"code":"' . $key . '","message":"odd"}}');
    $result = $client->getPayment('pay_1');
    $sweep[] = $result;
    $t->eq('an error code echoing the key is redacted', $result['code'], '[redacted]');

    // The sweep. Every envelope produced anywhere in this file, serialised and
    // searched for the key. A leak into any member - message, code, data - is
    // one back-office panel away from being on screen.
    $serialised = json_encode($sweep);
    $t->true('no envelope in this file carries the API key', strpos((string) $serialised, $key) === false);
    $t->true('the sweep covered every envelope built here', count($sweep) >= 40);

    // No return value carries the key, but the OBJECT still does, and
    // PrestaShop dev mode renders an uncaught throw through a dumper that walks
    // private properties. __debugInfo is what such a dumper is shown instead.
    // It covers var_dump() and Symfony's VarDumper; print_r() and var_export()
    // ignore it by design, which is why the standing rule remains that this
    // object never reaches a logger.
    $debugClient = $build(200, '{"data":{}}');
    $debugView = $debugClient->__debugInfo();
    $t->true('the debug view does not carry the key', strpos((string) json_encode($debugView), $key) === false);
    $t->eq('the debug view redacts the key rather than dropping the field', $debugView['apiKey'], '[redacted]');
    $t->eq('the debug view still names the base url', $debugView['baseUrl'], $debugClient->baseUrl());

    ob_start();
    var_dump($debugClient);
    $dumped = (string) ob_get_clean();
    $t->true('var_dump of the client does not print the key', strpos($dumped, $key) === false);
    $t->true('var_dump of the client prints the redaction', strpos($dumped, '[redacted]') !== false);

    // An unconfigured client reports an empty key, not a redaction. The two
    // read very differently to whoever is looking at the dump: one says the
    // credential is present and hidden, the other says there is not one.
    $blankClient = new NoHoldPayApiTestClient('', '', 'ua');
    $blankView = $blankClient->__debugInfo();
    $t->eq('the debug view of an unconfigured client shows an empty key', $blankView['apiKey'], '');

    // ==================================================================
    // shortenTimeouts - the maintenance ceiling, and the clamp on it
    // ==================================================================
    // The opportunistic pass runs inside an admin page load and cannot
    // interrupt a request already in flight, so it runs its client under a
    // shorter ceiling. The setter only ever SHORTENS. A caller able to lengthen
    // it could pin the cart-scoped advisory lock the create call holds for as
    // long as it liked, which is the hazard the defaults exist to bound.
    $ceil = new NoHoldPayApi('https://api.noholdpay.com', 'pk_test_x');
    $t->eq('a fresh client uses the money-path connect ceiling', $ceil->timeouts(), array(
        'connect' => NoHoldPayApi::CONNECT_TIMEOUT,
        'total' => NoHoldPayApi::TIMEOUT,
    ));

    $ceil->shortenTimeouts(NoHoldPayApi::MAINTENANCE_CONNECT_TIMEOUT, NoHoldPayApi::MAINTENANCE_TIMEOUT);
    $t->eq('the maintenance ceiling is applied', $ceil->timeouts(), array(
        'connect' => NoHoldPayApi::MAINTENANCE_CONNECT_TIMEOUT,
        'total' => NoHoldPayApi::MAINTENANCE_TIMEOUT,
    ));

    $t->true('the maintenance ceiling is genuinely shorter', NoHoldPayApi::MAINTENANCE_TIMEOUT < NoHoldPayApi::TIMEOUT);
    $t->true(
        'and its connect ceiling too',
        NoHoldPayApi::MAINTENANCE_CONNECT_TIMEOUT < NoHoldPayApi::CONNECT_TIMEOUT
    );

    // Every one of these must be refused, leaving the shorter values standing.
    foreach (array(
        'the money-path ceiling itself' => array(NoHoldPayApi::CONNECT_TIMEOUT, NoHoldPayApi::TIMEOUT),
        'a longer ceiling' => array(600, 600),
        'zero' => array(0, 0),
        'negative' => array(-1, -30),
        'non-numeric' => array('abc', 'abc'),
        'null' => array(null, null),
    ) as $label => $pair) {
        $ceil->shortenTimeouts($pair[0], $pair[1]);
        $t->eq('lengthening is refused: ' . $label, $ceil->timeouts(), array(
            'connect' => NoHoldPayApi::MAINTENANCE_CONNECT_TIMEOUT,
            'total' => NoHoldPayApi::MAINTENANCE_TIMEOUT,
        ));
    }

    // One axis at a time, from a fresh client, so a legal value on one side is
    // not silently carried by the other being refused.
    $oneAxis = new NoHoldPayApi('https://api.noholdpay.com', 'pk_test_x');
    $oneAxis->shortenTimeouts(999, 6);
    $t->eq('an illegal connect leaves the default standing', $oneAxis->timeouts(), array(
        'connect' => NoHoldPayApi::CONNECT_TIMEOUT,
        'total' => 6,
    ));
};
