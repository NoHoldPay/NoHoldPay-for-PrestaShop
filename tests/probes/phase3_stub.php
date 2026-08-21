<?php
/**
 * A one-file stand-in for the NoHoldPay API, for the phase 3 probes.
 *
 * We hold no pk_test_ key in this environment, so no real testnet payment can
 * be driven. Everything the module sends is answered from a canned file that
 * the probe writes, and every request the module makes is appended to a log the
 * probe reads back. That keeps the module's own client, its URL building, its
 * timeouts and its envelope normalisation on the real path - only the far end
 * is stood in for.
 *
 * Routes answered, and nothing else:
 *   POST /api/v1/payments        -> /tmp/nhp_stub_create.json
 *   GET  /api/v1/payments/{id}   -> /tmp/nhp_stub_payment.json
 *
 * Run inside the cell:
 *   php -S 127.0.0.1:9099 /tmp/phase3_stub.php
 *
 * Not part of the shipped module and not run by the suite.
 */

$path = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
$path = is_string($path) ? $path : '/';
$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
$raw = (string) @file_get_contents('php://input');

@file_put_contents(
    '/tmp/nhp_stub_log.jsonl',
    json_encode(array(
        'at' => date('c'),
        'method' => $method,
        'path' => $path,
        'query' => isset($_SERVER['QUERY_STRING']) ? $_SERVER['QUERY_STRING'] : '',
        'body' => $raw,
    )) . "\n",
    FILE_APPEND
);

header('Content-Type: application/json; charset=utf-8');

if ($method === 'POST' && $path === '/api/v1/payments') {
    $body = @file_get_contents('/tmp/nhp_stub_create.json');
    if (!is_string($body) || $body === '') {
        http_response_code(503);
        echo '{"error":{"code":"NO_CANNED_CREATE","message":"the probe wrote no create answer"}}';

        exit;
    }
    http_response_code(201);
    echo $body;

    exit;
}

if ($method === 'GET' && strpos($path, '/api/v1/payments/') === 0) {
    $body = @file_get_contents('/tmp/nhp_stub_payment.json');
    if (!is_string($body) || $body === '') {
        http_response_code(503);
        echo '{"error":{"code":"NO_CANNED_PAYMENT","message":"the probe wrote no payment answer"}}';

        exit;
    }
    http_response_code(200);
    echo $body;

    exit;
}

http_response_code(404);
echo '{"error":{"code":"NOT_FOUND","message":"no such route"}}';
