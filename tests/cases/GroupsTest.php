<?php
/**
 * Coin groups.
 *
 * Two failure directions run through every case below, and they are not
 * symmetric. Refusing a group the merchant meant to sell costs a sale. WIDENING
 * one - a restricted group that quietly starts offering every coin the API key
 * allows - is a policy bypass that looks exactly like a working checkout from
 * the outside, so nobody reports it. Every ambiguous input in this file is
 * therefore asserted in the narrowing direction, and the legacy default is
 * asserted in BOTH directions because that is the one an upgrade flips.
 *
 * The two group names carried verbatim through validate() are not decoration.
 * They are the exact shapes that were measured destroying a whole group set
 * when it was stored through PrestaShop's configuration writer, so the
 * assertion is byte identity and not merely "survives".
 *
 * No database, no PrestaShop, no network.
 */

/**
 * The store, as far as this layer can see it. Every method THROWS on a fault
 * and never answers null for one, exactly like the shipped one.
 */
class NoHoldPayGroupsFakeStore
{
    /** @var array rows answered by groupsForShop() */
    public $rows = array();

    /** @var mixed answered by findGroup() */
    public $found = null;

    /** @var mixed when not null, answered by groupsForShop() verbatim */
    public $rawAnswer = null;

    /** @var array every saveGroup() call, in order */
    public $saved = array();

    /** @var array every deleteGroup() call, in order */
    public $deleted = array();

    /** @var array every read, in order */
    public $asked = array();

    /** @var string method name that throws instead of answering */
    public $throwOn = '';

    /**
     * @param mixed $idShop
     * @param mixed $enabledOnly
     *
     * @return array
     */
    public function groupsForShop($idShop, $enabledOnly)
    {
        $this->guard('groupsForShop');
        $this->asked[] = array('groupsForShop', $idShop, $enabledOnly);

        if ($this->rawAnswer !== null) {
            return $this->rawAnswer;
        }

        return $this->rows;
    }

    /**
     * @param mixed $idShop
     * @param mixed $idGroup
     *
     * @return mixed
     */
    public function findGroup($idShop, $idGroup)
    {
        $this->guard('findGroup');
        $this->asked[] = array('findGroup', $idShop, $idGroup);

        return $this->found;
    }

    /**
     * @param mixed $idShop
     * @param array $group
     *
     * @return void
     */
    public function saveGroup($idShop, array $group)
    {
        $this->guard('saveGroup');
        $this->saved[] = array($idShop, $group);
    }

    /**
     * @param mixed $idShop
     * @param mixed $idGroup
     *
     * @return void
     */
    public function deleteGroup($idShop, $idGroup)
    {
        $this->guard('deleteGroup');
        $this->deleted[] = array($idShop, $idGroup);
    }

    /**
     * @param string $method
     *
     * @return void
     */
    private function guard($method)
    {
        if ($this->throwOn === $method) {
            throw new NoHoldPayStoreException(
                'noholdpay store: ' . $method . ' could not be answered',
                NoHoldPayStoreException::KIND_FAILURE
            );
        }
    }
}

/**
 * An object that is not a store at all.
 */
class NoHoldPayGroupsStranger
{
}

return function ($t) {
    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    // A group that passes everything, used as the base every refusal case
    // perturbs by exactly one field.
    $base = array(
        'id_group' => 'fast',
        'name' => 'Fast coins',
        'description' => 'Usually confirmed within a few minutes.',
        'logo_url' => 'https://shop.example.org/img/fast.png',
        'default_token' => 'ETH:USDC',
        'tokens' => 'ETH:USDC,BASE:USDC,SOL:USDC',
        'min_amount' => '10',
        'restrict' => true,
        'enabled' => true,
        'sort_order' => 5,
    );

    $with = function (array $changes) use ($base) {
        return array_merge($base, $changes);
    };

    $refusalOf = function (array $input) {
        $result = NoHoldPayGroups::validate($input);

        return $result['ok'] === true ? '' : $result['refusal'];
    };

    // A row as the database hands it back: every flag a string, every number a
    // string, min_amount at the column's own scale.
    $row = array(
        'id_nhp_group' => '3',
        'id_shop' => '1',
        'id_group' => 'fast',
        'name' => 'Fast coins',
        'description' => 'Usually confirmed within a few minutes.',
        'logo_url' => 'https://shop.example.org/img/fast.png',
        'default_token' => 'ETH:USDC',
        'tokens_csv' => 'ETH:USDC,BASE:USDC',
        'min_amount' => '10.000000',
        'restrict' => '1',
        'enabled' => '1',
        'sort_order' => '5',
    );

    $rowWith = function (array $changes) use ($row) {
        return array_merge($row, $changes);
    };

    // ------------------------------------------------------------------
    // validate - the slug
    // ------------------------------------------------------------------

    $t->true('validate accepts the base group', NoHoldPayGroups::validate($base)['ok']);
    $t->eq('validate refuses a missing slug', $refusalOf(array_diff_key($base, array('id_group' => 1))), NoHoldPayGroups::REFUSE_SLUG);
    $t->eq('validate refuses an empty slug', $refusalOf($with(array('id_group' => ''))), NoHoldPayGroups::REFUSE_SLUG);
    $t->eq('validate refuses a slug of 33 bytes', $refusalOf($with(array('id_group' => str_repeat('a', 33)))), NoHoldPayGroups::REFUSE_SLUG);
    $t->true('validate accepts a slug of 32 bytes', NoHoldPayGroups::validate($with(array('id_group' => str_repeat('a', 32))))['ok']);
    $t->eq('validate refuses a slug with a space', $refusalOf($with(array('id_group' => 'fast coins'))), NoHoldPayGroups::REFUSE_SLUG);
    $t->eq('validate refuses a slug with a dot', $refusalOf($with(array('id_group' => 'fast.coins'))), NoHoldPayGroups::REFUSE_SLUG);
    $t->eq('validate refuses a slug with a slash', $refusalOf($with(array('id_group' => 'fast/coins'))), NoHoldPayGroups::REFUSE_SLUG);
    $t->eq('validate refuses a slug with an angle bracket', $refusalOf($with(array('id_group' => 'fast<b>'))), NoHoldPayGroups::REFUSE_SLUG);
    // \A..\z and not ^..$. A trailing newline satisfies a $ anchor, and the row
    // it would then be compared against never carries one.
    $t->eq('validate refuses a slug with a trailing newline', $refusalOf($with(array('id_group' => "fast\n"))), NoHoldPayGroups::REFUSE_SLUG);
    $t->eq('validate refuses a slug that is not a string', $refusalOf($with(array('id_group' => array('fast')))), NoHoldPayGroups::REFUSE_SLUG);
    $t->eq('validate refuses a boolean slug rather than casting it to one', $refusalOf($with(array('id_group' => true))), NoHoldPayGroups::REFUSE_SLUG);
    $t->true('validate accepts a slug with a hyphen and an underscore', NoHoldPayGroups::validate($with(array('id_group' => 'fast_coins-2')))['ok']);
    $t->eq('validate names the refused field for a bad slug', NoHoldPayGroups::validate($with(array('id_group' => '')))['field'], 'id_group');
    $t->null('validate hands back no group when it refuses', NoHoldPayGroups::validate($with(array('id_group' => '')))['group']);

    // ------------------------------------------------------------------
    // validate - name and description
    // ------------------------------------------------------------------

    $t->eq('validate refuses an empty name', $refusalOf($with(array('name' => ''))), NoHoldPayGroups::REFUSE_NAME);
    $t->eq('validate refuses a name that is only whitespace', $refusalOf($with(array('name' => '   '))), NoHoldPayGroups::REFUSE_NAME);
    $t->eq('validate refuses a name of 65 bytes', $refusalOf($with(array('name' => str_repeat('n', 65)))), NoHoldPayGroups::REFUSE_NAME);
    $t->true('validate accepts a name of 64 bytes', NoHoldPayGroups::validate($with(array('name' => str_repeat('n', 64))))['ok']);
    $t->eq('validate refuses a name carrying a newline', $refusalOf($with(array('name' => "Fast\ncoins"))), NoHoldPayGroups::REFUSE_NAME);
    $t->eq('validate refuses a name carrying a tab', $refusalOf($with(array('name' => "Fast\tcoins"))), NoHoldPayGroups::REFUSE_NAME);
    $t->eq('validate refuses a name carrying a null byte', $refusalOf($with(array('name' => "Fast\0coins"))), NoHoldPayGroups::REFUSE_NAME);
    // The ASCII rule governs this module's own source, never a merchant's text.
    // A shop selling in French names its groups in French.
    $t->true('validate accepts a name carrying bytes above ASCII', NoHoldPayGroups::validate($with(array('name' => "Rapide \xC3\xA9clair")))['ok']);
    $t->eq('validate refuses a description of 256 bytes', $refusalOf($with(array('description' => str_repeat('d', 256)))), NoHoldPayGroups::REFUSE_DESCRIPTION);
    $t->true('validate accepts a description of 255 bytes', NoHoldPayGroups::validate($with(array('description' => str_repeat('d', 255))))['ok']);
    $t->eq('validate refuses a description carrying a control byte', $refusalOf($with(array('description' => "two\x0blines"))), NoHoldPayGroups::REFUSE_DESCRIPTION);
    $t->true('validate accepts an absent description', NoHoldPayGroups::validate(array_diff_key($base, array('description' => 1)))['ok']);
    $t->eq('validate normalises an absent description to an empty string', NoHoldPayGroups::validate(array_diff_key($base, array('description' => 1)))['group']['description'], '');

    // ------------------------------------------------------------------
    // validate - the logo
    //
    // The buyer's own browser fetches this, from the same network the shop is
    // on, so a private host is usable and only the scheme matters.
    // ------------------------------------------------------------------

    $t->eq('validate refuses a javascript logo URL', $refusalOf($with(array('logo_url' => 'javascript:alert(1)'))), NoHoldPayGroups::REFUSE_LOGO_URL);
    $t->eq('validate refuses a data logo URL', $refusalOf($with(array('logo_url' => 'data:image/png;base64,AAAA'))), NoHoldPayGroups::REFUSE_LOGO_URL);
    $t->eq('validate refuses an ftp logo URL', $refusalOf($with(array('logo_url' => 'ftp://example.org/a.png'))), NoHoldPayGroups::REFUSE_LOGO_URL);
    $t->eq('validate refuses a protocol-relative logo URL', $refusalOf($with(array('logo_url' => '//example.org/a.png'))), NoHoldPayGroups::REFUSE_LOGO_URL);
    $t->eq('validate refuses a logo URL of 501 bytes', $refusalOf($with(array('logo_url' => 'https://example.org/' . str_repeat('a', 481)))), NoHoldPayGroups::REFUSE_LOGO_URL);
    $t->true('validate accepts a logo URL of 500 bytes', NoHoldPayGroups::validate($with(array('logo_url' => 'https://example.org/' . str_repeat('a', 480))))['ok']);
    $t->true('validate accepts a logo on a private host the buyer can still reach', NoHoldPayGroups::validate($with(array('logo_url' => 'http://shop.local/img/fast.png')))['ok']);
    $t->true('validate accepts an absent logo', NoHoldPayGroups::validate(array_diff_key($base, array('logo_url' => 1)))['ok']);

    // ------------------------------------------------------------------
    // validate - the coin list
    // ------------------------------------------------------------------

    $t->eq('validate refuses a coin list that is not a list', $refusalOf($with(array('tokens' => null))), NoHoldPayGroups::REFUSE_TOKENS);
    $t->eq('validate refuses a coin list given as a number', $refusalOf($with(array('tokens' => 7))), NoHoldPayGroups::REFUSE_TOKENS);
    // Strict here, unlike the readers: a typo the merchant cannot see is a group
    // that quietly stopped selling a coin they believe it still sells.
    $t->eq('validate refuses a malformed coin pair rather than dropping it', $refusalOf($with(array('tokens' => 'ETH:USDC,not a pair'))), NoHoldPayGroups::REFUSE_TOKENS);
    $t->eq('validate refuses a coin pair with no colon', $refusalOf($with(array('tokens' => 'ETHUSDC'))), NoHoldPayGroups::REFUSE_TOKENS);
    $t->eq('validate refuses a coin pair with a hyphen', $refusalOf($with(array('tokens' => 'ETH:US-DC'))), NoHoldPayGroups::REFUSE_TOKENS);
    $t->eq('validate refuses a non-string element inside a coin list', $refusalOf($with(array('tokens' => array('ETH:USDC', 7)))), NoHoldPayGroups::REFUSE_TOKENS);
    $t->eq('validate refuses an empty coin string', $refusalOf($with(array('tokens' => ''))), NoHoldPayGroups::REFUSE_TOKENS_EMPTY);
    $t->eq('validate refuses a whitespace-only coin string', $refusalOf($with(array('tokens' => '   '))), NoHoldPayGroups::REFUSE_TOKENS_EMPTY);
    $t->eq('validate refuses an empty coin array', $refusalOf($with(array('tokens' => array()))), NoHoldPayGroups::REFUSE_TOKENS_EMPTY);
    $t->true('validate accepts a coin list given as an array', NoHoldPayGroups::validate($with(array('tokens' => array('ETH:USDC', 'BASE:USDC'))))['ok']);
    $t->eq('validate uppercases a lowercase coin pair', NoHoldPayGroups::validate($with(array('tokens' => 'eth:usdc', 'default_token' => 'eth:usdc')))['group']['tokens_csv'], 'ETH:USDC');
    $t->eq('validate trims whitespace around a coin pair', NoHoldPayGroups::validate($with(array('tokens' => ' ETH:USDC , BASE:USDC ', 'default_token' => 'ETH:USDC')))['group']['tokens_csv'], 'ETH:USDC,BASE:USDC');
    // A trailing comma is a typing habit and authorizes nothing either way.
    $t->eq('validate tolerates a trailing comma in a coin list', NoHoldPayGroups::validate($with(array('tokens' => 'ETH:USDC,')))['group']['tokens_csv'], 'ETH:USDC');
    $t->eq('validate drops a duplicated coin pair', NoHoldPayGroups::validate($with(array('tokens' => 'ETH:USDC,ETH:USDC')))['group']['tokens_csv'], 'ETH:USDC');
    $t->eq('validate reads the coin list from the stored column name too', NoHoldPayGroups::validate(array_merge(array_diff_key($base, array('tokens' => 1)), array('tokens_csv' => 'ETH:USDC')))['group']['tokens_csv'], 'ETH:USDC');

    // The count cap, then the byte cap. The byte cap is the one that matters:
    // the database session runs with an empty sql_mode, so an over-length value
    // is TRUNCATED with no error, and a truncated coin list is a restricted
    // group silently selling a different set.
    $many = array();
    for ($i = 0; $i < 65; ++$i) {
        $many[] = 'C' . $i . ':USDC';
    }
    $t->eq('validate refuses more coin pairs than one create call may carry', $refusalOf($with(array('tokens' => $many, 'default_token' => ''))), NoHoldPayGroups::REFUSE_TOKENS_TOO_MANY);
    $t->true('validate accepts exactly as many coin pairs as one create call may carry', NoHoldPayGroups::validate($with(array('tokens' => array_slice($many, 0, 64), 'default_token' => '')))['ok']);

    // Built rather than pasted, so the boundary is arithmetic and not a guess.
    // 31 pairs of 64 bytes joined by 30 commas is 2014, and one 33-byte pair
    // with its comma lands the joined value on exactly 2048.
    $wide = array();
    for ($i = 0; $i < 31; ++$i) {
        $ii = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        $wide[] = str_repeat('A', 30) . $ii . ':' . str_repeat('B', 29) . $ii;
    }
    $atCap = array_merge($wide, array(str_repeat('C', 16) . ':' . str_repeat('D', 16)));
    $overCap = array_merge($wide, array(str_repeat('C', 16) . ':' . str_repeat('D', 17)));

    $t->eq('the coin list built for the boundary is exactly the column width', strlen(implode(',', $atCap)), 2048);
    $t->eq('the coin list built past the boundary is one byte over the column', strlen(implode(',', $overCap)), 2049);
    $t->true('validate accepts a coin list of exactly the column width', NoHoldPayGroups::validate($with(array('tokens' => $atCap, 'default_token' => '')))['ok']);
    $t->eq('validate refuses a coin list one byte past the column width', $refusalOf($with(array('tokens' => $overCap, 'default_token' => ''))), NoHoldPayGroups::REFUSE_TOKENS_TOO_LONG);

    // ------------------------------------------------------------------
    // validate - the default coin
    // ------------------------------------------------------------------

    $t->eq('validate refuses a malformed default coin', $refusalOf($with(array('default_token' => 'not a pair'))), NoHoldPayGroups::REFUSE_DEFAULT_TOKEN);
    $t->eq('validate refuses a default coin outside the group', $refusalOf($with(array('default_token' => 'BTC:BTC'))), NoHoldPayGroups::REFUSE_DEFAULT_NOT_IN_LIST);
    $t->true('validate accepts a default coin inside the group', NoHoldPayGroups::validate($with(array('default_token' => 'SOL:USDC')))['ok']);
    $t->true('validate accepts an absent default coin', NoHoldPayGroups::validate(array_diff_key($base, array('default_token' => 1)))['ok']);
    $t->eq('validate uppercases a lowercase default coin', NoHoldPayGroups::validate($with(array('default_token' => 'sol:usdc')))['group']['default_token'], 'SOL:USDC');
    $t->eq('validate names the default coin field when it is outside the group', NoHoldPayGroups::validate($with(array('default_token' => 'BTC:BTC')))['field'], 'default_token');

    // ------------------------------------------------------------------
    // validate - the per-group minimum and the sort order
    // ------------------------------------------------------------------

    $t->eq('validate refuses a minimum that is not a number', $refusalOf($with(array('min_amount' => 'ten'))), NoHoldPayGroups::REFUSE_MINIMUM);
    $t->eq('validate refuses a negative minimum', $refusalOf($with(array('min_amount' => '-1'))), NoHoldPayGroups::REFUSE_MINIMUM);
    // The column ROUNDS rather than refusing, so a minimum with too many decimal
    // places would read back as a different number and quietly change which
    // carts see the method.
    $t->eq('validate refuses a minimum with seven decimal places', $refusalOf($with(array('min_amount' => '0.1234567'))), NoHoldPayGroups::REFUSE_MINIMUM);
    $t->true('validate accepts a minimum with six decimal places', NoHoldPayGroups::validate($with(array('min_amount' => '0.123456')))['ok']);
    $t->true('validate accepts a minimum whose extra decimal places are only zeros', NoHoldPayGroups::validate($with(array('min_amount' => '1.0000000')))['ok']);
    $t->eq('validate refuses a minimum of fifteen integer digits', $refusalOf($with(array('min_amount' => '100000000000000'))), NoHoldPayGroups::REFUSE_MINIMUM);
    $t->true('validate accepts a minimum of fourteen integer digits', NoHoldPayGroups::validate($with(array('min_amount' => '10000000000000')))['ok']);
    $t->null('validate normalises an absent minimum to null', NoHoldPayGroups::validate(array_diff_key($base, array('min_amount' => 1)))['group']['min_amount']);
    $t->null('validate normalises an empty minimum to null', NoHoldPayGroups::validate($with(array('min_amount' => '')))['group']['min_amount']);
    $t->eq('validate keeps a zero minimum as the string zero', NoHoldPayGroups::validate($with(array('min_amount' => 0)))['group']['min_amount'], '0');
    $t->eq('validate canonicalises a minimum written with trailing zeros', NoHoldPayGroups::validate($with(array('min_amount' => '10.500')))['group']['min_amount'], '10.5');

    $t->eq('validate refuses a sort order that is not a number', $refusalOf($with(array('sort_order' => 'first'))), NoHoldPayGroups::REFUSE_SORT_ORDER);
    $t->eq('validate refuses a sort order of eleven digits', $refusalOf($with(array('sort_order' => '99999999999'))), NoHoldPayGroups::REFUSE_SORT_ORDER);
    $t->eq('validate accepts a negative sort order', NoHoldPayGroups::validate($with(array('sort_order' => '-5')))['group']['sort_order'], -5);
    $t->eq('validate reads a sort order written as a string', NoHoldPayGroups::validate($with(array('sort_order' => '12')))['group']['sort_order'], 12);
    $t->eq('validate normalises an absent sort order to zero', NoHoldPayGroups::validate(array_diff_key($base, array('sort_order' => 1)))['group']['sort_order'], 0);

    // ------------------------------------------------------------------
    // The two names that must survive byte-identical
    //
    // Nothing in this layer strips or escapes merchant text. The store escapes
    // at the statement and the caller escapes at the HTML sink, and the one
    // sanitizer that must never touch these is the one that severed a whole
    // group set at the first angle bracket.
    // ------------------------------------------------------------------

    $angled = NoHoldPayGroups::validate($with(array('name' => 'Fast <30 min')));
    $t->true('a group named with an angle bracket validates', $angled['ok']);
    $t->eq('a group named with an angle bracket survives validate byte-identical', $angled['group']['name'], 'Fast <30 min');
    $t->eq('the angle-bracket name keeps its exact byte length', strlen($angled['group']['name']), 12);

    $quoted = NoHoldPayGroups::validate($with(array('name' => 'A<B & "C"')));
    $t->true('a group named with an ampersand and quotes validates', $quoted['ok']);
    $t->eq('a group named with an ampersand and quotes survives validate byte-identical', $quoted['group']['name'], 'A<B & "C"');
    $t->eq('the ampersand-and-quotes name keeps its exact byte length', strlen($quoted['group']['name']), 9);

    $angledRow = NoHoldPayGroups::resolve('fast', array($rowWith(array('name' => 'Fast <30 min'))));
    $t->eq('an angle-bracket name survives a round trip through resolve', $angledRow['name'], 'Fast <30 min');
    $quotedRow = NoHoldPayGroups::resolve('fast', array($rowWith(array('name' => 'A<B & "C"'))));
    $t->eq('an ampersand-and-quotes name survives a round trip through resolve', $quotedRow['name'], 'A<B & "C"');

    // ------------------------------------------------------------------
    // restrictOf - the legacy default, in both directions
    //
    // ABSENT MEANS RESTRICTED. Defaulting the other way would silently widen
    // every existing merchant's coin restriction the moment they upgrade, and
    // widening is the direction nobody notices: the checkout still works, it
    // just offers coins the merchant excluded.
    // ------------------------------------------------------------------

    $t->true('a group with no restrict key at all is restricted', NoHoldPayGroups::restrictOf(array('tokens_csv' => 'ETH:USDC')));
    $t->true('a group whose restrict key is null is restricted', NoHoldPayGroups::restrictOf(array('restrict' => null)));
    $t->true('a group whose restrict key is the string one is restricted', NoHoldPayGroups::restrictOf(array('restrict' => '1')));
    $t->true('a group whose restrict key is the integer one is restricted', NoHoldPayGroups::restrictOf(array('restrict' => 1)));
    $t->true('a group whose restrict key is boolean true is restricted', NoHoldPayGroups::restrictOf(array('restrict' => true)));
    $t->false('a group whose restrict key is boolean false is unrestricted', NoHoldPayGroups::restrictOf(array('restrict' => false)));
    $t->false('a group whose restrict key is the string zero is unrestricted', NoHoldPayGroups::restrictOf(array('restrict' => '0')));
    $t->false('a group whose restrict key is the integer zero is unrestricted', NoHoldPayGroups::restrictOf(array('restrict' => 0)));
    $t->true('validate carries an absent restrict key through as restricted', NoHoldPayGroups::validate(array_diff_key($base, array('restrict' => 1)))['group']['restrict']);
    $t->false('validate carries an explicit false restrict key through as unrestricted', NoHoldPayGroups::validate($with(array('restrict' => false)))['group']['restrict']);

    $t->true('validate carries an absent enabled key through as enabled', NoHoldPayGroups::validate(array_diff_key($base, array('enabled' => 1)))['group']['enabled']);
    $t->false('validate carries an explicit false enabled key through as disabled', NoHoldPayGroups::validate($with(array('enabled' => false)))['group']['enabled']);

    // ------------------------------------------------------------------
    // requestTokens - the whole point of the phase
    // ------------------------------------------------------------------

    $restricted = NoHoldPayGroups::requestTokens(array(
        'tokens_csv' => 'ETH:USDC,BASE:USDC,SOL:USDC',
        'default_token' => 'BASE:USDC',
        'restrict' => true,
    ));
    $t->eq('a restricted group sends its whole coin list', $restricted['accepted_tokens'], array('ETH:USDC', 'BASE:USDC', 'SOL:USDC'));
    $t->true('a restricted group sends the restriction flag', $restricted['restrict_to_accepted']);

    // The counter-intuitive half, and the one a sibling integration still
    // documents backwards. Without the flag the list stops being a filter and
    // only decides which coin the checkout OPENS on, resolved against the
    // platform's own catalogue order rather than the order of this array - so
    // sending the full list with the intended coin first does not open on it.
    $open = NoHoldPayGroups::requestTokens(array(
        'tokens_csv' => 'ETH:USDC,BASE:USDC,SOL:USDC',
        'default_token' => 'BASE:USDC',
        'restrict' => false,
    ));
    $t->eq('an unrestricted group sends its default coin alone', $open['accepted_tokens'], array('BASE:USDC'));
    $t->false('an unrestricted group never sends the restriction flag', $open['restrict_to_accepted']);

    $legacy = NoHoldPayGroups::requestTokens(array(
        'tokens_csv' => 'ETH:USDC,BASE:USDC',
        'default_token' => 'BASE:USDC',
    ));
    $t->eq('a group stored with no restrict key sends its whole list', $legacy['accepted_tokens'], array('ETH:USDC', 'BASE:USDC'));
    $t->true('a group stored with no restrict key sends the restriction flag', $legacy['restrict_to_accepted']);

    $noDefault = NoHoldPayGroups::requestTokens(array(
        'tokens_csv' => 'ETH:USDC,BASE:USDC',
        'restrict' => false,
    ));
    $t->eq('an unrestricted group with no default coin sends nothing', $noDefault['accepted_tokens'], array());
    $t->false('an unrestricted group with no default coin still sends no flag', $noDefault['restrict_to_accepted']);

    // Sending it anyway would open the checkout on a coin this group does not
    // contain. Saying nothing lets the platform open on its own default.
    $strayDefault = NoHoldPayGroups::requestTokens(array(
        'tokens_csv' => 'ETH:USDC,BASE:USDC',
        'default_token' => 'BTC:BTC',
        'restrict' => false,
    ));
    $t->eq('an unrestricted group whose default is outside its list sends nothing', $strayDefault['accepted_tokens'], array());

    // The flag with an empty set is refused by the platform, and that refusal
    // fails the whole create call rather than dropping the flag.
    $emptyRestricted = NoHoldPayGroups::requestTokens(array('tokens_csv' => '', 'restrict' => true));
    $t->eq('a group with no coins sends no coin list', $emptyRestricted['accepted_tokens'], array());
    $t->false('a group with no coins never sends the restriction flag even when restricted', $emptyRestricted['restrict_to_accepted']);

    $unreadable = NoHoldPayGroups::requestTokens(array('tokens' => null, 'restrict' => true));
    $t->false('a group whose coin list cannot be read sends no restriction flag', $unreadable['restrict_to_accepted']);

    // Lenient here, unlike validate: this reads a row that is already stored,
    // and dropping an unreadable pair narrows the set, which is the safe way to
    // be wrong.
    $mixed = NoHoldPayGroups::requestTokens(array(
        'tokens_csv' => 'ETH:USDC,not a pair,BASE:USDC',
        'restrict' => true,
    ));
    $t->eq('a stored coin list drops an unreadable pair rather than failing', $mixed['accepted_tokens'], array('ETH:USDC', 'BASE:USDC'));
    $t->true('a stored coin list that lost a pair still sends the restriction flag', $mixed['restrict_to_accepted']);

    $t->eq('requestTokens answers exactly the two keys the create call takes', array_keys($restricted), array('accepted_tokens', 'restrict_to_accepted'));
    $t->eq('requestTokens reads a coin list given under the submitted key too', NoHoldPayGroups::requestTokens(array('tokens' => array('ETH:USDC'), 'restrict' => true))['accepted_tokens'], array('ETH:USDC'));

    // ------------------------------------------------------------------
    // resolve - fails closed on every path
    //
    // null must reach the buyer as "this option is not available" and never as
    // "no restriction applies". A stale or tampered selector falling through to
    // an unrestricted checkout turns a UI bug into a policy bypass.
    // ------------------------------------------------------------------

    $t->null('resolve refuses a slug no row carries', NoHoldPayGroups::resolve('slow', array($row)));
    $t->null('resolve refuses a disabled group', NoHoldPayGroups::resolve('fast', array($rowWith(array('enabled' => '0')))));
    $t->null('resolve refuses a group disabled with an integer zero', NoHoldPayGroups::resolve('fast', array($rowWith(array('enabled' => 0)))));
    $t->null('resolve refuses a row with no enabled column at all', NoHoldPayGroups::resolve('fast', array(array_diff_key($row, array('enabled' => 1)))));
    $t->null('resolve refuses a row whose coin list is empty', NoHoldPayGroups::resolve('fast', array($rowWith(array('tokens_csv' => '')))));
    $t->null('resolve refuses a row whose coin list is entirely unreadable', NoHoldPayGroups::resolve('fast', array($rowWith(array('tokens_csv' => 'nonsense,more nonsense')))));
    $t->null('resolve refuses a row with no coin column at all', NoHoldPayGroups::resolve('fast', array(array_diff_key($row, array('tokens_csv' => 1)))));
    $t->null('resolve refuses a row whose name is empty', NoHoldPayGroups::resolve('fast', array($rowWith(array('name' => '')))));
    $t->null('resolve refuses a slug that is not a string', NoHoldPayGroups::resolve(array('fast'), array($row)));
    $t->null('resolve refuses a null slug', NoHoldPayGroups::resolve(null, array($row)));
    $t->null('resolve refuses a malformed slug before it looks at any row', NoHoldPayGroups::resolve('fast coins', array($row)));
    $t->null('resolve refuses a slug with a trailing newline', NoHoldPayGroups::resolve("fast\n", array($row)));
    $t->null('resolve refuses an empty group set', NoHoldPayGroups::resolve('fast', array()));
    $t->null('resolve steps over a row that is not an array', NoHoldPayGroups::resolve('fast', array('fast')));
    // The column's collation is case insensitive, so a lookup by slug can hand
    // back a row whose id differs in case. The slug in the form is copied from
    // the row, so a genuine selection always round trips exactly.
    $t->null('resolve refuses a slug that matches a row only case-insensitively', NoHoldPayGroups::resolve('FAST', array($row)));

    $resolved = NoHoldPayGroups::resolve('fast', array($row));
    $t->eq('resolve answers the group the slug names', $resolved['id_group'], 'fast');
    $t->eq('resolve reads the stored coin list', $resolved['tokens'], array('ETH:USDC', 'BASE:USDC'));
    $t->true('resolve reads a stored restriction flag of one as restricted', $resolved['restrict']);
    $t->eq('resolve canonicalises the stored minimum', $resolved['min_amount'], '10');
    $t->eq('resolve reads the stored sort order as an integer', $resolved['sort_order'], 5);
    $t->true('resolve reports the group it answers as enabled', $resolved['enabled']);
    // One group shape in the module, so no call site has to know which producer
    // it is holding.
    $t->eq('resolve and validate answer the same group shape', array_keys($resolved), array_keys(NoHoldPayGroups::validate($base)['group']));
    $t->true('a group stored with no restrict key resolves as restricted', NoHoldPayGroups::resolve('fast', array(array_diff_key($row, array('restrict' => 1))))['restrict']);
    $t->false('a group stored with a restriction flag of zero resolves as unrestricted', NoHoldPayGroups::resolve('fast', array($rowWith(array('restrict' => '0'))))['restrict']);

    // Repaired rather than refused: neither costs the merchant the coin set, and
    // a missing logo must not take a payment method off the checkout.
    $t->eq('resolve blanks a logo that is not an http URL', NoHoldPayGroups::resolve('fast', array($rowWith(array('logo_url' => 'javascript:alert(1)'))))['logo_url'], '');
    $t->eq('resolve blanks a default coin outside the stored list', NoHoldPayGroups::resolve('fast', array($rowWith(array('default_token' => 'BTC:BTC'))))['default_token'], '');
    $t->eq('resolve blanks a malformed default coin', NoHoldPayGroups::resolve('fast', array($rowWith(array('default_token' => 'nonsense'))))['default_token'], '');
    $t->eq('resolve clamps an unreadable sort order to zero', NoHoldPayGroups::resolve('fast', array($rowWith(array('sort_order' => 'first'))))['sort_order'], 0);
    $t->null('resolve reads a null stored minimum as no minimum', NoHoldPayGroups::resolve('fast', array($rowWith(array('min_amount' => null))))['min_amount']);

    // ------------------------------------------------------------------
    // catchAllEnabled - the polarity that decides whether a fresh install has
    // any crypto payment method at all
    // ------------------------------------------------------------------

    $t->true('an unwritten catch-all setting reads as on', NoHoldPayGroups::catchAllEnabled(false));
    $t->true('a null catch-all setting reads as on', NoHoldPayGroups::catchAllEnabled(null));
    $t->true('an empty catch-all setting reads as on', NoHoldPayGroups::catchAllEnabled(''));
    $t->false('a catch-all setting stored as the string zero reads as off', NoHoldPayGroups::catchAllEnabled('0'));
    $t->false('a catch-all setting stored as the integer zero reads as off', NoHoldPayGroups::catchAllEnabled(0));
    $t->true('a catch-all setting stored as the string one reads as on', NoHoldPayGroups::catchAllEnabled('1'));
    $t->true('a catch-all setting stored as boolean true reads as on', NoHoldPayGroups::catchAllEnabled(true));

    // ------------------------------------------------------------------
    // offerable
    // ------------------------------------------------------------------

    // The case that decides the merchant's first experience. PrestaShop drops
    // any module whose payment options are empty, with no error anywhere, so a
    // fresh install with no groups and no catch-all has no crypto method and
    // nothing saying why.
    $fresh = NoHoldPayGroups::offerable(array(), false, '100');
    $t->eq('a shop with no groups still offers one option', count($fresh), 1);
    $t->eq('the option a shop with no groups offers is the catch-all', $fresh[0]['kind'], NoHoldPayGroups::KIND_CATCH_ALL);
    $t->eq('the catch-all posts an empty slug', $fresh[0]['slug'], '');
    $t->null('the catch-all carries no group to authorize against', $fresh[0]['group']);
    $t->eq('the catch-all carries no name of its own, because its label is translated', $fresh[0]['name'], '');

    $t->eq('a shop with no groups and the catch-all off offers nothing', NoHoldPayGroups::offerable(array(), '0', '100'), array());

    $second = $rowWith(array('id_group' => 'stable', 'name' => 'Stablecoins', 'sort_order' => '9'));
    $two = NoHoldPayGroups::offerable(array($row, $second), true, '100');
    $t->eq('two groups and the catch-all make three options', count($two), 3);
    $t->eq('the first option is the first group', $two[0]['slug'], 'fast');
    $t->eq('the second option is the second group', $two[1]['slug'], 'stable');
    $t->eq('the catch-all comes last, after the curated groups', $two[2]['kind'], NoHoldPayGroups::KIND_CATCH_ALL);
    $t->eq('a group option is marked as a group', $two[0]['kind'], NoHoldPayGroups::KIND_GROUP);
    $t->eq('a group option carries the group it authorizes against', $two[0]['group']['id_group'], 'fast');
    $t->eq('a group option carries its merchant name for the render loop', $two[1]['name'], 'Stablecoins');
    $t->eq('every option carries the same keys', array_keys($two[0]), array_keys($two[2]));

    // Input order is preserved rather than re-sorted here. The store already
    // orders, and PHP's sort was not stable until 8.0 - so on the oldest PHP
    // this module supports, two groups sharing a sort order would swap places
    // between requests and a payment option would move under the buyer's
    // cursor.
    $ordered = NoHoldPayGroups::offerable(array($second, $row), '0', '100');
    $t->eq('offerable preserves the order it was given rather than re-sorting', $ordered[0]['slug'], 'stable');
    $t->eq('offerable does not promote a lower sort order it was handed second', $ordered[1]['slug'], 'fast');

    $t->eq('a group whose minimum the cart misses is dropped', count(NoHoldPayGroups::offerable(array($row), '0', '9.99')), 0);
    $t->eq('a group whose minimum the cart meets exactly is kept', count(NoHoldPayGroups::offerable(array($row), '0', '10')), 1);
    $t->eq('a group whose minimum the cart clears is kept', count(NoHoldPayGroups::offerable(array($row), '0', '10.01')), 1);
    $t->eq('a group with no minimum is kept whatever the cart holds', count(NoHoldPayGroups::offerable(array($rowWith(array('min_amount' => null))), '0', '0.01')), 1);
    // The floor is a merchant preference about which carts see a method and not
    // a safety gate, so an unreadable one is no floor, matching what the
    // shop-wide floor does and what the configuration page says it does.
    $t->eq('a group whose minimum cannot be read is kept', count(NoHoldPayGroups::offerable(array($rowWith(array('min_amount' => 'ten'))), '0', '1')), 1);
    $t->eq('a group with no minimum survives beside one the cart missed', count(NoHoldPayGroups::offerable(array($row, $rowWith(array('id_group' => 'stable', 'min_amount' => null))), '0', '5')), 1);

    // Skipped, never substituted. Turning an unreadable group into the catch-all
    // would be exactly the widening this layer exists to prevent.
    $withBroken = NoHoldPayGroups::offerable(array($rowWith(array('tokens_csv' => '')), $second), '0', '100');
    $t->eq('an unreadable group is skipped rather than offered', count($withBroken), 1);
    $t->eq('an unreadable group is not substituted by the catch-all', $withBroken[0]['slug'], 'stable');
    $t->eq('a disabled group is not offered', count(NoHoldPayGroups::offerable(array($rowWith(array('enabled' => '0'))), '0', '100')), 0);
    $t->eq('a non-array row is stepped over', count(NoHoldPayGroups::offerable(array('fast', $second), '0', '100')), 1);

    // ------------------------------------------------------------------
    // isSlug
    // ------------------------------------------------------------------

    $t->true('isSlug accepts a well-formed slug', NoHoldPayGroups::isSlug('fast-2_b'));
    $t->false('isSlug refuses an empty string', NoHoldPayGroups::isSlug(''));
    $t->false('isSlug refuses a non-string', NoHoldPayGroups::isSlug(7));
    $t->false('isSlug refuses a slug of 33 bytes', NoHoldPayGroups::isSlug(str_repeat('a', 33)));

    // ------------------------------------------------------------------
    // Persistence
    // ------------------------------------------------------------------

    $store = new NoHoldPayGroupsFakeStore();
    $store->rows = array($row, $second);
    $t->eq('loadRows hands back the rows the store answered', count(NoHoldPayGroups::loadRows($store, 1, false)), 2);
    $t->eq('loadRows asks the store for the shop it was given', $store->asked[0][1], 1);
    $t->false('loadRows asks for every row when it was not told enabled only', $store->asked[0][2]);
    NoHoldPayGroups::loadRows($store, 1, true);
    $t->true('loadRows asks for enabled rows only when it was told to', $store->asked[1][2]);
    // Raw and unfiltered on purpose: the builder screen has to show a group that
    // is disabled or misconfigured, because that is the screen it gets fixed on.
    $store->rows = array($rowWith(array('enabled' => '0')));
    $t->eq('loadRows keeps a disabled row, because that is the row the merchant fixes', count(NoHoldPayGroups::loadRows($store, 1, false)), 1);

    $store->rawAnswer = 'not a list';
    $t->eq('loadRows answers an empty list when the store answers something else', NoHoldPayGroups::loadRows($store, 1, false), array());
    $store->rawAnswer = null;

    $store->rows = array($row, $second);
    $offered = NoHoldPayGroups::loadOfferable($store, 1, '0', '100');
    $t->eq('loadOfferable offers the enabled groups it read', count($offered), 2);
    $t->true('loadOfferable reads enabled rows only', $store->asked[count($store->asked) - 1][2]);

    // A read that failed must never be handed on as an empty group set, because
    // a caller that then fell back to the catch-all would turn one failed read
    // into an unrestricted checkout for every restricted group on the shop.
    $failing = new NoHoldPayGroupsFakeStore();
    $failing->throwOn = 'groupsForShop';
    $threw = false;
    try {
        NoHoldPayGroups::loadRows($failing, 1, true);
    } catch (\Throwable $e) {
        $threw = $e instanceof NoHoldPayStoreException;
    }
    $t->true('a store fault escapes loadRows rather than reading as no groups', $threw);

    $finder = new NoHoldPayGroupsFakeStore();
    $finder->found = $row;
    $t->eq('find resolves the row the store answered', NoHoldPayGroups::find($finder, 1, 'fast')['id_group'], 'fast');
    $t->eq('find asks the store with the shop and the slug', $finder->asked[0], array('findGroup', 1, 'fast'));

    $unshaped = new NoHoldPayGroupsFakeStore();
    $unshaped->found = $row;
    $t->null('find refuses a malformed slug', NoHoldPayGroups::find($unshaped, 1, 'fast coins'));
    $t->eq('find refuses a malformed slug before it costs a statement', count($unshaped->asked), 0);

    $missing = new NoHoldPayGroupsFakeStore();
    $missing->found = null;
    $t->null('find answers nothing when the store found no row', NoHoldPayGroups::find($missing, 1, 'fast'));

    $disabled = new NoHoldPayGroupsFakeStore();
    $disabled->found = $rowWith(array('enabled' => '0'));
    $t->null('find fails closed on a disabled row the store still returned', NoHoldPayGroups::find($disabled, 1, 'fast'));

    $writer = new NoHoldPayGroupsFakeStore();
    $saved = NoHoldPayGroups::save($writer, 1, $base);
    $t->true('save reports the group it accepted', $saved['ok']);
    $t->eq('save writes exactly one row', count($writer->saved), 1);
    $t->eq('save hands the store the normalised group', $writer->saved[0][1]['tokens_csv'], 'ETH:USDC,BASE:USDC,SOL:USDC');
    $t->eq('save hands the store the shop it was given', $writer->saved[0][0], 1);

    $refuser = new NoHoldPayGroupsFakeStore();
    $refused = NoHoldPayGroups::save($refuser, 1, $with(array('tokens' => '')));
    $t->eq('save reports the refusal unchanged', $refused['refusal'], NoHoldPayGroups::REFUSE_TOKENS_EMPTY);
    $t->eq('save writes nothing when it refuses', count($refuser->saved), 0);

    $remover = new NoHoldPayGroupsFakeStore();
    $t->true('remove deletes a well-formed slug', NoHoldPayGroups::remove($remover, 1, 'fast'));
    $t->eq('remove hands the store the shop and the slug', $remover->deleted[0], array(1, 'fast'));
    $t->false('remove refuses a malformed slug', NoHoldPayGroups::remove($remover, 1, 'fast coins'));
    $t->eq('remove deletes nothing when it refuses a slug', count($remover->deleted), 1);

    // A wiring mistake becomes a clear refusal at the call rather than a fatal
    // in the middle of a write.
    $notAnObject = false;
    try {
        NoHoldPayGroups::loadRows('store', 1, true);
    } catch (\Throwable $e) {
        $notAnObject = $e instanceof NoHoldPayGroupsException;
    }
    $t->true('a store that is not an object is refused at the call', $notAnObject);

    $wrongShape = false;
    try {
        NoHoldPayGroups::save(new NoHoldPayGroupsStranger(), 1, $base);
    } catch (\Throwable $e) {
        $wrongShape = $e instanceof NoHoldPayGroupsException;
    }
    $t->true('a store missing the method it will be asked for is refused at the call', $wrongShape);

    // ------------------------------------------------------------------
    // The failure a controller records when a selector names nothing
    // ------------------------------------------------------------------

    $t->eq('the unresolved-selector failure has a stable value', NoHoldPayGroups::UNRESOLVED, 'NHP_GROUP_UNRESOLVED');
    $t->true('the unresolved-selector failure fits the column that stores it', strlen(NoHoldPayGroups::UNRESOLVED) <= NoHoldPayStore::LEN_FAILURE);
};
