<?php
/**
 * The configuration self-check for the NoHoldPay PrestaShop module.
 *
 * WHY THIS EXISTS. A PrestaShop payment module can be installed, enabled,
 * correctly configured and still not appear at the checkout, for at least six
 * independent reasons, none of which raises an error anywhere a merchant will
 * look. The module is disabled for the current shop. The paymentOptions hook
 * row was switched off, and hook status is cached, so switching it back on does
 * nothing until the cache clears. Payment Preferences has no country or no
 * currency ticked for this module. The cart is under the configured floor. The
 * webhook secret is missing, so the module declines to offer a method it could
 * never settle. Each of those looks identical from the buyer's side: no payment
 * method, no message, no log entry.
 *
 * So the panel enumerates every cause that can actually be detected and reports
 * each one separately. A single "everything looks fine" line would be worse
 * than nothing, because the one thing a merchant already knows is that
 * everything is not fine.
 *
 * PURITY. This class takes a facts array and returns a verdict list. It reads
 * no database, no configuration and no request. Every branch is therefore
 * reachable from the test suite, which matters because the panel is only useful
 * if it names the RIGHT cause, and the cheap way to be wrong is to report a
 * fault the shop does not have.
 *
 * FAIL CLOSED. A fact the caller could not gather is reported as a failure that
 * says so, never as a pass. "We could not check" and "we checked and it is
 * fine" must never render as the same green row.
 *
 * The copy here is deliberately not translated. These sentences are what a
 * merchant pastes into a support conversation, and one language keeps that
 * legible to whoever reads it. The pure layer also cannot reach the translator,
 * and routing it back out through the module would put half of each sentence in
 * a different file from the branch that chose it.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPaySelfCheck
{
    /** The check found what it was looking for. */
    const PASS = 'pass';

    /** The check found something that stops payments outright. */
    const FAIL = 'fail';

    /** Working, but with a consequence the merchant may not have intended. */
    const WARN = 'warn';

    /** Longest merchant-supplied fragment echoed back into a detail line. */
    const MAX_ECHO = 120;

    /**
     * Every check, in the order the panel renders them.
     *
     * Written out as data so the panel's own summary line cannot drift from the
     * number of checks that actually ran, and so the suite can assert that
     * run() answers for every one of them rather than quietly skipping a branch
     * whose facts were missing.
     *
     * @return string[]
     */
    public static function ids()
    {
        return array(
            'module_active',
            'shop_enabled',
            'api_key',
            'api_base',
            'webhook_secret',
            'webhook_address',
            'webhook_tolerance',
            'hooks',
            'payment_country',
            'payment_currency',
            'minimum_total',
            'coin_groups',
            'order_states',
            'abandonment_states',
            'schema',
            'delivery_failure',
            'maintenance_pass',
        );
    }

    /**
     * Run every check against one snapshot of the shop.
     *
     * Recognised facts, all optional and all failing closed when absent:
     *
     *   module_active        bool    the module row is active
     *   shop_enabled         bool    active for the shop being configured
     *   api_key              string  as stored
     *   api_base             string  the override, empty for the default
     *   webhook_secret       string  as stored
     *   webhook_url          string  the address this shop built, empty when it
     *                                could not be built
     *   webhook_tolerance    mixed   as stored, before clamping
     *   hooks                array   hook name to array(registered, active)
     *   countries            int     rows in the module country restriction
     *   currencies           int     rows in the module currency restriction
     *   minimum_total        string  decimal string
     *   groups_readable      bool    the coin-group rows could be read at all
     *   groups_total         int     rows stored for this shop
     *   groups_offerable     int     rows a cart above every floor would see
     *   groups_broken        array   labels of enabled rows that cannot be shown
     *   catch_all            bool    the ungrouped option, already interpreted
     *   order_states         array   state key to resolved id
     *   abandonment          array   config key to configured id
     *   allowed_abandonment  int[]   the ids that restore stock
     *   schema               array   the structural report
     *   state_readable       bool    the shop state row could be read at all
     *   last_failure         mixed   failure class from the shop state row
     *   last_failure_at      mixed   when it was recorded
     *   maintenance_ran_at   mixed   when a maintenance pass last started
     *
     * @param array $facts
     *
     * @return array[] one entry per id(), each with id, status, title, detail
     */
    public static function run(array $facts)
    {
        // Called out one by one rather than dispatched from ids(), so the list
        // is readable and so a check can never be reached by anything but this
        // file. The suite asserts that this list and ids() stay the same list,
        // which is the only thing the indirection would have bought.
        return array(
            self::checkModuleActive($facts),
            self::checkShopEnabled($facts),
            self::checkApiKey($facts),
            self::checkApiBase($facts),
            self::checkWebhookSecret($facts),
            self::checkWebhookAddress($facts),
            self::checkWebhookTolerance($facts),
            self::checkHooks($facts),
            self::checkPaymentCountry($facts),
            self::checkPaymentCurrency($facts),
            self::checkMinimumTotal($facts),
            self::checkCoinGroups($facts),
            self::checkOrderStates($facts),
            self::checkAbandonmentStates($facts),
            self::checkSchema($facts),
            self::checkDeliveryFailure($facts),
            self::checkMaintenancePass($facts),
        );
    }

    /**
     * Count the verdicts.
     *
     * Derived from the list that was actually produced, never from ids(), so
     * the number the panel prints is the number of rows underneath it.
     *
     * @param array $checks
     *
     * @return array total, passed, warned, failed, ok
     */
    public static function summary(array $checks)
    {
        $summary = array('total' => 0, 'passed' => 0, 'warned' => 0, 'failed' => 0, 'ok' => true);

        foreach ($checks as $check) {
            if (!is_array($check) || !isset($check['status'])) {
                continue;
            }
            ++$summary['total'];
            if ($check['status'] === self::PASS) {
                ++$summary['passed'];
            } elseif ($check['status'] === self::WARN) {
                ++$summary['warned'];
            } else {
                ++$summary['failed'];
            }
        }

        $summary['ok'] = $summary['failed'] === 0;

        return $summary;
    }

    // -----------------------------------------------------------------------
    // The checks
    // -----------------------------------------------------------------------

    /**
     * @param array $facts
     *
     * @return array
     */
    protected static function checkModuleActive(array $facts)
    {
        if (self::flag($facts, 'module_active')) {
            return self::entry('module_active', self::PASS, 'Module enabled', 'The module is enabled.');
        }

        return self::entry(
            'module_active',
            self::FAIL,
            'Module enabled',
            'The module is installed but switched off, so no payment method is offered.'
                . ' Enable NoHoldPay in Modules, Module Manager.'
        );
    }

    /**
     * @param array $facts
     *
     * @return array
     */
    protected static function checkShopEnabled(array $facts)
    {
        if (self::flag($facts, 'shop_enabled')) {
            return self::entry('shop_enabled', self::PASS, 'Enabled for this shop', 'The module is enabled for this shop.');
        }

        return self::entry(
            'shop_enabled',
            self::FAIL,
            'Enabled for this shop',
            'The module is not enabled for the shop you are configuring, so the method is invisible on that'
                . ' shop only. Open Modules, Module Manager while that shop is selected and enable it there.'
        );
    }

    /**
     * @param array $facts
     *
     * @return array
     */
    protected static function checkApiKey(array $facts)
    {
        $key = self::text($facts, 'api_key');

        if ($key === '') {
            return self::entry(
                'api_key',
                self::FAIL,
                'API key',
                'No API key is stored, so the module cannot create a payment and offers no method at the'
                    . ' checkout. Paste a key from your NoHoldPay dashboard into the NoHoldPay account section on this page.'
            );
        }

        $mode = NoHoldPayApi::keyMode($key);
        if ($mode === null) {
            return self::entry(
                'api_key',
                self::FAIL,
                'API key',
                'The stored key does not begin with pk_live_ or pk_test_, and that prefix is the only thing'
                    . ' that decides whether this shop is in live or test mode. Paste the key again.'
            );
        }

        // A TEST KEY IS A MODE, NOT A FAULT, so this passes rather than asking
        // for a review. The panel above the settings form is where a merchant
        // looks for the reason their checkout is not working, and a shop that is
        // deliberately in test mode sat there permanently flagged - which is how
        // a merchant learns to scroll past that panel, and then misses the row
        // that was a real fault. The mode is not hidden by this: the account
        // section on the same page carries it in its own heading, which is the
        // neutral place for it and is on screen whether this list is read or not.
        if ($mode === 'test') {
            return self::entry(
                'api_key',
                self::PASS,
                'API key',
                'A test key is stored, so every payment is a test payment and no real funds move.'
                    . ' Swap it for a live key when you are ready to take money.'
            );
        }

        return self::entry('api_key', self::PASS, 'API key', 'A live key is stored.');
    }

    /**
     * @param array $facts
     *
     * @return array
     */
    protected static function checkApiBase(array $facts)
    {
        $base = self::text($facts, 'api_base');

        if ($base === '') {
            return self::entry('api_base', self::PASS, 'API endpoint', 'The shipped NoHoldPay endpoint is in use.');
        }

        if (!NoHoldPayUrl::isSafeApiBase($base)) {
            return self::entry(
                'api_base',
                self::FAIL,
                'API endpoint',
                'The stored endpoint override is not one this module will send a key to, so it is ignored and'
                    . ' the shipped endpoint is used instead. Clear the field, or set an https address.'
            );
        }

        return self::entry(
            'api_base',
            self::WARN,
            'API endpoint',
            'A custom endpoint is in use rather than the shipped one. Clear the field to go back to the default.'
        );
    }

    /**
     * @param array $facts
     *
     * @return array
     */
    protected static function checkWebhookSecret(array $facts)
    {
        if (self::text($facts, 'webhook_secret') !== '') {
            return self::entry('webhook_secret', self::PASS, 'Webhook secret', 'A webhook secret is stored.');
        }

        return self::entry(
            'webhook_secret',
            self::FAIL,
            'Webhook secret',
            'No webhook secret is stored. Without it a confirmed payment can never be credited to an order, so'
                . ' the module offers no method at all rather than take money it could not record. Copy the'
                . ' secret from your NoHoldPay dashboard.'
        );
    }

    /**
     * Can NoHoldPay reach this shop at all?
     *
     * The failure this panel could not see before. A shop on a local or staging
     * address builds a webhook address nothing on the internet can deliver to,
     * and every other check here passes while no payment can ever be credited -
     * so the summary line said nothing was stopping payments on a shop
     * NoHoldPay could never answer.
     *
     * The verdict is the health probe's, called and not restated. That layer
     * already carries the reserved-range table and the PHP-version divergences
     * behind the public-host decision, and a second opinion here would be a
     * second thing to keep in step with it. Its sentence is reused verbatim for
     * the three address-shaped answers, which it reaches before it looks at the
     * URL token or the webhook secret, so each is correct however this caller
     * gathered its facts.
     *
     * Its remaining answers are deliberately NOT read. They are about the URL
     * token and the webhook secret, which the check beside this one already
     * owns, and saying one fault twice in two voices sends a merchant looking
     * for two faults.
     *
     * A private or unroutable address WARNS rather than fails. It is the normal
     * state of every local and staging install, nothing on the configuration
     * page can change it, and a row that is permanently red on every
     * development shop teaches a merchant to read past red.
     *
     * @param array $facts
     *
     * @return array
     */
    protected static function checkWebhookAddress(array $facts)
    {
        $url = self::text($facts, 'webhook_url');
        $probe = NoHoldPayFailures::healthProbe(array('webhook_url' => $url));
        $status = isset($probe['url_status']) ? (string) $probe['url_status'] : NoHoldPayFailures::URL_MISSING;
        $message = isset($probe['message']) && is_string($probe['message']) ? trim($probe['message']) : '';

        if ($status === NoHoldPayFailures::URL_MISSING || $status === NoHoldPayFailures::URL_UNUSABLE) {
            return self::entry(
                'webhook_address',
                self::FAIL,
                'Webhook address',
                $message === ''
                    ? 'This shop has no usable webhook address, so there is nowhere for NoHoldPay to deliver a'
                        . ' payment notification. Save this page once to rebuild it.'
                    : $message
            );
        }

        if ($status === NoHoldPayFailures::URL_NOT_PUBLIC) {
            return self::entry(
                'webhook_address',
                self::WARN,
                'Webhook address',
                $message === ''
                    ? 'This shop webhook address is not reachable from the internet, so NoHoldPay cannot deliver'
                        . ' a payment notification to it. That is normal on a local or staging install.'
                    : $message
            );
        }

        if (self::isPlainHttpUrl($url)) {
            return self::entry(
                'webhook_address',
                self::WARN,
                'Webhook address',
                'The webhook address is a plain http address, so every payment notification travels'
                    . ' unencrypted. Install a certificate and switch this shop to https.'
            );
        }

        return self::entry(
            'webhook_address',
            self::PASS,
            'Webhook address',
            'The webhook address is an https address that NoHoldPay can reach from the internet.'
        );
    }

    /**
     * The scheme, and nothing else.
     *
     * Not a second opinion on whether the address is usable or public - both of
     * those belong to the layer above and are already decided by the time this
     * is asked. Reading the scheme here is what keeps one encrypted address and
     * one unencrypted address from sharing a sentence.
     *
     * @param string $url
     *
     * @return bool
     */
    private static function isPlainHttpUrl($url)
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);

        return is_string($scheme) && strtolower($scheme) === 'http';
    }

    /**
     * @param array $facts
     *
     * @return array
     */
    protected static function checkWebhookTolerance(array $facts)
    {
        $stored = isset($facts['webhook_tolerance']) ? $facts['webhook_tolerance'] : null;
        $effective = NoHoldPayWebhook::normaliseTolerance($stored);
        $raw = is_string($stored) || is_int($stored) ? trim((string) $stored) : '';

        if ($raw !== '' && $raw !== (string) $effective) {
            return self::entry(
                'webhook_tolerance',
                self::WARN,
                'Webhook replay window',
                'The stored replay window is outside the range this module accepts, so ' . $effective
                    . ' seconds is used instead. Set a value between ' . NoHoldPayWebhook::MIN_TOLERANCE
                    . ' and ' . NoHoldPayWebhook::MAX_TOLERANCE . ' seconds.'
            );
        }

        return self::entry(
            'webhook_tolerance',
            self::PASS,
            'Webhook replay window',
            'Deliveries are accepted within ' . $effective . ' seconds of their timestamp.'
        );
    }

    /**
     * @param array $facts
     *
     * @return array
     */
    protected static function checkHooks(array $facts)
    {
        $observed = isset($facts['hooks']) && is_array($facts['hooks']) ? $facts['hooks'] : array();
        $critical = NoHoldPaySettings::criticalHooks();

        $blocking = array();
        $degraded = array();

        foreach (NoHoldPaySettings::hooks() as $name) {
            $row = isset($observed[$name]) && is_array($observed[$name]) ? $observed[$name] : null;

            // No row at all means the probe could not answer for this hook, and
            // an unanswered probe is not a pass.
            $broken = $row === null
                || empty($row['registered'])
                || empty($row['active']);

            if (!$broken) {
                continue;
            }
            if (in_array($name, $critical, true)) {
                $blocking[] = $name;
            } else {
                $degraded[] = $name;
            }
        }

        if ($blocking !== array()) {
            return self::entry(
                'hooks',
                self::FAIL,
                'Checkout hook',
                'The hook that puts NoHoldPay on the checkout is missing or switched off (' . implode(', ', $blocking)
                    . '), so no payment method appears and nothing is logged. Reset the hooks by reinstalling the'
                    . ' module, then clear the shop cache, because hook status is cached and re-enabling one does'
                    . ' not take effect until it is.'
            );
        }

        if ($degraded !== array()) {
            return self::entry(
                'hooks',
                self::WARN,
                'Checkout hook',
                'The checkout hook is fine, but these are missing or switched off (' . implode(', ', $degraded)
                    . '). Payments still work. What is lost is the panel a returning buyer sees and the'
                    . ' back-office order panel.'
            );
        }

        return self::entry('hooks', self::PASS, 'Checkout hook', 'Every hook this module needs is registered and active.');
    }

    /**
     * @param array $facts
     *
     * @return array
     */
    protected static function checkPaymentCountry(array $facts)
    {
        if (self::positiveInt($facts, 'countries') > 0) {
            return self::entry(
                'payment_country',
                self::PASS,
                'Countries in Payment Preferences',
                'The method is allowed for at least one country.'
            );
        }

        return self::entry(
            'payment_country',
            self::FAIL,
            'Countries in Payment Preferences',
            'No country allows this payment method, so it is hidden from every buyer with no message.'
                . ' Tick NoHoldPay for your countries in Payment, Preferences.'
        );
    }

    /**
     * @param array $facts
     *
     * @return array
     */
    protected static function checkPaymentCurrency(array $facts)
    {
        if (self::positiveInt($facts, 'currencies') > 0) {
            return self::entry(
                'payment_currency',
                self::PASS,
                'Currencies in Payment Preferences',
                'The method is allowed for at least one currency.'
            );
        }

        return self::entry(
            'payment_currency',
            self::FAIL,
            'Currencies in Payment Preferences',
            'No currency allows this payment method, so it is hidden from every buyer with no message.'
                . ' Tick NoHoldPay for your currencies in Payment, Preferences.'
        );
    }

    /**
     * @param array $facts
     *
     * @return array
     */
    protected static function checkMinimumTotal(array $facts)
    {
        $stored = self::text($facts, 'minimum_total');
        $minimum = NoHoldPaySettings::normaliseMinimumTotal($stored === '' ? '0' : $stored);

        if ($minimum === null) {
            return self::entry(
                'minimum_total',
                self::FAIL,
                'Minimum order total',
                'The stored minimum order total is not a number this module can read, so it cannot decide which'
                    . ' carts to offer. Set it to 0 or to a plain decimal amount.'
            );
        }

        if (NoHoldPayMoney::cmp($minimum, '0') === 0) {
            return self::entry(
                'minimum_total',
                self::PASS,
                'Minimum order total',
                'No minimum is set, so every cart sees the method.'
            );
        }

        return self::entry(
            'minimum_total',
            self::WARN,
            'Minimum order total',
            'Carts below ' . self::echoValue($minimum) . ' do not see NoHoldPay at all, and the buyer is told'
                . ' nothing. Set it to 0 if that was not intended.'
        );
    }

    /**
     * Which crypto options a buyer is actually offered, and why one is missing.
     *
     * A coin group is invisible for four unrelated reasons and only one of them
     * looks like a mistake from the outside. It is switched off. It cannot be
     * read at all, because it has no name or no usable coin. It carries its own
     * floor and this cart is under it. Or every group is off and the ungrouped
     * option was switched off with them, which leaves the shop with no crypto
     * method at all - the one case here that stops payments outright, and the
     * one the merchant will otherwise diagnose as a broken module.
     *
     * The count of offerable groups deliberately IGNORES per-group floors. This
     * panel has no cart, so a floor is not a fault it can report on, only a fact
     * the group list beside it shows.
     *
     * @param array $facts
     *
     * @return array
     */
    protected static function checkCoinGroups(array $facts)
    {
        // A read that failed must never render as "no groups are defined". The
        // two answers lead a merchant to opposite conclusions.
        if (!self::flag($facts, 'groups_readable')) {
            return self::entry(
                'coin_groups',
                self::FAIL,
                'Coin groups',
                'The module could not read its own coin groups for this shop, so it cannot say which crypto'
                    . ' options a buyer is offered. The database structure check on this page usually explains why.'
            );
        }

        $catchAll = self::flag($facts, 'catch_all');
        $total = self::positiveInt($facts, 'groups_total');
        $offerable = self::positiveInt($facts, 'groups_offerable');
        $broken = self::labels($facts, 'groups_broken');

        $ungrouped = $catchAll
            ? ' The ungrouped option is on, so buyers also see one option offering every coin your API key'
                . ' allows.'
            : ' The ungrouped option is off, so buyers see only the groups in the coin groups panel.';

        if ($offerable === 0 && !$catchAll) {
            return self::entry(
                'coin_groups',
                self::FAIL,
                'Coin groups',
                'No coin group can be offered and the ungrouped option is switched off, so this shop offers no'
                    . ' crypto payment method at all and the buyer is told nothing. Switch the ungrouped option'
                    . ' back on, or enable a group that carries a name and at least one coin.'
                    . self::brokenSentence($broken)
            );
        }

        if ($total === 0) {
            return self::entry(
                'coin_groups',
                self::PASS,
                'Coin groups',
                'No coin group is defined, so every buyer sees one crypto option offering every coin your API'
                    . ' key allows. Define groups when you want to split the coins into separate options.'
            );
        }

        if ($broken !== array()) {
            return self::entry(
                'coin_groups',
                self::WARN,
                'Coin groups',
                $offerable . ' of ' . $total . ' coin groups can be offered.' . $ungrouped
                    . self::brokenSentence($broken)
            );
        }

        if ($offerable === 0) {
            return self::entry(
                'coin_groups',
                self::WARN,
                'Coin groups',
                'Every coin group is switched off.' . $ungrouped
                    . ' Enable a group to give buyers a narrower choice.'
            );
        }

        return self::entry(
            'coin_groups',
            self::PASS,
            'Coin groups',
            $offerable . ' of ' . $total . ' coin groups can be offered.' . $ungrouped
                . ' A group carrying its own minimum is hidden from carts under it.'
        );
    }

    /**
     * @param array $labels
     *
     * @return string '' when nothing was refused
     */
    private static function brokenSentence(array $labels)
    {
        if ($labels === array()) {
            return '';
        }

        return ' These are switched on but cannot be shown: ' . self::echoValue(implode(', ', $labels))
            . '. A group needs a name and at least one coin written as CHAIN:COIN.';
    }

    /**
     * A list of merchant-supplied labels, read the way every other fact is.
     *
     * Anything that is not a list of text is dropped rather than rendered, so a
     * caller that could not gather this cannot put an object into a sentence.
     *
     * @param array  $facts
     * @param string $key
     *
     * @return string[]
     */
    private static function labels(array $facts, $key)
    {
        if (!isset($facts[$key]) || !is_array($facts[$key])) {
            return array();
        }

        $out = array();
        foreach ($facts[$key] as $label) {
            if (!is_string($label)) {
                continue;
            }
            $label = trim($label);
            if ($label !== '') {
                $out[] = $label;
            }
        }

        return $out;
    }

    /**
     * @param array $facts
     *
     * @return array
     */
    protected static function checkOrderStates(array $facts)
    {
        $resolved = isset($facts['order_states']) && is_array($facts['order_states'])
            ? $facts['order_states']
            : array();

        $missing = array();
        foreach (NoHoldPayStates::keys() as $key) {
            if (!isset($resolved[$key]) || (int) $resolved[$key] < 1) {
                $missing[] = $key;
            }
        }

        if ($missing !== array()) {
            return self::entry(
                'order_states',
                self::FAIL,
                'NoHoldPay order states',
                'These NoHoldPay order states could not be resolved (' . implode(', ', $missing) . '), so an order'
                    . ' cannot be created and the checkout refuses. Reinstalling the module recreates them without'
                    . ' touching existing orders.'
            );
        }

        return self::entry(
            'order_states',
            self::PASS,
            'NoHoldPay order states',
            'All four NoHoldPay order states resolve.'
        );
    }

    /**
     * @param array $facts
     *
     * @return array
     */
    protected static function checkAbandonmentStates(array $facts)
    {
        $configured = isset($facts['abandonment']) && is_array($facts['abandonment'])
            ? $facts['abandonment']
            : array();
        $allowed = isset($facts['allowed_abandonment']) && is_array($facts['allowed_abandonment'])
            ? $facts['allowed_abandonment']
            : array();

        if ($configured === array() || $allowed === array()) {
            return self::entry(
                'abandonment_states',
                self::FAIL,
                'Cancelled and failed statuses',
                'The statuses used for a cancelled or failed payment could not be read, so the module cannot'
                    . ' close an abandoned order. Save the settings on this page once to rebuild them.'
            );
        }

        $bad = array();
        foreach ($configured as $key => $id) {
            if (NoHoldPaySettings::normaliseStateId($id, $allowed, 0) < 1) {
                $bad[] = (string) $key;
            }
        }

        if ($bad !== array()) {
            return self::entry(
                'abandonment_states',
                self::FAIL,
                'Cancelled and failed statuses',
                'These are set to a status that does not return the reserved stock to your catalogue ('
                    . implode(', ', $bad) . '), so abandoned carts would hold inventory for good.'
                    . ' Pick one of the two offered statuses and save.'
            );
        }

        return self::entry(
            'abandonment_states',
            self::PASS,
            'Cancelled and failed statuses',
            'Both are set to a status that returns the reserved stock.'
        );
    }

    /**
     * @param array $facts
     *
     * @return array
     */
    protected static function checkSchema(array $facts)
    {
        $report = isset($facts['schema']) && is_array($facts['schema']) ? $facts['schema'] : array();

        if (!isset($report['checked']) || $report['checked'] !== true) {
            return self::entry(
                'schema',
                self::FAIL,
                'Database structure',
                'The module could not read the database structure, so it cannot prove the guard that stops one'
                    . ' payment being credited twice is in place. Until it can, a confirmed payment is answered'
                    . ' with a retry rather than recorded.'
            );
        }

        if (!empty($report['ok'])) {
            return self::entry(
                'schema',
                self::PASS,
                'Database structure',
                'Every NoHoldPay table and index is present and has the right shape.'
            );
        }

        $parts = array();
        foreach (array(
            'missing_tables' => 'missing tables',
            'missing_indexes' => 'missing indexes',
            'wrong_columns' => 'indexes on the wrong columns',
            'wrong_uniqueness' => 'indexes with the wrong uniqueness',
        ) as $field => $label) {
            if (isset($report[$field]) && is_array($report[$field]) && $report[$field] !== array()) {
                $parts[] = $label . ': ' . self::echoValue(implode(', ', $report[$field]));
            }
        }

        return self::entry(
            'schema',
            self::FAIL,
            'Database structure',
            'The database structure is not the one this module version expects, so a confirmed payment is'
                . ' answered with a retry rather than recorded. ' . implode('. ', $parts) . '.'
                . self::schemaRemedy($report)
        );
    }

    /**
     * What actually repairs the structure, which is not one answer.
     *
     * A MISSING TABLE is recreated by reinstalling, because install runs
     * CREATE TABLE IF NOT EXISTS and the table is not there to skip.
     *
     * A table that EXISTS with a key dropped is not, and telling the merchant
     * to reinstall in that case sends them round a loop that cannot end. IF NOT
     * EXISTS skips the whole statement once the table is present, so the create
     * never runs and the key is never added back - and for the credit table
     * that key is the duplicate-credit guard, so the module stays refusing
     * payments for as long as the merchant keeps reinstalling. The statement
     * that does repair it is named here instead, because whoever dropped the
     * key has the access to add it and nothing in the back office can.
     *
     * An index whose COLUMNS or UNIQUENESS differ is neither. Adding it needs a
     * drop first, and a unique index a database administrator widened may be
     * the only thing standing between rows that would now collide, so that one
     * goes to a human with no statement attached.
     *
     * @param array $report from Schema::isCurrent()
     *
     * @return string leading space included, or the empty string
     */
    private static function schemaRemedy(array $report)
    {
        $missingTables = isset($report['missing_tables']) && is_array($report['missing_tables'])
            ? $report['missing_tables']
            : array();

        if ($missingTables !== array()) {
            return ' Reinstalling NoHoldPay from the Module Manager recreates a missing table.'
                . ' Your orders and your payment history are kept.';
        }

        $statements = NoHoldPaySchema::repairStatements($report);
        if ($statements === array()) {
            return ' The tables themselves are present, so reinstalling does not change this:'
                . ' the create statement is skipped whole once a table exists. An index that is'
                . ' present but has the wrong shape has to be dropped before it can be added back,'
                . ' so ask whoever administers this database to look at it.';
        }

        $sql = array();
        foreach ($statements as $statement) {
            $sql[] = self::echoValue($statement);
        }

        return ' The tables themselves are present, so reinstalling does not repair this:'
            . ' the create statement is skipped whole once a table exists. Ask whoever administers'
            . ' this database to run: ' . implode(' ', $sql);
    }

    /**
     * @param array $facts
     *
     * @return array
     */
    protected static function checkDeliveryFailure(array $facts)
    {
        // The banner row is the ONLY place a signature failure can be recorded,
        // because the two failures that matter most - a wrong secret and a
        // clock that drifted - are decided before any payment has been
        // identified. A row that could not be read therefore has to report as a
        // failure. Reporting it green would hide exactly the class of fault
        // this check exists for.
        if (!self::flag($facts, 'state_readable')) {
            return self::entry(
                'delivery_failure',
                self::FAIL,
                'Recent webhook failures',
                'The module could not read its own failure record for this shop, so it cannot say whether any'
                    . ' webhook delivery was refused. The database structure check on this page usually explains why.'
            );
        }

        $failure = self::text($facts, 'last_failure');
        $when = self::text($facts, 'last_failure_at');

        if ($failure === '') {
            return self::entry(
                'delivery_failure',
                self::PASS,
                'Recent webhook failures',
                'No webhook delivery has been refused since the last time this was cleared.'
            );
        }

        $detail = 'The last webhook delivery this shop refused was ' . self::echoValue($failure);
        if ($when !== '') {
            $detail .= ', recorded at ' . self::echoValue($when);
        }
        $detail .= '. Until this clears, NoHoldPay cannot tell this shop that a payment confirmed.'
            . ' A wrong secret and a clock that drifted are the two usual causes.';

        return self::entry('delivery_failure', self::FAIL, 'Recent webhook failures', $detail);
    }

    /**
     * When did the background safety net last sweep this shop?
     *
     * The check a merchant needs BESIDE the failure banner, because the two
     * answer different halves of one question. The banner says a delivery was
     * refused; this says whether the thing that rescues a payment whose
     * deliveries all failed is still running at all.
     *
     * NEVER a warning on age, and that is deliberate rather than lenient. The
     * pass rides requests that were already happening, and one of those requests
     * is this very page - so the stamp shown here is always the PREVIOUS visit's,
     * and on a quiet shop whose merchant last looked a week ago an age threshold
     * would report a fault that does not exist. What is reported instead is the
     * timestamp itself, which is the fact, and a row that could not be read at
     * all, which is a real fault.
     *
     * The unreadable case FAILS for the same reason the banner's does: "we could
     * not check" and "we checked and it is fine" must never render as one row.
     *
     * @param array $facts
     *
     * @return array
     */
    protected static function checkMaintenancePass(array $facts)
    {
        if (!self::flag($facts, 'state_readable')) {
            return self::entry(
                'maintenance_pass',
                self::FAIL,
                'Background safety net',
                'The module could not read its own record for this shop, so it cannot say whether the'
                    . ' background sweep that rescues payments with no delivery has run. The database'
                    . ' structure check on this page usually explains why.'
            );
        }

        $when = self::text($facts, 'maintenance_ran_at');

        if ($when === '') {
            return self::entry(
                'maintenance_pass',
                self::PASS,
                'Background safety net',
                'The background sweep has not run on this shop yet. It runs after a payment notification is'
                    . ' credited and after this page finishes loading, at most once an hour, so reload this'
                    . ' page to see it recorded. Nothing is wrong while it reads this way on a new shop.'
            );
        }

        return self::entry(
            'maintenance_pass',
            self::PASS,
            'Background safety net',
            'The background sweep last ran at ' . self::echoValue($when) . '. It re-checks payments whose'
                . ' notifications never arrived, asks NoHoldPay what really happened to each one, and settles'
                . ' or closes them on that answer rather than on a timer.'
        );
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * @param string $id
     * @param string $status
     * @param string $title
     * @param string $detail
     *
     * @return array
     */
    private static function entry($id, $status, $title, $detail)
    {
        return array(
            'id' => (string) $id,
            'status' => (string) $status,
            'title' => (string) $title,
            'detail' => (string) $detail,
        );
    }

    /**
     * @param array  $facts
     * @param string $key
     *
     * @return bool false for anything that is not exactly true, so a fact the
     *              caller could not gather never reads as a pass
     */
    private static function flag(array $facts, $key)
    {
        return isset($facts[$key]) && $facts[$key] === true;
    }

    /**
     * @param array  $facts
     * @param string $key
     *
     * @return string
     */
    private static function text(array $facts, $key)
    {
        if (!isset($facts[$key])) {
            return '';
        }
        if (is_int($facts[$key])) {
            return (string) $facts[$key];
        }

        return is_string($facts[$key]) ? trim($facts[$key]) : '';
    }

    /**
     * @param array  $facts
     * @param string $key
     *
     * @return int
     */
    private static function positiveInt(array $facts, $key)
    {
        if (!isset($facts[$key]) || !is_int($facts[$key])) {
            return 0;
        }

        return $facts[$key] < 0 ? 0 : $facts[$key];
    }

    /**
     * Make a value safe to put inside a sentence.
     *
     * Every byte outside printable ASCII becomes a question mark and the result
     * is capped. The panel escapes at its own sink as well, so this is not the
     * markup defence - it is what stops a database value carrying a newline
     * from breaking one detail line into two, and what keeps a long index list
     * from burying the sentence that explains it.
     *
     * @param mixed $value
     *
     * @return string
     */
    private static function echoValue($value)
    {
        if (!is_string($value) && !is_int($value)) {
            return '';
        }

        $clean = preg_replace('/[^\x20-\x7E]/', '?', (string) $value);
        if (!is_string($clean)) {
            return '';
        }
        if (strlen($clean) > self::MAX_ECHO) {
            $clean = substr($clean, 0, self::MAX_ECHO - 3) . '...';
        }

        return $clean;
    }
}
