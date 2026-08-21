<?php
/**
 * A CONTROLLABLE stand-in for the NoHoldPay API, for the phase 4 probes.
 *
 * We hold no pk_test_ key in this environment, so no real payment can be driven
 * and none is claimed. Everything the module sends still goes out through its
 * own cURL layer, its own URL building, its own timeouts and its own envelope
 * normalisation - only the far end is this file.
 *
 * What phase 3 needed was one canned answer. What phase 4 needs is the ability
 * to make the far end BEHAVE BADLY on demand, because the whole question the
 * reconciler has to answer correctly is "what do you do when you cannot get an
 * answer". So a mode file decides how the next request is served:
 *
 *   ok        serve the per-payment fixture, 200
 *   http500   answer 500 with an error envelope
 *   timeout   sleep past any client timeout, then answer
 *   garbage   answer 200 with a body that is not JSON
 *
 * "Unreachable" is not a mode. It is produced by stopping this server, which is
 * the only faithful way to get a connection refused rather than a simulation of
 * one.
 *
 * Routes answered, and nothing else. A stub that answered everything would hide
 * a call the module should not be making.
 *   GET  /api/v1/payments/{id}   -> payments/{id}.json
 *   POST /api/v1/payments        -> a fresh awaiting payment
 *   GET  /api/v1/chains          -> the cheapest authenticated read
 *
 * Run inside the cell:
 *   PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:9099 /tmp/nhp_p4/phase4_stub.php
 *
 * Not part of the shipped module and not run by the suite.
 */

define('NHP_P4_DIR', '/tmp/nhp_p4');
define('NHP_P4_PAYMENTS', NHP_P4_DIR . '/payments');
define('NHP_P4_MODE', NHP_P4_DIR . '/mode');
define('NHP_P4_LOG', NHP_P4_DIR . '/api.log');

if (!is_dir(NHP_P4_PAYMENTS)) {
    @mkdir(NHP_P4_PAYMENTS, 0777, true);
}

/**
 * @param string $line
 *
 * @return void
 */
function nhpP4Log($line)
{
    @file_put_contents(
        NHP_P4_LOG,
        sprintf('%.6F', microtime(true)) . ' ' . $line . "\n",
        FILE_APPEND | LOCK_EX
    );
}

/**
 * @param int   $status
 * @param array $payload
 *
 * @return void
 */
function nhpP4Send($status, array $payload)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload);
}

/**
 * @return string
 */
function nhpP4Mode()
{
    $raw = @file_get_contents(NHP_P4_MODE);

    return is_string($raw) ? trim($raw) : 'ok';
}

$nhpMethod = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
$nhpPath = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
$nhpPath = is_string($nhpPath) ? $nhpPath : '/';
$nhpMode = nhpP4Mode();

nhpP4Log($nhpMethod . ' ' . $nhpPath . ' mode=' . $nhpMode);

if ($nhpMode === 'http500') {
    nhpP4Send(500, array('error' => array('code' => 'STUB_FORCED_500', 'message' => 'forced by the probe')));

    exit;
}

if ($nhpMode === 'timeout') {
    // Longer than any timeout the module sets, so the client gives up first.
    sleep(30);
    nhpP4Send(200, array('data' => array('id' => 'too-late')));

    exit;
}

if ($nhpMode === 'garbage') {
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo '<html>not json at all</html>';

    exit;
}

if ($nhpMethod === 'GET' && strpos($nhpPath, '/api/v1/payments/') === 0) {
    $nhpId = rawurldecode(substr($nhpPath, strlen('/api/v1/payments/')));
    $nhpFile = NHP_P4_PAYMENTS . '/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $nhpId) . '.json';
    $nhpRaw = @file_get_contents($nhpFile);

    if (!is_string($nhpRaw)) {
        nhpP4Send(404, array('error' => array('code' => 'NOT_FOUND', 'message' => 'no such payment')));

        exit;
    }

    $nhpPayment = json_decode($nhpRaw, true);
    if (!is_array($nhpPayment)) {
        nhpP4Send(500, array('error' => array('code' => 'STUB_UNREADABLE', 'message' => 'bad fixture')));

        exit;
    }

    nhpP4Send(200, array('data' => $nhpPayment));

    exit;
}

if ($nhpMethod === 'POST' && $nhpPath === '/api/v1/payments') {
    $nhpBody = json_decode((string) file_get_contents('php://input'), true);
    $nhpBody = is_array($nhpBody) ? $nhpBody : array();

    $nhpOrderId = isset($nhpBody['order_id']) && is_string($nhpBody['order_id']) ? $nhpBody['order_id'] : '';
    $nhpId = 'pay_p4_' . substr(hash('sha256', $nhpOrderId . '|' . microtime(true) . '|' . mt_rand()), 0, 20);

    $nhpPayment = array(
        'id' => $nhpId,
        'status' => 'awaiting_payment',
        'order_id' => $nhpOrderId,
        'fiat_amount' => isset($nhpBody['fiat_amount']) ? $nhpBody['fiat_amount'] : '0',
        'fiat_currency' => isset($nhpBody['fiat_currency']) ? $nhpBody['fiat_currency'] : '',
        'confirmation_type' => 'full',
        'checkout_url' => 'https://checkout.example.invalid/' . $nhpId,
        'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
    );

    @file_put_contents(NHP_P4_PAYMENTS . '/' . $nhpId . '.json', json_encode($nhpPayment), LOCK_EX);
    nhpP4Log('MINTED ' . $nhpId . ' order_id=' . $nhpOrderId);

    nhpP4Send(201, array('data' => $nhpPayment));

    exit;
}

if ($nhpMethod === 'GET' && strpos($nhpPath, '/api/v1/chains') === 0) {
    nhpP4Send(200, array('data' => array()));

    exit;
}

nhpP4Send(404, array('error' => array('code' => 'NOT_FOUND', 'message' => 'no such route')));
