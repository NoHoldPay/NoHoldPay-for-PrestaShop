<?php
/**
 * A one-file stand-in for the NoHoldPay API, for the settle end-to-end probe.
 *
 * The settle path must re-verify a confirmed webhook against the API before any
 * money is recorded, and that call is deliberately not stubbable from inside the
 * module - so the probe points the configured API base at this instead. It
 * answers the one route the settle path calls and nothing else.
 *
 * Run: php -S 127.0.0.1:9099 settle_e2e_stub.php
 */

$path = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
$body = @file_get_contents('/tmp/nhp_stub_payment.json');

header('Content-Type: application/json; charset=utf-8');

if (!is_string($path) || strpos($path, '/api/v1/payments/') !== 0 || !is_string($body)) {
    http_response_code(404);
    echo '{"error":{"code":"NOT_FOUND","message":"no such route"}}';

    exit;
}

http_response_code(200);
echo $body;
