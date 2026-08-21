<?php
/**
 * Phase 6 harness: drive the OFFICIAL GDPR module against a real shop.
 *
 * The suite next door proves the export and erasure shapes as pure functions
 * over rows. It cannot answer the three questions that are only true of a
 * running shop: whether the official module DISCOVERS us at all, whether what
 * it hands back for one customer contains another customer's payments, and
 * whether the erasure it triggers leaves behind the two fields the reconciler
 * needs to finish a payment that is still in flight.
 *
 * Everything below goes through psgdpr's own methods, not through a
 * reimplementation of them, so a change on their side that stopped calling us
 * shows up here as an empty answer rather than as a passing test.
 *
 * IT ANONYMISES PAYMENT ROWS, so it belongs in a disposable cell. It refuses to
 * do anything without the word run as its first argument.
 *
 * Modes:
 *   run listed      is the module discovered by the official one
 *   run export      the official export for the first customer holding rows
 *   run isolate     the same export, checked against every other customer's rows
 *   run secrets     the export bytes, searched for anything credential-shaped
 *   run erase       the official erasure, with the row printed before and after
 *
 * Usage inside a cell:  php /tmp/phase6_gdpr.php run <mode>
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

if (!isset($argv[1]) || $argv[1] !== 'run') {
    echo json_encode(array('ok' => false, 'why' => 'this harness anonymises payment rows, so it wants the word run')), "\n";
    exit(1);
}

$mode = isset($argv[2]) ? (string) $argv[2] : 'listed';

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
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
}

Shop::setContext(Shop::CONTEXT_SHOP, 1);
$ctx = Context::getContext();
$ctx->shop = new Shop(1);
$ctx->language = new Language((int) Configuration::get('PS_LANG_DEFAULT'));

/**
 * Every customer this shop holds a NoHoldPay payment for, and how many.
 *
 * @return array
 */
function customersWithRows()
{
    return q('SELECT c.id_customer, COUNT(*) AS n FROM ' . _DB_PREFIX_ . 'noholdpay_payment p'
        . ' INNER JOIN ' . _DB_PREFIX_ . 'cart c ON c.id_cart = p.id_cart'
        . ' GROUP BY c.id_customer ORDER BY n DESC');
}

// ---------------------------------------------------------------------------
if ($mode === 'listed') {
    $list = Hook::getHookModuleExecList('actionExportGDPRData');
    $names = array();
    foreach (is_array($list) ? $list : array() as $entry) {
        $m = Module::getInstanceById((int) $entry['id_module']);
        $names[] = is_object($m) ? $m->name : ('id ' . (int) $entry['id_module']);
    }

    $consent = Hook::getHookModuleExecList('registerGDPRConsent');
    $consentNames = array();
    foreach (is_array($consent) ? $consent : array() as $entry) {
        $m = Module::getInstanceById((int) $entry['id_module']);
        $consentNames[] = is_object($m) ? $m->name : ('id ' . (int) $entry['id_module']);
    }

    say(array(
        'ok' => true,
        'psgdpr_installed' => (bool) Module::isInstalled('psgdpr'),
        'psgdpr_enabled' => (bool) Module::isEnabled('psgdpr'),
        'export_hook_modules' => $names,
        'noholdpay_exports' => in_array('noholdpay', $names, true),
        'consent_hook_modules' => $consentNames,
        'noholdpay_consents' => in_array('noholdpay', $consentNames, true),
        'customers_with_rows' => customersWithRows(),
    ));
    exit(0);
}

// ---------------------------------------------------------------------------
if ($mode === 'export' || $mode === 'isolate' || $mode === 'secrets') {
    $withRows = customersWithRows();
    if ($withRows === array()) {
        say(array('ok' => false, 'why' => 'no payment rows on this shop, drive a checkout first'));
        exit(1);
    }
    $subject = (int) $withRows[0]['id_customer'];

    $psgdpr = Module::getInstanceByName('psgdpr');
    if (!is_object($psgdpr)) {
        say(array('ok' => false, 'why' => 'psgdpr is not installed on this shop'));
        exit(1);
    }

    $customer = new Customer($subject);
    $data = $psgdpr->getCustomerDataFromModules($customer);

    $ours = null;
    foreach ($data as $label => $payload) {
        if (is_object($payload) && isset($payload->module) && $payload->module === 'noholdpay') {
            $ours = $payload;
            break;
        }
    }

    if ($mode === 'export') {
        say(array(
            'ok' => true,
            'subject' => $subject,
            'modules_in_export' => array_keys($data),
            'noholdpay_present' => $ours !== null,
            'ours' => $ours,
        ));
        exit(0);
    }

    if ($mode === 'secrets') {
        $bytes = json_encode($ours, JSON_UNESCAPED_SLASHES);
        $needles = array(
            'api_key' => (string) Configuration::get(NoHoldPaySettings::KEY_API_KEY),
            'webhook_secret' => (string) Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_SECRET),
            'url_token' => (string) Configuration::get(NoHoldPaySettings::KEY_URL_TOKEN),
        );
        $found = array();
        foreach ($needles as $label => $value) {
            $found[$label] = array(
                'configured' => $value !== '',
                'in_export' => $value !== '' && strpos((string) $bytes, $value) !== false,
            );
        }
        // Shape-based, not value-based, so a secret this shop does not hold
        // still cannot be smuggled out under a different name.
        $shapes = array();
        foreach (array('pk_live_', 'pk_test_', 'whsec_', 'secret', 'token', 'api_key', 'apikey') as $shape) {
            if (stripos((string) $bytes, $shape) !== false) {
                $shapes[] = $shape;
            }
        }

        say(array(
            'ok' => true,
            'subject' => $subject,
            'export_bytes' => strlen((string) $bytes),
            'exact_value_hits' => $found,
            'credential_shaped_words_present' => $shapes,
        ));
        exit(0);
    }

    // isolate
    $mine = array();
    foreach (is_object($ours) && isset($ours->payments) ? $ours->payments : array() as $row) {
        $mine[] = isset($row->order_id) ? (string) $row->order_id : '';
    }

    $theirs = q('SELECT p.order_id, c.id_customer FROM ' . _DB_PREFIX_ . 'noholdpay_payment p'
        . ' INNER JOIN ' . _DB_PREFIX_ . 'cart c ON c.id_cart = p.id_cart'
        . ' WHERE c.id_customer <> ' . (int) $subject);

    $leaked = array();
    foreach ($theirs as $row) {
        if (in_array((string) $row['order_id'], $mine, true)) {
            $leaked[] = $row;
        }
    }

    say(array(
        'ok' => true,
        'subject' => $subject,
        'exported_order_ids' => $mine,
        'rows_belonging_to_other_customers' => count($theirs),
        'other_customers_leaked_into_export' => $leaked,
    ));
    exit(0);
}

// ---------------------------------------------------------------------------
if ($mode === 'erase') {
    $withRows = customersWithRows();
    if ($withRows === array()) {
        say(array('ok' => false, 'why' => 'no payment rows on this shop'));
        exit(1);
    }
    $subject = (int) $withRows[0]['id_customer'];

    $cols = 'p.id_nhp_payment, p.payment_id, p.order_id, p.checkout_url, p.anonymised_at, p.status';
    $before = q('SELECT ' . $cols . ' FROM ' . _DB_PREFIX_ . 'noholdpay_payment p'
        . ' INNER JOIN ' . _DB_PREFIX_ . 'cart c ON c.id_cart = p.id_cart'
        . ' WHERE c.id_customer = ' . $subject . ' ORDER BY p.id_nhp_payment ASC');

    $orderLinksBefore = q('SELECT o.id_nhp_payment, o.id_order FROM ' . _DB_PREFIX_ . 'noholdpay_payment_order o'
        . ' INNER JOIN ' . _DB_PREFIX_ . 'noholdpay_payment p ON p.id_nhp_payment = o.id_nhp_payment'
        . ' INNER JOIN ' . _DB_PREFIX_ . 'cart c ON c.id_cart = p.id_cart'
        . ' WHERE c.id_customer = ' . $subject);

    // The official module's own entry point, not our hook called directly.
    $psgdpr = Module::getInstanceByName('psgdpr');
    $answer = $psgdpr->deleteDataFromModules(new Customer($subject));

    $after = q('SELECT ' . $cols . ' FROM ' . _DB_PREFIX_ . 'noholdpay_payment p'
        . ' INNER JOIN ' . _DB_PREFIX_ . 'cart c ON c.id_cart = p.id_cart'
        . ' WHERE c.id_customer = ' . $subject . ' ORDER BY p.id_nhp_payment ASC');

    $orderLinksAfter = q('SELECT o.id_nhp_payment, o.id_order FROM ' . _DB_PREFIX_ . 'noholdpay_payment_order o'
        . ' INNER JOIN ' . _DB_PREFIX_ . 'noholdpay_payment p ON p.id_nhp_payment = o.id_nhp_payment'
        . ' INNER JOIN ' . _DB_PREFIX_ . 'cart c ON c.id_cart = p.id_cart'
        . ' WHERE c.id_customer = ' . $subject);

    say(array(
        'ok' => true,
        'subject' => $subject,
        'psgdpr_answer' => $answer,
        'rows_before' => $before,
        'rows_after' => $after,
        'order_links_before' => $orderLinksBefore,
        'order_links_after' => $orderLinksAfter,
    ));
    exit(0);
}

say(array('ok' => false, 'why' => 'unknown mode ' . $mode));
exit(1);
