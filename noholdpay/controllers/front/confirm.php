<?php
/**
 * Where the hosted checkout sends the buyer back to.
 *
 * It renders nothing. It proves the request names a cart that carries the key
 * for that cart, works out whether there is an order to show, and forwards to
 * PrestaShop's own order-confirmation page.
 *
 * THREE THINGS HERE ARE LOAD-BEARING.
 *
 * 1. id_module is put in the forward by this controller, from this module's own
 *    id. PrestaShop 8 reads it straight off the URL and sends the buyer to their
 *    order history without it, while PrestaShop 9 derives it from the order and
 *    ignores it. Omitting it works on one major and not the other, and the one
 *    it breaks is the one where the buyer sees no confirmation and no "waiting
 *    for confirmations" panel at all.
 *
 * 2. Nothing about the destination comes from the request. The only address this
 *    controller ever sends anyone to is a page link it builds itself, so a
 *    parameter naming somewhere else is simply not read. A payment return page
 *    is exactly where an open redirect would be worth having.
 *
 * 3. Both outcomes of the hosted checkout land here, success and cancel alike.
 *    By the time a buyer is on that checkout their order exists, so the honest
 *    thing to show either way is that order and where its payment has got to.
 *    There is nothing for a cancel to undo.
 *
 * The two parameters are read straight out of the query string rather than
 * through PrestaShop's reader, which merges POST over GET. A buyer returning
 * from a payment page arrives with a GET, and a value that could be overridden
 * by a posted field of the same name is not the value the link carried.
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
class NoHoldPayConfirmModuleFrontController extends ModuleFrontController
{
    /**
     * No sign-in is demanded.
     *
     * A buyer can finish a hosted checkout in a different browser from the one
     * that placed the order, and a guest has no account to sign in to at all.
     * The cart's own secure key is what proves this request may see the order,
     * which is the same proof PrestaShop's confirmation page itself uses.
     */
    public $auth = false;

    /** The buyer is returning from a payment page, so this follows the shop's secure URL. */
    public $ssl = true;

    /** @var NoHoldPayStore|null resolved once per request */
    private $storeInstance = null;

    /**
     * @return void it does not return - every path ends in a redirect
     */
    public function postProcess()
    {
        $target = null;

        try {
            $this->module->armLogScrubbing();
            $target = $this->resolve();
        } catch (\Throwable $e) {
            // \Throwable and not \Exception. A core signature handed the wrong
            // shape raises an Error, and on a shop in debug mode a plain PHP
            // warning arrives here too because the framework promotes it. Either
            // one escaping would hand a buyer a stack trace on the page that is
            // meant to reassure them.
            $this->logThrowable('confirm_failed', 'The NoHoldPay return page could not be resolved', $e);
            $target = null;
        }

        if (is_string($target) && $target !== '') {
            Tools::redirect($target);
        }

        Tools::redirect($this->historyUrl());
    }

    /**
     * @return string|null the address to send the buyer to
     */
    private function resolve()
    {
        $idCart = NoHoldPaySurfaces::requestId($this->queryValue('id_cart'));
        $key = NoHoldPaySurfaces::confirmKey($this->queryValue('key'));

        $cart = new Cart($idCart);
        if (!Validate::isLoadedObject($cart)) {
            return null;
        }

        $refusal = NoHoldPaySurfaces::confirmRefusal(
            $idCart,
            $key,
            isset($cart->secure_key) ? $cart->secure_key : ''
        );
        if ($refusal !== NoHoldPaySurfaces::CONFIRM_OK) {
            // Deliberately quiet. A buyer who followed a stale link, and a
            // scanner walking cart ids, produce the same refusal, and neither is
            // worth a log entry on a public page. What both get is the neutral
            // order history, which tells them nothing they did not already know.
            return null;
        }

        // An order-confirmation page with no order behind it answers a
        // not-found page on PrestaShop 9 and the order history on PrestaShop 8,
        // so a buyer whose order was never created is sent to their history
        // rather than to whichever of those this shop happens to produce.
        //
        // A lookup that could not answer is NOT read as "no order". It forwards
        // anyway and lets the confirmation page decide, because the one thing
        // this controller must not do is hide a real order behind a database
        // hiccup.
        if ($this->ordersFor($cart) === 0) {
            return null;
        }

        return $this->confirmationUrl($cart);
    }

    /**
     * How many orders this module recorded for the cart.
     *
     * @param Cart $cart
     *
     * @return int -1 when it could not be established, which the caller treats
     *             as "do not know" rather than as "none"
     */
    private function ordersFor($cart)
    {
        try {
            $rows = $this->store()->findByCart((int) $cart->id_shop, (int) $cart->id);

            $orders = 0;
            foreach ($rows as $row) {
                if (!isset($row['id_nhp_payment'])) {
                    continue;
                }
                $orders += count($this->store()->ordersForPayment((int) $row['id_nhp_payment']));
            }

            return $orders;
        } catch (\Throwable $e) {
            return -1;
        }
    }

    /**
     * @param Cart $cart
     *
     * @return string '' when it could not be built
     */
    private function confirmationUrl($cart)
    {
        try {
            return (string) $this->context->link->getPageLink(
                'order-confirmation',
                true,
                null,
                array(
                    'id_cart' => (int) $cart->id,
                    // From this module's own id, never from the request. See the
                    // file header for why it is here at all.
                    'id_module' => (int) $this->module->id,
                    // The CART's key rather than the customer's. That is the one
                    // core stamps onto an order a payment module created, and
                    // the one the confirmation page compares against.
                    'key' => isset($cart->secure_key) ? (string) $cart->secure_key : '',
                )
            );
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * @return string
     */
    private function historyUrl()
    {
        try {
            $url = $this->context->link->getPageLink('history', true);
            if (is_string($url) && $url !== '') {
                return $url;
            }
        } catch (\Throwable $e) {
            return 'index.php?controller=history';
        }

        return 'index.php?controller=history';
    }

    /**
     * One query-string value, or null.
     *
     * @param string $key
     *
     * @return string|null
     */
    private function queryValue($key)
    {
        if (!isset($_GET[$key]) || !is_string($_GET[$key])) {
            return null;
        }

        return $_GET[$key];
    }

    /**
     * @return NoHoldPayStore
     */
    private function store()
    {
        if ($this->storeInstance === null) {
            $this->storeInstance = new NoHoldPayStore(new NoHoldPayStoreDb());
        }

        return $this->storeInstance;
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
            // Logging is never allowed to be the thing that breaks a page.
            return;
        }
    }
}
