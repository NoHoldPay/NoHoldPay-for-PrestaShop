<?php
/**
 * Phase 5 harness: drive the coin-group path against a real shop.
 *
 * The suite next door proves the group layer and reads the wiring as source.
 * Neither can answer the four questions that are only true of a running shop:
 * whether PrestaShop's own payment-option collector accepts N options from one
 * module, whether each one carries its own hidden slug through the theme's
 * form, whether a group named with an angle bracket survives a save and a
 * reload, and what the create call actually puts on the wire for a restricted
 * group versus an unrestricted one.
 *
 * It reuses the phase 3 harness's cart and its API stand-in, so only the far
 * end of the API is stood in for. Run that harness's setup and cart modes
 * first.
 *
 * Modes:
 *   seed              write three groups through the module's own validator
 *   reload            read the stored rows back raw, bytes and all
 *   catchall on|off   the ungrouped option
 *   options           present the options through the real collector
 *   select <slug>     run the real redirect controller with that slug posted
 *   wire              the last create body the stand-in received
 *   clean             remove what this harness wrote
 *
 * Usage inside a cell:  php /tmp/phase5_groups.php <mode> [args]
 *
 * Not part of the shipped module and not run by the suite.
 */

require_once '/var/www/html/config/config.inc.php';

if (!isset($GLOBALS['kernel']) || $GLOBALS['kernel'] === null) {
    $nhpKernelClass = class_exists('FrontKernel') ? 'FrontKernel' : 'AppKernel';
    $nhpKernel = new $nhpKernelClass('dev', true);
    $nhpKernel->boot();
    $GLOBALS['kernel'] = $nhpKernel;
    PrestaShop\PrestaShop\Adapter\SymfonyContainer::resetStaticCache();
}

require_once _PS_MODULE_DIR_ . 'noholdpay/noholdpay.php';

define('NHP_STATE', '/tmp/nhp_phase3.json');
define('NHP_STUB_LOG', '/tmp/nhp_stub_log.jsonl');

$mode = isset($argv[1]) ? (string) $argv[1] : 'options';
$arg1 = isset($argv[2]) ? (string) $argv[2] : '';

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

    // Only the HTTP front controller sets this, and the payment-option
    // collector runs EVERY payment module on the shop - one of the ones
    // PrestaShop itself ships formats a price while it builds its option and
    // fatals without it, which takes the whole collector down before ours is
    // reached. That is the same all-or-nothing property the module's own hook
    // catches everything to avoid, so a harness measuring the collector has to
    // stand the locale up rather than work around it.
    if (method_exists('Tools', 'getContextLocale')) {
        try {
            $ctx->currentLocale = Tools::getContextLocale($ctx);
        } catch (\Throwable $e) {
            // Left unset. The collector then reports the same fatal it would on
            // a shop with that module installed, which is worth seeing.
            $ctx->currentLocale = null;
        }
    }

    return $ctx;
}

/**
 * @return Cart
 */
function currentCart()
{
    $state = state();
    $key = isset($state['cart_current']) ? (string) $state['cart_current'] : 'cart_single';
    $idCart = isset($state[$key]) ? (int) $state[$key] : 0;

    $cart = new Cart($idCart);
    if (!Validate::isLoadedObject($cart)) {
        say(array('ok' => false, 'why' => 'no cart under ' . $key . ', run the phase 3 cart mode first'));
        exit(1);
    }

    return $cart;
}

/**
 * @return int
 */
function shopId()
{
    $state = state();

    return isset($state['id_shop']) ? (int) $state['id_shop'] : 1;
}

/**
 * The three groups this harness writes.
 *
 * The first is named with an angle bracket on purpose. That is the exact value
 * the configuration store was measured destroying, and the reason groups live
 * in a table of their own, so it is the value worth writing on a real shop.
 *
 * @return array
 */
function fixtures()
{
    return array(
        array(
            'id_group' => 'nhpfast',
            'name' => 'Fast <30 min',
            'description' => 'Usually confirmed inside half an hour.',
            'logo_url' => '',
            'tokens' => 'BTC:BTC,ETH:USDC',
            'default_token' => 'ETH:USDC',
            'min_amount' => '',
            'restrict' => true,
            'enabled' => true,
            'sort_order' => 0,
        ),
        array(
            'id_group' => 'nhpstable',
            'name' => 'Stablecoins',
            'description' => '',
            'logo_url' => '',
            'tokens' => 'ETH:USDC,TRX:USDT',
            'default_token' => 'TRX:USDT',
            'min_amount' => '',
            'restrict' => false,
            'enabled' => true,
            'sort_order' => 1,
        ),
        array(
            'id_group' => 'nhpbig',
            'name' => 'Large orders only',
            'description' => '',
            'logo_url' => '',
            'tokens' => 'BTC:BTC',
            'default_token' => '',
            'min_amount' => '999999.00',
            'restrict' => true,
            'enabled' => true,
            'sort_order' => 2,
        ),
    );
}

// ---------------------------------------------------------------------------
// seed
// ---------------------------------------------------------------------------
if ($mode === 'seed') {
    bootContext(shopId());

    $module = Module::getInstanceByName('noholdpay');
    $storeMethod = new ReflectionMethod('NoHoldPay', 'store');
    $storeMethod->setAccessible(true);
    $store = $storeMethod->invoke($module);

    $written = array();
    foreach (fixtures() as $input) {
        $result = NoHoldPayGroups::save($store, shopId(), $input);
        $written[] = array(
            'id_group' => $input['id_group'],
            'ok' => $result['ok'],
            'refusal' => $result['refusal'],
        );
    }

    say(array('ok' => true, 'id_shop' => shopId(), 'written' => $written));
    exit(0);
}

// ---------------------------------------------------------------------------
// reload - the bytes that came back
// ---------------------------------------------------------------------------
if ($mode === 'reload') {
    bootContext(shopId());

    $rows = q('SELECT id_group, name, tokens_csv, default_token, min_amount, `restrict`, enabled, sort_order
        FROM ' . _DB_PREFIX_ . 'noholdpay_group WHERE id_shop = ' . shopId() . ' ORDER BY sort_order ASC');

    $out = array();
    foreach ($rows as $row) {
        $out[] = array_merge($row, array('name_hex' => bin2hex((string) $row['name'])));
    }

    say(array('ok' => true, 'rows' => $out));
    exit(0);
}

// ---------------------------------------------------------------------------
// catchall
// ---------------------------------------------------------------------------
if ($mode === 'catchall') {
    bootContext(shopId());

    if ($arg1 === 'on' || $arg1 === 'off') {
        Configuration::updateValue(NoHoldPaySettings::KEY_CATCH_ALL, $arg1 === 'on' ? '1' : '0');
        Configuration::resetStaticCache();
    }

    $stored = Configuration::get(NoHoldPaySettings::KEY_CATCH_ALL);

    say(array(
        'ok' => true,
        'stored' => var_export($stored, true),
        'reads_as' => NoHoldPayGroups::catchAllEnabled($stored) ? 'on' : 'off',
    ));
    exit(0);
}

// ---------------------------------------------------------------------------
// options - the real collector, and every hidden input it carries
// ---------------------------------------------------------------------------
if ($mode === 'options') {
    $ctx = bootContext(shopId());

    $cart = currentCart();
    $ctx->cart = $cart;
    $ctx->customer = new Customer((int) $cart->id_customer);

    $finder = new PaymentOptionsFinder();
    $presented = $finder->present(0 == (float) $cart->getOrderTotal(true, Cart::BOTH));

    $ours = array();
    foreach ($presented as $moduleName => $options) {
        if (strpos((string) $moduleName, 'noholdpay') === false) {
            continue;
        }
        foreach ($options as $option) {
            $inputs = array();
            if (isset($option['inputs']) && is_array($option['inputs'])) {
                foreach ($option['inputs'] as $input) {
                    $inputs[] = array(
                        'name' => isset($input['name']) ? $input['name'] : '',
                        'value' => isset($input['value']) ? $input['value'] : '',
                    );
                }
            }

            $ours[] = array(
                'id' => isset($option['id']) ? $option['id'] : '',
                'module_name' => isset($option['module_name']) ? $option['module_name'] : '',
                'call_to_action_text' => isset($option['call_to_action_text'])
                    ? $option['call_to_action_text']
                    : '',
                'logo' => isset($option['logo']) ? $option['logo'] : '',
                'inputs' => $inputs,
            );
        }
    }

    say(array(
        'ok' => true,
        'id_cart' => (int) $cart->id,
        'cart_total' => (string) $cart->getOrderTotal(true, Cart::BOTH),
        'count' => count($ours),
        'ours' => $ours,
    ));
    exit(0);
}

// ---------------------------------------------------------------------------
// select - the real redirect controller with a slug posted
// ---------------------------------------------------------------------------
if ($mode === 'select') {
    $ctx = bootContext(shopId());

    $cart = currentCart();
    $ctx->cart = $cart;
    $ctx->customer = new Customer((int) $cart->id_customer);

    $module = Module::getInstanceByName('noholdpay');
    require_once _PS_MODULE_DIR_ . 'noholdpay/controllers/front/redirect.php';
    $_GET['fc'] = 'module';
    $_GET['module'] = 'noholdpay';
    $_GET['controller'] = 'redirect';

    // The selector as the payment step posts it. A dash means the field arrived
    // empty, which is the ungrouped option asking for itself.
    if ($arg1 !== '-') {
        $_POST[NoHoldPay::GROUP_FIELD] = $arg1;
        $_REQUEST[NoHoldPay::GROUP_FIELD] = $arg1;
    } else {
        unset($_POST[NoHoldPay::GROUP_FIELD], $_REQUEST[NoHoldPay::GROUP_FIELD]);
    }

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

    $rows = q('SELECT id_nhp_payment, id_group, payment_id, status FROM ' . _DB_PREFIX_ . 'noholdpay_payment
        WHERE id_cart = ' . (int) $cart->id . ' ORDER BY id_nhp_payment ASC');

    say(array(
        'ok' => true,
        'posted' => $arg1,
        'redirect_url' => $url,
        'buyer_message' => $message->getValue($controller),
        'payment_rows' => $rows,
    ));
    exit(0);
}

// ---------------------------------------------------------------------------
// wire - what the create call actually carried
// ---------------------------------------------------------------------------
if ($mode === 'wire') {
    $lines = file_exists(NHP_STUB_LOG) ? file(NHP_STUB_LOG, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : array();
    $lines = is_array($lines) ? $lines : array();

    $last = null;
    foreach ($lines as $line) {
        $entry = json_decode((string) $line, true);
        if (is_array($entry) && isset($entry['path']) && $entry['path'] === '/api/v1/payments'
            && isset($entry['method']) && $entry['method'] === 'POST') {
            $last = $entry;
        }
    }

    if ($last === null) {
        say(array('ok' => false, 'why' => 'no create call in the stand-in log'));
        exit(1);
    }

    $body = json_decode((string) $last['body'], true);

    say(array(
        'ok' => true,
        'at' => $last['at'],
        'accepted_tokens' => is_array($body) && isset($body['accepted_tokens']) ? $body['accepted_tokens'] : null,
        'accepted_tokens_sent' => is_array($body) && array_key_exists('accepted_tokens', $body),
        'restrict_to_accepted' => is_array($body) && isset($body['restrict_to_accepted'])
            ? $body['restrict_to_accepted']
            : null,
        'restrict_sent' => is_array($body) && array_key_exists('restrict_to_accepted', $body),
    ));
    exit(0);
}

// ---------------------------------------------------------------------------
// clean
// ---------------------------------------------------------------------------
if ($mode === 'clean') {
    bootContext(shopId());

    $ids = array();
    foreach (fixtures() as $input) {
        $ids[] = "'" . pSQL($input['id_group']) . "'";
    }

    Db::getInstance(true)->execute('DELETE FROM ' . _DB_PREFIX_ . 'noholdpay_group
        WHERE id_shop = ' . shopId() . ' AND id_group IN (' . implode(',', $ids) . ')');
    Configuration::updateValue(NoHoldPaySettings::KEY_CATCH_ALL, '1');
    Configuration::resetStaticCache();

    say(array('ok' => true, 'removed' => count($ids)));
    exit(0);
}

say(array('ok' => false, 'why' => 'unknown mode ' . $mode));
exit(1);
