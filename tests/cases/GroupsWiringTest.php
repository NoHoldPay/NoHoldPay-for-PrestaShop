<?php
/**
 * Layer-1 cases for the wiring that turns coin groups into payment options.
 *
 * The group layer itself is exercised next door. What is checked HERE is the
 * join between it and the three things that use it, none of which can be loaded
 * without a shop: the checkout hook, the redirect controller and the
 * configuration page.
 *
 * So the file has two halves. The first exercises the exact calls those three
 * make, with the exact arguments they pass - because the arguments are where
 * this wiring goes wrong. Handing the catch-all setting a boolean false rather
 * than the string zero appends an ungrouped option to a list that is only being
 * counted, and the count then says a shop offers one more group than it has.
 * The second half READS the two files, because the properties left in them are
 * about ORDER and about which layer a value came from, and no runtime assertion
 * reachable from here can see either.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

/**
 * The create-payment body the redirect controller builds for one selection.
 *
 * The two lines this stands in for are the whole contract between the group
 * layer and the payload builder: one answers accepted_tokens and
 * restrict_to_accepted, the other reads accepted_tokens and restrict. The
 * source assertions at the bottom of this file pin that the controller spells
 * them the same way.
 *
 * @param array|null $group the resolved group, null for the ungrouped option
 *
 * @return array
 */
function nhpGroupWiringPayload($group)
{
    $wanted = $group === null
        ? array('accepted_tokens' => array(), 'restrict_to_accepted' => false)
        : NoHoldPayGroups::requestTokens($group);

    return NoHoldPayCheckout::buildPayload(array(
        'amount' => '49.99',
        'currency' => 'EUR',
        'order_id' => 'ps-a1b2c3d4-42',
        'accepted_tokens' => $wanted['accepted_tokens'],
        'restrict' => $wanted['restrict_to_accepted'],
    ));
}

/**
 * The self-check facts a shop with working coin groups reports.
 *
 * @param array $over
 *
 * @return array
 */
function nhpGroupWiringFacts(array $over = array())
{
    return array_merge(
        array(
            'groups_readable' => true,
            'groups_total' => 2,
            'groups_offerable' => 2,
            'groups_broken' => array(),
            'catch_all' => true,
        ),
        $over
    );
}

/**
 * The coin_groups verdict for one set of facts.
 *
 * @param array $facts
 *
 * @return string
 */
function nhpGroupWiringVerdict(array $facts)
{
    foreach (NoHoldPaySelfCheck::run($facts) as $check) {
        if ($check['id'] === 'coin_groups') {
            return $check['status'];
        }
    }

    return '';
}

/**
 * The coin_groups sentence for one set of facts.
 *
 * @param array $facts
 *
 * @return string
 */
function nhpGroupWiringDetail(array $facts)
{
    foreach (NoHoldPaySelfCheck::run($facts) as $check) {
        if ($check['id'] === 'coin_groups') {
            return $check['detail'];
        }
    }

    return '';
}

return function ($t) {
    // ------------------------------------------------------------------
    // Fixtures - rows exactly as the database hands them back
    // ------------------------------------------------------------------

    $row = array(
        'id_nhp_group' => '1',
        'id_shop' => '1',
        'id_group' => 'fast',
        'name' => 'Fast coins',
        'description' => 'Usually confirmed within minutes.',
        'logo_url' => '',
        'default_token' => 'ETH:USDC',
        'tokens_csv' => 'ETH:USDC,BASE:USDC',
        'min_amount' => null,
        'restrict' => '1',
        'enabled' => '1',
        'sort_order' => '0',
    );

    $rowWith = function (array $changes) use ($row) {
        return array_merge($row, $changes);
    };

    $floored = $rowWith(array(
        'id_group' => 'big',
        'name' => 'Large orders only',
        'min_amount' => '250.000000',
        'sort_order' => '1',
    ));

    // ------------------------------------------------------------------
    // The configuration page counts groups with the arguments it actually uses
    //
    // The panel has no cart and is not asking which groups THIS buyer sees. It
    // is asking which groups exist and can be shown at all, so it hands over no
    // cart total and the stored form of a switched-off catch-all.
    // ------------------------------------------------------------------

    $counted = NoHoldPayGroups::offerable(array($row, $floored), '0', null);

    $t->eq('the panel count carries no ungrouped entry', count($counted), 2);
    $t->eq('the panel count keeps the stored order', $counted[0]['slug'], 'fast');
    $t->eq(
        'the panel count includes a group carrying its own floor',
        $counted[1]['slug'],
        'big'
    );

    // The reason the panel passes the string zero and not false. The setting is
    // read as ON unless it was actually stored off, so a boolean false - which
    // is what an unwritten setting reads as - means ON here too, and a count
    // asked that way reports one more option than the shop has groups.
    $withCatchAll = NoHoldPayGroups::offerable(array($row, $floored), false, null);
    $t->eq('a boolean false catch-all would append an ungrouped entry', count($withCatchAll), 3);
    $t->eq(
        'and that entry is the one the panel must not count',
        $withCatchAll[2]['kind'],
        NoHoldPayGroups::KIND_CATCH_ALL
    );

    // The other half of the panel's argument list. A total it cannot read
    // applies no floor, which is exactly the question a page with no cart can
    // ask: every group a cart above every floor would be shown.
    $t->false(
        'an unreadable cart total is under no floor at all',
        NoHoldPayCheckout::belowMinimum(null, '250')
    );
    $t->true(
        'and a real total under the floor still is',
        NoHoldPayCheckout::belowMinimum('10', '250')
    );

    // The store answers which rows are switched on with a WHERE clause, and the
    // group layer refuses a switched-off row on its own. The panel relies on the
    // two agreeing, so a row that reached it switched off must not be counted.
    $t->eq(
        'a switched-off row is not counted even when it is handed over',
        count(NoHoldPayGroups::offerable(array($rowWith(array('enabled' => '0'))), '0', null)),
        0
    );

    // A row that is switched on and cannot be read is what the panel reports as
    // switched on but not shown, and what the self-check names.
    $t->eq(
        'a switched-on row with no usable coin is not counted either',
        count(NoHoldPayGroups::offerable(array($rowWith(array('tokens_csv' => 'nonsense'))), '0', null)),
        0
    );

    // ------------------------------------------------------------------
    // The checkout hook offers one option per entry, and the ungrouped one last
    // ------------------------------------------------------------------

    $offered = NoHoldPayGroups::offerable(array($row, $floored), '1', '1000');
    $t->eq('two groups and the ungrouped option are three options', count($offered), 3);
    $t->eq('the ungrouped option comes last', $offered[2]['kind'], NoHoldPayGroups::KIND_CATCH_ALL);
    $t->eq('a group option posts its own slug', $offered[0]['slug'], 'fast');
    $t->eq('the ungrouped option posts an empty slug', $offered[2]['slug'], '');

    // A cart under a group's own floor loses that group and keeps the rest,
    // which is what makes a per-group minimum different from the shop's own.
    $small = NoHoldPayGroups::offerable(array($row, $floored), '1', '20');
    $t->eq('a cart under one floor still sees the other options', count($small), 2);
    $t->eq('and the group it lost is the floored one', $small[0]['slug'], 'fast');

    // Every group off, ungrouped option off: NO option at all, which is the one
    // configuration that leaves a shop with no crypto method and nothing saying
    // why. The hook has to answer with an empty list rather than invent one.
    $t->eq(
        'every group off with the ungrouped option off offers nothing',
        NoHoldPayGroups::offerable(array($rowWith(array('enabled' => '0'))), '0', '1000'),
        array()
    );

    // ------------------------------------------------------------------
    // What each selection puts on the wire
    //
    // The subtle one is the unrestricted group. Without the restriction flag the
    // coin list stops being a filter and only decides which coin the checkout
    // opens on, so an unrestricted group sends its default coin ALONE. Sending
    // the whole list would not open the checkout on the intended coin - the
    // platform resolves that against its own catalogue order - and would read
    // like a restriction that is not being applied.
    // ------------------------------------------------------------------

    $restricted = NoHoldPayGroups::resolve('fast', array($row));
    $payload = nhpGroupWiringPayload($restricted);

    $t->eq(
        'a restricted group sends every coin it holds',
        $payload['accepted_tokens'],
        array('ETH:USDC', 'BASE:USDC')
    );
    $t->true(
        'and sends the restriction flag with them',
        isset($payload['restrict_to_accepted']) && $payload['restrict_to_accepted'] === true
    );

    $open = NoHoldPayGroups::resolve('fast', array($rowWith(array('restrict' => '0'))));
    $payload = nhpGroupWiringPayload($open);

    $t->eq(
        'an unrestricted group sends its default coin alone',
        $payload['accepted_tokens'],
        array('ETH:USDC')
    );
    $t->false(
        'and never sends the restriction flag',
        array_key_exists('restrict_to_accepted', $payload)
    );

    $openNoDefault = NoHoldPayGroups::resolve(
        'fast',
        array($rowWith(array('restrict' => '0', 'default_token' => '')))
    );
    $payload = nhpGroupWiringPayload($openNoDefault);

    $t->false(
        'an unrestricted group with no default coin sends no coin list',
        array_key_exists('accepted_tokens', $payload)
    );
    $t->false(
        'and no restriction flag either',
        array_key_exists('restrict_to_accepted', $payload)
    );

    // The flag is never sent beside an empty list. The platform refuses that
    // combination and the refusal fails the whole create call, so an empty list
    // would mean no payment at all rather than a wider one.
    $payload = nhpGroupWiringPayload(null);
    $t->false(
        'the ungrouped option sends no coin list',
        array_key_exists('accepted_tokens', $payload)
    );
    $t->false(
        'the ungrouped option sends no restriction flag',
        array_key_exists('restrict_to_accepted', $payload)
    );

    // ------------------------------------------------------------------
    // The setting behind the ungrouped option
    // ------------------------------------------------------------------

    $t->true(
        'the ungrouped option is a per-shop setting',
        in_array(NoHoldPaySettings::KEY_CATCH_ALL, NoHoldPaySettings::shopKeys(), true)
    );
    $defaults = NoHoldPaySettings::defaults();
    $t->true(
        'it is seeded at install',
        array_key_exists(NoHoldPaySettings::KEY_CATCH_ALL, $defaults)
    );
    $t->eq('and it is seeded on', $defaults[NoHoldPaySettings::KEY_CATCH_ALL], '1');
    $t->false(
        'it is not a credential, so an uninstall keeps it',
        in_array(NoHoldPaySettings::KEY_CATCH_ALL, NoHoldPaySettings::credentialKeys(), true)
    );
    // The switch is drawn from the same reader the checkout uses. A cast would
    // draw it OFF on every shop that has never saved this page, while the shop
    // is in fact offering the option.
    $t->true(
        'an unwritten setting draws the switch on',
        NoHoldPayGroups::catchAllEnabled(false)
    );

    // ------------------------------------------------------------------
    // The self-check names each reason separately
    // ------------------------------------------------------------------

    $t->eq(
        'a shop with working groups passes',
        nhpGroupWiringVerdict(nhpGroupWiringFacts()),
        NoHoldPaySelfCheck::PASS
    );
    // A fresh install: no groups, ungrouped option on. Healthy, and a merchant
    // told to fix this on day one stops reading the panel.
    $t->eq(
        'a shop with no groups at all passes',
        nhpGroupWiringVerdict(nhpGroupWiringFacts(array('groups_total' => 0, 'groups_offerable' => 0))),
        NoHoldPaySelfCheck::PASS
    );
    // The one that stops payments outright.
    $t->eq(
        'no offerable group and no ungrouped option fails',
        nhpGroupWiringVerdict(nhpGroupWiringFacts(array('groups_offerable' => 0, 'catch_all' => false))),
        NoHoldPaySelfCheck::FAIL
    );
    $t->eq(
        'every group switched off with the ungrouped option on is worth reviewing',
        nhpGroupWiringVerdict(nhpGroupWiringFacts(array('groups_offerable' => 0))),
        NoHoldPaySelfCheck::WARN
    );
    $t->eq(
        'a group that cannot be shown is worth reviewing',
        nhpGroupWiringVerdict(nhpGroupWiringFacts(array(
            'groups_offerable' => 1,
            'groups_broken' => array('Stablecoins'),
        ))),
        NoHoldPaySelfCheck::WARN
    );
    // A read that FAILED is not a shop with no groups. The two answers send a
    // merchant looking in opposite directions.
    $t->eq(
        'an unreadable group table fails closed',
        nhpGroupWiringVerdict(nhpGroupWiringFacts(array('groups_readable' => false))),
        NoHoldPaySelfCheck::FAIL
    );
    $t->eq(
        'a blind run cannot report on the groups',
        nhpGroupWiringVerdict(array()),
        NoHoldPaySelfCheck::FAIL
    );

    // The sentence names the group the merchant has to go and fix, because a
    // count alone leaves them opening every group to find it.
    $named = nhpGroupWiringDetail(nhpGroupWiringFacts(array(
        'groups_offerable' => 1,
        'groups_broken' => array('Stablecoins'),
    )));
    $t->true('the sentence names the group that cannot be shown', strpos($named, 'Stablecoins') !== false);

    // A label the caller could not gather is dropped rather than rendered.
    $t->eq(
        'a broken list of the wrong shape is ignored',
        nhpGroupWiringVerdict(nhpGroupWiringFacts(array('groups_broken' => 'Stablecoins'))),
        NoHoldPaySelfCheck::PASS
    );

    // Whether the ungrouped option is on changes what the merchant is told to
    // do next, so it has to be in the sentence either way.
    $on = nhpGroupWiringDetail(nhpGroupWiringFacts());
    $off = nhpGroupWiringDetail(nhpGroupWiringFacts(array('catch_all' => false)));
    $t->true('the sentence says the ungrouped option is on', strpos($on, 'ungrouped option is on') !== false);
    $t->true('the sentence says the ungrouped option is off', strpos($off, 'ungrouped option is off') !== false);

    // ------------------------------------------------------------------
    // The wiring that cannot be loaded, read as source
    //
    // Every property below is about ORDER, or about which layer a value came
    // from. Neither is visible to anything that can be called from here, and
    // both are the kind of mistake that leaves a working checkout selling the
    // wrong coins.
    // ------------------------------------------------------------------

    $moduleFile = dirname(dirname(__DIR__)) . '/noholdpay/noholdpay.php';
    $redirectFile = dirname(dirname(__DIR__)) . '/noholdpay/controllers/front/redirect.php';
    $module = is_file($moduleFile) ? (string) file_get_contents($moduleFile) : '';
    $redirect = is_file($redirectFile) ? (string) file_get_contents($redirectFile) : '';

    $t->true('the module file was read', $module !== '');
    $t->true('the redirect controller was read', $redirect !== '');

    // The group layer is loaded by the shop and not only by this suite. The
    // suite's bootstrap globs the library directory, so a file it never requires
    // is exercised by every case here while being undefined in a real shop - and
    // because the checkout hook catches everything, the symptom is a payment
    // method that quietly stops being offered.
    $t->true(
        'the module loads the group layer',
        strpos($module, "require_once __DIR__ . '/lib/Groups.php'") !== false
    );

    // The hook asks the group layer which options to offer. Reading the table
    // itself would be a second copy of the rule that decides which coins a shop
    // sells.
    $t->true(
        'the checkout hook asks the group layer for its options',
        strpos($module, 'NoHoldPayGroups::loadOfferable(') !== false
    );

    // One builder, so the four escaping answers are decided once.
    //
    // Counted over CODE lines only. The file header explains at length why the
    // one namespaced core class this module touches is imported rather than
    // written out at the call site, and a gate that failed on its own reasoning
    // is one everybody learns to scroll past.
    $codeLines = function ($source, $needle) {
        $found = 0;
        foreach (explode("\n", $source) as $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '' || strpos($trimmed, '*') === 0 || strpos($trimmed, '//') === 0
                || strpos($trimmed, '/*') === 0) {
                continue;
            }
            $found += substr_count($line, $needle);
        }

        return $found;
    };

    $t->eq(
        'exactly one place builds a payment option',
        $codeLines($module, 'new PaymentOption()'),
        1
    );

    // The call to action is passed through UNESCAPED and the additional
    // information is escaped, because the theme escapes the first and prints the
    // second with nofilter. Swapping them is either a hole or a group name
    // rendered as visible markup on the buyer's checkout.
    $t->true(
        'the merchant description is escaped before it reaches the free-HTML field',
        strpos($module, '$this->escapeHtml($description)') !== false
    );
    $t->false(
        'and the call to action is not escaped a second time',
        strpos($module, 'setCallToActionText($this->escapeHtml') !== false
    );

    // Every option carries the selector, including the ungrouped one. An option
    // that carried no field at all would make stripping the field
    // indistinguishable from choosing that option.
    $t->eq(
        'exactly one place sets the option inputs',
        substr_count($module, '$option->setInputs('),
        1
    );
    $t->true(
        'and the input it sets is the group selector',
        strpos($module, "'name' => self::GROUP_FIELD") !== false
    );

    // Every refusal the validator can answer has a sentence naming the field.
    // A refusal with no sentence falls back to a generic one, which tells the
    // merchant a group was refused and nothing about why.
    $refusals = array();
    $reflected = new ReflectionClass('NoHoldPayGroups');
    foreach ($reflected->getConstants() as $name => $value) {
        if (strpos($name, 'REFUSE_') === 0 && $value !== NoHoldPayGroups::REFUSE_NONE) {
            $refusals[] = $name;
        }
    }
    $t->true('the validator declares refusals to report', count($refusals) > 5);
    foreach ($refusals as $name) {
        $t->true(
            'the configuration page has a sentence for ' . $name,
            strpos($module, 'NoHoldPayGroups::' . $name . ' =>') !== false
        );
    }

    // ------------------------------------------------------------------
    // The redirect controller
    // ------------------------------------------------------------------

    // The slug is resolved against the DATABASE, scoped to the cart's shop.
    $t->true(
        'the posted slug is re-read from the store',
        strpos($redirect, 'NoHoldPayGroups::find($this->store(), (int) $cart->id_shop, $posted)') !== false
    );
    // And never against a list this controller assembled, which would authorize
    // against whatever that list happened to contain.
    $t->true(
        'the controller never resolves a slug against its own list',
        strpos($redirect, 'NoHoldPayGroups::resolve(') === false
    );

    // An unresolved selector refuses the checkout. Falling through would offer
    // every coin the API key allows.
    $selectAt = strpos($redirect, '$selection = $this->selectGroup($cart);');
    $refuseAt = strpos($redirect, 'if ($selection === null) {');
    $t->true(
        'an unresolved selector refuses immediately after it is read',
        $selectAt !== false && $refuseAt !== false && $refuseAt > $selectAt
    );
    $t->true(
        'and the refusal is recorded under the unresolved marker',
        strpos($redirect, 'NoHoldPayGroups::UNRESOLVED') !== false
    );

    // The ungrouped option is honoured only while the shop offers it.
    $t->true(
        'an empty selector is checked against the shop setting',
        strpos($redirect, 'NoHoldPayGroups::catchAllEnabled(') !== false
    );

    // And against the setting of the SAME shop the group rows come from. The
    // checkout step and this controller each read it once, so a controller
    // reading the ambient shop while the step read the cart's would refuse a
    // buyer the step had just offered the option to, with nothing on screen
    // saying why - and in the other direction it would authorize an
    // unrestricted checkout on a shop whose merchant switched it off.
    //
    // The controller reads it through the ONE shop-scoped reader it resolves
    // once per request, so what is pinned here is that the key goes through
    // that reader and that the reader is anchored on the cart's own shop. The
    // scoping used to be spelled out at this one call site, which is exactly
    // how the credential reads next to it ended up ambient while this one was
    // not - the rule was applied per call site instead of once.
    $t->true(
        'the ungrouped setting is read through the shop-scoped reader',
        strpos($redirect, '$this->shopConfig(NoHoldPaySettings::KEY_CATCH_ALL)') !== false
    );

    // The coin list on the wire comes from the group layer, and the two keys it
    // answers are wired to the two keys the payload builder reads. A rename on
    // either side is silent: the payload simply carries no restriction.
    $t->true(
        'the coin list comes from the group layer',
        strpos($redirect, 'NoHoldPayGroups::requestTokens($selection[\'group\'])') !== false
    );
    $t->true(
        'the coin list is wired to the payload field that carries it',
        strpos($redirect, "'accepted_tokens' => \$wanted['accepted_tokens']") !== false
    );
    $t->true(
        'the restriction flag is wired to the payload field that carries it',
        strpos($redirect, "'restrict' => \$wanted['restrict_to_accepted']") !== false
    );

    // The group's own floor is re-asked here. The payment step is a form, and a
    // form can be posted after the option behind it stopped being offered.
    $t->true(
        'the group floor is re-checked before the cart is locked',
        strpos($redirect, "\$selection['group']['min_amount']") !== false
    );

    // The row records which group minted the payment, and it is written BEFORE
    // the call that sends the coin list - the same ordering the reference has,
    // and for the same reason.
    $recordAt = strpos($redirect, "'id_group' => \$selection['slug'] === '' ? null : \$selection['slug'],");
    $createAt = strpos($redirect, '$api->createPayment($payload);');
    $t->true(
        'the group is recorded on the row before the create call',
        $recordAt !== false && $createAt !== false && $createAt > $recordAt
    );

    // Comment lines are dropped before anything below is measured. Every
    // assertion from here on is about ORDER or about a call being present, and a
    // docblock that quotes the code it explains would satisfy either one - which
    // is the one way a source assertion passes while the code it claims to pin
    // has been taken out.
    $codeOnly = function ($source) {
        $kept = array();

        foreach (explode("\n", $source) as $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '' || strpos($trimmed, '*') === 0 || strpos($trimmed, '//') === 0
                || strpos($trimmed, '/*') === 0) {
                continue;
            }
            $kept[] = $line;
        }

        return implode("\n", $kept);
    };

    $moduleCode = $codeOnly($module);
    $redirectCode = $codeOnly($redirect);

    // ------------------------------------------------------------------
    // Every setting the buyer path reads is read for the CART's shop
    //
    // The ungrouped setting was already read that way and the credentials
    // beside it were not, which is the shape this whole section exists to stop:
    // the rule was applied per call site instead of once, so it held at the
    // site somebody had thought about and nowhere else.
    //
    // What that costs is not cosmetic. A shop group can share carts, so a buyer
    // can complete on one shop a cart created on another. Core forces the
    // PrestaShop order onto the CART's shop and this module stamps its row with
    // the same id, so an ambient credential read mints the payment on a SIBLING
    // shop's NoHoldPay account while the row and the order sit on the cart's -
    // and the notification then asks an account about a payment it never held,
    // which answers not-found and leaves a paid order uncredited.
    // ------------------------------------------------------------------

    $t->true(
        'the redirect controller resolves the shop from the cart it is checking out',
        strpos($redirectCode, '$this->idShop = (int) $cart->id_shop;') !== false
    );
    $t->true(
        'and its one reader asks the configuration for that shop',
        strpos($redirectCode, 'Configuration::get($key, null, null, $this->idShop)') !== false
    );

    // THE RULE, and not one call site of it. The reader takes a key and nothing
    // else, so a call site cannot pass the wrong shop - the way it goes wrong
    // instead is a NEW read written the old way, straight to the configuration
    // reader with no shop at all. That is what this looks for. The install
    // token is deliberately not caught: it is read and written through the
    // GLOBAL value reader, because one token has to cover every shop of an
    // install or two shops sharing an API key would adopt each other's
    // payments.
    $ambient = array();
    if (preg_match_all(
        '/Configuration::get\(\s*(NoHoldPaySettings::[A-Za-z_]+|\'[A-Za-z_]+\')\s*\)/',
        $redirectCode,
        $found
    )) {
        $ambient = $found[0];
    }
    $t->eq('no setting in the redirect controller is read for the ambient shop', $ambient, array());

    // The endpoint goes through the settings layer's own reader on the way to
    // the client, which is what every OTHER reader of that key already does.
    // The two rules are not the same: the client accepts plain http to any
    // host, the settings layer allows it only to a host that is not public. A
    // stored endpoint that is a mistyped plain-http address is meant to be
    // ignored in favour of the shipped one, the self-check panel tells the
    // merchant in so many words that it IS ignored, and this is the one path
    // that mints payments and therefore sends the live key most often.
    $t->true(
        'the redirect controller normalises the endpoint before it builds a client',
        strpos(
            $redirectCode,
            'NoHoldPaySettings::normaliseApiBase($this->shopConfig(NoHoldPaySettings::KEY_API_BASE))'
        ) !== false
    );

    // The checkout hook gathers the same three facts for the same cart, and it
    // has to agree with the controller: a method offered against one shop's key
    // and then minted against another's is the same fault seen from the other
    // end.
    $factsAt = strpos($moduleCode, 'private function offerFacts(');
    $factsEnd = $factsAt === false ? false : strpos($moduleCode, "\n    }", $factsAt);
    $facts = $factsAt !== false && $factsEnd !== false
        ? substr($moduleCode, $factsAt, $factsEnd - $factsAt)
        : '';

    $t->true('the availability facts were found', $facts !== '');
    $t->true(
        'the hook resolves the cart own shop for those facts',
        strpos($facts, '$idShop = (int) $cart->id_shop;') !== false
    );
    foreach (array('KEY_API_KEY', 'KEY_WEBHOOK_SECRET', 'KEY_MINIMUM_TOTAL') as $key) {
        $t->true(
            'the hook reads ' . $key . ' for that shop',
            strpos($facts, 'NoHoldPaySettings::' . $key . ', $idShop)') !== false
        );
    }

    // ------------------------------------------------------------------
    // Who is allowed to change a shop's coin policy
    //
    // All four builder buttons mutate which coins the shop sells and all four
    // arrive as a POST to the configuration page rather than to a controller of
    // their own, so the guard is shared. A shared guard fails by being
    // REORDERED: a dispatch that moved above the token test is a coin policy any
    // logged-in employee could rewrite from a page they were handed once, and
    // nothing about the panel would look different.
    // ------------------------------------------------------------------

    $permissionAt = strpos($moduleCode, '$this->employeeMayConfigure()');
    $tokenAt = strpos($moduleCode, 'hash_equals($token, $posted)');
    $dispatchAt = strpos($moduleCode, 'in_array($action, self::groupActions(), true)');

    $t->true('the page tests that the employee may configure the module', $permissionAt !== false);
    $t->true('the page tests the employee-bound page token', $tokenAt !== false);
    $t->true('the page dispatches the coin-group actions', $dispatchAt !== false);
    $t->true(
        'the permission test runs before a coin-group action is dispatched',
        $permissionAt !== false && $dispatchAt !== false && $permissionAt < $dispatchAt
    );
    $t->true(
        'the page token is tested before a coin-group action is dispatched',
        $tokenAt !== false && $dispatchAt !== false && $tokenAt < $dispatchAt
    );

    // ONE recognised list, and it is the list the guards run for. An action
    // recognised without being dispatched falls through to the connection test
    // and changes nothing; one dispatched without being recognised is never
    // reached at all. Neither mistake can produce an action that skipped a
    // guard, and it is this shared list that keeps that true.
    $t->true(
        'the recognised actions are built from the coin-group list',
        strpos($moduleCode, 'self::groupActions()') !== false
    );

    $declared = array();
    $found = array();
    preg_match_all('/const (ACTION_GROUP_[A-Z_]+) =/', $moduleCode, $found);
    if (isset($found[1]) && is_array($found[1])) {
        $declared = $found[1];
    }
    $t->true('the module declares the coin-group actions', count($declared) >= 4);

    $listAt = strpos($moduleCode, 'private static function groupActions()');
    $listEnd = $listAt === false ? false : strpos($moduleCode, '}', $listAt);
    $list = $listAt !== false && $listEnd !== false
        ? substr($moduleCode, $listAt, $listEnd - $listAt)
        : '';
    $t->true('the coin-group action list was found', $list !== '');
    foreach ($declared as $name) {
        $t->true(
            'the guarded list carries ' . $name,
            strpos($list, 'self::' . $name) !== false
        );
    }

    // One entry point, so a fifth button cannot be wired around the guards by
    // being called from somewhere else on the page.
    $t->eq(
        'the coin-group actions have one entry point',
        substr_count($moduleCode, 'answerGroupAction('),
        2
    );

    // The builder panel is rendered inside its own catch. A shop whose group
    // table cannot be read still has credentials to fix above it, and a merchant
    // who came to this page because payments are not working is the last person
    // who should be handed a blank page.
    $panelAt = strpos($moduleCode, '$this->renderGroupPanel();');
    $beforePanel = $panelAt === false || $panelAt < 200 ? '' : substr($moduleCode, $panelAt - 200, 200);
    $t->true(
        'the builder panel is rendered inside a catch of its own',
        $panelAt !== false && strpos($beforePanel, 'try {') !== false
    );

    // ------------------------------------------------------------------
    // The checkout hook
    // ------------------------------------------------------------------

    $hookAt = strpos($moduleCode, 'public function hookPaymentOptions(array $params)');
    $builderAt = strpos($moduleCode, 'private function paymentOptionFor(array $offer, $named)');
    $hook = $hookAt !== false && $builderAt !== false && $builderAt > $hookAt
        ? substr($moduleCode, $hookAt, $builderAt - $hookAt)
        : '';
    $t->true('the checkout hook was found', $hook !== '');

    // The WHOLE body is inside the catch. The hook finder raises a plain
    // exception on any returned element that is not a payment option and the
    // checkout payment step has no try around it, so one malformed element from
    // this module takes the payment step down for every payment module on the
    // shop - and the answer to that has to be no method rather than a broken one.
    $tryAt = strpos($hook, 'try {');
    $readAt = strpos($hook, '$params[');
    $t->true(
        'the hook opens with a try before it reads anything',
        $tryAt !== false && $readAt !== false && $tryAt < $readAt
    );
    $t->true('the hook catches every throwable', strpos($hook, 'catch (\Throwable $e)') !== false);
    $t->true('and answers with no payment method', strpos($hook, 'return array();') !== false);

    // NO SIDE EFFECTS. This fires on every render of every checkout step, so
    // anything that minted a payment here would burn the merchant's in-flight
    // capacity on people who are only browsing.
    $effects = array('createPayment', 'validateOrder', 'saveGroup', 'deleteGroup', '->mint(');
    foreach ($effects as $effect) {
        $t->false(
            'the checkout hook never calls ' . $effect,
            strpos($hook, $effect) !== false
        );
    }

    // One option per offerable entry, built in the one place that decides the
    // four escaping answers.
    $t->true(
        'the hook builds one option per offerable entry',
        strpos($hook, 'foreach ($offers as $offer)') !== false
            && strpos($hook, '$this->paymentOptionFor($offer, $named)') !== false
    );

    // The rows come from the CART's shop and the floors are applied to the ONE
    // cart total the availability gate already read. A second reading of the
    // total is a second answer, and the pair that disagreed would offer a group
    // the redirect controller then refuses with nothing on screen saying why.
    $loadAt = strpos($hook, 'NoHoldPayGroups::loadOfferable(');
    $loadEnd = $loadAt === false ? false : strpos($hook, ');', $loadAt);
    $load = $loadAt !== false && $loadEnd !== false ? substr($hook, $loadAt, $loadEnd - $loadAt) : '';

    $t->true('the hook call that loads the groups was found', $load !== '');
    $t->true(
        'the hook reads the rows of the cart own shop',
        strpos($load, '(int) $cart->id_shop') !== false
    );
    // The ungrouped setting is read for the SAME shop as the rows. A shop group
    // can share carts, so the shop being browsed and the shop that owns the cart
    // are two different answers, and the ungrouped option is the one option that
    // sends no coin list at all - so the ambient reading is one where a sibling
    // shop puts an unrestricted checkout in front of a buyer on a shop whose
    // merchant switched exactly that off.
    $t->true(
        'the hook hands over the ungrouped setting of the cart own shop',
        strpos($load, 'NoHoldPaySettings::KEY_CATCH_ALL, (int) $cart->id_shop') !== false
    );
    $t->true(
        'the hook applies the floors to the total the gate already read',
        strpos($load, '$facts[\'amount\']') !== false
    );

    // ------------------------------------------------------------------
    // The ungrouped setting is interpreted, never cast
    //
    // The configuration reader answers false for a key nobody ever wrote, so a
    // cast reads a FRESH INSTALL as a merchant who switched the ungrouped option
    // off. On a shop with no groups that option is the only crypto method there
    // is, which makes this the one setting whose absence has to read as on.
    // ------------------------------------------------------------------

    $sources = array('the module' => $moduleCode, 'the redirect controller' => $redirectCode);
    foreach ($sources as $where => $source) {
        $t->false(
            $where . ' never casts the ungrouped setting to a boolean',
            strpos($source, '(bool) Configuration::get(NoHoldPaySettings::KEY_CATCH_ALL') !== false
        );
        $t->false(
            $where . ' never casts the ungrouped setting to an integer',
            strpos($source, '(int) Configuration::get(NoHoldPaySettings::KEY_CATCH_ALL') !== false
        );
        $t->false(
            $where . ' never reads the ungrouped setting as a bare truth test',
            strpos($source, '!Configuration::get(NoHoldPaySettings::KEY_CATCH_ALL') !== false
        );
    }

    // ------------------------------------------------------------------
    // The two flags the builder can never forward
    //
    // An unchecked box posts nothing at all, and to the validator an absent
    // restrict flag means restricted and an absent enabled flag means enabled.
    // A handler that simply forwarded the POST could switch neither one off, and
    // a row being moved or parked must keep the restriction it was stored with.
    // ------------------------------------------------------------------

    $t->true(
        'the group form reads the restriction flag off the form itself',
        strpos($moduleCode, "'restrict' => \$this->postedFlag(self::FIELD_GROUP_RESTRICT)") !== false
    );
    $t->true(
        'the group form reads the enabled flag off the form itself',
        strpos($moduleCode, "'enabled' => \$this->postedFlag(self::FIELD_GROUP_ENABLED)") !== false
    );
    $t->true(
        'a stored row keeps its own restriction when it is moved or parked',
        strpos($moduleCode, "'restrict' => NoHoldPayGroups::restrictOf(\$row)") !== false
    );

    // ------------------------------------------------------------------
    // The builder template
    //
    // Back-office Smarty does NOT autoescape, and every value in this panel is
    // merchant text that was deliberately stored byte for byte, angle brackets
    // and all. It reaches the browser twice, once as visible text and once as a
    // data attribute the editor reads back, so a bare output tag here is a
    // stored script running in the merchant's own back office. PrestaShop
    // answers its escape modifier with the value untouched wherever the
    // autoescape is already on, so this one spelling is right in both offices
    // and there is no reason for a bare tag anywhere in the panel.
    // ------------------------------------------------------------------

    $tplFile = dirname(dirname(__DIR__)) . '/noholdpay/views/templates/admin/groups.tpl';
    $tpl = is_file($tplFile) ? (string) file_get_contents($tplFile) : '';
    $t->true('the builder template was read', $tpl !== '');

    $tags = array();
    $tagMatches = array();
    preg_match_all('/\{\$[^}]*\}/', $tpl, $tagMatches);
    if (isset($tagMatches[0]) && is_array($tagMatches[0])) {
        $tags = $tagMatches[0];
    }
    $t->true('the builder template prints values', count($tags) > 10);

    $bare = array();
    foreach ($tags as $tag) {
        if (strpos($tag, "escape:'html':'UTF-8'") === false) {
            $bare[] = $tag;
        }
    }
    $t->eq('every value the builder template prints is escaped at the sink', $bare, array());
};
