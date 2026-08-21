<?php
/**
 * A stand-in for the NoHoldPay API, for the adversarial replay scenarios.
 *
 * The settle path re-verifies every confirmed webhook with a real HTTP call to
 * GET /api/v1/payments/{id} before any money is recorded, and that call is
 * deliberately not stubbable from inside the module - a seam that let a test
 * skip the re-verification would be a seam a bug could use too. So the
 * scenarios point the shop's configured API base at this instead.
 *
 * It answers only the routes the module actually calls. Anything else is a 404,
 * on purpose: a stub that answered everything would hide a call the module
 * should not be making.
 *
 * Every request is appended to a log file, which is what lets the two-concurrent-
 * redirect scenario COUNT how many payments were minted rather than infer it
 * from the rows that survived.
 *
 * Run it inside the cell, with workers so that concurrent re-verification calls
 * are not serialised by the stub itself - a single-threaded stub would decide
 * the lock race before the lock ever saw it:
 *
 *   PHP_CLI_SERVER_WORKERS=16 php -S 127.0.0.1:9099 /tmp/nhp_replay/apistub.php
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

define('NHP_STUB_DIR', '/tmp/nhp_replay');
define('NHP_STUB_PAYMENTS', NHP_STUB_DIR . '/payments');
define('NHP_STUB_LOG', NHP_STUB_DIR . '/api.log');

if (!is_dir(NHP_STUB_PAYMENTS)) {
    @mkdir(NHP_STUB_PAYMENTS, 0777, true);
}

/**
 * @param string $line
 *
 * @return void
 */
function nhpStubLog($line)
{
    @file_put_contents(
        NHP_STUB_LOG,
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
function nhpStubSend($status, array $payload)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload);
}

$nhpMethod = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
$nhpPath = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
$nhpPath = is_string($nhpPath) ? $nhpPath : '/';

nhpStubLog($nhpMethod . ' ' . (isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : ''));

// The read the settle path makes before it takes the lock.
if ($nhpMethod === 'GET' && strpos($nhpPath, '/api/v1/payments/') === 0) {
    $nhpId = rawurldecode(substr($nhpPath, strlen('/api/v1/payments/')));
    $nhpFile = NHP_STUB_PAYMENTS . '/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $nhpId) . '.json';
    $nhpRaw = @file_get_contents($nhpFile);

    if (!is_string($nhpRaw)) {
        nhpStubSend(404, array('error' => array('code' => 'NOT_FOUND', 'message' => 'no such payment')));

        exit;
    }

    $nhpPayment = json_decode($nhpRaw, true);
    if (!is_array($nhpPayment)) {
        nhpStubSend(500, array('error' => array('code' => 'STUB_UNREADABLE', 'message' => 'bad fixture')));

        exit;
    }

    nhpStubSend(200, array('data' => $nhpPayment));

    exit;
}

// The mint the redirect path makes under the cart lock.
if ($nhpMethod === 'POST' && $nhpPath === '/api/v1/payments') {
    $nhpBody = json_decode((string) file_get_contents('php://input'), true);
    $nhpBody = is_array($nhpBody) ? $nhpBody : array();

    $nhpOrderId = isset($nhpBody['order_id']) && is_string($nhpBody['order_id']) ? $nhpBody['order_id'] : '';
    $nhpId = 'pay_stub_' . substr(hash('sha256', $nhpOrderId . '|' . microtime(true) . '|' . mt_rand()), 0, 24);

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

    @file_put_contents(
        NHP_STUB_PAYMENTS . '/' . $nhpId . '.json',
        json_encode($nhpPayment),
        LOCK_EX
    );
    nhpStubLog('MINTED ' . $nhpId . ' order_id=' . $nhpOrderId);

    nhpStubSend(201, array('data' => $nhpPayment));

    exit;
}

// The cheapest authenticated read, used by the configuration self-check.
if ($nhpMethod === 'GET' && strpos($nhpPath, '/api/v1/chains') === 0) {
    nhpStubSend(200, array('data' => array()));

    exit;
}

nhpStubSend(404, array('error' => array('code' => 'NOT_FOUND', 'message' => 'no such route')));
