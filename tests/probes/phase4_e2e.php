<?php
/**
 * Phase 4 harness: drive the reconciler, the failure channel and the pruner
 * against a real shop.
 *
 * There is no pk_test_ key in this environment, so no real payment is driven
 * and none is claimed. What IS real: a real cart, real orders created by
 * validateOrder, the real settle sequence against Order and OrderHistory, real
 * stock movement, the real advisory locks, and the reconciler reached through
 * the module's own opportunistic-maintenance entry point - the same one a real
 * admin page load calls. Only the far end of the API client is stood in for, by
 * phase4_stub.php, which the module reaches over its own cURL layer.
 *
 * The staging of carts, orders and payment rows is NOT re-implemented here.
 * tests/replay/stage.php already builds the multi-order shape correctly and
 * cleans up after itself, and a second staging implementation would be a second
 * thing to get subtly wrong. This file only does what phase 4 adds.
 *
 * Modes:
 *   age <payment_id> <seconds>   push every timestamp on the row back, so the
 *                                row is as old as a shop that was down that long
 *   answer <payment_id> <status> [confirmation_type] [amount]
 *                                write the fixture the reconciler will read
 *   mode <ok|http500|timeout|garbage>   how the stub behaves next
 *   snapshot <payment_id>        the whole database picture, as JSON
 *   stock                        quantity of the two staged products
 *   unthrottle                   clear the pass stamp, so the next call runs
 *   throttlestamp                what the pass stamp currently is
 *   pass                         run one maintenance pass through the module's
 *                                own entry point, exactly as a page load does
 *   logs [min_id]                NoHoldPay rows in ps_log
 *   logclear                     forget the shop log, so a count means something
 *   escalation                   the escalation half of the shop state row
 *   deliveries                   the delivery table
 *   seeddeliveries <days_old> <n>  delivery rows planted at a chosen age
 *   retention                    the retention window and the cutoff it makes
 *   settings                     the settings that matter to phase 4
 *   secret <value>               overwrite the stored webhook secret
 *   webhookurl                   the address the module built for itself
 *   pagetoken                    the employee-bound token the buttons post
 *
 * Usage inside a cell:  php /tmp/nhp_p4/phase4_e2e.php <mode> [args]
 *
 * Not part of the shipped module and not run by the suite.
 */

require_once '/var/www/html/config/config.inc.php';

// Cart pricing, order totals and the state-change mail all reach the Symfony
// container, which only the HTTP front controller and bin/console normally
// build. PrestaShop 9 splits the kernel per application and PrestaShop 8 has a
// single one.
if (!isset($GLOBALS['kernel']) || $GLOBALS['kernel'] === null) {
    $nhpKernelClass = class_exists('FrontKernel') ? 'FrontKernel' : 'AppKernel';
    $nhpKernel = new $nhpKernelClass('dev', true);
    $nhpKernel->boot();
    $GLOBALS['kernel'] = $nhpKernel;
    PrestaShop\PrestaShop\Adapter\SymfonyContainer::resetStaticCache();
}

require_once _PS_MODULE_DIR_ . 'noholdpay/noholdpay.php';

define('NHP_P4_DIR', '/tmp/nhp_p4');
define('NHP_P4_PAYMENTS', NHP_P4_DIR . '/payments');
define('NHP_P4_MODE', NHP_P4_DIR . '/mode');
define('NHP_STAGE_STATE', '/tmp/nhp_replay/stage.json');

if (!is_dir(NHP_P4_PAYMENTS)) {
    @mkdir(NHP_P4_PAYMENTS, 0777, true);
}

/**
 * @param string $sql
 *
 * @return array
 */
function p4q($sql)
{
    $rows = Db::getInstance(true)->executeS($sql, true, false);

    return is_array($rows) ? $rows : array();
}

/**
 * @param string $sql
 *
 * @return void
 */
function p4x($sql)
{
    Db::getInstance(true)->execute($sql);
}

/**
 * @param array $value
 *
 * @return void
 */
function p4say(array $value)
{
    echo json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
}

/**
 * @return int
 */
function p4Shop()
{
    $idShop = (int) Configuration::get('PS_SHOP_DEFAULT');

    return $idShop > 0 ? $idShop : 1;
}

/**
 * @return array
 */
function p4StageState()
{
    $raw = @file_get_contents(NHP_STAGE_STATE);
    $state = is_string($raw) ? json_decode($raw, true) : null;

    return is_array($state) ? $state : array();
}

/**
 * @param string $paymentId
 *
 * @return array
 */
function p4Row($paymentId)
{
    $rows = p4q('SELECT * FROM ' . _DB_PREFIX_ . "noholdpay_payment WHERE payment_id = '" . pSQL($paymentId) . "'");

    return isset($rows[0]) ? $rows[0] : array();
}

// ---------------------------------------------------------------------------
// Modes
// ---------------------------------------------------------------------------

/**
 * Make a row as old as a shop that was down that long.
 *
 * Every timestamp the reconciler can read as an age anchor is moved, not just
 * the creation one. The selector takes the LATEST of them, so moving one and
 * leaving another would produce a row that is old by the query and young by the
 * decision, which measures the staging rather than the module.
 *
 * @param array $argv
 *
 * @return void
 */
function p4Age(array $argv)
{
    $paymentId = isset($argv[2]) ? (string) $argv[2] : '';
    $seconds = isset($argv[3]) ? (int) $argv[3] : 0;
    if ($paymentId === '' || $seconds < 1) {
        p4say(array('ok' => false, 'why' => 'usage: age <payment_id> <seconds>'));
        exit(1);
    }

    p4x('UPDATE ' . _DB_PREFIX_ . 'noholdpay_payment SET
            date_add = DATE_SUB(date_add, INTERVAL ' . $seconds . ' SECOND),
            date_upd = DATE_SUB(date_upd, INTERVAL ' . $seconds . ' SECOND),
            expires_at = DATE_SUB(expires_at, INTERVAL ' . $seconds . ' SECOND),
            expired_at = IF(expired_at IS NULL, NULL, DATE_SUB(expired_at, INTERVAL ' . $seconds . ' SECOND)),
            last_failure_at = IF(last_failure_at IS NULL, NULL,
                DATE_SUB(last_failure_at, INTERVAL ' . $seconds . ' SECOND))
        WHERE payment_id = \'' . pSQL($paymentId) . '\'');

    $row = p4Row($paymentId);
    p4say(array(
        'ok' => $row !== array(),
        'payment_id' => $paymentId,
        'moved_back_seconds' => $seconds,
        'date_add' => isset($row['date_add']) ? $row['date_add'] : null,
        'expires_at' => isset($row['expires_at']) ? $row['expires_at'] : null,
        'window_seconds' => NoHoldPayReconcile::defaultWindowSeconds(),
        'now' => date('Y-m-d H:i:s'),
        'is_candidate' => $row === array() ? false : NoHoldPayReconcile::isCandidate($row, time()),
    ));
}

/**
 * @param array $argv
 *
 * @return void
 */
function p4Answer(array $argv)
{
    $paymentId = isset($argv[2]) ? (string) $argv[2] : '';
    $status = isset($argv[3]) ? (string) $argv[3] : 'confirmed';
    $confirmation = isset($argv[4]) && $argv[4] !== '' ? (string) $argv[4] : 'full';
    if ($paymentId === '') {
        p4say(array('ok' => false, 'why' => 'usage: answer <payment_id> <status> [confirmation_type]'));
        exit(1);
    }

    $row = p4Row($paymentId);
    if ($row === array()) {
        p4say(array('ok' => false, 'why' => 'no such payment row'));
        exit(1);
    }

    $amount = isset($argv[5]) && $argv[5] !== ''
        ? (string) $argv[5]
        : sprintf('%.8F', (float) $row['quoted_amount']);

    $payload = array(
        'id' => $paymentId,
        'status' => $status,
        'order_id' => (string) $row['order_id'],
        'fiat_amount' => $amount,
        'fiat_currency' => (string) $row['quoted_currency'],
        'confirmation_type' => $confirmation,
    );

    $file = NHP_P4_PAYMENTS . '/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $paymentId) . '.json';
    @file_put_contents($file, json_encode($payload));

    p4say(array('ok' => true, 'file' => $file, 'payload' => $payload));
}

/**
 * @param array $argv
 *
 * @return void
 */
function p4Mode(array $argv)
{
    $mode = isset($argv[2]) ? (string) $argv[2] : 'ok';
    @file_put_contents(NHP_P4_MODE, $mode);
    p4say(array('ok' => true, 'mode' => trim((string) @file_get_contents(NHP_P4_MODE))));
}

/**
 * Everything about one payment, from every table that can move.
 *
 * @param array $argv
 *
 * @return void
 */
function p4Snapshot(array $argv)
{
    $paymentId = isset($argv[2]) ? (string) $argv[2] : '';
    $row = p4Row($paymentId);
    if ($row === array()) {
        p4say(array('ok' => false, 'why' => 'no such payment row', 'payment_id' => $paymentId));
        exit(1);
    }

    $idPayment = (int) $row['id_nhp_payment'];
    $orderIds = array();
    foreach (p4q('SELECT id_order FROM ' . _DB_PREFIX_ . 'noholdpay_payment_order
        WHERE id_nhp_payment = ' . $idPayment . ' ORDER BY id_order ASC') as $link) {
        $orderIds[] = (int) $link['id_order'];
    }

    $orders = array();
    $ledger = array();
    $payments = array();
    $history = array();
    $messages = array();
    if (count($orderIds) > 0) {
        $list = implode(',', $orderIds);

        foreach (p4q('SELECT id_order, reference, current_state, total_paid, total_paid_real, valid, id_currency
            FROM ' . _DB_PREFIX_ . 'orders WHERE id_order IN (' . $list . ') ORDER BY id_order ASC') as $o) {
            $state = new OrderState((int) $o['current_state'], (int) Configuration::get('PS_LANG_DEFAULT'));
            $orders[] = array(
                'id_order' => (int) $o['id_order'],
                'reference' => (string) $o['reference'],
                'current_state' => (int) $o['current_state'],
                'state_name' => is_string($state->name) ? $state->name : '',
                'state_paid' => (int) $state->paid,
                'state_logable' => (int) $state->logable,
                'total_paid' => (string) $o['total_paid'],
                'total_paid_real' => (string) $o['total_paid_real'],
                'valid' => (int) $o['valid'],
            );
        }

        foreach (p4q('SELECT transaction_id, id_order, amount, date_add FROM ' . _DB_PREFIX_ . 'noholdpay_credit
            WHERE id_order IN (' . $list . ') ORDER BY id_order ASC') as $c) {
            $ledger[] = $c;
        }

        foreach (p4q('SELECT id_order_history, id_order, id_order_state, date_add FROM '
            . _DB_PREFIX_ . 'order_history WHERE id_order IN (' . $list . ')
            ORDER BY id_order ASC, id_order_history ASC') as $h) {
            $history[] = $h;
        }

        foreach (p4q('SELECT id_message, id_order, LEFT(message, 220) AS message FROM ' . _DB_PREFIX_ . 'message
            WHERE id_order IN (' . $list . ') ORDER BY id_message ASC') as $m) {
            $messages[] = $m;
        }
    }

    if ($row['order_reference'] !== null && $row['order_reference'] !== '') {
        foreach (p4q('SELECT id_order_payment, order_reference, amount, payment_method, transaction_id
            FROM ' . _DB_PREFIX_ . "order_payment WHERE order_reference = '"
            . pSQL((string) $row['order_reference']) . "' ORDER BY id_order_payment ASC") as $p) {
            $payments[] = $p;
        }
    }

    p4say(array(
        'ok' => true,
        'now' => date('Y-m-d H:i:s'),
        'payment_row' => $row,
        'is_candidate_now' => NoHoldPayReconcile::isCandidate($row, time()),
        'order_ids' => $orderIds,
        'orders' => $orders,
        'credit_ledger' => $ledger,
        'order_payment' => $payments,
        'order_history' => $history,
        'messages' => $messages,
        'stock' => p4StockNow(),
    ));
}

/**
 * Give the command-line context the objects an HTTP request would already have.
 *
 * @param int $idShop
 *
 * @return void
 */
function p4FillContext($idShop)
{
    Shop::setContext(Shop::CONTEXT_SHOP, (int) $idShop);
    $ctx = Context::getContext();
    $ctx->shop = new Shop((int) $idShop);
    ShopUrl::resetMainDomainCache();
    $ctx->language = new Language((int) Configuration::get('PS_LANG_DEFAULT'));
    $ctx->currency = new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT'));
    $ctx->country = new Country((int) Configuration::get('PS_COUNTRY_DEFAULT'));
    $ctx->link = new Link();
}

/**
 * @return array
 */
function p4StockNow()
{
    $state = p4StageState();
    $idShop = p4Shop();
    $out = array();
    foreach (array('product_a', 'product_b') as $key) {
        if (!isset($state[$key])) {
            continue;
        }
        $out[$key] = array(
            'id_product' => (int) $state[$key],
            'quantity' => (int) StockAvailable::getQuantityAvailableByProduct((int) $state[$key], 0, $idShop),
        );
    }

    return $out;
}

/**
 * @return void
 */
function p4Stock()
{
    p4say(array('ok' => true, 'stock' => p4StockNow()));
}

/**
 * @return void
 */
function p4Unthrottle()
{
    p4x('UPDATE ' . _DB_PREFIX_ . 'noholdpay_state SET pruned_at = NULL WHERE id_shop = ' . p4Shop());
    p4say(array('ok' => true, 'pruned_at' => p4ThrottleStampValue()));
}

/**
 * @return mixed
 */
function p4ThrottleStampValue()
{
    $rows = p4q('SELECT pruned_at FROM ' . _DB_PREFIX_ . 'noholdpay_state WHERE id_shop = ' . p4Shop());

    return isset($rows[0]['pruned_at']) ? $rows[0]['pruned_at'] : null;
}

/**
 * @return void
 */
function p4ThrottleStamp()
{
    p4say(array('ok' => true, 'pruned_at' => p4ThrottleStampValue(), 'now' => date('Y-m-d H:i:s')));
}

/**
 * One maintenance pass, through the module's own entry point.
 *
 * The same call the configuration page makes after it has finished rendering,
 * with the same collaborators built the same way. Nothing about the pass is
 * re-implemented here - a harness that drove its own reconciler would prove the
 * harness works.
 *
 * @return void
 */
function p4Pass()
{
    $module = Module::getInstanceByName('noholdpay');
    if (!$module || !$module->active) {
        p4say(array('ok' => false, 'why' => 'the noholdpay module is not installed and active here'));
        exit(1);
    }

    $idShop = p4Shop();
    $before = p4ThrottleStampValue();

    // A command-line bootstrap leaves Context::$currency null, and the shop's
    // computing precision is read off it. The module fails CLOSED on a precision
    // it cannot read, so without this every multi-order settle driven from here
    // refuses with a precision diagnostic - which would be the harness being
    // measured rather than the module. A real page load always has a currency.
    p4FillContext($idShop);

    $module->armLogScrubbing();

    // Reflection reaches the module's own private builders, so the pass runs on
    // exactly the collaborators the configuration page hands it. Building a
    // store and a settle object here instead would be a second wiring, and a
    // second wiring is the one thing this test cannot afford to be measuring.
    $reflection = new ReflectionClass($module);
    $call = function ($name, array $args = array()) use ($reflection, $module) {
        $method = $reflection->getMethod($name);
        $method->setAccessible(true);

        return $method->invokeArgs($module, $args);
    };

    $module->runOpportunisticMaintenance(
        $idShop,
        $call('store'),
        $call('settle'),
        $call('gateway'),
        $call('apiForShop', array($idShop))
    );

    p4say(array(
        'ok' => true,
        'id_shop' => $idShop,
        'throttle_before' => $before,
        'throttle_after' => p4ThrottleStampValue(),
        'ran' => $before !== p4ThrottleStampValue(),
    ));
}

/**
 * @param array $argv
 *
 * @return void
 */
function p4Logs(array $argv)
{
    $min = isset($argv[2]) ? (int) $argv[2] : 0;
    $rows = p4q('SELECT id_log, severity, error_code, LEFT(message, 300) AS message, object_type, date_add
        FROM ' . _DB_PREFIX_ . 'log WHERE id_log > ' . $min . " AND message LIKE '%NoHoldPay%'
        ORDER BY id_log ASC");

    $bySeverity = array();
    foreach ($rows as $row) {
        $key = (string) (int) $row['severity'];
        $bySeverity[$key] = isset($bySeverity[$key]) ? $bySeverity[$key] + 1 : 1;
    }

    p4say(array(
        'ok' => true,
        'min_id' => $min,
        'count' => count($rows),
        'by_severity' => $bySeverity,
        'rows' => $rows,
    ));
}

/**
 * @return void
 */
function p4LogClear()
{
    p4x('DELETE FROM ' . _DB_PREFIX_ . 'log');
    p4say(array('ok' => true, 'remaining' => count(p4q('SELECT id_log FROM ' . _DB_PREFIX_ . 'log'))));
}

/**
 * @return void
 */
function p4Escalation()
{
    $rows = p4q('SELECT * FROM ' . _DB_PREFIX_ . 'noholdpay_state WHERE id_shop = ' . p4Shop());
    p4say(array(
        'ok' => true,
        'state' => isset($rows[0]) ? $rows[0] : null,
        'now' => date('Y-m-d H:i:s'),
        'escalation_window' => NoHoldPayFailures::ESCALATION_WINDOW,
        'escalation_min_gap' => NoHoldPayFailures::ESCALATION_MIN_GAP,
    ));
}

/**
 * @return void
 */
function p4Deliveries()
{
    p4say(array(
        'ok' => true,
        'count' => count(p4q('SELECT delivery_id FROM ' . _DB_PREFIX_ . 'noholdpay_delivery')),
        'rows' => p4q('SELECT delivery_id, event, payment_id, verdict, date_add
            FROM ' . _DB_PREFIX_ . 'noholdpay_delivery ORDER BY date_add ASC, delivery_id ASC'),
    ));
}

/**
 * Plant delivery rows at a chosen age, so the pruner has something to decide on.
 *
 * @param array $argv
 *
 * @return void
 */
function p4SeedDeliveries(array $argv)
{
    $days = isset($argv[2]) ? (int) $argv[2] : 1;
    $count = isset($argv[3]) ? (int) $argv[3] : 1;
    if ($count < 1) {
        p4say(array('ok' => false, 'why' => 'usage: seeddeliveries <days_old> <n>'));
        exit(1);
    }

    // PHP's clock and not the database's NOW(). The module stamps every DATETIME
    // it writes with PHP's clock and prunes against a cutoff built the same way,
    // and the shop timezone here is two hours off the database session, so a row
    // planted with NOW() would be dated two hours away from what it is compared
    // against. That is not enough to flip either side of this test, which is
    // exactly why it has to be right - a staging error this small is one that
    // hides rather than fails.
    $stamp = date('Y-m-d H:i:s', time() - ($days * 86400));

    $made = array();
    for ($i = 0; $i < $count; ++$i) {
        $id = 'p4seed_' . $days . 'd_' . $i . '_' . substr(hash('sha256', microtime(true) . $i), 0, 8);
        p4x('INSERT INTO ' . _DB_PREFIX_ . "noholdpay_delivery (delivery_id, event, payment_id, id_order, verdict, date_add)
            VALUES ('" . pSQL($id) . "', 'payment.confirmed', 'pay_p4_seed', NULL, 'ok', '" . pSQL($stamp) . "')");
        $made[] = $id;
    }

    p4say(array('ok' => true, 'days_old' => $days, 'stamped' => $stamp, 'seeded' => $made));
}

/**
 * The retention window is a shipped constant, not a merchant setting, so this
 * reports it rather than setting it.
 *
 * @return void
 */
function p4Retention()
{
    $days = NoHoldPaySchema::retentionDays(null);
    p4say(array(
        'ok' => true,
        'days' => $days,
        'min_days' => NoHoldPaySchema::MIN_RETENTION_DAYS,
        'max_days' => NoHoldPaySchema::MAX_RETENTION_DAYS,
        'cutoff' => NoHoldPaySchema::pruneCutoff(time(), $days),
        'now' => date('Y-m-d H:i:s'),
    ));
}

/**
 * @return void
 */
function p4Settings()
{
    Configuration::resetStaticCache();
    $module = Module::getInstanceByName('noholdpay');
    p4say(array(
        'ok' => true,
        'ps_version' => _PS_VERSION_,
        'php_version' => PHP_VERSION,
        'database' => _DB_NAME_,
        'id_shop' => p4Shop(),
        'api_base' => (string) Configuration::get(NoHoldPaySettings::KEY_API_BASE),
        'api_key_prefix' => substr((string) Configuration::get(NoHoldPaySettings::KEY_API_KEY), 0, 8),
        'webhook_secret_len' => strlen((string) Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_SECRET)),
        'retention_days' => NoHoldPaySchema::retentionDays(null),
        'state_cancelled' => (string) Configuration::get(NoHoldPaySettings::KEY_STATE_CANCELLED),
        'module_active' => $module ? (int) $module->active : 0,
        'window_seconds' => NoHoldPayReconcile::defaultWindowSeconds(),
    ));
}

/**
 * @param array $argv
 *
 * @return void
 */
function p4Secret(array $argv)
{
    $value = isset($argv[2]) ? (string) $argv[2] : '';
    Configuration::updateValue(NoHoldPaySettings::KEY_WEBHOOK_SECRET, $value);
    Configuration::resetStaticCache();
    p4say(array(
        'ok' => true,
        'stored_len' => strlen((string) Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_SECRET)),
    ));
}

/**
 * @return void
 */
function p4WebhookUrl()
{
    $token = Configuration::getGlobalValue(NoHoldPaySettings::KEY_URL_TOKEN);
    $link = Context::getContext()->link;
    p4say(array(
        'ok' => true,
        'url_token' => (string) $token,
        'webhook_url' => (string) $link->getModuleLink('noholdpay', 'webhook', array('token' => $token), true),
    ));
}

/**
 * @return void
 */
function p4PageToken()
{
    p4say(array(
        'ok' => true,
        'page_token' => NoHoldPaySettings::pageToken(1, defined('_COOKIE_KEY_') ? _COOKIE_KEY_ : ''),
    ));
}

// ---------------------------------------------------------------------------
// Dispatch
// ---------------------------------------------------------------------------

$p4Argv = isset($argv) && is_array($argv) ? $argv : array('phase4_e2e.php');
$p4Mode = isset($p4Argv[1]) && $p4Argv[1] !== '' ? (string) $p4Argv[1] : 'settings';

if ($p4Mode === 'age') {
    p4Age($p4Argv);
} elseif ($p4Mode === 'answer') {
    p4Answer($p4Argv);
} elseif ($p4Mode === 'mode') {
    p4Mode($p4Argv);
} elseif ($p4Mode === 'snapshot') {
    p4Snapshot($p4Argv);
} elseif ($p4Mode === 'stock') {
    p4Stock();
} elseif ($p4Mode === 'unthrottle') {
    p4Unthrottle();
} elseif ($p4Mode === 'throttlestamp') {
    p4ThrottleStamp();
} elseif ($p4Mode === 'pass') {
    p4Pass();
} elseif ($p4Mode === 'logs') {
    p4Logs($p4Argv);
} elseif ($p4Mode === 'logclear') {
    p4LogClear();
} elseif ($p4Mode === 'escalation') {
    p4Escalation();
} elseif ($p4Mode === 'deliveries') {
    p4Deliveries();
} elseif ($p4Mode === 'seeddeliveries') {
    p4SeedDeliveries($p4Argv);
} elseif ($p4Mode === 'retention') {
    p4Retention();
} elseif ($p4Mode === 'settings') {
    p4Settings();
} elseif ($p4Mode === 'secret') {
    p4Secret($p4Argv);
} elseif ($p4Mode === 'webhookurl') {
    p4WebhookUrl();
} elseif ($p4Mode === 'pagetoken') {
    p4PageToken();
} else {
    p4say(array('ok' => false, 'why' => 'unknown mode ' . $p4Mode));
    exit(2);
}
