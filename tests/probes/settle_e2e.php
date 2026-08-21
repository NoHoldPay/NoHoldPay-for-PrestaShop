<?php
/**
 * Phase 3 end-to-end check for the settle slice: does a real multi-order cart
 * end up with exactly ONE OrderPayment per order, each carrying that order's
 * own total, and does a second settle-class delivery add nothing?
 *
 * The unit suite proves the decision table with fakes. This proves the two
 * claims that only a real shop can answer, and they are the two that cost money
 * if they are wrong:
 *
 *   - changeIdOrderState with the third argument true records ONE payment per
 *     order. With it false, PrestaShop's invoice loop fabricates a second
 *     full-amount payment for every order, silently.
 *   - the payment.overpaid event that follows payment.confirmed carries a
 *     different envelope id, so delivery dedup does not stop it. Only the
 *     in-lock applied stamp does.
 *
 * It runs against the order set probe3_multiorder.php leaves behind, so run
 * that probe's prepare and run first. Every phase is a separate process because
 * PrestaShop memoises order history into a static.
 *
 * Run, in order:
 *   docker exec <cell> php /tmp/probe3_multiorder.php prepare
 *   docker exec <cell> php /tmp/probe3_multiorder.php run
 *   docker exec <cell> php /tmp/settle_e2e.php seed
 *   ... fire the signed deliveries ...
 *   docker exec <cell> php /tmp/settle_e2e.php check
 *   docker exec <cell> php /tmp/settle_e2e.php clean
 */

require_once '/var/www/html/config/config.inc.php';

// The state-change mail formats its amount through the Symfony container, which
// only the HTTP front controller and bin/console normally build. A bare
// config.inc.php bootstrap has to boot one by hand or addWithemail() fatals.
// PrestaShop 9 splits the kernel per application and PrestaShop 8 has one.
if (!isset($GLOBALS['kernel']) || $GLOBALS['kernel'] === null) {
    $nhpKernelClass = class_exists('FrontKernel') ? 'FrontKernel' : 'AppKernel';
    $nhpKernel = new $nhpKernelClass('dev', true);
    $nhpKernel->boot();
    $GLOBALS['kernel'] = $nhpKernel;
    PrestaShop\PrestaShop\Adapter\SymfonyContainer::resetStaticCache();
}

define('NHP_E2E_STATE', '/tmp/nhp_settle_e2e.json');
define('NHP_E2E_STUB', '/tmp/nhp_stub_payment.json');
define('NHP_E2E_PAYMENT_ID', 'pay_e2e_settle_0001');

$mode = isset($argv[1]) ? $argv[1] : 'check';

/**
 * @param string $sql
 *
 * @return array
 */
function e2eRows($sql)
{
    $rows = Db::getInstance(true)->executeS($sql, true, false);

    return is_array($rows) ? $rows : array();
}

/**
 * @param string $sql
 *
 * @return void
 */
function e2eRun($sql)
{
    Db::getInstance(true)->execute($sql);
}

/**
 * @param array $value
 *
 * @return void
 */
function e2eSay(array $value)
{
    echo json_encode($value), "\n";
}

if ($mode === 'seed') {
    $probe = @file_get_contents('/tmp/nhp_probe3_state.json');
    $probe = is_string($probe) ? json_decode($probe, true) : null;
    if (!is_array($probe) || empty($probe['id_cart'])) {
        e2eSay(array('ok' => false, 'why' => 'probe 3 has not left a cart behind'));
        exit(1);
    }

    $idCart = (int) $probe['id_cart'];
    $orders = e2eRows(
        'SELECT id_order, reference, total_paid, id_currency, current_state FROM ' . _DB_PREFIX_ . 'orders'
            . ' WHERE id_cart = ' . $idCart . ' ORDER BY id_order ASC'
    );
    if (count($orders) < 2) {
        e2eSay(array('ok' => false, 'why' => 'the cart did not split into several orders'));
        exit(1);
    }

    // config.inc.php sets shop, cookie, language, customer, link and country
    // but NOT currency, and getComputingPrecision() reads the currency's own
    // precision. Only the front controller fills that in, so a bare CLI
    // bootstrap has to do it by hand.
    if (!isset(Context::getContext()->currency) || !is_object(Context::getContext()->currency)) {
        Context::getContext()->currency = new Currency((int) $orders[0]['id_currency']);
    }

    // The snapshot is one rounding of the whole cart, exactly as the redirect
    // path takes it, and NOT the sum of the per-package totals. That is the
    // point of the tolerance the settle path applies.
    $quoted = 0.0;
    foreach ($orders as $order) {
        $quoted += (float) $order['total_paid'];
    }
    $quoted = Tools::ps_round($quoted, Context::getContext()->getComputingPrecision());

    $idShop = (int) Context::getContext()->shop->id;
    $reference = pSQL((string) $orders[0]['reference']);
    $idCurrency = (int) $orders[0]['id_currency'];
    $orderId = 'ps-e2e-' . $idCart;

    e2eRun('DELETE FROM ' . _DB_PREFIX_ . "noholdpay_payment WHERE order_id = '" . pSQL($orderId) . "'");
    e2eRun(
        'INSERT INTO ' . _DB_PREFIX_ . 'noholdpay_payment'
        . ' (id_shop, id_cart, order_id, payment_id, order_reference, quoted_amount, quoted_currency,'
        . ' quoted_id_currency, key_mode, checkout_url, status, mint_attempts, expires_at, date_add, date_upd)'
        . " VALUES (" . $idShop . ', ' . $idCart . ", '" . pSQL($orderId) . "', '" . pSQL(NHP_E2E_PAYMENT_ID)
        . "', '" . $reference . "', '" . sprintf('%.6F', $quoted) . "', 'EUR', " . $idCurrency
        . ", 'test', 'https://example.invalid/c', 'awaiting_payment', 1, DATE_ADD(NOW(), INTERVAL 1 HOUR),"
        . ' NOW(), NOW())'
    );
    $idPayment = (int) Db::getInstance(true)->Insert_ID();

    $ids = array();
    foreach ($orders as $order) {
        $idOrder = (int) $order['id_order'];
        $ids[] = $idOrder;
        e2eRun(
            'INSERT IGNORE INTO ' . _DB_PREFIX_ . 'noholdpay_payment_order (id_nhp_payment, id_order)'
            . ' VALUES (' . $idPayment . ', ' . $idOrder . ')'
        );
    }

    // What the stub API answers. The re-verification compares this against the
    // stored snapshot, so it has to agree with the row above or the settle path
    // refuses - which is itself the correct behaviour and not what this probe
    // is measuring.
    file_put_contents(NHP_E2E_STUB, json_encode(array('data' => array(
        'id' => NHP_E2E_PAYMENT_ID,
        'status' => 'confirmed',
        'order_id' => $orderId,
        'fiat_amount' => sprintf('%.8F', $quoted),
        'fiat_currency' => 'EUR',
        'confirmation_type' => 'full',
    ))));

    file_put_contents(NHP_E2E_STATE, json_encode(array(
        'id_nhp_payment' => $idPayment,
        'id_cart' => $idCart,
        'orders' => $ids,
        'quoted' => sprintf('%.6F', $quoted),
        'order_id' => $orderId,
        'payment_id' => NHP_E2E_PAYMENT_ID,
    )));

    e2eSay(array(
        'ok' => true,
        'id_nhp_payment' => $idPayment,
        'orders' => $ids,
        'per_order_totals' => array_map(function ($order) {
            return $order['total_paid'];
        }, $orders),
        'quoted' => sprintf('%.6F', $quoted),
        'payment_id' => NHP_E2E_PAYMENT_ID,
    ));
    exit(0);
}

if ($mode === 'check') {
    $state = @file_get_contents(NHP_E2E_STATE);
    $state = is_string($state) ? json_decode($state, true) : null;
    if (!is_array($state)) {
        e2eSay(array('ok' => false, 'why' => 'seed first'));
        exit(1);
    }

    $ids = implode(',', array_map('intval', $state['orders']));
    $orders = e2eRows(
        'SELECT id_order, reference, total_paid, total_paid_real, current_state FROM ' . _DB_PREFIX_ . 'orders'
            . ' WHERE id_order IN (' . $ids . ') ORDER BY id_order ASC'
    );
    $references = array();
    foreach ($orders as $order) {
        $references[] = "'" . pSQL($order['reference']) . "'";
    }

    $payments = e2eRows(
        'SELECT order_reference, amount, transaction_id, payment_method FROM ' . _DB_PREFIX_ . 'order_payment'
            . ' WHERE order_reference IN (' . implode(',', $references) . ') ORDER BY id_order_payment ASC'
    );
    $ledger = e2eRows(
        'SELECT transaction_id, id_order, amount FROM ' . _DB_PREFIX_ . 'noholdpay_credit'
            . ' WHERE id_order IN (' . $ids . ') ORDER BY id_order ASC'
    );
    $deliveries = e2eRows(
        'SELECT delivery_id, `event`, verdict FROM ' . _DB_PREFIX_ . 'noholdpay_delivery'
            . " WHERE payment_id = '" . pSQL($state['payment_id']) . "' ORDER BY date_add ASC, delivery_id ASC"
    );
    $rows = e2eRows(
        'SELECT status, applied_at, last_failure FROM ' . _DB_PREFIX_ . 'noholdpay_payment'
            . ' WHERE id_nhp_payment = ' . (int) $state['id_nhp_payment']
    );

    e2eSay(array(
        'ok' => true,
        'orders' => $orders,
        'order_payments' => $payments,
        'credit_ledger' => $ledger,
        'deliveries' => $deliveries,
        'payment_row' => $rows,
        'ps_os_payment' => (int) Configuration::get('PS_OS_PAYMENT'),
    ));
    exit(0);
}

if ($mode === 'fabricate') {
    // The deliberate negative control for the one hardcoded argument on the
    // money path. The settle gateway passes true to changeIdOrderState so that
    // the payment just recorded is linked to the invoice. With FALSE, the
    // invoice still reports the whole total outstanding and PrestaShop's own
    // paid-state loop invents a second payment to settle it - silently, with no
    // method and with the order reference standing in for one.
    //
    // Run on its own cart, after probe 3's prepare and run, and never on a cart
    // the main probe already settled.
    $probe = @file_get_contents('/tmp/nhp_probe3_state.json');
    $probe = is_string($probe) ? json_decode($probe, true) : null;
    if (!is_array($probe) || empty($probe['id_cart'])) {
        e2eSay(array('ok' => false, 'why' => 'probe 3 has not left a cart behind'));
        exit(1);
    }

    $orders = e2eRows(
        'SELECT id_order, reference, total_paid, id_currency FROM ' . _DB_PREFIX_ . 'orders'
            . ' WHERE id_cart = ' . (int) $probe['id_cart'] . ' ORDER BY id_order ASC'
    );
    if (count($orders) < 1) {
        e2eSay(array('ok' => false, 'why' => 'no order to work with'));
        exit(1);
    }

    $target = $orders[count($orders) - 1];
    $idOrder = (int) $target['id_order'];
    $order = new Order($idOrder);
    $amount = (string) $target['total_paid'];

    // A bare CLI bootstrap carries no currency, and setInvoice() reaches for the
    // computing precision, which reads one. Only the front controller fills it
    // in - which is the same gap the seed step documents.
    if (!isset(Context::getContext()->currency) || !is_object(Context::getContext()->currency)) {
        Context::getContext()->currency = new Currency((int) $order->id_currency);
    }

    $order->addOrderPayment($amount, 'ProbeFalseArm', 'probe_false_tx', new Currency((int) $order->id_currency));

    $history = new OrderHistory();
    $history->id_order = $idOrder;
    $history->changeIdOrderState((int) Configuration::get('PS_OS_PAYMENT'), $order, false);
    $history->addWithemail(true, array());

    $rows = e2eRows(
        'SELECT op.id_order_payment, op.order_reference, op.amount, op.transaction_id, op.payment_method'
            . ' FROM ' . _DB_PREFIX_ . 'order_payment op'
            . " WHERE op.order_reference = '" . pSQL((string) $target['reference']) . "'"
            . ' ORDER BY op.id_order_payment ASC'
    );

    e2eSay(array(
        'ok' => true,
        'id_order' => $idOrder,
        'recorded_once' => $amount,
        'order_payment_rows_for_this_reference' => count($rows),
        'rows' => $rows,
    ));
    exit(0);
}

if ($mode === 'clean') {
    $state = @file_get_contents(NHP_E2E_STATE);
    $state = is_string($state) ? json_decode($state, true) : null;
    if (is_array($state)) {
        $ids = implode(',', array_map('intval', $state['orders']));
        e2eRun('DELETE FROM ' . _DB_PREFIX_ . 'noholdpay_credit WHERE id_order IN (' . $ids . ')');
        e2eRun(
            'DELETE FROM ' . _DB_PREFIX_ . "noholdpay_delivery WHERE payment_id = '"
            . pSQL($state['payment_id']) . "'"
        );
        e2eRun(
            'DELETE FROM ' . _DB_PREFIX_ . 'noholdpay_payment_order WHERE id_nhp_payment = '
            . (int) $state['id_nhp_payment']
        );
        e2eRun(
            'DELETE FROM ' . _DB_PREFIX_ . 'noholdpay_payment WHERE id_nhp_payment = '
            . (int) $state['id_nhp_payment']
        );
    }
    @unlink(NHP_E2E_STATE);
    @unlink(NHP_E2E_STUB);

    e2eSay(array('ok' => true, 'cleaned' => true));
    exit(0);
}

e2eSay(array('ok' => false, 'why' => 'unknown mode'));
exit(1);
