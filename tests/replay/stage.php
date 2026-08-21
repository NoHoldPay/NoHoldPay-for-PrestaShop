<?php
/**
 * Shop-side staging for the adversarial replay scenarios.
 *
 * The replayer fires the requests. This puts the shop in the exact state each
 * scenario needs before it does, and reads back what the shop looks like
 * afterwards. It runs INSIDE a PrestaShop cell, because everything it does -
 * building a cart, calling validateOrder, reading an order back - needs the real
 * core rather than a fixture.
 *
 * The order set it builds is deliberately a MULTI-ORDER one. One PrestaShop
 * cart legitimately produces several orders sharing one reference whenever the
 * products cannot travel in one package, and the settle path credits each of
 * them its own total. Staging a single-order cart would leave the whole
 * per-order loop, the reconciliation tolerance and the paired ledger key
 * untested, so the harder shape is the default rather than an extra.
 *
 * Every scenario gets a FRESH order set rather than a reset one. Undoing a
 * credit means deleting an append-only payment row, rewinding an order state,
 * and reclaiming an invoice number that core never reclaims, and a reset that
 * got any of that subtly wrong would make the next scenario measure the reset
 * instead of the module.
 *
 * Modes:
 *   prepare              one-time shop setup: force the package split, silence
 *                        mail, point the API base at the stub, store the
 *                        credentials. Remembers what it changed.
 *   mint [label] [single] a fresh cart, its orders, our payment row and the stub
 *                        fixture the re-verification will read. Prints JSON.
 *   cart                 a fresh cart with NO order, for the redirect race.
 *                        Served over HTTP it also writes the front-office
 *                        cookie, which is the only way a later request arrives
 *                        owning that cart.
 *   config               what the shop actually holds, read through a cleared
 *                        cache. Run before every scenario.
 *   inspect <payment_id> the whole database picture for one payment.
 *   lockname <payment_id> the advisory lock name the settle path will take.
 *   cachedemo            what the query cache does to an ordinary table read.
 *   lockcache <step>     what it does to an advisory lock, which names no table
 *                        and so can never be evicted. Steps: warm, probe.
 *   cleanup              remove everything this file created and restore what
 *                        it changed.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

require_once '/var/www/html/config/config.inc.php';
require_once '/var/www/html/modules/noholdpay/noholdpay.php';

// Cart::getOrderTotal reaches the Symfony container to price shipping, and
// OrderHistory formats its mail amount through it, so a bare config.inc.php
// bootstrap fatals the moment a carrier is priced. Only the HTTP front
// controller and bin/console normally build one. PrestaShop 9 splits the kernel
// per application and PrestaShop 8 has a single one.
if (!isset($GLOBALS['kernel']) || $GLOBALS['kernel'] === null) {
    $nhpKernelClass = class_exists('FrontKernel') ? 'FrontKernel' : 'AppKernel';
    $nhpKernel = new $nhpKernelClass('dev', true);
    $nhpKernel->boot();
    $GLOBALS['kernel'] = $nhpKernel;
    PrestaShop\PrestaShop\Adapter\SymfonyContainer::resetStaticCache();
}

define('NHP_STAGE_DIR', '/tmp/nhp_replay');
define('NHP_STAGE_STATE', NHP_STAGE_DIR . '/stage.json');
define('NHP_STAGE_PAYMENTS', NHP_STAGE_DIR . '/payments');

if (!is_dir(NHP_STAGE_PAYMENTS)) {
    @mkdir(NHP_STAGE_PAYMENTS, 0777, true);
}

// ---------------------------------------------------------------------------
// Small helpers
// ---------------------------------------------------------------------------

/**
 * Every read here passes use_cache false. This file measures what the database
 * holds right now, and a cached answer would be a measurement of an earlier
 * statement in the same request.
 *
 * @param string $sql
 *
 * @return array
 */
function nhpRows($sql)
{
    $rows = Db::getInstance(true)->executeS($sql, true, false);

    return is_array($rows) ? $rows : array();
}

/**
 * @param string $sql
 *
 * @return void
 */
function nhpExec($sql)
{
    Db::getInstance(true)->execute($sql);
}

/**
 * @param array $value
 *
 * @return void
 */
function nhpSay(array $value)
{
    echo json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
}

/**
 * @return array
 */
function nhpState()
{
    $raw = @file_get_contents(NHP_STAGE_STATE);
    $out = is_string($raw) ? json_decode($raw, true) : null;

    return is_array($out) ? $out : array();
}

/**
 * @param array $patch
 *
 * @return array
 */
function nhpSaveState(array $patch)
{
    $state = array_merge(nhpState(), $patch);
    @file_put_contents(NHP_STAGE_STATE, json_encode($state));

    return $state;
}

/**
 * @param string $key
 * @param mixed  $value
 *
 * @return void
 */
function nhpAppendState($key, $value)
{
    $state = nhpState();
    $list = isset($state[$key]) && is_array($state[$key]) ? $state[$key] : array();
    $list[] = $value;
    nhpSaveState(array($key => $list));
}

/**
 * @param array $ids
 *
 * @return string
 */
function nhpIdList(array $ids)
{
    $clean = array();
    foreach ($ids as $id) {
        $clean[] = (int) $id;
    }

    return implode(',', $clean);
}

/**
 * Bring a request up to something validateOrder can run inside.
 *
 * config.inc.php sets shop, cookie, language, customer, link and country. It
 * does not set cart or currency, and getComputingPrecision() reads the currency.
 *
 * @param int $idShop
 *
 * @return Context
 */
function nhpContext($idShop)
{
    Shop::setContext(Shop::CONTEXT_SHOP, $idShop);
    $ctx = Context::getContext();
    $ctx->shop = new Shop($idShop);
    ShopUrl::resetMainDomainCache();
    $ctx->language = new Language((int) Configuration::get('PS_LANG_DEFAULT'));
    $ctx->currency = new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT'));
    $ctx->country = new Country((int) Configuration::get('PS_COUNTRY_DEFAULT'));
    $ctx->link = new Link();

    return $ctx;
}

/**
 * @param Context $ctx
 * @param int     $idCustomer
 * @param int     $idAddress
 * @param array   $productIds
 *
 * @return Cart
 */
function nhpMakeCart($ctx, $idCustomer, $idAddress, array $productIds)
{
    $customer = new Customer((int) $idCustomer);

    $cart = new Cart();
    $cart->id_shop = (int) $ctx->shop->id;
    $cart->id_shop_group = (int) $ctx->shop->id_shop_group;
    $cart->id_customer = (int) $idCustomer;
    $cart->id_address_delivery = (int) $idAddress;
    $cart->id_address_invoice = (int) $idAddress;
    $cart->id_lang = (int) $ctx->language->id;
    $cart->id_currency = (int) $ctx->currency->id;
    $cart->id_carrier = 0;
    $cart->recyclable = 0;
    $cart->gift = 0;
    $cart->secure_key = $customer->secure_key;
    $cart->add();

    $ctx->cart = $cart;
    $ctx->customer = $customer;

    foreach ($productIds as $idProduct) {
        $cart->updateQty(1, (int) $idProduct, null, false, 'up', (int) $idAddress);
    }

    nhpAppendState('carts', (int) $cart->id);

    return new Cart((int) $cart->id);
}

// ---------------------------------------------------------------------------
// Modes
// ---------------------------------------------------------------------------

/**
 * One-time shop setup.
 *
 * @param array $argv
 *
 * @return void
 */
function nhpPrepare(array $argv)
{
    $apiBase = isset($argv[2]) ? (string) $argv[2] : 'http://127.0.0.1:9099';
    $apiKey = isset($argv[3]) ? (string) $argv[3] : 'pk_test_replayreplayreplayreplayreplay01';
    $secret = isset($argv[4]) ? (string) $argv[4] : 'whsec_replay_secret_0123456789abcdef';

    $idShop = (int) Configuration::get('PS_SHOP_DEFAULT');
    if ($idShop < 1) {
        $idShop = 1;
    }
    $ctx = nhpContext($idShop);

    $customerRow = nhpRows('SELECT c.id_customer, a.id_address
        FROM ' . _DB_PREFIX_ . 'customer c
        INNER JOIN ' . _DB_PREFIX_ . 'address a ON a.id_customer = c.id_customer AND a.deleted = 0
        INNER JOIN ' . _DB_PREFIX_ . 'country co ON co.id_country = a.id_country AND co.active = 1
        WHERE c.active = 1 AND c.deleted = 0
        ORDER BY c.id_customer ASC, a.id_address ASC
        LIMIT 1');
    if (!$customerRow) {
        nhpSay(array('ok' => false, 'why' => 'no active customer with a deliverable address'));
        exit(1);
    }
    $idCustomer = (int) $customerRow[0]['id_customer'];
    $idAddress = (int) $customerRow[0]['id_address'];

    $productRows = nhpRows('SELECT p.id_product
        FROM ' . _DB_PREFIX_ . 'product p
        INNER JOIN ' . _DB_PREFIX_ . 'product_shop ps ON ps.id_product = p.id_product AND ps.id_shop = ' . $idShop . '
        INNER JOIN ' . _DB_PREFIX_ . 'stock_available sa ON sa.id_product = p.id_product
            AND sa.id_product_attribute = 0 AND sa.quantity > 40
        WHERE ps.active = 1 AND p.is_virtual = 0 AND p.cache_default_attribute = 0
        ORDER BY p.id_product ASC
        LIMIT 4');
    if (count($productRows) < 2) {
        nhpSay(array('ok' => false, 'why' => 'fewer than two simple, well-stocked products in the catalogue'));
        exit(1);
    }
    $productA = (int) $productRows[0]['id_product'];
    $productB = (int) $productRows[1]['id_product'];

    // Cleared BEFORE the baseline is measured, so prepare can be run twice.
    // Without this the second run measures the restrictions the first run wrote,
    // reports that the products share no carrier, and refuses - which reads as a
    // catalogue problem rather than as a re-run.
    nhpExec('DELETE FROM ' . _DB_PREFIX_ . 'product_carrier
        WHERE id_product IN (' . $productA . ',' . $productB . ') AND id_shop = ' . $idShop);
    Cache::clean('*');

    // The package split is what makes one cart become several orders, and core
    // keys it on the set of carriers each product can travel with. Two products
    // with no carrier in common cannot share a package.
    $probeCart = nhpMakeCart($ctx, $idCustomer, $idAddress, array($productA, $productB));
    $carriersA = Carrier::getAvailableCarrierList(new Product($productA), 0, $idAddress, $idShop, $probeCart);
    $carriersB = Carrier::getAvailableCarrierList(new Product($productB), 0, $idAddress, $idShop, $probeCart);
    $probeCart->delete();

    $shared = array_values(array_intersect($carriersA, $carriersB));
    if (count($shared) < 2) {
        nhpSay(array('ok' => false, 'why' => 'the two products share fewer than two carriers, cannot split'));
        exit(1);
    }
    $carrierA = (int) $shared[0];
    $carrierB = (int) $shared[1];

    // The restriction table keys on carrier REFERENCE, not on carrier id: a
    // carrier edited in the back office gets a new id and keeps its reference.
    $references = array();
    foreach (nhpRows('SELECT id_carrier, id_reference FROM ' . _DB_PREFIX_ . 'carrier
        WHERE id_carrier IN (' . $carrierA . ',' . $carrierB . ')') as $row) {
        $references[(int) $row['id_carrier']] = (int) $row['id_reference'];
    }

    nhpExec('DELETE FROM ' . _DB_PREFIX_ . 'product_carrier
        WHERE id_product IN (' . $productA . ',' . $productB . ') AND id_shop = ' . $idShop);
    nhpExec('INSERT INTO ' . _DB_PREFIX_ . 'product_carrier (id_product, id_carrier_reference, id_shop) VALUES
        (' . $productA . ',' . $references[$carrierA] . ',' . $idShop . '),
        (' . $productB . ',' . $references[$carrierB] . ',' . $idShop . ')');

    // validateOrder sends the order confirmation itself, and Mail::send falls
    // through to Tools::dieOrLog on total failure, which DIES while the shop is
    // in debug mode. A container has no mail transport, so the staging would end
    // mid-request for a reason that has nothing to do with what is being staged.
    // 3 is "never send". Restored by cleanup.
    $originalMail = (int) Configuration::get('PS_MAIL_METHOD');
    Configuration::updateValue('PS_MAIL_METHOD', 3);

    Configuration::updateValue(NoHoldPaySettings::KEY_API_BASE, $apiBase);
    Configuration::updateValue(NoHoldPaySettings::KEY_API_KEY, $apiKey);
    Configuration::updateValue(NoHoldPaySettings::KEY_WEBHOOK_SECRET, $secret);

    // Read back through a CLEARED cache, never through the one the write just
    // seeded. Configuration::updateValue populates the static cache with the
    // pristine input, so the same request reads back perfectly whatever the
    // database actually stored - which is the exact reason this module keeps
    // structured data out of that table. A staging step that trusted the
    // in-request read would report a secret the shop does not hold, and every
    // delivery after it would be refused for a reason that names the wrong thing.
    Configuration::resetStaticCache();
    $storedSecret = (string) Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_SECRET);
    $storedBase = (string) Configuration::get(NoHoldPaySettings::KEY_API_BASE);
    if ($storedSecret !== $secret || $storedBase !== $apiBase) {
        nhpSay(array(
            'ok' => false,
            'why' => 'the credentials did not survive the write',
            'secret_wanted' => $secret,
            'secret_stored' => $storedSecret,
            'api_base_wanted' => $apiBase,
            'api_base_stored' => $storedBase,
        ));
        exit(1);
    }

    nhpSaveState(array(
        'id_shop' => $idShop,
        'id_customer' => $idCustomer,
        'id_address' => $idAddress,
        'product_a' => $productA,
        'product_b' => $productB,
        'original_mail_method' => $originalMail,
        'stock_before' => array(
            'product_a' => (int) StockAvailable::getQuantityAvailableByProduct($productA, 0, $idShop),
            'product_b' => (int) StockAvailable::getQuantityAvailableByProduct($productB, 0, $idShop),
        ),
    ));

    nhpSay(array(
        'ok' => true,
        'ps_version' => _PS_VERSION_,
        'php_version' => PHP_VERSION,
        'database' => _DB_NAME_,
        'id_shop' => $idShop,
        'id_customer' => $idCustomer,
        'id_address' => $idAddress,
        'products' => array($productA, $productB),
        'carriers' => array($carrierA, $carrierB),
        'api_base' => (string) Configuration::get(NoHoldPaySettings::KEY_API_BASE),
        'webhook_secret' => $secret,
        'url_token' => (string) Configuration::getGlobalValue(NoHoldPaySettings::KEY_URL_TOKEN),
        'computing_precision' => (int) $ctx->getComputingPrecision(),
        'ps_os_payment' => (int) Configuration::getGlobalValue('PS_OS_PAYMENT'),
    ));
}

/**
 * A settled-but-not-yet-credited payment, ready for a delivery to land on.
 *
 * Multi-order by DEFAULT, because that is the shape the settle loop exists for
 * and the one a single-order staging would leave untested. The optional third
 * argument narrows it to one product, and therefore one package and one order,
 * for the cases that want the ordinary shape as well as the hard one.
 *
 * @param array $argv
 *
 * @return void
 */
function nhpMint(array $argv)
{
    $label = isset($argv[2]) ? preg_replace('/[^a-z0-9_]/', '', strtolower($argv[2])) : 'x';
    $single = isset($argv[3]) && strtolower((string) $argv[3]) === 'single';
    $state = nhpState();
    if (!$state || !isset($state['id_shop'])) {
        nhpSay(array('ok' => false, 'why' => 'run prepare first'));
        exit(1);
    }

    $idShop = (int) $state['id_shop'];
    $ctx = nhpContext($idShop);

    $products = $single
        ? array((int) $state['product_a'])
        : array((int) $state['product_a'], (int) $state['product_b']);

    $cart = nhpMakeCart(
        $ctx,
        (int) $state['id_customer'],
        (int) $state['id_address'],
        $products
    );
    $ctx->cart = $cart;

    $precision = (int) $ctx->getComputingPrecision();

    // One rounding of the WHOLE cart, exactly as the redirect path takes it and
    // deliberately NOT the sum of the per-package totals. The difference between
    // those two is what the settle path's tolerance exists for.
    $quoted = Tools::ps_round((float) $cart->getOrderTotal(true, Cart::BOTH), $precision);

    $module = Module::getInstanceByName('noholdpay');
    if (!$module || !$module->active) {
        nhpSay(array('ok' => false, 'why' => 'the noholdpay module is not installed and active here'));
        exit(1);
    }

    $awaiting = (int) Configuration::getGlobalValue('NOHOLDPAY_OS_AWAITING');
    $module->validateOrder(
        (int) $cart->id,
        $awaiting,
        0,
        $module->displayName,
        null,
        array('{nhp_payment_id}' => 'replay'),
        null,
        false,
        $cart->secure_key,
        null,
        null
    );

    $reference = (string) $module->currentOrderReference;

    // Filtered on id_cart. getByReference is reference-only, and a reference
    // collision would otherwise adopt a stranger's order.
    $orders = array();
    foreach (Order::getByReference($reference)->getResults() as $order) {
        if ((int) $order->id_cart === (int) $cart->id) {
            $orders[] = (int) $order->id;
        }
    }
    sort($orders);

    if (count($orders) < 1) {
        nhpSay(array('ok' => false, 'why' => 'validateOrder created no order'));
        exit(1);
    }

    $paymentId = 'pay_replay_' . $label . '_' . substr(hash('sha256', $reference . microtime(true)), 0, 10);
    $orderId = 'ps-replay-' . $label . '-' . (int) $cart->id;
    $currency = new Currency((int) $cart->id_currency);
    $iso = (string) $currency->iso_code;

    nhpExec('INSERT INTO ' . _DB_PREFIX_ . 'noholdpay_payment
        (id_shop, id_cart, order_id, payment_id, order_reference, quoted_amount, quoted_currency,
         quoted_id_currency, key_mode, checkout_url, status, mint_attempts, expires_at, date_add, date_upd)
        VALUES (' . $idShop . ', ' . (int) $cart->id . ", '" . pSQL($orderId) . "', '" . pSQL($paymentId) . "', '"
        . pSQL($reference) . "', '" . sprintf('%.6F', $quoted) . "', '" . pSQL($iso) . "', "
        . (int) $cart->id_currency . ", 'test', 'https://checkout.example.invalid/" . pSQL($paymentId)
        . "', 'awaiting_payment', 1, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW(), NOW())");
    $idPayment = (int) Db::getInstance(true)->Insert_ID();

    foreach ($orders as $idOrder) {
        nhpExec('INSERT IGNORE INTO ' . _DB_PREFIX_ . 'noholdpay_payment_order (id_nhp_payment, id_order)
            VALUES (' . $idPayment . ', ' . (int) $idOrder . ')');
    }

    // What the re-verification will read. It has to agree with the stored
    // snapshot, or the settle path refuses - which is correct behaviour but is
    // not what these scenarios are measuring.
    @file_put_contents(NHP_STAGE_PAYMENTS . '/' . $paymentId . '.json', json_encode(array(
        'id' => $paymentId,
        'status' => 'confirmed',
        'order_id' => $orderId,
        'fiat_amount' => sprintf('%.8F', $quoted),
        'fiat_currency' => $iso,
        'confirmation_type' => 'full',
    )));

    nhpAppendState('payments', $paymentId);
    nhpAppendState('references', $reference);

    $totals = array();
    foreach (nhpRows('SELECT id_order, total_paid, current_state FROM ' . _DB_PREFIX_ . 'orders
        WHERE id_order IN (' . nhpIdList($orders) . ') ORDER BY id_order ASC') as $row) {
        $totals[] = array(
            'id_order' => (int) $row['id_order'],
            'total_paid' => $row['total_paid'],
            'current_state' => (int) $row['current_state'],
        );
    }

    nhpSay(array(
        'ok' => true,
        'payment_id' => $paymentId,
        'id_nhp_payment' => $idPayment,
        'order_id' => $orderId,
        'id_cart' => (int) $cart->id,
        'reference' => $reference,
        'orders' => $orders,
        'per_order' => $totals,
        'quoted_amount' => sprintf('%.6F', $quoted),
        'quoted_currency' => $iso,
        'lock_name' => NoHoldPaySchema::lockName(NoHoldPaySchema::LOCK_SCOPE_PAY, $paymentId),
    ));
}

/**
 * A cart with no order, and a cookie that owns it.
 *
 * The cookie has to be written by a REQUEST rather than by a command, because
 * writing it is sending a Set-Cookie header. Served over HTTP this hands the
 * caller a session that a later redirect request arrives holding, which is the
 * only way to reach the redirect controller with a cart it accepts.
 *
 * @return void
 */
function nhpCart()
{
    $state = nhpState();
    if (!$state || !isset($state['id_shop'])) {
        nhpSay(array('ok' => false, 'why' => 'run prepare first'));
        exit(1);
    }

    $idShop = (int) $state['id_shop'];
    $ctx = nhpContext($idShop);

    $cart = nhpMakeCart(
        $ctx,
        (int) $state['id_customer'],
        (int) $state['id_address'],
        array((int) $state['product_a'], (int) $state['product_b'])
    );
    $ctx->cart = $cart;

    $written = false;
    if (PHP_SAPI !== 'cli' && isset($ctx->cookie) && is_object($ctx->cookie)) {
        // Core's own login path, so the cookie carries every field the front
        // controller checks rather than the subset this file happened to think
        // of. It re-reads the cart, so the id is forced afterwards.
        $ctx->updateCustomer(new Customer((int) $state['id_customer']));
        $ctx->cookie->id_cart = (int) $cart->id;
        $ctx->cookie->write();
        $written = true;
    }

    nhpAppendState('open_carts', (int) $cart->id);

    nhpSay(array(
        'ok' => true,
        'id_cart' => (int) $cart->id,
        'id_customer' => (int) $state['id_customer'],
        'cookie_written' => $written,
        'lock_name' => NoHoldPaySchema::lockName(NoHoldPaySchema::LOCK_SCOPE_CART, (int) $cart->id),
    ));
}

/**
 * The whole database picture for one payment.
 *
 * @param array $argv
 *
 * @return void
 */
function nhpInspect(array $argv)
{
    $paymentId = isset($argv[2]) ? (string) $argv[2] : '';
    if ($paymentId === '') {
        nhpSay(array('ok' => false, 'why' => 'give a payment id'));
        exit(1);
    }

    $rows = nhpRows('SELECT * FROM ' . _DB_PREFIX_ . "noholdpay_payment WHERE payment_id = '"
        . pSQL($paymentId) . "'");
    if (count($rows) !== 1) {
        nhpSay(array('ok' => false, 'why' => 'no such payment row', 'rows' => count($rows)));
        exit(1);
    }
    $row = $rows[0];
    $idPayment = (int) $row['id_nhp_payment'];

    $orderIds = array();
    foreach (nhpRows('SELECT id_order FROM ' . _DB_PREFIX_ . 'noholdpay_payment_order
        WHERE id_nhp_payment = ' . $idPayment . ' ORDER BY id_order ASC') as $link) {
        $orderIds[] = (int) $link['id_order'];
    }

    $orders = array();
    $payments = array();
    if (count($orderIds) > 0) {
        $orders = nhpRows('SELECT id_order, reference, total_paid, total_paid_real, current_state, valid,
                invoice_number
            FROM ' . _DB_PREFIX_ . 'orders WHERE id_order IN (' . nhpIdList($orderIds) . ') ORDER BY id_order ASC');

        $quoted = array();
        foreach ($orders as $order) {
            $quoted[] = "'" . pSQL($order['reference']) . "'";
        }
        if (count($quoted) > 0) {
            $payments = nhpRows('SELECT id_order_payment, order_reference, amount, payment_method, transaction_id
                FROM ' . _DB_PREFIX_ . 'order_payment WHERE order_reference IN (' . implode(',', $quoted) . ')
                ORDER BY id_order_payment ASC');
        }
    }

    $ledger = count($orderIds) === 0 ? array() : nhpRows('SELECT transaction_id, id_order, amount
        FROM ' . _DB_PREFIX_ . 'noholdpay_credit WHERE id_order IN (' . nhpIdList($orderIds) . ')
        ORDER BY id_order ASC');

    $deliveries = nhpRows('SELECT delivery_id, `event`, verdict, date_add FROM ' . _DB_PREFIX_ . "noholdpay_delivery
        WHERE payment_id = '" . pSQL($paymentId) . "' ORDER BY date_add ASC, delivery_id ASC");

    $notes = count($orderIds) === 0 ? array() : nhpRows('SELECT id_order, COUNT(*) AS n
        FROM ' . _DB_PREFIX_ . 'message WHERE id_order IN (' . nhpIdList($orderIds) . ') GROUP BY id_order');

    nhpSay(array(
        'ok' => true,
        'payment_id' => $paymentId,
        'payment_row' => array(
            'id_nhp_payment' => $idPayment,
            'status' => $row['status'],
            'applied_at' => $row['applied_at'],
            'expired_at' => $row['expired_at'],
            'last_failure' => $row['last_failure'],
            'mint_attempts' => (int) $row['mint_attempts'],
            'quoted_amount' => $row['quoted_amount'],
            'quoted_currency' => $row['quoted_currency'],
        ),
        'linked_orders' => $orderIds,
        'orders' => $orders,
        'order_payment_rows' => $payments,
        'order_payment_count' => count($payments),
        'credit_ledger_rows' => $ledger,
        'credit_ledger_count' => count($ledger),
        'delivery_rows' => $deliveries,
        'delivery_count' => count($deliveries),
        'notes_per_order' => $notes,
        'ps_os_payment' => (int) Configuration::getGlobalValue('PS_OS_PAYMENT'),
    ));
}

/**
 * What the shop actually holds right now.
 *
 * Read through a cleared cache, for the reason prepare states: a value read in
 * the request that wrote it is the value that was OFFERED, not the value that
 * was stored. Run before every scenario, because a scenario that fires against
 * a secret the shop no longer holds reports signature_mismatch and looks like a
 * finding.
 *
 * @return void
 */
function nhpConfig()
{
    Configuration::resetStaticCache();

    nhpSay(array(
        'ok' => true,
        'database' => _DB_NAME_,
        'api_base' => (string) Configuration::get(NoHoldPaySettings::KEY_API_BASE),
        'api_key_mode' => NoHoldPayApi::keyMode(Configuration::get(NoHoldPaySettings::KEY_API_KEY)),
        'webhook_secret' => (string) Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_SECRET),
        'webhook_tolerance' => (string) Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_TOLERANCE),
        'url_token' => (string) Configuration::getGlobalValue(NoHoldPaySettings::KEY_URL_TOKEN),
        'ps_os_payment' => (int) Configuration::getGlobalValue('PS_OS_PAYMENT'),
        'cache_enabled' => defined('_PS_CACHE_ENABLED_') ? (bool) _PS_CACHE_ENABLED_ : false,
        'cache_system' => defined('_PS_CACHING_SYSTEM_') ? (string) _PS_CACHING_SYSTEM_ : '',
    ));
}

/**
 * @param array $argv
 *
 * @return void
 */
function nhpLockName(array $argv)
{
    $paymentId = isset($argv[2]) ? (string) $argv[2] : '';

    nhpSay(array(
        'ok' => true,
        'database' => _DB_NAME_,
        'pay' => NoHoldPaySchema::lockName(NoHoldPaySchema::LOCK_SCOPE_PAY, $paymentId),
    ));
}

/**
 * Is the query cache live, and does an ordinary cached read go stale?
 *
 * Answer, measured rather than assumed: NO, for a read of a table. PrestaShop
 * evicts a cached query when something writes to a table its SQL names, so a
 * cached SELECT over a payment row is refreshed by the UPDATE that changed it.
 *
 * That is exactly why the dangerous case is the OTHER one, and why the lock
 * probe below exists rather than this one: an advisory-lock query names no
 * table at all, so nothing can ever evict it.
 *
 * @return void
 */
function nhpCacheDemo()
{
    $state = nhpState();
    $payments = isset($state['payments']) && is_array($state['payments']) ? $state['payments'] : array();
    if (count($payments) === 0) {
        nhpSay(array('ok' => false, 'why' => 'mint a payment first'));
        exit(1);
    }
    $paymentId = (string) $payments[count($payments) - 1];

    $sql = 'SELECT status FROM ' . _DB_PREFIX_ . "noholdpay_payment WHERE payment_id = '" . pSQL($paymentId) . "'";

    $enabled = defined('_PS_CACHE_ENABLED_') ? (bool) _PS_CACHE_ENABLED_ : false;
    $system = defined('_PS_CACHING_SYSTEM_') ? (string) _PS_CACHING_SYSTEM_ : '';

    $before = Db::getInstance(true)->getValue($sql, true);
    nhpExec('UPDATE ' . _DB_PREFIX_ . "noholdpay_payment SET status = 'cache_probe' WHERE payment_id = '"
        . pSQL($paymentId) . "'");
    $cached = Db::getInstance(true)->getValue($sql, true);
    $fresh = Db::getInstance(true)->getValue($sql, false);
    nhpExec('UPDATE ' . _DB_PREFIX_ . "noholdpay_payment SET status = '" . pSQL((string) $before)
        . "' WHERE payment_id = '" . pSQL($paymentId) . "'");

    nhpSay(array(
        'ok' => true,
        'cache_enabled' => $enabled,
        'cache_system' => $system,
        'payment_id' => $paymentId,
        'value_before_update' => $before,
        'read_with_cache_after_update' => $cached,
        'read_without_cache_after_update' => $fresh,
        'table_read_evicted_by_the_write' => $enabled && $cached !== $before,
    ));
}

/**
 * The cached advisory lock, which is the hazard the module's lock helper names.
 *
 * A cached query is evicted when something writes to a table its SQL mentions.
 * An advisory-lock query mentions NO table, so the entry is written once and
 * nothing in PrestaShop can ever remove it. Two deliveries then read the same
 * cached grant, both believe they hold the lock, and both walk the credit path
 * at the same time.
 *
 * Run over HTTP, because the shared memory this cache lives in is shared
 * between the web server's workers and not between command-line processes -
 * and it is precisely the cross-request sharing that makes the hazard real.
 *
 *   warm   take the lock through a CACHED read, then release it
 *   probe  ask again, both ways, while a FOREIGN session holds it
 *
 * @param array $argv
 *
 * @return void
 */
function nhpLockCache(array $argv)
{
    $step = isset($argv[2]) && $argv[2] !== '' ? (string) $argv[2] : 'probe';
    $name = 'nhp.' . _DB_NAME_ . '.cachedemo';
    $sql = "SELECT GET_LOCK('" . $name . "', 1)";

    if ($step === 'warm') {
        $granted = Db::getInstance(true)->getValue($sql, true);
        // Released through a read the cache is not allowed to serve, so the
        // release really reaches the server while the GRANT stays cached.
        Db::getInstance(true)->getValue("SELECT RELEASE_LOCK('" . $name . "')", false);

        nhpSay(array(
            'ok' => true,
            'step' => 'warm',
            'lock' => $name,
            'granted_and_cached' => (int) $granted,
        ));

        return;
    }

    $cached = Db::getInstance(true)->getValue($sql, true);
    $fresh = Db::getInstance(true)->getValue($sql, false);
    if ((int) $fresh === 1) {
        Db::getInstance(true)->getValue("SELECT RELEASE_LOCK('" . $name . "')", false);
    }

    nhpSay(array(
        'ok' => true,
        'step' => 'probe',
        'lock' => $name,
        'read_with_cache' => $cached === null ? null : (int) $cached,
        'read_without_cache' => $fresh === null ? null : (int) $fresh,
        'cache_would_have_granted_a_held_lock' => (int) $cached === 1 && (int) $fresh !== 1,
    ));
}

/**
 * Remove everything this file created and restore what it changed.
 *
 * @return void
 */
function nhpCleanup()
{
    $state = nhpState();
    if (!$state) {
        nhpSay(array('ok' => true, 'why' => 'nothing to clean'));
        exit(0);
    }

    $idShop = isset($state['id_shop']) ? (int) $state['id_shop'] : 1;
    $references = isset($state['references']) && is_array($state['references']) ? $state['references'] : array();
    $payments = isset($state['payments']) && is_array($state['payments']) ? $state['payments'] : array();

    $cartIds = array();
    foreach (array('carts', 'open_carts') as $key) {
        if (isset($state[$key]) && is_array($state[$key])) {
            foreach ($state[$key] as $idCart) {
                $cartIds[] = (int) $idCart;
            }
        }
    }

    // Collected from the CARTS as well as from the references, and the carts
    // are the load-bearing half. Only the mint path records a reference, so an
    // order created by the REDIRECT path - which is the whole point of the
    // redirect race - is invisible to a reference-only sweep, and its link rows
    // survive as orphans pointing at orders nothing owns any more. Measured:
    // the first run of this file left four of them behind.
    $orderIds = array();
    $seen = array();
    foreach ($references as $reference) {
        foreach (nhpRows('SELECT id_order FROM ' . _DB_PREFIX_ . "orders WHERE reference = '"
            . pSQL((string) $reference) . "'") as $row) {
            $seen[(int) $row['id_order']] = true;
        }
    }
    if (count($cartIds) > 0) {
        foreach (nhpRows('SELECT id_order FROM ' . _DB_PREFIX_ . 'orders WHERE id_cart IN ('
            . nhpIdList($cartIds) . ')') as $row) {
            $seen[(int) $row['id_order']] = true;
        }
    }
    foreach ($seen as $idOrder => $unused) {
        $orderIds[] = (int) $idOrder;
    }

    if (count($orderIds) > 0) {
        $list = nhpIdList($orderIds);
        foreach (array('order_detail', 'order_history', 'order_carrier', 'order_invoice', 'order_cart_rule',
            'message', 'noholdpay_payment_order', 'noholdpay_credit') as $table) {
            $column = $table === 'noholdpay_payment_order' || $table === 'noholdpay_credit' ? 'id_order' : 'id_order';
            nhpExec('DELETE FROM ' . _DB_PREFIX_ . $table . ' WHERE ' . $column . ' IN (' . $list . ')');
        }
        // Payment rows are keyed on the ORDER REFERENCE and not on the order id,
        // so they are swept by reference - including the references of the
        // orders the redirect path created, which are read back here rather
        // than taken from the recorded list.
        $sweepReferences = array();
        foreach ($references as $reference) {
            $sweepReferences[(string) $reference] = true;
        }
        foreach (nhpRows('SELECT DISTINCT reference FROM ' . _DB_PREFIX_ . 'orders
            WHERE id_order IN (' . $list . ')') as $row) {
            $sweepReferences[(string) $row['reference']] = true;
        }
        foreach ($sweepReferences as $reference => $unusedFlag) {
            nhpExec('DELETE FROM ' . _DB_PREFIX_ . "order_payment WHERE order_reference = '"
                . pSQL((string) $reference) . "'");
        }

        nhpExec('DELETE FROM ' . _DB_PREFIX_ . 'orders WHERE id_order IN (' . $list . ')');
    }

    foreach ($payments as $paymentId) {
        nhpExec('DELETE FROM ' . _DB_PREFIX_ . "noholdpay_delivery WHERE payment_id = '"
            . pSQL((string) $paymentId) . "'");
        nhpExec('DELETE FROM ' . _DB_PREFIX_ . "noholdpay_payment WHERE payment_id = '"
            . pSQL((string) $paymentId) . "'");
    }

    if (count($cartIds) > 0) {
        $list = nhpIdList($cartIds);
        nhpExec('DELETE FROM ' . _DB_PREFIX_ . 'noholdpay_payment WHERE id_cart IN (' . $list . ')');
        nhpExec('DELETE FROM ' . _DB_PREFIX_ . 'cart_product WHERE id_cart IN (' . $list . ')');
        nhpExec('DELETE FROM ' . _DB_PREFIX_ . 'cart WHERE id_cart IN (' . $list . ')');
    }

    if (isset($state['product_a']) && isset($state['product_b'])) {
        nhpExec('DELETE FROM ' . _DB_PREFIX_ . 'product_carrier
            WHERE id_product IN (' . (int) $state['product_a'] . ',' . (int) $state['product_b'] . ')
            AND id_shop = ' . $idShop);
    }

    // validateOrder decrements stock and deleting the order rows does not put it
    // back, so what was consumed is restored rather than left as a quiet drift.
    foreach (array('product_a', 'product_b') as $key) {
        if (!isset($state[$key]) || !isset($state['stock_before'][$key])) {
            continue;
        }
        StockAvailable::setQuantity((int) $state[$key], 0, (int) $state['stock_before'][$key], $idShop, false);
    }

    if (isset($state['original_mail_method'])) {
        Configuration::updateValue('PS_MAIL_METHOD', (int) $state['original_mail_method']);
    }

    @unlink(NHP_STAGE_STATE);

    nhpSay(array(
        'ok' => true,
        'orders_removed' => $orderIds,
        'carts_removed' => $cartIds,
        'payments_removed' => $payments,
    ));
}

// ---------------------------------------------------------------------------
// Dispatch
// ---------------------------------------------------------------------------

$nhpArgv = isset($argv) && is_array($argv) ? $argv : array('stage.php');
if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    $nhpArgv = array(
        'stage.php',
        isset($_GET['mode']) ? (string) $_GET['mode'] : 'cart',
        isset($_GET['arg']) ? (string) $_GET['arg'] : '',
    );
}

$nhpMode = isset($nhpArgv[1]) && $nhpArgv[1] !== '' ? (string) $nhpArgv[1] : 'inspect';

try {
    if ($nhpMode === 'prepare') {
        nhpPrepare($nhpArgv);
    } elseif ($nhpMode === 'mint') {
        nhpMint($nhpArgv);
    } elseif ($nhpMode === 'cart') {
        nhpCart();
    } elseif ($nhpMode === 'inspect') {
        nhpInspect($nhpArgv);
    } elseif ($nhpMode === 'config') {
        nhpConfig();
    } elseif ($nhpMode === 'lockname') {
        nhpLockName($nhpArgv);
    } elseif ($nhpMode === 'cachedemo') {
        nhpCacheDemo();
    } elseif ($nhpMode === 'lockcache') {
        nhpLockCache($nhpArgv);
    } elseif ($nhpMode === 'cleanup') {
        nhpCleanup();
    } else {
        nhpSay(array('ok' => false, 'why' => 'unknown mode ' . $nhpMode));
        exit(2);
    }
} catch (\Throwable $e) {
    nhpSay(array(
        'ok' => false,
        'why' => get_class($e) . ': ' . $e->getMessage(),
        'where' => basename($e->getFile()) . ':' . $e->getLine(),
    ));
    exit(1);
}
