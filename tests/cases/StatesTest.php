<?php
/**
 * Layer-1 cases for NoHoldPayStates.
 *
 * The OrderState writes need a shop, so the class keeps every PrestaShop touch
 * behind a protected method and this file substitutes them with arrays. That
 * makes the part worth guarding - the guarded, idempotent resolution order that
 * decides between reuse, repair and creation - reachable with nothing but PHP.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

/**
 * A shop in memory. Configuration is an array, order_state is an array, and the
 * language list is whatever the case sets.
 */
class NoHoldPayStatesFake extends NoHoldPayStates
{
    /** @var array Configuration key to stored value */
    public $config = array();

    /** @var array id to array('names' => array, 'deleted' => bool, 'module' => string) */
    public $states = array();

    /** @var array installed language rows */
    public $languages = array(array('id_lang' => 1, 'iso_code' => 'en'));

    /** @var int how many times createState() actually ran */
    public $created = 0;

    /** @var int how many times copyIcon() actually ran */
    public $iconsCopied = 0;

    /** @var array the definition each createState() call was handed */
    public $createdWith = array();

    /** @var int next order_state id the fake shop will hand out */
    public $nextId = 40;

    /** @var bool make createState() fail, to prove the caller stores nothing */
    public $createFails = false;

    /**
     * The order_state_lang table, as id_order_state to id_lang to columns.
     *
     * @var array
     */
    public $langRows = array();

    /** @var array every language write, in order */
    public $langWrites = array();

    /** @var bool make every language write fail */
    public $langWritesFail = false;

    protected function stateLangRows($id)
    {
        $id = (int) $id;

        return isset($this->langRows[$id]) ? $this->langRows[$id] : array();
    }

    protected function insertStateLang($id, $idLang, $name, $template)
    {
        if ($this->langWritesFail) {
            return false;
        }

        $this->langWrites[] = array('insert', (int) $id, (int) $idLang, $name, $template);
        $this->langRows[(int) $id][(int) $idLang] = array('name' => $name, 'template' => $template);

        return true;
    }

    protected function updateStateLang($id, $idLang, $name, $template)
    {
        if ($this->langWritesFail) {
            return false;
        }

        $this->langWrites[] = array('update', (int) $id, (int) $idLang, $name, $template);

        if ($name !== null) {
            $this->langRows[(int) $id][(int) $idLang]['name'] = $name;
        }
        if ($template !== null) {
            $this->langRows[(int) $id][(int) $idLang]['template'] = $template;
        }

        return true;
    }

    protected function readConfig($key)
    {
        return isset($this->config[$key]) ? (int) $this->config[$key] : 0;
    }

    protected function writeConfig($key, $id)
    {
        $this->config[$key] = (int) $id;
    }

    protected function stateExists($id)
    {
        $id = (int) $id;

        return isset($this->states[$id]) && !$this->states[$id]['deleted'];
    }

    protected function findStateIdByNames(array $names)
    {
        $found = 0;
        foreach ($this->states as $id => $state) {
            if ($state['deleted'] || $state['module'] !== 'noholdpay') {
                continue;
            }
            foreach ($state['names'] as $name) {
                if (in_array($name, $names, true) && ($found === 0 || $id < $found)) {
                    $found = (int) $id;
                }
            }
        }

        return $found;
    }

    protected function installedLanguages()
    {
        return $this->languages;
    }

    protected function createState($stateKey)
    {
        ++$this->created;
        $this->createdWith[] = NoHoldPayStates::definition($stateKey);

        if ($this->createFails) {
            return 0;
        }

        $names = array();
        foreach ($this->installedLanguages() as $language) {
            $names[] = NoHoldPayStates::nameFor($stateKey, $language['iso_code']);
        }
        if (!$names) {
            // The real createState() refuses here. Name is a required field, and
            // a state inserted without one is one the buyer reads as blank.
            return 0;
        }

        $id = $this->nextId;
        ++$this->nextId;
        $this->states[$id] = array('names' => $names, 'deleted' => false, 'module' => 'noholdpay');

        // The real createState() writes one order_state_lang row per installed
        // language, carrying the name and the template. Mirrored here so the
        // repair pass can be exercised against a shop that looks like one this
        // module actually created.
        $definition = NoHoldPayStates::definition($stateKey);
        foreach ($this->installedLanguages() as $language) {
            $this->langRows[$id][(int) $language['id_lang']] = array(
                'name' => NoHoldPayStates::nameFor($stateKey, $language['iso_code']),
                'template' => $definition['template'],
            );
        }

        return $id;
    }

    protected function copyIcon($stateKey, $id)
    {
        ++$this->iconsCopied;

        return true;
    }

    /**
     * Simulate the module being uninstalled: PrestaShop clears the module's
     * Configuration rows, and the order states stay behind because historical
     * orders reference them.
     *
     * @return void
     */
    public function forgetConfiguration()
    {
        foreach (NoHoldPayStates::keys() as $key) {
            unset($this->config[$key]);
        }
    }
}

return function ($t) {
    // --- the flag matrix -----------------------------------------------------

    $t->eq(
        'four states, in creation order',
        NoHoldPayStates::keys(),
        array(
            'NOHOLDPAY_OS_AWAITING',
            'NOHOLDPAY_OS_CONFIRMING',
            'NOHOLDPAY_OS_UNDERPAID',
            'NOHOLDPAY_OS_REORGED',
        )
    );
    $t->eq('the definition table covers exactly those four', array_keys(NoHoldPayStates::definitions()), NoHoldPayStates::keys());

    // The one flag the whole create-at-redirect design rests on. Logable here
    // makes core compare a freshly recomputed cart total against our deliberate
    // amount_paid = 0 and flip every crypto order into PS_OS_ERROR.
    $awaiting = NoHoldPayStates::definition(NoHoldPayStates::AWAITING);
    $t->false('the awaiting state is NOT logable', $awaiting['logable']);
    $t->false('the awaiting state is not paid', $awaiting['paid']);
    $t->false('the awaiting state issues no invoice', $awaiting['invoice']);
    $t->true('the awaiting state cannot be deleted by the merchant', $awaiting['unremovable']);
    $t->false(
        'the awaiting state sends no mail, because validateOrder already mails the buyer',
        $awaiting['send_email']
    );

    foreach (NoHoldPayStates::keys() as $stateKey) {
        $definition = NoHoldPayStates::definition($stateKey);
        // A paid state makes core fabricate an OrderPayment for whatever is
        // outstanding, against money nobody received and with no delete path.
        $t->false('no paid flag on ' . $stateKey, $definition['paid']);
        $t->false('no logable flag on ' . $stateKey, $definition['logable']);
        $t->false('no invoice flag on ' . $stateKey, $definition['invoice']);
        $t->false('no delivery flag on ' . $stateKey, $definition['delivery']);
        $t->false('no shipped flag on ' . $stateKey, $definition['shipped']);
        $t->true('the definition of ' . $stateKey . ' is safe to insert', NoHoldPayStates::isSafeDefinition($definition));
    }

    $t->null('an unknown state key has no definition', NoHoldPayStates::definition('NOHOLDPAY_OS_NOPE'));
    $t->false('an unknown state key is not ours', NoHoldPayStates::isOurStateKey('NOHOLDPAY_OS_NOPE'));
    $t->false('the paid state key is not one of ours', NoHoldPayStates::isOurStateKey('PS_OS_PAYMENT'));
    $t->false('a non-string state key is not ours', NoHoldPayStates::isOurStateKey(null));

    // --- the definition guard ------------------------------------------------

    $t->false('a paid definition is refused', NoHoldPayStates::isSafeDefinition(array_merge($awaiting, array('paid' => true))));
    $t->false('a logable definition is refused', NoHoldPayStates::isSafeDefinition(array_merge($awaiting, array('logable' => true))));
    $t->false('an invoicing definition is refused', NoHoldPayStates::isSafeDefinition(array_merge($awaiting, array('invoice' => true))));
    $t->false('a definition missing a flag is refused', NoHoldPayStates::isSafeDefinition(array('paid' => false)));
    $t->false('a non-array definition is refused', NoHoldPayStates::isSafeDefinition('paid'));
    $t->false(
        'a named colour is refused, it renders differently per browser',
        NoHoldPayStates::isSafeDefinition(array_merge($awaiting, array('color' => 'orange')))
    );
    $t->false(
        'a state that mails with no template is refused',
        NoHoldPayStates::isSafeDefinition(array_merge($awaiting, array('send_email' => true, 'template' => '')))
    );
    $t->false(
        'an unprefixed mail template is refused, core resolves templates by basename',
        NoHoldPayStates::isSafeDefinition(array_merge($awaiting, array('send_email' => true, 'template' => 'awaiting_payment')))
    );
    $t->true(
        'a prefixed mail template is accepted',
        NoHoldPayStates::isSafeDefinition(array_merge($awaiting, array('send_email' => true, 'template' => 'noholdpay_awaiting')))
    );
    $t->false(
        'a template carrying a path separator is refused',
        NoHoldPayStates::isSafeDefinition(array_merge($awaiting, array('send_email' => true, 'template' => 'noholdpay_awaiting/../order_conf')))
    );
    // A template on a state that does not mail is ACCEPTED, and that is the
    // whole point of it. send_email is a checkbox on the back office Statuses
    // screen: the day a merchant ticks it, a state carrying no template of its
    // own makes core answer 500 and die on a request that has already changed
    // the order, so the template is shipped in advance and lies dormant.
    $t->true(
        'a prefixed template is accepted on a state that does not mail',
        NoHoldPayStates::isSafeDefinition(array_merge($awaiting, array('template' => 'noholdpay_awaiting')))
    );
    // Dormant does not mean unchecked. A bare basename is a request for
    // whatever another module ships under that name.
    $t->false(
        'an unprefixed template is refused even on a state that does not mail',
        NoHoldPayStates::isSafeDefinition(array_merge($awaiting, array('template' => 'awaiting_payment')))
    );
    $reorged = NoHoldPayStates::definition(NoHoldPayStates::REORGED);
    $confirming = NoHoldPayStates::definition(NoHoldPayStates::CONFIRMING);
    $underpaid = NoHoldPayStates::definition(NoHoldPayStates::UNDERPAID);

    $t->eq('the awaiting state names the template it ships', $awaiting['template'], 'noholdpay_awaiting');
    $t->eq('the reversed-on-chain state names the template it ships', $reorged['template'], 'noholdpay_reversed');
    // The other two ship none, because there is no true copy for them: the
    // awaiting wording says the payment has not arrived, which has stopped
    // being true by the confirming state, and an underpaid mail is only useful
    // if it states a shortfall this module has no display companion for.
    $t->eq('the confirming state ships no template', $confirming['template'], '');
    $t->eq('the underpaid state ships no template', $underpaid['template'], '');

    // --- the template name guard ---------------------------------------------

    $t->true('an empty template is storable, the column is NOT NULL', NoHoldPayStates::isSafeTemplate(''));
    $t->true('a prefixed template is storable', NoHoldPayStates::isSafeTemplate('noholdpay_awaiting'));
    $t->false('an unprefixed template is not storable', NoHoldPayStates::isSafeTemplate('order_conf'));
    $t->false('a template with a path separator is not storable', NoHoldPayStates::isSafeTemplate('noholdpay_a/b'));
    $t->false('a non-string template is not storable', NoHoldPayStates::isSafeTemplate(null));
    $t->false(
        'a template longer than its column is not storable, MySQL would truncate it in silence',
        NoHoldPayStates::isSafeTemplate('noholdpay_' . str_repeat('a', 60))
    );

    // --- Configuration key naming --------------------------------------------

    $t->eq('the state key is the Configuration key', NoHoldPayStates::configKey(NoHoldPayStates::AWAITING), 'NOHOLDPAY_OS_AWAITING');
    $t->eq('the reorged Configuration key', NoHoldPayStates::configKey(NoHoldPayStates::REORGED), 'NOHOLDPAY_OS_REORGED');
    $t->eq('an unknown key resolves to no Configuration key', NoHoldPayStates::configKey('PS_OS_PAYMENT'), '');
    $t->eq('a non-string resolves to no Configuration key', NoHoldPayStates::configKey(7), '');

    // --- the abandonment allowlist -------------------------------------------

    // Only these two restore stock. Every other choice, including core's own
    // refund state, strands the inventory permanently and reports nothing.
    $t->eq(
        'the abandonment allowlist is exactly the error-or-cancelled pair',
        NoHoldPayStates::abandonmentStateKeys(),
        array('PS_OS_CANCELED', 'PS_OS_ERROR')
    );
    $t->true('cancelled is an abandonment state', NoHoldPayStates::isAbandonmentStateKey('PS_OS_CANCELED'));
    $t->true('error is an abandonment state', NoHoldPayStates::isAbandonmentStateKey('PS_OS_ERROR'));
    $t->false('refund is NOT an abandonment state', NoHoldPayStates::isAbandonmentStateKey('PS_OS_REFUND'));
    $t->false('payment is NOT an abandonment state', NoHoldPayStates::isAbandonmentStateKey('PS_OS_PAYMENT'));
    $t->false('our own awaiting state is not an abandonment state', NoHoldPayStates::isAbandonmentStateKey(NoHoldPayStates::AWAITING));

    $shop = new NoHoldPayStatesFake();
    $shop->config['PS_OS_CANCELED'] = 6;
    $shop->config['PS_OS_ERROR'] = 8;
    $shop->config['PS_OS_REFUND'] = 7;
    $shop->config['PS_OS_PAYMENT'] = 2;

    $t->eq(
        'the allowlist resolves to the two configured ids',
        $shop->abandonmentStateIds(),
        array('PS_OS_CANCELED' => 6, 'PS_OS_ERROR' => 8)
    );
    $t->true('id 6 may receive an abandoned order', $shop->isAbandonmentStateId(6));
    $t->true('id 8 may receive an abandoned order', $shop->isAbandonmentStateId(8));
    $t->false('the refund id may not receive an abandoned order', $shop->isAbandonmentStateId(7));
    $t->false('the paid id may not receive an abandoned order', $shop->isAbandonmentStateId(2));
    $t->false('id 0 may not receive an abandoned order', $shop->isAbandonmentStateId(0));
    $t->eq('the paid state is core PS_OS_PAYMENT, not one of ours', $shop->confirmedStateId(), 2);

    $unconfigured = new NoHoldPayStatesFake();
    $t->eq('an unconfigured allowlist resolves to nothing', $unconfigured->abandonmentStateIds(), array());
    $t->false('an unconfigured allowlist admits no id at all', $unconfigured->isAbandonmentStateId(6));
    $t->eq('an unresolvable paid state answers 0, not a guess', $unconfigured->confirmedStateId(), 0);

    // --- language fallback ---------------------------------------------------

    $t->eq(
        'English is the shipped name',
        NoHoldPayStates::nameFor(NoHoldPayStates::AWAITING, 'en'),
        'Awaiting crypto payment'
    );
    $t->eq(
        'a translated language gets its own name',
        NoHoldPayStates::nameFor(NoHoldPayStates::AWAITING, 'fr'),
        'Paiement crypto en attente'
    );
    $t->eq(
        'the iso code is matched case-insensitively',
        NoHoldPayStates::nameFor(NoHoldPayStates::AWAITING, 'FR'),
        'Paiement crypto en attente'
    );
    $t->eq(
        'a regional iso code falls back to its base language',
        NoHoldPayStates::nameFor(NoHoldPayStates::AWAITING, 'pt-br'),
        'Aguardando pagamento cripto'
    );
    $t->eq(
        'an untranslated language falls back to English',
        NoHoldPayStates::nameFor(NoHoldPayStates::AWAITING, 'ja'),
        'Awaiting crypto payment'
    );
    $t->eq(
        'an empty iso code falls back to English',
        NoHoldPayStates::nameFor(NoHoldPayStates::REORGED, ''),
        'Crypto payment reversed on chain'
    );
    $t->eq(
        'a non-string iso code falls back to English',
        NoHoldPayStates::nameFor(NoHoldPayStates::UNDERPAID, null),
        'Crypto payment underpaid'
    );
    $t->eq('an unknown state key has no name at all', NoHoldPayStates::nameFor('NOHOLDPAY_OS_NOPE', 'en'), '');

    // Every shipped name has to survive the column and core's own validator, on
    // BYTES, because the server truncates instead of refusing.
    $mapIsSafe = true;
    $mapFits = true;
    foreach (NoHoldPayStates::nameMap() as $stateKey => $byIso) {
        foreach ($byIso as $iso => $name) {
            if (!NoHoldPayStates::isSafeName($name)) {
                $mapIsSafe = false;
            }
            if (strlen($name) > 64) {
                $mapFits = false;
            }
        }
    }
    $t->true('every shipped name passes the name guard', $mapIsSafe);
    $t->true('every shipped name fits the 64-byte column', $mapFits);

    $t->false('a name carrying an angle bracket is refused', NoHoldPayStates::isSafeName('Fast <30 min'));
    $t->false('a name carrying a brace is refused', NoHoldPayStates::isSafeName('Awaiting {payment}'));
    $t->false('an empty name is refused', NoHoldPayStates::isSafeName(''));
    $t->false('a whitespace-only name is refused', NoHoldPayStates::isSafeName('   '));
    $t->false('a 65-byte name is refused rather than truncated', NoHoldPayStates::isSafeName(str_repeat('a', 65)));
    $t->true('a 64-byte name is accepted', NoHoldPayStates::isSafeName(str_repeat('a', 64)));
    $t->false('a non-string name is refused', NoHoldPayStates::isSafeName(array('x')));

    // The repair lookup has to carry every language we ever shipped, or a French
    // shop's states are invisible to it after a reinstall.
    $known = NoHoldPayStates::knownNames(NoHoldPayStates::AWAITING);
    $t->eq('the repair lookup leads with English', $known[0], 'Awaiting crypto payment');
    $t->true('the repair lookup carries the French name', in_array('Paiement crypto en attente', $known, true));
    $t->true('the repair lookup carries the German name', in_array('Warten auf Krypto-Zahlung', $known, true));
    $t->eq('the repair lookup deduplicates', count($known), count(array_unique($known)));
    $t->eq('an unknown state key has no repair lookup', NoHoldPayStates::knownNames('NOHOLDPAY_OS_NOPE'), array());

    // No name is shared between two states, or the repair lookup would adopt the
    // wrong one and every later transition would move orders into it.
    $seen = array();
    $collision = false;
    foreach (NoHoldPayStates::keys() as $stateKey) {
        foreach (NoHoldPayStates::knownNames($stateKey) as $name) {
            if (isset($seen[$name])) {
                $collision = true;
            }
            $seen[$name] = $stateKey;
        }
    }
    $t->false('no two states share a name in any language', $collision);

    // --- icons ---------------------------------------------------------------

    $t->eq('the awaiting icon', NoHoldPayStates::iconBasename(NoHoldPayStates::AWAITING), 'nhp_awaiting.gif');
    $t->eq('the reorged icon', NoHoldPayStates::iconBasename(NoHoldPayStates::REORGED), 'nhp_reorged.gif');
    $t->eq('an unknown state key has no icon', NoHoldPayStates::iconBasename('NOHOLDPAY_OS_NOPE'), '');
    $icons = array();
    foreach (NoHoldPayStates::keys() as $stateKey) {
        $icons[] = NoHoldPayStates::iconBasename($stateKey);
    }
    $t->eq('each state ships its own icon', count(array_unique($icons)), 4);

    // --- guarded creation ----------------------------------------------------

    $fresh = new NoHoldPayStatesFake();
    $fresh->languages = array(
        array('id_lang' => 1, 'iso_code' => 'en'),
        array('id_lang' => 2, 'iso_code' => 'fr'),
    );
    $installed = $fresh->install();

    $t->eq('a first install creates four states', $fresh->created, 4);
    $t->eq('a first install leaves four states in the shop', count($fresh->states), 4);
    $t->eq('every state resolves to an id', count(array_filter($installed)), 4);
    $t->eq('the ids are distinct', count(array_unique($installed)), 4);
    $t->eq('the awaiting id was stored under its own key', $fresh->config['NOHOLDPAY_OS_AWAITING'], $installed['NOHOLDPAY_OS_AWAITING']);
    $t->eq(
        'a two-language shop gets a name row per language',
        $fresh->states[$installed['NOHOLDPAY_OS_AWAITING']]['names'],
        array('Awaiting crypto payment', 'Paiement crypto en attente')
    );

    // Re-running install is the upgrade path and the repeated-install path. It
    // must be a no-op.
    $fresh->install();
    $t->eq('re-running install creates nothing', $fresh->created, 4);
    $t->eq('re-running install leaves four states', count($fresh->states), 4);

    // The reinstall case. PrestaShop clears our Configuration rows on uninstall
    // and the order states stay behind, referenced by historical orders. Without
    // the name repair path this is where the shop ends up with eight.
    $fresh->forgetConfiguration();
    $reinstalled = $fresh->install();
    $t->eq('a reinstall creates nothing', $fresh->created, 4);
    $t->eq('a reinstall still leaves exactly four states, never eight', count($fresh->states), 4);
    $t->eq('a reinstall re-adopts the original ids', $reinstalled, $installed);
    $t->eq('a reinstall restores the Configuration rows', $fresh->config['NOHOLDPAY_OS_REORGED'], $installed['NOHOLDPAY_OS_REORGED']);

    // A French-only shop reinstalling: the stored names are French, so an
    // English-only repair lookup would miss them and create a second set.
    $french = new NoHoldPayStatesFake();
    $french->languages = array(array('id_lang' => 1, 'iso_code' => 'fr'));
    $frenchIds = $french->install();
    $french->forgetConfiguration();
    $french->install();
    $t->eq('a French shop reinstall creates nothing', $french->created, 4);
    $t->eq('a French shop reinstall leaves four states', count($french->states), 4);
    $t->eq('a French shop reinstall re-adopts the original ids', $french->resolveAll(), $frenchIds);

    // A soft-deleted state must not be reused. It is invisible in the back
    // office, so an order moved into it disappears from the merchant's view.
    $deleted = new NoHoldPayStatesFake();
    $deletedIds = $deleted->install();
    $awaitingId = $deletedIds['NOHOLDPAY_OS_AWAITING'];
    $deleted->states[$awaitingId]['deleted'] = true;
    $repaired = $deleted->install();
    $t->eq('a soft-deleted state is replaced, not reused', $deleted->created, 5);
    $t->true('the replacement carries a new id', $repaired['NOHOLDPAY_OS_AWAITING'] !== $awaitingId);
    $t->eq(
        'the other three states were left alone',
        array(
            $repaired['NOHOLDPAY_OS_CONFIRMING'],
            $repaired['NOHOLDPAY_OS_UNDERPAID'],
            $repaired['NOHOLDPAY_OS_REORGED'],
        ),
        array(
            $deletedIds['NOHOLDPAY_OS_CONFIRMING'],
            $deletedIds['NOHOLDPAY_OS_UNDERPAID'],
            $deletedIds['NOHOLDPAY_OS_REORGED'],
        )
    );
    $t->eq(
        'the replacement id is stored under the awaiting key',
        $deleted->config['NOHOLDPAY_OS_AWAITING'],
        $repaired['NOHOLDPAY_OS_AWAITING']
    );

    // A foreign module's state carrying our name is never adopted.
    $foreign = new NoHoldPayStatesFake();
    $foreign->states[9] = array(
        'names' => array('Awaiting crypto payment'),
        'deleted' => false,
        'module' => 'someothercrypto',
    );
    $foreignIds = $foreign->install();
    $t->true('a foreign module state is not adopted', $foreignIds['NOHOLDPAY_OS_AWAITING'] !== 9);
    $t->eq('a foreign module state does not stop creation', $foreign->created, 4);

    // A failed creation stores nothing, so the next install retries instead of
    // stamping a Configuration row that points nowhere.
    $broken = new NoHoldPayStatesFake();
    $broken->createFails = true;
    $brokenIds = $broken->install();
    $t->eq('a failed creation reports 0', $brokenIds['NOHOLDPAY_OS_AWAITING'], 0);
    $t->false('a failed creation writes no Configuration row', isset($broken->config['NOHOLDPAY_OS_AWAITING']));
    $t->eq('a failed creation copies no icon', $broken->iconsCopied, 0);

    // --- runtime resolution --------------------------------------------------

    $runtime = new NoHoldPayStatesFake();
    $runtimeIds = $runtime->install();
    $createdDuringInstall = $runtime->created;

    $t->eq('resolve reads the stored id', $runtime->resolve(NoHoldPayStates::CONFIRMING), $runtimeIds['NOHOLDPAY_OS_CONFIRMING']);
    $t->eq('resolve refuses a key that is not ours', $runtime->resolve('PS_OS_PAYMENT'), 0);
    $t->eq('resolveAll covers all four', count($runtime->resolveAll()), 4);
    $t->true('a known id is recognised as ours', $runtime->isOurStateId($runtimeIds['NOHOLDPAY_OS_UNDERPAID']));
    $t->false('the paid state id is not ours', $runtime->isOurStateId(2));
    $t->false('id 0 is not ours', $runtime->isOurStateId(0));

    // The runtime path must never create a state. A webhook is not the place for
    // a schema write, and a state created mid-flight carries whatever languages
    // the shop happened to have at that instant.
    $runtime->forgetConfiguration();
    $t->eq('resolve creates nothing when the row is gone', $runtime->resolve(NoHoldPayStates::AWAITING), 0);
    $t->eq('resolve really did not create anything', $runtime->created, $createdDuringInstall);
    $t->eq('resolveAll reports 0 for every unresolved state', array_sum($runtime->resolveAll()), 0);

    // --- the repair pass for a shop that installed an older build ------------
    //
    // A status name and its mail template are written once, when the status is
    // created, for the languages the shop had then. Nothing in a running module
    // revisits them, so a shop that installed while this module only knew the
    // English name shows a French buyer an English status forever.

    // A shop this module created today has nothing to repair, which is the
    // property that makes the pass safe to run on every upgrade.
    $fresh = new NoHoldPayStatesFake();
    $fresh->languages = array(
        array('id_lang' => 1, 'iso_code' => 'en'),
        array('id_lang' => 2, 'iso_code' => 'fr'),
    );
    $fresh->install();
    $fresh->langWrites = array();
    $freshReport = $fresh->backfillNames();

    $t->eq('a shop installed today needs no repair', $fresh->langWrites, array());
    $t->eq('every language of every state is reported as kept', $freshReport['NOHOLDPAY_OS_AWAITING']['kept'], 2);
    $t->eq('the pass reports the state it worked on', $freshReport['NOHOLDPAY_OS_AWAITING']['id'], 40);
    $t->eq('the pass covers all four states', count($freshReport), 4);

    // The shop this exists for. Four states created by an older build, which
    // wrote the English name into the French row and knew no mail template.
    $legacy = new NoHoldPayStatesFake();
    $legacy->languages = array(
        array('id_lang' => 1, 'iso_code' => 'en'),
        array('id_lang' => 2, 'iso_code' => 'fr'),
    );
    $legacy->nextId = 50;
    $legacy->states[40] = array(
        'names' => array('Awaiting crypto payment'),
        'deleted' => false,
        'module' => 'noholdpay',
    );
    $legacy->config['NOHOLDPAY_OS_AWAITING'] = 40;
    $legacy->langRows[40] = array(
        1 => array('name' => 'Awaiting crypto payment', 'template' => ''),
        2 => array('name' => 'Awaiting crypto payment', 'template' => ''),
    );
    $legacyReport = $legacy->backfillNames();

    $t->eq(
        'the French row is rewritten in French',
        $legacy->langRows[40][2]['name'],
        'Paiement crypto en attente'
    );
    $t->eq(
        'the English row keeps the English name',
        $legacy->langRows[40][1]['name'],
        'Awaiting crypto payment'
    );
    // The template is what stops core dying on the request where a merchant
    // ticks the mail checkbox on this status.
    $t->eq('the missing template is filled in', $legacy->langRows[40][1]['template'], 'noholdpay_awaiting');
    $t->eq('the missing template is filled in for every language', $legacy->langRows[40][2]['template'], 'noholdpay_awaiting');
    $t->eq('both rows of the legacy state were written', $legacyReport['NOHOLDPAY_OS_AWAITING']['updated'], 2);
    $t->eq('the legacy state was reused, never re-created', $legacyReport['NOHOLDPAY_OS_AWAITING']['id'], 40);

    // A name the merchant wrote is never reverted. A module that overwrites an
    // edit on every upgrade is worse than one that never translated anything.
    $renamed = new NoHoldPayStatesFake();
    $renamed->languages = array(array('id_lang' => 1, 'iso_code' => 'en'));
    $renamed->nextId = 50;
    $renamed->states[40] = array(
        'names' => array('Awaiting crypto payment'),
        'deleted' => false,
        'module' => 'noholdpay',
    );
    $renamed->config['NOHOLDPAY_OS_AWAITING'] = 40;
    $renamed->langRows[40] = array(
        1 => array('name' => 'Waiting for coins', 'template' => ''),
    );
    $renamedReport = $renamed->backfillNames();

    $t->eq(
        'a name the merchant wrote survives the repair',
        $renamed->langRows[40][1]['name'],
        'Waiting for coins'
    );
    // The same row still gets its template, and the write that fills it in must
    // not carry the name column at all.
    $t->eq('the merchant edit still gets its template', $renamed->langRows[40][1]['template'], 'noholdpay_awaiting');
    $nameWrites = array();
    foreach ($renamed->langWrites as $write) {
        if ($write[1] === 40 && $write[3] !== null) {
            $nameWrites[] = $write;
        }
    }
    $t->eq('no statement touched the name column of the renamed state', $nameWrites, array());

    // A template the merchant chose is a choice, not a gap. The repair only ever
    // fills an empty one in.
    $chosen = new NoHoldPayStatesFake();
    $chosen->languages = array(array('id_lang' => 1, 'iso_code' => 'en'));
    $chosen->nextId = 50;
    $chosen->states[40] = array(
        'names' => array('Awaiting crypto payment'),
        'deleted' => false,
        'module' => 'noholdpay',
    );
    $chosen->config['NOHOLDPAY_OS_AWAITING'] = 40;
    $chosen->langRows[40] = array(
        1 => array('name' => 'Awaiting crypto payment', 'template' => 'order_conf'),
    );
    $chosen->backfillNames();
    $t->eq('a template the merchant chose is left alone', $chosen->langRows[40][1]['template'], 'order_conf');

    // A language added after the module was installed has no row at all, and the
    // buyer reading that shop's order history sees a blank status.
    $added = new NoHoldPayStatesFake();
    $added->languages = array(array('id_lang' => 1, 'iso_code' => 'en'));
    $added->install();
    $added->languages[] = array('id_lang' => 3, 'iso_code' => 'de');
    $added->langWrites = array();
    $addedReport = $added->backfillNames();

    $t->eq(
        'the language added later gets its own row',
        $added->langRows[40][3]['name'],
        'Warten auf Krypto-Zahlung'
    );
    $t->eq('the new row is an insert, not an update', $added->langWrites[0][0], 'insert');
    $t->eq('one row was inserted for the new language', $addedReport['NOHOLDPAY_OS_AWAITING']['inserted'], 1);
    $t->eq('the language that was already there is untouched', $addedReport['NOHOLDPAY_OS_AWAITING']['kept'], 1);

    // A blank name is not a merchant edit. It is a row nobody can read.
    $blank = new NoHoldPayStatesFake();
    $blank->languages = array(array('id_lang' => 1, 'iso_code' => 'en'));
    $blank->nextId = 50;
    $blank->states[40] = array('names' => array(''), 'deleted' => false, 'module' => 'noholdpay');
    $blank->config['NOHOLDPAY_OS_AWAITING'] = 40;
    $blank->langRows[40] = array(1 => array('name' => '', 'template' => ''));
    $blank->backfillNames();
    $t->eq('a blank name is repaired', $blank->langRows[40][1]['name'], 'Awaiting crypto payment');

    // A language whose name cannot be written is counted and stepped over. A
    // half-translated status is cosmetic, and a pass that gave up on the first
    // refusal would leave the rest of the shop in the state it found it.
    $refusing = new NoHoldPayStatesFake();
    $refusing->languages = array(
        array('id_lang' => 1, 'iso_code' => 'en'),
        array('id_lang' => 2, 'iso_code' => 'fr'),
    );
    $refusing->nextId = 50;
    $refusing->states[40] = array(
        'names' => array('Awaiting crypto payment'),
        'deleted' => false,
        'module' => 'noholdpay',
    );
    $refusing->config['NOHOLDPAY_OS_AWAITING'] = 40;
    $refusing->langRows[40] = array(
        1 => array('name' => 'Awaiting crypto payment', 'template' => ''),
        2 => array('name' => 'Awaiting crypto payment', 'template' => ''),
    );
    $refusing->langWritesFail = true;
    $refusingReport = $refusing->backfillNames();
    $t->eq('a refused write is counted', $refusingReport['NOHOLDPAY_OS_AWAITING']['skipped'], 2);
    $t->eq('a refused write changes nothing', $refusing->langRows[40][2]['name'], 'Awaiting crypto payment');

    // A shop with no languages at all reports nothing and writes nothing, rather
    // than inserting a row with no name into a NOT NULL column.
    $mute = new NoHoldPayStatesFake();
    $mute->languages = array();
    $muteReport = $mute->backfillNames();
    $t->eq('a shop with no languages writes nothing', $mute->langWrites, array());
    $t->eq('a state that could not be created is reported as id 0', $muteReport['NOHOLDPAY_OS_AWAITING']['id'], 0);

    // The pass is idempotent. The upgrade mechanism can re-run it, and so can a
    // reinstall.
    $twice = new NoHoldPayStatesFake();
    $twice->languages = array(
        array('id_lang' => 1, 'iso_code' => 'en'),
        array('id_lang' => 2, 'iso_code' => 'fr'),
    );
    $twice->nextId = 50;
    $twice->states[40] = array(
        'names' => array('Awaiting crypto payment'),
        'deleted' => false,
        'module' => 'noholdpay',
    );
    $twice->config['NOHOLDPAY_OS_AWAITING'] = 40;
    $twice->langRows[40] = array(
        1 => array('name' => 'Awaiting crypto payment', 'template' => ''),
        2 => array('name' => 'Awaiting crypto payment', 'template' => ''),
    );
    $twice->backfillNames();
    $twice->langWrites = array();
    $twice->backfillNames();
    $t->eq('a second pass writes nothing', $twice->langWrites, array());

    // --- the mail templates the states name ----------------------------------
    //
    // A status that mails with a template nobody ships is the failure the whole
    // template field exists to prevent, so the file has to be there.

    $mailDir = dirname(dirname(__DIR__)) . '/noholdpay/mails/en/';
    $named = array();
    foreach (NoHoldPayStates::definitions() as $stateKey => $definition) {
        if ($definition['template'] === '') {
            continue;
        }
        $named[$definition['template']] = true;
        $t->true(
            $stateKey . ' ships the html half of the template it names',
            is_file($mailDir . $definition['template'] . '.html')
        );
        $t->true(
            $stateKey . ' ships the text half of the template it names',
            is_file($mailDir . $definition['template'] . '.txt')
        );
    }
    // The loop above proves nothing at all if every definition stops naming a
    // template, which is what an edit that empties the field looks like.
    $t->true('at least one state names a template that has to exist', count($named) > 0);

    // THE OTHER DIRECTION, which the loop above cannot see. A rename leaves
    // debris rather than a hole: the old html file stays behind, still resolves
    // by basename, and reads in review as a template this module supports.
    // Worse, a rename that moves only one of the two halves leaves a name whose
    // html resolves and whose text does not, which is the same failed send as a
    // missing template while looking present in a directory listing.
    $shipped = array();
    foreach (array('html', 'txt') as $half) {
        foreach ((array) glob($mailDir . '*.' . $half) as $mailFile) {
            $shipped[basename($mailFile, '.' . $half)] = true;
        }
    }
    $orphans = array();
    $halves = array();
    foreach (array_keys($shipped) as $base) {
        if (!isset($named[$base])) {
            $orphans[] = $base;
        }
        if (!is_file($mailDir . $base . '.html') || !is_file($mailDir . $base . '.txt')) {
            $halves[] = $base;
        }
    }
    sort($orphans);
    sort($halves);
    $t->eq('every shipped mail template is named by one of the states', $orphans, array());
    $t->eq('every shipped mail template ships both of its halves', $halves, array());

    // EVERY basename in that directory carries the prefix, not just the ones a
    // state names. Core resolves a state mail by basename across every module's
    // mail directory and takes the first match in filesystem-iteration order, so
    // an unprefixed file here can be served to a completely different module's
    // buyer, and theirs to ours.
    $unprefixed = array();
    foreach ((array) glob($mailDir . '*') as $mailFile) {
        $base = basename($mailFile);
        if ($base === 'index.php') {
            continue;
        }
        if (strpos($base, NoHoldPayStates::TEMPLATE_PREFIX) !== 0) {
            $unprefixed[] = $base;
        }
    }
    $t->eq('every mail template basename carries the module prefix', $unprefixed, array());

    // No crypto figure reaches a buyer without the display companion the API
    // sends, and a state mail is handed none of those variables at all - so the
    // honest template names no amount. This catches the edit that adds one.
    $amountish = array();
    foreach ((array) glob($mailDir . 'noholdpay_*') as $mailFile) {
        $body = (string) file_get_contents($mailFile);
        if (preg_match('/\{(amount|total|crypto|amount_received|shortfall)[a-z_]*\}/i', $body) === 1) {
            $amountish[] = basename($mailFile);
        }
    }
    $t->eq('no mail template prints an amount', $amountish, array());
};
