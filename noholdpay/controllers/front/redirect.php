<?php
/**
 * The buyer arrives here from the payment step and leaves for the hosted
 * checkout. Everything in between happens once, under one lock, in one order.
 *
 * THE ORDER IS LOAD-BEARING IN THREE PLACES AND EACH ONE HAS A LOSS BEHIND IT.
 *
 * 1. The payment is created BEFORE the PrestaShop order. Creating the order is
 *    what FREEZES the quote, because the moment an order exists for a cart the
 *    front controller unsets the cookie cart and hands the buyer a fresh one, so
 *    nothing can re-denominate the basket underneath a payment in flight. That
 *    same property is why the order cannot come first: an API call that then
 *    failed would leave the buyer with a destroyed basket over a transient 500.
 *    In this order an API failure costs nothing at all, the cart is untouched
 *    and the buyer simply tries again.
 *
 * 2. Our own row is written BEFORE the API call. The reference we are about to
 *    send is on disk before anything can go wrong with sending it, so a
 *    transport failure leaves the exact string behind, and the next attempt
 *    compares against it byte for byte instead of guessing from a pattern. That
 *    is the whole basis of the conflict-recovery path.
 *
 * 3. The order reference is NOT minted here. It is passed as null and read back
 *    afterwards. Core runs its uniqueness loop only for a null reference and
 *    takes a supplied one verbatim with no re-check, the orders table indexes
 *    the reference without a unique constraint, payment rows are keyed on the
 *    reference rather than on the order, and a custom order-number module can
 *    make the generator deterministic. Two carts landing on one reference makes
 *    each order see the other's payments.
 *
 * The redirect target is the address the API returned, used VERBATIM. It is
 * never rebuilt from a hostname of ours, because a rebuilt address is one we
 * guessed and the buyer sends real money to it.
 *
 * THE COIN GROUP POSTED WITH THE FORM SELECTS. IT DOES NOT AUTHORIZE. PrestaShop
 * hands every installed module a by-reference handle on the payment option's
 * hidden inputs before the page renders, and a payment step can be posted long
 * after the page that drew it was built, so the slug that arrives here is
 * re-read from the database, scoped to this cart's shop, and the checkout is
 * refused when it does not resolve. Falling through to an unrestricted checkout
 * would offer every coin the API key allows and turn a stale form into a way
 * around the merchant's own coin policy.
 *
 * Buyer-facing sentences all come from the pure layer, in English, for the same
 * reason the verification layer's do: they are decided by rules the suite has to
 * be able to exercise, and that layer has no translator.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * @property NoHoldPay $module
 */
class NoHoldPayRedirectModuleFrontController extends ModuleFrontController
{
    /** The buyer is mid-checkout, so this page follows the shop's secure URL. */
    public $ssl = true;

    /** @var string what the buyer is told when this page refuses */
    private $buyerMessage = '';

    /** @var NoHoldPayStore|null resolved once per request */
    private $store = null;

    /**
     * The shop every setting on this request is read against.
     *
     * THE CART'S SHOP, resolved once at the top of the sequence and never
     * re-derived, because the ambient shop is a different answer and reading
     * some settings one way and some the other is what this field exists to
     * stop.
     *
     * A shop group can share carts, so a buyer can complete on one shop a cart
     * that was created on another. Core forces the PrestaShop order onto the
     * CART's shop and this module stamps its own row with the same id, so the
     * cart's shop is the one the notification will later be re-verified
     * against. Read ambiently, the credentials could resolve to a sibling
     * shop's NoHoldPay account, and the payment would then be minted on an
     * account that does not own the row - so the notification arrives, the
     * account is asked about a payment it never held, and the order is never
     * credited automatically.
     *
     * Nothing is lost by asking per shop: the configuration reader falls back
     * from shop to shop group to global, and the shop id is ignored outright
     * while multistore is switched off.
     *
     * @var int 0 until the cart has been validated, which is before any setting
     *          is read
     */
    private $idShop = 0;

    /**
     * Do the whole job, then leave.
     *
     * postProcess() rather than initContent(): this controller renders nothing,
     * and every path out of it is a redirect.
     *
     * @return void
     */
    public function postProcess()
    {
        $url = null;
        try {
            // Inside the try, not before it. This is the first call that touches
            // the module object, and a shop that handed this controller
            // something other than our module would fatal on it rather than on
            // anything the buyer could be told about.
            $this->module->armLogScrubbing();
            $url = $this->start();
        } catch (\Throwable $e) {
            // \Throwable and not \Exception. Core raises a PrestaShopException
            // from inside validateOrder for several conditions, a TypeError from
            // a core signature handed the wrong shape is an Error rather than an
            // Exception, and on a shop in debug mode a plain PHP warning arrives
            // here too because the framework promotes it to an ErrorException.
            // Letting any of them escape would hand the buyer a stack trace.
            $this->logThrowable('redirect_failed', 'The NoHoldPay checkout could not be started', $e);
            $url = null;
        }

        if (is_string($url) && $url !== '') {
            // Verbatim. See the file header.
            Tools::redirect($url);
        }

        $this->sendBuyerBack();
    }

    // -----------------------------------------------------------------------
    // The sequence
    // -----------------------------------------------------------------------

    /**
     * Everything before the lock, then the lock.
     *
     * @return string|null the address to send the buyer to
     */
    private function start()
    {
        $cart = $this->context->cart;

        if (!$this->module->active) {
            return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
        }
        if (!Validate::isLoadedObject($cart) || (int) $cart->id < 1) {
            return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
        }

        // Resolved ONCE, here, before the first setting is read, and every read
        // below goes through shopConfig() against it. See the field.
        $this->idShop = (int) $cart->id_shop;

        // The same four-part condition every payment module PrestaShop itself
        // ships uses. A buyer who changed their address in another tab can reach
        // this page with a cart that no longer has one.
        if ((int) $cart->id_customer < 1
            || (int) $cart->id_address_delivery < 1
            || (int) $cart->id_address_invoice < 1) {
            return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
        }

        // The payment step is a form, and a form can be posted after the option
        // behind it stopped being offered. Re-asking the shop is what turns that
        // into a refusal rather than into a payment the merchant never enabled.
        if (!$this->stillOffered()) {
            return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
        }

        $customer = new Customer((int) $cart->id_customer);
        if (!Validate::isLoadedObject($customer)) {
            return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
        }

        $blocker = $this->configurationBlocker();
        if ($blocker !== '') {
            NoHoldPayLog::error(
                'redirect_not_configured',
                'A buyer reached the NoHoldPay checkout on a shop that cannot take a payment yet',
                array('reason' => $blocker, 'id_cart' => (int) $cart->id)
            );

            return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
        }

        $quote = $this->quoteFor($cart);
        if ($quote === null) {
            NoHoldPayLog::error(
                'redirect_no_quote',
                'The amount to charge for this cart could not be established',
                array('id_cart' => (int) $cart->id, 'id_currency' => (int) $cart->id_currency)
            );

            return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
        }

        $minimum = $this->shopConfig(NoHoldPaySettings::KEY_MINIMUM_TOTAL);
        if (NoHoldPayCheckout::belowMinimum($quote['amount'], $minimum)) {
            return $this->refuse(NoHoldPayCheckout::BUYER_BELOW_MINIMUM);
        }

        $selection = $this->selectGroup($cart);
        if ($selection === null) {
            return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
        }

        // The group's own floor, re-asked here for the same reason the shop's
        // own floor and the offered-method test are: the payment step is a form,
        // and a form can be posted after the option behind it stopped being
        // offered to this cart.
        if ($selection['group'] !== null
            && NoHoldPayCheckout::belowMinimum($quote['amount'], $selection['group']['min_amount'])) {
            return $this->refuse(NoHoldPayCheckout::BUYER_BELOW_MINIMUM);
        }

        return $this->underCartLock($cart, $customer, $quote, $selection);
    }

    /**
     * Turn the posted selector into the coin group it names, or into nothing.
     *
     * THREE ANSWERS, and the difference between the second and the third is the
     * whole point of this method.
     *
     *   null                        refuse the checkout outright
     *   group null, slug ''         the ungrouped option, which sends no coin
     *                               list and no restriction flag
     *   group array, slug set       that group, re-read from this shop's rows
     *
     * A field that arrives ABSENT or EMPTY is the ungrouped option asking for
     * itself, and it is honoured only while the merchant has that option
     * switched on. That test is what keeps a stripped or blanked field from
     * being a way past a coin restriction: on a shop with the ungrouped option
     * off there is no unrestricted checkout to fall through to, and on a shop
     * with it on the buyer could simply have clicked it.
     *
     * A field carrying anything else is resolved against the database and
     * refused when it does not resolve, whatever the reason - unknown slug,
     * switched-off group, a row missing a field it cannot be read without. The
     * store raises rather than answering null when it cannot read at all, and
     * that raise is caught at the top of this controller, which refuses. Every
     * path out of here that is not a resolved group is a refusal.
     *
     * @param Cart $cart
     *
     * @return array|null
     */
    private function selectGroup($cart)
    {
        $posted = Tools::getValue(NoHoldPay::GROUP_FIELD, null);

        if ($posted === null || $posted === '') {
            // The CART's shop, matching the rows the lookup below is scoped to,
            // so the checkout step and this controller can never disagree about
            // whether the ungrouped option exists. A shop group can share carts,
            // so the shop being browsed and the shop that owns the cart are two
            // different answers, and the ambient one would let a sibling shop
            // authorize an unrestricted checkout on a shop whose merchant
            // switched the ungrouped option off. Nothing is lost by asking per
            // shop: the reader falls back from shop to shop group to global, and
            // the shop id is ignored outright while multistore is switched off.
            $setting = $this->shopConfig(NoHoldPaySettings::KEY_CATCH_ALL);

            if (!NoHoldPayGroups::catchAllEnabled($setting)) {
                NoHoldPayLog::error(
                    'redirect_group_unresolved',
                    'A NoHoldPay checkout named no coin group on a shop that offers no ungrouped option',
                    array('id_cart' => (int) $cart->id, 'reason' => NoHoldPayGroups::UNRESOLVED)
                );

                return null;
            }

            return array('slug' => '', 'group' => null);
        }

        // Not trimmed and not cast. A selector with a space in it is not a
        // selector this module ever wrote, and quietly repairing it would mean
        // authorizing against a value nobody sent.
        $group = is_string($posted)
            ? NoHoldPayGroups::find($this->store(), (int) $cart->id_shop, $posted)
            : null;

        if ($group === null) {
            NoHoldPayLog::error(
                'redirect_group_unresolved',
                'A NoHoldPay checkout named a coin group this shop does not offer, so it was refused',
                array('id_cart' => (int) $cart->id, 'reason' => NoHoldPayGroups::UNRESOLVED)
            );

            return null;
        }

        return array('slug' => $group['id_group'], 'group' => $group);
    }

    /**
     * Take the cart lock, do the work, release it, and only then answer.
     *
     * The lock is named on the CART and qualified with the database name. Lock
     * names are scoped to the MySQL server rather than to one database, and
     * shared hosting puts many shops on one server, so an unqualified name would
     * let one shop block a completely different shop's cart.
     *
     * The release is in a finally and the redirect happens outside this method,
     * on purpose. Tools::redirect() ends with exit, and exit does not run finally
     * blocks, so redirecting from in here would leak the lock for the life of
     * the connection.
     *
     * @param Cart     $cart
     * @param Customer $customer
     * @param array    $quote
     * @param array    $selection the resolved coin group, or the ungrouped one
     *
     * @return string|null
     */
    private function underCartLock($cart, $customer, array $quote, array $selection)
    {
        $lock = NoHoldPaySchema::lockName(NoHoldPaySchema::LOCK_SCOPE_CART, (int) $cart->id);
        if ($lock === null) {
            NoHoldPayLog::error(
                'redirect_lock_unnameable',
                'The NoHoldPay cart lock could not be named, so the checkout refused rather than run unlocked',
                array('id_cart' => (int) $cart->id)
            );

            return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
        }

        $held = false;
        try {
            $held = NoHoldPaySchema::acquireLock($lock);
        } catch (\Throwable $e) {
            $held = false;
        }

        // Never unlocked. Two requests both minting against one cart is how a
        // buyer ends up with two payable addresses for one order.
        if (!$held) {
            return $this->refuse(NoHoldPayCheckout::BUYER_BUSY);
        }

        $url = null;
        try {
            $url = $this->resolve($cart, $customer, $quote, $selection);
        } finally {
            NoHoldPaySchema::releaseLock($lock);
        }

        return $url;
    }

    /**
     * Reuse what exists, finish what was left half done, or mint.
     *
     * REUSE IS NOT SCOPED TO THE COIN GROUP, and that is a decision rather than
     * an oversight. A live payment already exists for this cart, and the only
     * way to honour a second click on a different group would be to mint a
     * second one beside it - which gives one cart two addresses a buyer can send
     * real money to, and only one of them behind an order. Handing back the
     * checkout that already exists costs the buyer a coin list they did not
     * click, and every coin on it is one this merchant approved. The row records
     * which group minted it either way.
     *
     * @param Cart     $cart
     * @param Customer $customer
     * @param array    $quote
     * @param array    $selection
     *
     * @return string|null
     */
    private function resolve($cart, $customer, array $quote, array $selection)
    {
        $store = $this->store();
        $idShop = (int) $cart->id_shop;
        $idCart = (int) $cart->id;
        $keyMode = NoHoldPayApi::keyMode($this->shopConfig(NoHoldPaySettings::KEY_API_KEY));
        $now = time();

        $rows = $store->findByCart($idShop, $idCart);
        $needsOrder = null;

        // Every row is looked at before anything is done, so a payment that is
        // already complete always wins over one that still needs an order. The
        // two can coexist: a second payment minted while the cart already had an
        // order gets a row and a live payment and no order of its own, and it is
        // the NEWER of the two, so acting on the first row that needs finishing
        // would refuse a checkout that was ready to hand back.
        foreach ($rows as $row) {
            // Two passes on purpose. The order-exists conjunct is the last one
            // the predicate checks, so asserting it in a first pass lets every
            // cheaper conjunct refuse a row without costing a query.
            if (NoHoldPayCheckout::reuseRefusal($row, $quote, $keyMode, true, $now)
                !== NoHoldPayCheckout::REFUSAL_NONE) {
                continue;
            }

            $refusal = NoHoldPayCheckout::reuseRefusal(
                $row,
                $quote,
                $keyMode,
                $this->hasLinkedOrder($row),
                $now
            );

            if ($refusal === NoHoldPayCheckout::REFUSAL_NONE) {
                return (string) $row['checkout_url'];
            }

            // Live, correctly priced, and no order names it. That is a job half
            // done rather than a reason to mint a second payment.
            if ($refusal === NoHoldPayCheckout::REFUSAL_NO_ORDER && $needsOrder === null) {
                $needsOrder = $row;
            }
        }

        if ($needsOrder !== null) {
            // Finished against THIS payment, and never followed by a mint. That
            // payment is live and payable, so minting beside it would give one
            // cart two addresses a buyer could send real money to.
            return $this->repairOrComplete($needsOrder, $cart, $customer);
        }

        return $this->mint($cart, $customer, $quote, $keyMode, $rows, $selection);
    }

    /**
     * A live payment with no order behind it. Bind the orders, or create them.
     *
     * The repair comes first and costs nothing: if the orders exist and only our
     * link rows are missing, binding them is the whole fix, and creating more
     * orders would be actively wrong.
     *
     * @param array    $row
     * @param Cart     $cart
     * @param Customer $customer
     *
     * @return string|null
     */
    private function repairOrComplete(array $row, $cart, $customer)
    {
        $idRow = (int) $row['id_nhp_payment'];
        $idCart = (int) $cart->id;
        $reference = isset($row['order_reference']) ? trim((string) $row['order_reference']) : '';

        if ($reference !== '' && $this->linkOrders($idRow, $reference, $idCart) > 0) {
            return (string) $row['checkout_url'];
        }

        return $this->completeOrder(
            $idRow,
            (string) $row['checkout_url'],
            isset($row['payment_id']) ? (string) $row['payment_id'] : '',
            $cart,
            $customer
        );
    }

    /**
     * Create the payment, then the order.
     *
     * @param Cart     $cart
     * @param Customer $customer
     * @param array    $quote
     * @param mixed    $keyMode
     * @param array    $rows
     * @param array    $selection
     *
     * @return string|null
     */
    private function mint($cart, $customer, array $quote, $keyMode, array $rows, array $selection)
    {
        $store = $this->store();
        $idShop = (int) $cart->id_shop;
        $idCart = (int) $cart->id;

        $token = $this->installToken();
        if ($token === null) {
            return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
        }

        // Read once, under the lock, and tracked locally from there. Attempts
        // and not stored rows: a create that never returns stores nothing on the
        // platform, so counting rows would leave this unbounded.
        $spent = $store->mintAttemptsForCart($idShop, $idCart);

        $api = $this->api();
        $plan = null;
        $idRow = 0;
        $payload = null;
        $from = 1;

        // Bounded twice. The cart's own budget is the outer bound and it is
        // spent across requests, and this is the bound on ONE request, so a
        // platform conflicting on every reference cannot hold the cart lock for
        // as long as it takes to walk the whole budget.
        for ($call = 0; $call < NoHoldPayCheckout::MAX_CREATE_CALLS_PER_REQUEST; ++$call) {
            if ($plan === null) {
                $plan = NoHoldPayCheckout::planMint($rows, $token, $idCart, $quote, $keyMode, $from);
                if ($plan === null) {
                    return $this->exhausted($idCart);
                }
                $from = (int) $plan['attempt'];

                $idRow = (int) $plan['id_nhp_payment'];
                if ($idRow < 1) {
                    // The row carrying the exact reference goes on disk before
                    // the call that sends it. See the file header.
                    $idRow = $store->insertIntent(array(
                        'id_shop' => $idShop,
                        'id_cart' => $idCart,
                        'order_id' => $plan['order_id'],
                        'quoted_amount' => $quote['amount'],
                        'quoted_currency' => $quote['currency'],
                        'quoted_id_currency' => $quote['id_currency'],
                        'key_mode' => (string) $keyMode,
                        // The group the FIRST attempt on this reference was
                        // made under, recorded on the row before the call that
                        // sends its coin list.
                        //
                        // Written here and never rewritten, which is a property
                        // to read rather than a promise about the buyer. A
                        // create call that fails at transport leaves this row
                        // on disk as an intent, and the buyer's next click
                        // re-points that same row at a fresh create rather than
                        // starting a new one - so if they picked a different
                        // group in between, the payment goes out with the new
                        // group's coin list against a row still naming the old
                        // one. There is no writer for the column on that path,
                        // and giving it one would be a second statement in the
                        // reuse loop for a field nothing reads back.
                        //
                        // It is a record and not a key: nothing reads it to
                        // decide anything, deleting the group later leaves the
                        // payment exactly as it was, and the only consumer is
                        // the data-subject export.
                        'id_group' => $selection['slug'] === '' ? null : $selection['slug'],
                    ));
                }

                $payload = $this->payloadFor($cart, $customer, $quote, $plan['order_id'], $selection);
                if ($payload === null) {
                    NoHoldPayLog::error(
                        'redirect_payload_refused',
                        'The NoHoldPay create-payment body could not be built for this cart',
                        array('id_cart' => $idCart)
                    );

                    return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
                }
            }

            if (!NoHoldPayCheckout::mayMint($spent) || !$store->claimMintAttempt($idRow, NoHoldPayCheckout::MAX_MINT_ATTEMPTS)) {
                return $this->exhausted($idCart);
            }
            ++$spent;

            $result = $api->createPayment($payload);

            if (!empty($result['ok'])) {
                $created = NoHoldPayCheckout::readCreated($result);
                if ($created === null) {
                    NoHoldPayLog::error(
                        'redirect_create_unreadable',
                        'NoHoldPay accepted the payment but the answer carried no usable id or checkout address',
                        array('id_cart' => $idCart)
                    );

                    return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
                }

                $store->updateIntent(
                    $idRow,
                    $created['id'],
                    $created['checkout_url'],
                    $created['expires_at'],
                    $created['status']
                );
                if ($created['expires_at'] === null) {
                    // Reuse and the standing sweep are both keyed on this
                    // column, so a payment that arrived without one can be
                    // neither handed back nor swept, and every later attempt
                    // mints afresh until the cap.
                    NoHoldPayLog::error(
                        'redirect_no_expiry',
                        'NoHoldPay returned a payment with no readable expiry, so it cannot be reused or swept',
                        array('id_cart' => $idCart)
                    );
                }

                return $this->completeOrder($idRow, $created['checkout_url'], $created['id'], $cart, $customer);
            }

            if (NoHoldPayCheckout::isOrderIdConflict($result)) {
                $adopted = $this->adopt($api, $idRow, $plan['order_id'], $quote);
                if ($adopted !== null) {
                    return $this->completeOrder($idRow, $adopted['checkout_url'], $adopted['id'], $cart, $customer);
                }

                // The platform holds a payment under that reference that this
                // shop may not adopt. Move past it rather than round it again.
                $from = (int) $plan['attempt'] + 1;
                $plan = null;
                continue;
            }

            if (NoHoldPayCheckout::shouldRetryWithoutUrls($result, $payload)) {
                // The public-host test here is a deliberate subset of the
                // platform's, which also resolves DNS. The payment still works
                // without the two links, only the automatic return does not.
                $payload = NoHoldPayCheckout::withoutReturnUrls($payload);
                NoHoldPayLog::warning(
                    'NoHoldPay refused this store address, so the payment was created without the return links',
                    array('id_cart' => $idCart)
                );
                continue;
            }

            NoHoldPayLog::error(
                'redirect_create_failed',
                'NoHoldPay refused to create a payment for this cart',
                array(
                    'id_cart' => $idCart,
                    'status' => isset($result['status']) ? (int) $result['status'] : 0,
                    'code' => isset($result['code']) ? $result['code'] : '',
                    'message' => isset($result['message']) ? $result['message'] : '',
                )
            );

            return $this->refuse(NoHoldPayCheckout::buyerErrorFor(
                isset($result['code']) ? $result['code'] : ''
            ));
        }

        // Out of calls for this request rather than out of budget for this
        // cart. The buyer is told the same thing either way, and the log is
        // what tells them apart.
        NoHoldPayLog::error(
            'redirect_calls_per_request',
            'NoHoldPay conflicted on every reference this request tried, so the checkout stopped rather than'
                . ' hold the cart while it walked the rest',
            array('id_cart' => $idCart, 'calls' => NoHoldPayCheckout::MAX_CREATE_CALLS_PER_REQUEST)
        );

        return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
    }

    /**
     * Ask the platform for the payment already holding this reference.
     *
     * The stored row is re-read rather than carried in, because the reference
     * that has to be matched is the one on disk. That is the ownership proof:
     * the search is a substring match across several fields and can return a
     * payment that merely looks like one of ours.
     *
     * @param NoHoldPayApi $api
     * @param int          $idRow
     * @param string       $orderId
     * @param array        $quote
     *
     * @return array|null id, checkout_url, expires_at, status
     */
    private function adopt($api, $idRow, $orderId, array $quote)
    {
        $result = $api->searchPayments($orderId);
        if (empty($result['ok']) || !isset($result['data']) || !is_array($result['data'])) {
            return null;
        }

        $row = $this->store()->findById($idRow);
        if ($row === null) {
            return null;
        }

        $candidate = NoHoldPayCheckout::pickAdoptable($result['data'], $row, $quote, time());
        if ($candidate === null) {
            return null;
        }

        $payment = NoHoldPayCheckout::readPayment($candidate);
        if ($payment === null) {
            return null;
        }

        $this->store()->updateIntent(
            $idRow,
            $payment['id'],
            $payment['checkout_url'],
            $payment['expires_at'],
            $payment['status']
        );

        return $payment;
    }

    // -----------------------------------------------------------------------
    // The order
    // -----------------------------------------------------------------------

    /**
     * Create the PrestaShop order for a payment that already exists.
     *
     * The reference is stored BEFORE the links are written. If the process dies
     * between the two, the stored reference is what lets a later attempt find
     * the orders and bind them, and without it those orders would be orphans no
     * webhook could ever settle.
     *
     * A payment nobody can bind to an order is deliberately NOT handed to the
     * buyer. Sending them to pay it would take real money for an order the
     * settle path cannot find, and refusing leaves the payment live so the next
     * attempt finishes the job.
     *
     * @param int      $idRow
     * @param string   $checkoutUrl
     * @param string   $paymentId
     * @param Cart     $cart
     * @param Customer $customer
     *
     * @return string|null
     */
    private function completeOrder($idRow, $checkoutUrl, $paymentId, $cart, $customer)
    {
        $idCart = (int) $cart->id;

        // Asked before core is, because core answers this one by ending the
        // request outright on PrestaShop 8 and by raising on PrestaShop 9.
        if ($cart->orderExists()) {
            NoHoldPayLog::error(
                'redirect_order_already_placed',
                'This cart already has an order that no NoHoldPay payment names, so the checkout refused',
                array('id_cart' => $idCart, 'id_nhp_payment' => (int) $idRow)
            );

            return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
        }

        $this->module->validateOrder(
            $idCart,
            $this->awaitingStateId(),
            0,
            NoHoldPayCheckout::paymentMethodName($this->module->displayName),
            null,
            array('{nhp_payment_id}' => (string) $paymentId),
            // Never a currency of our own. Anything but null produces an order
            // denominated in the cart's currency, labelled with another, and
            // stamped with that other's conversion rate, with nothing actually
            // converting.
            null,
            false,
            $cart->secure_key,
            null,
            // Minted by core, never by us. See the file header.
            null
        );

        $reference = is_string($this->module->currentOrderReference)
            ? trim($this->module->currentOrderReference)
            : '';

        if ($reference !== '') {
            $this->store()->setOrderReference($idRow, $reference);
        }

        if ($this->linkOrders($idRow, $reference, $idCart) < 1) {
            NoHoldPayLog::error(
                'redirect_order_not_linked',
                'A NoHoldPay payment was created but no order could be bound to it, so the buyer was not sent to pay',
                array(
                    'id_cart' => $idCart,
                    'id_nhp_payment' => (int) $idRow,
                    'order_reference' => $reference,
                )
            );

            return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
        }

        return (string) $checkoutUrl;
    }

    /**
     * Bind every order this cart produced to this payment.
     *
     * ONE CART CAN BE SEVERAL ORDERS. Core loops the package list by address and
     * package and creates one order per package under a single shared reference,
     * so a two-carrier cart is enough to produce two, and the property that
     * captures the last one created captures only that one. Every order is bound
     * here or the settle path credits some of them and not others.
     *
     * The read is master-only with the query cache off. Core's own helper for
     * this reads through a replica handle with the cache on, and an order
     * created moments ago in this same request is exactly what a replica can be
     * behind on.
     *
     * @param int    $idRow
     * @param string $reference
     * @param int    $idCart
     *
     * @return int how many orders were bound
     */
    private function linkOrders($idRow, $reference, $idCart)
    {
        $reference = trim((string) $reference);
        $idCart = (int) $idCart;
        if ($reference === '' || $idCart < 1) {
            return 0;
        }

        $rows = $this->ordersForReference($reference, $idCart);
        $ids = NoHoldPayCheckout::filterOrdersForCart($rows, $idCart);
        if ($ids === array()) {
            return 0;
        }

        $store = $this->store();
        foreach ($ids as $idOrder) {
            $store->linkOrder((int) $idRow, $idOrder);
        }

        $mine = array();
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['id_order']) && in_array((int) $row['id_order'], $ids, true)) {
                $mine[] = $row;
            }
        }

        $drift = NoHoldPayCheckout::stateDrift($mine, $this->awaitingStateId());
        if ($drift !== array()) {
            // Not an error to raise at the buyer. The order exists and the
            // payment is live. It is recorded loudly because a back-order
            // configuration, or a third-party module rewriting the status we
            // asked for, leaves those orders somewhere a sweep keyed on our own
            // status would never look again.
            NoHoldPayLog::error(
                'redirect_order_state_drift',
                'PrestaShop left one or more of these orders in a status other than the NoHoldPay awaiting status',
                array(
                    'id_cart' => $idCart,
                    'id_nhp_payment' => (int) $idRow,
                    'orders' => implode(',', $drift),
                )
            );
        }

        return count($ids);
    }

    /**
     * The orders carrying this reference for this cart.
     *
     * The cart is in the statement rather than only in the filter afterwards.
     * The reference column is indexed without a unique constraint, so two carts
     * can collide on one reference, and a payment that adopted a stranger's
     * order would move that order's status on every later event.
     *
     * @param string $reference
     * @param int    $idCart
     *
     * @return array
     */
    private function ordersForReference($reference, $idCart)
    {
        try {
            $sql = 'SELECT `id_order`, `id_cart`, `current_state` FROM `' . _DB_PREFIX_ . 'orders`'
                . " WHERE `reference` = '" . pSQL((string) $reference) . "' AND `id_cart` = " . (int) $idCart;

            $rows = Db::getInstance(true)->executeS($sql, true, false);
        } catch (\Throwable $e) {
            return array();
        }

        return is_array($rows) ? $rows : array();
    }

    /**
     * Does any order already name this payment row?
     *
     * @param array $row
     *
     * @return bool
     */
    private function hasLinkedOrder(array $row)
    {
        $idRow = isset($row['id_nhp_payment']) ? (int) $row['id_nhp_payment'] : 0;
        if ($idRow < 1) {
            return false;
        }

        return $this->store()->ordersForPayment($idRow) !== array();
    }

    // -----------------------------------------------------------------------
    // Facts about this shop
    // -----------------------------------------------------------------------

    /**
     * What stops this shop taking a payment at all, in one word, or ''.
     *
     * The webhook secret is in here because without it a confirmed payment could
     * never be credited. Taking money this shop has no way to record is worse
     * than not offering the method.
     *
     * @return string
     */
    private function configurationBlocker()
    {
        if (NoHoldPayApi::keyMode($this->shopConfig(NoHoldPaySettings::KEY_API_KEY)) === null) {
            return 'no_api_key';
        }
        if (trim($this->shopConfig(NoHoldPaySettings::KEY_WEBHOOK_SECRET)) === '') {
            return 'no_webhook_secret';
        }
        if ($this->awaitingStateId() < 1) {
            return 'no_awaiting_status';
        }

        // Everything past this point writes. A structure that cannot be proven
        // current is refused rather than written to: the duplicate-credit guard
        // is an index, and an index nobody verified is one that may not exist.
        $schema = NoHoldPaySchema::isCurrent(null, true);
        if (empty($schema['ok'])) {
            return 'schema_unverified';
        }

        return '';
    }

    /**
     * The figure this cart is charged.
     *
     * The total is the shop's own, rounded at the shop's own computing
     * precision, and the currency is the CART's rather than the ambient one. A
     * buyer with a currency switcher open in another tab has an ambient currency
     * that is not the one this cart is denominated in.
     *
     * @param Cart $cart
     *
     * @return array|null
     */
    private function quoteFor($cart)
    {
        $currency = new Currency((int) $cart->id_currency);
        if (!Validate::isLoadedObject($currency)) {
            return null;
        }

        $total = Tools::ps_round(
            (float) $cart->getOrderTotal(true, Cart::BOTH),
            Context::getContext()->getComputingPrecision()
        );

        return NoHoldPayCheckout::quote($total, $currency->iso_code, (int) $cart->id_currency);
    }

    /**
     * The create-payment body for this cart.
     *
     * THE COIN LIST COMES FROM THE RESOLVED ROW AND FROM NOWHERE ELSE. What a
     * restricted group and an unrestricted one contribute is decided in one
     * place, by the group layer, because the two are NOT the same list: a
     * restricted group sends every coin it holds plus the restriction flag,
     * while an unrestricted one sends its default coin alone, since without the
     * flag the list only decides which coin the hosted checkout opens on. The
     * ungrouped option sends neither, which is the only way to say "every coin
     * this key allows".
     *
     * @param Cart     $cart
     * @param Customer $customer
     * @param array    $quote
     * @param string   $orderId
     * @param array    $selection
     *
     * @return array|null
     */
    private function payloadFor($cart, $customer, array $quote, $orderId, array $selection)
    {
        $idCart = (int) $cart->id;

        $wanted = $selection['group'] === null
            ? array('accepted_tokens' => array(), 'restrict_to_accepted' => false)
            : NoHoldPayGroups::requestTokens($selection['group']);

        return NoHoldPayCheckout::buildPayload(array(
            'amount' => $quote['amount'],
            'currency' => $quote['currency'],
            'order_id' => $orderId,
            'accepted_tokens' => $wanted['accepted_tokens'],
            // The payload builder sends this flag only alongside a non-empty
            // list. The platform refuses the flag with an empty set and that
            // refusal fails the whole create call rather than dropping the flag.
            'restrict' => $wanted['restrict_to_accepted'],
            'description' => NoHoldPayCheckout::description($this->shopName(), $idCart),
            'customer_email' => isset($customer->email) ? (string) $customer->email : '',
            // Attribution data and never an authenticated fact. The payment is
            // minted from the shop's server, so the buyer's address only exists
            // in a forwarded header on a proxied store, and those are
            // caller-controlled.
            'customer_ip' => (string) NoHoldPayUrl::buyerIp($_SERVER),
            'success_url' => $this->returnUrl($cart),
            'cancel_url' => $this->returnUrl($cart),
        ));
    }

    /**
     * Where the hosted checkout sends the buyer back to.
     *
     * Both outcomes land on the same page, and that is not laziness. By the time
     * the buyer is on the hosted checkout their order exists, so the honest
     * thing to show them either way is that order and its current status. There
     * is nothing for a cancel to undo.
     *
     * It goes through this module's own confirm controller rather than straight
     * at the confirmation page, for two reasons that both cost a buyer their
     * confirmation otherwise. That controller stamps id_module into the forward,
     * which PrestaShop 8 reads off the URL and PrestaShop 9 derives, so the link
     * a buyer holds cannot silently work on one major and not the other. And it
     * answers the case where no order was ever created by sending the buyer to
     * their order history instead of to whichever not-found page the shop's
     * major produces.
     *
     * The key is the CART's secure key rather than the customer's, because that
     * is the one core stamps onto the order when a payment module supplies it,
     * and it is the one the confirmation page compares against.
     *
     * @param Cart $cart
     *
     * @return string '' when it could not be built
     */
    private function returnUrl($cart)
    {
        try {
            return (string) $this->context->link->getModuleLink(
                $this->module->name,
                'confirm',
                array(
                    'id_cart' => (int) $cart->id,
                    'key' => isset($cart->secure_key) ? (string) $cart->secure_key : '',
                ),
                true
            );
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * The shop name the payment description carries.
     *
     * Per shop like everything else on this request, because the name is a
     * per-shop core setting and a shop group can share carts. A description
     * naming the shop the buyer happened to be browsing rather than the one
     * that will hold their order is a description that helps nobody reconcile.
     *
     * @return string
     */
    private function shopName()
    {
        return $this->shopConfig('PS_SHOP_NAME');
    }

    /**
     * @return int 0 when it cannot be resolved
     */
    private function awaitingStateId()
    {
        $states = new NoHoldPayStates($this->module->name);

        return $states->resolve(NoHoldPayStates::AWAITING);
    }

    /**
     * Is this module still an offered payment method for this cart?
     *
     * @return bool
     */
    private function stillOffered()
    {
        try {
            $modules = Module::getPaymentModules();
        } catch (\Throwable $e) {
            return false;
        }
        if (!is_array($modules)) {
            return false;
        }

        foreach ($modules as $module) {
            if (is_array($module) && isset($module['name']) && $module['name'] === $this->module->name) {
                return true;
            }
        }

        return false;
    }

    /**
     * The token that makes a reference unique across installs.
     *
     * Two shops sharing one API key both number a cart 42, so without it one
     * shop's conflict recovery would adopt the other shop's payment.
     *
     * It is minted at install. Minting it here as well is a repair for the shop
     * that lost the row, not the normal path: two carts racing to mint would
     * write different tokens, and the loser's references simply move to a new
     * family, which costs one wasted attempt and no money.
     *
     * @return string|null null when the platform has no usable randomness
     */
    private function installToken()
    {
        $token = Configuration::getGlobalValue(NoHoldPaySettings::KEY_INSTALL_TOKEN);
        if (NoHoldPayCheckout::isInstallToken($token)) {
            return $token;
        }

        $minted = null;
        try {
            $minted = NoHoldPayCheckout::installTokenFromBytes(
                random_bytes(NoHoldPayCheckout::INSTALL_TOKEN_BYTES)
            );
        } catch (\Throwable $e) {
            $minted = null;
        }

        if ($minted === null) {
            NoHoldPayLog::error(
                'redirect_no_install_token',
                'This server has no usable source of randomness, so no NoHoldPay reference could be minted',
                array()
            );

            return null;
        }

        NoHoldPayLog::warning(
            'The NoHoldPay install token was missing and has been minted again',
            array()
        );
        Configuration::updateGlobalValue(NoHoldPaySettings::KEY_INSTALL_TOKEN, $minted);

        return $minted;
    }

    /**
     * The API client this checkout mints through.
     *
     * The endpoint goes through the settings layer's own reader rather than
     * straight into the client, which is what every OTHER reader of this key
     * already does. The two are not the same rule: the client accepts plain
     * http to any host, and the settings layer allows it only to a host that is
     * not public. A stored endpoint that is a mistyped plain-http address is
     * meant to be ignored in favour of the shipped one, the self-check panel
     * tells the merchant in so many words that it is, and this is the one path
     * that mints payments and so sends the live key most often.
     *
     * @return NoHoldPayApi
     */
    private function api()
    {
        return new NoHoldPayApi(
            NoHoldPaySettings::normaliseApiBase($this->shopConfig(NoHoldPaySettings::KEY_API_BASE)),
            $this->shopConfig(NoHoldPaySettings::KEY_API_KEY),
            'noholdpay-prestashop/' . $this->module->version . ' PrestaShop/' . _PS_VERSION_
        );
    }

    /**
     * One setting, read against the shop that owns this cart.
     *
     * The ONE reader every per-shop setting on this request goes through. See
     * the idShop field for why a second, ambient form of the same read is the
     * defect this replaces.
     *
     * A shop id of zero falls back to the ambient read, which is what happens
     * on a request that refused before the cart was validated. Nothing on that
     * path reads a setting, and answering the ambient value is closer to the
     * truth than answering nothing.
     *
     * @param string $key
     *
     * @return string '' when it cannot be read, which every caller already
     *                treats the same way as a key nobody ever wrote
     */
    private function shopConfig($key)
    {
        try {
            $value = $this->idShop > 0
                ? Configuration::get($key, null, null, $this->idShop)
                : Configuration::get($key);
        } catch (\Throwable $e) {
            return '';
        }

        return is_string($value) ? $value : '';
    }

    /**
     * @return NoHoldPayStore
     */
    private function store()
    {
        if ($this->store === null) {
            $this->store = new NoHoldPayStore(new NoHoldPayStoreDb());
        }

        return $this->store;
    }

    // -----------------------------------------------------------------------
    // Refusing
    // -----------------------------------------------------------------------

    /**
     * @param int $idCart
     *
     * @return null
     */
    private function exhausted($idCart)
    {
        NoHoldPayLog::error(
            'redirect_mint_cap',
            'This cart has reached the NoHoldPay checkout attempt limit',
            array('id_cart' => (int) $idCart, 'limit' => NoHoldPayCheckout::MAX_MINT_ATTEMPTS)
        );

        return $this->refuse(NoHoldPayCheckout::BUYER_UNAVAILABLE);
    }

    /**
     * @param string $message what the buyer is told
     *
     * @return null so callers can return it directly
     */
    private function refuse($message)
    {
        $this->buyerMessage = (string) $message;

        return null;
    }

    /**
     * @param string     $failureClass
     * @param string     $what
     * @param \Throwable $e
     *
     * @return void
     */
    private function logThrowable($failureClass, $what, $e)
    {
        try {
            NoHoldPayLog::error($failureClass, $what, array(
                'exception' => get_class($e),
                'reason' => $e->getMessage(),
                'where' => basename($e->getFile()) . ':' . $e->getLine(),
            ));
        } catch (\Throwable $ignored) {
            // Logging is never allowed to be the thing that breaks a checkout.
            return;
        }
    }

    /**
     * Put the buyer back on the checkout with one neutral sentence.
     *
     * @return void it does not return
     */
    private function sendBuyerBack()
    {
        $message = $this->buyerMessage !== ''
            ? $this->buyerMessage
            : NoHoldPayCheckout::buyerErrorFor('');

        $this->errors[] = $message;

        $target = 'index.php?controller=order';
        try {
            $built = $this->context->link->getPageLink('order', true);
            if (is_string($built) && $built !== '') {
                $target = $built;
            }
        } catch (\Throwable $e) {
            $target = 'index.php?controller=order';
        }

        $this->redirectWithNotifications($target);
    }
}
