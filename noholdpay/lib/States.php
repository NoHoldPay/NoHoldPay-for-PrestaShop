<?php
/**
 * The four module-owned PrestaShop order states, and the state ids this module
 * is allowed to move an order into.
 *
 * Three properties here are load-bearing rather than cosmetic.
 *
 * FIRST, the awaiting state is NON-LOGABLE and must stay that way. The order is
 * created in the browser with amount_paid = 0, before a single satoshi has
 * moved, and PaymentModule::validateOrder guards order creation with
 *
 *     if ($order_status->logable && number_format($cart_total_paid, $p) !== number_format($amount_paid, $p))
 *
 * against a FRESHLY RECOMPUTED cart total. Make the awaiting state logable and
 * that guard fires on every single crypto order, every one of them lands in
 * PS_OS_ERROR, no stock is decremented and no confirmation mail is sent, while
 * the buyer is looking at a live payment address. We do not need the core guard:
 * the settle path re-reads the payment from the API and compares decimal strings
 * against a frozen snapshot, which the core guard cannot do. Nobody may "restore"
 * the core guard by flipping this flag.
 *
 * SECOND, no state here carries paid = 1. Entering a paid state makes
 * OrderHistory loop the order's invoices and, for each one with an outstanding
 * balance, FABRICATE an OrderPayment row for the difference and mark the invoice
 * settled - money nobody received, recorded against a payment method we did not
 * name, with no delete path anywhere in core to undo it. An underpaid order
 * promoted into a paid state is the live shape of that bug.
 *
 * THIRD, the CONFIRMED state is deliberately NOT one of ours. It is core's
 * PS_OS_PAYMENT, hardcoded, because OrderHistory fires actionPaymentConfirmation
 * for exactly two state ids (PS_OS_PAYMENT and PS_OS_WS_PAYMENT). A custom
 * "crypto payment confirmed" state looks right in the back office and silently
 * fails to notify every accounting, loyalty, invoicing and ERP module installed
 * on the shop. That is invisible in testing and surfaces months later as an
 * accounting hole no code change can backfill.
 *
 * There is no method here that deletes an order state, and the absence is the
 * safety property. Historical orders reference these ids forever, so uninstall
 * leaves them alone and a reinstall reuses them. That is why creation is guarded
 * rather than unconditional: install, uninstall and reinstall must end with four
 * states, never eight.
 *
 * Every PrestaShop touch sits behind a protected method so the guarded-creation
 * logic can be exercised without a database.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayStates
{
    /** Funds requested, nothing seen on chain yet. The state every order is created into. */
    const AWAITING = 'NOHOLDPAY_OS_AWAITING';

    /** Seen on chain, waiting for the chain's confirmation depth. */
    const CONFIRMING = 'NOHOLDPAY_OS_CONFIRMING';

    /** Confirmed for less than we quoted. Records nothing, holds for a human. */
    const UNDERPAID = 'NOHOLDPAY_OS_UNDERPAID';

    /** A settled payment was reversed by a chain reorganisation. */
    const REORGED = 'NOHOLDPAY_OS_REORGED';

    /**
     * The paid state. Core's, not ours, and not configurable.
     *
     * @see the class docblock for why a custom confirmed state is a defect
     */
    const CONFIRMED_STATE_KEY = 'PS_OS_PAYMENT';

    /**
     * The only two states an abandoned crypto order may be moved into.
     *
     * OrderHistory computes its error-or-cancelled pair as exactly
     * [PS_OS_ERROR, PS_OS_CANCELED], and the only branch that RESTORES STOCK when
     * leaving a non-logable state requires the incoming state id to be in that
     * pair. Every other choice - including core's own PS_OS_REFUND, and every
     * logable state - strands the inventory permanently and silently, with no
     * error anywhere, discovered weeks later as stock that never came back.
     *
     * The reconciler and the configuration page's cancelled and failed pickers
     * both read this one definition so they cannot drift apart. A free-form
     * picker next to a hardcoded reconciler is the same defect wearing a
     * merchant-friendly mask.
     */
    const CANCELLED_STATE_KEY = 'PS_OS_CANCELED';
    const FAILED_STATE_KEY = 'PS_OS_ERROR';

    /**
     * order_state_lang.name is VARCHAR(64) and a default MySQL install runs with
     * sql_mode '', so an over-length name is TRUNCATED SILENTLY rather than
     * refused. Length is therefore checked here, before the insert, and a name
     * that does not fit falls back to English rather than reaching the database
     * to be cut in half mid-word on a buyer-visible label.
     */
    const MAX_NAME = 64;

    /** Language a shop always has, and the fallback for every language we have no name for. */
    const FALLBACK_ISO = 'en';

    /**
     * Every module mail template basename is prefixed.
     *
     * Core resolves an order-state mail template by BASENAME across every
     * module's mails directory, first match wins in filesystem-iteration order,
     * so an unprefixed "awaiting_payment" template can be served from a
     * completely different module.
     */
    const TEMPLATE_PREFIX = 'noholdpay_';

    /** @var string value written into order_state.module_name */
    private $moduleName;

    /** @var string absolute path of the module directory, trailing slash */
    private $moduleDir;

    /** @var string absolute path of the shop image directory, trailing slash */
    private $imgDir;

    /**
     * @param string      $moduleName
     * @param string|null $moduleDir  defaults to the module folder under _PS_MODULE_DIR_
     * @param string|null $imgDir     defaults to _PS_IMG_DIR_
     */
    public function __construct($moduleName = 'noholdpay', $moduleDir = null, $imgDir = null)
    {
        $this->moduleName = (string) $moduleName;

        if ($moduleDir === null && defined('_PS_MODULE_DIR_')) {
            $moduleDir = _PS_MODULE_DIR_ . $this->moduleName;
        }
        if ($imgDir === null && defined('_PS_IMG_DIR_')) {
            $imgDir = _PS_IMG_DIR_;
        }

        $this->moduleDir = self::withTrailingSlash($moduleDir);
        $this->imgDir = self::withTrailingSlash($imgDir);
    }

    // -----------------------------------------------------------------------
    // The state table. Pure, and readable without a shop.
    // -----------------------------------------------------------------------

    /**
     * Our four state keys, in creation order.
     *
     * The key IS the Configuration key. One string, so a rename cannot leave a
     * stored id pointing at a name nothing looks up any more.
     *
     * @return string[]
     */
    public static function keys()
    {
        return array(self::AWAITING, self::CONFIRMING, self::UNDERPAID, self::REORGED);
    }

    /**
     * @param mixed $stateKey
     *
     * @return bool
     */
    public static function isOurStateKey($stateKey)
    {
        return is_string($stateKey) && in_array($stateKey, self::keys(), true);
    }

    /**
     * The Configuration key holding this state's id.
     *
     * @param mixed $stateKey
     *
     * @return string '' for anything that is not one of ours, so a typo cannot
     *                write or read an unrelated Configuration row
     */
    public static function configKey($stateKey)
    {
        return self::isOurStateKey($stateKey) ? $stateKey : '';
    }

    /**
     * The flag matrix, one row per state.
     *
     * logable is false on all four. Only the awaiting row is fund-critical (see
     * the class docblock), but none of these four states represents an order
     * that is valid and paid, and logable is what core reads to decide exactly
     * that: it sets orders.valid, it gates the virtual-download release on the
     * non-logable to logable edge, and it counts the order in the sales figures.
     *
     * paid and invoice are false on all four and always will be. paid fabricates
     * an OrderPayment; invoice makes core issue an invoice number out of the
     * merchant's legal invoice sequence, which core then never clears.
     *
     * send_email is false on all four. PaymentModule::validateOrder sends the
     * order_conf mail itself for any state that is not PS_OS_ERROR or
     * PS_OS_CANCELED, immediately after it calls addWithemail() on the state it
     * just set - so a state mail on the awaiting state means every buyer is
     * mailed twice about the same order in the same request. The merchant-facing
     * signals for the other three are the private order message, the log entry
     * and the merchant alert, none of which belong in the buyer's inbox: a
     * customer does not need an automated mail telling them a blockchain
     * reorganised.
     *
     * TWO OF THE FOUR NAME A TEMPLATE ANYWAY, and that is not a contradiction.
     * send_email is a checkbox on the back office Statuses screen, so the
     * merchant can turn it on for any of these states at any time without
     * touching a line of this module. Core then resolves the state's template
     * across the order language, the shop default and English, and when nothing
     * resolves it sends a 500 header and dies - on the awaiting state that is a
     * 500 in the buyer's browser on a request that has ALREADY created their
     * order, and on the other three it is a notification the platform retries
     * against work the shop has already done. A state that names a template we
     * ship cannot reach that branch, and the merchant who ticks the box gets a
     * mail that is true.
     *
     * The other two name none, because there is no true copy to ship for them.
     * The awaiting text says the shop has not seen the payment yet, which is
     * exactly what has stopped being true by the time the confirming state is
     * set, so reusing it there would mail a paying buyer to say nothing has
     * arrived. An underpaid mail is only useful if it states the shortfall, and
     * that figure is a crypto amount whose display companion is not among the
     * variables core hands a state mail, so the shippable wordings are either
     * vague or a smallest-unit number that reads as a fortune.
     *
     * unremovable is true on all four. A merchant deleting one of these from the
     * back office would leave the stored Configuration id pointing at a state
     * that no longer resolves, and the payment path would then have nowhere to
     * move an order to.
     *
     * @param mixed $stateKey
     *
     * @return array|null null for an unknown key
     */
    public static function definition($stateKey)
    {
        $all = self::definitions();

        return isset($all[$stateKey]) ? $all[$stateKey] : null;
    }

    /**
     * @return array keyed by state key
     */
    public static function definitions()
    {
        $base = array(
            'logable' => false,
            'paid' => false,
            'invoice' => false,
            'delivery' => false,
            'shipped' => false,
            'hidden' => false,
            'unremovable' => true,
            'send_email' => false,
            'template' => '',
            'pdf_invoice' => false,
            'pdf_delivery' => false,
        );

        return array(
            self::AWAITING => array_merge($base, array(
                'color' => '#FF8C00',
                'icon' => 'nhp_awaiting.gif',
                'template' => self::TEMPLATE_PREFIX . 'awaiting',
            )),
            self::CONFIRMING => array_merge($base, array(
                'color' => '#4169E1',
                'icon' => 'nhp_confirming.gif',
            )),
            self::UNDERPAID => array_merge($base, array(
                'color' => '#B8860B',
                'icon' => 'nhp_underpaid.gif',
            )),
            self::REORGED => array_merge($base, array(
                'color' => '#DC3545',
                'icon' => 'nhp_reorged.gif',
                'template' => self::TEMPLATE_PREFIX . 'reversed',
            )),
        );
    }

    /**
     * Refuse a definition that would let core move money on its own.
     *
     * Checked immediately before the insert rather than trusted from the table
     * above, so a future edit to definitions() cannot ship a paid or logable
     * state by looking reasonable in review. Fails closed: an unreadable or
     * incomplete definition is refused, not defaulted.
     *
     * @param mixed $definition
     *
     * @return bool
     */
    public static function isSafeDefinition($definition)
    {
        if (!is_array($definition)) {
            return false;
        }

        $required = array(
            'logable', 'paid', 'invoice', 'delivery', 'shipped', 'hidden',
            'unremovable', 'send_email', 'template', 'color', 'icon',
        );
        foreach ($required as $field) {
            if (!array_key_exists($field, $definition)) {
                return false;
            }
        }

        // The three that move money or release goods on their own.
        if ($definition['paid'] || $definition['invoice'] || $definition['logable']) {
            return false;
        }

        // isColor accepts a bare word too, but a named colour renders differently
        // per browser and this value is also read back by our own admin panel.
        if (!is_string($definition['color'])
            // The hash is a character class purely so the literal two-byte
            // sequence that opens a PHP attribute never appears in a file that
            // has to parse on 7.2.
            || !preg_match('/\A[#][0-9A-Fa-f]{6}\z/', $definition['color'])
        ) {
            return false;
        }

        $template = is_string($definition['template']) ? $definition['template'] : '';

        // A state that mails the buyer must name a template. A state that does
        // not mail may still name one, because the merchant can turn mailing on
        // from the back office and a state with no template of its own is what
        // makes core die mid-request once they do.
        if ($template === '') {
            return !$definition['send_email'];
        }

        // Whether it mails or not, the template must be one of OURS by prefix.
        // Core resolves a state mail by basename across every module's mails
        // directory and takes the first match in filesystem-iteration order, so
        // an unprefixed name here is a request for whatever another module
        // happens to ship under it. It must also satisfy the charset core
        // validates the column against.
        if (strpos($template, self::TEMPLATE_PREFIX) !== 0) {
            return false;
        }

        return (bool) preg_match('/\A[A-Za-z0-9_\-]{1,64}\z/', $template);
    }

    // -----------------------------------------------------------------------
    // Buyer-visible names.
    // -----------------------------------------------------------------------

    /**
     * The translated state names, by state key and then by language iso code.
     *
     * A state name is BUYER-VISIBLE. Core exposes it to the front-office order
     * history and order detail pages, and the rows are written once, at install,
     * for the languages the shop has then. Writing the English string into every
     * language row is not deferring translation, it is shipping a French shop
     * whose customers read "Awaiting crypto payment" in the middle of a French
     * page, with no way to correct it short of an upgrade script.
     *
     * The languages listed are the ones whose four names can be written without
     * leaving ASCII. A language that needs diacritics is better served by the
     * English fallback plus the editable name field than by a misspelling shipped
     * to every shop in that language.
     *
     * @return array
     */
    public static function nameMap()
    {
        return array(
            self::AWAITING => array(
                'en' => 'Awaiting crypto payment',
                'fr' => 'Paiement crypto en attente',
                'es' => 'Pago con cripto pendiente',
                'de' => 'Warten auf Krypto-Zahlung',
                'it' => 'In attesa di pagamento cripto',
                'nl' => 'Wacht op cryptobetaling',
                'pt' => 'Aguardando pagamento cripto',
            ),
            self::CONFIRMING => array(
                'en' => 'Crypto payment confirming',
                'fr' => 'Paiement crypto en cours de confirmation',
                'es' => 'Confirmando pago con cripto',
                'de' => 'Krypto-Zahlung wird bestaetigt',
                'it' => 'Conferma pagamento cripto in corso',
                'nl' => 'Cryptobetaling wordt bevestigd',
                'pt' => 'Confirmando pagamento cripto',
            ),
            self::UNDERPAID => array(
                'en' => 'Crypto payment underpaid',
                'fr' => 'Paiement crypto insuffisant',
                'es' => 'Pago con cripto insuficiente',
                'de' => 'Krypto-Zahlung zu niedrig',
                'it' => 'Pagamento cripto insufficiente',
                'nl' => 'Cryptobetaling te laag',
                'pt' => 'Pagamento cripto insuficiente',
            ),
            self::REORGED => array(
                'en' => 'Crypto payment reversed on chain',
                'fr' => 'Paiement crypto invalide sur la blockchain',
                'es' => 'Pago con cripto revertido en la cadena',
                'de' => 'Krypto-Zahlung auf der Blockchain ungueltig',
                'it' => 'Pagamento cripto annullato sulla blockchain',
                'nl' => 'Cryptobetaling teruggedraaid op de blockchain',
                'pt' => 'Pagamento cripto revertido na blockchain',
            ),
        );
    }

    /**
     * Every name we have ever shipped for one state, across all languages.
     *
     * This is the repair lookup. PrestaShop gives an order state no key of its
     * own beyond module_name, which all four of ours share, so re-finding a state
     * whose Configuration row was lost means matching the name in whatever
     * language the shop installed it under.
     *
     * @param mixed $stateKey
     *
     * @return string[] deduplicated, English first, empty for an unknown key
     */
    public static function knownNames($stateKey)
    {
        $map = self::nameMap();
        if (!isset($map[$stateKey])) {
            return array();
        }

        $names = array();
        $english = $map[$stateKey][self::FALLBACK_ISO];
        $names[$english] = true;
        foreach ($map[$stateKey] as $name) {
            $names[$name] = true;
        }

        return array_keys($names);
    }

    /**
     * The name to write for one state in one language.
     *
     * @param mixed $stateKey
     * @param mixed $iso      language iso code, any case
     *
     * @return string '' only for an unknown state key
     */
    public static function nameFor($stateKey, $iso)
    {
        $map = self::nameMap();
        if (!isset($map[$stateKey])) {
            return '';
        }

        $english = $map[$stateKey][self::FALLBACK_ISO];
        $iso = is_string($iso) ? strtolower(substr(trim($iso), 0, 2)) : '';

        if ($iso === '' || !isset($map[$stateKey][$iso])) {
            return $english;
        }

        $candidate = $map[$stateKey][$iso];

        // Fall back rather than truncate. A name cut at 64 bytes reads as a
        // typo to the buyer, and MySQL would do the cutting silently.
        return self::isSafeName($candidate) ? $candidate : $english;
    }

    /**
     * Is this a name we may hand to core?
     *
     * Core validates the column with a pattern that rejects the angle and brace
     * characters, and the column is 64 bytes wide on a server that truncates
     * rather than refuses. Both are checked here, on bytes, not characters.
     *
     * @param mixed $name
     *
     * @return bool
     */
    public static function isSafeName($name)
    {
        if (!is_string($name)) {
            return false;
        }

        $length = strlen($name);
        if ($length < 1 || $length > self::MAX_NAME) {
            return false;
        }
        if (trim($name) === '') {
            return false;
        }

        return (bool) preg_match('/\A[^<>{}]+\z/', $name);
    }

    /**
     * Is this a mail template name we may write into a state row?
     *
     * The empty string passes, because the column is NOT NULL and a state that
     * mails nobody stores exactly that. Anything else has to be one of OURS by
     * prefix: core resolves a state mail by basename across every module's mail
     * directory and takes the first match, so writing a bare name here is a
     * request for whatever another module happens to ship under it.
     *
     * Checked on BYTES. The column is 64 wide and a default MySQL install runs
     * with an empty sql_mode, so an over-length value is truncated in silence
     * and the state then names a template that resolves nowhere.
     *
     * @param mixed $template
     *
     * @return bool
     */
    public static function isSafeTemplate($template)
    {
        if (!is_string($template)) {
            return false;
        }
        if ($template === '') {
            return true;
        }
        if (strlen($template) > self::MAX_NAME || strpos($template, self::TEMPLATE_PREFIX) !== 0) {
            return false;
        }

        return (bool) preg_match('/\A[A-Za-z0-9_\-]{1,64}\z/', $template);
    }

    /**
     * The icon this state ships.
     *
     * @param mixed $stateKey
     *
     * @return string '' for an unknown key
     */
    public static function iconBasename($stateKey)
    {
        $definition = self::definition($stateKey);

        return $definition === null ? '' : $definition['icon'];
    }

    // -----------------------------------------------------------------------
    // The abandonment allowlist.
    // -----------------------------------------------------------------------

    /**
     * The Configuration keys of the only two states an abandoned order may be
     * moved into. See the constants for why the pair is closed.
     *
     * @return string[]
     */
    public static function abandonmentStateKeys()
    {
        return array(self::CANCELLED_STATE_KEY, self::FAILED_STATE_KEY);
    }

    /**
     * @param mixed $stateKey
     *
     * @return bool
     */
    public static function isAbandonmentStateKey($stateKey)
    {
        return is_string($stateKey) && in_array($stateKey, self::abandonmentStateKeys(), true);
    }

    /**
     * Resolve the abandonment pair to state ids.
     *
     * @return int[] keyed by Configuration key, unresolvable entries dropped
     */
    public function abandonmentStateIds()
    {
        $ids = array();
        foreach (self::abandonmentStateKeys() as $key) {
            $id = (int) $this->readConfig($key);
            if ($id > 0) {
                $ids[$key] = $id;
            }
        }

        return $ids;
    }

    /**
     * May the module move an abandoned order into this state id?
     *
     * Positive membership, never "not one of the bad ones". An id that fails to
     * resolve answers false, so a broken Configuration row refuses the cancel
     * instead of admitting an arbitrary state that would strand the stock.
     *
     * @param mixed $id
     *
     * @return bool
     */
    public function isAbandonmentStateId($id)
    {
        $id = (int) $id;
        if ($id < 1) {
            return false;
        }

        return in_array($id, array_values($this->abandonmentStateIds()), true);
    }

    /**
     * The paid state id. Core's PS_OS_PAYMENT, never one of ours.
     *
     * @return int 0 when it cannot be resolved, which the caller must treat as a
     *             refusal rather than settling into a guessed id
     */
    public function confirmedStateId()
    {
        return (int) $this->readConfig(self::CONFIRMED_STATE_KEY);
    }

    // -----------------------------------------------------------------------
    // Guarded creation.
    // -----------------------------------------------------------------------

    /**
     * Create whatever is missing, reuse whatever is not. Safe to run repeatedly.
     *
     * @return array state key to id, 0 for any state that could not be resolved
     */
    public function install()
    {
        $ids = array();
        foreach (self::keys() as $stateKey) {
            $ids[$stateKey] = $this->ensure($stateKey);
        }

        return $ids;
    }

    /**
     * Resolve one state, creating it only when neither lookup finds it.
     *
     * Three steps, in this order, and the order is the whole point:
     *
     *   1. the stored Configuration id, when it still names a live state
     *   2. a name lookup scoped to our module_name, which repairs a lost or
     *      cleared Configuration row after an uninstall and reinstall
     *   3. creation
     *
     * Without step 2, a reinstall creates a second set of four and the shop ends
     * up with eight states carrying the same names, half of them referenced by
     * historical orders and half by the live payment path.
     *
     * @param mixed $stateKey
     *
     * @return int 0 when the state could not be resolved or created
     */
    public function ensure($stateKey)
    {
        if (!self::isOurStateKey($stateKey)) {
            return 0;
        }

        $configured = (int) $this->readConfig($stateKey);
        if ($configured > 0 && $this->stateExists($configured)) {
            $this->copyIcon($stateKey, $configured);

            return $configured;
        }

        $found = (int) $this->findStateIdByNames(self::knownNames($stateKey));
        if ($found > 0) {
            $this->writeConfig($stateKey, $found);
            $this->copyIcon($stateKey, $found);

            return $found;
        }

        $created = (int) $this->createState($stateKey);
        if ($created < 1) {
            return 0;
        }

        $this->writeConfig($stateKey, $created);
        $this->copyIcon($stateKey, $created);

        return $created;
    }

    /**
     * Read one of our state ids at runtime.
     *
     * Deliberately never creates. Creating an order state from a webhook or a
     * checkout would be a schema write on a request that must only move one
     * order, and a state created mid-flight would carry whatever languages the
     * shop had at that instant. An unresolvable state is a refusal.
     *
     * @param mixed $stateKey
     *
     * @return int 0 when unresolved
     */
    public function resolve($stateKey)
    {
        if (!self::isOurStateKey($stateKey)) {
            return 0;
        }

        $id = (int) $this->readConfig($stateKey);

        return $id > 0 ? $id : 0;
    }

    /**
     * @return int[] state key to id, unresolvable entries reported as 0
     */
    public function resolveAll()
    {
        $ids = array();
        foreach (self::keys() as $stateKey) {
            $ids[$stateKey] = $this->resolve($stateKey);
        }

        return $ids;
    }

    /**
     * Is this state id one of ours?
     *
     * @param mixed $id
     *
     * @return bool
     */
    public function isOurStateId($id)
    {
        $id = (int) $id;
        if ($id < 1) {
            return false;
        }

        return in_array($id, array_values($this->resolveAll()), true);
    }

    // -----------------------------------------------------------------------
    // Repairing what an older install wrote.
    // -----------------------------------------------------------------------

    /**
     * Bring the buyer-visible rows of all four states up to what ships today.
     *
     * WHY THIS EXISTS. A state's name and its mail template are written ONCE,
     * when the state is created, for the languages the shop had at that moment.
     * Every shop that installed an earlier build therefore carries whatever
     * that build knew, forever, and there is no code path in a running module
     * that ever revisits it. Two shops are affected and neither can fix itself:
     * one that installed while the module only knew the English name, and one
     * that has since added a language, whose buyers see a blank status on their
     * own order history because no row was ever written for it.
     *
     * A MERCHANT'S OWN WORDING IS NEVER OVERWRITTEN. The name is only rewritten
     * when what is stored is a name THIS MODULE shipped, in any language, or
     * when it is blank. Anything else is somebody's deliberate edit in the back
     * office, and a module that quietly reverts it on every upgrade is worse
     * than one that never translated anything.
     *
     * The template is only ever FILLED IN, never changed. An empty one is the
     * shape that kills the request the day a merchant ticks the mail checkbox,
     * so it is worth repairing, and a non-empty one is a choice - the Statuses
     * screen offers the shop's own mail templates in that field.
     *
     * Idempotent by construction: a second run finds every row already correct
     * and writes nothing. Nothing here can fail the caller. A language that
     * cannot be written is counted and skipped, because a partly translated
     * status is a cosmetic defect and a refused upgrade is a shop stuck on an
     * old build.
     *
     * @return array report per state key, for the caller's log
     */
    public function backfillNames()
    {
        $report = array();
        foreach (self::keys() as $stateKey) {
            $report[$stateKey] = $this->backfillOne($stateKey);
        }

        return $report;
    }

    /**
     * @param string $stateKey
     *
     * @return array
     */
    private function backfillOne($stateKey)
    {
        $result = array('id' => 0, 'inserted' => 0, 'updated' => 0, 'kept' => 0, 'skipped' => 0);

        // ensure() rather than resolve(), so a shop whose Configuration row was
        // lost is repaired by the same pass instead of being reported as having
        // nothing to translate. It reuses before it repairs and repairs before
        // it creates, so this cannot mint a second set of four.
        $id = (int) $this->ensure($stateKey);
        if ($id < 1) {
            return $result;
        }
        $result['id'] = $id;

        $definition = self::definition($stateKey);
        $template = '';
        if (self::isSafeDefinition($definition)) {
            $template = (string) $definition['template'];
        }

        $known = self::knownNames($stateKey);
        $existing = $this->stateLangRows($id);

        foreach ($this->installedLanguages() as $language) {
            if (!is_array($language) || !isset($language['id_lang'])) {
                ++$result['skipped'];
                continue;
            }
            $idLang = (int) $language['id_lang'];
            if ($idLang < 1) {
                ++$result['skipped'];
                continue;
            }

            $name = self::nameFor($stateKey, isset($language['iso_code']) ? $language['iso_code'] : '');
            if (!self::isSafeName($name)) {
                // Only reachable for an unknown state key, which cannot happen
                // from keys(). Counted rather than assumed away.
                ++$result['skipped'];
                continue;
            }

            if (!isset($existing[$idLang])) {
                if ($this->insertStateLang($id, $idLang, $name, $template)) {
                    ++$result['inserted'];
                } else {
                    ++$result['skipped'];
                }
                continue;
            }

            $current = $existing[$idLang];
            $currentName = isset($current['name']) && is_string($current['name']) ? $current['name'] : '';
            $currentTemplate = isset($current['template']) && is_string($current['template'])
                ? $current['template']
                : '';

            $writeName = null;
            if ($currentName !== $name && ($currentName === '' || in_array($currentName, $known, true))) {
                $writeName = $name;
            }

            $writeTemplate = null;
            if ($template !== '' && $currentTemplate === '') {
                $writeTemplate = $template;
            }

            if ($writeName === null && $writeTemplate === null) {
                ++$result['kept'];
                continue;
            }

            if ($this->updateStateLang($id, $idLang, $writeName, $writeTemplate)) {
                ++$result['updated'];
            } else {
                ++$result['skipped'];
            }
        }

        return $result;
    }

    /**
     * The names to write, one per installed language.
     *
     * @param string $stateKey
     *
     * @return array id_lang to name, empty when the shop reports no languages
     */
    protected function localisedNames($stateKey)
    {
        $names = array();
        foreach ($this->installedLanguages() as $language) {
            if (!is_array($language) || !isset($language['id_lang'])) {
                continue;
            }
            $idLang = (int) $language['id_lang'];
            if ($idLang < 1) {
                continue;
            }
            $iso = isset($language['iso_code']) ? $language['iso_code'] : '';
            $names[$idLang] = self::nameFor($stateKey, $iso);
        }

        return $names;
    }

    // -----------------------------------------------------------------------
    // Everything below touches PrestaShop. Overridable so the logic above is
    // testable with nothing but PHP.
    // -----------------------------------------------------------------------

    /**
     * @param string $key
     *
     * @return int
     */
    protected function readConfig($key)
    {
        // Global, not shop-scoped. An order state is a single row shared by every
        // shop in a multistore installation, so storing a per-shop id would let
        // one shop's payment path move another shop's order into a state that
        // does not exist for it.
        return (int) Configuration::getGlobalValue($key);
    }

    /**
     * @param string $key
     * @param int    $id
     *
     * @return void
     */
    protected function writeConfig($key, $id)
    {
        // The only structured data this module keeps in Configuration is a
        // decimal integer. Configuration's own sanitizer severs a stored value at
        // the first angle bracket, silently, and the corruption only surfaces on
        // the NEXT request because the write seeds the read cache with the
        // pristine input. The digit alphabet is a fixed point under it, which is
        // exactly why a state id may live here and the coin groups may not.
        Configuration::updateGlobalValue($key, (int) $id);
    }

    /**
     * Does this id still name a live, undeleted order state?
     *
     * PrestaShop soft-deletes states, and a soft-deleted one still satisfies a
     * naive existence check while being invisible in the back office. Treating
     * it as missing is what lets the repair path create a replacement.
     *
     * @param int $id
     *
     * @return bool
     */
    protected function stateExists($id)
    {
        $id = (int) $id;
        if ($id < 1) {
            return false;
        }

        $sql = 'SELECT `id_order_state` FROM `' . _DB_PREFIX_ . 'order_state`'
            . ' WHERE `id_order_state` = ' . $id . ' AND `deleted` = 0';

        return (int) Db::getInstance()->getValue($sql, false) === $id;
    }

    /**
     * Find an existing state of ours by any of its known names.
     *
     * Scoped to our own module_name so a shop that happens to have a state named
     * the same thing, shipped by a different crypto module, is never adopted.
     * The lowest id wins, which is the one the first install created.
     *
     * @param string[] $names
     *
     * @return int 0 when nothing matches
     */
    protected function findStateIdByNames(array $names)
    {
        $escaped = array();
        foreach ($names as $name) {
            if (self::isSafeName($name)) {
                $escaped[] = "'" . pSQL($name, true) . "'";
            }
        }
        if (!$escaped) {
            return 0;
        }

        $sql = 'SELECT MIN(os.`id_order_state`)'
            . ' FROM `' . _DB_PREFIX_ . 'order_state` os'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'order_state_lang` osl'
            . ' ON osl.`id_order_state` = os.`id_order_state`'
            . " WHERE os.`deleted` = 0 AND os.`module_name` = '" . pSQL($this->moduleName, true) . "'"
            . ' AND osl.`name` IN (' . implode(',', $escaped) . ')';

        return (int) Db::getInstance()->getValue($sql, false);
    }

    /**
     * The buyer-visible rows one state already carries.
     *
     * @param int $id
     *
     * @return array id_lang to array carrying name and template
     */
    protected function stateLangRows($id)
    {
        $id = (int) $id;
        if ($id < 1) {
            return array();
        }

        $sql = 'SELECT `id_lang`, `name`, `template` FROM `' . _DB_PREFIX_ . 'order_state_lang`'
            . ' WHERE `id_order_state` = ' . $id;

        $rows = array();
        try {
            $rows = Db::getInstance()->executeS($sql, true, false);
        } catch (\Throwable $e) {
            // A shop whose language table cannot be read is a shop this pass
            // leaves exactly as it found it. Answering with an empty set would
            // make every language look absent and turn a repair into a set of
            // inserts that then collide with the rows that are already there.
            return array();
        }

        if (!is_array($rows)) {
            return array();
        }

        $out = array();
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id_lang'])) {
                continue;
            }
            $idLang = (int) $row['id_lang'];
            if ($idLang < 1) {
                continue;
            }
            $out[$idLang] = array(
                'name' => isset($row['name']) ? (string) $row['name'] : '',
                'template' => isset($row['template']) ? (string) $row['template'] : '',
            );
        }

        return $out;
    }

    /**
     * Write the row for a language that has none.
     *
     * @param int    $id
     * @param int    $idLang
     * @param string $name
     * @param string $template
     *
     * @return bool
     */
    protected function insertStateLang($id, $idLang, $name, $template)
    {
        $id = (int) $id;
        $idLang = (int) $idLang;
        if ($id < 1 || $idLang < 1 || !self::isSafeName($name) || !self::isSafeTemplate($template)) {
            return false;
        }

        $sql = 'INSERT INTO `' . _DB_PREFIX_ . 'order_state_lang`'
            . ' (`id_order_state`, `id_lang`, `name`, `template`) VALUES ('
            . $id . ', ' . $idLang . ", '" . pSQL($name, true) . "', '" . pSQL($template, true) . "')";

        try {
            return (bool) Db::getInstance()->execute($sql, true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Rewrite the columns of an existing row that this pass decided to touch.
     *
     * A null column is left alone rather than written as an empty string, which
     * is what keeps "fill in the missing template" from also blanking a name
     * the merchant wrote.
     *
     * @param int         $id
     * @param int         $idLang
     * @param string|null $name
     * @param string|null $template
     *
     * @return bool
     */
    protected function updateStateLang($id, $idLang, $name, $template)
    {
        $id = (int) $id;
        $idLang = (int) $idLang;
        if ($id < 1 || $idLang < 1) {
            return false;
        }

        $set = array();
        if ($name !== null) {
            if (!self::isSafeName($name)) {
                return false;
            }
            $set[] = "`name` = '" . pSQL($name, true) . "'";
        }
        if ($template !== null) {
            if (!self::isSafeTemplate($template) || $template === '') {
                return false;
            }
            $set[] = "`template` = '" . pSQL($template, true) . "'";
        }
        if (!$set) {
            return false;
        }

        $sql = 'UPDATE `' . _DB_PREFIX_ . 'order_state_lang` SET ' . implode(', ', $set)
            . ' WHERE `id_order_state` = ' . $id . ' AND `id_lang` = ' . $idLang;

        try {
            return (bool) Db::getInstance()->execute($sql, true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @return array rows carrying id_lang and iso_code
     */
    protected function installedLanguages()
    {
        // Inactive languages included on purpose. A shop can activate one at any
        // time, and a language row we never wrote leaves the buyer looking at an
        // empty state name with no way to repair it short of an upgrade script.
        $languages = Language::getLanguages(false, false, false);

        return is_array($languages) ? $languages : array();
    }

    /**
     * @param string $stateKey
     *
     * @return int the new id, 0 on refusal or failure
     */
    protected function createState($stateKey)
    {
        $definition = self::definition($stateKey);
        if (!self::isSafeDefinition($definition)) {
            return 0;
        }

        $names = $this->localisedNames($stateKey);
        if (!$names) {
            // No languages means no name, and name is a required field. Refusing
            // is better than inserting a state the buyer sees as blank.
            return 0;
        }

        $state = new OrderState();
        $state->name = $names;
        $state->module_name = $this->moduleName;
        $state->color = $definition['color'];
        $state->send_email = (bool) $definition['send_email'];
        $state->invoice = (bool) $definition['invoice'];
        $state->logable = (bool) $definition['logable'];
        $state->paid = (bool) $definition['paid'];
        $state->delivery = (bool) $definition['delivery'];
        $state->shipped = (bool) $definition['shipped'];
        $state->hidden = (bool) $definition['hidden'];
        $state->unremovable = (bool) $definition['unremovable'];
        $state->pdf_invoice = (bool) $definition['pdf_invoice'];
        $state->pdf_delivery = (bool) $definition['pdf_delivery'];
        $state->deleted = false;

        // Written whether or not the state mails today. The flag beside it is a
        // back office checkbox, and the template is what stops core dying on
        // the request where somebody ticks it.
        if ($definition['template'] !== '') {
            $templates = array();
            foreach (array_keys($names) as $idLang) {
                $templates[$idLang] = $definition['template'];
            }
            $state->template = $templates;
        }

        if (!$state->add()) {
            return 0;
        }

        return (int) $state->id;
    }

    /**
     * Copy this state's icon into the shop's order-state image directory.
     *
     * Cosmetic, and never allowed to fail an install. A missing or unwritable
     * icon leaves the back office drawing the state's colour swatch instead,
     * which is a visual difference and nothing more.
     *
     * @param string $stateKey
     * @param int    $id
     *
     * @return bool
     */
    protected function copyIcon($stateKey, $id)
    {
        $id = (int) $id;
        $basename = self::iconBasename($stateKey);
        if ($id < 1 || $basename === '' || $this->moduleDir === '' || $this->imgDir === '') {
            return false;
        }

        $source = $this->moduleDir . 'views/img/orderstate/' . $basename;
        if (!is_file($source) || !is_readable($source)) {
            return false;
        }

        $target = $this->imgDir . 'os/' . $id . '.gif';
        if (!is_dir(dirname($target))) {
            return false;
        }

        return (bool) @copy($source, $target);
    }

    /**
     * @param mixed $path
     *
     * @return string '' when there is no usable path
     */
    private static function withTrailingSlash($path)
    {
        if (!is_string($path) || $path === '') {
            return '';
        }

        return rtrim($path, '/\\') . '/';
    }
}
