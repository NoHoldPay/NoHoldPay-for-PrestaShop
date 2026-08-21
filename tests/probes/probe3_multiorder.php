<?php
/**
 * Phase 0, probe 3: does one cart really produce SEVERAL orders under one
 * reference, and is an OrderPayment keyed on the reference rather than on the
 * order id?
 *
 * The whole settle design rests on that claim. If it is false, the credit
 * ledger key, the payment-scoped settle lock and the per-order credit loop are
 * all solving a problem that does not exist. If it is true, anything that
 * assumes one order per cart silently drops the second order's state change,
 * its stock restore and its buyer-visible status.
 *
 * The probe forces a package split by restricting two catalogue products to two
 * DISJOINT carriers. That is the mechanism core actually keys on: getPackageList
 * groups products by the set of carriers each one can travel with, and two
 * products with no carrier in common cannot share a package.
 *
 * Every phase runs in its OWN process. Carrier availability is memoised per
 * request under a per-product cache key, and the package list is memoised on a
 * static keyed by cart and address, so measuring a split in the same process
 * that created the restrictions would measure the cache and not the shop.
 *
 * Run, in order:
 *   docker exec <cell> php /tmp/probe3_multiorder.php prepare
 *   docker exec <cell> php /tmp/probe3_multiorder.php run
 *   docker exec <cell> php /tmp/probe3_multiorder.php pay
 *   docker exec <cell> php /tmp/probe3_multiorder.php collide
 *   docker exec <cell> php /tmp/probe3_multiorder.php cleanup
 */

require_once '/var/www/html/config/config.inc.php';
require_once '/var/www/html/modules/noholdpay/lib/Money.php';

// Cart::getOrderTotal reaches for the Symfony container to build its price
// calculator, and shipping cost is inside that path, so a bare config.inc.php
// bootstrap fatals with ContainerNotFoundException the moment a carrier is
// priced. SymfonyContainer::getInstance() reads the global $kernel, which only
// the HTTP front controller and bin/console normally set. Boot one by hand.
// PS 9 splits the kernel per application and PS 8 has a single AppKernel.
if (!isset($GLOBALS['kernel']) || $GLOBALS['kernel'] === null) {
    $nhpKernelClass = class_exists('FrontKernel') ? 'FrontKernel' : 'AppKernel';
    $kernel = new $nhpKernelClass('dev', true);
    $kernel->boot();
    $GLOBALS['kernel'] = $kernel;
    PrestaShop\PrestaShop\Adapter\SymfonyContainer::resetStaticCache();
}

define('NHP_PROBE_STATE', '/tmp/nhp_probe3_state.json');

$mode = isset($argv[1]) ? $argv[1] : 'prepare';

/**
 * @return array
 */
function nhpState()
{
    if (!file_exists(NHP_PROBE_STATE)) {
        return array();
    }
    $raw = file_get_contents(NHP_PROBE_STATE);
    $out = json_decode($raw, true);

    return is_array($out) ? $out : array();
}

/**
 * @param array $patch
 *
 * @return array
 */
function nhpSaveState($patch)
{
    $state = array_merge(nhpState(), $patch);
    file_put_contents(NHP_PROBE_STATE, json_encode($state));

    return $state;
}

/**
 * Direct read, cache off. Every figure below has to be what the database holds
 * right now, not what some earlier statement in this request seeded.
 *
 * @param string $sql
 *
 * @return array
 */
function nhpRows($sql)
{
    $rows = Db::getInstance()->executeS($sql, true, false);

    return is_array($rows) ? $rows : array();
}

/**
 * Bring a CLI request up to something validateOrder can run inside.
 *
 * config.inc.php sets shop, cookie, language, smarty, customer, link and
 * country. It does not set cart or currency, which FrontController::init()
 * normally supplies.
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
 * A cart the probe owns, for one customer and one delivery address.
 *
 * @param Context $ctx
 * @param int     $idCustomer
 * @param int     $idAddress
 * @param array   $productIds
 *
 * @return Cart
 */
function nhpMakeCart($ctx, $idCustomer, $idAddress, $productIds)
{
    $customer = new Customer($idCustomer);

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
 * Every carrier a product can currently travel with, as core computes it.
 *
 * @param int  $idProduct
 * @param int  $idAddress
 * @param int  $idShop
 * @param Cart $cart
 *
 * @return array
 */
function nhpCarriersFor($idProduct, $idAddress, $idShop, $cart)
{
    return Carrier::getAvailableCarrierList(
        new Product((int) $idProduct),
        0,
        (int) $idAddress,
        (int) $idShop,
        $cart
    );
}

/**
 * @param array $ids
 *
 * @return string
 */
function nhpIdList($ids)
{
    $clean = array();
    foreach ($ids as $id) {
        $clean[] = (int) $id;
    }

    return implode(',', $clean);
}

// ---------------------------------------------------------------------------
// prepare: choose two products, prove they can be forced onto disjoint
// carriers, and write the restriction rows. No order is created here.
// ---------------------------------------------------------------------------
if ($mode === 'prepare') {
    $idShop = (int) Configuration::get('PS_SHOP_DEFAULT') ? (int) Configuration::get('PS_SHOP_DEFAULT') : 1;
    $ctx = nhpContext($idShop);

    echo 'ps_version=' . _PS_VERSION_ . ' php=' . PHP_VERSION . "\n";
    echo 'computing_precision=' . (int) $ctx->getComputingPrecision() . "\n";
    echo 'ps_round_type=' . (int) Configuration::get('PS_ROUND_TYPE')
        . ' ps_price_round_mode=' . (int) Configuration::get('PS_PRICE_ROUND_MODE') . "\n";
    echo 'ps_tax_address_type=' . Configuration::get('PS_TAX_ADDRESS_TYPE') . "\n";

    $customerRow = nhpRows('SELECT c.id_customer, a.id_address
        FROM ' . _DB_PREFIX_ . 'customer c
        INNER JOIN ' . _DB_PREFIX_ . 'address a ON a.id_customer = c.id_customer AND a.deleted = 0
        INNER JOIN ' . _DB_PREFIX_ . 'country co ON co.id_country = a.id_country AND co.active = 1
        WHERE c.active = 1 AND c.deleted = 0
        ORDER BY c.id_customer ASC, a.id_address ASC
        LIMIT 1');
    if (!$customerRow) {
        echo "FAIL no active customer with a deliverable address\n";
        exit(1);
    }
    $idCustomer = (int) $customerRow[0]['id_customer'];
    $idAddress = (int) $customerRow[0]['id_address'];
    echo 'customer=' . $idCustomer . ' address=' . $idAddress . "\n";

    $productRows = nhpRows('SELECT p.id_product, pl.name, p.price
        FROM ' . _DB_PREFIX_ . 'product p
        INNER JOIN ' . _DB_PREFIX_ . 'product_shop ps ON ps.id_product = p.id_product AND ps.id_shop = ' . $idShop . '
        INNER JOIN ' . _DB_PREFIX_ . 'product_lang pl ON pl.id_product = p.id_product AND pl.id_shop = ' . $idShop . '
            AND pl.id_lang = ' . (int) $ctx->language->id . '
        INNER JOIN ' . _DB_PREFIX_ . 'stock_available sa ON sa.id_product = p.id_product
            AND sa.id_product_attribute = 0 AND sa.quantity > 5
        WHERE ps.active = 1 AND p.is_virtual = 0 AND p.cache_default_attribute = 0
        ORDER BY p.id_product ASC
        LIMIT 4');
    if (count($productRows) < 2) {
        echo "FAIL fewer than two simple in-stock products in the catalogue\n";
        exit(1);
    }
    $productA = (int) $productRows[0]['id_product'];
    $productB = (int) $productRows[1]['id_product'];
    echo 'product_a=' . $productA . ' name="' . $productRows[0]['name'] . '" price=' . $productRows[0]['price'] . "\n";
    echo 'product_b=' . $productB . ' name="' . $productRows[1]['name'] . '" price=' . $productRows[1]['price'] . "\n";

    // Baseline: what can these travel with today, with no restriction at all?
    $probeCart = nhpMakeCart($ctx, $idCustomer, $idAddress, array($productA, $productB));
    $baselineA = nhpCarriersFor($productA, $idAddress, $idShop, $probeCart);
    $baselineB = nhpCarriersFor($productB, $idAddress, $idShop, $probeCart);
    echo 'baseline_carriers_a=' . nhpIdList($baselineA) . "\n";
    echo 'baseline_carriers_b=' . nhpIdList($baselineB) . "\n";
    $baselinePackages = $probeCart->getPackageList(true);
    $firstGroup = reset($baselinePackages);
    echo 'baseline_packages=' . count($baselinePackages) . ' address_groups, '
        . count(is_array($firstGroup) ? $firstGroup : array()) . " packages in the first group\n";
    $probeCart->delete();

    $shared = array_values(array_intersect($baselineA, $baselineB));
    if (count($shared) < 2) {
        echo 'FAIL the two products share fewer than two carriers (' . nhpIdList($shared) . "), cannot split\n";
        exit(1);
    }
    $carrierA = (int) $shared[0];
    $carrierB = (int) $shared[1];

    // product_carrier restricts by carrier REFERENCE, not by carrier id. A
    // carrier edited in the back office gets a new id and keeps its reference.
    $refs = nhpRows('SELECT id_carrier, id_reference, name FROM ' . _DB_PREFIX_ . 'carrier
        WHERE id_carrier IN (' . $carrierA . ',' . $carrierB . ')');
    $refById = array();
    foreach ($refs as $r) {
        $refById[(int) $r['id_carrier']] = (int) $r['id_reference'];
        echo 'carrier=' . (int) $r['id_carrier'] . ' reference=' . (int) $r['id_reference']
            . ' name="' . $r['name'] . '"' . "\n";
    }

    Db::getInstance()->execute('DELETE FROM ' . _DB_PREFIX_ . 'product_carrier
        WHERE id_product IN (' . $productA . ',' . $productB . ') AND id_shop = ' . $idShop);
    Db::getInstance()->execute('INSERT INTO ' . _DB_PREFIX_ . 'product_carrier
        (id_product, id_carrier_reference, id_shop) VALUES
        (' . $productA . ',' . $refById[$carrierA] . ',' . $idShop . '),
        (' . $productB . ',' . $refById[$carrierB] . ',' . $idShop . ')');

    // validateOrder sends the order confirmation itself, Mail::send falls
    // through to Tools::dieOrLog on total failure, and that dies outright while
    // _PS_MODE_DEV_ is on. A container has no working mail transport, so the
    // measurement would end mid-request for a reason that has nothing to do
    // with what is being measured. 3 is "never send". Restored by cleanup.
    $origMail = (int) Configuration::get('PS_MAIL_METHOD');
    Configuration::updateValue('PS_MAIL_METHOD', 3);
    echo 'ps_mail_method ' . $origMail . " -> 3 for the duration of the probe\n";

    nhpSaveState(array(
        'id_shop' => $idShop,
        'id_customer' => $idCustomer,
        'id_address' => $idAddress,
        'product_a' => $productA,
        'product_b' => $productB,
        'carrier_a' => $carrierA,
        'carrier_b' => $carrierB,
        'orig_mail_method' => $origMail,
        'stock_before' => array(
            'product_a' => (int) StockAvailable::getQuantityAvailableByProduct($productA, 0, $idShop),
            'product_b' => (int) StockAvailable::getQuantityAvailableByProduct($productB, 0, $idShop),
        ),
    ));

    echo 'restricted product ' . $productA . ' to carrier ' . $carrierA
        . ' and product ' . $productB . ' to carrier ' . $carrierB . "\n";
    echo "PREPARED\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// run: build the real cart, confirm the split, then validateOrder into the
// module's non-logable awaiting state with amount_paid = 0, exactly as the
// redirect controller will.
// ---------------------------------------------------------------------------
if ($mode === 'run') {
    $state = nhpState();
    if (!$state) {
        echo "FAIL run prepare first\n";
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

    echo 'cart=' . (int) $cart->id . "\n";
    echo 'carriers_a=' . nhpIdList(nhpCarriersFor($state['product_a'], $state['id_address'], $idShop, $cart)) . "\n";
    echo 'carriers_b=' . nhpIdList(nhpCarriersFor($state['product_b'], $state['id_address'], $idShop, $cart)) . "\n";

    $packages = $cart->getPackageList(true);
    $packageCount = 0;
    foreach ($packages as $idAddr => $byAddress) {
        $packageCount += count($byAddress);
        foreach ($byAddress as $idPackage => $package) {
            $names = array();
            foreach ($package['product_list'] as $p) {
                $names[] = (int) $p['id_product'];
            }
            echo 'package address=' . (int) $idAddr . ' index=' . (int) $idPackage
                . ' carriers=' . nhpIdList($package['carrier_list'])
                . ' products=' . implode('+', $names) . "\n";
        }
    }
    echo 'package_count=' . $packageCount . "\n";

    $precision = (int) $ctx->getComputingPrecision();
    $cartTotalRaw = (float) $cart->getOrderTotal(true, Cart::BOTH);
    $quoted = Tools::ps_round($cartTotalRaw, $precision);
    echo 'cart_total_raw=' . sprintf('%.10F', $cartTotalRaw) . "\n";
    echo 'cart_total_quoted=' . sprintf('%.6F', $quoted) . ' precision=' . $precision . "\n";

    $module = Module::getInstanceByName('noholdpay');
    if (!$module || !$module->active) {
        echo "FAIL noholdpay module is not installed and active in this cell\n";
        exit(1);
    }
    $awaiting = (int) Configuration::getGlobalValue('NOHOLDPAY_OS_AWAITING');
    $awaitingState = new OrderState($awaiting);
    echo 'awaiting_state=' . $awaiting . ' logable=' . (int) $awaitingState->logable
        . ' paid=' . (int) $awaitingState->paid . "\n";

    $module->validateOrder(
        (int) $cart->id,
        $awaiting,
        0,
        $module->displayName,
        null,
        array('{nhp_payment_id}' => 'probe3'),
        null,
        false,
        $cart->secure_key,
        null,
        null
    );

    $ref = $module->currentOrderReference;
    echo 'currentOrder=' . var_export($module->currentOrder, true) . "\n";
    echo 'currentOrderReference=' . var_export($ref, true) . "\n";

    nhpSaveState(array('id_cart' => (int) $cart->id, 'reference' => $ref));

    echo "DONE\n";
    $mode = 'dump';
}

// ---------------------------------------------------------------------------
// dump: the whole shape, read straight from the database with cache off.
// ---------------------------------------------------------------------------
if ($mode === 'dump') {
    $state = nhpState();
    $ref = $state['reference'];
    $idCart = (int) $state['id_cart'];
    $ctx = nhpContext((int) $state['id_shop']);

    echo "\n-- ps_orders for reference " . $ref . "\n";
    $orders = nhpRows('SELECT id_order, id_cart, reference, total_paid, total_paid_real, total_paid_tax_incl,
            current_state, id_currency, id_carrier, valid
        FROM ' . _DB_PREFIX_ . "orders WHERE reference = '" . pSQL($ref) . "' ORDER BY id_order ASC");
    foreach ($orders as $o) {
        echo 'id_order=' . $o['id_order'] . ' id_cart=' . $o['id_cart'] . ' reference=' . $o['reference']
            . ' total_paid=' . $o['total_paid'] . ' total_paid_real=' . $o['total_paid_real']
            . ' current_state=' . $o['current_state'] . ' id_currency=' . $o['id_currency']
            . ' id_carrier=' . $o['id_carrier'] . ' valid=' . $o['valid'] . "\n";
    }
    echo 'order_row_count=' . count($orders) . "\n";

    echo "\n-- ps_order_payment for reference " . $ref . "\n";
    $payments = nhpRows('SELECT id_order_payment, order_reference, amount, payment_method, transaction_id, id_currency
        FROM ' . _DB_PREFIX_ . "order_payment WHERE order_reference = '" . pSQL($ref) . "' ORDER BY id_order_payment ASC");
    foreach ($payments as $p) {
        echo 'id_order_payment=' . $p['id_order_payment'] . ' order_reference=' . $p['order_reference']
            . ' amount=' . $p['amount'] . ' payment_method="' . $p['payment_method'] . '"'
            . ' transaction_id="' . $p['transaction_id'] . '"' . "\n";
    }
    echo 'order_payment_row_count=' . count($payments) . "\n";
    echo 'order_payment_has_id_order_column='
        . (count(nhpRows('SHOW COLUMNS FROM ' . _DB_PREFIX_ . "order_payment LIKE 'id_order'")) ? 'YES' : 'NO') . "\n";

    echo "\n-- Order::getByReference() versus filtering on id_cart\n";
    $byRef = Order::getByReference($ref)->getResults();
    $byRefIds = array();
    $byCartIds = array();
    foreach ($byRef as $o) {
        $byRefIds[] = (int) $o->id;
        if ((int) $o->id_cart === $idCart) {
            $byCartIds[] = (int) $o->id;
        }
    }
    echo 'getByReference=' . nhpIdList($byRefIds) . ' count=' . count($byRefIds) . "\n";
    echo 'filtered_on_id_cart=' . nhpIdList($byCartIds) . ' count=' . count($byCartIds) . "\n";

    echo "\n-- sum(total_paid) over the sibling set versus the cart quote\n";
    $sum = '0';
    foreach ($orders as $o) {
        if ((int) $o['id_cart'] !== $idCart) {
            continue;
        }
        $sum = NoHoldPayMoney::add($sum, NoHoldPayMoney::normalise($o['total_paid']));
        echo '  total_paid=' . $o['total_paid'] . ' (order ' . $o['id_order'] . ")\n";
    }
    $cart = new Cart($idCart);
    $precision = (int) $ctx->getComputingPrecision();
    $ctx->cart = $cart;
    $ctx->currency = new Currency((int) $cart->id_currency);
    $cartTotal = Tools::ps_round((float) $cart->getOrderTotal(true, Cart::BOTH), $precision);
    $quoted = NoHoldPayMoney::normalise(sprintf('%.6F', $cartTotal));
    echo 'sum_total_paid=' . $sum . "\n";
    echo 'cart_getOrderTotal_BOTH=' . $quoted . "\n";
    echo 'cmp=' . var_export(NoHoldPayMoney::cmp($sum, $quoted), true) . "\n";
    echo 'within_tolerance(count=' . count($byCartIds) . ',precision=' . $precision . ')='
        . (NoHoldPayMoney::withinTolerance($sum, $quoted, count($byCartIds), $precision) ? 'YES' : 'NO') . "\n";
    echo 'getOrdersTotalPaid=' . sprintf('%.6F', (float) $cart->getOrderTotal(true, Cart::BOTH)) . "\n";

    if ($mode === 'dump' && !isset($state['paid_order'])) {
        echo "\nNEXT run 'pay'\n";
    }
    exit(0);
}

// ---------------------------------------------------------------------------
// pay: credit ONE sibling and ask every sibling whether it can see it.
// ---------------------------------------------------------------------------
if ($mode === 'pay') {
    $state = nhpState();
    $ref = $state['reference'];
    $idCart = (int) $state['id_cart'];
    $ctx = nhpContext((int) $state['id_shop']);

    $orders = nhpRows('SELECT id_order FROM ' . _DB_PREFIX_ . "orders
        WHERE reference = '" . pSQL($ref) . "' AND id_cart = " . $idCart . ' ORDER BY id_order ASC');
    if (count($orders) < 2) {
        echo "NOTE only " . count($orders) . " order(s) in the set, the sibling question is moot\n";
    }
    // 'last' credits the most expensive sibling first, which is the case that
    // separates a per-order oracle from a reference-wide one.
    $which = isset($argv[2]) ? $argv[2] : 'first';
    $pick = $which === 'last' ? $orders[count($orders) - 1] : $orders[0];
    $first = (int) $pick['id_order'];

    $order = new Order($first);
    $ctx->currency = new Currency((int) $order->id_currency);
    echo 'crediting order=' . $first . ' amount=' . $order->total_paid
        . ' transaction_id=nhp_probe3' . "\n";
    $ok = $order->addOrderPayment((float) $order->total_paid, 'NoHoldPay probe', 'nhp_probe3');
    echo 'addOrderPayment=' . var_export($ok, true) . "\n";

    echo "\n-- getOrderPayments() per order in the set\n";
    foreach ($orders as $row) {
        $o = new Order((int) $row['id_order']);
        $ps = $o->getOrderPayments();
        $ids = array();
        foreach ($ps as $p) {
            $ids[] = (int) $p->id;
        }
        echo 'id_order=' . (int) $row['id_order'] . ' reference=' . $o->reference
            . ' getOrderPayments=' . count($ps) . ' [' . nhpIdList($ids) . ']'
            . ' total_paid=' . $o->total_paid
            . ' total_paid_real=' . $o->total_paid_real
            . ' getTotalPaid=' . $o->getTotalPaid() . "\n";
    }

    echo "\n-- ps_order_payment rows now\n";
    foreach (nhpRows('SELECT id_order_payment, order_reference, amount, transaction_id
        FROM ' . _DB_PREFIX_ . "order_payment WHERE order_reference = '" . pSQL($ref) . "'") as $p) {
        echo 'id_order_payment=' . $p['id_order_payment'] . ' order_reference=' . $p['order_reference']
            . ' amount=' . $p['amount'] . ' transaction_id="' . $p['transaction_id'] . '"' . "\n";
    }

    echo "\n-- ps_orders total_paid_real after crediting ONE sibling\n";
    foreach (nhpRows('SELECT id_order, total_paid, total_paid_real FROM ' . _DB_PREFIX_ . "orders
        WHERE reference = '" . pSQL($ref) . "' AND id_cart = " . $idCart . ' ORDER BY id_order ASC') as $o) {
        echo 'id_order=' . $o['id_order'] . ' total_paid=' . $o['total_paid']
            . ' total_paid_real=' . $o['total_paid_real'] . "\n";
    }

    nhpSaveState(array('paid_order' => $first));
    echo "\nDONE\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// payrest: credit every REMAINING sibling with the same transaction id, which
// is what the settle loop actually does, and measure what the order set looks
// like afterwards.
// ---------------------------------------------------------------------------
if ($mode === 'payrest') {
    $state = nhpState();
    $ref = $state['reference'];
    $idCart = (int) $state['id_cart'];
    $paid = isset($state['paid_order']) ? (int) $state['paid_order'] : 0;
    $ctx = nhpContext((int) $state['id_shop']);

    $orders = nhpRows('SELECT id_order FROM ' . _DB_PREFIX_ . "orders
        WHERE reference = '" . pSQL($ref) . "' AND id_cart = " . $idCart . ' ORDER BY id_order ASC');

    foreach ($orders as $row) {
        $id = (int) $row['id_order'];
        if ($id === $paid) {
            continue;
        }
        $o = new Order($id);
        $ctx->currency = new Currency((int) $o->id_currency);
        $ok = $o->addOrderPayment((float) $o->total_paid, 'NoHoldPay probe', 'nhp_probe3');
        echo 'credited order=' . $id . ' amount=' . $o->total_paid . ' result=' . var_export($ok, true) . "\n";
    }

    echo "\n-- ps_order_payment rows after the full loop\n";
    foreach (nhpRows('SELECT id_order_payment, order_reference, amount, transaction_id
        FROM ' . _DB_PREFIX_ . "order_payment WHERE order_reference = '" . pSQL($ref) . "'
        ORDER BY id_order_payment ASC") as $p) {
        echo 'id_order_payment=' . $p['id_order_payment'] . ' amount=' . $p['amount']
            . ' transaction_id="' . $p['transaction_id'] . '"' . "\n";
    }

    echo "\n-- per order after the full loop\n";
    foreach ($orders as $row) {
        $o = new Order((int) $row['id_order']);
        echo 'id_order=' . (int) $row['id_order'] . ' total_paid=' . $o->total_paid
            . ' total_paid_real=' . $o->total_paid_real
            . ' getOrderPayments=' . count($o->getOrderPayments())
            . ' getTotalPaid=' . $o->getTotalPaid()
            . ' getOrdersTotalPaid=' . $o->getOrdersTotalPaid() . "\n";
    }

    echo "\nDONE\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// collide: force a SECOND cart onto the SAME reference. This is what the
// id_cart filter on Order::getByReference() exists to survive, and it is the
// only way to measure whether the filter is load-bearing rather than tidy.
// ---------------------------------------------------------------------------
if ($mode === 'collide') {
    $state = nhpState();
    $ref = $state['reference'];
    $idShop = (int) $state['id_shop'];
    $ctx = nhpContext($idShop);

    $cart = nhpMakeCart(
        $ctx,
        (int) $state['id_customer'],
        (int) $state['id_address'],
        array((int) $state['product_a'])
    );
    $ctx->cart = $cart;

    $module = Module::getInstanceByName('noholdpay');
    $awaiting = (int) Configuration::getGlobalValue('NOHOLDPAY_OS_AWAITING');

    // The last argument of validateOrder is the reference to use. Passing an
    // existing one skips the uniqueness loop entirely.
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
        $ref
    );

    echo 'stranger_cart=' . (int) $cart->id . ' stranger_order=' . var_export($module->currentOrder, true) . "\n";
    nhpSaveState(array('stranger_cart' => (int) $cart->id, 'stranger_order' => (int) $module->currentOrder));

    $byRef = Order::getByReference($ref)->getResults();
    $all = array();
    $mine = array();
    foreach ($byRef as $o) {
        $all[] = (int) $o->id;
        if ((int) $o->id_cart === (int) $state['id_cart']) {
            $mine[] = (int) $o->id;
        }
    }
    echo 'getByReference=' . nhpIdList($all) . ' count=' . count($all) . "\n";
    echo 'filtered_on_id_cart=' . nhpIdList($mine) . ' count=' . count($mine) . "\n";

    $stranger = new Order((int) $module->currentOrder);
    $ps = $stranger->getOrderPayments();
    echo 'stranger getOrderPayments=' . count($ps)
        . ' total_paid=' . $stranger->total_paid . ' total_paid_real=' . $stranger->total_paid_real . "\n";
    foreach ($ps as $p) {
        echo '  sees id_order_payment=' . (int) $p->id . ' amount=' . $p->amount
            . ' transaction_id="' . $p->transaction_id . '"' . "\n";
    }

    echo "\nDONE\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// tolerance: is sum(total_paid) over the siblings ever unequal to one rounding
// of the whole cart? The settle gate allows one minor unit of drift per sibling
// rather than demanding equality, and that allowance is only justified if the
// drift is reachable. Takes the rounding type as an argument and applies a
// percentage cart rule, because a discount is what splits unevenly across
// packages.
//
// Requires 'prepare' to have run, and is destructive to PS_ROUND_TYPE until
// 'cleanup' restores it.
// ---------------------------------------------------------------------------
if ($mode === 'tolerance') {
    $state = nhpState();
    if (!$state) {
        echo "FAIL run prepare first\n";
        exit(1);
    }
    $roundType = isset($argv[2]) ? (int) $argv[2] : 3;
    $percent = isset($argv[3]) ? (float) $argv[3] : 33.0;

    $idShop = (int) $state['id_shop'];
    if (!isset($state['orig_round_type'])) {
        nhpSaveState(array('orig_round_type' => (int) Configuration::get('PS_ROUND_TYPE')));
    }
    Configuration::updateValue('PS_ROUND_TYPE', $roundType);
    Configuration::resetStaticCache();

    $ctx = nhpContext($idShop);
    echo 'ps_round_type=' . (int) Configuration::get('PS_ROUND_TYPE')
        . ' reduction_percent=' . $percent . "\n";

    $rule = new CartRule();
    $rule->id_customer = 0;
    $rule->date_from = date('Y-m-d H:i:s', time() - 3600);
    $rule->date_to = date('Y-m-d H:i:s', time() + 86400);
    $rule->quantity = 100;
    $rule->quantity_per_user = 100;
    $rule->reduction_percent = $percent;
    $rule->reduction_amount = 0;
    $rule->active = 1;
    $rule->code = 'NHPPROBE3';
    $rule->name = array((int) $ctx->language->id => 'NoHoldPay probe rule');
    $rule->add();

    $cart = nhpMakeCart(
        $ctx,
        (int) $state['id_customer'],
        (int) $state['id_address'],
        array((int) $state['product_a'], (int) $state['product_b'])
    );
    $ctx->cart = $cart;
    $cart->addCartRule((int) $rule->id);
    $cart = new Cart((int) $cart->id);
    $ctx->cart = $cart;

    $precision = (int) $ctx->getComputingPrecision();
    $quotedFloat = Tools::ps_round((float) $cart->getOrderTotal(true, Cart::BOTH), $precision);
    echo 'cart_total_raw=' . sprintf('%.10F', (float) $cart->getOrderTotal(true, Cart::BOTH)) . "\n";
    echo 'cart_total_quoted=' . sprintf('%.6F', $quotedFloat) . "\n";

    $module = Module::getInstanceByName('noholdpay');
    $module->validateOrder(
        (int) $cart->id,
        (int) Configuration::getGlobalValue('NOHOLDPAY_OS_AWAITING'),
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
    $ref = $module->currentOrderReference;
    echo 'reference=' . $ref . ' currentOrder=' . var_export($module->currentOrder, true) . "\n";

    $sum = '0';
    $count = 0;
    foreach (nhpRows('SELECT id_order, total_paid, total_discounts_tax_incl
        FROM ' . _DB_PREFIX_ . "orders WHERE reference = '" . pSQL($ref) . "' ORDER BY id_order ASC") as $o) {
        echo 'id_order=' . $o['id_order'] . ' total_paid=' . $o['total_paid']
            . ' total_discounts_tax_incl=' . $o['total_discounts_tax_incl'] . "\n";
        $sum = NoHoldPayMoney::add($sum, NoHoldPayMoney::normalise($o['total_paid']));
        ++$count;
    }
    $quoted = NoHoldPayMoney::normalise(sprintf('%.6F', $quotedFloat));
    echo 'order_count=' . $count . "\n";
    echo 'sum_total_paid=' . $sum . "\n";
    echo 'cart_quote=' . $quoted . "\n";
    echo 'cmp=' . var_export(NoHoldPayMoney::cmp($sum, $quoted), true) . "\n";
    echo 'within_tolerance=' . (NoHoldPayMoney::withinTolerance($sum, $quoted, $count, $precision) ? 'YES' : 'NO') . "\n";

    // Appended, not overwritten: a sweep across several percentages must leave
    // cleanup able to find every row it made.
    $state = nhpState();
    $carts = isset($state['tol_carts']) ? $state['tol_carts'] : array();
    $refs = isset($state['tol_references']) ? $state['tol_references'] : array();
    $rules = isset($state['tol_rules']) ? $state['tol_rules'] : array();
    $carts[] = (int) $cart->id;
    $refs[] = $ref;
    $rules[] = (int) $rule->id;
    nhpSaveState(array('tol_carts' => $carts, 'tol_references' => $refs, 'tol_rules' => $rules));

    echo "\nDONE\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// cleanup: remove every row this probe created, including the carrier
// restrictions, so later phases see the shop the way they found it.
// ---------------------------------------------------------------------------
if ($mode === 'cleanup') {
    $state = nhpState();
    if (!$state) {
        echo "nothing to clean\n";
        exit(0);
    }
    $idShop = (int) $state['id_shop'];
    $ref = isset($state['reference']) ? $state['reference'] : '';

    $references = array();
    if (!empty($state['reference'])) {
        $references[] = $state['reference'];
    }
    if (!empty($state['tol_references'])) {
        foreach ($state['tol_references'] as $r) {
            $references[] = $r;
        }
    }

    $orderIds = array();
    foreach ($references as $r) {
        foreach (nhpRows('SELECT id_order FROM ' . _DB_PREFIX_ . "orders WHERE reference = '" . pSQL($r) . "'") as $o) {
            $orderIds[] = (int) $o['id_order'];
        }
    }
    echo 'orders_removed=' . nhpIdList($orderIds) . "\n";

    if ($orderIds) {
        $list = nhpIdList($orderIds);
        foreach (array('order_detail', 'order_history', 'order_carrier', 'order_invoice', 'order_cart_rule') as $t) {
            Db::getInstance()->execute('DELETE FROM ' . _DB_PREFIX_ . $t . ' WHERE id_order IN (' . $list . ')');
        }
        foreach ($references as $r) {
            Db::getInstance()->execute('DELETE FROM ' . _DB_PREFIX_ . "order_payment WHERE order_reference = '" . pSQL($r) . "'");
        }
        Db::getInstance()->execute('DELETE FROM ' . _DB_PREFIX_ . 'orders WHERE id_order IN (' . $list . ')');
        Db::getInstance()->execute('DELETE FROM ' . _DB_PREFIX_ . 'message WHERE id_order IN (' . $list . ')');
    }

    if (!empty($state['tol_rules'])) {
        foreach ($state['tol_rules'] as $idRule) {
            $rule = new CartRule((int) $idRule);
            if (Validate::isLoadedObject($rule)) {
                $rule->delete();
            }
        }
        echo 'cart_rules_removed=' . nhpIdList($state['tol_rules']) . "\n";
    }
    if (isset($state['orig_round_type'])) {
        Configuration::updateValue('PS_ROUND_TYPE', (int) $state['orig_round_type']);
        echo 'ps_round_type_restored=' . (int) $state['orig_round_type'] . "\n";
    }
    if (isset($state['orig_mail_method'])) {
        Configuration::updateValue('PS_MAIL_METHOD', (int) $state['orig_mail_method']);
        echo 'ps_mail_method_restored=' . (int) $state['orig_mail_method'] . "\n";
    }

    // validateOrder decrements stock and deleting the order rows does not put
    // it back, so the probe restores what it consumed rather than leaving a
    // quiet drift for a later phase to trip over.
    foreach (array('product_a', 'product_b') as $k) {
        if (empty($state[$k]) || !isset($state['stock_before'][$k])) {
            continue;
        }
        StockAvailable::setQuantity((int) $state[$k], 0, (int) $state['stock_before'][$k], $idShop, false);
        echo 'stock_restored id_product=' . (int) $state[$k]
            . ' quantity=' . (int) $state['stock_before'][$k] . "\n";
    }

    $cartIds = array();
    foreach (array('id_cart', 'stranger_cart') as $k) {
        if (!empty($state[$k])) {
            $cartIds[] = (int) $state[$k];
        }
    }
    if (!empty($state['tol_carts'])) {
        foreach ($state['tol_carts'] as $idCartTol) {
            $cartIds[] = (int) $idCartTol;
        }
    }
    if ($cartIds) {
        $list = nhpIdList($cartIds);
        Db::getInstance()->execute('DELETE FROM ' . _DB_PREFIX_ . 'cart_product WHERE id_cart IN (' . $list . ')');
        Db::getInstance()->execute('DELETE FROM ' . _DB_PREFIX_ . 'cart WHERE id_cart IN (' . $list . ')');
    }
    echo 'carts_removed=' . nhpIdList($cartIds) . "\n";

    Db::getInstance()->execute('DELETE FROM ' . _DB_PREFIX_ . 'product_carrier
        WHERE id_product IN (' . (int) $state['product_a'] . ',' . (int) $state['product_b'] . ')
        AND id_shop = ' . $idShop);
    echo "product_carrier restrictions removed\n";

    // validateOrder decrements stock and nothing above puts it back, so the
    // residue is reported rather than hidden.
    foreach (nhpRows('SELECT id_product, quantity FROM ' . _DB_PREFIX_ . 'stock_available
        WHERE id_product IN (' . (int) $state['product_a'] . ',' . (int) $state['product_b'] . ')
        AND id_product_attribute = 0') as $s) {
        echo 'stock_after id_product=' . $s['id_product'] . ' quantity=' . $s['quantity'] . "\n";
    }

    @unlink(NHP_PROBE_STATE);
    echo "CLEANED\n";
    exit(0);
}

echo "unknown mode: " . $mode . "\n";
exit(2);
