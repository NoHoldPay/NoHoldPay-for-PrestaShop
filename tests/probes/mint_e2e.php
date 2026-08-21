<?php
/**
 * Throwaway end-to-end exercise of the redirect controller against a stub API.
 *
 * Layer 1 proves every judgement the mint path makes. This proves the ORDER of
 * operations on a live shop, which is the half a pure suite cannot reach: that
 * the cart lock is taken and released, that the intent row lands before the
 * create call, that the order is created after it, that every order the cart
 * produced is bound to the payment, and that the buyer is sent to the address
 * the API returned rather than one this module built.
 *
 * The platform is stood in for by a local HTTP stub, so no key and no network
 * are needed. The module refuses to send a live key over plain http to a public
 * host and permits it to a loopback one, which is what makes the stub reachable
 * at all.
 *
 * Usage, inside a cell:
 *   php tests/probes/mint_e2e.php run
 *   php tests/probes/mint_e2e.php clean
 *
 * Not part of the shipped module and not run by the suite.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

require_once '/var/www/html/config/config.inc.php';

// Core prices a cart and formats an order total through the service container,
// which reads the global kernel. A web request has one and a script standing in
// for the dispatcher does not. PrestaShop 9 splits the kernel per application
// and PrestaShop 8 carries a single one.
if (!isset($GLOBALS['kernel']) || $GLOBALS['kernel'] === null) {
    $nhpKernelClass = class_exists('FrontKernel') ? 'FrontKernel' : 'AppKernel';
    $nhpKernel = new $nhpKernelClass('dev', true);
    $nhpKernel->boot();
    $GLOBALS['kernel'] = $nhpKernel;
}

$mode = isset($argv[1]) ? (string) $argv[1] : "run";
$stateFile = '/tmp/nhp_mint_e2e.json';

/**
 * @param string $sql
 *
 * @return array
 */
function nhpQuery($sql)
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
 * @param array $values
 *
 * @return string
 */
function nhpIds(array $values)
{
    $out = array();
    foreach ($values as $value) {
        $out[] = (int) $value;
    }

    return $out === array() ? '0' : implode(',', $out);
}

/**
 * @param int $idShop
 *
 * @return Context
 */
function nhpBootContext($idShop)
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

if ($mode === 'clean') {
    $state = file_exists($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : array();
    if (!is_array($state)) {
        $state = array();
    }

    $orders = isset($state['orders']) && is_array($state['orders']) ? $state['orders'] : array();
    $idCart = isset($state['id_cart']) ? (int) $state['id_cart'] : 0;

    if ($orders !== array()) {
        $list = nhpIds($orders);
        foreach (array('order_detail', 'order_history', 'order_carrier', 'order_invoice', 'order_payment') as $table) {
            if ($table === 'order_payment') {
                continue;
            }
            nhpExec('DELETE FROM `' . _DB_PREFIX_ . $table . '` WHERE `id_order` IN (' . $list . ')');
        }
        nhpExec('DELETE FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_order` IN (' . $list . ')');
        nhpExec('DELETE FROM `' . _DB_PREFIX_ . 'noholdpay_payment_order` WHERE `id_order` IN (' . $list . ')');
    }
    if ($idCart > 0) {
        nhpExec('DELETE FROM `' . _DB_PREFIX_ . 'cart_product` WHERE `id_cart` = ' . $idCart);
        nhpExec('DELETE FROM `' . _DB_PREFIX_ . 'cart` WHERE `id_cart` = ' . $idCart);
        nhpExec('DELETE FROM `' . _DB_PREFIX_ . 'noholdpay_payment` WHERE `id_cart` = ' . $idCart);
    }

    foreach (array('NOHOLDPAY_API_KEY', 'NOHOLDPAY_WEBHOOK_SECRET', 'NOHOLDPAY_API_BASE') as $key) {
        Configuration::deleteByName($key);
    }
    Configuration::updateValue('NOHOLDPAY_API_BASE', '');

    @unlink($stateFile);

    $left = nhpQuery('SELECT COUNT(*) AS n FROM `' . _DB_PREFIX_ . 'noholdpay_payment`');
    echo 'cleaned. noholdpay_payment rows left: ' . (isset($left[0]['n']) ? $left[0]['n'] : '?') . "\n";
    echo 'orders now: ' . count(nhpQuery('SELECT id_order FROM `' . _DB_PREFIX_ . 'orders`')) . "\n";

    return;
}

// ---------------------------------------------------------------------------
// run
// ---------------------------------------------------------------------------

$idShop = (int) Configuration::get('PS_SHOP_DEFAULT') > 0 ? (int) Configuration::get('PS_SHOP_DEFAULT') : 1;
$ctx = nhpBootContext($idShop);

Configuration::updateValue('NOHOLDPAY_API_KEY', 'pk_test_' . str_repeat('a', 64));
Configuration::updateValue('NOHOLDPAY_WEBHOOK_SECRET', 'whsec_' . str_repeat('b', 48));
Configuration::updateValue('NOHOLDPAY_API_BASE', 'http://127.0.0.1:9099');

$customerRow = nhpQuery('SELECT id_customer FROM `' . _DB_PREFIX_ . 'customer` WHERE `deleted` = 0 AND `active` = 1 ORDER BY id_customer ASC');
$idCustomer = isset($customerRow[0]['id_customer']) ? (int) $customerRow[0]['id_customer'] : 0;
$addressRow = nhpQuery('SELECT id_address FROM `' . _DB_PREFIX_ . 'address` WHERE `id_customer` = ' . $idCustomer . ' AND `deleted` = 0 ORDER BY id_address ASC');
$idAddress = isset($addressRow[0]['id_address']) ? (int) $addressRow[0]['id_address'] : 0;
$productRow = nhpQuery('SELECT id_product FROM `' . _DB_PREFIX_ . 'product` WHERE `active` = 1 ORDER BY id_product ASC');
$idProduct = isset($productRow[0]['id_product']) ? (int) $productRow[0]['id_product'] : 0;

if ($idCustomer < 1 || $idAddress < 1 || $idProduct < 1) {
    echo "no usable demo customer, address or product\n";

    return;
}

$customer = new Customer($idCustomer);
$state = file_exists($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : array();
if (!is_array($state)) {
    $state = array();
}

if ($mode === 'run') {
    $cart = new Cart();
    $cart->id_shop = (int) $ctx->shop->id;
    $cart->id_shop_group = (int) $ctx->shop->id_shop_group;
    $cart->id_customer = $idCustomer;
    $cart->id_address_delivery = $idAddress;
    $cart->id_address_invoice = $idAddress;
    $cart->id_lang = (int) $ctx->language->id;
    $cart->id_currency = (int) $ctx->currency->id;
    $cart->id_carrier = 0;
    $cart->recyclable = 0;
    $cart->gift = 0;
    $cart->secure_key = $customer->secure_key;
    $cart->add();

    $ctx->cart = $cart;
    $ctx->customer = $customer;
    $cart->updateQty(1, $idProduct, null, false, 'up', $idAddress);
    $cart = new Cart((int) $cart->id);

    file_put_contents($stateFile, json_encode(array('id_cart' => (int) $cart->id, 'orders' => array())));
} else {
    // 'again' re-runs the same cart, which must reuse. 'repair' drops the link
    // rows first, which must rebind them from the stored reference and still
    // create no second payment.
    $cart = new Cart(isset($state['id_cart']) ? (int) $state['id_cart'] : 0);
    if (!Validate::isLoadedObject($cart)) {
        echo "no cart from a previous run\n";

        return;
    }
    if ($mode === 'repair') {
        nhpExec('DELETE FROM `' . _DB_PREFIX_ . 'noholdpay_payment_order`'
            . ' WHERE `id_nhp_payment` IN (SELECT id_nhp_payment FROM `' . _DB_PREFIX_ . 'noholdpay_payment`'
            . ' WHERE id_cart = ' . (int) $cart->id . ')');
        echo "link rows dropped\n";
    }
}

$ctx->customer = $customer;
$ctx->cart = $cart;

$module = Module::getInstanceByName('noholdpay');
// The dispatcher includes a module front controller by path. Nothing autoloads
// it, so a script standing in for the dispatcher has to do the same, and the
// base constructor resolves its own module from the request.
require_once _PS_MODULE_DIR_ . 'noholdpay/controllers/front/redirect.php';
$_GET['fc'] = 'module';
$_GET['module'] = 'noholdpay';
$_GET['controller'] = 'redirect';
$controller = new NoHoldPayRedirectModuleFrontController();
$controller->module = $module;

// $context is protected on the base controller, and the dispatcher fills it
// during init(), which also opens an output buffer and renders a page. This
// stands in for that one assignment.
$contextProperty = new ReflectionProperty('Controller', 'context');
$contextProperty->setAccessible(true);
$contextProperty->setValue($controller, $ctx);

$method = new ReflectionMethod('NoHoldPayRedirectModuleFrontController', 'start');
$method->setAccessible(true);

$before = microtime(true);
$url = $method->invoke($controller);
$elapsed = round((microtime(true) - $before) * 1000);

$refusal = new ReflectionProperty('NoHoldPayRedirectModuleFrontController', 'buyerMessage');
$refusal->setAccessible(true);

echo "ps=" . _PS_VERSION_ . " php=" . PHP_VERSION . "\n";
echo 'id_cart=' . (int) $cart->id . ' total=' . $cart->getOrderTotal(true, Cart::BOTH) . "\n";
echo 'redirect_url=' . var_export($url, true) . "\n";
echo 'buyer_message=' . var_export($refusal->getValue($controller), true) . "\n";
echo 'elapsed_ms=' . $elapsed . "\n";

foreach (nhpQuery('SELECT * FROM `' . _DB_PREFIX_ . 'noholdpay_payment` WHERE `id_cart` = ' . (int) $cart->id) as $row) {
    echo 'payment_row: order_id=' . $row['order_id']
        . ' payment_id=' . var_export($row['payment_id'], true)
        . ' quoted=' . $row['quoted_amount'] . ' ' . $row['quoted_currency']
        . ' mode=' . $row['key_mode']
        . ' attempts=' . $row['mint_attempts']
        . ' expires_at=' . var_export($row['expires_at'], true)
        . ' status=' . var_export($row['status'], true)
        . ' reference=' . var_export($row['order_reference'], true)
        . ' checkout_url=' . var_export($row['checkout_url'], true) . "\n";

    foreach (nhpQuery('SELECT id_order FROM `' . _DB_PREFIX_ . 'noholdpay_payment_order` WHERE `id_nhp_payment` = ' . (int) $row['id_nhp_payment']) as $link) {
        echo '  linked id_order=' . $link['id_order'] . "\n";
    }
}

$orders = nhpQuery('SELECT id_order, reference, current_state, total_paid, total_paid_real, payment, module, secure_key FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_cart` = ' . (int) $cart->id);
$ids = array();
foreach ($orders as $order) {
    $ids[] = (int) $order['id_order'];
    echo 'order: id=' . $order['id_order'] . ' ref=' . $order['reference']
        . ' state=' . $order['current_state']
        . ' total_paid=' . $order['total_paid']
        . ' total_paid_real=' . $order['total_paid_real']
        . ' payment=' . $order['payment']
        . ' module=' . $order['module'] . "\n";
}

echo 'order_payment rows=' . count(nhpQuery('SELECT id_order_payment FROM `' . _DB_PREFIX_ . 'order_payment` WHERE `order_reference` IN (SELECT reference FROM `' . _DB_PREFIX_ . 'orders` WHERE id_cart = ' . (int) $cart->id . ')')) . "\n";

$locks = nhpQuery("SELECT IS_USED_LOCK('nhp." . _DB_NAME_ . ".cart." . (int) $cart->id . "') AS holder");
echo 'lock_holder=' . var_export(isset($locks[0]['holder']) ? $locks[0]['holder'] : null, true) . "\n";

file_put_contents($stateFile, json_encode(array('id_cart' => (int) $cart->id, 'orders' => $ids)));

if (file_exists('/tmp/nhp_stub_last.json')) {
    echo "stub_received=" . trim((string) file_get_contents('/tmp/nhp_stub_last.json')) . "\n";
}
