<?php
/**
 * NoHoldPay for PrestaShop - the module class.
 *
 * Accept cryptocurrency payments straight into the merchant's own wallet.
 * NoHoldPay never holds the funds, so there is no custodian to fail.
 *
 * FOUR THINGS IN THIS FILE ARE LOAD-BEARING AND NOT OBVIOUS.
 *
 * 1. It extends PaymentModule, not Module. PaymentModule::install() seeds the
 *    module_currency, module_country and module_carrier restriction rows, and
 *    without those rows the module never appears in Payment Preferences no
 *    matter what else is correct. The $currencies and $currencies_mode
 *    properties are read by that install(), which is why they are set before
 *    parent::__construct() rather than anywhere more convenient.
 *
 * 2. Every constructor property is a LITERAL assigned by a top-level
 *    $this->x = ... directly inside __construct(). PrestaShop 9 reads these
 *    with a static parser that does not execute the file: only top-level
 *    assignments are seen, and only literals, const fetches, array literals and
 *    calls named exactly trans or l yield a value. An assignment inside an if
 *    is invisible, and a computed one comes back empty.
 *
 * 3. The version is plain three-part semver. The module table stores it in a
 *    VARCHAR(8) and a default MySQL install runs with sql_mode empty, so a
 *    pre-release suffix is TRUNCATED silently, after which the shop believes an
 *    upgrade is pending on every single request.
 *
 * 4. Nothing merchant-supplied reaches HTML without being escaped at the sink
 *    in this file's own templates. Module::trans() escapes on PrestaShop 8 and
 *    does NOT on PrestaShop 9 - same signature, opposite behaviour, no notice
 *    on either side - so authored copy here stays free of ampersands and angle
 *    brackets, which is the only way the two majors cannot diverge on it, and a
 *    trans() result is never wrapped in an escaper.
 *
 * There is no refund entry point, no capture and no subscription hook anywhere
 * in this module. That absence is the safety property. A stub that returned
 * success would be a lie about money.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

// Named one by one rather than globbed. A glob would also pick up the
// conventional index.php directory stub, which sends a redirect and calls exit,
// and it would silently start loading any file that happened to land in the
// directory. Load order is not significant - every cross-class reference here
// is resolved at call time - but the list is written in dependency order so a
// reader can follow it.
require_once __DIR__ . '/lib/Money.php';
require_once __DIR__ . '/lib/Api.php';
require_once __DIR__ . '/lib/Url.php';
require_once __DIR__ . '/lib/Webhook.php';
require_once __DIR__ . '/lib/Events.php';
require_once __DIR__ . '/lib/Verify.php';
require_once __DIR__ . '/lib/Credit.php';
require_once __DIR__ . '/lib/Log.php';
require_once __DIR__ . '/lib/Schema.php';
require_once __DIR__ . '/lib/Store.php';
require_once __DIR__ . '/lib/Settle.php';
require_once __DIR__ . '/lib/States.php';
require_once __DIR__ . '/lib/Settings.php';
require_once __DIR__ . '/lib/SelfCheck.php';
require_once __DIR__ . '/lib/Checkout.php';
require_once __DIR__ . '/lib/Groups.php';
require_once __DIR__ . '/lib/Surfaces.php';
require_once __DIR__ . '/lib/Failures.php';
require_once __DIR__ . '/lib/Probe.php';
require_once __DIR__ . '/lib/Reconcile.php';
require_once __DIR__ . '/lib/Gdpr.php';

// The ONE namespaced core class this module touches, and the reason it is
// imported rather than written out at the call site is that a mistake here is
// silent. Every other PrestaShop class a module uses lives in the global
// namespace, so a file like this one reads as though there were no namespaces at
// all - and a bare "new PaymentOption()" then raises "class not found", which the
// checkout hook catches and answers with an empty list, which core reads as this
// module declining to offer a payment method. The failure looks exactly like a
// shop that is not configured yet. Its path and its class name are identical on
// 8.0.5, 8.2.7 and 9.1.4.
use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

class NoHoldPay extends PaymentModule
{
    /**
     * Decimal places to fall back on when a quote's currency cannot be read.
     *
     * Two, because every fiat currency this platform quotes in shows at least
     * two and a padded figure is never misread. Falling back to the canonical
     * form instead is what printed "18.9 EUR" beside an 18.90 EUR order.
     */
    const FIAT_DECIMALS = 2;

    /** The POST marker the settings form carries. */
    const SUBMIT_SETTINGS = 'submitNoHoldPaySettings';

    /** The POST marker the Test connection button carries. */
    const ACTION_TEST_CONNECTION = 'test_connection';

    /** The POST marker the Re-verify button on an order carries. */
    const ACTION_REVERIFY = 'reverify';

    /** The POST marker the Test webhook URL button carries. */
    const ACTION_TEST_WEBHOOK = 'test_webhook';

    /** The POST marker that adds or edits one coin group. */
    const ACTION_GROUP_SAVE = 'group_save';

    /** The POST marker that deletes one coin group. */
    const ACTION_GROUP_DELETE = 'group_delete';

    /** The POST marker that switches one coin group on or off. */
    const ACTION_GROUP_TOGGLE = 'group_toggle';

    /** The POST marker that rewrites the order the groups are shown in. */
    const ACTION_GROUP_ORDER = 'group_order';

    /**
     * The hidden field the checkout posts to name which coin group was picked.
     *
     * THE SLUG SELECTS AND THE DATABASE AUTHORIZES. PrestaShop hands every
     * installed module a by-reference handle on this option's inputs before the
     * page renders, so whatever comes back in this field is a selector and never
     * a permission. The redirect controller re-reads the row, shop-scoped, and
     * refuses the checkout when it does not resolve.
     *
     * An EMPTY value is the ungrouped option asking for itself, which is why the
     * ungrouped option carries the field too. It is honoured only while that
     * option is switched on, so a field that was stripped or blanked cannot
     * reach a wider coin set than the shop already offers on its own checkout.
     */
    const GROUP_FIELD = 'nhp_group';

    /**
     * The fields the coin-group builder posts.
     *
     * Named as constants rather than written out twice, because the template
     * and the handler have to agree on every one of them and a typo in either
     * half is a field that silently arrives empty - which, for the two flags,
     * would read as a deliberate off.
     */
    const FIELD_GROUP_ID = 'nhp_g_id';
    const FIELD_GROUP_NAME = 'nhp_g_name';
    const FIELD_GROUP_DESCRIPTION = 'nhp_g_description';
    const FIELD_GROUP_LOGO = 'nhp_g_logo';
    const FIELD_GROUP_TOKENS = 'nhp_g_tokens';
    const FIELD_GROUP_DEFAULT = 'nhp_g_default';
    const FIELD_GROUP_MINIMUM = 'nhp_g_min';
    const FIELD_GROUP_RESTRICT = 'nhp_g_restrict';
    const FIELD_GROUP_ENABLED = 'nhp_g_enabled';
    const FIELD_GROUP_ORDER = 'nhp_g_order';

    /**
     * How many slugs one reorder request may carry.
     *
     * The list is rebuilt in the browser from what is on screen, so a request
     * larger than this is not a merchant with a lot of groups, it is something
     * else, and each element costs a read and a write.
     */
    const GROUP_ORDER_MAX = 200;

    /** How many times a new group will try for an id nothing else holds. */
    const GROUP_SLUG_ATTEMPTS = 5;

    /** Bytes of randomness behind a new group id. */
    const GROUP_SLUG_BYTES = 4;

    /** Name of the page-token field the AJAX call must echo back. */
    const TOKEN_FIELD = 'nhp_token';

    /** Name of the field naming which AJAX action is wanted. */
    const ACTION_FIELD = 'nhp_action';

    /** Name of the field carrying the order a back-office action acts on. */
    const ORDER_FIELD = 'nhp_id_order';

    /**
     * How many delivery rows the back-office panel shows.
     *
     * Bounded because a payment that went through a full retry ladder carries a
     * row per envelope, and rendering all of them buries the last few that
     * matter.
     */
    const DELIVERY_HISTORY_MAX = 12;

    /**
     * How many payments one opportunistic maintenance pass may examine.
     *
     * Small on purpose. This runs inside a request somebody else started - a
     * merchant opening this page, or a payment notification being credited - and
     * a backlog is meant to drain over several passes rather than in one page
     * load. The pass has its own hard ceiling as well, so this is a preference
     * and not the guarantee.
     */
    const MAINTENANCE_BATCH = 5;

    /**
     * Wall-clock seconds one pass may spend starting further payments.
     *
     * NOT the ceiling on how long a page can grow by. The budget is tested
     * before each payment and cannot interrupt a request already in flight, so
     * the honest ceiling is this plus one API client timeout. That is the number
     * to quote when someone asks.
     */
    const MAINTENANCE_BUDGET_SECONDS = 5;

    /**
     * How many rows the pass may choose from.
     *
     * Larger than the batch, because the database orders by creation time while
     * the pass orders by the latest stamp a row carries, and the two disagree on
     * rows that have been retried. A pool several times the batch gives the pass
     * something to choose between without reading a whole backlog into memory.
     */
    const MAINTENANCE_POOL = 40;

    /**
     * Seconds the self-request behind the Test webhook URL button may take.
     *
     * Short. It runs while an employee waits on a button, and the question it
     * answers - did anything at all reply - does not get a better answer from
     * waiting longer.
     */
    const WEBHOOK_PROBE_TIMEOUT = 8;

    /** Seconds the same request may spend only on connecting. */
    const WEBHOOK_PROBE_CONNECT_TIMEOUT = 4;

    /**
     * Longest body the self-request will read.
     *
     * The health probe answers a couple of hundred bytes. Anything larger is a
     * page, and a page is already a failure verdict, so there is no reason to
     * pull a whole theme into memory to reach it.
     */
    const WEBHOOK_PROBE_MAX_BODY = 65536;

    /**
     * Has a failure in the checkout hook already been recorded this request?
     *
     * The hook fires on every render of every checkout step, so a shop where it
     * throws would otherwise write a log row several times per page view.
     *
     * @var bool
     */
    private $optionsFailureLogged = false;

    /**
     * The same, for the debug note naming why the method was withdrawn.
     *
     * A separate flag rather than a shared one: a cart that was refused and then
     * threw has two different things to say, and one flag would silence the
     * second.
     *
     * @var bool
     */
    private $optionsRefusalLogged = false;

    /**
     * Every stylesheet, script and image this module writes an address for.
     *
     * The list is what assetVersion() stats. A file linked from a template but
     * missing from here would still be served, and would still be served STALE
     * after it changed, so anything added to views/css or views/js belongs in
     * this list on the same day.
     *
     * @var array
     */
    private static $linkedAssets = array(
        'views/css/admin.css',
        'views/css/front.css',
        'views/js/admin.js',
        'views/js/admin-groups.js',
        'views/js/admin-order.js',
        'views/img/nhp-wordmark.svg',
        'views/img/nhp-option-badge.svg',
    );

    /** @var string|null the stamp, worked out once per request */
    private $assetVersionCache = null;

    /**
     * Has the checkout stylesheet been emitted with an option yet?
     *
     * The link rides the first option's additional information, and a shop with
     * four coin groups builds four options. One stylesheet is the whole point,
     * so the second option onwards carries none.
     *
     * Reset at the top of every hookPaymentOptions call rather than left to
     * last the request. See the reason written there.
     *
     * @var bool
     */
    private $checkoutCssEmitted = false;

    /** @var NoHoldPayStore|null resolved once per request */
    private $storeInstance = null;

    /** @var NoHoldPayOrderGateway|null resolved once per request */
    private $gatewayInstance = null;

    /** @var NoHoldPaySettle|null armed once per request, and read after a throw */
    private $settleInstance = null;

    /**
     * Has the shop state row been read this request?
     *
     * A separate flag rather than a null check on the row itself, because null
     * is a real answer here - it is what an unreadable row leaves behind - and a
     * null check would re-run the failing query for every reader on the page.
     *
     * @var bool
     */
    private $stateRowRead = false;

    /** @var array|null the row, or null when it could not be read at all */
    private $stateRow = null;

    /** @var bool whether the read succeeded, which is not the same as non-empty */
    private $stateReadable = false;

    /**
     * The coin groups for this shop, gathered once per request.
     *
     * Read by the builder panel AND by the self-check, and a second read would
     * let the two disagree about what the same table said on the same page.
     *
     * @var array|null null until the first reader asks
     */
    private $groupFactsCache = null;

    /**
     * The self-check verdicts for this shop, gathered once per request.
     *
     * Read by the attention panel above the settings form AND by the evidence
     * panel below the coin groups, which are two halves of one list. Running
     * the checks twice is how one panel ends up naming a fault the other says
     * is fixed, on the same page, in the same request.
     *
     * @var array|null null until the first reader asks
     */
    private $selfCheckCache = null;

    public function __construct()
    {
        $this->name = 'noholdpay';
        $this->tab = 'payments_gateways';
        $this->version = '1.0.3';
        $this->author = 'NoHoldPay';
        $this->need_instance = 0;
        $this->bootstrap = true;
        // Read by PaymentModule::install(), which is why they are set here and
        // not after parent::__construct().
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->ps_versions_compliancy = array('min' => '8.0.0', 'max' => '9.99.99');

        parent::__construct();

        $this->displayName = $this->trans('NoHoldPay', array(), 'Modules.Noholdpay.Admin');
        $this->description = $this->trans(
            'Accept cryptocurrency payments straight to your own wallet. NoHoldPay never holds the funds.',
            array(),
            'Modules.Noholdpay.Admin'
        );
        $this->confirmUninstall = $this->trans(
            'Uninstalling removes the payment method from your checkout. Your orders, their NoHoldPay payment'
                . ' history and the four NoHoldPay order states are all kept, so nothing already paid is lost.'
                . ' Your API key and webhook secret are deleted, so you have to enter them again if you reinstall.',
            array(),
            'Modules.Noholdpay.Admin'
        );
    }

    // -----------------------------------------------------------------------
    // Install and uninstall
    // -----------------------------------------------------------------------

    /**
     * Install, or roll back to a clean uninstalled state.
     *
     * A half-installed payment module is worse than one that refused to
     * install: the merchant sees it in the module list, turns it on, and finds
     * out what is missing from a buyer who could not pay. So every step that
     * can fail is checked, and the first failure undoes the module registration
     * and reports why.
     *
     * What rollback deliberately does NOT undo is the durable half. The tables
     * hold the record of money that was received and the order states are
     * referenced by historical orders forever, so both are left alone and both
     * are safe to re-create - the schema statements are IF NOT EXISTS and the
     * state creation is guarded by a lookup before it creates anything.
     *
     * @return bool
     */
    public function install()
    {
        $this->armLogScrubbing();

        if (!function_exists('curl_init')) {
            $this->_errors[] = $this->trans(
                'NoHoldPay needs the PHP cURL extension to talk to the payment API. Ask your host to enable it.',
                array(),
                'Modules.Noholdpay.Admin'
            );

            return false;
        }

        // Register for every shop. A module registered for one shop of a
        // multistore install fails the active check inside validateOrder on the
        // others, which surfaces as an order that cannot be created rather than
        // as anything naming this module.
        $restore = $this->enterAllShopsContext();

        $installed = false;
        try {
            $installed = $this->installSteps();
        } catch (\Throwable $e) {
            // Core throws out of the middle of an install for reasons that are
            // not failures of ours - registerHook() raises for a hook whose
            // method is missing, and core's own permission seeding raises on a
            // duplicate authorization_role slug left behind by a module folder
            // that was deleted instead of uninstalled. Without this the throw
            // escapes with the tables and the order states already created and
            // the settings never written, which is exactly the half-installed
            // state install() promises not to leave behind.
            //
            // The reason is WRITTEN OUT before it is swallowed. The merchant
            // message below sends them to the log, so the log has to contain
            // something: an install that fails with an empty log is a support
            // ticket nobody can answer, and core's own message for the common
            // case names a database constraint rather than anything a merchant
            // could act on.
            $this->logSwallowedFailure('install_refused', 'PrestaShop refused the NoHoldPay install', $e);

            $installed = $this->abandonInstall($this->trans(
                'PrestaShop refused part of the NoHoldPay install. Nothing was left half-registered. The reason'
                    . ' was written to the shop log under NoHoldPay. Installing a second time usually works,'
                    . ' because the first attempt cleans up what was in the way.',
                array(),
                'Modules.Noholdpay.Admin'
            ));
        }

        $this->leaveAllShopsContext($restore);

        return $installed;
    }

    /**
     * @return bool
     */
    public function uninstall()
    {
        $this->armLogScrubbing();

        // Drops nothing. The payment rows, the order links, the credit ledger
        // and the delivery rows are the record of money received and the guard
        // that stops one payment being credited twice, so they outlive the
        // module. The order states outlive it for the same reason.
        NoHoldPaySchema::uninstall();

        foreach (NoHoldPaySettings::credentialKeys() as $key) {
            try {
                Configuration::deleteByName($key);
            } catch (\Throwable $e) {
                // A credential that could not be deleted is not a reason to
                // leave the module half-uninstalled. The self-check reports the
                // settings state on the next install.
                continue;
            }
        }

        return parent::uninstall();
    }

    // -----------------------------------------------------------------------
    // Hooks
    // -----------------------------------------------------------------------

    /**
     * The checkout payment methods.
     *
     * ONE OPTION PER OFFERABLE COIN GROUP, plus the ungrouped option when the
     * merchant has it switched on. The group layer decides which groups a cart
     * sees and in what order, and it puts the ungrouped option last; everything
     * here is rendering.
     *
     * NO SIDE EFFECTS. This hook fires on every render of every checkout step,
     * several times per checkout, because the theme renders every step on every
     * page load. Anything that minted a payment here would burn the merchant's
     * in-flight capacity on people who are only browsing. Minting belongs in the
     * redirect controller, once, under a cart lock.
     *
     * The whole body sits inside a catch, and that is not defensive habit. Core's
     * hook finder raises a bare exception if any returned element is not a
     * PaymentOption, and the checkout payment step has no try around it, so one
     * malformed element from this module takes down the payment step for EVERY
     * payment module on the shop.
     *
     * An empty list means core UNSETS this module from the step entirely, so the
     * merchant sees no NoHoldPay method rather than a broken one and the buyer is
     * told nothing at all. That is the right trade for a shop that could not
     * record a payment, and it is why the configuration page enumerates every
     * reason this can happen.
     *
     * @param array $params
     *
     * @return array
     */
    public function hookPaymentOptions(array $params)
    {
        // PER INVOCATION, not per request, and the difference is the whole
        // reason this line exists. This hook fires SEVERAL TIMES per page view
        // and the theme renders one of those answers - not necessarily the
        // first. A flag that survived the whole request would put the checkout
        // stylesheet on the first invocation's options and leave every later
        // one without it, so whether the buyer got the stylesheet would depend
        // on which answer the theme happened to keep.
        $this->checkoutCssEmitted = false;

        try {
            $cart = isset($params['cart']) ? $params['cart'] : null;
            if (!is_object($cart) || !Validate::isLoadedObject($cart)) {
                return array();
            }

            $this->armLogScrubbing();

            // Gathered ONCE and read twice. The shop's own floor and every
            // group's floor have to be applied to the same figure: asking the
            // cart for its total a second time is a second answer, and the pair
            // that disagreed would offer a group the redirect controller then
            // refused, which sends the buyer back to the payment step with
            // nothing on screen explaining it.
            $facts = $this->offerFacts($cart);

            $refusal = NoHoldPaySurfaces::availabilityRefusal($facts);
            if ($refusal !== NoHoldPaySurfaces::OFFERED) {
                // Debug only, and once per request. A withdrawn method is
                // invisible by design - core unsets the module entirely - so
                // this is the only way a merchant can be told WHICH of the
                // reasons applied to a particular cart. It is severity 1, so it
                // is written only while the debug toggle is on, and the hook
                // fires several times per page view.
                if (!$this->optionsRefusalLogged) {
                    $this->optionsRefusalLogged = true;
                    NoHoldPayLog::info(
                        'NoHoldPay did not offer a payment method for this cart',
                        array('reason' => $refusal, 'id_cart' => (int) $cart->id)
                    );
                }

                return array();
            }

            // A read that FAILED must not be caught here and turned into the
            // ungrouped option. That would take one unreadable table and answer
            // it with an unrestricted checkout for every restricted group on the
            // shop. It throws, the catch below answers with no method at all,
            // and the merchant is told on the configuration page.
            $offers = NoHoldPayGroups::loadOfferable(
                $this->store(),
                // The CART's shop, not the ambient one. A multistore front
                // office can serve a cart whose shop is not the one the context
                // resolved, and a group list from the wrong shop is a coin set
                // the merchant never approved for this one.
                (int) $cart->id_shop,
                // The SAME shop's setting, and for a sharper version of the
                // same reason. A shop group can share carts, so the shop being
                // browsed and the shop that owns the cart are two different
                // answers, and the ungrouped option is the one option that
                // sends no coin list at all. Read against the ambient shop it
                // can be switched on by a sibling while the shop that owns this
                // cart has it off, which puts an unrestricted checkout in front
                // of a buyer on a shop whose merchant switched exactly that
                // off. Reading it per shop loses nothing: the configuration
                // reader falls back from shop to shop group to global, so a
                // value stored once for every shop is still found, and the shop
                // id is ignored outright while multistore is switched off.
                $this->shopConfig(NoHoldPaySettings::KEY_CATCH_ALL, (int) $cart->id_shop),
                $facts['amount']
            );

            if ($offers === array()) {
                // Every group is switched off or under its own floor and the
                // ungrouped option is off with them. Same silence as any other
                // withdrawal, so it is recorded the same way.
                if (!$this->optionsRefusalLogged) {
                    $this->optionsRefusalLogged = true;
                    NoHoldPayLog::info(
                        'NoHoldPay did not offer a payment method for this cart',
                        array('reason' => 'no_group_offered', 'id_cart' => (int) $cart->id)
                    );
                }

                return array();
            }

            $named = false;
            foreach ($offers as $offer) {
                if (isset($offer['kind']) && $offer['kind'] === NoHoldPayGroups::KIND_GROUP) {
                    $named = true;
                    break;
                }
            }

            $options = array();
            foreach ($offers as $offer) {
                $options[] = $this->paymentOptionFor($offer, $named);
            }

            return $options;
        } catch (\Throwable $e) {
            // Once per request. A shop where this throws would otherwise write a
            // log row for every render of every checkout step.
            if (!$this->optionsFailureLogged) {
                $this->optionsFailureLogged = true;
                $this->logSwallowedFailure(
                    'payment_option_failed',
                    'The NoHoldPay payment method could not be built for this cart',
                    $e
                );
            }

            return array();
        }
    }

    /**
     * One offerable entry as the object the checkout step expects.
     *
     * FOUR FIELDS, FOUR DIFFERENT ESCAPING ANSWERS, and getting one of them
     * wrong is either a hole or a visible defect. All four were read off the
     * classic theme on 8.2.7 and on 9.1.4, where the payment step renders them
     * identically.
     *
     * The call to action is passed through UNESCAPED. The front office turns
     * Smarty's autoescape on and the theme prints that field with no nofilter,
     * so it is escaped once at the sink. Escaping it here as well would put a
     * group named Fast <30 min on the buyer's page as the literal text
     * Fast &lt;30 min - the merchant's own group name, rendered as markup they
     * did not write.
     *
     * The additional information is the opposite: the theme prints it with
     * nofilter, because it is documented as free HTML for modules that need to
     * show bank details. So merchant text is escaped HERE, at the only sink it
     * has. The authored sentence beside it is a trans() result and is never
     * wrapped in an escaper, because trans() escapes on PrestaShop 8 and does
     * not on PrestaShop 9.
     *
     * The action is printed with nofilter as well. It is composed here from this
     * module's own link builder and nothing merchant-supplied or request-supplied
     * ever reaches it.
     *
     * The hidden input's value is escaped by the theme, and the slug alphabet
     * carries no character that escaping would alter in any case.
     *
     * @param array $offer one entry from the group layer
     * @param bool  $named whether any named group is being offered beside this
     *
     * @return PaymentOption
     */
    private function paymentOptionFor(array $offer, $named)
    {
        $isGroup = isset($offer['kind']) && $offer['kind'] === NoHoldPayGroups::KIND_GROUP;
        $slug = isset($offer['slug']) ? (string) $offer['slug'] : '';

        $option = new PaymentOption();

        // Unique per option. Core keys the whole list under this module's own
        // name, so this string decides nothing about which module took the
        // payment - it reaches the buyer's page as a data attribute, and two
        // options carrying one value are two options a theme cannot tell apart.
        $option->setModuleName($isGroup ? $this->name . '_' . $slug : $this->name);

        if ($isGroup) {
            $option->setCallToActionText((string) $offer['name']);
        } elseif ($named) {
            // Named beside groups, because "Pay with cryptocurrency" sitting
            // under "Bitcoin and Litecoin" reads as the same offer twice.
            $option->setCallToActionText(
                $this->trans('Pay with another cryptocurrency', array(), 'Modules.Noholdpay.Shop')
            );
        } else {
            $option->setCallToActionText(
                $this->trans('Pay with cryptocurrency', array(), 'Modules.Noholdpay.Shop')
            );
        }

        $information = $this->trans(
            'You are taken to a secure page to choose a coin and pay. Your order is placed first, so'
                . ' you can come back to it from your order history if you close the tab.',
            array(),
            'Modules.Noholdpay.Shop'
        );
        $description = $isGroup && isset($offer['description']) ? trim((string) $offer['description']) : '';
        if ($description !== '') {
            $information = $this->escapeHtml($description) . ' ' . $information;
        }
        $option->setAdditionalInformation($this->checkoutStylesheetLink() . $information);

        // The merchant's own image when they set one, and it is re-checked as an
        // http address by the group layer on the way out of the database as well
        // as on the way in, because a row can be edited by something that never
        // went through the form.
        //
        // The fallback is a WIDE, SHORT wordmark and not a square mark, and the
        // reason is that the theme decides nothing about this image. The classic
        // theme on 8.0, 8.2 and 9.1 alike renders it as a bare
        // <img src loading="lazy"> inside the option label, with no class, no
        // width and no height, so the FILE'S OWN intrinsic size is the size a
        // buyer sees. A 128px square therefore made a 128px-tall checkout row.
        // The badge is 153x30 because those two attributes in the SVG are the
        // rendered size, which is also why it must never be replaced with an
        // asset that omits them.
        //
        // The stylesheet emitted above caps a MERCHANT'S own image, which this
        // fallback cannot reach. Both halves are needed: the asset is what every
        // browser gets right, the stylesheet is what saves the merchant who
        // pastes a 1000px logo into a coin group.
        $logo = $isGroup && isset($offer['logo_url']) ? trim((string) $offer['logo_url']) : '';
        $option->setLogo($logo !== ''
            ? $logo
            : $this->_path . 'views/img/nhp-option-badge.svg?v=' . $this->assetVersion());

        $option->setAction(
            $this->context->link->getModuleLink($this->name, 'redirect', array(), true)
        );

        // Carried on EVERY option including the ungrouped one. A field that is
        // present and empty says "the ungrouped option", which is a thing the
        // controller can check against the shop's own setting; a field that is
        // simply absent from one option would make stripping it indistinguishable
        // from choosing it.
        $option->setInputs(array(
            array('type' => 'hidden', 'name' => self::GROUP_FIELD, 'value' => $slug),
        ));

        return $option;
    }

    /**
     * The stamp on every stylesheet and script address this module writes.
     *
     * IT USED TO BE THE MODULE VERSION, and that was wrong for a reason worth
     * writing down, because the Module Manager tile on this same module is
     * suffering the version of it that cannot be fixed from here. An address a
     * browser has already fetched is fetched again only when the address
     * changes. The module version changes on a release; a stylesheet changes
     * whenever a stylesheet changes. Between those two moments every merchant
     * who had already opened the page is looking at the old file, with a hard
     * refresh as the only way out, and no amount of correct CSS on the server
     * reaches them.
     *
     * The modification time of the files themselves is the honest answer: it
     * moves when, and only when, one of them does.
     *
     * One stamp for all of them rather than one each. A merchant fetching a
     * stylesheet that did not need re-fetching costs a few kilobytes once, and
     * the alternative is a separate value plumbed through five templates for a
     * saving nobody can measure.
     *
     * Memoised, because several panels ask on one page and the answer cannot
     * change inside one request.
     *
     * Falls back to the module version when nothing can be stat'd at all, which
     * is the behaviour this replaced, so the worst case is what used to be the
     * only case.
     *
     * @return string
     */
    private function assetVersion()
    {
        if ($this->assetVersionCache !== null) {
            return $this->assetVersionCache;
        }

        $newest = 0;
        foreach (self::$linkedAssets as $relative) {
            try {
                $path = dirname(__FILE__) . '/' . $relative;
                if (!is_file($path)) {
                    continue;
                }
                $stamp = filemtime($path);
                if (is_int($stamp) && $stamp > $newest) {
                    $newest = $stamp;
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        $this->assetVersionCache = $newest > 0
            ? $this->version . '-' . $newest
            : $this->version;

        return $this->assetVersionCache;
    }

    /**
     * The one stylesheet link the checkout options carry between them.
     *
     * WHY IT RIDES A PAYMENT OPTION. This module registers no hook that runs on
     * the checkout page, and hookPaymentOptions is the only thing of ours the
     * payment step calls. Registering displayHeader instead would put a
     * stylesheet on every page of the shop to style one row of one step, and it
     * would need an upgrade script to reach shops that already installed. The
     * theme prints additionalInformation unescaped, so the link goes there,
     * which is the same way the two buyer-facing panels in this module already
     * link this file.
     *
     * It also survives the checkout's own behaviour: the payment step re-renders
     * over AJAX when the cart total changes, and a link that came with the option
     * markup comes back with it. A head that was written once would not.
     *
     * A stylesheet link is valid inside the body and is what the browser needs
     * here; the rules it carries are scoped so they can only reach this module's
     * own options.
     *
     * @return string '' after the first option has carried it
     */
    private function checkoutStylesheetLink()
    {
        if ($this->checkoutCssEmitted) {
            return '';
        }
        $this->checkoutCssEmitted = true;

        return '<link rel="stylesheet" type="text/css" href="'
            . $this->escapeHtml($this->_path) . 'views/css/front.css?v='
            . $this->escapeHtml($this->assetVersion()) . '">';
    }

    /**
     * Make one value safe for a sink that does not escape.
     *
     * ENT_SUBSTITUTE is not decoration. Merchant text is stored byte for byte
     * and a shop selling in Greek or French names its groups in its own
     * language, so a value can carry a byte sequence that is not valid UTF-8
     * after a copy and paste - and without this flag htmlspecialchars answers an
     * EMPTY STRING for the whole value on the older PHP versions this module
     * supports, which silently erases the merchant's text rather than showing it
     * imperfectly.
     *
     * @param mixed $value
     *
     * @return string
     */
    private function escapeHtml($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * The panel a buyer sees on the order-confirmation page.
     *
     * Core scopes this hook to the module that took the payment, so it only ever
     * runs for orders that are ours. It still resolves its own payment row and
     * renders nothing without one.
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayPaymentReturn(array $params)
    {
        try {
            $order = isset($params['order']) ? $params['order'] : null;
            if (!is_object($order) || !Validate::isLoadedObject($order)) {
                return '';
            }

            $view = $this->buyerView($order);
            if ($view === null) {
                return '';
            }

            $this->context->smarty->assign($view);

            return $this->display(__FILE__, 'views/templates/hook/payment_return.tpl');
        } catch (\Throwable $e) {
            $this->logSwallowedFailure(
                'payment_return_failed',
                'The NoHoldPay panel on the order confirmation page could not be built',
                $e
            );

            return '';
        }
    }

    /**
     * The way back to a hosted checkout the buyer left.
     *
     * PrestaShop has no pay-for-an-existing-order flow of its own: its order
     * controller works from carts, and creating the order is what froze this
     * buyer's cart. So without this anchor a buyer who closed the payment tab has
     * no route back to the address they were meant to pay, and the merchant gets
     * a support ticket instead of a sale.
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayOrderDetail(array $params)
    {
        try {
            $order = isset($params['order']) ? $params['order'] : null;
            if (!is_object($order) || !Validate::isLoadedObject($order)) {
                // Not every theme passes one. See the method below.
                $order = $this->orderFromRequestForBuyer();
            }
            if (!is_object($order) || !Validate::isLoadedObject($order)) {
                return '';
            }

            $view = $this->buyerView($order);
            if ($view === null || $view['nhp_resume_url'] === '') {
                return '';
            }

            $this->context->smarty->assign($view);

            return $this->display(__FILE__, 'views/templates/hook/order_detail.tpl');
        } catch (\Throwable $e) {
            $this->logSwallowedFailure(
                'order_detail_failed',
                'The NoHoldPay resume link on the order page could not be built',
                $e
            );

            return '';
        }
    }

    /**
     * The merchant's view of one payment, on the order it belongs to.
     *
     * @param array $params
     *
     * @return string
     */
    public function hookDisplayAdminOrderMainBottom(array $params)
    {
        try {
            $idOrder = isset($params['id_order']) ? (int) $params['id_order'] : 0;
            if ($idOrder < 1) {
                return '';
            }

            $this->armLogScrubbing();

            $view = $this->merchantView($idOrder);
            if ($view === null) {
                return '';
            }

            $this->context->smarty->assign($view);

            return $this->display(__FILE__, 'views/templates/hook/admin_order.tpl');
        } catch (\Throwable $e) {
            $this->logSwallowedFailure(
                'admin_order_panel_failed',
                'The NoHoldPay panel on the order page could not be built',
                $e
            );

            return '';
        }
    }

    /**
     * Customer data this module holds, for the official GDPR module.
     *
     * The answer is JSON, because that is what the official module decodes
     * before it renders anything. The envelope is built by the erasure class,
     * from an ALLOWLIST of fields, so no shape of database row can put a
     * credential or a signature into a file the shop then emails to somebody.
     *
     * The rows are selected here and proved there. This method reads the
     * customer id only to choose which rows to fetch. The class reads it again
     * and re-proves ownership row by row, dropping anything that does not
     * match, so a mistake in the query below cannot publish one buyer's payment
     * to another.
     *
     * @param array $params
     *
     * @return string JSON
     */
    public function hookActionExportGDPRData(array $params)
    {
        try {
            $this->armLogScrubbing();

            $idCustomer = $this->gdprCustomerId($params);
            $rows = $idCustomer > 0 ? $this->store()->paymentsForCustomer($idCustomer) : array();

            return NoHoldPayGdpr::exportFor($params, $rows);
        } catch (\Throwable $e) {
            $this->logSwallowedFailure(
                'gdpr_export_failed',
                'The NoHoldPay data export could not be built',
                $e
            );

            // NOT an empty envelope. An export that came back reporting zero
            // payments would tell the person asking that this module holds
            // nothing about them, which is a different answer from "the shop
            // could not read its own records" and the one they cannot act on.
            // A fixed ASCII literal, so the refusal itself cannot be the thing
            // that fails to encode.
            return '{"module":"noholdpay","export_error":'
                . '"The payment records could not be read. Ask the shop to try the export again."}';
        }
    }

    /**
     * Erase a customer's data on request.
     *
     * ANONYMISED, NEVER DELETED. The payment row is the only thing that answers
     * "which order does this payment belong to". Delete it while a payment is
     * in flight and the next webhook for it is answered "not our payment", so
     * the buyer's crypto sits with the merchant while the order stays unpaid
     * and nothing in either system can reconcile the two. There is no repair
     * for that from the shop side. What is cleared is the hosted checkout
     * address, and the row is stamped with the date it was erased. Keeping the
     * payment id and the order ids is exactly what PrestaShop does with the
     * orders themselves: an order is an accounting record before it is personal
     * data.
     *
     * The plan is built by the erasure class and applied here, one row at a
     * time, so a row that cannot be written stops that row and not the pass.
     * Both halves are idempotent: a repeated request finds the URL already gone
     * and keeps the date of the first erasure rather than moving it forward.
     *
     * The answer follows the documented module contract - JSON true for done,
     * a JSON string for a failure the operator has to see.
     *
     * @param array $params
     *
     * @return string JSON
     */
    public function hookActionDeleteGDPRCustomer(array $params)
    {
        try {
            $this->armLogScrubbing();

            $idCustomer = $this->gdprCustomerId($params);
            if ($idCustomer < 1) {
                // Reporting success for a request whose subject we could not
                // identify would record an erasure that never happened.
                return json_encode('NoHoldPay could not tell which customer the erasure was for.');
            }

            $store = $this->store();
            $rows = $store->paymentsForCustomer($idCustomer);
            $plan = NoHoldPayGdpr::anonymiseFor($params, $rows);

            foreach ($plan['updates'] as $update) {
                $store->anonymisePayment($update['id_nhp_payment'], $plan['anonymised_at']);
            }

            return json_encode(true);
        } catch (\Throwable $e) {
            $this->logSwallowedFailure(
                'gdpr_erasure_failed',
                'The NoHoldPay payment records could not be anonymised',
                $e
            );

            return json_encode(
                'NoHoldPay could not anonymise its payment records. The shop log names the reason.'
            );
        }
    }

    /**
     * The customer id a data-subject request is about.
     *
     * Two spellings, because the official module supplies one and a shop's own
     * code naturally writes the other. Digits only and nothing else: (int) on
     * "12abc" is 12 in PHP, and that cast is how a request belonging to nobody
     * becomes a request against customer 12.
     *
     * This read only chooses which rows are FETCHED. The erasure class reads
     * the id again, by the same rule, and re-proves every row against it, so
     * this one can only ever narrow the answer and never widen it.
     *
     * @param array $params
     *
     * @return int 0 when there is no usable id
     */
    private function gdprCustomerId(array $params)
    {
        foreach (array('id', 'id_customer') as $key) {
            if (!isset($params[$key])) {
                continue;
            }

            $value = $params[$key];
            if (is_int($value)) {
                if ($value > 0) {
                    return $value;
                }
                continue;
            }
            // Anchored with \A and \z, never with the caret and dollar pair:
            // PCRE's dollar also matches immediately before a final newline, so
            // "12\n" would be read as customer 12.
            if (is_string($value) && preg_match('/\A[0-9]{1,10}\z/', $value) === 1 && (int) $value > 0) {
                return (int) $value;
            }
        }

        return 0;
    }

    /**
     * Declare this module to the official GDPR module.
     *
     * The body does nothing and the METHOD IS STILL MANDATORY. registerHook()
     * THROWS a PrestaShopModuleException for a hook whose hookXxx method is
     * absent, and that throw escapes install() - which is how a module ends up
     * with its tables and order states created, half its hooks registered and
     * no settings at all. Verified on 8.0.5, 8.2.7 and 9.1.4.
     *
     * @param array $params
     *
     * @return string
     */
    public function hookRegisterGDPRConsent(array $params)
    {
        return '';
    }

    // -----------------------------------------------------------------------
    // Configuration page
    // -----------------------------------------------------------------------

    /**
     * @return string
     */
    public function getContent()
    {
        $this->armLogScrubbing();

        // Answered and terminated before a byte of the page is built. It never
        // returns when it recognises the request.
        $this->answerAjaxAction();

        $output = '';

        if (Tools::isSubmit(self::SUBMIT_SETTINGS)) {
            // The SAME two gates every button on this page already passes, and
            // the reason they are here is that this branch was the one without
            // them. It writes the API key, the webhook secret and the endpoint
            // the module talks to - the exact three an attacker needs to have
            // orders marked paid with no payment behind them - and it was
            // reachable by any employee the back office let onto this page at
            // all, which on PrestaShop 9 includes one holding nothing but read
            // rights on the module screen.
            $refusal = $this->settingsSaveRefusal();
            if ($refusal !== '') {
                $output .= $this->displayError($refusal);
            } else {
                $result = $this->saveSettings();
                foreach ($result['errors'] as $error) {
                    $output .= $this->displayError($error);
                }
                if ($result['errors'] === array()) {
                    $output .= $this->displayConfirmation(
                        $this->trans('Settings updated.', array(), 'Modules.Noholdpay.Admin')
                    );
                }
            }
        }

        // BEFORE the first panel, and emitted from here rather than from any
        // one template. Three panels now share these rules, so a stylesheet
        // linked from inside one of them would take the styling of the other
        // two down with it the moment that one template failed to render.
        $output .= '<link rel="stylesheet" type="text/css" href="'
            . $this->escapeHtml($this->_path) . 'views/css/admin.css?v='
            . $this->escapeHtml($this->assetVersion()) . '">';

        // The brand, once, above everything. It is a picture of the module's
        // name and nothing else: no heading, no strapline and no second copy of
        // a sentence a panel below already says.
        $output .= $this->renderBrandHeader();

        // FIRST of the panels. A merchant who came here because orders are
        // stuck in awaiting needs the one sentence that names why before they
        // start reading anything else, and a banner rendered under the fold is
        // a banner that gets scrolled past.
        try {
            $output .= (string) $this->renderFailureBanner();
        } catch (\Throwable $e) {
            $this->logSwallowedFailure('banner_render_failed', 'The NoHoldPay failure banner could not be built', $e);
        }

        // Every panel is rendered independently so that one of them failing
        // still leaves the others on screen. A merchant who came here because
        // payments are not working is the last person who should be handed a
        // blank page.
        //
        // \Throwable and not \Exception in all of them: a template or a context
        // that is not what these methods expected raises an Error, and an Error
        // is not an Exception. On a shop in debug mode a plain PHP warning
        // arrives here too, because the framework's error handler promotes it to
        // an ErrorException, so this is the thing that decides whether a small
        // mistake shows up as a named failure or as a blank half-page.
        //
        // Nothing about the failure is echoed, because it would name internal
        // paths on a page a merchant may screenshot. It is WRITTEN OUT instead:
        // the messages below send the merchant to the log, so the log has to
        // contain something, and a fallback that points at an empty log is a
        // support ticket nobody can answer. Logging is best effort so that a
        // logger failure cannot replace the half-page the merchant can still use.
        //
        // TWO of them say nothing on failure and only log. The first-run
        // instructions are guidance rather than diagnosis, and the evidence list
        // is the same verdicts the attention panel has already reported on - so
        // in both cases an error message would be a second refusal for a fault
        // the merchant either does not have yet or has already been told about.
        try {
            $output .= (string) $this->renderStartPanel();
        } catch (\Throwable $e) {
            $this->logSwallowedFailure('start_panel_render_failed', 'The NoHoldPay first-run panel could not be built', $e);
        }

        // ABOVE the form, and only when there is something in it. This is the
        // half of the self-check that is about attention: a merchant whose shop
        // is healthy sees nothing here and lands straight on the settings, and a
        // merchant whose shop is not sees the faults before anything else.
        try {
            $output .= (string) $this->renderAttentionPanel();
        } catch (\Throwable $e) {
            $this->logSwallowedFailure('attention_render_failed', 'The NoHoldPay attention panel could not be built', $e);
            $output .= $this->displayError($this->trans(
                'The self-check could not be built. The reason was written to the shop log under NoHoldPay.',
                array(),
                'Modules.Noholdpay.Admin'
            ));
        }

        try {
            $output .= (string) $this->renderSettingsForm();
        } catch (\Throwable $e) {
            $this->logSwallowedFailure('settings_form_render_failed', 'The NoHoldPay settings form could not be built', $e);
            $output .= $this->displayError($this->trans(
                'The settings form could not be built. The reason was written to the shop log under NoHoldPay.',
                array(),
                'Modules.Noholdpay.Admin'
            ));
        }

        // AFTER the form, because that is the order the work happens in: paste
        // the credentials, save them, then copy the webhook address out and test
        // both directions. The buttons in this panel read the form's fields at
        // click time rather than at load time, so nothing about it depends on
        // being rendered first.
        try {
            $output .= (string) $this->renderWebhookPanel();
        } catch (\Throwable $e) {
            $this->logSwallowedFailure('webhook_panel_render_failed', 'The NoHoldPay webhook panel could not be built', $e);
            $output .= $this->displayError($this->trans(
                'The webhook panel could not be built. The reason was written to the shop log under NoHoldPay.',
                array(),
                'Modules.Noholdpay.Admin'
            ));
        }

        try {
            $output .= (string) $this->renderGroupPanel();
        } catch (\Throwable $e) {
            $this->logSwallowedFailure('group_panel_render_failed', 'The NoHoldPay coin groups could not be built', $e);
            $output .= $this->displayError($this->trans(
                'The coin groups could not be listed. The reason was written to the shop log under NoHoldPay.',
                array(),
                'Modules.Noholdpay.Admin'
            ));
        }

        // LAST, because this is the half of the self-check that is evidence
        // rather than attention. It is what a merchant pastes into a support
        // conversation, and a support artefact belongs where somebody goes
        // looking for it rather than in front of the settings on every visit.
        try {
            $output .= (string) $this->renderEvidencePanel();
        } catch (\Throwable $e) {
            $this->logSwallowedFailure('evidence_render_failed', 'The NoHoldPay self-check evidence could not be built', $e);
        }

        // LAST, and after the page is already built. PrestaShop gives a payment
        // module no scheduled hook, so the safety net has to ride requests that
        // were happening anyway - and the price of that is a rule: it may never
        // change what this page was about to say. The page has already been
        // assembled above and the return below is the same string either way.
        //
        // The try is around the CALL and not only inside the method, because the
        // arguments are evaluated first and building the settle object reads the
        // shop's own configuration. A throw there would happen before the method
        // body ran, so the guard inside it would never see it and a merchant who
        // came here to find out why payments are stuck would get a blank page.
        try {
            $idShop = $this->currentShopId();
            $this->runOpportunisticMaintenance(
                $idShop,
                $this->store(),
                $this->settle(),
                $this->gateway(),
                $this->apiForShop($idShop)
            );
        } catch (\Throwable $e) {
            $this->logSwallowedFailure(
                'maintenance_unwired',
                'The NoHoldPay background sweep could not be started',
                $e
            );
        }

        return $output;
    }

    /**
     * The one sentence a merchant needs before they read anything else.
     *
     * The text, the severity and the decision to show anything at all belong to
     * the failure channel, which is pure and reads the shop row this module
     * stamps whenever a delivery is refused. Nothing here is composed: a banner
     * whose wording lived in two places would drift, and the wording is the part
     * that tells a merchant which of six unrelated faults they actually have.
     *
     * A row that could not be read is deliberately NOT reported here. The
     * self-check below reports an unreadable state row as its own failure, and
     * saying it twice in two voices sends the merchant looking for two faults.
     *
     * @return string '' when there is nothing to say
     */
    private function renderFailureBanner()
    {
        $banner = NoHoldPayFailures::banner($this->shopStateRow('state'));
        if (!is_array($banner)) {
            return '';
        }

        $text = $banner['title'] . '. ' . $banner['message'];

        // ESCAPED HERE, because neither displayError nor displayWarning escapes
        // anything - both concatenate the argument into their template verbatim
        // on every major this module supports. Nothing rendered today can carry
        // a byte that matters: the failure channel composes a banner out of its
        // own literal catalog plus a whole number of days, and the suite pins
        // that a stored reason cannot reach the sentence even when it is a
        // credential. The escaping is what keeps that true of the NEXT sentence
        // somebody adds, and it is a no-op on the ones there now.
        //
        // Only here. The refusals the save reports are this module's own
        // literals passed through the translator, some of which legitimately
        // carry an apostrophe, and escaping those would print the entity.
        return $banner['severity'] === NoHoldPayFailures::SEVERITY_CRITICAL
            ? $this->displayError(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'))
            : $this->displayWarning(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
    }

    /**
     * Register the configured credentials with the logger.
     *
     * A webhook secret has no shape a pattern could recognise, so the only way
     * to keep it out of the log table - which any employee with the Logs tab
     * can read - is to tell the logger its exact bytes. Called from every entry
     * point that can log.
     *
     * @return void
     */
    public function armLogScrubbing()
    {
        try {
            NoHoldPayLog::addSecret((string) Configuration::get(NoHoldPaySettings::KEY_API_KEY));
            NoHoldPayLog::addSecret((string) Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_SECRET));

            // The one-shot rule lives in the failure channel and NOTHING may
            // escalate around it. Installed here rather than at each call site
            // because the logger asks the gate itself: a new call site that
            // simply raises an error is therefore throttled by construction, and
            // cannot become the one place that mails the merchant per request.
            // Without a gate installed the logger downgrades every escalation to
            // a warning, so the failure of this wiring is quiet rather than
            // noisy - which is the reason it is done at the entry point and not
            // where it is needed.
            $idShop = $this->currentShopId();
            $store = $this->store();
            NoHoldPayLog::setEscalationGate(function ($class, $window, $now) use ($store, $idShop) {
                return NoHoldPayFailures::escalate($store, $idShop, $class, $window, $now);
            });
        } catch (\Throwable $e) {
            // Logging is never allowed to be the thing that breaks a page.
            return;
        }
    }

    /**
     * Sweep whatever the platform could not deliver, on somebody else's request.
     *
     * PrestaShop gives a payment module no scheduled hook, so the only moments
     * this module is certainly alive are requests that were happening anyway: a
     * payment notification being credited, and a merchant opening the
     * configuration page. Both call this, and the throttle inside the pass is
     * what stops a busy shop starting one on every request.
     *
     * TWO RULES, AND NEITHER IS NEGOTIABLE.
     *
     * It may never change the answer the caller was about to give. Everything
     * below is inside one try, the callers invoke it only after their own
     * response has been decided, and it returns nothing at all - so there is
     * nothing here a caller could branch on even by mistake. A safety net that
     * could turn a settled payment into a retry would be worse than no net.
     *
     * It is bounded twice over, by a batch and by a wall clock, because it is
     * executing inside somebody's page load. Neither bound can interrupt a
     * request already in flight, so the honest ceiling on the delay is the
     * budget plus one API client timeout.
     *
     * IT MAY NOT ADD RESPONSE HEADERS EITHER, and that is not a tidiness rule.
     * Every order this pass advances fires the core order-status hook, and a
     * module on that hook is free to write to the visitor cookie - one of the
     * modules PrestaShop itself installs by default does exactly that, calling
     * write() on the cookie once per status change. Each of those emits another
     * whole Set-Cookie line, roughly a kilobyte on the front office and rather
     * more in the back, so a pass that closes out a handful of orders can push
     * the response headers past the buffer a stock nginx allocates for them.
     * The web server then answers 502 for a request that actually SUCCEEDED.
     * Measured on a default PrestaShop 9 image: three status changes on one
     * back-office page load was enough. On the notification endpoint it is
     * worse than a broken page - the platform reads the 502 as a failed
     * delivery and retries a payment this shop has already credited.
     *
     * So the Set-Cookie lines are snapshotted before the pass and put back
     * after it, which is the same promise as the one above expressed in
     * headers: the caller's answer is what it would have been.
     *
     * The collaborators are the CALLER'S, not ones built here. The settle object
     * especially: the webhook reads its armed credit flag after a throw to
     * decide whether money moved, and a pass driving a second settle object
     * would move money the caller's flag knows nothing about.
     *
     * @param mixed $idShop
     * @param mixed $store   the caller's store
     * @param mixed $settle  the caller's settle object, flag and all
     * @param mixed $gateway the caller's order gateway
     * @param mixed $api     an API client already scoped to this shop
     *
     * @return void
     */
    public function runOpportunisticMaintenance($idShop, $store, $settle, $gateway, $api)
    {
        $cookiesBefore = $this->setCookieHeaders();

        try {
            $idShop = (int) $idShop;
            if ($idShop < 1) {
                return;
            }

            // This pass rides somebody's page load, and neither the batch bound
            // nor the wall-clock budget can interrupt a request already in
            // flight, so the honest worst case is the budget plus one full
            // client ceiling. Measured on a shop whose API was timing out, that
            // was a 15.2 second admin page - on exactly the shop whose merchant
            // most needs the admin page to be responsive.
            //
            // Applied HERE rather than where the client is built, so it covers
            // every caller of this method by construction. The setter only ever
            // shortens, and the money path is untouched: the webhook's
            // pre-credit re-verification keeps the full ceiling, because there a
            // give-up means answering 503 and going back on the ladder. Here a
            // give-up is read as transient, which means do nothing and leave the
            // row for the next pass.
            if (is_object($api) && method_exists($api, 'shortenTimeouts')) {
                $api->shortenTimeouts(
                    NoHoldPayApi::MAINTENANCE_CONNECT_TIMEOUT,
                    NoHoldPayApi::MAINTENANCE_TIMEOUT
                );
            }

            $reconciler = $this->buildReconciler($idShop, $store, $settle, $gateway, $api);
            if ($reconciler === null) {
                return;
            }

            // Under an advisory lock, and it stamps before it works, so a pass
            // that dies waits for the next interval instead of being retried by
            // every request that arrives.
            if (!$reconciler->shouldRun($idShop)) {
                return;
            }

            // Retention first. It is one bounded delete and it is what the
            // throttle stamp was originally minted for, so it should not be the
            // thing the pass budget squeezes out.
            $retention = $reconciler->prune();

            // PROVEN, NOT ASSUMED, and this is the last credit-capable entry
            // point that was missing it. The notification endpoint proves the
            // structure before it settles anything and so does the Re-verify
            // button, but this pass can credit a payment too - through the very
            // same settle object - and it was entered straight off the
            // configuration page with nothing checked. The guard that stops one
            // payment being recorded twice is an index, and an index nobody
            // verified is one that may not be there.
            //
            // The pass stops HERE rather than earlier, so the retention delete
            // above still happens, and it stops as a whole rather than only
            // where it credits. Cancelling an abandoned order writes to these
            // same tables, and this module's own rule for a structure it cannot
            // prove is to refuse to write rather than to write carefully. There
            // is no way to keep half of one pass anyway: it credits and cancels
            // through one settle object by design, and a second path that
            // credited without one would be exactly the duplicate this whole
            // gate exists to prevent.
            //
            // Memoised, not forced. The self-check panel on the page this rides
            // has already asked in this same request, and the answer cannot
            // change part-way through one page load.
            $schema = NoHoldPaySchema::isCurrent(null, false);
            if (empty($schema['ok'])) {
                $this->reportSchemaUnverifiedSweep($schema, $retention);

                return;
            }

            $rows = $store->reconcileCandidates(
                $idShop,
                date('Y-m-d H:i:s', time() - NoHoldPayReconcile::defaultWindowSeconds()),
                NoHoldPayReconcile::terminalStatuses(),
                self::MAINTENANCE_POOL
            );

            // BEFORE the pass looks at them, because a payment with no order
            // behind it is one the pass can do nothing useful with: it settles
            // through an order set, and an empty one credits nothing while the
            // close-out arm has nothing to close. Repairing the link first is
            // what turns that row back into one the pass can finish.
            //
            // Guarded on its own, and not left to the outer catch. The repair
            // is the smaller of the two jobs here and the pass is the safety
            // net, so a repair that cannot be made must not be the reason a
            // confirmed payment goes another interval without being credited.
            try {
                $this->bindOrphanedOrders($store, $rows);
            } catch (\Throwable $e) {
                $this->logSwallowedFailure(
                    'maintenance_link_repair_failed',
                    'The NoHoldPay background sweep could not re-link orders to their payments',
                    $e
                );
            }

            $this->reportMaintenance(
                $reconciler->run($rows, self::MAINTENANCE_BATCH, self::MAINTENANCE_BUDGET_SECONDS),
                $retention
            );
        } catch (\Throwable $e) {
            // \Throwable and not \Exception: a collaborator of the wrong shape
            // raises an Error, and on the webhook path an escaping Error is a
            // confirmed payment answered with a 500 the platform retries for a
            // day and a half.
            $this->logSwallowedFailure(
                'maintenance_pass_failed',
                'The NoHoldPay background sweep could not complete',
                $e
            );
        } finally {
            // In the finally and not after the try, because the early returns
            // above are the common path and a pass that threw is exactly the
            // one that may have advanced some orders and not others.
            $this->restoreSetCookieHeaders($cookiesBefore);
        }
    }

    /**
     * The Set-Cookie lines this request has queued so far.
     *
     * Empty once the headers have gone out, which is the right answer rather
     * than a limitation: at that point nothing can be added to them either, so
     * there is nothing to protect.
     *
     * @return string[]
     */
    private function setCookieHeaders()
    {
        $out = array();

        try {
            if (headers_sent() || !function_exists('headers_list')) {
                return $out;
            }

            foreach (headers_list() as $header) {
                if (is_string($header) && stripos($header, 'set-cookie:') === 0) {
                    $out[] = $header;
                }
            }
        } catch (\Throwable $e) {
            return array();
        }

        return $out;
    }

    /**
     * Put the response's cookies back the way the caller left them.
     *
     * Only ever REMOVES what the pass added. It re-sends the exact lines that
     * were there beforehand, so a cookie the caller had already queued survives
     * byte for byte, and a request during which the pass added nothing is not
     * touched at all.
     *
     * Swallows everything. A safety net that could break the response while
     * protecting the response would be a poor trade.
     *
     * @param array $before
     *
     * @return void
     */
    private function restoreSetCookieHeaders(array $before)
    {
        try {
            if (headers_sent() || !function_exists('header_remove')) {
                return;
            }

            // Cheap and exact: setcookie() appends, so anything the pass wrote
            // shows up as a longer list. An unchanged list is left alone rather
            // than removed and rewritten, which keeps the ordinary page load -
            // the one where the pass found nothing to do - completely inert.
            if (count($this->setCookieHeaders()) <= count($before)) {
                return;
            }

            header_remove('Set-Cookie');
            foreach ($before as $header) {
                header($header, false);
            }
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * Wire one reconciler, or say why not.
     *
     * The pass refuses at construction when a collaborator cannot be driven,
     * which turns a wiring mistake into a clear refusal here instead of a fatal
     * part-way through a settle. That refusal is worth a log entry: it can only
     * ever mean this file and the pass have drifted apart, and it would
     * otherwise be a safety net that silently does not exist.
     *
     * @param int   $idShop
     * @param mixed $store
     * @param mixed $settle
     * @param mixed $gateway
     * @param mixed $api
     *
     * @return NoHoldPayReconcile|null
     */
    private function buildReconciler($idShop, $store, $settle, $gateway, $api)
    {
        try {
            return new NoHoldPayReconcile(
                $api,
                $store,
                $settle,
                $gateway,
                new NoHoldPayStates($this->name),
                new NoHoldPaySchemaLocks(),
                new NoHoldPaySystemClock(),
                // Read against the payment's own shop rather than the ambient
                // one. The pass checks it against the states that actually
                // restore stock and refuses rather than closing an order into a
                // state that strands the inventory, so a wrong value here costs
                // a note and never the merchant's stock.
                (int) $this->shopConfig(NoHoldPaySettings::KEY_STATE_CANCELLED, $idShop)
            );
        } catch (\Throwable $e) {
            $this->logSwallowedFailure(
                'maintenance_unwired',
                'The NoHoldPay background sweep could not be started',
                $e
            );

            return null;
        }
    }

    /**
     * Bind the orders of any payment whose link rows went missing.
     *
     * THE ORDER EXISTS AND NOTHING NAMES IT. The checkout creates the
     * PrestaShop order and then binds it, and between those two steps is a
     * window: a read that fails there leaves the order in the awaiting status
     * holding its reserved stock, invisible to both of this module's order
     * panels - which resolve an order to its payment through the link table -
     * and untouchable by the pass, which walks the other way and finds an empty
     * order set. The buyer is sent back rather than to pay, so if they never
     * return nothing ever fixes it. This is what fixes it without them.
     *
     * ANCHORED ON THE REFERENCE THE ROW ITSELF STORED, and on the cart beside
     * it. The reference column of the orders table is indexed without a unique
     * constraint, so two carts can collide on one reference and a payment that
     * adopted a stranger's order would move that order's status on every later
     * event. An order already naming some other payment is left alone as well,
     * so a repair can never be the thing that puts one order behind two
     * payments - which is the shape a double credit has.
     *
     * A row that never got as far as storing a reference is deliberately NOT
     * repaired here. Those are the ones where order creation itself raised
     * part-way, so the orders that exist may be some of a multi-package cart
     * rather than all of it, and handing the buyer a checkout for the whole
     * cart against half an order set takes money for goods nobody will ship.
     *
     * Best effort throughout. This rides somebody's page load and its own
     * caller has already decided what to answer, so a repair that cannot be
     * made is left for the next pass.
     *
     * @param mixed $store the caller's store
     * @param array $rows  the candidate pool, as selected
     *
     * @return int how many orders were bound
     */
    private function bindOrphanedOrders($store, array $rows)
    {
        $bound = 0;

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $idRow = isset($row['id_nhp_payment']) ? (int) $row['id_nhp_payment'] : 0;
            $idCart = isset($row['id_cart']) ? (int) $row['id_cart'] : 0;
            $reference = isset($row['order_reference']) ? trim((string) $row['order_reference']) : '';
            if ($idRow < 1 || $idCart < 1 || $reference === '') {
                continue;
            }

            // The cheap conjunct first. A payment that already has its orders
            // is the ordinary case, and it costs one indexed lookup to say so.
            if ($store->ordersForPayment($idRow) !== array()) {
                continue;
            }

            $orders = $this->ordersForReference($reference, $idCart);
            if ($orders === array()) {
                continue;
            }

            // ALL of them or none. One cart can be several orders under one
            // reference, and an order already naming some other payment is not
            // this one's to take - binding the rest of the set anyway would
            // split one order set across two payments, which is a worse state
            // than the one being repaired. Checked over the whole set before
            // anything is written, so a refusal leaves nothing half done.
            $claimed = false;
            foreach ($orders as $idOrder) {
                if ($store->paymentForOrder($idOrder) !== null) {
                    $claimed = true;
                    break;
                }
            }
            if ($claimed) {
                continue;
            }

            foreach ($orders as $idOrder) {
                $store->linkOrder($idRow, $idOrder);
                ++$bound;
            }
        }

        if ($bound > 0) {
            // NOT gated by the debug toggle. An order that was invisible until
            // now has just become visible, and a merchant looking at a payment
            // that gained an order out of nowhere deserves the line that says
            // when and why.
            NoHoldPayLog::warning(
                'NoHoldPay bound orders that were created without a link to the payment that paid for them.',
                array('orders' => $bound)
            );
        }

        return $bound;
    }

    /**
     * The orders carrying this reference for this cart.
     *
     * The cart is in the statement and not only in a filter afterwards, for the
     * reason the repair above records: the reference column is indexed without
     * a unique constraint.
     *
     * Master handle, query cache off. The rows this reads are ones an earlier
     * request created and a cached answer here is a repair that binds nothing
     * and reports that it did.
     *
     * @param string $reference
     * @param int    $idCart
     *
     * @return int[] order ids, never null
     */
    private function ordersForReference($reference, $idCart)
    {
        $rows = null;

        try {
            $sql = 'SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders`'
                . " WHERE `reference` = '" . pSQL((string) $reference) . "'"
                . ' AND `id_cart` = ' . (int) $idCart;

            $rows = Db::getInstance(true)->executeS($sql, true, false);
        } catch (\Throwable $e) {
            return array();
        }

        if (!is_array($rows)) {
            return array();
        }

        $out = array();
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id_order'])) {
                continue;
            }
            $idOrder = (int) $row['id_order'];
            if ($idOrder > 0 && !in_array($idOrder, $out, true)) {
                $out[] = $idOrder;
            }
        }

        return $out;
    }

    /**
     * Write down what one pass did.
     *
     * The ordinary line is INFORMATIONAL and therefore gated by the merchant's
     * debug toggle, because a shop crediting payments all day would otherwise
     * get one row per hour per shop forever. A pass that stopped on an error is
     * NOT gated: an error suppressed by a logging preference is a fault nobody
     * is ever told about, which is the exact failure this module's whole
     * merchant-visible channel exists to prevent.
     *
     * The per-row outcomes are deliberately not written. They are keyed by row
     * id and a batch of them buries the two numbers that matter.
     *
     * @param array $report
     * @param array $retention
     *
     * @return void
     */
    private function reportMaintenance(array $report, array $retention)
    {
        $counts = isset($report['counts']) && is_array($report['counts']) ? $report['counts'] : array();
        $outcomes = array();
        foreach ($counts as $outcome => $howMany) {
            $outcomes[] = (string) $outcome . '=' . (int) $howMany;
        }

        $context = array(
            'selected' => isset($report['selected']) ? (int) $report['selected'] : 0,
            'examined' => isset($report['examined']) ? (int) $report['examined'] : 0,
            'stopped' => isset($report['stopped']) ? (string) $report['stopped'] : '',
            'outcomes' => implode(' ', $outcomes),
            'pruned' => !empty($retention['ran']),
            'retention_days' => isset($retention['days']) ? (int) $retention['days'] : 0,
            'credit_in_flight' => !empty($report['credit_in_flight']),
        );

        $retentionError = isset($retention['error']) && is_string($retention['error']) ? $retention['error'] : '';
        if ($retentionError !== '') {
            NoHoldPayLog::warning(
                'NoHoldPay could not prune its own delivery history.',
                array('reason' => $retentionError)
            );
        }

        if (isset($report['stopped']) && $report['stopped'] === NoHoldPayReconcile::STOPPED_ERROR) {
            $context['error'] = isset($report['error']) ? (string) $report['error'] : '';
            NoHoldPayLog::warning('NoHoldPay stopped a background sweep on an error.', $context);

            return;
        }

        NoHoldPayLog::info('NoHoldPay ran a background sweep.', $context);
    }

    /**
     * Write down a sweep that refused to start on an unproven structure.
     *
     * NOT gated by the debug toggle, unlike the ordinary sweep line. This is
     * the safety net declining to run, on a shop whose tables cannot be proven
     * to carry the key that stops one payment being recorded twice, and a
     * refusal nobody is ever told about is the failure this module's whole
     * merchant-visible channel exists to prevent. The self-check panel on the
     * same page names which table or index is wrong, so nothing is repeated
     * here beyond the marker the report carries.
     *
     * The retention delete already ran, so it is reported the same way the
     * ordinary line reports it.
     *
     * @param array $schema    the structure report that refused
     * @param array $retention what the prune did before the refusal
     *
     * @return void
     */
    private function reportSchemaUnverifiedSweep(array $schema, array $retention)
    {
        NoHoldPayLog::warning(
            'NoHoldPay did not run a background sweep, because it could not prove that its own database tables'
                . ' carry the keys that stop one payment being recorded twice.',
            array(
                'error' => isset($schema['error']) ? (string) $schema['error'] : '',
                'pruned' => !empty($retention['ran']),
                'retention_days' => isset($retention['days']) ? (int) $retention['days'] : 0,
            )
        );
    }

    /**
     * Record why something this module renders or installs refused to run.
     *
     * Every caller shows the merchant a short message that points at the shop
     * log, so this is what makes that message true. The exception itself never
     * reaches the page: it carries absolute paths, and the configuration page
     * is one a merchant screenshots into a support thread.
     *
     * The logger scrubs registered secrets, and armLogScrubbing() has already
     * run at every entry point that reaches here, so a credential that somehow
     * appears inside an exception message is redacted rather than stored.
     *
     * @param string     $failureClass throttle key, never blank
     * @param string     $what         what refused, in the merchant's terms
     * @param \Throwable $e
     *
     * @return void
     */
    private function logSwallowedFailure($failureClass, $what, $e)
    {
        try {
            NoHoldPayLog::error(
                $failureClass,
                $what,
                array(
                    'exception' => get_class($e),
                    'reason' => $e->getMessage(),
                    'where' => basename($e->getFile()) . ':' . $e->getLine(),
                )
            );
        } catch (\Throwable $ignored) {
            // Logging is never allowed to be the thing that breaks a page.
            return;
        }
    }

    /**
     * The sanitizer every stored scalar has to survive unchanged.
     *
     * Public and static because it is handed to the settings layer as a
     * callable. It answers with something that is not a string when pSQL is not
     * available, which the settings layer reads as a refusal - the write is
     * then rejected rather than allowed through unproven.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    public static function sanitizerProbe($value)
    {
        if (!function_exists('pSQL')) {
            return null;
        }

        return pSQL((string) $value);
    }

    // -----------------------------------------------------------------------
    // Install internals
    // -----------------------------------------------------------------------

    /**
     * @return bool
     */
    private function installSteps()
    {
        if (!parent::install()) {
            return false;
        }

        if (!NoHoldPaySchema::install()) {
            return $this->abandonInstall($this->trans(
                'The NoHoldPay database tables could not be created. Check that the database user may create tables.',
                array(),
                'Modules.Noholdpay.Admin'
            ));
        }
        NoHoldPaySchema::forget();
        NoHoldPaySchema::setSchemaVersion(NoHoldPaySchema::SCHEMA_VERSION);

        $states = new NoHoldPayStates($this->name);
        foreach ($states->install() as $stateId) {
            if ((int) $stateId < 1) {
                return $this->abandonInstall($this->trans(
                    'The NoHoldPay order statuses could not be created, so orders would have nowhere to go.',
                    array(),
                    'Modules.Noholdpay.Admin'
                ));
            }
        }

        foreach (NoHoldPaySettings::hooks() as $hook) {
            if (!$this->registerHook($hook)) {
                return $this->abandonInstall($this->trans(
                    'NoHoldPay could not register the %hook% hook, so it would not appear at the checkout.',
                    array('%hook%' => $hook),
                    'Modules.Noholdpay.Admin'
                ));
            }
        }

        if (!$this->seedConfiguration($states)) {
            return $this->abandonInstall($this->trans(
                'The NoHoldPay settings could not be written. Check that the configuration table is writable.',
                array(),
                'Modules.Noholdpay.Admin'
            ));
        }

        return true;
    }

    /**
     * @param string $message
     *
     * @return bool always false, so callers can return it directly
     */
    private function abandonInstall($message)
    {
        $this->_errors[] = $message;

        try {
            parent::uninstall();
        } catch (\Throwable $e) {
            // The install has already failed. A throw from the cleanup would
            // replace the reason the merchant needs with one about the cleanup.
            return false;
        }

        return false;
    }

    /**
     * Write the defaults for keys this shop does not already carry.
     *
     * Never overwrites. A reinstall over a working shop keeps the merchant's
     * API key, their replay window and their status choices.
     *
     * @param NoHoldPayStates $states
     *
     * @return bool
     */
    private function seedConfiguration(NoHoldPayStates $states)
    {
        $ok = true;

        foreach (NoHoldPaySettings::defaults() as $key => $value) {
            if (Configuration::hasKey($key)) {
                continue;
            }
            if (!$this->writeScalar($key, $value, false)) {
                $ok = false;
            }
        }

        $abandonment = array_values($states->abandonmentStateIds());
        $seed = array(
            NoHoldPaySettings::KEY_STATE_CANCELLED => (int) Configuration::getGlobalValue(
                NoHoldPayStates::CANCELLED_STATE_KEY
            ),
            NoHoldPaySettings::KEY_STATE_FAILED => (int) Configuration::getGlobalValue(
                NoHoldPayStates::FAILED_STATE_KEY
            ),
        );
        foreach ($seed as $key => $default) {
            if (Configuration::hasKey($key)) {
                continue;
            }
            // A status that cannot be resolved leaves the key UNSET rather than
            // failing the install. The merchant cannot fix an install that
            // refuses, and they can fix a picker the self-check has flagged, so
            // the unresolvable case is reported rather than blocking.
            $id = NoHoldPaySettings::normaliseStateId($default, $abandonment, $default);
            if ($id < 1) {
                continue;
            }
            if (!$this->writeScalar($key, (string) $id, false)) {
                $ok = false;
            }
        }

        if (!Configuration::hasKey(NoHoldPaySettings::KEY_STATE_REFUNDED)) {
            $refund = (int) Configuration::getGlobalValue('PS_OS_REFUND');
            if ($refund > 0 && !$this->writeScalar(NoHoldPaySettings::KEY_STATE_REFUNDED, (string) $refund, false)) {
                $ok = false;
            }
        }

        return $this->ensureUrlToken() && $this->ensureInstallToken() && $ok;
    }

    /**
     * Mint the webhook URL token once, and never again.
     *
     * Kept across an uninstall on purpose. The merchant pastes this URL into
     * their NoHoldPay dashboard, and a token that changed on every reinstall
     * would silently point the platform at an address this shop now rejects.
     *
     * @return bool
     */
    private function ensureUrlToken()
    {
        if (NoHoldPaySettings::isUrlToken(Configuration::getGlobalValue(NoHoldPaySettings::KEY_URL_TOKEN))) {
            return true;
        }

        $token = null;
        try {
            $token = NoHoldPaySettings::urlTokenFromBytes(random_bytes(NoHoldPaySettings::URL_TOKEN_BYTES));
        } catch (\Throwable $e) {
            // random_bytes throws when the platform has no usable source of
            // randomness. A guessable webhook token is not an acceptable
            // degraded mode, so this is a refusal.
            $token = null;
        }

        if ($token === null) {
            return false;
        }

        return $this->writeScalar(NoHoldPaySettings::KEY_URL_TOKEN, $token, true);
    }

    /**
     * Mint the reference token once, and never again.
     *
     * It is what makes an order reference unique across installs, and two shops
     * sharing one API key both number a cart 42, so without it one shop's
     * conflict recovery would adopt the other shop's payment.
     *
     * Kept across an uninstall for a stronger reason than the webhook token is.
     * Every reference this install has ever sent carries it, so a new token
     * would orphan every payment still open at the moment of the reinstall.
     *
     * @return bool
     */
    private function ensureInstallToken()
    {
        if (NoHoldPayCheckout::isInstallToken(Configuration::getGlobalValue(NoHoldPaySettings::KEY_INSTALL_TOKEN))) {
            return true;
        }

        $token = null;
        try {
            $token = NoHoldPayCheckout::installTokenFromBytes(
                random_bytes(NoHoldPayCheckout::INSTALL_TOKEN_BYTES)
            );
        } catch (\Throwable $e) {
            // random_bytes throws when the platform has no usable source of
            // randomness. A predictable reference family is what lets one shop
            // guess another's, so this is a refusal rather than a fallback.
            $token = null;
        }

        if ($token === null) {
            return false;
        }

        return $this->writeScalar(NoHoldPaySettings::KEY_INSTALL_TOKEN, $token, true);
    }

    /**
     * Write one scalar, or refuse.
     *
     * Both gates run on every write. The alphabet check is the one a reader can
     * reason about, and the fixed-point check against the shop's own sanitizer
     * is the authority.
     *
     * @param string $key
     * @param mixed  $value
     * @param bool   $global
     *
     * @return bool
     */
    private function writeScalar($key, $value, $global)
    {
        $value = is_int($value) ? (string) $value : $value;

        if (!NoHoldPaySettings::isStorableScalar($value)) {
            return false;
        }
        if (!NoHoldPaySettings::isFixedPoint($value, array('NoHoldPay', 'sanitizerProbe'))) {
            return false;
        }

        try {
            if ($global) {
                return (bool) Configuration::updateGlobalValue($key, $value);
            }

            return (bool) Configuration::updateValue($key, $value);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @return array the shop context to restore afterwards
     */
    private function enterAllShopsContext()
    {
        $none = array('context' => null, 'id_shop' => 0);
        $restore = $none;

        try {
            if (!Shop::isFeatureActive()) {
                return $none;
            }
            $restore['context'] = Shop::getContext();
        } catch (\Throwable $e) {
            return $none;
        }

        try {
            // Answers with nothing useful while the context is already all-shops,
            // and that is a fine answer: there is then nothing to restore.
            $restore['id_shop'] = (int) Shop::getContextShopID();
        } catch (\Throwable $e) {
            $restore['id_shop'] = 0;
        }

        try {
            Shop::setContext(Shop::CONTEXT_ALL);
        } catch (\Throwable $e) {
            return $none;
        }

        return $restore;
    }

    /**
     * @param array $restore
     *
     * @return void
     */
    private function leaveAllShopsContext(array $restore)
    {
        if ($restore['context'] === null) {
            return;
        }

        try {
            if ((int) $restore['context'] === Shop::CONTEXT_SHOP && (int) $restore['id_shop'] > 0) {
                Shop::setContext(Shop::CONTEXT_SHOP, (int) $restore['id_shop']);

                return;
            }
            Shop::setContext((int) $restore['context']);
        } catch (\Throwable $e) {
            // Leaving the request in the all-shops context is untidy and
            // harmless. Throwing out of a successful install is not.
            return;
        }
    }

    // -----------------------------------------------------------------------
    // Saving
    // -----------------------------------------------------------------------

    /**
     * What stops this request writing the settings, in one sentence, or ''.
     *
     * Both halves are the ones the buttons on this page are already checked
     * against, asked here through the same two methods rather than through a
     * second wording of the same rule.
     *
     * THE PERMISSION HALF IS THE ONE THAT MATTERS. PrestaShop 9 serves the
     * configure page to an employee holding read rights on the module screen,
     * because the route is guarded by read OR create OR update OR delete, so a
     * view-only employee reaches this module's own code. The buttons refuse
     * them and the save did not, and what the save writes is the API key, the
     * webhook secret and the address this module sends them to.
     *
     * The token half is a second gate rather than the first. PrestaShop checks
     * its own token in the address before any of this runs, on both majors, so
     * a request from another site never gets here. What this one adds is that
     * the write has to come from a form this page rendered for this employee,
     * which matters because the submit marker is read from the query string as
     * well as from the body, so the trigger can be a bare address.
     *
     * @return string '' when the write may go ahead
     */
    private function settingsSaveRefusal()
    {
        if (!$this->employeeMayConfigure()) {
            return $this->trans(
                'Your employee account is not allowed to change module settings, so nothing was saved.',
                array(),
                'Modules.Noholdpay.Admin'
            );
        }

        // The EMPLOYEE-BOUND page token, the same one the buttons echo back,
        // and not PrestaShop's own admin token. PrestaShop 9 randomises that
        // one per request - its own checker accepts every form of it, but two
        // readings of it are different strings, so a comparison between them
        // can never pass and every save would be refused.
        $token = $this->pageToken();
        $posted = Tools::getValue(self::TOKEN_FIELD, '');
        if ($token === '' || !is_string($posted) || !hash_equals($token, $posted)) {
            return $this->trans(
                'This page has expired, so nothing was saved. Reload it and try again.',
                array(),
                'Modules.Noholdpay.Admin'
            );
        }

        return '';
    }

    /**
     * Read the posted settings, refuse what cannot be stored, write the rest.
     *
     * A field the form did not post is left alone rather than defaulted. The
     * two credential fields are never rendered with their stored value, so an
     * empty one means "keep what is there" and not "erase it" - erasing a live
     * API key because the merchant saved the page after changing the replay
     * window would take the shop offline for a reason nobody could see.
     *
     * @return array errors, a list of merchant-facing sentences
     */
    private function saveSettings()
    {
        $errors = array();
        $values = array();

        $this->collectCredential($values, $errors, NoHoldPaySettings::KEY_API_KEY);
        $this->collectCredential($values, $errors, NoHoldPaySettings::KEY_WEBHOOK_SECRET);

        // Each of these is written only when the form actually carried the
        // field. Reading an absent field through a normaliser would write that
        // normaliser's fallback over the merchant's setting, which is how a
        // partial POST silently resets a shop.
        $postedBase = $this->posted(NoHoldPaySettings::KEY_API_BASE);
        if ($postedBase !== null) {
            $base = NoHoldPaySettings::normaliseApiBase($postedBase);
            if ($base === null) {
                $errors[] = $this->trans(
                    'The API endpoint was refused and left unchanged. Use an https address, or clear the field to'
                        . ' use the NoHoldPay endpoint this module ships with.',
                    array(),
                    'Modules.Noholdpay.Admin'
                );
            } else {
                $values[NoHoldPaySettings::KEY_API_BASE] = $base;
            }
        }

        $postedTolerance = $this->posted(NoHoldPaySettings::KEY_WEBHOOK_TOLERANCE);
        if ($postedTolerance !== null) {
            $values[NoHoldPaySettings::KEY_WEBHOOK_TOLERANCE] = NoHoldPaySettings::normaliseTolerance(
                $postedTolerance
            );
        }

        $postedMinimum = $this->posted(NoHoldPaySettings::KEY_MINIMUM_TOTAL);
        if ($postedMinimum !== null) {
            $minimum = NoHoldPaySettings::normaliseMinimumTotal($postedMinimum);
            if ($minimum === null) {
                $errors[] = $this->trans(
                    'The minimum order total was refused and left unchanged. Enter a plain amount such as 25.00,'
                        . ' or 0 for no minimum.',
                    array(),
                    'Modules.Noholdpay.Admin'
                );
            } else {
                $values[NoHoldPaySettings::KEY_MINIMUM_TOTAL] = $minimum;
            }
        }

        $postedCatchAll = $this->posted(NoHoldPaySettings::KEY_CATCH_ALL);
        if ($postedCatchAll !== null) {
            $values[NoHoldPaySettings::KEY_CATCH_ALL] = NoHoldPaySettings::normaliseFlag($postedCatchAll);
        }

        $postedDebug = $this->posted(NoHoldPaySettings::KEY_DEBUG);
        if ($postedDebug !== null) {
            $values[NoHoldPaySettings::KEY_DEBUG] = NoHoldPaySettings::normaliseFlag($postedDebug);
        }

        $this->collectStates($values, $errors);

        foreach ($values as $key => $value) {
            if ($this->writeScalar($key, $value, false)) {
                continue;
            }
            $errors[] = $this->trans(
                'The %field% setting was refused and left unchanged, because this shop cannot store it without'
                    . ' altering the value. Remove any quote, backslash or angle bracket from it.',
                array('%field%' => $this->fieldLabel($key)),
                'Modules.Noholdpay.Admin'
            );
        }

        $this->armLogScrubbing();
        $this->clearFailureBanner($errors);

        return array('errors' => $errors);
    }

    /**
     * A clean save is the merchant's acknowledgement of the banner.
     *
     * The banner has to be clearable by SOMETHING, or a merchant who pastes the
     * right secret keeps reading that no order can be marked paid. This is the
     * moment to do it, and a successful settlement deliberately is not: several
     * of the recorded classes - a payment held for a human, a credit that did
     * not finish, a payment reversed on chain - describe one order that still
     * needs attention, and an unrelated payment settling afterwards disproves
     * none of them. Pressing Save on this page, having just read the banner, is
     * the one signal that means the merchant saw it.
     *
     * A save that reported an error clears nothing. The merchant did not finish
     * what they came to do, so nothing has been acknowledged.
     *
     * Anything still wrong re-records itself on the next delivery, so a clear
     * that was premature costs one attempt and never a hidden fault.
     *
     * @param array $errors the save's own refusals
     *
     * @return void
     */
    private function clearFailureBanner(array $errors)
    {
        if ($errors !== array()) {
            return;
        }

        try {
            NoHoldPayFailures::clear($this->store(), $this->currentShopId());

            // The row this request already read is now stale, and the panel
            // below is about to read it again. Dropping the memo is what stops
            // the page reporting a failure the merchant just cleared.
            $this->stateRowRead = false;
            $this->stateRow = null;
            $this->stateReadable = false;
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * @param array  $values
     * @param array  $errors
     * @param string $key
     *
     * @return void
     */
    private function collectCredential(array &$values, array &$errors, $key)
    {
        $posted = $this->posted($key);
        if (!is_string($posted) || trim($posted) === '') {
            return;
        }

        $normalised = $key === NoHoldPaySettings::KEY_API_KEY
            ? NoHoldPaySettings::normaliseApiKey($posted)
            : NoHoldPaySettings::normaliseSecret($posted);

        if ($normalised === null || $normalised === '') {
            $errors[] = $key === NoHoldPaySettings::KEY_API_KEY
                ? $this->trans(
                    'The API key was refused and left unchanged. A NoHoldPay key begins with pk_live_ or pk_test_'
                        . ' and carries no spaces.',
                    array(),
                    'Modules.Noholdpay.Admin'
                )
                : $this->trans(
                    'The webhook secret was refused and left unchanged. Copy it again from your NoHoldPay'
                        . ' dashboard, with no spaces around it.',
                    array(),
                    'Modules.Noholdpay.Admin'
                );

            return;
        }

        $values[$key] = $normalised;
    }

    /**
     * The two abandonment statuses, and the refund status.
     *
     * The abandonment pair is constrained to the two statuses that return the
     * reserved stock to the catalogue. Every other status - including
     * PrestaShop's own Refunded, and every status that counts as a valid order -
     * leaves the inventory held with no error anywhere, discovered weeks later
     * as stock that never came back. The picker only offers the two, and this
     * re-checks the posted id against the same list, because a select element
     * is a suggestion and the request body is not.
     *
     * @param array $values
     * @param array $errors
     *
     * @return void
     */
    private function collectStates(array &$values, array &$errors)
    {
        $states = new NoHoldPayStates($this->name);
        $allowed = array_values($states->abandonmentStateIds());

        $pairs = array(
            NoHoldPaySettings::KEY_STATE_CANCELLED => NoHoldPayStates::CANCELLED_STATE_KEY,
            NoHoldPaySettings::KEY_STATE_FAILED => NoHoldPayStates::FAILED_STATE_KEY,
        );

        foreach ($pairs as $key => $fallbackKey) {
            $posted = $this->posted($key);
            if ($posted === null) {
                continue;
            }

            // The fallback is the merchant's own current choice first, and the
            // shop's core status only when there is nothing stored yet. Falling
            // straight to the core status would quietly undo a deliberate pick
            // every time a POST arrived without the field.
            $fallback = (int) Configuration::get($key);
            if ($fallback < 1) {
                $fallback = (int) Configuration::getGlobalValue($fallbackKey);
            }

            $id = NoHoldPaySettings::normaliseStateId($posted, $allowed, $fallback);
            if ($id < 1) {
                $errors[] = $this->trans(
                    'The %field% status was refused and left unchanged. Only the two statuses offered in that list'
                        . ' return the reserved stock to your catalogue.',
                    array('%field%' => $this->fieldLabel($key)),
                    'Modules.Noholdpay.Admin'
                );
                continue;
            }
            $values[$key] = (string) $id;
        }

        $postedRefund = $this->posted(NoHoldPaySettings::KEY_STATE_REFUNDED);
        if ($postedRefund === null) {
            return;
        }

        $refundId = NoHoldPaySettings::normaliseStateId(
            $postedRefund,
            $this->allOrderStateIds(),
            (int) Configuration::get(NoHoldPaySettings::KEY_STATE_REFUNDED)
        );
        if ($refundId < 1) {
            $errors[] = $this->trans(
                'The refunded status was refused and left unchanged. Pick a status that exists on this shop.',
                array(),
                'Modules.Noholdpay.Admin'
            );

            return;
        }

        // Re-checked here and not only in the list that offered it. A select
        // element is a suggestion and the request body is not, and the ids this
        // refuses are the ones this module drives itself while a payment is in
        // progress - so a refunded order moved into one of them would have the
        // module reporting a payment it is no longer waiting for.
        if ($states->isOurStateId($refundId)) {
            $errors[] = $this->trans(
                'The refunded status was refused and left unchanged. The NoHoldPay crypto statuses cannot be used'
                    . ' here, because this module sets those itself while a payment is in progress.',
                array(),
                'Modules.Noholdpay.Admin'
            );

            return;
        }
        $values[NoHoldPaySettings::KEY_STATE_REFUNDED] = (string) $refundId;
    }

    /**
     * One posted value, or null when the form did not carry the field.
     *
     * null and the empty string mean different things everywhere in this file,
     * so the default is null rather than PrestaShop's false.
     *
     * @param string $key
     *
     * @return mixed
     */
    private function posted($key)
    {
        return Tools::getValue($key, null);
    }

    /**
     * @param string $key
     *
     * @return string
     */
    private function fieldLabel($key)
    {
        $labels = $this->fieldLabels();

        return isset($labels[$key]) ? $labels[$key] : $key;
    }

    /**
     * @return array key to label
     */
    private function fieldLabels()
    {
        return array(
            NoHoldPaySettings::KEY_API_KEY => $this->trans('API key', array(), 'Modules.Noholdpay.Admin'),
            NoHoldPaySettings::KEY_API_BASE => $this->trans('API endpoint', array(), 'Modules.Noholdpay.Admin'),
            NoHoldPaySettings::KEY_WEBHOOK_SECRET => $this->trans(
                'Webhook secret',
                array(),
                'Modules.Noholdpay.Admin'
            ),
            NoHoldPaySettings::KEY_WEBHOOK_TOLERANCE => $this->trans(
                'Webhook replay window',
                array(),
                'Modules.Noholdpay.Admin'
            ),
            NoHoldPaySettings::KEY_MINIMUM_TOTAL => $this->trans(
                'Minimum order total',
                array(),
                'Modules.Noholdpay.Admin'
            ),
            // NAMED FOR WHAT THE BUYER SEES. "Ungrouped payment option" is this
            // module's own word for it and appears nowhere a merchant can look
            // at, so the label quotes the text that actually lands at the
            // checkout instead.
            NoHoldPaySettings::KEY_CATCH_ALL => $this->trans(
                'Show "Pay with cryptocurrency"',
                array(),
                'Modules.Noholdpay.Admin'
            ),
            NoHoldPaySettings::KEY_DEBUG => $this->trans('Debug logging', array(), 'Modules.Noholdpay.Admin'),
            NoHoldPaySettings::KEY_STATE_CANCELLED => $this->trans(
                'Cancelled payment',
                array(),
                'Modules.Noholdpay.Admin'
            ),
            NoHoldPaySettings::KEY_STATE_FAILED => $this->trans(
                'Failed payment',
                array(),
                'Modules.Noholdpay.Admin'
            ),
            NoHoldPaySettings::KEY_STATE_REFUNDED => $this->trans(
                'Refunded payment',
                array(),
                'Modules.Noholdpay.Admin'
            ),
        );
    }

    // -----------------------------------------------------------------------
    // The form
    // -----------------------------------------------------------------------

    /**
     * @return string
     */
    private function renderSettingsForm()
    {
        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->show_toolbar = false;
        $helper->submit_action = self::SUBMIT_SETTINGS;

        // ABSOLUTE, built by core, because a relative action is resolved by the
        // browser against the address it is already on and the two majors do not
        // serve this page from the same address.
        //
        // PrestaShop 8 serves it from the legacy entry point, where
        // "index.php?controller=AdminModules" resolves back onto itself and the
        // POST arrives. PrestaShop 9 serves it from the migrated route, whose
        // own path ends in the module name, so the SAME string resolves to a
        // .php address underneath that route which the web server answers with
        // 404 - and pressing Save goes nowhere at all, silently, on the one page
        // a merchant fixes this module from. With no settings stored the module
        // then withholds the payment method, so the visible symptom is a method
        // that never appears and a Save button that cannot bring it back.
        //
        // Core's builder answers the legacy address on 8 and the migrated route
        // on 9, and both take a POST directly. That is not an assumption: it is
        // the same address the Re-verify button on an order page already posts
        // to on both majors.
        //
        // It already carries the token core checks, so nothing is appended to
        // it - the empty token is what stops the template adding a second one.
        // The fallback keeps the old relative address for a shop where the
        // builder cannot answer at all, and that one still needs the token.
        $action = $this->configureActionUrl();
        $helper->currentIndex = $action !== '' ? $action : $this->configureUrl();
        $helper->token = $action !== '' ? '' : $this->adminToken();
        $helper->default_form_language = (int) $this->context->language->id;
        $helper->tpl_vars = array(
            'fields_value' => $this->formValues(),
            'languages' => $this->formLanguages(),
            'id_language' => (int) $this->context->language->id,
        );

        return $helper->generateForm($this->settingsFieldsets());
    }

    /**
     * One fieldset, one panel, one Save.
     *
     * IT WAS FOUR, AND ALL FOUR ALWAYS POSTED TOGETHER. Core's form template
     * opens a single form element and loops every fieldset INSIDE it, so four
     * fieldsets were four panels sharing one form and one set of fields. Read in
     * the core template on 8.0.5, 8.2.7 and 9.1.4 rather than assumed, and
     * confirmed in a browser: the rendered page carried one form element with
     * four submit buttons in it. Nothing was ever discarded by pressing the
     * wrong one.
     *
     * What was wrong with it was that a merchant could not know that. Four
     * buttons saying the same word are four decisions where the page only ever
     * had one, and four bordered panels made the settings look like four
     * unrelated screens. So the panels are gone and the button is one.
     *
     * Splitting this into two form elements is still the thing that WOULD lose
     * an edit, and the reason is not obvious: the save is written to tolerate a
     * partial post, so two forms would each save cleanly and each silently
     * discard whatever the merchant typed in the other one.
     *
     * @return array
     */
    private function settingsFieldsets()
    {
        return array($this->settingsFieldset());
    }

    /**
     * @return array
     */
    private function settingsFieldset()
    {
        $form = array(
            'legend' => array(
                'title' => $this->accountLegend(),
                'icon' => 'icon-key',
            ),
        );

        // KEY ORDER IS RENDER ORDER. Core walks the fieldset array in insertion
        // order and prints each key where it finds it, so a description added
        // after the inputs renders UNDER them - under the Save button, in fact,
        // which is why this is assembled in order rather than appended to.
        //
        // Only on a multistore installation, where it is a fact the merchant
        // cannot otherwise see. Every setting on this page is stored per shop,
        // and there is nothing else on the screen that says which shop is being
        // configured.
        $shopName = $this->currentShopName();
        if ($shopName !== '') {
            $form['description'] = $this->trans(
                'These settings apply to the shop %shop% only. Each shop in this installation has its own API'
                    . ' key and its own webhook address.',
                array('%shop%' => $shopName),
                'Modules.Noholdpay.Admin'
            );
        }

        // The page token first among the inputs. It only has to be posted once,
        // and this is now the only fieldset there is.
        //
        // FOUR FIELDS ARE VISIBLE and six are behind the two disclosures the
        // last entry carries. The four are the ones that decide whether this
        // module appears at a checkout at all: a key, a secret, the total a cart
        // has to reach and whether anything is offered when no coin group is.
        $form['input'] = array_merge(
            array($this->pageTokenInput()),
            $this->accountInputs(),
            $this->checkoutInputs(),
            array($this->disclosureInput())
        );
        $form['submit'] = $this->saveButton();

        return array('form' => $form);
    }

    /**
     * The one Save button on the page.
     *
     * The class core uses for its own configuration screens, deliberately, and
     * not a primary variant. The admin theme already draws a panel-footer button
     * as the emphatic one, and this page now has exactly one of them, so the
     * emphasis comes from being alone rather than from a class of ours.
     *
     * @return array
     */
    private function saveButton()
    {
        return array(
            'title' => $this->trans('Save', array(), 'Modules.Noholdpay.Admin'),
            'class' => 'btn btn-default pull-right',
        );
    }

    /**
     * The account panel's heading, carrying the mode this shop is in.
     *
     * The mode is decided by the key prefix and by nothing else, and it is the
     * one fact a merchant most needs at the moment they are looking at the key
     * field. A key stored with an unrecognised prefix gets no suffix at all: the
     * self-check already reports that as a fault, and inventing a third mode
     * word here would give it a second name.
     *
     * @return string
     */
    private function accountLegend()
    {
        $stored = trim((string) Configuration::get(NoHoldPaySettings::KEY_API_KEY));
        if ($stored === '') {
            return $this->trans('NoHoldPay account (not connected)', array(), 'Modules.Noholdpay.Admin');
        }

        $mode = NoHoldPayApi::keyMode($stored);
        if ($mode === 'test') {
            return $this->trans('NoHoldPay account (test mode)', array(), 'Modules.Noholdpay.Admin');
        }
        if ($mode === 'live') {
            return $this->trans('NoHoldPay account (live mode)', array(), 'Modules.Noholdpay.Admin');
        }

        return $this->trans('NoHoldPay account', array(), 'Modules.Noholdpay.Admin');
    }

    /**
     * The shop being configured, named only when there is more than one.
     *
     * STRIPPED RATHER THAN ESCAPED, and that is the whole reason this is a
     * method. The name is merchant text and core renders a fieldset description
     * as raw markup, so it cannot go through unaltered - but escaping it here is
     * not the fix either: the sentence it lands in goes through trans(), which
     * escapes on PrestaShop 8 and does not on PrestaShop 9, so a pre-escaped
     * name renders its own entities as visible text on half the supported range.
     * Removing the five characters that could be markup is safe on both, and a
     * shop name is a label rather than data anything reads back.
     *
     * @return string '' on a single-shop installation, or when it cannot be read
     */
    private function currentShopName()
    {
        try {
            if (!Shop::isFeatureActive()) {
                return '';
            }
            if (!isset($this->context->shop) || !isset($this->context->shop->name)) {
                return '';
            }
            $name = preg_replace('/[^\x20-\x7E]/', '', (string) $this->context->shop->name);
            if (!is_string($name)) {
                return '';
            }
            $name = trim(str_replace(array('<', '>', '&', '"', "'"), '', $name));

            return strlen($name) > 60 ? substr($name, 0, 60) : $name;
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Is the stored refunded status one of this module's own crypto statuses?
     *
     * @return bool false when it cannot be decided, so an unreadable state list
     *              does not raise a warning about a fault nobody proved
     */
    private function refundStateIsOurs()
    {
        try {
            $states = new NoHoldPayStates($this->name);

            return (bool) $states->isOurStateId((int) Configuration::get(NoHoldPaySettings::KEY_STATE_REFUNDED));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The employee-bound page token, carried by the settings form.
     *
     * A hidden input and not a query parameter on the form action. The action
     * becomes the address of the page the save lands on, so a token put there
     * travels on to every third party the resulting page loads a resource from,
     * in the Referer header. A posted field goes nowhere but this shop.
     *
     * No label and no value here. The template renders a hidden input from the
     * type and the name alone and takes its value out of the form values, which
     * is where this one is filled in.
     *
     * @return array
     */
    private function pageTokenInput()
    {
        return array(
            'type' => 'hidden',
            'name' => self::TOKEN_FIELD,
        );
    }

    /**
     * The two credential rows.
     *
     * WHETHER A CREDENTIAL IS STORED IS SAID INSIDE THE CONTROL. Both fields
     * render empty and must - core's password input hardcodes value="" and a
     * secret in the page source is a secret in every proxy and browser cache
     * between the merchant and their shop. But an empty box with the news
     * underneath it in small grey text reads as "nothing was saved", and it was
     * reported as a bug on a shop that had a key. The placeholder says it
     * instead, in the box the merchant is looking at, and the help text below is
     * left to say only the things a placeholder cannot.
     *
     * @return array
     */
    private function accountInputs()
    {
        // Whether a key is stored is decided by the VALUE, and the fingerprint
        // only decides whether the prefix can be named. Deriving both from the
        // fingerprint is what had this field saying no key was stored on a shop
        // whose self-check, three rows up the same page, said one was: the
        // fingerprint answers nothing for a key too short to have a body, and
        // nothing in the save enforces a minimum length.
        $stored = trim((string) Configuration::get(NoHoldPaySettings::KEY_API_KEY));
        $fingerprint = NoHoldPaySettings::keyFingerprint($stored);
        if ($stored === '') {
            // A format hint when there is nothing to report, because an empty
            // box on a shop with no key is not news and the prefix is the one
            // thing a merchant can check a pasted key against by eye.
            $keyPlaceholder = 'pk_live_ or pk_test_';
        } elseif ($fingerprint !== '') {
            $keyPlaceholder = $this->trans(
                '%prefix% is stored. Leave blank to keep it.',
                array('%prefix%' => $fingerprint),
                'Modules.Noholdpay.Admin'
            );
        } else {
            $keyPlaceholder = $this->trans(
                'A key is stored. Leave blank to keep it.',
                array(),
                'Modules.Noholdpay.Admin'
            );
        }

        $secretPlaceholder = trim((string) Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_SECRET)) === ''
            ? $this->trans(
                'Paste the signing secret from your NoHoldPay dashboard',
                array(),
                'Modules.Noholdpay.Admin'
            )
            : $this->trans(
                'A secret is stored. Leave blank to keep it.',
                array(),
                'Modules.Noholdpay.Admin'
            );

        return array(
            $this->credentialRow(
                NoHoldPaySettings::KEY_API_KEY,
                $keyPlaceholder,
                $this->trans(
                    'A pk_test_ key takes test payments only. Uninstalling the module is what removes a stored'
                        . ' key.',
                    array(),
                    'Modules.Noholdpay.Admin'
                )
            ),
            $this->credentialRow(
                NoHoldPaySettings::KEY_WEBHOOK_SECRET,
                $secretPlaceholder,
                $this->trans(
                    'Without it a confirmed payment can never be credited, so the module offers no payment method'
                        . ' at all rather than take money it could not record.',
                    array(),
                    'Modules.Noholdpay.Admin'
                )
            ),
        );
    }

    /**
     * One credential row, in core's own markup plus a placeholder.
     *
     * THE MARKUP IS WRITTEN HERE RATHER THAN BY CORE, and that is forced rather
     * than preferred. Core's password branch emits a fixed set of attributes and
     * placeholder is not among them, on 8.0, 8.2 and 9.1 alike, where the branch
     * is byte-identical. An html input is the one type core hands a module the
     * control markup of, and it still renders the label column and the help text
     * itself, so the row is core's in every respect but the one attribute.
     *
     * Everything below is what core writes for a password input: the same
     * wrapper, the same key icon, the same hardcoded empty value, the same
     * autocomplete refusal. form_group_class is what widens the row, and it has
     * to be, because that wrapper is the thing holding the field to 250px and no
     * value of the input's own class can reach it. A credential is 40 characters
     * and more, and reading one back after a paste is most of what a merchant
     * does on this page.
     *
     * @param string $name        a settings key, which is also the field name
     * @param string $placeholder already-translated, emitted into an attribute
     * @param string $help        already-translated help text
     *
     * @return array
     */
    private function credentialRow($name, $placeholder, $help)
    {
        $id = $this->escapeHtml($name);
        $placeholder = $this->attributeText($placeholder);

        return array(
            'type' => 'html',
            'name' => $name,
            'label' => $this->fieldLabel($name),
            'form_group_class' => 'nhp-credential-row',
            'desc' => $help,
            'html_content' => '<div class="input-group fixed-width-lg">'
                . '<span class="input-group-addon"><i class="icon-key"></i></span>'
                . '<input type="password" id="' . $id . '" name="' . $id . '" value=""'
                . ' autocomplete="off"'
                . ($placeholder === '' ? '' : ' placeholder="' . $placeholder . '"')
                . '>'
                . '</div>',
        );
    }

    /**
     * A translated sentence, made safe to sit inside a double-quoted attribute.
     *
     * STRIPPED RATHER THAN ESCAPED, for the reason the shop name a few methods
     * up is: the sentence has already been through trans(), which escapes on
     * PrestaShop 8 and does not on PrestaShop 9. Escaping it again would render
     * its own entities as visible text on half the supported range, and leaving
     * it alone would let a quote in a translation close the attribute early on
     * the other half. Removing the three characters that could do that is safe
     * on both, and no copy this module writes needs any of them.
     *
     * An entity produced by PrestaShop 8's own escaping survives intact, because
     * an attribute value is character-reference decoded by the parser - so an
     * apostrophe escaped upstream renders as an apostrophe here.
     *
     * @param mixed $value
     *
     * @return string
     */
    private function attributeText($value)
    {
        $value = is_string($value) ? $value : '';

        return trim(str_replace(array('"', '<', '>'), '', $value));
    }

    /**
     * @return array
     */
    private function checkoutInputs()
    {
        return array(
            array(
                'type' => 'text',
                'name' => NoHoldPaySettings::KEY_MINIMUM_TOTAL,
                'label' => $this->fieldLabel(NoHoldPaySettings::KEY_MINIMUM_TOTAL),
                'desc' => $this->trans(
                    'Carts below this total do not see NoHoldPay, and the buyer is told nothing. The figure is'
                        . ' compared against the cart total in the cart currency with no conversion, so leave it'
                        . ' at 0 on a shop that sells in several currencies.',
                    array(),
                    'Modules.Noholdpay.Admin'
                ),
                'class' => 'fixed-width-sm',
            ),
            array(
                'type' => 'switch',
                'name' => NoHoldPaySettings::KEY_CATCH_ALL,
                'label' => $this->fieldLabel(NoHoldPaySettings::KEY_CATCH_ALL),
                // The warning is the last sentence and stays whole. A merchant
                // who turns this off with no group enabled ends up with no
                // crypto method at their checkout and no error anywhere, and
                // softening that into a reassurance is how they find out from a
                // customer instead.
                'desc' => $this->trans(
                    'A payment method at your checkout offering every coin your API key allows. It is listed'
                        . ' after your coin groups, and named "Pay with another cryptocurrency" when any group'
                        . ' is enabled. Turning it off while no group is enabled leaves your shop with no crypto'
                        . ' payment method at all, and the buyer is told nothing.',
                    array(),
                    'Modules.Noholdpay.Admin'
                ),
                'is_bool' => true,
                'values' => array(
                    array('id' => 'nhp_catch_all_on', 'value' => 1, 'label' => $this->trans('Yes', array(), 'Modules.Noholdpay.Admin')),
                    array('id' => 'nhp_catch_all_off', 'value' => 0, 'label' => $this->trans('No', array(), 'Modules.Noholdpay.Admin')),
                ),
            ),
        );
    }

    // -----------------------------------------------------------------------
    // The two disclosures
    //
    // Six settings a merchant sets once and then never opens again sat in front
    // of the four that decide whether this module works at all. They are behind
    // a details element each now, which is the browser's own disclosure and
    // needs no script - so the page still collapses, still expands and still
    // saves with JavaScript turned off.
    //
    // THE MARKUP IS WRITTEN HERE RATHER THAN BY CORE, and that is forced. Core
    // renders every input inside its own div, so a details element opened by one
    // input and closed by a later one is closed by the HTML parser at the end of
    // the first input's div and wraps nothing. The only way to put a details
    // element around a group of fields in a core-rendered form is to hand core
    // the whole group as one html input, which is what this does.
    //
    // Every class below is one the back office already ships. Nothing here
    // invents a control - a merchant reading these rows is reading the same
    // markup PrestaShop draws on its own configuration screens.
    //
    // ESCAPING. Two kinds of value reach this markup and they are treated
    // differently on purpose. Anything from trans() is emitted as core emits it,
    // unescaped, because trans() escapes on PrestaShop 8 and does not on
    // PrestaShop 9 and escaping its result again turns an apostrophe into
    // visible markup on half the supported range. Everything else - an order
    // status a merchant named, an endpoint a merchant typed, every value and
    // every id - goes through escapeHtml.
    // -----------------------------------------------------------------------

    /**
     * The trailing input that carries both disclosures.
     *
     * @return array
     */
    private function disclosureInput()
    {
        return array(
            'type' => 'html',
            'name' => 'nhp_disclosures',
            'form_group_class' => 'nhp-disclosure-group',
            'html_content' => $this->statusDisclosure() . $this->advancedDisclosure(),
        );
    }

    /**
     * Order status mapping, collapsed.
     *
     * THE STOCK SENTENCE IS OUTSIDE THE DISCLOSURE, deliberately. It is the one
     * consequence on this page that a merchant cannot undo and cannot see: a
     * status that is not Canceled or Payment error keeps the reserved stock off
     * the catalogue for good and raises no error anywhere. A warning that is
     * only readable once somebody has opened the section is a warning the
     * merchant who most needed it never read, so it sits above the summary where
     * it is on the page whether the section is open or shut.
     *
     * The section OPENS ITSELF when the refunded status stored for this shop is
     * one this module drives, because that is a live fault rather than a setting
     * - the value causing it is no longer offered in the list, so a merchant
     * would never find it by looking.
     *
     * @return string
     */
    private function statusDisclosure()
    {
        $states = new NoHoldPayStates($this->name);
        $abandonment = $this->orderStateOptions(array_values($states->abandonmentStateIds()));
        $values = $this->formValues();

        $out = '<p class="nhp-disclosure-note">' . $this->trans(
            'Only Canceled and Payment error return the reserved stock to your catalogue. Any other status,'
                . ' including Refunded, holds the stock for good with no error anywhere, so the first two lists'
                . ' here are deliberately short.',
            array(),
            'Modules.Noholdpay.Admin'
        ) . '</p>';

        $broken = $this->refundStateIsOurs();
        if ($broken) {
            $out .= '<div class="alert alert-warning">' . $this->trans(
                'The refunded status stored for this shop is one of the NoHoldPay crypto statuses, which this'
                    . ' module sets itself while a payment is in progress. Nothing moves an order into it on a'
                    . ' refund. Pick a different status below and save.',
                array(),
                'Modules.Noholdpay.Admin'
            ) . '</div>';
        }

        // The three field names are named in the summary so that a merchant who
        // reaches for find-in-page still lands on this section while it is shut.
        $body = $this->selectRow(
            NoHoldPaySettings::KEY_STATE_CANCELLED,
            $abandonment,
            $values,
            $this->trans(
                'Used when NoHoldPay reports that a payment was cancelled before it confirmed.',
                array(),
                'Modules.Noholdpay.Admin'
            )
        );
        $body .= $this->selectRow(
            NoHoldPaySettings::KEY_STATE_FAILED,
            $abandonment,
            $values,
            $this->trans(
                'Used when NoHoldPay reports that a payment failed without confirming.',
                array(),
                'Modules.Noholdpay.Admin'
            )
        );
        // Exclusion, not an allowlist. Core's own refunded status is by design
        // not in the cancelled-or-error pair the two lists above use, and a shop
        // that named its own status for this is the common case, so the only
        // thing refused here is this module's own four crypto statuses. The last
        // sentence of the help text exists because a merchant who cannot find
        // one of them in the list would otherwise conclude the list is broken.
        $body .= $this->selectRow(
            NoHoldPaySettings::KEY_STATE_REFUNDED,
            $this->orderStateOptions(array(), array_values($states->resolveAll())),
            $values,
            $this->trans(
                'Used when NoHoldPay reports that a payment was refunded from your NoHoldPay dashboard. The'
                    . ' recorded payment is left in place and no credit slip is created, because the goods may'
                    . ' already have shipped and nothing in PrestaShop can undo either one. The four NoHoldPay'
                    . ' crypto statuses are not offered here, because this module sets those itself while a'
                    . ' payment is in progress.',
                array(),
                'Modules.Noholdpay.Admin'
            )
        );

        return $out . $this->disclosure(
            $this->trans(
                'Order status mapping: cancelled, failed and refunded payments',
                array(),
                'Modules.Noholdpay.Admin'
            ),
            $body,
            $broken
        );
    }

    /**
     * The three settings support asks about and nobody else touches.
     *
     * @return string
     */
    private function advancedDisclosure()
    {
        $values = $this->formValues();

        $body = $this->textRow(
            NoHoldPaySettings::KEY_API_BASE,
            $values,
            $this->trans(
                'Leave blank to use the endpoint this module ships with, %base%. An address this module will'
                    . ' not send a key to is refused rather than used.',
                array('%base%' => NoHoldPayApi::DEFAULT_BASE_URL),
                'Modules.Noholdpay.Admin'
            ),
            'nhp-wide'
        );
        $body .= $this->textRow(
            NoHoldPaySettings::KEY_WEBHOOK_TOLERANCE,
            $values,
            $this->trans(
                'How far a delivery timestamp may be from this server clock, in seconds, between %min% and'
                    . ' %max%. Widen it only after checking the clock. A window that keeps growing is a clock'
                    . ' that keeps drifting.',
                array(
                    '%min%' => (string) NoHoldPayWebhook::MIN_TOLERANCE,
                    '%max%' => (string) NoHoldPayWebhook::MAX_TOLERANCE,
                ),
                'Modules.Noholdpay.Admin'
            ),
            'fixed-width-sm'
        );
        $body .= $this->switchRow(
            NoHoldPaySettings::KEY_DEBUG,
            $values,
            $this->trans(
                'Writes one routine log entry per payment step. Refusals and errors are always logged whatever'
                    . ' this is set to. Credentials never reach the log.',
                array(),
                'Modules.Noholdpay.Admin'
            )
        );

        return $this->disclosure(
            $this->trans(
                'Advanced: API endpoint, webhook timestamp window, debug logging',
                array(),
                'Modules.Noholdpay.Admin'
            ),
            $body,
            false
        );
    }

    /**
     * One details element around a group of form rows.
     *
     * @param string $summary already-translated heading, emitted as core emits a label
     * @param string $body    rows built by the row helpers below
     * @param bool   $open    render expanded, for a section reporting a live fault
     *
     * @return string
     */
    private function disclosure($summary, $body, $open)
    {
        return '<details class="nhp-disclosure"' . ($open ? ' open' : '') . '>'
            . '<summary class="nhp-disclosure-summary">' . $summary . '</summary>'
            . '<div class="nhp-disclosure-body">' . $body . '</div>'
            . '</details>';
    }

    /**
     * @param string $name  a settings key, which is also the field name
     * @param string $field the control markup
     * @param string $help  already-translated help text
     * @param string $forId the id the label points at, '' when there is no single
     *                      control to point it at
     *
     * @return string
     */
    private function formRow($name, $field, $help, $forId)
    {
        // EMPTY FOR THE SWITCH, and that is core's own behaviour rather than an
        // omission. A switch is two radios with two ids, so a label pointing at
        // either one would claim the row means that half of it, and a label
        // pointing at the field name would reference an id no element carries -
        // which is worse than no label association at all, because clicking it
        // silently does nothing.
        $target = $forId === '' ? '' : ' for="' . $this->escapeHtml($forId) . '"';

        return '<div class="form-group">'
            . '<label class="control-label col-lg-4"' . $target . '>'
            . $this->fieldLabel($name)
            . '</label>'
            . '<div class="col-lg-8">' . $field
            . '<p class="help-block">' . $help . '</p>'
            . '</div></div>';
    }

    /**
     * @param string $name    a settings key
     * @param array  $options rows of id and name, the name being merchant text
     * @param array  $values  the form values, read for the stored selection
     * @param string $help    already-translated help text
     *
     * @return string
     */
    private function selectRow($name, array $options, array $values, $help)
    {
        $id = $this->escapeHtml($name);
        $current = isset($values[$name]) ? (int) $values[$name] : 0;

        $field = '<select name="' . $id . '" id="' . $id . '" class="fixed-width-xl">';
        foreach ($options as $option) {
            if (!is_array($option) || !isset($option['id'])) {
                continue;
            }
            $optionId = (int) $option['id'];
            $field .= '<option value="' . $optionId . '"'
                . ($optionId === $current ? ' selected="selected"' : '') . '>'
                . $this->escapeHtml(isset($option['name']) ? $option['name'] : ('#' . $optionId))
                . '</option>';
        }
        $field .= '</select>';

        return $this->formRow($name, $field, $help, $name);
    }

    /**
     * @param string $name   a settings key
     * @param array  $values the form values, read for the stored value
     * @param string $help   already-translated help text
     * @param string $class  a width class the back office already ships
     *
     * @return string
     */
    private function textRow($name, array $values, $help, $class)
    {
        $id = $this->escapeHtml($name);
        $value = isset($values[$name]) ? (string) $values[$name] : '';

        return $this->formRow(
            $name,
            '<input type="text" name="' . $id . '" id="' . $id . '"'
                . ' class="' . $this->escapeHtml($class) . '"'
                . ' value="' . $this->escapeHtml($value) . '">',
            $help,
            $name
        );
    }

    /**
     * The back office switch, in the markup core writes for it.
     *
     * Both radios are always present, so one of them always posts. A checkbox
     * would post nothing when it is off, and the save writes only the keys the
     * form actually carried - which would leave this setting impossible to turn
     * back off.
     *
     * @param string $name   a settings key
     * @param array  $values the form values, read for the stored state
     * @param string $help   already-translated help text
     *
     * @return string
     */
    private function switchRow($name, array $values, $help)
    {
        $id = $this->escapeHtml($name);
        $on = isset($values[$name]) && (int) $values[$name] === 1;

        $field = '<span class="switch prestashop-switch fixed-width-lg">'
            . '<input type="radio" name="' . $id . '" id="' . $id . '_on" value="1"'
            . ($on ? ' checked="checked"' : '') . '>'
            . '<label for="' . $id . '_on">' . $this->trans('Yes', array(), 'Modules.Noholdpay.Admin') . '</label>'
            . '<input type="radio" name="' . $id . '" id="' . $id . '_off" value="0"'
            . ($on ? '' : ' checked="checked"') . '>'
            . '<label for="' . $id . '_off">' . $this->trans('No', array(), 'Modules.Noholdpay.Admin') . '</label>'
            . '<a class="slide-button btn"></a>'
            . '</span>';

        return $this->formRow($name, $field, $help, '');
    }

    /**
     * The values the form renders with.
     *
     * Both credential fields render EMPTY, always. PrestaShop's password input
     * would happily print the stored value into the page source, and a webhook
     * secret in the page source is a secret in every proxy and browser cache
     * between the merchant and their shop.
     *
     * @return array
     */
    private function formValues()
    {
        return array(
            // The value behind the hidden field the fieldset declares. An
            // employee this cannot be produced for gets an empty one, and the
            // save then refuses rather than writing on a token that matches
            // nothing.
            self::TOKEN_FIELD => $this->pageToken(),
            NoHoldPaySettings::KEY_API_KEY => '',
            NoHoldPaySettings::KEY_WEBHOOK_SECRET => '',
            NoHoldPaySettings::KEY_API_BASE => (string) Configuration::get(NoHoldPaySettings::KEY_API_BASE),
            NoHoldPaySettings::KEY_WEBHOOK_TOLERANCE => NoHoldPaySettings::normaliseTolerance(
                Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_TOLERANCE)
            ),
            NoHoldPaySettings::KEY_MINIMUM_TOTAL => (string) Configuration::get(NoHoldPaySettings::KEY_MINIMUM_TOTAL),
            // Read through the group layer rather than cast. The configuration
            // reader answers false for a key nobody wrote, and a plain cast
            // would draw this switch OFF on every shop that has never saved this
            // page while the shop is in fact offering the option.
            NoHoldPaySettings::KEY_CATCH_ALL => NoHoldPayGroups::catchAllEnabled(
                Configuration::get(NoHoldPaySettings::KEY_CATCH_ALL)
            ) ? 1 : 0,
            NoHoldPaySettings::KEY_DEBUG => (int) Configuration::get(NoHoldPaySettings::KEY_DEBUG),
            NoHoldPaySettings::KEY_STATE_CANCELLED => (int) Configuration::get(
                NoHoldPaySettings::KEY_STATE_CANCELLED
            ),
            NoHoldPaySettings::KEY_STATE_FAILED => (int) Configuration::get(NoHoldPaySettings::KEY_STATE_FAILED),
            NoHoldPaySettings::KEY_STATE_REFUNDED => (int) Configuration::get(NoHoldPaySettings::KEY_STATE_REFUNDED),
        );
    }

    /**
     * @return array
     */
    private function formLanguages()
    {
        $languages = null;

        try {
            if (isset($this->context->controller) && method_exists($this->context->controller, 'getLanguages')) {
                $languages = $this->context->controller->getLanguages();
            }
        } catch (\Throwable $e) {
            $languages = null;
        }

        if (!is_array($languages) || $languages === array()) {
            $languages = Language::getLanguages(false);
        }
        if (!is_array($languages)) {
            return array();
        }

        $default = (int) Configuration::get('PS_LANG_DEFAULT');
        $out = array();

        foreach ($languages as $language) {
            if (!is_array($language) || !isset($language['id_lang'])) {
                continue;
            }
            $idLang = (int) $language['id_lang'];
            $out[] = array(
                'id_lang' => $idLang,
                'iso_code' => isset($language['iso_code']) ? (string) $language['iso_code'] : '',
                'name' => isset($language['name']) ? (string) $language['name'] : '',
                // Core's form template reads all four of these keys with no
                // isset guard, and is_default is the one only the back-office
                // controller adds - Language::getLanguages() does not carry it.
                // Without this line the fallback path renders a PHP notice on
                // the one page whose entire job is to report problems, and on
                // PrestaShop 8 and 9 alike.
                'is_default' => isset($language['is_default'])
                    ? (bool) $language['is_default']
                    : ($idLang === $default),
            );
        }

        return $out;
    }

    /**
     * The statuses one picker may offer.
     *
     * TWO MECHANISMS, kept apart on purpose. The allowlist is positive
     * membership and belongs to the cancelled and failed pickers, where the rule
     * is that only two core statuses put reserved stock back. The exclusion is a
     * refusal and belongs to the refunded picker, where there is no such rule and
     * the only thing that must not be offered is this module's own crypto
     * statuses. Folding them into one list would lose the positive property the
     * stock rule depends on.
     *
     * @param array $onlyIds    restrict to these ids, empty for every status
     * @param array $excludeIds drop these ids, applied after the restriction
     *
     * @return array rows of id and name
     */
    private function orderStateOptions(array $onlyIds, array $excludeIds = array())
    {
        $wanted = array();
        foreach ($onlyIds as $id) {
            $wanted[] = (int) $id;
        }

        $refused = array();
        foreach ($excludeIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $refused[] = $id;
            }
        }

        $options = array();
        try {
            $states = OrderState::getOrderStates((int) $this->context->language->id);
        } catch (\Throwable $e) {
            $states = array();
        }
        if (!is_array($states)) {
            $states = array();
        }

        foreach ($states as $state) {
            if (!is_array($state) || !isset($state['id_order_state'])) {
                continue;
            }
            $id = (int) $state['id_order_state'];
            if ($wanted !== array() && !in_array($id, $wanted, true)) {
                continue;
            }
            if ($refused !== array() && in_array($id, $refused, true)) {
                continue;
            }
            $options[] = array(
                'id' => $id,
                'name' => isset($state['name']) ? (string) $state['name'] : ('#' . $id),
            );
        }

        return $options;
    }

    /**
     * @return int[]
     */
    private function allOrderStateIds()
    {
        $ids = array();
        foreach ($this->orderStateOptions(array()) as $option) {
            $ids[] = (int) $option['id'];
        }

        return $ids;
    }

    // -----------------------------------------------------------------------
    // The configuration page panels
    // -----------------------------------------------------------------------

    /**
     * The module's own name, drawn rather than typed.
     *
     * A picture and no text at all. The wordmark already reads NoHoldPay, and a
     * heading beside it that says the same word is the kind of duplication that
     * makes a back-office page feel like an advertisement.
     *
     * Built here as a string rather than through a template, so the one thing on
     * this page that cannot fail is the one thing every other panel is rendered
     * underneath. The image ships in the module, so there is no remote host and
     * nothing to load.
     *
     * @return string
     */
    private function renderBrandHeader()
    {
        return '<div class="nhp-brand"><img class="nhp-brand-mark" src="'
            . $this->escapeHtml($this->_path) . 'views/img/nhp-wordmark.svg?v='
            . $this->escapeHtml($this->assetVersion()) . '" alt="NoHoldPay"></div>';
    }

    /**
     * What to do first, on a shop that has not been connected yet.
     *
     * Nothing at all once both credentials are stored, which is the point: the
     * instructions are the empty state, and a shop that is past them should not
     * be reading them on every visit.
     *
     * The order matters and is stated rather than implied. Copying the webhook
     * address before saving hands NoHoldPay an address this shop has not minted
     * a token for yet, and testing before saving tests nothing that was kept.
     *
     * @return string '' once this shop is connected
     */
    private function renderStartPanel()
    {
        $connected = trim((string) Configuration::get(NoHoldPaySettings::KEY_API_KEY)) !== ''
            && trim((string) Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_SECRET)) !== '';
        if ($connected) {
            return '';
        }

        return $this->display(__FILE__, 'views/templates/admin/start.tpl');
    }

    /**
     * The half of the self-check that is about attention.
     *
     * Everything that is not a pass, above the settings form, and nothing at all
     * when there is nothing to say. No count in the heading: the rows carry
     * their own flags, and a second count here would have to be reconciled with
     * the one the evidence panel prints or the two would drift.
     *
     * @return string '' when every check passed
     */
    private function renderAttentionPanel()
    {
        $attention = array();
        foreach ($this->selfCheckRows() as $check) {
            if (is_array($check) && isset($check['status']) && $check['status'] !== NoHoldPaySelfCheck::PASS) {
                $attention[] = $check;
            }
        }
        if ($attention === array()) {
            return '';
        }

        $this->context->smarty->assign(array('nhp_attention' => $attention));

        return $this->display(__FILE__, 'views/templates/admin/attention.tpl');
    }

    /**
     * The half of the self-check that is evidence.
     *
     * The summary line counts the WHOLE list rather than the part shown here,
     * because it is the answer to "what did this module check", and a count of
     * the passes alone would read as a count of the checks.
     *
     * The version triple goes at the foot of it. These sentences are what a
     * merchant pastes into a support conversation, and the first thing support
     * asks for after reading them is which versions produced them.
     *
     * @return string '' when there were no checks to report at all
     */
    private function renderEvidencePanel()
    {
        $checks = $this->selfCheckRows();
        if ($checks === array()) {
            return '';
        }

        $passing = array();
        foreach ($checks as $check) {
            if (is_array($check) && isset($check['status']) && $check['status'] === NoHoldPaySelfCheck::PASS) {
                $passing[] = $check;
            }
        }

        $this->context->smarty->assign(array(
            'nhp_summary' => NoHoldPaySelfCheck::summary($checks),
            'nhp_passing' => $passing,
            'nhp_passing_count' => count($passing),
            'nhp_version' => $this->version,
            'nhp_ps_version' => (string) _PS_VERSION_,
            'nhp_php_version' => PHP_VERSION,
        ));

        return $this->display(__FILE__, 'views/templates/admin/evidence.tpl');
    }

    /**
     * The webhook address and the two connection tests.
     *
     * Its own panel rather than a section of the account fieldset, and that is
     * not only a layout decision. Everything the script needs is carried on this
     * panel's root element - the page token, the action names and the two field
     * names it reads at click time - so the script finds one element by id and
     * reads the rest off it. Folding the buttons into a core-rendered fieldset
     * would leave those attributes with nowhere to live.
     *
     * @return string
     */
    private function renderWebhookPanel()
    {
        $this->context->smarty->assign(array(
            'nhp_webhook_url' => $this->webhookUrl(),
            'nhp_module_uri' => $this->_path,
            'nhp_asset_version' => $this->assetVersion(),
            'nhp_token' => $this->pageToken(),
            'nhp_token_field' => self::TOKEN_FIELD,
            'nhp_action_field' => self::ACTION_FIELD,
            'nhp_action_test' => self::ACTION_TEST_CONNECTION,
            'nhp_action_webhook' => self::ACTION_TEST_WEBHOOK,
            'nhp_key_field' => NoHoldPaySettings::KEY_API_KEY,
            'nhp_base_field' => NoHoldPaySettings::KEY_API_BASE,
            // The exact address the Module Manager tile draws from, with no
            // version on it, because refreshing a DIFFERENT address would fill a
            // cache entry nothing ever asks for. Core builds it as a bare
            // modules/<name>/logo.png and this has to match it byte for byte.
            'nhp_logo_url' => $this->_path . 'logo.png',
        ));

        return $this->display(__FILE__, 'views/templates/admin/configure.tpl');
    }

    /**
     * The self-check verdicts, run once for both halves of the page.
     *
     * Nothing is caught here, deliberately. Each panel is already wrapped by the
     * page, and the two wrappers answer differently on purpose: the attention
     * panel says the self-check could not be built, and the evidence panel stays
     * silent because that message has already been given. Swallowing the failure
     * in here would leave both panels simply absent with nothing said at all.
     *
     * Only a successful run is memoised, so a failure does not pin an empty list
     * that a later reader would render as a shop with no checks.
     *
     * @return array
     */
    private function selfCheckRows()
    {
        if (is_array($this->selfCheckCache)) {
            return $this->selfCheckCache;
        }

        $rows = NoHoldPaySelfCheck::run($this->selfCheckFacts());
        if (!is_array($rows)) {
            $rows = array();
        }
        $this->selfCheckCache = $rows;

        return $rows;
    }

    /**
     * Everything the panel needs to know about this shop, gathered once.
     *
     * A fact that could not be read is left out rather than guessed, and the
     * check that wanted it reports a failure saying so. "We could not check"
     * and "we checked and it is fine" must never render as the same green row.
     *
     * @return array
     */
    private function selfCheckFacts()
    {
        $states = new NoHoldPayStates($this->name);
        $state = $this->shopStateRow();
        // The SAME reading the builder panel below renders. Two reads of one
        // table on one page is how a panel and the check above it end up
        // disagreeing about what the shop is offering.
        $groups = $this->groupFacts();

        return array(
            'module_active' => (bool) $this->active,
            'shop_enabled' => $this->enabledForThisShop(),
            'api_key' => (string) Configuration::get(NoHoldPaySettings::KEY_API_KEY),
            'api_base' => (string) Configuration::get(NoHoldPaySettings::KEY_API_BASE),
            'webhook_secret' => (string) Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_SECRET),
            // The SAME address the webhook panel prints. The check reports on
            // whether NoHoldPay can reach it, and a check reporting on a
            // different address from the one the merchant is told to copy would
            // be worse than no check at all.
            'webhook_url' => $this->webhookUrl(),
            'webhook_tolerance' => (string) Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_TOLERANCE),
            'hooks' => $this->hookFacts(),
            'countries' => $this->restrictionCount('module_country', 'id_country'),
            'currencies' => $this->restrictionCount('module_currency', 'id_currency'),
            'minimum_total' => (string) Configuration::get(NoHoldPaySettings::KEY_MINIMUM_TOTAL),
            'groups_readable' => $groups['readable'],
            'groups_total' => $groups['total'],
            'groups_offerable' => $groups['offerable'],
            'groups_broken' => $groups['broken'],
            'catch_all' => $groups['catch_all'],
            'order_states' => $states->resolveAll(),
            'abandonment' => array(
                $this->fieldLabel(NoHoldPaySettings::KEY_STATE_CANCELLED) => (int) Configuration::get(
                    NoHoldPaySettings::KEY_STATE_CANCELLED
                ),
                $this->fieldLabel(NoHoldPaySettings::KEY_STATE_FAILED) => (int) Configuration::get(
                    NoHoldPaySettings::KEY_STATE_FAILED
                ),
            ),
            'allowed_abandonment' => array_values($states->abandonmentStateIds()),
            'schema' => NoHoldPaySchema::isCurrent(null, true),
            'state_readable' => $state['readable'],
            'last_failure' => $state['last_failure'],
            'last_failure_at' => $state['last_failure_at'],
            'maintenance_ran_at' => $state['maintenance_ran_at'],
        );
    }

    /**
     * @return bool
     */
    private function enabledForThisShop()
    {
        try {
            if (method_exists($this, 'isEnabledForShopContext')) {
                return (bool) $this->isEnabledForShopContext();
            }

            return (bool) Module::isEnabled($this->name);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Is each hook registered for this shop, and is the hook itself switched on?
     *
     * Both halves matter and they fail differently. An unregistered hook means
     * the module was installed before that hook existed. A hook row switched
     * off means core's dispatcher returns immediately for EVERY module on that
     * hook, and because hook status is cached, switching it back on does
     * nothing until the cache clears.
     *
     * @return array
     */
    private function hookFacts()
    {
        $facts = array();
        $idShop = $this->currentShopId();
        $idModule = (int) $this->id;

        foreach (NoHoldPaySettings::hooks() as $name) {
            $facts[$name] = array('registered' => false, 'active' => false);

            if ($idModule < 1 || $idShop < 1) {
                continue;
            }

            try {
                $escaped = pSQL($name, true);

                $activeSql = 'SELECT h.`active` FROM `' . _DB_PREFIX_ . 'hook` h'
                    . " WHERE h.`name` = '" . $escaped . "'";
                $active = Db::getInstance(true)->getValue($activeSql, false);

                $registeredSql = 'SELECT COUNT(hm.`id_module`) FROM `' . _DB_PREFIX_ . 'hook_module` hm'
                    . ' INNER JOIN `' . _DB_PREFIX_ . 'hook` h ON h.`id_hook` = hm.`id_hook`'
                    . " WHERE hm.`id_module` = " . $idModule . " AND h.`name` = '" . $escaped . "'"
                    . ' AND hm.`id_shop` = ' . $idShop;
                $registered = Db::getInstance(true)->getValue($registeredSql, false);

                $facts[$name] = array(
                    'registered' => (int) $registered > 0,
                    'active' => (int) $active === 1,
                );
            } catch (\Throwable $e) {
                // Left at false. A probe that could not answer is reported as a
                // fault rather than as a pass.
                continue;
            }
        }

        return $facts;
    }

    /**
     * How many rows this module has in one of the Payment Preferences
     * restriction tables.
     *
     * Zero means the method is hidden from every buyer with no message
     * anywhere, which is one of the hardest failures to diagnose unaided.
     *
     * @param string $table  module_country or module_currency
     * @param string $column the id column counted
     *
     * @return int
     */
    private function restrictionCount($table, $column)
    {
        $idShop = $this->currentShopId();
        $idModule = (int) $this->id;
        if ($idModule < 1 || $idShop < 1) {
            return 0;
        }

        // Both names come from this method's own two call sites and never from
        // a request. An identifier cannot be quoted the way a value can, so the
        // pair is checked against a fixed list rather than escaped.
        $tables = array('module_country' => 'id_country', 'module_currency' => 'id_currency');
        if (!isset($tables[$table]) || $tables[$table] !== $column) {
            return 0;
        }

        try {
            $sql = 'SELECT COUNT(`' . $column . '`) FROM `' . _DB_PREFIX_ . $table . '`'
                . ' WHERE `id_module` = ' . $idModule . ' AND `id_shop` = ' . $idShop;

            return (int) Db::getInstance(true)->getValue($sql, false);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * The shop-scoped failure banner row, in one of two shapes.
     *
     * The signature failures that matter most - a wrong secret, a clock that
     * drifted - happen before any payment has been identified, so there is no
     * payment row to stamp and this row is the only place they can be recorded.
     *
     * Read ONCE per request whichever shape is asked for, because both readers
     * run on the same page and a second query for the same row would let the
     * banner and the self-check disagree about what it said.
     *
     * The two shapes are deliberate rather than convenient. The banner is built
     * by a pure function that takes the row as the database returned it, and
     * flattening it first would mean deciding here what an unreadable value
     * means - which is the decision that function exists to make. The self-check
     * wants the opposite: an explicit readable flag, because for it "we could not
     * read the row" is itself one of the answers.
     *
     * @param string $shape 'state' for the raw row, anything else for the facts
     *
     * @return mixed the raw row or null under 'state'; the fact array otherwise
     */
    private function shopStateRow($shape = 'facts')
    {
        if ($this->stateRowRead === false) {
            $this->stateRowRead = true;

            try {
                $store = $this->store();
                $row = $store->getState($this->currentShopId());
                $this->stateRow = is_array($row) ? $row : array();
                $this->stateReadable = true;
            } catch (\Throwable $e) {
                // A store method throws on a database failure rather than
                // answering null, so this is the only branch that means "we
                // could not tell", and it must never be rendered as "nothing is
                // wrong".
                $this->stateRow = null;
                $this->stateReadable = false;
            }
        }

        if ($shape === 'state') {
            return $this->stateRow;
        }

        $row = is_array($this->stateRow) ? $this->stateRow : array();

        return array(
            'readable' => $this->stateReadable,
            'last_failure' => isset($row['last_failure']) ? (string) $row['last_failure'] : '',
            'last_failure_at' => isset($row['last_failure_at']) ? (string) $row['last_failure_at'] : '',
            // The maintenance pass stamps this before it starts work, so it
            // reads as "a pass began" and not as "a pass finished". That is the
            // honest thing to show: a pass that died still moved the throttle,
            // and the merchant needs to see the shop is trying rather than a
            // stamp that only ever appears on the passes that went well.
            'maintenance_ran_at' => isset($row['pruned_at']) ? (string) $row['pruned_at'] : '',
        );
    }

    /**
     * @return int 0 when it cannot be established
     */
    private function currentShopId()
    {
        try {
            if (isset($this->context->shop) && is_object($this->context->shop)) {
                return (int) $this->context->shop->id;
            }
        } catch (\Throwable $e) {
            return 0;
        }

        return 0;
    }

    /**
     * The address the merchant pastes into their NoHoldPay dashboard.
     *
     * @return string '' when the token could not be read, which the panel
     *                reports rather than papering over with a broken URL
     */
    private function webhookUrl()
    {
        $token = Configuration::getGlobalValue(NoHoldPaySettings::KEY_URL_TOKEN);
        if (!NoHoldPaySettings::isUrlToken($token)) {
            return '';
        }

        try {
            return (string) $this->context->link->getModuleLink(
                $this->name,
                'webhook',
                array('token' => $token),
                true
            );
        } catch (\Throwable $e) {
            return '';
        }
    }

    // -----------------------------------------------------------------------
    // The coin-group builder
    // -----------------------------------------------------------------------

    /**
     * @return string
     */
    private function renderGroupPanel()
    {
        $facts = $this->groupFacts();

        $this->context->smarty->assign(array(
            'nhp_groups_readable' => $facts['readable'],
            'nhp_groups' => $facts['view'],
            'nhp_catch_all' => $facts['catch_all'],
            'nhp_group_module_uri' => $this->_path,
            'nhp_group_asset_version' => $this->assetVersion(),
            'nhp_group_token' => $this->pageToken(),
            'nhp_group_token_field' => self::TOKEN_FIELD,
            'nhp_group_action_field' => self::ACTION_FIELD,
            'nhp_group_action_save' => self::ACTION_GROUP_SAVE,
            'nhp_group_action_delete' => self::ACTION_GROUP_DELETE,
            'nhp_group_action_toggle' => self::ACTION_GROUP_TOGGLE,
            'nhp_group_action_order' => self::ACTION_GROUP_ORDER,
            'nhp_group_fields' => array(
                'id' => self::FIELD_GROUP_ID,
                'name' => self::FIELD_GROUP_NAME,
                'description' => self::FIELD_GROUP_DESCRIPTION,
                'logo' => self::FIELD_GROUP_LOGO,
                'tokens' => self::FIELD_GROUP_TOKENS,
                'default' => self::FIELD_GROUP_DEFAULT,
                'minimum' => self::FIELD_GROUP_MINIMUM,
                'restrict' => self::FIELD_GROUP_RESTRICT,
                'enabled' => self::FIELD_GROUP_ENABLED,
                'order' => self::FIELD_GROUP_ORDER,
            ),
        ));

        return $this->display(__FILE__, 'views/templates/admin/groups.tpl');
    }

    /**
     * Everything this page knows about the shop's coin groups.
     *
     * THE STORE ANSWERS BOTH QUESTIONS, not this method. Which rows exist and
     * which rows are switched on are two separate reads, because the second one
     * is a WHERE clause the store owns - re-deciding it here from a column would
     * be a second copy of the rule, and the copy nobody looks at is the one that
     * drifts.
     *
     * The offerable list is asked with NO cart total, deliberately. This page
     * has no cart, and the group layer treats a total it cannot read as "no
     * floor applies", so the answer is every group a cart above every floor
     * would be shown. A per-group floor is reported beside each group instead of
     * being counted as a fault.
     *
     * A read that FAILED leaves readable false and every count at zero, and the
     * self-check reports that as its own failure. It must never render as a shop
     * with no groups defined.
     *
     * @return array
     */
    private function groupFacts()
    {
        if (is_array($this->groupFactsCache)) {
            return $this->groupFactsCache;
        }

        $facts = array(
            'readable' => false,
            'catch_all' => NoHoldPayGroups::catchAllEnabled(
                Configuration::get(NoHoldPaySettings::KEY_CATCH_ALL)
            ),
            'total' => 0,
            'offerable' => 0,
            'broken' => array(),
            'view' => array(),
        );

        try {
            $store = $this->store();
            $idShop = $this->currentShopId();

            $all = NoHoldPayGroups::loadRows($store, $idShop, false);
            $enabled = NoHoldPayGroups::loadRows($store, $idShop, true);

            // The stored string for off, never the boolean. The group layer
            // reads an absent or empty setting as ON, so passing false here
            // would append the ungrouped entry to a list that is only being
            // counted.
            $offered = NoHoldPayGroups::offerable($enabled, '0', null);

            $facts['readable'] = true;
            $facts['total'] = count($all);
            $facts['offerable'] = count($offered);
            $facts['view'] = $this->groupView($all, $this->slugsOf($enabled), $offered);

            foreach ($facts['view'] as $row) {
                if ($row['status'] === 'broken') {
                    $facts['broken'][] = $row['label'];
                }
            }
        } catch (\Throwable $e) {
            $this->logSwallowedFailure(
                'group_read_failed',
                'The NoHoldPay coin groups could not be read for this shop',
                $e
            );
        }

        $this->groupFactsCache = $facts;

        return $facts;
    }

    /**
     * One renderable row per stored group, in the order the store returned them.
     *
     * RAW ROWS, unfiltered. This is the screen a merchant fixes a broken group
     * on, so a group that is switched off or that cannot be shown has to appear
     * here - hiding it is how a merchant ends up believing they deleted it.
     *
     * @param array $rows        every row for this shop
     * @param array $enabledIds  the slugs the store reported as switched on
     * @param array $offered     the entries the group layer would offer
     *
     * @return array
     */
    private function groupView(array $rows, array $enabledIds, array $offered)
    {
        $offeredIds = array();
        $minimums = array();
        foreach ($offered as $entry) {
            if (!is_array($entry) || !isset($entry['slug']) || $entry['slug'] === '') {
                continue;
            }
            $offeredIds[] = (string) $entry['slug'];
            $minimums[(string) $entry['slug']] = isset($entry['group']['min_amount'])
                ? $entry['group']['min_amount']
                : null;
        }

        $view = array();

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $slug = isset($row['id_group']) && is_string($row['id_group']) ? $row['id_group'] : '';
            $usable = NoHoldPayGroups::isSlug($slug);
            $name = trim($this->rowText($row, 'name'));
            $isEnabled = $usable && in_array($slug, $enabledIds, true);
            $isOffered = $usable && in_array($slug, $offeredIds, true);

            if (!$usable) {
                $status = 'broken';
                $statusText = 'This row was not written by this module and cannot be edited from here.'
                    . ' Remove it in your database.';
            } elseif ($isOffered) {
                $status = 'offered';
                $minimum = isset($minimums[$slug]) ? $minimums[$slug] : null;
                $statusText = $minimum === null
                    ? 'Shown on every cart.'
                    : 'Shown on carts of ' . $minimum . ' and above, in the cart currency.';
            } elseif ($isEnabled) {
                $status = 'broken';
                $statusText = 'Switched on but not shown. A group needs a name and at least one coin'
                    . ' written as CHAIN:COIN.';
            } else {
                $status = 'disabled';
                $statusText = 'Switched off, so no buyer sees it.';
            }

            $view[] = array(
                'id_group' => $slug,
                'actionable' => $usable,
                'name' => $name,
                'label' => $name !== '' ? $name : ($slug !== '' ? $slug : 'an unnamed group'),
                'description' => trim($this->rowText($row, 'description')),
                'logo_url' => trim($this->rowText($row, 'logo_url')),
                'tokens_csv' => trim($this->rowText($row, 'tokens_csv')),
                'default_token' => trim($this->rowText($row, 'default_token')),
                'minimum' => (string) NoHoldPayMoney::normalise($this->rowText($row, 'min_amount')),
                'restrict' => NoHoldPayGroups::restrictOf($row),
                'enabled' => $isEnabled,
                'status' => $status,
                'status_text' => $statusText,
            );
        }

        return $view;
    }

    /**
     * @param array $rows
     *
     * @return string[]
     */
    private function slugsOf(array $rows)
    {
        $slugs = array();
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['id_group']) && is_string($row['id_group'])) {
                $slugs[] = $row['id_group'];
            }
        }

        return $slugs;
    }

    // -----------------------------------------------------------------------
    // The coin-group actions
    // -----------------------------------------------------------------------

    /**
     * Answer one of the builder's buttons.
     *
     * Reached only after the shared guards have passed, exactly like the three
     * buttons that came before it: the back-office firewall served the page, the
     * employee-bound page token was echoed back, and the employee is allowed to
     * change module settings.
     *
     * Every answer that changed something asks the browser to reload rather than
     * describing the change. The list on screen is built from merchant text, and
     * rebuilding it in the browser would be a second place that text has to be
     * escaped - one that a reload removes entirely.
     *
     * @param string $action
     *
     * @return array ok, message, and reload on a change
     */
    private function answerGroupAction($action)
    {
        $idShop = $this->currentShopId();
        if ($idShop < 1) {
            return array(
                'ok' => false,
                'message' => 'This shop could not be identified, so nothing was changed.',
            );
        }

        try {
            $store = $this->store();

            if ($action === self::ACTION_GROUP_SAVE) {
                return $this->groupSave($store, $idShop);
            }
            if ($action === self::ACTION_GROUP_DELETE) {
                return $this->groupDelete($store, $idShop);
            }
            if ($action === self::ACTION_GROUP_TOGGLE) {
                return $this->groupToggle($store, $idShop);
            }

            return $this->groupReorder($store, $idShop);
        } catch (\Throwable $e) {
            // The reason is WRITTEN OUT before it is swallowed, because the
            // sentence below sends the merchant to the log and a log with
            // nothing in it is a support ticket nobody can answer.
            $this->logSwallowedFailure(
                'group_action_failed',
                'A NoHoldPay coin group change could not be stored',
                $e
            );

            return array(
                'ok' => false,
                'message' => 'This shop could not store that change. The reason was written to the shop log'
                    . ' under NoHoldPay.',
            );
        }
    }

    /**
     * Add or edit one group.
     *
     * BOTH FLAGS ARE READ OFF THE FORM AND PASSED EXPLICITLY. An unchecked HTML
     * checkbox posts nothing at all, and for the group layer an absent restrict
     * flag means restricted and an absent enabled flag means enabled - so a
     * handler that simply forwarded the POST could never switch either one off,
     * and the restrict one is the direction that must never move silently.
     *
     * @param NoHoldPayStore $store
     * @param int            $idShop
     *
     * @return array
     */
    private function groupSave($store, $idShop)
    {
        $posted = $this->posted(self::FIELD_GROUP_ID);
        $slug = is_string($posted) ? trim($posted) : '';
        $existing = null;

        if ($slug === '') {
            $slug = $this->mintGroupSlug($store, $idShop);
            if ($slug === null) {
                return array(
                    'ok' => false,
                    'message' => 'This server has no usable source of randomness, so a new group could not be'
                        . ' given an id. Nothing was saved.',
                );
            }
        } else {
            if (!NoHoldPayGroups::isSlug($slug)) {
                return array('ok' => false, 'message' => 'That group could not be identified. Reload this page.');
            }
            $existing = $store->findGroup($idShop, $slug);
            if (!is_array($existing)) {
                return array(
                    'ok' => false,
                    'message' => 'That group no longer exists on this shop. Reload this page.',
                );
            }
            // The STORED id, not the posted one. The column collation is case
            // insensitive, so a lookup can answer with a row whose id differs
            // from the posted string in case, and the group layer compares byte
            // for byte - saving under the posted spelling would create a second
            // row rather than edit this one.
            $slug = is_string($existing['id_group']) ? $existing['id_group'] : $slug;
        }

        $result = NoHoldPayGroups::save($store, $idShop, array(
            'id_group' => $slug,
            'name' => $this->postedText(self::FIELD_GROUP_NAME),
            'description' => $this->postedText(self::FIELD_GROUP_DESCRIPTION),
            'logo_url' => $this->postedText(self::FIELD_GROUP_LOGO),
            'tokens' => $this->postedTokens(),
            'default_token' => $this->postedText(self::FIELD_GROUP_DEFAULT),
            'min_amount' => $this->postedText(self::FIELD_GROUP_MINIMUM),
            'restrict' => $this->postedFlag(self::FIELD_GROUP_RESTRICT),
            'enabled' => $this->postedFlag(self::FIELD_GROUP_ENABLED),
            // An edit keeps the position the merchant put this group in, and a
            // new group goes last. Editing a group is not a request to move it.
            'sort_order' => $existing === null
                ? $this->nextSortOrder($store, $idShop)
                : $this->rowText($existing, 'sort_order'),
        ));

        if ($result['ok'] !== true) {
            return array('ok' => false, 'message' => $this->groupRefusalMessage($result['refusal']));
        }

        return array('ok' => true, 'message' => 'Saved.', 'reload' => true);
    }

    /**
     * @param NoHoldPayStore $store
     * @param int            $idShop
     *
     * @return array
     */
    private function groupDelete($store, $idShop)
    {
        $posted = $this->posted(self::FIELD_GROUP_ID);
        $slug = is_string($posted) ? trim($posted) : '';

        if (!NoHoldPayGroups::remove($store, $idShop, $slug)) {
            return array('ok' => false, 'message' => 'That group could not be identified. Reload this page.');
        }

        return array('ok' => true, 'message' => 'Deleted.', 'reload' => true);
    }

    /**
     * Switch one group on or off, leaving everything else exactly as stored.
     *
     * The whole row goes back through the same validator a form submission does,
     * which is why a group carrying a fault answers with the fault rather than
     * being switched off quietly. That is the honest result: the merchant is
     * shown what is wrong with the row they were trying to park.
     *
     * @param NoHoldPayStore $store
     * @param int            $idShop
     *
     * @return array
     */
    private function groupToggle($store, $idShop)
    {
        $posted = $this->posted(self::FIELD_GROUP_ID);
        $slug = is_string($posted) ? trim($posted) : '';
        if (!NoHoldPayGroups::isSlug($slug)) {
            return array('ok' => false, 'message' => 'That group could not be identified. Reload this page.');
        }

        $row = $store->findGroup($idShop, $slug);
        if (!is_array($row)) {
            return array('ok' => false, 'message' => 'That group no longer exists on this shop. Reload this page.');
        }

        $result = $this->resaveRow($store, $idShop, $row, array(
            'enabled' => $this->postedFlag(self::FIELD_GROUP_ENABLED),
        ));

        if ($result['ok'] !== true) {
            return array('ok' => false, 'message' => $this->groupRefusalMessage($result['refusal']));
        }

        return array('ok' => true, 'message' => 'Saved.', 'reload' => true);
    }

    /**
     * Rewrite the order the groups are shown in.
     *
     * The browser sends the whole list as it now reads on screen, rather than
     * one group and a direction. Two groups sharing a position is a state the
     * merchant can reach, and there is no answer to "move this one up" when the
     * one above it is at the same position - so the screen order is made the
     * stored order outright.
     *
     * Positions are assigned only to the groups that were actually written, so
     * the stored order stays dense even when one row refuses.
     *
     * @param NoHoldPayStore $store
     * @param int            $idShop
     *
     * @return array
     */
    private function groupReorder($store, $idShop)
    {
        $posted = $this->posted(self::FIELD_GROUP_ORDER);
        $slugs = is_string($posted) && $posted !== '' ? explode(',', $posted) : array();

        if ($slugs === array()) {
            return array('ok' => false, 'message' => 'No order was sent, so nothing was changed.');
        }
        if (count($slugs) > self::GROUP_ORDER_MAX) {
            return array('ok' => false, 'message' => 'That order carries more groups than this shop can hold.');
        }

        $position = 0;
        $refused = 0;

        foreach ($slugs as $slug) {
            $slug = trim((string) $slug);
            if (!NoHoldPayGroups::isSlug($slug)) {
                continue;
            }

            $row = $store->findGroup($idShop, $slug);
            if (!is_array($row)) {
                continue;
            }

            $result = $this->resaveRow($store, $idShop, $row, array('sort_order' => $position));
            if ($result['ok'] !== true) {
                ++$refused;
                continue;
            }
            ++$position;
        }

        if ($position === 0) {
            return array('ok' => false, 'message' => 'None of those groups could be moved. Reload this page.');
        }

        $message = 'Order saved.';
        if ($refused > 0) {
            $message .= ' One or more groups kept their old position because the group form reports a fault'
                . ' on them.';
        }

        return array('ok' => true, 'message' => $message, 'reload' => true);
    }

    /**
     * Write a stored row back with a few fields replaced.
     *
     * Everything travels through the same validator the form uses, so there is
     * ONE definition of what a storable group is. The two flags are restated
     * from the stored row rather than left absent, because absent means
     * restricted and absent means enabled to that validator, and a row that was
     * stored unrestricted must not become restricted by being moved.
     *
     * @param NoHoldPayStore $store
     * @param int            $idShop
     * @param array          $row
     * @param array          $changes
     *
     * @return array the validator's own result
     */
    private function resaveRow($store, $idShop, array $row, array $changes)
    {
        $input = array_merge($row, array(
            'restrict' => NoHoldPayGroups::restrictOf($row),
            'enabled' => !empty($row['enabled']),
        ));

        return NoHoldPayGroups::save($store, $idShop, array_merge($input, $changes));
    }

    /**
     * An id for a new group that nothing else on this shop holds.
     *
     * Minted rather than typed. The id is never shown and never edited, so a
     * merchant has no reason to choose one, and a name-derived id would collide
     * on two groups a merchant named similarly and would come out empty on a
     * name written in a non-Latin script.
     *
     * The collision test reads the RAW row rather than resolving the group. A
     * switched-off group is a group that exists, and resolving would report it
     * as free and let a new group overwrite it.
     *
     * @param NoHoldPayStore $store
     * @param int            $idShop
     *
     * @return string|null null when this server has no usable randomness
     */
    private function mintGroupSlug($store, $idShop)
    {
        for ($attempt = 0; $attempt < self::GROUP_SLUG_ATTEMPTS; ++$attempt) {
            $bytes = null;
            try {
                $bytes = random_bytes(self::GROUP_SLUG_BYTES);
            } catch (\Throwable $e) {
                return null;
            }
            if (!is_string($bytes) || strlen($bytes) !== self::GROUP_SLUG_BYTES) {
                return null;
            }

            $slug = 'g' . bin2hex($bytes);
            if (!is_array($store->findGroup($idShop, $slug))) {
                return $slug;
            }
        }

        return null;
    }

    /**
     * The position a new group takes.
     *
     * @param NoHoldPayStore $store
     * @param int            $idShop
     *
     * @return int
     */
    private function nextSortOrder($store, $idShop)
    {
        $highest = -1;

        foreach (NoHoldPayGroups::loadRows($store, $idShop, false) as $row) {
            if (!is_array($row) || !isset($row['sort_order'])) {
                continue;
            }
            $value = (int) $row['sort_order'];
            if ($value > $highest) {
                $highest = $value;
            }
        }

        // Bounded by the column the group layer stores it in. A shop that
        // somehow reached the top keeps adding groups at the top rather than
        // having the write refused.
        return $highest >= NoHoldPayGroups::SORT_MAX ? NoHoldPayGroups::SORT_MAX : $highest + 1;
    }

    /**
     * What the merchant is told when the validator refused.
     *
     * Branched on the refusal constant and never on a message, and every
     * sentence names the field and what a usable value looks like. These are
     * this module's own literals rather than trans() results, matching the other
     * three buttons on this page, because they are written into a JSON answer
     * and read back with textContent.
     *
     * @param string $refusal
     *
     * @return string
     */
    private function groupRefusalMessage($refusal)
    {
        $messages = array(
            NoHoldPayGroups::REFUSE_SLUG => 'That group could not be identified. Reload this page.',
            NoHoldPayGroups::REFUSE_NAME => 'The name is required, has to fit in '
                . NoHoldPayStore::LEN_GROUP_NAME . ' characters and cannot carry a line break.',
            NoHoldPayGroups::REFUSE_DESCRIPTION => 'The description has to fit in '
                . NoHoldPayStore::LEN_GROUP_DESCRIPTION . ' characters and cannot carry a line break.',
            NoHoldPayGroups::REFUSE_LOGO_URL => 'The logo address has to start with http:// or https:// and fit'
                . ' in ' . NoHoldPayStore::LEN_GROUP_LOGO_URL . ' characters.',
            NoHoldPayGroups::REFUSE_TOKENS => 'One of the coins is not written as CHAIN:COIN in capitals.'
                . ' Examples: BTC:BTC, ETH:USDC, TRX:USDT.',
            NoHoldPayGroups::REFUSE_TOKENS_EMPTY => 'A group needs at least one coin.',
            NoHoldPayGroups::REFUSE_TOKENS_TOO_MANY => 'A group can carry at most '
                . NoHoldPayCheckout::MAX_TOKENS . ' coins. Split it into two groups.',
            NoHoldPayGroups::REFUSE_TOKENS_TOO_LONG => 'That coin list is too long to store without being cut'
                . ' short. Split it into two groups.',
            NoHoldPayGroups::REFUSE_DEFAULT_TOKEN => 'The coin the checkout opens on is not written as'
                . ' CHAIN:COIN in capitals. Leave it blank to let NoHoldPay choose.',
            NoHoldPayGroups::REFUSE_DEFAULT_NOT_IN_LIST => 'The coin the checkout opens on has to be one of the'
                . ' coins in this group.',
            NoHoldPayGroups::REFUSE_MINIMUM => 'The minimum is not an amount this shop can store. Enter a plain'
                . ' amount such as 25.00, or leave it blank for no minimum.',
            NoHoldPayGroups::REFUSE_SORT_ORDER => 'The position of that group is not a whole number.',
        );

        return isset($messages[$refusal])
            ? $messages[$refusal]
            : 'That group was refused and nothing was saved.';
    }

    /**
     * One posted field as trimmed text, never as anything else.
     *
     * @param string $key
     *
     * @return string
     */
    private function postedText($key)
    {
        $value = $this->posted($key);

        return is_string($value) ? trim($value) : '';
    }

    /**
     * The coin list as the validator wants it.
     *
     * The field on screen is a box a merchant types a list into, so a line break
     * is what they will use as a separator. Line breaks and stray spaces are
     * turned into the separator HERE, at the form, rather than by widening the
     * validator - the validator is also what a stored row is checked against,
     * and a wider one is a wider set of bytes a hand-edited row may carry.
     *
     * @return string
     */
    private function postedTokens()
    {
        $raw = $this->postedText(self::FIELD_GROUP_TOKENS);
        if ($raw === '') {
            return '';
        }

        $joined = preg_replace('/[\s,]+/', ',', $raw);
        if (!is_string($joined)) {
            return '';
        }

        return trim($joined, ',');
    }

    /**
     * @param string $key
     *
     * @return bool
     */
    private function postedFlag($key)
    {
        return NoHoldPaySettings::normaliseFlag($this->posted($key)) === '1';
    }

    // -----------------------------------------------------------------------
    // The surfaces
    // -----------------------------------------------------------------------

    /**
     * Everything the availability gate needs about this cart and this shop.
     *
     * Gathered in one place and handed to a pure rule, so the reason a method is
     * missing is decided by something the suite can exercise and the
     * configuration page can enumerate. The gate's order is about which reason
     * the merchant is told first, not about cost: every fact here is read before
     * the rule runs.
     *
     * @param Cart $cart
     *
     * @return array
     */
    private function offerFacts($cart)
    {
        $states = new NoHoldPayStates($this->name);

        // The CART's shop, for the same reason the coin-group rows beside these
        // facts are already read that way. A shop group can share carts, so the
        // shop being browsed and the shop that owns the cart are two different
        // answers, and these three decide WHICH NoHoldPay account this checkout
        // is authorized against. Read ambiently they can resolve to a sibling
        // shop's account while the payment row and the PrestaShop order both
        // land on the cart's, and a notification then arrives at a shop whose
        // account never held that payment. Nothing is lost by asking per shop:
        // the reader falls back from shop to shop group to global, and the shop
        // id is ignored outright while multistore is switched off.
        //
        // The awaiting status is deliberately not among them. Order states are
        // global objects and this module stores their ids globally, so there is
        // no per-shop answer to ask for.
        $idShop = (int) $cart->id_shop;

        return array(
            'module_active' => (bool) $this->active,
            'api_key' => $this->shopConfig(NoHoldPaySettings::KEY_API_KEY, $idShop),
            'webhook_secret' => $this->shopConfig(NoHoldPaySettings::KEY_WEBHOOK_SECRET, $idShop),
            'awaiting_state_id' => $states->resolve(NoHoldPayStates::AWAITING),
            'schema_ok' => $this->schemaProven(),
            'amount' => $this->cartAmount($cart),
            'minimum_total' => $this->shopConfig(NoHoldPaySettings::KEY_MINIMUM_TOTAL, $idShop),
        );
    }

    /**
     * The cart total, as the decimal string the money layer compares.
     *
     * The same figure the redirect controller quotes: the shop's own total,
     * rounded at the shop's own computing precision. The two must agree, because
     * a cart the checkout offered and the redirect then refused as under the
     * floor sends the buyer back to the payment step for no reason they can see.
     *
     * @param Cart $cart
     *
     * @return string|null
     */
    private function cartAmount($cart)
    {
        try {
            $total = Tools::ps_round(
                (float) $cart->getOrderTotal(true, Cart::BOTH),
                Context::getContext()->getComputingPrecision()
            );
        } catch (\Throwable $e) {
            return null;
        }

        return NoHoldPayMoney::normalise($total);
    }

    /**
     * Were the module's own tables proven to carry their keys?
     *
     * Memoised inside the schema layer for the request, so the several renders a
     * checkout produces cost one probe. Not forced, deliberately: the answer
     * cannot change part-way through one page view.
     *
     * @return bool
     */
    private function schemaProven()
    {
        try {
            $report = NoHoldPaySchema::isCurrent(null, false);
        } catch (\Throwable $e) {
            return false;
        }

        return is_array($report) && !empty($report['ok']);
    }

    /**
     * What a buyer is shown about one order, or null when it is not ours.
     *
     * Shared by the confirmation panel and the order page so the two can never
     * disagree about whether a payment is still payable.
     *
     * @param Order $order
     *
     * @return array|null
     */
    /**
     * The order this front-office request is showing, when the theme did not
     * hand one over, and ONLY when the signed-in customer owns it.
     *
     * PrestaShop's two shipped themes render this hook differently and only one
     * of them passes the order. classic prints the controller's
     * HOOK_DISPLAYORDERDETAIL, which Hook::exec built with the order in it.
     * hummingbird - the PrestaShop 9 default - calls a bare
     * {hook h='displayOrderDetail'} with no parameters at all. A handler that
     * reads only the parameter renders nothing on the default theme of the
     * newest major, so a buyer who closed the payment tab has no route back to
     * the address they were meant to pay and the merchant gets a support ticket
     * instead of a sale. That is the whole reason this hook exists.
     *
     * THE OWNERSHIP CHECK IS WHY THIS IS A METHOD AND NOT TWO LINES INLINE.
     * buyerView() does not check ownership, because its other caller is handed
     * an order the controller already scoped to the signed-in customer. What
     * this panel carries is a live hosted-checkout address, so trusting an id
     * out of the query string would show one customer a payment page belonging
     * to another, keyed on nothing but a guessable integer.
     *
     * GUEST TRACKING IS A KNOWN GAP ON A THEME THAT DROPS THE PARAMETER, and
     * saying it was covered here was wrong. GuestTrackingController does pass
     * the order, but both shipped guest-tracking templates EXTEND
     * customer/order-detail.tpl, so on hummingbird the bare parameterless hook
     * is what runs and this fallback is reached after all. It then refuses,
     * because a guest has no session: that controller authorises by order
     * reference plus email and never puts the visitor on the context.
     *
     * The refusal is deliberate and stays. The only way to serve a guest here
     * would be to re-establish their authorisation from the query string, which
     * means re-implementing an authentication check this module does not own,
     * against a panel that renders a live payment address. A guest on
     * hummingbird therefore sees no resume link, which is a lost convenience;
     * trusting the id instead would be a way to read a stranger's payment page.
     *
     * @return Order|null
     */
    private function orderFromRequestForBuyer()
    {
        $idOrder = (int) Tools::getValue('id_order');
        if ($idOrder < 1) {
            return null;
        }

        $customer = isset($this->context->customer) ? $this->context->customer : null;
        if (!is_object($customer) || !Validate::isLoadedObject($customer) || (int) $customer->id < 1) {
            return null;
        }

        $order = new Order($idOrder);
        if (!Validate::isLoadedObject($order)) {
            return null;
        }
        if ((int) $order->id_customer !== (int) $customer->id) {
            return null;
        }

        return $order;
    }

    private function buyerView($order)
    {
        $row = $this->paymentRowForOrder((int) $order->id);
        if ($row === null) {
            return null;
        }

        $paid = $this->orderIsPaid($order);
        $now = time();
        $stage = NoHoldPaySurfaces::stageFor($row, $this->ourStateKeyFor($order), $paid, $now);

        return array(
            'nhp_reference' => isset($order->reference) ? (string) $order->reference : '',
            'nhp_stage' => $stage,
            'nhp_stage_title' => NoHoldPaySurfaces::stageTitle($stage),
            'nhp_guidance' => NoHoldPaySurfaces::buyerGuidance($stage),
            // Empty unless the payment is live, unsettled and carries an address
            // whose scheme was proven http or https. Escaping alone would leave a
            // javascript: address harmless in the markup and perfectly functional
            // when clicked.
            'nhp_resume_url' => NoHoldPaySurfaces::mayResume($row, $paid, $now)
                ? NoHoldPaySurfaces::resumeUrl($row)
                : '',
            // The label is chosen with the guidance rather than written into the
            // template, because the two have to agree. A panel that says the
            // payment has been seen and a button that says to pay for the order
            // together tell a buyer to pay twice.
            'nhp_resume_label' => NoHoldPaySurfaces::resumeLabel($stage),
            'nhp_module_uri' => $this->_path,
            'nhp_asset_version' => $this->assetVersion(),
        );
    }

    /**
     * What a merchant is shown about one payment, or null when the order is not
     * ours.
     *
     * @param int $idOrder
     *
     * @return array|null
     */
    private function merchantView($idOrder)
    {
        $row = $this->paymentRowForOrder($idOrder);
        if ($row === null) {
            return null;
        }

        $order = new Order($idOrder);
        $paid = Validate::isLoadedObject($order) ? $this->orderIsPaid($order) : false;
        $stateKey = Validate::isLoadedObject($order) ? $this->ourStateKeyFor($order) : '';
        $now = time();
        $stage = NoHoldPaySurfaces::stageFor($row, $stateKey, $paid, $now);

        // The panel used to print "Payment window ends <t>" for a t that had
        // already passed, because the past-tense branch keys on expired_at being
        // STAMPED and the expiry checker had not run yet. Same parser and same
        // comparison the resume link uses, so the sentence and the link cannot
        // disagree about whether the window is still open.
        $expiryAt = NoHoldPayCheckout::expiryTimestamp($this->rowText($row, 'expires_at'));
        $windowPast = ($expiryAt !== null && $now > $expiryAt);

        $paymentId = $this->rowText($row, 'payment_id');
        $checkoutUrl = NoHoldPaySurfaces::resumeUrl($row);
        $orders = $this->linkedOrders($row, $idOrder);

        $failureCode = $this->rowText($row, 'last_failure');

        // Belt to the writers' braces, and the only thing that helps a shop
        // that already has these rows. An in-flight reason is not a failure, and
        // an install upgraded from a build that stamped them keeps its old
        // values in this column forever - nothing rewrites last_failure until
        // the next REAL refusal, so the banner would outlive the fix.
        //
        // A SETTLED payment drops it too. last_failure is never cleared on
        // success, so a delivery that failed once and succeeded on the retry -
        // which is the ladder working exactly as designed - left a warning
        // banner sitting on a paid order forever. Nothing there is actionable:
        // the money arrived and was recorded. The code stays in the details
        // table for anyone who wants the history.
        $failureBanner = $failureCode !== ''
            && !NoHoldPayVerify::isInFlightReason($failureCode)
            && !$this->stamped($row, 'applied_at');

        $failureTitle = '';
        if ($failureBanner) {
            $failureClass = NoHoldPayFailures::classify($failureCode);

            // A payment left for the merchant to decide is never applied by this
            // module, so the stamp above stays empty for good. The merchant has
            // decided once the order is paid, and the warning goes with it.
            if ($paid && $failureClass === NoHoldPayFailures::CLASS_MANUAL_REVIEW) {
                $failureBanner = false;
            }

            if ($failureClass !== NoHoldPayFailures::CLASS_UNKNOWN) {
                $failureTitle = NoHoldPayFailures::titleFor($failureClass);
            }
        }

        return array(
            'nhp_payment_id' => $paymentId,
            'nhp_order_id' => $this->rowText($row, 'order_id'),
            'nhp_reference' => $this->rowText($row, 'order_reference'),
            'nhp_mode' => $this->rowText($row, 'key_mode'),
            'nhp_status' => $this->rowText($row, 'status'),
            // The stage decides both the sentence the panel leads with and the
            // class that colours it, so the key travels beside the sentence
            // rather than being inferred back out of it in the template.
            'nhp_stage' => $stage,
            'nhp_answer' => NoHoldPaySurfaces::merchantAnswer($stage),
            // Fiat, from the snapshot frozen before the payment was created.
            // Fiat carries no display_ companion from the API the way crypto
            // does, so the decimal places come from the currency the quote was
            // taken in and the figure is padded to them here.
            'nhp_quote_amount' => $this->amountText(
                $this->rowText($row, 'quoted_amount'),
                self::quoteDecimals($this->rowText($row, 'quoted_id_currency'))
            ),
            'nhp_quote_currency' => $this->rowText($row, 'quoted_currency'),
            'nhp_created' => $this->rowText($row, 'date_add'),
            'nhp_expires' => $this->rowText($row, 'expires_at'),
            'nhp_expired' => $this->rowText($row, 'expired_at'),
            'nhp_applied' => $this->rowText($row, 'applied_at'),
            // last_failure is a MACHINE-READABLE class with many writers, and
            // it used to be printed to the merchant verbatim - which is how a
            // panel came to read "Last problem: unresolved:awaiting_payment".
            // The catalogued classes carry real merchant advice, so use it when
            // the code is one of them; when it is not, say only what is true and
            // leave the code itself to the details table below, where a support
            // conversation can find it without it being presented as English.
            'nhp_window_past' => $windowPast,
            'nhp_failure_banner' => $failureBanner,
            'nhp_failure_title' => $failureTitle,
            'nhp_failure_code' => $failureCode,
            'nhp_failure_at' => $this->rowText($row, 'last_failure_at'),
            'nhp_checkout_url' => $checkoutUrl,
            'nhp_orders' => $orders,
            // Counted here rather than in the template, because the panel makes
            // a decision on it: the list of orders one payment covers explains
            // a situation a merchant is only in when there is more than one, so
            // it is not rendered at all on the single-order case. An empty list
            // is a THIRD case - the lookup failed - and gets its own sentence.
            'nhp_orders_count' => count($orders),
            'nhp_deliveries' => $this->deliveryHistory($paymentId),
            'nhp_reverify_url' => $this->configureActionUrl(),
            'nhp_token' => $this->pageToken(),
            'nhp_token_field' => self::TOKEN_FIELD,
            'nhp_action_field' => self::ACTION_FIELD,
            'nhp_action_reverify' => self::ACTION_REVERIFY,
            'nhp_order_field' => self::ORDER_FIELD,
            'nhp_id_order' => (int) $idOrder,
            'nhp_module_uri' => $this->_path,
            'nhp_asset_version' => $this->assetVersion(),
        );
    }

    /**
     * Every order this payment created, and what was recorded against each.
     *
     * ONE CART CAN BE SEVERAL ORDERS. Core creates one order per package under a
     * single shared reference, so a two-carrier cart produces two, and a merchant
     * looking at one of them needs to see the others - otherwise a payment that
     * correctly credited both looks like it paid one order twice.
     *
     * @param array $row
     * @param int   $idOrder the order being viewed
     *
     * @return array
     */
    private function linkedOrders(array $row, $idOrder)
    {
        $out = array();

        try {
            $ids = $this->store()->ordersForPayment((int) $row['id_nhp_payment']);
        } catch (\Throwable $e) {
            return $out;
        }

        $credited = array();
        try {
            $txId = NoHoldPaySettle::transactionId($this->rowText($row, 'payment_id'));
            if ($txId !== null) {
                foreach ($this->store()->creditsForTransaction($txId) as $credit) {
                    if (isset($credit['id_order'])) {
                        $credited[(int) $credit['id_order']] = isset($credit['amount'])
                            ? $this->amountText(
                                $credit['amount'],
                                self::quoteDecimals($this->rowText($row, 'quoted_id_currency'))
                            )
                            : '';
                    }
                }
            }
        } catch (\Throwable $e) {
            $credited = array();
        }

        foreach ($ids as $id) {
            $id = (int) $id;
            $out[] = array(
                'id' => $id,
                'credited' => isset($credited[$id]) ? $credited[$id] : '',
                'current' => $id === (int) $idOrder,
            );
        }

        return $out;
    }

    /**
     * The deliveries NoHoldPay has sent for this payment, newest first.
     *
     * @param string $paymentId
     *
     * @return array
     */
    private function deliveryHistory($paymentId)
    {
        if ($paymentId === '') {
            return array();
        }

        try {
            $rows = $this->store()->deliveriesForPayment($paymentId, self::DELIVERY_HISTORY_MAX);
        } catch (\Throwable $e) {
            return array();
        }

        $out = array();
        foreach ($rows as $delivery) {
            if (!is_array($delivery)) {
                continue;
            }
            $out[] = array(
                'event' => $this->rowText($delivery, 'event'),
                'verdict' => $this->rowText($delivery, 'verdict'),
                'date' => $this->rowText($delivery, 'date_add'),
            );
        }

        return $out;
    }

    /**
     * Our payment row for one order, or null.
     *
     * A store failure answers null rather than escaping. These surfaces are
     * read-only: a panel that could not be built is a panel that is not there,
     * and that is a better answer on an order page than a fatal.
     *
     * @param int $idOrder
     *
     * @return array|null
     */
    private function paymentRowForOrder($idOrder)
    {
        try {
            return $this->store()->paymentForOrder((int) $idOrder);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Which of this module's four order statuses the order is in, if any.
     *
     * The pre-confirmation events record nothing but the order's status, so this
     * is the only place "seen, waiting for confirmations" is written down.
     *
     * @param Order $order
     *
     * @return string a NoHoldPayStates key, or ''
     */
    private function ourStateKeyFor($order)
    {
        try {
            $current = (int) $order->getCurrentState();
            if ($current < 1) {
                return '';
            }

            $states = new NoHoldPayStates($this->name);
            foreach ($states->resolveAll() as $key => $id) {
                if ((int) $id === $current) {
                    return (string) $key;
                }
            }
        } catch (\Throwable $e) {
            return '';
        }

        return '';
    }

    /**
     * Has this order been paid, by this module or by anything else?
     *
     * Both halves are read, because they answer differently: the history says
     * whether a paid status was ever reached, and the current status says whether
     * the order is in one now.
     *
     * @param Order $order
     *
     * @return bool
     */
    private function orderIsPaid($order)
    {
        try {
            if (method_exists($order, 'hasBeenPaid') && $order->hasBeenPaid()) {
                return true;
            }

            $state = new OrderState((int) $order->getCurrentState());

            return Validate::isLoadedObject($state) && (bool) $state->paid;
        } catch (\Throwable $e) {
            // Unknown reads as NOT paid, which only ever costs a resume link
            // being offered on an order that did not need one. Reading it the
            // other way would withdraw the link from a buyer who still has to pay.
            return false;
        }
    }

    /**
     * A stored money column, as the canonical decimal string.
     *
     * The column is a DECIMAL, so it arrives with its full scale - 49.990000 -
     * and rendering that to a merchant reads as a precision the shop does not
     * have.
     *
     * @param mixed $value
     *
     * @return string '' when it could not be read as an amount
     */
    private function amountText($value, $decimals = self::FIAT_DECIMALS)
    {
        $amount = NoHoldPayMoney::display($value, $decimals);

        return $amount === null ? '' : $amount;
    }

    /**
     * How many decimal places the currency a payment was quoted in shows.
     *
     * Public and static because the webhook controller builds the same mail
     * variable from the same row, and two copies of a money-formatting rule
     * drift into two different renderings of one figure.
     *
     * Resolved from the currency id FROZEN on the payment row when the quote
     * was taken, never from the shop's current default: a shop that changes its
     * default currency afterwards must not change what an old panel says.
     *
     * @param mixed $idCurrency
     *
     * @return int
     */
    public static function quoteDecimals($idCurrency)
    {
        static $cache = array();

        $idCurrency = (int) $idCurrency;
        if ($idCurrency < 1) {
            return self::FIAT_DECIMALS;
        }
        if (isset($cache[$idCurrency])) {
            return $cache[$idCurrency];
        }

        $decimals = self::FIAT_DECIMALS;
        try {
            $currency = new Currency($idCurrency);
            if (Validate::isLoadedObject($currency) && isset($currency->precision)) {
                // String on 8.x, int on 9.x.
                $precision = (int) $currency->precision;
                if ($precision >= 0 && $precision <= NoHoldPayMoney::SCALE) {
                    $decimals = $precision;
                }
            }
        } catch (\Throwable $e) {
            $decimals = self::FIAT_DECIMALS;
        }

        $cache[$idCurrency] = $decimals;

        return $decimals;
    }

    /**
     * One column off a database row, as a string.
     *
     * @param array $row
     * @param mixed $key
     *
     * @return string
     */
    private function rowText(array $row, $key)
    {
        if (!isset($row[$key])) {
            return '';
        }

        $value = $row[$key];
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }

        return '';
    }

    /**
     * The back-office address a module button posts to.
     *
     * This module's configuration page is the one back-office address that
     * reaches this module's own code, and it answers a POST on both majors,
     * though by different routes. On PrestaShop 9 the link resolves to the
     * migrated configure route, which accepts a POST and calls getContent()
     * itself. On PrestaShop 8 that route is an overlay that redirects, and the
     * link resolves instead to the legacy address, which a POST reaches
     * directly. Either way the request arrives with the page token in the query
     * string and the action posts its own copy of that token beside it.
     *
     * @return string '' when it could not be built, which the panel reports
     *                rather than rendering a button that goes nowhere
     */
    private function configureActionUrl()
    {
        try {
            $url = $this->context->link->getAdminLink(
                'AdminModules',
                true,
                array(),
                array('configure' => $this->name)
            );

            return is_string($url) ? $url : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    // -----------------------------------------------------------------------
    // Re-verify
    // -----------------------------------------------------------------------

    /**
     * Ask NoHoldPay about one payment again, and record it if it may be recorded.
     *
     * This is the merchant's recovery when deliveries were lost - a shop that was
     * down for two days, a secret that was wrong until this morning. It runs the
     * SAME re-verification the webhook runs, under the SAME payment-scoped lock,
     * and it credits through the same settle object, so nothing about the money
     * path is decided twice in two places.
     *
     * The outermost catch branches on the settle object's ARMED FLAG rather than
     * on which statement threw. Anything that fails after money moved is reported
     * as money that may have moved, never as a failure.
     *
     * NO DELIVERY ROW IS WRITTEN by this path, and that is deliberate. That table
     * is keyed on the platform's own envelope id, which is what makes a redelivery
     * recognisable as a repeat, and there is no envelope here. Inventing an id
     * could collide with a real one and have a genuine event dismissed as a
     * duplicate. What this path leaves behind instead is the applied stamp, the
     * credit ledger row and a note on every order.
     *
     * @return array ok, message
     */
    private function answerReverify()
    {
        try {
            return $this->reverify();
        } catch (\Throwable $e) {
            if ($this->settleInstance !== null && $this->settleInstance->creditInFlight()) {
                $this->logSwallowedFailure(
                    'reverify_post_credit_failure',
                    'NoHoldPay recorded a payment from the back office and then hit an error',
                    $e
                );

                return array(
                    'ok' => false,
                    'message' => 'NoHoldPay recorded a payment against this order and then hit an error'
                        . ' before it could finish. The payment MAY OR MAY NOT have been applied to every'
                        . ' order of this cart. Reload the order and check what it shows as paid before'
                        . ' you ship anything.',
                );
            }

            $this->logSwallowedFailure(
                'reverify_failed',
                'A NoHoldPay re-verification could not be completed',
                $e
            );

            return array(
                'ok' => false,
                'message' => 'The check could not be completed. Nothing was recorded. The reason was'
                    . ' written to the shop log under NoHoldPay.',
            );
        }
    }

    /**
     * @return array ok, message
     */
    private function reverify()
    {
        $idOrder = NoHoldPaySurfaces::requestId(Tools::getValue(self::ORDER_FIELD, 0));
        if ($idOrder < 1) {
            return array('ok' => false, 'message' => 'That request did not name an order.');
        }

        $row = $this->store()->paymentForOrder($idOrder);
        if ($row === null) {
            return array('ok' => false, 'message' => 'This order has no NoHoldPay payment recorded against it.');
        }

        $paymentId = $this->rowText($row, 'payment_id');
        if ($paymentId === '') {
            return array(
                'ok' => false,
                'message' => 'No payment was ever created for this order, so there is nothing to check.',
            );
        }

        if ($this->stamped($row, 'applied_at')) {
            return array(
                'ok' => true,
                'message' => 'This payment is already recorded against the order. Nothing was changed.',
            );
        }

        // Proven, not assumed, and forced rather than memoised: this is a
        // deliberate action a merchant took after changing something. Against a
        // table created by an earlier version of this module the create is
        // skipped and an index added later never exists, which silently removes
        // the guard that stops one payment being recorded twice.
        $schema = NoHoldPaySchema::isCurrent(null, true);
        if (empty($schema['ok'])) {
            return array(
                'ok' => false,
                'message' => 'NoHoldPay could not prove that its own database tables carry the keys that'
                    . ' stop one payment being recorded twice, so it refused to record anything. Reinstall'
                    . ' the module from the Modules page to rebuild them.',
            );
        }

        $idShop = isset($row['id_shop']) ? (int) $row['id_shop'] : 0;
        $api = $this->apiForShop($idShop);
        if (!$api->hasApiKey()) {
            return array(
                'ok' => false,
                'message' => 'There is no usable API key stored for the shop this order belongs to, so'
                    . ' NoHoldPay could not be asked about this payment.',
            );
        }

        // OUTSIDE the lock. A settle lock is never held across network input and
        // output.
        $result = $api->getPayment($paymentId);
        $verdict = NoHoldPayVerify::verdict($result, $row, $api->mode());

        if ($verdict['verdict'] !== NoHoldPayVerify::OK) {
            $this->recordVerdictFailure($row, $verdict);

            return array(
                'ok' => false,
                // Asked, not told. A merchant pressing this button has been
                // sent no confirmation, so the delivery wording would open by
                // telling them a payment arrived.
                'message' => NoHoldPayVerify::explain(
                    $verdict['verdict'],
                    $verdict['reason'],
                    NoHoldPayVerify::ORIGIN_ASKED
                ),
            );
        }

        $payment = isset($result['data']) && is_array($result['data']) ? $result['data'] : array();

        $decision = NoHoldPayCredit::resolve(array(
            // The confirmed arm, always. This action exists to settle a payment
            // NoHoldPay has already confirmed, and the surplus arm is identified
            // by an event that no button can produce.
            'event' => 'payment.confirmed',
            'quoted_amount' => isset($row['quoted_amount']) ? $row['quoted_amount'] : null,
            'confirmation_type' => isset($payment['confirmation_type']) ? $payment['confirmation_type'] : null,
            // The display companions and never the raw fields beside them. A
            // crypto figure travels in the smallest unit, so the raw one reads
            // thousands of coins for a payment worth a few dollars, and a figure
            // with no companion is left out rather than converted by guesswork.
            'display_amount_received' => isset($payment['display_amount_received'])
                ? $payment['display_amount_received']
                : null,
            'display_overpaid_amount' => isset($payment['display_overpaid_amount'])
                ? $payment['display_overpaid_amount']
                : null,
            'display_shortfall' => isset($payment['display_shortfall'])
                ? $payment['display_shortfall']
                : null,
        ));

        if ($decision['credit'] !== true) {
            $this->noteOrdersQuietly($row, $decision['note']);

            return array('ok' => false, 'message' => $decision['note']);
        }

        return $this->underPaymentLock($row, $decision['note'], $payment);
    }

    /**
     * Take the payment-scoped lock, settle, release.
     *
     * Named on the PAYMENT and not on an order, because one settlement spans
     * every sibling order of a multi-order cart. Nothing inside may end the
     * request: the release is in a finally, and exit does not run one, so the
     * answer is returned to the caller and only encoded afterwards.
     *
     * @param array  $row
     * @param string $note
     * @param array  $payment
     *
     * @return array
     */
    private function underPaymentLock(array $row, $note, array $payment)
    {
        $name = NoHoldPaySchema::lockName(
            NoHoldPaySchema::LOCK_SCOPE_PAY,
            isset($row['payment_id']) ? $row['payment_id'] : ''
        );

        if ($name === null || !NoHoldPaySchema::acquireLock($name)) {
            return array(
                'ok' => false,
                'message' => 'NoHoldPay is already working on this payment. Nothing was changed. Wait a'
                    . ' moment and try again.',
            );
        }

        try {
            return $this->creditReverified($row, $note, $payment);
        } finally {
            NoHoldPaySchema::releaseLock($name);
        }
    }

    /**
     * @param array  $row
     * @param string $note
     * @param array  $payment
     *
     * @return array
     */
    private function creditReverified(array $row, $note, array $payment)
    {
        $store = $this->store();

        // Re-read under the lock. A delivery may have settled this payment
        // between the check above and the lock being granted.
        $fresh = $store->findById((int) $row['id_nhp_payment']);
        if ($fresh === null) {
            return array('ok' => false, 'message' => 'This payment is no longer recorded on this shop.');
        }
        if ($this->stamped($fresh, 'applied_at')) {
            return array(
                'ok' => true,
                'message' => 'This payment is already recorded against the order. Nothing was changed.',
            );
        }

        $result = $this->settle()->apply(
            $fresh,
            $store->ordersForPayment((int) $fresh['id_nhp_payment']),
            NoHoldPayEvents::terminalStatusFor('payment.confirmed'),
            $this->templateVars($fresh, $payment)
        );

        if ($result['applied'] !== true) {
            return array('ok' => false, 'message' => $result['note']);
        }

        // Money has moved, or was already recorded by an earlier attempt.
        // Nothing below this line may report a failure.
        $this->noteOrdersQuietly(
            $fresh,
            $note . ' This was recorded from the NoHoldPay panel on the order page.'
        );

        return array(
            'ok' => true,
            'message' => 'NoHoldPay confirmed this payment and it has been recorded against '
                . count($result['credited']) . ' order(s) of this cart. Reload the page to see it.'
                . $this->cryptoFigures($payment),
        );
    }

    /**
     * The crypto figures NoHoldPay reported, as a sentence, or nothing.
     *
     * Only the display companions are read and a figure whose companion is
     * absent is left out entirely. The raw fields beside them are in the
     * smallest unit of their coin, so a Bitcoin payment worth about eight
     * dollars carries 13300 there and rendering it unconverted reads as 13,300
     * BTC. The decimal count lives on the coin record, where nothing in this
     * module can see it, so there is no fallback to fall back to.
     *
     * @param array $payment the payment object from the API
     *
     * @return string leading space included, or the empty string
     */
    private function cryptoFigures(array $payment)
    {
        $figures = NoHoldPaySurfaces::displayFigures($payment);
        if ($figures === array()) {
            return '';
        }

        $parts = array();
        foreach ($figures as $caption => $value) {
            $parts[] = $caption . ': ' . $value;
        }

        return ' ' . implode('. ', $parts) . '.';
    }

    /**
     * @param array $row
     * @param array $verdict
     *
     * @return void
     */
    private function recordVerdictFailure(array $row, array $verdict)
    {
        // An unpaid invoice is not a failure. See Verify::isInFlightReason.
        if (NoHoldPayVerify::isInFlightReason($verdict['reason'])) {
            return;
        }

        try {
            $this->store()->recordFailure((int) $row['id_nhp_payment'], $verdict['reason']);
        } catch (\Throwable $e) {
            // A diagnostic column that could not be stamped is not a reason to
            // withhold the answer the merchant is waiting for.
            return;
        }
    }

    /**
     * @param array $row
     * @param mixed $note
     *
     * @return void
     */
    private function noteOrdersQuietly(array $row, $note)
    {
        try {
            $gateway = $this->gateway();
            foreach ($this->store()->ordersForPayment((int) $row['id_nhp_payment']) as $idOrder) {
                $gateway->note((int) $idOrder, $note);
            }
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * Variables for the state-change mail the settle sends.
     *
     * The amount is pre-formatted here rather than left to the platform's own
     * placeholder, which formats with whatever locale the request carries - and a
     * back-office request carries the employee's, not the buyer's.
     *
     * @param array $row
     * @param array $payment
     *
     * @return array
     */
    private function templateVars(array $row, array $payment)
    {
        $amount = NoHoldPayMoney::display(
            isset($row['quoted_amount']) ? $row['quoted_amount'] : null,
            self::quoteDecimals(isset($row['quoted_id_currency']) ? $row['quoted_id_currency'] : null)
        );
        $currency = NoHoldPayEvents::wireString(
            isset($row['quoted_currency']) ? $row['quoted_currency'] : '',
            8
        );

        return array(
            '{nhp_payment_id}' => NoHoldPayEvents::payloadString($payment, 'id', NoHoldPayStore::LEN_PAYMENT_ID),
            '{nhp_amount}' => $amount === null ? '' : trim($amount . ' ' . $currency),
        );
    }

    /**
     * Has this DATETIME column actually been stamped?
     *
     * A zero date is not a stamp. MySQL accepts one under the empty sql_mode a
     * default merchant host runs.
     *
     * @param array $row
     * @param mixed $key
     *
     * @return bool
     */
    private function stamped(array $row, $key)
    {
        $value = trim($this->rowText($row, $key));

        return $value !== '' && strpos($value, '0000-00-00') !== 0;
    }

    /**
     * The API client for the shop a payment belongs to.
     *
     * Read against that shop explicitly rather than against whichever shop the
     * employee's back office happens to be in. On a multistore install an
     * employee can be looking at an order of one shop with the context set to
     * another, and asking the wrong shop's account about a payment answers that
     * it does not exist.
     *
     * @param int $idShop
     *
     * @return NoHoldPayApi
     */
    private function apiForShop($idShop)
    {
        return new NoHoldPayApi(
            NoHoldPaySettings::normaliseApiBase($this->shopConfig(NoHoldPaySettings::KEY_API_BASE, $idShop)),
            $this->shopConfig(NoHoldPaySettings::KEY_API_KEY, $idShop),
            $this->userAgent()
        );
    }

    /**
     * @param string $key
     * @param int    $idShop 0 for the ambient shop
     *
     * @return string
     */
    private function shopConfig($key, $idShop)
    {
        try {
            $value = (int) $idShop > 0
                ? Configuration::get($key, null, null, (int) $idShop)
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
        if ($this->storeInstance === null) {
            $this->storeInstance = new NoHoldPayStore(new NoHoldPayStoreDb());
        }

        return $this->storeInstance;
    }

    /**
     * @return NoHoldPayOrderGateway
     */
    private function gateway()
    {
        if ($this->gatewayInstance === null) {
            $this->gatewayInstance = new NoHoldPaySettleOrders();
        }

        return $this->gatewayInstance;
    }

    /**
     * @return NoHoldPaySettle
     */
    private function settle()
    {
        if ($this->settleInstance === null) {
            $states = new NoHoldPayStates($this->name);
            $this->settleInstance = new NoHoldPaySettle(
                $this->store(),
                $this->gateway(),
                $this->displayName,
                // Per row, never frozen here: this one object serves the
                // Re-verify button AND every payment the sweep loops through.
                array(__CLASS__, 'settlePrecisionFor'),
                $states->confirmedStateId()
            );
        }

        return $this->settleInstance;
    }

    /**
     * The computing precision ONE payment's settle tolerance must be sized in.
     *
     * ONE IMPLEMENTATION, SHARED BY ALL THREE CREDIT-CAPABLE PATHS - the
     * webhook, the order-page Re-verify button, and the reconciler's sweep.
     * That is the whole point of it being here. This rule was written down and
     * pinned by a test that inspected the webhook controller alone, so the
     * other two paths quietly sized their tolerance from the AMBIENT currency
     * for as long as they existed.
     *
     * The tolerance is one minor unit per order, so the unit it counts decides
     * how much divergence between the order totals and the quote is admitted.
     * That unit belongs to the currency the payment was QUOTED in, which the
     * row carries and which the settle path already proves every order of the
     * set shares. It is NOT the ambient one: PrestaShop answers its computing
     * precision for the currency on the context, a machine callback has no
     * session to have set one, and the back office sets it to the shop DEFAULT
     * currency. On a shop whose default carries no decimals - JPY, KRW, VND,
     * CLP, ISK - that widens the allowance from 0.01 to 1.00 against an order
     * set quoted in one that carries two, and money gets credited that was
     * never received. On the reverse pairing, a 3-decimal default like BHD, it
     * refuses legitimate multi-package carts that the other path accepts, so
     * the same payment gets two different answers depending on who settles it.
     *
     * Core rounded each order's total when the order was CREATED, in the
     * currency the front office forces to equal the cart's, so the quoted
     * currency is the same unit those totals were rounded to.
     *
     * @param array $row the stored payment row
     *
     * @return int -1 when it could not be read, which the settle path refuses on
     */
    public static function settlePrecisionFor(array $row)
    {
        $idCurrency = isset($row['quoted_id_currency']) ? (int) $row['quoted_id_currency'] : 0;

        // A row carrying no currency at all is one the settle path refuses on
        // its own quote check, and that refusal names the fault far better than
        // an unusable-precision one would, so it is left to get there.
        if ($idCurrency < 1) {
            return self::ambientPrecision();
        }

        try {
            $currency = new Currency($idCurrency);
            if (!Validate::isLoadedObject($currency) || !is_numeric($currency->precision)) {
                return -1;
            }

            $converter = new \PrestaShop\PrestaShop\Core\Localization\CLDR\ComputingPrecision();

            return (int) $converter->getPrecision((int) $currency->precision);
        } catch (\Throwable $e) {
            return -1;
        }
    }

    /**
     * The shop's ambient computing precision.
     *
     * The fallback of last resort, and right only by coincidence - see
     * settlePrecisionFor(). Static so the shared resolver above can reach it
     * from a context that has no module instance.
     *
     * @return int -1 when it could not be read
     */
    private static function ambientPrecision()
    {
        try {
            $context = Context::getContext();

            // Core reads $this->currency->precision without checking it is
            // there, so asking a context that has no currency emits a warning
            // from inside PrestaShop. Harmless on a page, not harmless on the
            // webhook: a warning printed before the output buffer opens sends
            // headers, after which http_response_code() no-ops and a deliberate
            // 503 is delivered as a 200, which retires a redelivery that would
            // have settled. Refusing is the same answer the warning path
            // reached anyway, minus the output.
            if (!is_object($context) || !Validate::isLoadedObject($context->currency)) {
                return -1;
            }

            return (int) $context->getComputingPrecision();
        } catch (\Throwable $e) {
            return -1;
        }
    }


    // -----------------------------------------------------------------------
    // Test connection
    // -----------------------------------------------------------------------

    /**
     * Answer one of the back-office buttons, then stop the request.
     *
     * All three arrive as a POST to this same configuration page, so all three
     * have already passed the back-office firewall that served it. On top of
     * that each must carry the employee-bound page token and come from an
     * employee allowed to change module settings, both checked here, both
     * failing closed and both BEFORE the action is dispatched - the Re-verify
     * action can move money, so its guard is not allowed to depend on which
     * branch runs, and a guard written per branch is a guard the next branch
     * forgets.
     *
     * The Re-verify button lives on an order page rather than on this one. It
     * posts here because this is the one back-office address that reaches this
     * module's own code on both PrestaShop majors, and it posts rather than
     * links because a link that credits an order is a link a browser may follow
     * on its own.
     *
     * @return void it does not return at all when it recognises the request
     */
    private function answerAjaxAction()
    {
        $action = Tools::getValue(self::ACTION_FIELD);
        if (!in_array($action, self::ajaxActions(), true)) {
            return;
        }

        if (!$this->employeeMayConfigure()) {
            $this->emitJson(array(
                'ok' => false,
                'message' => 'Your employee account is not allowed to change module settings.',
            ));
        }

        // The EMPLOYEE-BOUND page token, not PrestaShop's own admin token, and
        // every button on this page is checked against the same one. PrestaShop
        // 9 randomises its admin token per request - its own checker accepts
        // every form of it, but two readings of it are different strings, so a
        // comparison between them can never pass. That is not a theory: it is
        // what silently broke the Test connection button until it was found, and
        // the symptom was a button that always answered that the page had
        // expired. This token is derived from the employee id and the shop's
        // cookie secret, so it is the same string on every request of a session.
        // PrestaShop has already checked its own token in the address before any
        // of this module's code runs; this is the second gate, not the first.
        $token = $this->pageToken();
        $posted = Tools::getValue(self::TOKEN_FIELD, '');
        if ($token === '' || !is_string($posted) || !hash_equals($token, $posted)) {
            $this->emitJson(array(
                'ok' => false,
                'message' => 'This page has expired. Reload it and try again.',
            ));
        }

        if ($action === self::ACTION_REVERIFY) {
            $this->emitJson($this->answerReverify());
        }

        if ($action === self::ACTION_TEST_WEBHOOK) {
            $this->emitJson($this->testWebhookResult());
        }

        if (in_array($action, self::groupActions(), true)) {
            $this->emitJson($this->answerGroupAction($action));
        }

        $this->emitJson($this->testConnectionResult());
    }

    /**
     * Every action this page answers, and it is the ONE list.
     *
     * The guards above run before the dispatch and are shared by all of them, so
     * an action that is recognised here without being added to the dispatch
     * below falls through to the connection test rather than to an unguarded
     * branch. Adding one to the dispatch without adding it here answers nothing
     * at all. Neither mistake can produce an action that skipped a guard.
     *
     * @return string[]
     */
    private static function ajaxActions()
    {
        return array_merge(
            array(self::ACTION_TEST_CONNECTION, self::ACTION_REVERIFY, self::ACTION_TEST_WEBHOOK),
            self::groupActions()
        );
    }

    /**
     * @return string[]
     */
    private static function groupActions()
    {
        return array(
            self::ACTION_GROUP_SAVE,
            self::ACTION_GROUP_DELETE,
            self::ACTION_GROUP_TOGGLE,
            self::ACTION_GROUP_ORDER,
        );
    }

    /**
     * Call this shop's own webhook address and report what came back.
     *
     * The health probe on the other end already exists and is behind the same
     * URL-token gate a real delivery passes, so this proves the exact path a
     * payment notification takes rather than a stand-in for it. It carries no
     * secret and creates nothing.
     *
     * The verdict itself is a pure function over the local facts and the one
     * response, so every branch of it is exercised by the suite with no network.
     * All this method does is gather and call.
     *
     * @return array ok, message
     */
    private function testWebhookResult()
    {
        $facts = $this->webhookProbeFacts();

        // Asked before the request rather than after it, so an address that
        // could never work does not spend eight seconds proving it.
        $response = NoHoldPayWebhookProbe::worthAttempting($facts)
            ? $this->fetchOwnWebhook($facts['webhook_url'])
            : null;

        $verdict = NoHoldPayWebhookProbe::verdict($facts, $response);

        return array('ok' => $verdict['ok'], 'message' => $verdict['message']);
    }

    /**
     * What this shop can say about its own webhook address without asking it.
     *
     * @return array
     */
    private function webhookProbeFacts()
    {
        $token = Configuration::getGlobalValue(NoHoldPaySettings::KEY_URL_TOKEN);

        return array(
            'webhook_url' => $this->webhookUrl(),
            'module_version' => (string) $this->version,
            'ps_version' => (string) _PS_VERSION_,
            'php_version' => PHP_VERSION,
            'secret_configured' => trim((string) Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_SECRET)) !== '',
            'url_token_configured' => NoHoldPaySettings::isUrlToken($token),
        );
    }

    /**
     * One GET to our own address, normalised to what the verdict layer reads.
     *
     * FOUR OPTIONS HERE ARE NOT PREFERENCES.
     *
     * The certificate is verified, because the platform verifies it too - a test
     * that passed against a certificate NoHoldPay would reject is a test that
     * says the opposite of the truth.
     *
     * Redirects are not followed. The webhook address carries this shop's
     * private URL token in its query string, and a followed redirect hands that
     * token to whatever host the redirect names.
     *
     * The body is bounded, because on the failure path the answer is a whole
     * theme page and nothing in it is read beyond its first few hundred bytes.
     *
     * Both timeouts are short, because an employee is waiting on a button and
     * the question "did anything answer" gets no better answer from waiting.
     *
     * The cURL handle is deliberately not closed by hand: it is function-local
     * and freed on return on every supported version, while an explicit close
     * raises a deprecation on the newest one.
     *
     * @param string $url
     *
     * @return array|null status, error, body; null when no request could be made
     */
    private function fetchOwnWebhook($url)
    {
        if (!is_string($url) || $url === '' || !function_exists('curl_init')) {
            return null;
        }

        try {
            $ch = curl_init();
            if ($ch === false) {
                return null;
            }

            curl_setopt_array($ch, array(
                CURLOPT_URL => $url,
                CURLOPT_CUSTOMREQUEST => 'GET',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER => false,
                CURLOPT_CONNECTTIMEOUT => self::WEBHOOK_PROBE_CONNECT_TIMEOUT,
                CURLOPT_TIMEOUT => self::WEBHOOK_PROBE_TIMEOUT,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_USERAGENT => $this->userAgent(),
            ));

            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = (string) curl_error($ch);
        } catch (\Throwable $e) {
            return null;
        }

        $body = is_string($raw) ? $raw : '';
        if (strlen($body) > self::WEBHOOK_PROBE_MAX_BODY) {
            $body = substr($body, 0, self::WEBHOOK_PROBE_MAX_BODY);
        }

        return array('status' => $status, 'error' => $error, 'body' => $body);
    }

    /**
     * @return array
     */
    private function testConnectionResult()
    {
        $key = $this->posted(NoHoldPaySettings::KEY_API_KEY);
        $key = is_string($key) ? trim($key) : '';
        if ($key === '') {
            $key = trim((string) Configuration::get(NoHoldPaySettings::KEY_API_KEY));
        }
        if ($key === '') {
            return array('ok' => false, 'message' => 'There is no API key to test. Paste one into the field above.');
        }
        if (NoHoldPaySettings::normaliseApiKey($key) === null) {
            return array(
                'ok' => false,
                'message' => 'That is not a NoHoldPay key. A key begins with pk_live_ or pk_test_.',
            );
        }

        $base = $this->posted(NoHoldPaySettings::KEY_API_BASE);
        if ($base === null) {
            $base = Configuration::get(NoHoldPaySettings::KEY_API_BASE);
        }
        $base = NoHoldPaySettings::normaliseApiBase($base);
        if ($base === null) {
            return array(
                'ok' => false,
                'message' => 'The API endpoint in the form is not one this module will send a key to.'
                    . ' Use an https address, or clear the field.',
            );
        }

        $api = new NoHoldPayApi($base, $key, $this->userAgent());
        $result = $api->ping();

        $mode = NoHoldPayApi::keyMode($key);
        $host = $this->hostOf($api->baseUrl());

        if (!empty($result['ok'])) {
            return array(
                'ok' => true,
                'message' => 'NoHoldPay at ' . $host . ' accepted this ' . ($mode === 'live' ? 'live' : 'test')
                    . ' key.',
            );
        }

        return array('ok' => false, 'message' => $this->explainPing($result, $host));
    }

    /**
     * Turn a failed ping into something a merchant can act on.
     *
     * Branches on the stable code, never on the message text. The message is
     * appended only after the client has scrubbed the key out of it.
     *
     * @param array  $result
     * @param string $host
     *
     * @return string
     */
    private function explainPing(array $result, $host)
    {
        $code = isset($result['code']) && is_string($result['code']) ? $result['code'] : '';
        $status = isset($result['status']) ? (int) $result['status'] : 0;

        if ($code === 'TRANSPORT_ERROR') {
            return 'This shop could not reach ' . $host . ' at all. Check that outbound https from this server is'
                . ' allowed, and that any proxy is configured.';
        }
        if ($code === 'INVALID_RESPONSE') {
            return $host . ' answered, but not with something this module could read. A proxy or a captive portal'
                . ' is the usual cause.';
        }
        if ($status === 401 || $status === 403) {
            return $host . ' refused this key. Check that you copied the whole key, and that it belongs to the'
                . ' account you expect.';
        }

        $message = isset($result['message']) && is_string($result['message']) ? trim($result['message']) : '';
        $scrubbed = $message === '' ? '' : NoHoldPayLog::scrub($message);
        $suffix = is_string($scrubbed) && $scrubbed !== '' ? ' ' . $scrubbed : '';

        return $host . ' refused the request' . ($status > 0 ? ' with HTTP ' . $status : '') . '.' . $suffix;
    }

    /**
     * @param mixed $url
     *
     * @return string
     */
    private function hostOf($url)
    {
        if (!is_string($url) || $url === '') {
            return 'NoHoldPay';
        }
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'NoHoldPay';
    }

    /**
     * @return string
     */
    private function userAgent()
    {
        return 'noholdpay-prestashop/' . $this->version . ' PrestaShop/' . _PS_VERSION_;
    }

    /**
     * May the signed-in employee change this module's settings?
     *
     * Fails closed on every ambiguity. A superadmin passes outright, otherwise
     * the profile has to carry edit rights on the module screen, and an
     * employee this cannot be established for is refused.
     *
     * @return bool
     */
    private function employeeMayConfigure()
    {
        try {
            $employee = isset($this->context->employee) ? $this->context->employee : null;
            if (!is_object($employee) || (int) $employee->id < 1) {
                return false;
            }
            if (method_exists($employee, 'isSuperAdmin') && $employee->isSuperAdmin()) {
                return true;
            }
            if (!class_exists('Profile') || !method_exists('Profile', 'getProfileAccess') || !class_exists('Tab')) {
                return false;
            }

            // Several candidate screens, because the one that renders this page
            // and the one that carries the permission are not the same screen
            // and have not been for several majors. Any of them granting edit
            // is a grant, and none of them resolving is a refusal.
            foreach (NoHoldPaySettings::moduleManagerTabs() as $className) {
                $idTab = (int) Tab::getIdFromClassName($className);
                if ($idTab < 1) {
                    continue;
                }
                $access = Profile::getProfileAccess((int) $employee->id_profile, $idTab);
                if (is_array($access) && !empty($access['edit'])) {
                    return true;
                }
            }

            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * PrestaShop's own page token, for the addresses PrestaShop itself checks.
     *
     * Used to build a form action and a button's target, never to compare
     * against a value that came back from a page. On PrestaShop 9 this returns a
     * randomized form of the shop's token - a different string on every call,
     * all of which its own checker accepts - so comparing two of them is a check
     * that can never pass. See NoHoldPaySettings::pageToken() for the value that
     * comparison uses instead.
     *
     * @return string '' when it cannot be produced, which every caller treats
     *                as a refusal rather than as a token that matches nothing
     */
    private function adminToken()
    {
        try {
            if (method_exists('Tools', 'getAdminTokenLite')) {
                $token = Tools::getAdminTokenLite('AdminModules');
                if (is_string($token) && $token !== '') {
                    return $token;
                }
            }
        } catch (\Throwable $e) {
            return '';
        }

        return '';
    }

    /**
     * The token this module's own buttons carry and this module checks.
     *
     * Employee-bound, derived from the shop's own cookie secret, and the same
     * value on every request of a session - which is exactly what PrestaShop 9's
     * token is not. It is the second gate: the platform has already checked its
     * own token in the address before any of this module's code runs.
     *
     * @return string '' when it cannot be produced, which is a refusal
     */
    private function pageToken()
    {
        try {
            $employee = isset($this->context->employee) ? $this->context->employee : null;
            if (!is_object($employee)) {
                return '';
            }

            return NoHoldPaySettings::pageToken(
                (int) $employee->id,
                defined('_COOKIE_KEY_') ? _COOKIE_KEY_ : ''
            );
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * @return string
     */
    private function configureUrl()
    {
        $index = '';
        if (class_exists('AdminController') && isset(AdminController::$currentIndex)) {
            $index = (string) AdminController::$currentIndex;
        }
        if ($index === '') {
            $index = 'index.php?controller=AdminModules';
        }

        return $index . '&configure=' . $this->name;
    }

    /**
     * Send one JSON answer and end the request.
     *
     * Every output buffer is destroyed first. The back-office page is part-way
     * through rendering when this runs, and appending JSON to half a page gives
     * the caller nothing it can parse. Buffering is why the headers can still
     * be set at this point, and the guard covers the case where they cannot.
     *
     * @param array $payload
     *
     * @return void it never returns
     */
    private function emitJson(array $payload)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }

        $body = json_encode($payload);
        echo is_string($body) ? $body : '{"ok":false,"message":"The result could not be encoded."}';

        exit;
    }
}
