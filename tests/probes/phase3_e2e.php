<?php
/**
 * Phase 3 end-to-end harness: drive the real payment path against a real shop.
 *
 * There is no pk_test_ key in this environment, so no real testnet payment can
 * be completed and none is claimed. What IS driven for real: a real cart on a
 * real shop, the real payment-option render through PaymentOptionsFinder, the
 * real redirect controller including its cart lock and validateOrder, the real
 * webhook controller reached over HTTP with signatures this harness computes
 * with the configured secret, and the real settle sequence against Order and
 * OrderHistory. Only the far end of the API client is stood in for, by
 * phase3_stub.php, which the module reaches over its own cURL layer.
 *
 * Modes, in the order they are meant to run:
 *   setup            configure credentials and point the client at the stub
 *   cart single      one product, one package, one order
 *   cart multi       two products on disjoint carriers, two orders, one reference
 *   options          present the payment options for the current cart
 *   options nokey    the same with no API key, to prove the availability gate
 *   stub_create      write the canned create answer the next mint will receive
 *   redirect <n>     hit the redirect controller n times on the current cart
 *   stub_payment     write the canned payment detail the settle path re-verifies
 *   dump             every row that matters, as JSON
 *   fabricate        the negative control for changeIdOrderState(..., false)
 *   clean            remove what this harness created and restore settings
 *
 * Usage inside a cell:  php /tmp/phase3_e2e.php <mode> [args]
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

// The module file requires its own lib/. Nothing autoloads a module class from
// a script standing in for the dispatcher, so load it here.
require_once _PS_MODULE_DIR_ . 'noholdpay/noholdpay.php';

define('NHP_STATE', '/tmp/nhp_phase3.json');
define('NHP_STUB_BASE', 'http://127.0.0.1:9099');

$mode = isset($argv[1]) ? (string) $argv[1] : 'dump';
$arg1 = isset($argv[2]) ? (string) $argv[2] : '';
$arg2 = isset($argv[3]) ? (string) $argv[3] : '';

/**
 * @param string $sql
 *
 * @return array
 */
function q($sql)
{
    $rows = Db::getInstance(true)->executeS($sql, true, false);

    return is_array($rows) ? $rows : array();
}

/**
 * @param string $sql
 *
 * @return void
 */
function x($sql)
{
    Db::getInstance(true)->execute($sql);
}

/**
 * @param array $value
 *
 * @return void
 */
function say(array $value)
{
    echo json_encode($value, JSON_UNESCAPED_SLASHES), "\n";
}

/**
 * @return array
 */
function state()
{
    if (!file_exists(NHP_STATE)) {
        return array();
    }
    $out = json_decode((string) file_get_contents(NHP_STATE), true);

    return is_array($out) ? $out : array();
}

/**
 * @param array $patch
 *
 * @return array
 */
function saveState(array $patch)
{
    $merged = array_merge(state(), $patch);
    file_put_contents(NHP_STATE, json_encode($merged));

    return $merged;
}

/**
 * @param int $idShop
 *
 * @return Context
 */
function bootContext($idShop)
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
function makeCart($ctx, $idCustomer, $idAddress, array $productIds)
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

    return new Cart((int) $cart->id);
}

/**
 * @return array id_customer, id_address
 */
function buyer()
{
    $rows = q('SELECT c.id_customer, a.id_address
        FROM ' . _DB_PREFIX_ . 'customer c
        INNER JOIN ' . _DB_PREFIX_ . 'address a ON a.id_customer = c.id_customer AND a.deleted = 0
        INNER JOIN ' . _DB_PREFIX_ . 'country co ON co.id_country = a.id_country AND co.active = 1
        WHERE c.active = 1 AND c.deleted = 0
        ORDER BY c.id_customer ASC, a.id_address ASC
        LIMIT 1');

    if (!$rows) {
        say(array('ok' => false, 'why' => 'no active customer with a deliverable address'));
        exit(1);
    }

    return array((int) $rows[0]['id_customer'], (int) $rows[0]['id_address']);
}

/**
 * @return array
 */
function simpleProducts()
{
    $idShop = (int) Context::getContext()->shop->id;
    $idLang = (int) Configuration::get('PS_LANG_DEFAULT');

    return q('SELECT p.id_product, pl.name
        FROM ' . _DB_PREFIX_ . 'product p
        INNER JOIN ' . _DB_PREFIX_ . 'product_shop ps ON ps.id_product = p.id_product AND ps.id_shop = ' . $idShop . '
        INNER JOIN ' . _DB_PREFIX_ . 'product_lang pl ON pl.id_product = p.id_product AND pl.id_shop = ' . $idShop . '
            AND pl.id_lang = ' . $idLang . '
        INNER JOIN ' . _DB_PREFIX_ . 'stock_available sa ON sa.id_product = p.id_product
            AND sa.id_product_attribute = 0 AND sa.quantity > 5
        WHERE ps.active = 1 AND p.is_virtual = 0 AND p.cache_default_attribute = 0
        ORDER BY p.id_product ASC
        LIMIT 4');
}

/**
 * The cart the current mode works on.
 *
 * @param string $which
 *
 * @return Cart
 */
function currentCart($which)
{
    $state = state();
    $key = $which === 'multi' ? 'cart_multi' : 'cart_single';
    if ($which === '') {
        $key = isset($state['cart_current']) ? (string) $state['cart_current'] : 'cart_single';
    }
    $idCart = isset($state[$key]) ? (int) $state[$key] : 0;

    $cart = new Cart($idCart);
    if (!Validate::isLoadedObject($cart)) {
        say(array('ok' => false, 'why' => 'no cart under ' . $key . ', build one first'));
        exit(1);
    }

    return $cart;
}

// ---------------------------------------------------------------------------
// setup
// ---------------------------------------------------------------------------
if ($mode === 'setup') {
    $idShop = (int) Configuration::get('PS_SHOP_DEFAULT') > 0 ? (int) Configuration::get('PS_SHOP_DEFAULT') : 1;
    bootContext($idShop);

    $apiKey = 'pk_test_' . str_repeat('a', 56);
    $secret = 'whsec_' . str_repeat('b', 48);

    $origMail = (int) Configuration::get('PS_MAIL_METHOD');
    // A container has no mail transport, and Mail::send falls through to
    // Tools::dieOrLog, which dies outright while debug mode is on. That would
    // end the request for a reason unrelated to what is being measured. 3 is
    // never send. Restored by clean.
    Configuration::updateValue('PS_MAIL_METHOD', 3);

    Configuration::updateValue(NoHoldPaySettings::KEY_API_KEY, $apiKey);
    Configuration::updateValue(NoHoldPaySettings::KEY_WEBHOOK_SECRET, $secret);
    Configuration::updateValue(NoHoldPaySettings::KEY_API_BASE, NHP_STUB_BASE);
    Configuration::updateValue(NoHoldPaySettings::KEY_MINIMUM_TOTAL, 0);

    saveState(array(
        'id_shop' => $idShop,
        'api_key' => $apiKey,
        'secret' => $secret,
        'orig_mail_method' => $origMail,
    ));

    say(array(
        'ok' => true,
        'ps_version' => _PS_VERSION_,
        'php' => PHP_VERSION,
        'id_shop' => $idShop,
        'api_base' => NHP_STUB_BASE,
        'secret' => $secret,
        'url_token' => (string) Configuration::getGlobalValue(NoHoldPaySettings::KEY_URL_TOKEN),
        'install_token' => (string) Configuration::getGlobalValue(NoHoldPaySettings::KEY_INSTALL_TOKEN),
        'awaiting_state' => (int) Configuration::getGlobalValue('NOHOLDPAY_OS_AWAITING'),
        'ps_os_payment' => (int) Configuration::get('PS_OS_PAYMENT'),
        'ps_os_error' => (int) Configuration::get('PS_OS_ERROR'),
        'ps_mail_method' => array('was' => $origMail, 'now' => 3),
    ));
    exit(0);
}

// ---------------------------------------------------------------------------
// http_setup - a buyer a browser can sign in as, and the cart token core wants
// ---------------------------------------------------------------------------
if ($mode === 'http_setup') {
    $state = state();
    bootContext(isset($state['id_shop']) ? (int) $state['id_shop'] : 1);

    list($idCustomer, $idAddress) = buyer();
    $plain = 'NhpProbe!2026';

    $customer = new Customer($idCustomer);
    $hashing = new PrestaShop\PrestaShop\Core\Crypto\Hashing();
    $customer->passwd = $hashing->hash($plain, _COOKIE_KEY_);
    $customer->update();

    $customer = new Customer($idCustomer);
    Context::getContext()->customer = $customer;

    $products = simpleProducts();

    saveState(array('http_customer' => $idCustomer, 'http_password' => $plain));

    say(array(
        'ok' => true,
        'id_customer' => $idCustomer,
        'email' => $customer->email,
        'password' => $plain,
        'id_address' => $idAddress,
        'cart_token' => Tools::getToken(false),
        'products' => $products,
    ));
    exit(0);
}

// ---------------------------------------------------------------------------
// cart
// ---------------------------------------------------------------------------
if ($mode === 'cart') {
    $state = state();
    $idShop = isset($state['id_shop']) ? (int) $state['id_shop'] : 1;
    $ctx = bootContext($idShop);

    list($idCustomer, $idAddress) = buyer();
    $products = simpleProducts();
    if (count($products) < 2) {
        say(array('ok' => false, 'why' => 'fewer than two simple in-stock products'));
        exit(1);
    }

    $wanted = $arg1 === 'multi'
        ? array((int) $products[0]['id_product'], (int) $products[1]['id_product'])
        : array((int) $products[0]['id_product']);

    $cart = makeCart($ctx, $idCustomer, $idAddress, $wanted);

    $packages = $cart->getPackageList(true);
    $packageCount = 0;
    foreach ($packages as $byAddress) {
        $packageCount += count($byAddress);
    }

    $precision = (int) $ctx->getComputingPrecision();
    $total = Tools::ps_round((float) $cart->getOrderTotal(true, Cart::BOTH), $precision);

    $all = isset($state['all_carts']) && is_array($state['all_carts']) ? $state['all_carts'] : array();
    $all[] = (int) $cart->id;

    saveState(array(
        ($arg1 === 'multi' ? 'cart_multi' : 'cart_single') => (int) $cart->id,
        'cart_current' => $arg1 === 'multi' ? 'cart_multi' : 'cart_single',
        'id_customer' => $idCustomer,
        'id_address' => $idAddress,
        'all_carts' => $all,
    ));

    say(array(
        'ok' => true,
        'which' => $arg1 === 'multi' ? 'multi' : 'single',
        'id_cart' => (int) $cart->id,
        'products' => $wanted,
        'packages' => $packageCount,
        'precision' => $precision,
        'total' => sprintf('%.6F', $total),
    ));
    exit(0);
}

// ---------------------------------------------------------------------------
// options - the real render path
// ---------------------------------------------------------------------------
if ($mode === 'options') {
    $state = state();
    $ctx = bootContext(isset($state['id_shop']) ? (int) $state['id_shop'] : 1);

    $cart = currentCart($arg2);
    $ctx->cart = $cart;
    $ctx->customer = new Customer((int) $cart->id_customer);

    $restore = null;
    if ($arg1 === 'nokey') {
        $restore = (string) Configuration::get(NoHoldPaySettings::KEY_API_KEY);
        Configuration::updateValue(NoHoldPaySettings::KEY_API_KEY, '');
        Configuration::resetStaticCache();
    }

    $finder = new PaymentOptionsFinder();
    $presented = $finder->present(0 == (float) $cart->getOrderTotal(true, Cart::BOTH));

    $out = array();
    foreach ($presented as $moduleName => $options) {
        foreach ($options as $option) {
            $out[] = array(
                'module' => $moduleName,
                'id' => isset($option['id']) ? $option['id'] : '',
                'call_to_action_text' => isset($option['call_to_action_text']) ? $option['call_to_action_text'] : '',
                'action' => isset($option['action']) ? $option['action'] : '',
                'logo' => isset($option['logo']) ? $option['logo'] : '',
                'additional_information' => isset($option['additional_information'])
                    ? substr((string) $option['additional_information'], 0, 60)
                    : '',
            );
        }
    }

    if ($restore !== null) {
        Configuration::updateValue(NoHoldPaySettings::KEY_API_KEY, $restore);
        Configuration::resetStaticCache();
    }

    $ours = array();
    foreach ($out as $row) {
        if (strpos((string) $row['module'], 'noholdpay') !== false) {
            $ours[] = $row;
        }
    }

    say(array(
        'ok' => true,
        'arm' => $arg1 === 'nokey' ? 'no_api_key' : 'configured',
        'id_cart' => (int) $cart->id,
        'modules_offering' => array_keys($presented),
        'ours' => $ours,
        'all' => $out,
    ));
    exit(0);
}

// ---------------------------------------------------------------------------
// stub_create - what the platform will answer the next mint
// ---------------------------------------------------------------------------
if ($mode === 'stub_create') {
    $paymentId = $arg1 !== '' ? $arg1 : ('pay_probe_' . bin2hex(random_bytes(4)));

    file_put_contents('/tmp/nhp_stub_create.json', json_encode(array('data' => array(
        'id' => $paymentId,
        'checkout_url' => 'https://checkout.example.invalid/c/' . $paymentId,
        'expires_at' => gmdate('c', time() + 3600),
        'status' => 'awaiting_payment',
    ))));

    saveState(array('payment_id' => $paymentId));
    say(array('ok' => true, 'payment_id' => $paymentId));
    exit(0);
}

// ---------------------------------------------------------------------------
// redirect - the real controller, n times
// ---------------------------------------------------------------------------
if ($mode === 'redirect') {
    $state = state();
    $ctx = bootContext(isset($state['id_shop']) ? (int) $state['id_shop'] : 1);

    $cart = currentCart($arg2);
    $ctx->cart = $cart;
    $ctx->customer = new Customer((int) $cart->id_customer);

    $module = Module::getInstanceByName('noholdpay');
    require_once _PS_MODULE_DIR_ . 'noholdpay/controllers/front/redirect.php';
    $_GET['fc'] = 'module';
    $_GET['module'] = 'noholdpay';
    $_GET['controller'] = 'redirect';

    $controller = new NoHoldPayRedirectModuleFrontController();
    $controller->module = $module;

    $contextProperty = new ReflectionProperty('Controller', 'context');
    $contextProperty->setAccessible(true);
    $contextProperty->setValue($controller, $ctx);

    $start = new ReflectionMethod('NoHoldPayRedirectModuleFrontController', 'start');
    $start->setAccessible(true);
    $message = new ReflectionProperty('NoHoldPayRedirectModuleFrontController', 'buyerMessage');
    $message->setAccessible(true);

    $url = $start->invoke($controller);

    $rows = q('SELECT id_nhp_payment, order_id, payment_id, checkout_url, mint_attempts, status, expires_at,
            order_reference
        FROM ' . _DB_PREFIX_ . 'noholdpay_payment WHERE id_cart = ' . (int) $cart->id . ' ORDER BY id_nhp_payment ASC');
    $links = q('SELECT id_nhp_payment, id_order FROM ' . _DB_PREFIX_ . 'noholdpay_payment_order
        WHERE id_nhp_payment IN (SELECT id_nhp_payment FROM ' . _DB_PREFIX_ . 'noholdpay_payment
            WHERE id_cart = ' . (int) $cart->id . ') ORDER BY id_order ASC');
    $orders = q('SELECT id_order, reference, current_state, total_paid, total_paid_real, valid, payment
        FROM ' . _DB_PREFIX_ . 'orders WHERE id_cart = ' . (int) $cart->id . ' ORDER BY id_order ASC');
    $lock = q("SELECT IS_USED_LOCK('" . pSQL(NoHoldPaySchema::lockName(NoHoldPaySchema::LOCK_SCOPE_CART, (int) $cart->id)) . "') AS holder");

    say(array(
        'ok' => true,
        'id_cart' => (int) $cart->id,
        'redirect_url' => $url,
        'buyer_message' => $message->getValue($controller),
        'payment_rows' => $rows,
        'payment_row_count' => count($rows),
        'links' => $links,
        'orders' => $orders,
        'lock_holder_after' => isset($lock[0]['holder']) ? $lock[0]['holder'] : null,
    ));
    exit(0);
}

// ---------------------------------------------------------------------------
// stub_payment - the detail object the settle path re-verifies against
// ---------------------------------------------------------------------------
if ($mode === 'stub_payment') {
    $state = state();
    $cart = currentCart($arg2);

    $rows = q('SELECT payment_id, order_id, quoted_amount, quoted_currency FROM ' . _DB_PREFIX_ . 'noholdpay_payment
        WHERE id_cart = ' . (int) $cart->id . ' ORDER BY id_nhp_payment DESC LIMIT 1');
    if (!$rows) {
        say(array('ok' => false, 'why' => 'no payment row for this cart'));
        exit(1);
    }

    $row = $rows[0];
    $amount = $arg1 !== '' ? $arg1 : sprintf('%.8F', (float) $row['quoted_amount']);

    $detail = array('data' => array(
        'id' => (string) $row['payment_id'],
        'status' => 'confirmed',
        'order_id' => (string) $row['order_id'],
        'fiat_amount' => $amount,
        'fiat_currency' => (string) $row['quoted_currency'],
        'confirmation_type' => 'full',
    ));

    file_put_contents('/tmp/nhp_stub_payment.json', json_encode($detail));
    say(array('ok' => true, 'detail' => $detail['data']));
    exit(0);
}

// ---------------------------------------------------------------------------
// dump
// ---------------------------------------------------------------------------
if ($mode === 'dump') {
    $state = state();
    bootContext(isset($state['id_shop']) ? (int) $state['id_shop'] : 1);
    $cart = currentCart($arg1);
    $idCart = (int) $cart->id;

    $orders = q('SELECT id_order, id_cart, reference, current_state, total_paid, total_paid_real, valid, id_currency
        FROM ' . _DB_PREFIX_ . 'orders WHERE id_cart = ' . $idCart . ' ORDER BY id_order ASC');
    $refs = array();
    $ids = array();
    foreach ($orders as $order) {
        $refs[] = "'" . pSQL($order['reference']) . "'";
        $ids[] = (int) $order['id_order'];
    }
    $refList = $refs === array() ? "''" : implode(',', $refs);
    $idList = $ids === array() ? '0' : implode(',', $ids);

    $stateNames = q('SELECT id_order_state, logable, paid, invoice FROM ' . _DB_PREFIX_ . 'order_state
        WHERE id_order_state IN (SELECT DISTINCT current_state FROM ' . _DB_PREFIX_ . 'orders
            WHERE id_cart = ' . $idCart . ')');

    say(array(
        'ok' => true,
        'id_cart' => $idCart,
        'payment_rows' => q('SELECT id_nhp_payment, order_id, payment_id, quoted_amount, quoted_currency, status,
                applied_at, last_failure, mint_attempts, order_reference
            FROM ' . _DB_PREFIX_ . 'noholdpay_payment WHERE id_cart = ' . $idCart),
        'links' => q('SELECT id_nhp_payment, id_order FROM ' . _DB_PREFIX_ . 'noholdpay_payment_order
            WHERE id_order IN (' . $idList . ')'),
        'orders' => $orders,
        'order_states' => $stateNames,
        'order_history' => q('SELECT id_order, id_order_state, date_add FROM ' . _DB_PREFIX_ . 'order_history
            WHERE id_order IN (' . $idList . ') ORDER BY id_order_history ASC'),
        'order_payment' => q('SELECT id_order_payment, order_reference, amount, payment_method, transaction_id
            FROM ' . _DB_PREFIX_ . 'order_payment WHERE order_reference IN (' . $refList . ')
            ORDER BY id_order_payment ASC'),
        'credit_ledger' => q('SELECT transaction_id, id_order, amount FROM ' . _DB_PREFIX_ . 'noholdpay_credit
            WHERE id_order IN (' . $idList . ') ORDER BY id_order ASC'),
        'deliveries' => q('SELECT delivery_id, `event`, payment_id, verdict, date_add
            FROM ' . _DB_PREFIX_ . 'noholdpay_delivery ORDER BY date_add ASC, delivery_id ASC'),
        'messages' => q('SELECT id_order, private, LEFT(message, 220) AS message FROM ' . _DB_PREFIX_ . 'message
            WHERE id_order IN (' . $idList . ') ORDER BY id_message ASC'),
    ));
    exit(0);
}

// ---------------------------------------------------------------------------
// fabricate - the negative control
// ---------------------------------------------------------------------------
if ($mode === 'fabricate') {
    $state = state();
    $ctx = bootContext(isset($state['id_shop']) ? (int) $state['id_shop'] : 1);

    list($idCustomer, $idAddress) = buyer();
    $products = simpleProducts();
    $cart = makeCart($ctx, $idCustomer, $idAddress, array((int) $products[0]['id_product']));

    $module = Module::getInstanceByName('noholdpay');
    $awaiting = (int) Configuration::getGlobalValue('NOHOLDPAY_OS_AWAITING');
    $module->validateOrder(
        (int) $cart->id,
        $awaiting,
        0,
        $module->displayName,
        null,
        array(),
        null,
        false,
        $cart->secure_key,
        null,
        null
    );

    $rows = q('SELECT id_order, reference, total_paid FROM ' . _DB_PREFIX_ . 'orders
        WHERE id_cart = ' . (int) $cart->id . ' ORDER BY id_order ASC');
    if (!$rows) {
        say(array('ok' => false, 'why' => 'no order created'));
        exit(1);
    }

    $idOrder = (int) $rows[0]['id_order'];
    $reference = (string) $rows[0]['reference'];
    $amount = sprintf('%.6F', (float) $rows[0]['total_paid']);

    $order = new Order($idOrder);
    $ctx->currency = new Currency((int) $order->id_currency);

    // Exactly what the module's settle gateway does, EXCEPT the third argument
    // to changeIdOrderState. This is the control that pins why that argument is
    // true in the shipped code.
    $order->addOrderPayment($amount, 'ProbeFalseArm', 'probe_false_tx', new Currency((int) $order->id_currency));

    $history = new OrderHistory();
    $history->id_order = $idOrder;
    $history->changeIdOrderState((int) Configuration::get('PS_OS_PAYMENT'), $order, false);
    $history->addWithemail(true, array());

    $payments = q('SELECT id_order_payment, order_reference, amount, payment_method, transaction_id
        FROM ' . _DB_PREFIX_ . "order_payment WHERE order_reference = '" . pSQL($reference) . "'
        ORDER BY id_order_payment ASC");

    $carts = isset($state['fabricate_carts']) && is_array($state['fabricate_carts'])
        ? $state['fabricate_carts']
        : array();
    $carts[] = (int) $cart->id;
    saveState(array('fabricate_carts' => $carts));

    say(array(
        'ok' => true,
        'id_order' => $idOrder,
        'recorded_by_us_once' => $amount,
        'use_existing_payment' => false,
        'order_payment_rows' => count($payments),
        'rows' => $payments,
    ));
    exit(0);
}

// ---------------------------------------------------------------------------
// clean
// ---------------------------------------------------------------------------
if ($mode === 'clean') {
    $state = state();

    $carts = isset($state['all_carts']) && is_array($state['all_carts'])
        ? array_map('intval', $state['all_carts'])
        : array();
    foreach (array('cart_single', 'cart_multi') as $key) {
        if (isset($state[$key])) {
            $carts[] = (int) $state[$key];
        }
    }
    if (isset($state['http_carts']) && is_array($state['http_carts'])) {
        foreach ($state['http_carts'] as $idCart) {
            $carts[] = (int) $idCart;
        }
    }
    $carts = array_values(array_unique($carts));
    if (isset($state['fabricate_carts']) && is_array($state['fabricate_carts'])) {
        foreach ($state['fabricate_carts'] as $idCart) {
            $carts[] = (int) $idCart;
        }
    }

    // Scoped to the payments these carts produced. A blanket delete would take
    // rows belonging to anything else running against the same cell.
    $paymentIds = array();
    foreach ($carts as $idCart) {
        foreach (q('SELECT payment_id FROM ' . _DB_PREFIX_ . 'noholdpay_payment
            WHERE id_cart = ' . (int) $idCart . " AND payment_id IS NOT NULL AND payment_id <> ''") as $row) {
            $paymentIds[] = "'" . pSQL($row['payment_id']) . "'";
        }
    }
    if ($paymentIds !== array()) {
        x('DELETE FROM ' . _DB_PREFIX_ . 'noholdpay_delivery WHERE payment_id IN (' . implode(',', $paymentIds) . ')');
    }

    foreach ($carts as $idCart) {
        if ($idCart < 1) {
            continue;
        }
        $orders = q('SELECT id_order, reference FROM ' . _DB_PREFIX_ . 'orders WHERE id_cart = ' . $idCart);
        foreach ($orders as $order) {
            $idOrder = (int) $order['id_order'];
            x('DELETE FROM ' . _DB_PREFIX_ . "order_payment WHERE order_reference = '" . pSQL($order['reference']) . "'");
            foreach (array('order_detail', 'order_history', 'order_carrier', 'order_invoice', 'order_invoice_payment',
                'message', 'order_cart_rule', 'noholdpay_credit', 'noholdpay_payment_order') as $table) {
                x('DELETE FROM ' . _DB_PREFIX_ . $table . ' WHERE id_order = ' . $idOrder);
            }
            x('DELETE FROM ' . _DB_PREFIX_ . 'orders WHERE id_order = ' . $idOrder);
        }
        x('DELETE FROM ' . _DB_PREFIX_ . 'noholdpay_payment WHERE id_cart = ' . $idCart);
        x('DELETE FROM ' . _DB_PREFIX_ . 'cart_product WHERE id_cart = ' . $idCart);
        x('DELETE FROM ' . _DB_PREFIX_ . 'cart WHERE id_cart = ' . $idCart);
    }

    if (isset($state['orig_mail_method'])) {
        Configuration::updateValue('PS_MAIL_METHOD', (int) $state['orig_mail_method']);
    }

    @unlink(NHP_STATE);
    @unlink('/tmp/nhp_stub_create.json');
    @unlink('/tmp/nhp_stub_payment.json');
    @unlink('/tmp/nhp_stub_log.jsonl');

    say(array(
        'ok' => true,
        'carts_removed' => $carts,
        'payments_left' => count(q('SELECT id_nhp_payment FROM ' . _DB_PREFIX_ . 'noholdpay_payment')),
        'orders_left' => count(q('SELECT id_order FROM ' . _DB_PREFIX_ . 'orders')),
    ));
    exit(0);
}

say(array('ok' => false, 'why' => 'unknown mode ' . $mode));
exit(1);
