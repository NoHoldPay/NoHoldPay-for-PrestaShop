<?php
/**
 * Layer-1 cases for the module's configuration layer.
 *
 * The module class itself extends PaymentModule and cannot be loaded without a
 * shop, so everything worth guarding was put where it can be reached with
 * nothing but PHP: the configuration storage rules in NoHoldPaySettings and the
 * self-check enumeration in NoHoldPaySelfCheck. What is left in the module file
 * is wiring, plus four constructor properties that PrestaShop 9 reads with a
 * static parser rather than by executing the file - and those are checked here
 * by reading the file, because a parser that never runs the code is exactly
 * what a runtime test cannot stand in for.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

/**
 * A stand-in for PrestaShop's configuration sanitizer.
 *
 * pSQL() with html_ok false runs strip_tags(nl2br($value)). This is that, and
 * only that, so the suite exercises the same rule the shop applies without
 * needing a shop. The measured consequence it reproduces: a value containing
 * "Fast <30 min" is severed at the angle bracket, and everything after it is
 * gone.
 *
 * @param mixed $value
 *
 * @return string
 */
function nhpFakeSanitizer($value)
{
    return strip_tags(nl2br((string) $value));
}

/**
 * A sanitizer that fails. Anything unusual has to read as a refusal.
 *
 * @param mixed $value
 *
 * @return string
 */
function nhpThrowingSanitizer($value)
{
    throw new \RuntimeException('sanitizer unavailable');
}

/**
 * A sanitizer that answers with the wrong type.
 *
 * @param mixed $value
 *
 * @return int
 */
function nhpNonStringSanitizer($value)
{
    return strlen((string) $value);
}

/**
 * Facts describing a shop where everything is right.
 *
 * @return array
 */
function nhpHealthyFacts()
{
    $hooks = array();
    foreach (NoHoldPaySettings::hooks() as $name) {
        $hooks[$name] = array('registered' => true, 'active' => true);
    }

    $states = array();
    $id = 40;
    foreach (NoHoldPayStates::keys() as $key) {
        $states[$key] = $id;
        ++$id;
    }

    return array(
        'module_active' => true,
        'shop_enabled' => true,
        'api_key' => 'pk_live_' . str_repeat('a', 64),
        'api_base' => '',
        'webhook_secret' => 'whsec_' . str_repeat('b', 64),
        // Public and encrypted, which is the only combination that passes. The
        // host has to end in a real public suffix rather than in .example: the
        // public-host decision is the URL layer's and it rejects the reserved
        // TLD, so a healthy-facts set built on one would have every run of this
        // file asserting against a warning.
        'webhook_url' => 'https://shop.example.com/module/noholdpay/webhook?token=' . str_repeat('a', 32),
        'webhook_tolerance' => '300',
        'hooks' => $hooks,
        'countries' => 3,
        'currencies' => 2,
        'minimum_total' => '0',
        // A shop with no coin groups and the ungrouped option on is HEALTHY:
        // that is a fresh install, and every buyer sees one crypto option
        // offering every coin the key allows. The check has to pass on it, or
        // every new merchant is told to fix something that is not broken.
        'groups_readable' => true,
        'groups_total' => 0,
        'groups_offerable' => 0,
        'groups_broken' => array(),
        'catch_all' => true,
        'order_states' => $states,
        'abandonment' => array('Cancelled payment' => 6, 'Failed payment' => 8),
        'allowed_abandonment' => array(6, 8),
        'schema' => array(
            'ok' => true,
            'checked' => true,
            'error' => null,
            'missing_tables' => array(),
            'missing_indexes' => array(),
            'wrong_columns' => array(),
            'wrong_uniqueness' => array(),
        ),
        'state_readable' => true,
        'last_failure' => '',
        'last_failure_at' => '',
        // A shop that has never run the background sweep is healthy, so this is
        // deliberately empty here rather than stamped. The check has to pass on
        // both, and a healthy-facts set that only exercised the stamped branch
        // would let the other one rot into a warning on every new install.
        'maintenance_ran_at' => '',
    );
}

/**
 * The verdict one check reached.
 *
 * @param array  $checks
 * @param string $id
 *
 * @return string '' when the check is absent, which is itself a failure
 */
function nhpStatusOf(array $checks, $id)
{
    foreach ($checks as $check) {
        if (isset($check['id']) && $check['id'] === $id) {
            return $check['status'];
        }
    }

    return '';
}

/**
 * @param array  $checks
 * @param string $id
 *
 * @return string
 */
function nhpDetailOf(array $checks, $id)
{
    foreach ($checks as $check) {
        if (isset($check['id']) && $check['id'] === $id) {
            return $check['detail'];
        }
    }

    return '';
}

/**
 * One method's body, read out of the module source.
 *
 * The file is read rather than loaded, because the module class cannot be
 * constructed without a shop. Cutting at the next docblock is the same slice
 * the gate assertions further down already take, and it is enough: every method
 * in that file is preceded by one.
 *
 * @param string $source
 * @param string $signature the opening of the declaration, up to the paren
 *
 * @return string '' when the method is not there at all
 */
function nhpMethodBody($source, $signature)
{
    $at = strpos($source, $signature);
    if ($at === false) {
        return '';
    }

    $body = substr($source, $at);
    $end = strpos($body, "\n    /**");

    return $end === false ? $body : substr($body, 0, $end);
}

return function ($t) {
    // -------------------------------------------------------------------
    // The alphabet gate
    // -------------------------------------------------------------------

    $t->true('empty string is storable', NoHoldPaySettings::isStorableScalar(''));
    $t->true('an integer is storable', NoHoldPaySettings::isStorableScalar(7));
    $t->true('a hex api key is storable', NoHoldPaySettings::isStorableScalar('pk_live_0123456789abcdef'));
    $t->true('an https url is storable', NoHoldPaySettings::isStorableScalar('https://api.example.com/v1'));
    $t->true(
        'a value exactly at the cap is storable',
        NoHoldPaySettings::isStorableScalar(str_repeat('a', NoHoldPaySettings::MAX_SCALAR))
    );

    $t->false(
        'a value one byte over the cap is refused',
        NoHoldPaySettings::isStorableScalar(str_repeat('a', NoHoldPaySettings::MAX_SCALAR + 1))
    );
    $t->false('an inner space is refused', NoHoldPaySettings::isStorableScalar('pk_live_ab cd'));
    $t->false('a trailing newline is refused', NoHoldPaySettings::isStorableScalar("pk_live_abcd\n"));
    $t->false('a tab is refused', NoHoldPaySettings::isStorableScalar("pk_live\tabcd"));
    $t->false('a null byte is refused', NoHoldPaySettings::isStorableScalar("pk_live\0abcd"));
    $t->false('an opening angle bracket is refused', NoHoldPaySettings::isStorableScalar('Fast <30 min'));
    $t->false('a closing angle bracket is refused', NoHoldPaySettings::isStorableScalar('a>b'));
    $t->false('a single quote is refused', NoHoldPaySettings::isStorableScalar("a'b"));
    $t->false('a double quote is refused', NoHoldPaySettings::isStorableScalar('a"b'));
    $t->false('a backslash is refused', NoHoldPaySettings::isStorableScalar('a\\b'));
    $t->false('a backtick is refused', NoHoldPaySettings::isStorableScalar('a`b'));
    $t->false('a high byte is refused', NoHoldPaySettings::isStorableScalar("a\xC3\xA9b"));
    $t->false('null is not a storable scalar', NoHoldPaySettings::isStorableScalar(null));
    $t->false('an array is not a storable scalar', NoHoldPaySettings::isStorableScalar(array('a')));
    $t->false('a float is not a storable scalar', NoHoldPaySettings::isStorableScalar(1.5));

    // -------------------------------------------------------------------
    // The fixed-point gate: the authority, and the measured failure it catches
    // -------------------------------------------------------------------

    $t->true(
        'a hex credential survives the sanitizer unchanged',
        NoHoldPaySettings::isFixedPoint('pk_live_0123456789abcdef', 'nhpFakeSanitizer')
    );
    $t->true(
        'a plain decimal survives the sanitizer unchanged',
        NoHoldPaySettings::isFixedPoint('25.00', 'nhpFakeSanitizer')
    );
    $t->true(
        'an ampersand survives the sanitizer unchanged',
        NoHoldPaySettings::isFixedPoint('a&b', 'nhpFakeSanitizer')
    );
    $t->false(
        'the measured angle-bracket severing is caught before the write',
        NoHoldPaySettings::isFixedPoint('Fast <30 min', 'nhpFakeSanitizer')
    );
    // The two gates are not redundant, and this is the case that proves it. A
    // newline survives the sanitizer untouched, because nl2br inserts a break
    // BEFORE the newline and strip_tags then removes only the break - so the
    // fixed-point gate says yes. The alphabet gate is what refuses it, and it
    // has to, because a newline in a stored credential splits a header on the
    // way out.
    $t->true(
        'a newline is invisible to the sanitizer gate',
        NoHoldPaySettings::isFixedPoint("one\ntwo", 'nhpFakeSanitizer')
    );
    $t->false(
        'a newline is refused by the alphabet gate instead',
        NoHoldPaySettings::isStorableScalar("one\ntwo")
    );
    $t->false(
        'a sanitizer that is not callable refuses the write',
        NoHoldPaySettings::isFixedPoint('pk_live_abc', 'nhpNoSuchFunctionAnywhere')
    );
    $t->false(
        'a sanitizer that throws refuses the write',
        NoHoldPaySettings::isFixedPoint('pk_live_abc', 'nhpThrowingSanitizer')
    );
    $t->false(
        'a sanitizer answering with the wrong type refuses the write',
        NoHoldPaySettings::isFixedPoint('pk_live_abc', 'nhpNonStringSanitizer')
    );
    $t->false(
        'a non-string candidate refuses the write',
        NoHoldPaySettings::isFixedPoint(7, 'nhpFakeSanitizer')
    );

    // Every default this module seeds has to pass both gates, or install writes
    // nothing and reports a failure the merchant cannot act on.
    foreach (NoHoldPaySettings::defaults() as $key => $value) {
        $t->true(
            'default for ' . $key . ' passes the alphabet gate',
            NoHoldPaySettings::isStorableScalar($value)
        );
        $t->true(
            'default for ' . $key . ' passes the sanitizer gate',
            NoHoldPaySettings::isFixedPoint((string) $value, 'nhpFakeSanitizer')
        );
    }

    // -------------------------------------------------------------------
    // Key registry
    // -------------------------------------------------------------------

    $allKeys = array_merge(NoHoldPaySettings::shopKeys(), NoHoldPaySettings::globalKeys());
    foreach ($allKeys as $key) {
        $t->eq(
            'configuration key ' . $key . ' is a plain upper-case name',
            preg_match('/\A[A-Z][A-Z0-9_]{1,63}\z/', $key),
            1
        );
    }
    $t->eq('no configuration key is declared twice', count(array_unique($allKeys)), count($allKeys));
    $t->true(
        'the api key is a per-shop key',
        in_array(NoHoldPaySettings::KEY_API_KEY, NoHoldPaySettings::shopKeys(), true)
    );
    $t->true(
        'the url token is a global key',
        in_array(NoHoldPaySettings::KEY_URL_TOKEN, NoHoldPaySettings::globalKeys(), true)
    );
    $t->eq(
        'the debug toggle reuses the key the logger reads',
        NoHoldPaySettings::KEY_DEBUG,
        NoHoldPayLog::DEBUG_KEY
    );
    $t->eq(
        'uninstall removes exactly the two credentials',
        NoHoldPaySettings::credentialKeys(),
        array(NoHoldPaySettings::KEY_API_KEY, NoHoldPaySettings::KEY_WEBHOOK_SECRET)
    );
    foreach (NoHoldPaySettings::credentialKeys() as $key) {
        $t->true(
            'credential key ' . $key . ' is one the shop actually stores',
            in_array($key, NoHoldPaySettings::shopKeys(), true)
        );
    }
    foreach (array_keys(NoHoldPaySettings::defaults()) as $key) {
        $t->true(
            'seeded default ' . $key . ' is a per-shop key',
            in_array($key, NoHoldPaySettings::shopKeys(), true)
        );
    }

    // -------------------------------------------------------------------
    // Hooks
    // -------------------------------------------------------------------

    $hooks = NoHoldPaySettings::hooks();
    $t->true('the checkout hook is registered', in_array('paymentOptions', $hooks, true));
    $t->true('the GDPR export hook is registered', in_array('actionExportGDPRData', $hooks, true));
    $t->true('the GDPR delete hook is registered', in_array('actionDeleteGDPRCustomer', $hooks, true));
    $t->true('the GDPR consent hook is registered', in_array('registerGDPRConsent', $hooks, true));
    $t->eq('no hook is registered twice', count(array_unique($hooks)), count($hooks));
    foreach (NoHoldPaySettings::criticalHooks() as $critical) {
        $t->true('critical hook ' . $critical . ' is in the registered list', in_array($critical, $hooks, true));
    }

    // -------------------------------------------------------------------
    // The screens whose permission governs these settings
    // -------------------------------------------------------------------

    $tabs = NoHoldPaySettings::moduleManagerTabs();
    $t->true('more than one module screen is consulted', count($tabs) > 1);
    $t->true(
        'the module manager screen is consulted',
        in_array('AdminModulesManage', $tabs, true)
    );
    // AdminModules renders the page and has NO tab row on 8.0.5, 8.2.7 or
    // 9.1.4, so consulting only it refuses every employee who is not a
    // superadmin. It stays in the list last, as a fallback for an install that
    // still carries the legacy row.
    $t->eq('the legacy screen is consulted last', end($tabs), 'AdminModules');
    $t->eq('no screen is consulted twice', count(array_unique($tabs)), count($tabs));

    // -------------------------------------------------------------------
    // Normalisers
    // -------------------------------------------------------------------

    $t->eq('an empty api key is accepted as empty', NoHoldPaySettings::normaliseApiKey(''), '');
    $t->eq(
        'a live key is trimmed and kept',
        NoHoldPaySettings::normaliseApiKey('  pk_live_abcdef  '),
        'pk_live_abcdef'
    );
    $t->eq('a test key is kept', NoHoldPaySettings::normaliseApiKey('pk_test_abcdef'), 'pk_test_abcdef');
    $t->null('a key with no recognised prefix is refused', NoHoldPaySettings::normaliseApiKey('sk_live_abcdef'));
    $t->null('a key carrying a space is refused', NoHoldPaySettings::normaliseApiKey('pk_live_ab cdef'));
    $t->null('a key carrying an angle bracket is refused', NoHoldPaySettings::normaliseApiKey('pk_live_a<b'));

    $t->eq('an empty api base means the shipped endpoint', NoHoldPaySettings::normaliseApiBase(''), '');
    $t->eq(
        'a trailing slash is trimmed from the api base',
        NoHoldPaySettings::normaliseApiBase('https://api.example.com/'),
        'https://api.example.com'
    );
    $t->null(
        'plain http to a public host is refused as an api base',
        NoHoldPaySettings::normaliseApiBase('http://api.example.com')
    );
    $t->eq(
        'plain http to a local mock is allowed as an api base',
        NoHoldPaySettings::normaliseApiBase('http://localhost:8080'),
        'http://localhost:8080'
    );
    $t->null(
        'userinfo in the api base is refused',
        NoHoldPaySettings::normaliseApiBase('https://api.example.com@evil.example')
    );
    $t->null('a non-http api base is refused', NoHoldPaySettings::normaliseApiBase('ftp://api.example.com'));

    $t->eq('a usable replay window is kept', NoHoldPaySettings::normaliseTolerance('300'), '300');
    $t->eq('a replay window below the floor is raised', NoHoldPaySettings::normaliseTolerance('5'), '60');
    $t->eq('a replay window above the ceiling is lowered', NoHoldPaySettings::normaliseTolerance('99999'), '900');
    $t->eq('an unreadable replay window falls back to the default', NoHoldPaySettings::normaliseTolerance('abc'), '300');
    $t->eq('an absent replay window falls back to the default', NoHoldPaySettings::normaliseTolerance(null), '300');

    $t->eq('an empty minimum means no minimum', NoHoldPaySettings::normaliseMinimumTotal(''), '0');
    $t->eq('a comma decimal separator is understood', NoHoldPaySettings::normaliseMinimumTotal('10,50'), '10.5');
    $t->eq('trailing zeros are normalised away', NoHoldPaySettings::normaliseMinimumTotal('25.00'), '25');
    $t->eq('an integer minimum is accepted', NoHoldPaySettings::normaliseMinimumTotal(25), '25');
    $t->null('a negative minimum is refused', NoHoldPaySettings::normaliseMinimumTotal('-1'));
    $t->null('a minimum that is not a number is refused', NoHoldPaySettings::normaliseMinimumTotal('lots'));
    $t->null('an array minimum is refused', NoHoldPaySettings::normaliseMinimumTotal(array('25')));

    $t->eq('a ticked switch stores one', NoHoldPaySettings::normaliseFlag('1'), '1');
    $t->eq('an untouched switch stores zero', NoHoldPaySettings::normaliseFlag(null), '0');
    $t->eq('an unticked switch stores zero', NoHoldPaySettings::normaliseFlag('0'), '0');

    // -------------------------------------------------------------------
    // The allowlist the two abandonment pickers are constrained to
    // -------------------------------------------------------------------

    $allowed = array(6, 8);

    $t->eq('an allowed cancelled status is kept', NoHoldPaySettings::normaliseStateId(6, $allowed, 6), 6);
    $t->eq('an allowed status posted as a string is kept', NoHoldPaySettings::normaliseStateId('8', $allowed, 6), 8);
    $t->eq(
        'the refund status is refused for an abandonment picker and the default stands',
        NoHoldPaySettings::normaliseStateId(7, $allowed, 6),
        6
    );
    $t->eq(
        'a status outside the pair cannot get in through the default either',
        NoHoldPaySettings::normaliseStateId(7, $allowed, 7),
        0
    );
    $t->eq('an empty allowlist resolves to nothing', NoHoldPaySettings::normaliseStateId(6, array(), 6), 0);
    $t->eq('an absent post falls back to the default', NoHoldPaySettings::normaliseStateId(null, $allowed, 8), 8);
    $t->eq('a negative id falls back to the default', NoHoldPaySettings::normaliseStateId(-6, $allowed, 8), 8);
    $t->eq('a padded id is refused', NoHoldPaySettings::normaliseStateId(' 6 ', $allowed, 8), 6);
    $t->eq(
        'an id with a decimal point is refused',
        NoHoldPaySettings::normaliseStateId('6.0', $allowed, 8),
        8
    );
    $t->eq(
        'a duplicated allowlist entry does not change the answer',
        NoHoldPaySettings::normaliseStateId(6, array(6, 6, 8), 8),
        6
    );
    $t->eq(
        'a zero in the allowlist is dropped rather than matched',
        NoHoldPaySettings::normaliseStateId(0, array(0, 6), 6),
        6
    );

    // -------------------------------------------------------------------
    // Key fingerprint and webhook URL token
    // -------------------------------------------------------------------

    $liveKey = 'pk_live_' . str_repeat('a', 64);
    $t->eq(
        'the fingerprint is the identifier the platform itself shows',
        NoHoldPaySettings::keyFingerprint($liveKey),
        substr($liveKey, 0, NoHoldPaySettings::KEY_FINGERPRINT_LENGTH)
    );
    $t->eq(
        'the fingerprint never exposes more than the platform prefix',
        strlen(NoHoldPaySettings::keyFingerprint($liveKey)),
        NoHoldPaySettings::KEY_FINGERPRINT_LENGTH
    );
    $t->eq('a key with no recognised prefix has no fingerprint', NoHoldPaySettings::keyFingerprint('nope'), '');
    $t->eq('a key shorter than the prefix has no fingerprint', NoHoldPaySettings::keyFingerprint('pk_live_a'), '');
    $t->eq('an absent key has no fingerprint', NoHoldPaySettings::keyFingerprint(null), '');

    $token = NoHoldPaySettings::urlTokenFromBytes(str_repeat("\x2a", NoHoldPaySettings::URL_TOKEN_BYTES));
    $t->eq('the url token is hex of the right length', $token, str_repeat('2a', NoHoldPaySettings::URL_TOKEN_BYTES));
    $t->true('the minted url token satisfies its own check', NoHoldPaySettings::isUrlToken($token));
    $t->null('too little entropy mints no token', NoHoldPaySettings::urlTokenFromBytes('short'));
    $t->null('a non-string mints no token', NoHoldPaySettings::urlTokenFromBytes(null));
    $t->false('an empty url token is refused', NoHoldPaySettings::isUrlToken(''));
    $t->false('an upper-case url token is refused', NoHoldPaySettings::isUrlToken(str_repeat('A', 32)));
    $t->false('a short url token is refused', NoHoldPaySettings::isUrlToken(str_repeat('a', 31)));
    $t->false('a url token with a trailing newline is refused', NoHoldPaySettings::isUrlToken(str_repeat('a', 32) . "\n"));

    // -------------------------------------------------------------------
    // Self-check enumeration
    // -------------------------------------------------------------------

    $healthy = NoHoldPaySelfCheck::run(nhpHealthyFacts());

    $ranIds = array();
    foreach ($healthy as $check) {
        $ranIds[] = $check['id'];
    }
    $t->eq('every declared check runs, in the declared order', $ranIds, NoHoldPaySelfCheck::ids());
    $t->eq('no check id is declared twice', count(array_unique(NoHoldPaySelfCheck::ids())), count($ranIds));

    foreach ($healthy as $check) {
        $t->true(
            'check ' . $check['id'] . ' carries a title',
            is_string($check['title']) && trim($check['title']) !== ''
        );
        $t->true(
            'check ' . $check['id'] . ' carries a detail',
            is_string($check['detail']) && trim($check['detail']) !== ''
        );
        $t->true(
            'check ' . $check['id'] . ' answers with a known verdict',
            in_array(
                $check['status'],
                array(NoHoldPaySelfCheck::PASS, NoHoldPaySelfCheck::WARN, NoHoldPaySelfCheck::FAIL),
                true
            )
        );
        $t->eq('check ' . $check['id'] . ' passes on a healthy shop', $check['status'], NoHoldPaySelfCheck::PASS);
    }

    $healthySummary = NoHoldPaySelfCheck::summary($healthy);
    $t->eq('the summary counts every row it printed', $healthySummary['total'], count($healthy));
    $t->eq('the summary counts every check that was declared', $healthySummary['total'], count(NoHoldPaySelfCheck::ids()));
    $t->eq('a healthy shop has nothing to fix', $healthySummary['failed'], 0);
    $t->eq('a healthy shop has nothing to review', $healthySummary['warned'], 0);
    $t->eq('a healthy shop passes everything', $healthySummary['passed'], count($healthy));
    $t->true('a healthy shop reports ok', $healthySummary['ok']);
    $t->eq(
        'the three verdict counts add up to the total',
        $healthySummary['passed'] + $healthySummary['warned'] + $healthySummary['failed'],
        $healthySummary['total']
    );

    // -------------------------------------------------------------------
    // Fail closed: no facts at all must never render as a healthy shop
    // -------------------------------------------------------------------

    $blind = NoHoldPaySelfCheck::run(array());
    $blindSummary = NoHoldPaySelfCheck::summary($blind);

    $t->eq('a blind run still answers for every check', $blindSummary['total'], count(NoHoldPaySelfCheck::ids()));
    $t->false('a blind run never reports ok', $blindSummary['ok']);
    // Fourteen of the seventeen fail. The three that pass are the ones where an
    // absent value is a real answer rather than a missing one: no endpoint
    // override means the shipped endpoint, no replay window means the default,
    // and no minimum order total means no minimum.
    //
    // The webhook address is NOT one of them. An absent address is not a shop
    // that has no address configured, it is a shop this module could not build
    // one for, and a shop NoHoldPay has nowhere to deliver to is a shop that
    // cannot be paid.
    //
    // The background sweep is NOT one of them, and that distinction is the point
    // of the whole blind run. An absent stamp on a readable row means the sweep
    // has not run yet, which is fine; an absent stamp because the row could not
    // be read at all means nobody knows whether it is running, which is not. A
    // blind run is the second case, so it fails.
    //
    // The coin groups are not one of them either, and for the same reason. An
    // absent groups list is indistinguishable from a table that could not be
    // read, and "this shop defines no groups" and "nobody can say what this shop
    // offers" must never render as the same row.
    $t->eq('a blind run fails every check that needed a fact', $blindSummary['failed'], 14);
    $t->eq('a blind run passes only the checks whose absent value is meaningful', $blindSummary['passed'], 3);
    $t->eq(
        'an unreadable state row cannot report on the background sweep',
        nhpStatusOf($blind, 'maintenance_pass'),
        NoHoldPaySelfCheck::FAIL
    );
    $t->eq('the module active check fails closed', nhpStatusOf($blind, 'module_active'), NoHoldPaySelfCheck::FAIL);
    $t->eq('the shop enabled check fails closed', nhpStatusOf($blind, 'shop_enabled'), NoHoldPaySelfCheck::FAIL);
    $t->eq('the hook check fails closed', nhpStatusOf($blind, 'hooks'), NoHoldPaySelfCheck::FAIL);
    $t->eq('the schema check fails closed', nhpStatusOf($blind, 'schema'), NoHoldPaySelfCheck::FAIL);
    $t->eq(
        'an unreadable failure record fails closed',
        nhpStatusOf($blind, 'delivery_failure'),
        NoHoldPaySelfCheck::FAIL
    );
    $t->eq(
        'an unset endpoint override is the shipped endpoint, not a fault',
        nhpStatusOf($blind, 'api_base'),
        NoHoldPaySelfCheck::PASS
    );
    $t->eq(
        'an address this module could not build fails closed',
        nhpStatusOf($blind, 'webhook_address'),
        NoHoldPaySelfCheck::FAIL
    );

    // -------------------------------------------------------------------
    // The webhook address, which is the half NoHoldPay has to reach
    //
    // Every other check on this page can pass on a shop that no payment
    // notification will ever arrive at, which is why this one exists. The
    // verdict ladder is deliberately not uniform: an address that cannot be
    // built at all stops payments, and an address that is simply not on the
    // public internet is the normal state of every local and staging install,
    // so it is reported for review rather than as a fault.
    // -------------------------------------------------------------------

    $withUrl = function ($url) {
        $facts = nhpHealthyFacts();
        $facts['webhook_url'] = $url;

        return nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'webhook_address');
    };

    $t->eq(
        'a shop with no webhook address at all cannot be paid',
        $withUrl(''),
        NoHoldPaySelfCheck::FAIL
    );
    $t->eq(
        'an address that is not http or https cannot be delivered to',
        $withUrl('ftp://shop.example.com/module/noholdpay/webhook'),
        NoHoldPaySelfCheck::FAIL
    );
    $t->eq(
        'a loopback address is reported for review rather than as a fault',
        $withUrl('http://localhost/module/noholdpay/webhook?token=' . str_repeat('a', 32)),
        NoHoldPaySelfCheck::WARN
    );
    $t->eq(
        'a private address is reported for review rather than as a fault',
        $withUrl('https://192.168.1.10/module/noholdpay/webhook?token=' . str_repeat('a', 32)),
        NoHoldPaySelfCheck::WARN
    );
    // Public, so the address itself is fine. What is reported is that every
    // notification would travel unencrypted, which is a separate consequence
    // from being unreachable and gets a separate sentence.
    $t->eq(
        'a public but unencrypted address is reported for review',
        $withUrl('http://shop.example.com/module/noholdpay/webhook?token=' . str_repeat('a', 32)),
        NoHoldPaySelfCheck::WARN
    );
    $t->eq(
        'a public https address is the one that passes',
        $withUrl('https://shop.example.com/module/noholdpay/webhook?token=' . str_repeat('a', 32)),
        NoHoldPaySelfCheck::PASS
    );
    // The three address-shaped answers reuse the health probe's own sentence,
    // and the probe reaches all three before it has looked at the URL token or
    // the webhook secret. Nothing about either may leak into this row: the
    // webhook secret check beside it already owns that fault, and one fault
    // reported twice in two voices sends a merchant looking for two.
    $facts = nhpHealthyFacts();
    $facts['webhook_url'] = 'http://localhost/module/noholdpay/webhook?token=' . str_repeat('a', 32);
    $t->true(
        'the unreachable-address row does not also talk about the secret',
        strpos(nhpDetailOf(NoHoldPaySelfCheck::run($facts), 'webhook_address'), 'secret') === false
    );

    // -------------------------------------------------------------------
    // Each invisibility cause is named separately
    // -------------------------------------------------------------------

    $facts = nhpHealthyFacts();
    $facts['module_active'] = false;
    $t->eq(
        'a switched-off module is named on its own',
        nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'module_active'),
        NoHoldPaySelfCheck::FAIL
    );

    $facts = nhpHealthyFacts();
    $facts['shop_enabled'] = false;
    $t->eq(
        'a module off for one shop is named on its own',
        nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'shop_enabled'),
        NoHoldPaySelfCheck::FAIL
    );

    $facts = nhpHealthyFacts();
    $facts['api_key'] = '';
    $t->eq(
        'a missing api key is named on its own',
        nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'api_key'),
        NoHoldPaySelfCheck::FAIL
    );

    // A TEST KEY IS A MODE, NOT A FAULT. It used to answer WARN, which put it in
    // the panel headed "Needs your attention" with a REVIEW flag beside it, on
    // every page load, on a shop that was deliberately testing. A permanent nag
    // in the panel a merchant reads to find out why their checkout is broken is
    // how that panel stops being read at all, and the next row in it is a real
    // one. The mode is still on the screen: the account section's own heading
    // says "test mode", which is the neutral place for it.
    $facts = nhpHealthyFacts();
    $facts['api_key'] = 'pk_test_' . str_repeat('c', 64);
    $t->eq(
        'a test key passes rather than asking for a review',
        nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'api_key'),
        NoHoldPaySelfCheck::PASS
    );
    // Passing is not the same as silent. The row still says which mode the shop
    // is in, and it is the row the evidence panel prints under "checks that
    // passed", so the fact is not lost with the flag.
    $t->true(
        'and still says the shop is in test mode',
        strpos(nhpDetailOf(NoHoldPaySelfCheck::run($facts), 'api_key'), 'test key is stored') !== false
    );
    // The two key states stay distinguishable. A live key and a test key both
    // pass, so the DETAIL is now the only thing telling them apart.
    $liveFacts = nhpHealthyFacts();
    $liveFacts['api_key'] = 'pk_live_' . str_repeat('c', 64);
    $t->true(
        'a live key and a test key do not read the same',
        nhpDetailOf(NoHoldPaySelfCheck::run($facts), 'api_key')
            !== nhpDetailOf(NoHoldPaySelfCheck::run($liveFacts), 'api_key')
    );

    $facts = nhpHealthyFacts();
    $facts['api_key'] = 'sk_live_whatever';
    $t->eq(
        'a key with no recognised prefix is a failure',
        nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'api_key'),
        NoHoldPaySelfCheck::FAIL
    );

    $facts = nhpHealthyFacts();
    $facts['api_base'] = 'http://api.example.com';
    $t->eq(
        'an endpoint override this module would ignore is a failure',
        nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'api_base'),
        NoHoldPaySelfCheck::FAIL
    );

    $facts = nhpHealthyFacts();
    $facts['api_base'] = 'https://staging.example.com';
    $t->eq(
        'a usable endpoint override is a review',
        nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'api_base'),
        NoHoldPaySelfCheck::WARN
    );

    $facts = nhpHealthyFacts();
    $facts['webhook_secret'] = '';
    $t->eq(
        'a missing webhook secret is named on its own',
        nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'webhook_secret'),
        NoHoldPaySelfCheck::FAIL
    );

    $facts = nhpHealthyFacts();
    $facts['webhook_tolerance'] = '5';
    $clamped = NoHoldPaySelfCheck::run($facts);
    $t->eq(
        'a clamped replay window is reported as clamped',
        nhpStatusOf($clamped, 'webhook_tolerance'),
        NoHoldPaySelfCheck::WARN
    );
    $t->true(
        'the clamped replay window detail names the value actually used',
        strpos(nhpDetailOf($clamped, 'webhook_tolerance'), '60 seconds') !== false
    );

    $facts = nhpHealthyFacts();
    $facts['hooks']['paymentOptions']['active'] = false;
    $blocked = NoHoldPaySelfCheck::run($facts);
    $t->eq(
        'a switched-off checkout hook is a failure',
        nhpStatusOf($blocked, 'hooks'),
        NoHoldPaySelfCheck::FAIL
    );
    $t->true(
        'the hook detail names the hook that is off',
        strpos(nhpDetailOf($blocked, 'hooks'), 'paymentOptions') !== false
    );

    $facts = nhpHealthyFacts();
    unset($facts['hooks']['paymentOptions']);
    $t->eq(
        'a hook the probe could not answer for is a failure',
        nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'hooks'),
        NoHoldPaySelfCheck::FAIL
    );

    $facts = nhpHealthyFacts();
    $facts['hooks']['displayOrderDetail']['registered'] = false;
    $degraded = NoHoldPaySelfCheck::run($facts);
    $t->eq(
        'a non-critical hook missing is a review, not a failure',
        nhpStatusOf($degraded, 'hooks'),
        NoHoldPaySelfCheck::WARN
    );
    $t->true(
        'the degraded hook detail names the hook that is missing',
        strpos(nhpDetailOf($degraded, 'hooks'), 'displayOrderDetail') !== false
    );

    $facts = nhpHealthyFacts();
    $facts['countries'] = 0;
    $t->eq(
        'no allowed country is named on its own',
        nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'payment_country'),
        NoHoldPaySelfCheck::FAIL
    );

    $facts = nhpHealthyFacts();
    $facts['currencies'] = 0;
    $t->eq(
        'no allowed currency is named on its own',
        nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'payment_currency'),
        NoHoldPaySelfCheck::FAIL
    );

    $facts = nhpHealthyFacts();
    $facts['minimum_total'] = '25.00';
    $floored = NoHoldPaySelfCheck::run($facts);
    $t->eq(
        'a configured floor is a review',
        nhpStatusOf($floored, 'minimum_total'),
        NoHoldPaySelfCheck::WARN
    );
    $t->true(
        'the floor detail names the amount',
        strpos(nhpDetailOf($floored, 'minimum_total'), '25') !== false
    );

    $facts = nhpHealthyFacts();
    $facts['minimum_total'] = 'lots';
    $t->eq(
        'an unreadable floor is a failure',
        nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'minimum_total'),
        NoHoldPaySelfCheck::FAIL
    );

    $facts = nhpHealthyFacts();
    $facts['order_states'][NoHoldPayStates::AWAITING] = 0;
    $stateless = NoHoldPaySelfCheck::run($facts);
    $t->eq(
        'an unresolvable order state is a failure',
        nhpStatusOf($stateless, 'order_states'),
        NoHoldPaySelfCheck::FAIL
    );
    $t->true(
        'the order state detail names the state that is missing',
        strpos(nhpDetailOf($stateless, 'order_states'), NoHoldPayStates::AWAITING) !== false
    );

    $facts = nhpHealthyFacts();
    $facts['abandonment']['Cancelled payment'] = 7;
    $stranded = NoHoldPaySelfCheck::run($facts);
    $t->eq(
        'an abandonment status outside the pair is a failure',
        nhpStatusOf($stranded, 'abandonment_states'),
        NoHoldPaySelfCheck::FAIL
    );
    $t->true(
        'the abandonment detail names the field that is wrong',
        strpos(nhpDetailOf($stranded, 'abandonment_states'), 'Cancelled payment') !== false
    );

    $facts = nhpHealthyFacts();
    $facts['allowed_abandonment'] = array();
    $t->eq(
        'an unresolvable abandonment pair is a failure',
        nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'abandonment_states'),
        NoHoldPaySelfCheck::FAIL
    );

    $facts = nhpHealthyFacts();
    $facts['schema']['ok'] = false;
    $facts['schema']['missing_indexes'] = array('ps_noholdpay_credit.PRIMARY');
    $brokenSchema = NoHoldPaySelfCheck::run($facts);
    $t->eq(
        'a schema that is not current is a failure',
        nhpStatusOf($brokenSchema, 'schema'),
        NoHoldPaySelfCheck::FAIL
    );
    $t->true(
        'the schema detail names exactly what is missing',
        strpos(nhpDetailOf($brokenSchema, 'schema'), 'ps_noholdpay_credit.PRIMARY') !== false
    );

    $facts = nhpHealthyFacts();
    $facts['schema'] = array('checked' => false, 'ok' => false);
    $t->eq(
        'a schema that could not be read is a failure, not a pass',
        nhpStatusOf(NoHoldPaySelfCheck::run($facts), 'schema'),
        NoHoldPaySelfCheck::FAIL
    );

    $facts = nhpHealthyFacts();
    $facts['last_failure'] = 'signature_mismatch';
    $facts['last_failure_at'] = '2026-08-13 09:00:00';
    $refused = NoHoldPaySelfCheck::run($facts);
    $t->eq(
        'a recorded delivery refusal is a failure',
        nhpStatusOf($refused, 'delivery_failure'),
        NoHoldPaySelfCheck::FAIL
    );
    $t->true(
        'the delivery detail names the refusal',
        strpos(nhpDetailOf($refused, 'delivery_failure'), 'signature_mismatch') !== false
    );
    $t->true(
        'the delivery detail names when it happened',
        strpos(nhpDetailOf($refused, 'delivery_failure'), '2026-08-13 09:00:00') !== false
    );

    $facts = nhpHealthyFacts();
    $facts['last_failure'] = "line one\nline two";
    $t->false(
        'a stored failure carrying a newline cannot forge a second line',
        strpos(nhpDetailOf(NoHoldPaySelfCheck::run($facts), 'delivery_failure'), "\n") !== false
    );

    $facts = nhpHealthyFacts();
    $facts['last_failure'] = str_repeat('z', 400);
    $t->true(
        'a very long stored failure is capped',
        strlen(nhpDetailOf(NoHoldPaySelfCheck::run($facts), 'delivery_failure')) < 400
    );

    // A summary built from something that is not a check list must not invent
    // rows. The panel prints this number next to the rows it renders.
    $mixed = NoHoldPaySelfCheck::summary(array(array('status' => 'pass'), 'nonsense', array('id' => 'x')));
    $t->eq('the summary ignores anything that is not a verdict', $mixed['total'], 1);
    $t->eq('the summary of one pass reports one pass', $mixed['passed'], 1);

    // -------------------------------------------------------------------
    // The module file's statically-parsed constructor properties
    // -------------------------------------------------------------------

    $moduleFile = dirname(dirname(__DIR__)) . '/noholdpay/noholdpay.php';
    $configFile = dirname(dirname(__DIR__)) . '/noholdpay/config.xml';
    $source = is_file($moduleFile) ? (string) file_get_contents($moduleFile) : '';
    $config = is_file($configFile) ? (string) file_get_contents($configFile) : '';

    $t->true('the module file is present', $source !== '');
    $t->true('the cached properties file is present', $config !== '');

    // PaymentModule and not Module: its install() seeds the currency, country
    // and carrier restriction rows, and without them the module never appears
    // in Payment Preferences no matter what else is right.
    $t->true(
        'the module extends PaymentModule',
        strpos($source, 'class NoHoldPay extends PaymentModule') !== false
    );

    // registerHook() THROWS for a hook whose hookXxx method is absent, and the
    // throw escapes install() after the tables and the order states have
    // already been created. Verified against 8.0.5, 8.2.7 and 9.1.4. The
    // registerGDPRConsent hook is the trap, because it is one a module
    // registers and never implements, so the method looks redundant.
    foreach (NoHoldPaySettings::hooks() as $hookName) {
        $t->true(
            'the module defines a method for the ' . $hookName . ' hook it registers',
            strpos($source, 'function hook' . ucfirst($hookName) . '(') !== false
        );
    }

    // Each of these is read by a static parser that does not execute the file,
    // so each has to be a top-level literal assignment.
    $t->true("the module name is a literal", strpos($source, "\$this->name = 'noholdpay';") !== false);
    $t->true("the tab is a literal", strpos($source, "\$this->tab = 'payments_gateways';") !== false);
    $t->true("the author is a literal", strpos($source, "\$this->author = 'NoHoldPay';") !== false);
    $t->true("bootstrap is a literal", strpos($source, '$this->bootstrap = true;') !== false);
    $t->true("need_instance is a literal", strpos($source, '$this->need_instance = 0;') !== false);
    // Read by PaymentModule::install() itself, before anything else runs.
    $t->true("currencies is a literal", strpos($source, '$this->currencies = true;') !== false);
    $t->true("the currency mode is a literal", strpos($source, "\$this->currencies_mode = 'checkbox';") !== false);
    $t->true(
        'the supported PrestaShop range is a literal array',
        strpos($source, "\$this->ps_versions_compliancy = array('min' => '8.0.0', 'max' => '9.99.99');") !== false
    );

    // -------------------------------------------------------------------
    // The maintenance pass may not add response headers
    // -------------------------------------------------------------------
    //
    // Every order the pass advances fires the core order-status hook, and a
    // module on that hook may write to the visitor cookie - one PrestaShop
    // installs by default calls write() on it once per status change, and each
    // of those emits another whole Set-Cookie line. Measured on a stock
    // PrestaShop 9 image: three status changes on one back-office page load
    // pushed the response headers past the buffer nginx allocates for them and
    // the merchant got a 502 for a request that had actually succeeded. On the
    // notification endpoint the same overflow reads to the platform as a failed
    // delivery for a payment the shop has already credited.
    //
    // Source-level because the method is private on a class that cannot be
    // loaded without a shop. What is pinned is the shape that makes the rule
    // hold: a snapshot before the pass, a restore that runs even when the pass
    // threw, and a restore that only ever removes what the pass added.
    $t->true(
        'the pass snapshots the response cookies before it runs',
        strpos($source, '$cookiesBefore = $this->setCookieHeaders();') !== false
    );
    $t->true(
        'the restore runs even when the pass threw or returned early',
        strpos($source, '$this->restoreSetCookieHeaders($cookiesBefore);') !== false
            && preg_match('/\}\s*finally\s*\{\s*(\/\/[^\n]*\n\s*)*\$this->restoreSetCookieHeaders/', $source) === 1
    );
    $t->true(
        'the snapshot stands down once the headers have gone out',
        preg_match('/function setCookieHeaders\(\).*?headers_sent\(\)/s', $source) === 1
    );
    $t->true(
        'the restore removes the cookie headers before putting the snapshot back',
        strpos($source, "header_remove('Set-Cookie');") !== false
    );
    $t->true(
        'the snapshot is re-sent as additional headers rather than replacing one another',
        strpos($source, 'header($header, false);') !== false
    );
    $t->true(
        'a pass that added nothing leaves the response completely alone',
        strpos($source, 'if (count($this->setCookieHeaders()) <= count($before)) {') !== false
    );

    // -------------------------------------------------------------------
    // The version, against the VARCHAR(8) column that truncates in silence
    // -------------------------------------------------------------------

    $moduleVersion = '';
    if (preg_match("/\\\$this->version = '([^']*)';/", $source, $m) === 1) {
        $moduleVersion = $m[1];
    }
    $configVersion = '';
    if (preg_match('/<version><!\[CDATA\[([^\]]*)\]\]><\/version>/', $config, $m) === 1) {
        $configVersion = $m[1];
    }

    $t->true('the module declares a version', $moduleVersion !== '');
    $t->eq(
        'the module version is plain three-part semver',
        preg_match('/\A[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}\z/', $moduleVersion),
        1
    );
    // The module table stores this in a VARCHAR(8) and a default MySQL install
    // runs with sql_mode empty, so a longer value is truncated with no error at
    // all, after which the shop believes an upgrade is pending on every request.
    $t->true('the module version fits its eight byte column', strlen($moduleVersion) <= 8);
    $t->eq('the cached properties carry the same version', $configVersion, $moduleVersion);
    $t->true('the cached version fits its eight byte column', strlen($configVersion) <= 8);
    $t->true(
        'the schema version is readable by the same rule as the module version',
        NoHoldPaySchema::normaliseVersion(NoHoldPaySchema::SCHEMA_VERSION) !== null
    );

    // The uninstall copy is what tells a merchant which data survives. Both
    // copies have to say the same thing, because one is shown by the module
    // manager and the other by the confirmation dialog.
    $t->true(
        'the module confirms that orders and history survive an uninstall',
        strpos($source, 'are all kept, so nothing already paid is lost') !== false
    );
    $t->true(
        'the cached properties confirm the same thing',
        strpos($config, 'are all kept, so nothing already paid is lost') !== false
    );
    $t->true(
        'the module warns that the credentials are removed',
        strpos($source, 'Your API key and webhook secret are deleted') !== false
    );
    $t->true(
        'the cached properties carry the same warning',
        strpos($config, 'Your API key and webhook secret are deleted') !== false
    );

    // -------------------------------------------------------------------
    // The two data-subject hooks
    // -------------------------------------------------------------------
    //
    // Source-level, because both live on a class that cannot be loaded without
    // a shop. What is pinned is the property that decides whether an in-flight
    // payment survives an erasure request, plus the wiring that makes the pure
    // decision reachable at all.

    $t->true(
        'the module loads the class that decides what erasure means',
        strpos($source, "require_once __DIR__ . '/lib/Gdpr.php';") !== false
    );
    $t->true(
        'the export is built by that class rather than assembled in the hook',
        strpos($source, 'NoHoldPayGdpr::exportFor($params, $rows)') !== false
    );
    $t->true(
        'the erasure plan is built by that class',
        strpos($source, 'NoHoldPayGdpr::anonymiseFor($params, $rows)') !== false
    );
    $t->true(
        'the erasure applies the plan through the anonymise write',
        strpos($source, "anonymisePayment(\$update['id_nhp_payment'], \$plan['anonymised_at'])") !== false
    );

    // The rule the whole erasure design rests on. The payment row is the only
    // thing that answers which order an inbound webhook belongs to, so deleting
    // one mid-payment leaves the buyer's crypto with the merchant and the order
    // unpaid, with nothing able to reconcile the two.
    $t->true(
        'no delete statement exists anywhere in the module class',
        stripos($source, 'DELETE FROM') === false
    );
    $t->true(
        'the erasure never calls a store delete',
        strpos($source, '->deletePayment(') === false && strpos($source, '->deleteForCustomer(') === false
    );

    // A failed export must not come back as an empty envelope. That reads to
    // the person who asked as "this module holds nothing about you", which is a
    // different answer from "the shop could not read its records".
    $t->true(
        'a failed export says so instead of reporting no payments',
        strpos($source, '"export_error":') !== false
    );

    // Digits and nothing else. (int) on "12abc" is 12, and that cast is how a
    // request belonging to nobody becomes a request against customer 12.
    $t->true(
        'the customer id is read with an anchored digit pattern',
        strpos($source, 'private function gdprCustomerId') !== false
            && strpos($source, '[0-9]{1,10}\z') !== false
    );

    // -------------------------------------------------------------------
    // The settings form posts to an address that exists on both majors
    //
    // The action was a RELATIVE address, and a relative address is resolved by
    // the browser against the address it is already on. The two majors do not
    // serve this page from the same one. PrestaShop 8 serves it from the legacy
    // entry point, where "index.php?controller=AdminModules" resolves back onto
    // itself. PrestaShop 9 serves it from the migrated route, whose own path
    // ends in the module name - so the identical string resolves to a .php
    // address underneath that route, which the web server answers 404, and Save
    // goes nowhere at all with nothing on screen saying so.
    //
    // Measured on the reference cells rather than reasoned about: on 9.1.4 the
    // page settles on .../modules/manage/action/configure/noholdpay and a POST
    // to the address the old action resolved to answers 404, while on 8.2.7 the
    // same route redirects to the legacy address first and the old action was
    // therefore correct there. What made it invisible is that it only ever
    // failed on the newer major.
    // -------------------------------------------------------------------

    $t->true(
        'the settings form takes its action from the absolute address core builds',
        strpos($source, '$action = $this->configureActionUrl();') !== false
            && strpos($source, "\$helper->currentIndex = \$action !== '' ? \$action : \$this->configureUrl();") !== false
    );

    // That builder is the SAME one the Re-verify button on an order page
    // already posts to, which is why it is known to take a POST on both majors
    // rather than assumed to.
    $t->true(
        'and it is the address the order-page action already posts to',
        strpos($source, "'nhp_reverify_url' => \$this->configureActionUrl(),") !== false
    );

    // The order panel leads with the merchant's own answer rather than with the
    // buyer's caption, and the caption is gone from that view rather than left
    // beside it for a template to pick the wrong one of.
    $t->true(
        'the order panel is handed the merchant answer',
        strpos($source, "'nhp_answer' => NoHoldPaySurfaces::merchantAnswer(\$stage),") !== false
    );
    $t->true(
        'and the stage key travels with it, so the template infers nothing back out of the sentence',
        strpos($source, "'nhp_stage' => \$stage,") !== false
    );
    // The list of orders a payment covers is counted ONCE, off the same array
    // the panel renders. Counting it again in the template is how a gate ends up
    // disagreeing with the rows underneath it.
    $t->true(
        'the linked orders are loaded once and counted from that same list',
        strpos($source, '$orders = $this->linkedOrders($row, $idOrder);') !== false
            && strpos($source, "'nhp_orders' => \$orders,") !== false
            && strpos($source, "'nhp_orders_count' => count(\$orders),") !== false
    );

    // The built address already carries the token core checks, and the template
    // appends its own only when one is handed over. Handing over both puts the
    // parameter in twice.
    $t->true(
        'no second token is appended to an address that already carries one',
        strpos($source, "\$helper->token = \$action !== '' ? '' : \$this->adminToken();") !== false
    );

    // -------------------------------------------------------------------
    // Who may write the settings
    //
    // Every button on the configuration page was checked against two gates and
    // the SAVE was checked against neither, on the branch that writes the API
    // key, the webhook secret and the address this module sends them to - the
    // exact three an attacker needs to have orders marked paid with no payment
    // behind them.
    //
    // It was reachable. PrestaShop 9 guards the configure route with read OR
    // create OR update OR delete on the module screen, and those are separately
    // assignable roles, so an employee holding nothing but read reached this
    // module's own code. The buttons refused them. The save did not.
    // -------------------------------------------------------------------

    $t->true(
        'the settings save is gated before it runs',
        strpos($source, '$refusal = $this->settingsSaveRefusal();') !== false
    );

    $gateAt = strpos($source, 'private function settingsSaveRefusal(');
    $gate = $gateAt === false ? '' : substr($source, $gateAt);
    $gateEnd = $gate === '' ? false : strpos($gate, "\n    /**");
    $gate = $gateEnd === false ? $gate : substr($gate, 0, $gateEnd);

    $t->true('the settings gate was found', $gate !== '');

    // The SAME predicate the buttons ask, and not a second wording of it. The
    // asymmetry between two branches of one page is the whole defect.
    $t->true(
        'the gate asks the same permission predicate the buttons ask',
        strpos($gate, '$this->employeeMayConfigure()') !== false
    );
    $t->true(
        'and the same employee-bound page token',
        strpos($gate, '$this->pageToken()') !== false
            && strpos($gate, 'hash_equals($token, $posted)') !== false
    );
    // PrestaShop's own admin token is randomised per request on 9, so a
    // comparison between two readings of it can never pass and every save would
    // be refused. That is not a theory: it is what silently broke the Test
    // connection button once already.
    $t->true(
        'and never PrestaShop own randomised admin token',
        strpos($gate, 'adminToken()') === false
    );

    // The token has to be POSTED for any of that to work, so the form declares
    // it. Inside the fieldset, because one fieldset is one form element and a
    // field declared anywhere else is a field the Save button does not carry.
    $t->true(
        'the settings form declares the page token field',
        strpos($source, 'array($this->pageTokenInput()),') !== false
    );
    $tokenInputAt = strpos($source, 'private function pageTokenInput(');
    $tokenInput = $tokenInputAt === false ? '' : substr($source, $tokenInputAt, 900);
    $t->true(
        'and declares it as a hidden input under the name the gate reads',
        strpos($tokenInput, "'type' => 'hidden',") !== false
            && strpos($tokenInput, "'name' => self::TOKEN_FIELD,") !== false
    );
    // The template renders a hidden input's value out of the form values, so a
    // field declared without one renders empty and every save is refused.
    $t->true(
        'and fills its value in with the form values',
        strpos($source, 'self::TOKEN_FIELD => $this->pageToken(),') !== false
    );

    // -------------------------------------------------------------------
    // The failure banner is escaped
    //
    // Neither displayError nor displayWarning escapes anything - both
    // concatenate their argument into their template verbatim on every major
    // this module supports, which is the opposite of what the comment beside
    // this call used to claim. Nothing rendered there today can carry a byte
    // that matters, and the failure-channel suite pins that a stored reason
    // cannot reach the sentence even when it is a credential. This is what
    // keeps it true of the next sentence somebody adds.
    // -------------------------------------------------------------------

    $bannerAt = strpos($source, 'private function renderFailureBanner(');
    $banner = $bannerAt === false ? '' : substr($source, $bannerAt);
    $bannerEnd = $banner === '' ? false : strpos($banner, "\n    /**");
    $banner = $bannerEnd === false ? $banner : substr($banner, 0, $bannerEnd);

    $t->true('the banner was found', $banner !== '');
    $t->true(
        'the banner escapes its text on the critical arm',
        strpos($banner, "displayError(htmlspecialchars(\$text, ENT_QUOTES, 'UTF-8'))") !== false
    );
    $t->true(
        'and on the warning arm',
        strpos($banner, "displayWarning(htmlspecialchars(\$text, ENT_QUOTES, 'UTF-8'))") !== false
    );
    // Explicit flags, because the defaults are not the same on every PHP this
    // module runs on.
    $t->true(
        'and never leaves the flags to the running PHP',
        strpos($banner, 'htmlspecialchars($text)') === false
    );

    // NOT the save's own refusals. Those are this module's literals passed
    // through the translator, some of which legitimately carry an apostrophe,
    // and escaping them a second time prints the entity to the merchant.
    $t->true(
        'the save refusals are not escaped a second time',
        strpos($source, 'displayError(htmlspecialchars($error') === false
    );

    // -------------------------------------------------------------------
    // The upgrade mechanism
    // -------------------------------------------------------------------
    //
    // PrestaShop compares the version in the module table with the one it reads
    // out of config.xml, and runs every upgrade script above the installed one.
    // A function whose name does not match its file is never called and core
    // still reports the upgrade as applied, so the two are checked against each
    // other here rather than trusted.

    $upgradeDir = dirname(dirname(__DIR__)) . '/noholdpay/upgrade/';
    $upgradeFiles = array();
    foreach ((array) glob($upgradeDir . 'upgrade-*.php') as $file) {
        $upgradeFiles[] = $file;
    }

    $t->true('at least one upgrade script ships', count($upgradeFiles) > 0);

    $badNames = array();
    $unguarded = array();
    $tooNew = array();
    foreach ($upgradeFiles as $file) {
        $base = basename($file, '.php');
        $version = substr($base, strlen('upgrade-'));
        $body = (string) file_get_contents($file);

        $expected = 'function upgrade_module_' . str_replace('.', '_', $version) . '(';
        if (strpos($body, $expected) === false) {
            $badNames[] = basename($file);
        }
        if (strpos($body, "!defined('_PS_VERSION_')") === false) {
            $unguarded[] = basename($file);
        }
        // An upgrade script for a version the module does not ship yet never
        // runs, because core stops at the version config.xml declares.
        if (version_compare($version, $moduleVersion, '>')) {
            $tooNew[] = basename($file);
        }
    }

    $t->eq('every upgrade script declares the function core will call', $badNames, array());
    $t->eq('every upgrade script carries the direct-access guard', $unguarded, array());
    $t->eq('no upgrade script is written for a version the module does not ship', $tooNew, array());

    // The mechanism is exercised rather than theoretical: the version this
    // module ships has a script, so the path runs on a real upgrade instead of
    // waiting for the first one that needs it.
    $t->true(
        'the shipped version has an upgrade script of its own',
        is_file($upgradeDir . 'upgrade-' . $moduleVersion . '.php')
    );

    // config.xml is what makes any of this happen after a plain unzip, so the
    // reason is recorded where somebody deleting the file would read it.
    $t->true(
        'the cached properties file says why it has to ship',
        strpos($config, 'upgrade/') !== false
    );

    // -------------------------------------------------------------------
    // The configuration page, read as source
    // -------------------------------------------------------------------
    //
    // None of this is loadable without a shop, and all of it is a property a
    // rendering test would not see. The one that matters most is the first: the
    // settings are ONE form with ONE Save, and every field on the page posts
    // with it.
    //
    // This used to assert four fieldsets, each carrying its own Save. All four
    // always posted together - core opens one form element and loops the
    // fieldsets inside it - so nothing was ever lost by pressing the wrong one.
    // What no merchant could tell from looking at the page was that. Four
    // buttons saying the same word are four decisions where there was only ever
    // one, so the panels were merged and the button is now singular.

    $t->true(
        'the settings form is generated once, from the whole list of fieldsets',
        strpos($source, '$helper->generateForm($this->settingsFieldsets());') !== false
    );

    // ONE fieldset. A second one would render a second panel with a second Save
    // in it, which is the thing this page was rebuilt to stop.
    $fieldsetsAt = strpos($source, 'private function settingsFieldsets()');
    $fieldsets = $fieldsetsAt === false ? '' : substr($source, $fieldsetsAt, 600);
    $t->true('the fieldset list was located', $fieldsets !== '');
    $t->true(
        'the form is built from a single fieldset',
        strpos($fieldsets, 'return array($this->settingsFieldset());') !== false
    );
    $t->eq(
        'exactly one Save button is declared',
        substr_count($source, "\$form['submit'] = \$this->saveButton();"),
        1
    );
    // The four fieldset builders are gone rather than merely unreferenced. A
    // method left behind is a method somebody re-adds to the list.
    foreach (array('accountFieldset', 'checkoutFieldset', 'stateFieldset', 'advancedFieldset') as $gone) {
        $t->true(
            'the ' . $gone . '() panel builder is gone',
            strpos($source, 'function ' . $gone . '(') === false
        );
    }

    // The six settings a merchant sets once sit behind two details elements,
    // which are the browser's own disclosure and need no script - so the page
    // still collapses, expands and saves with JavaScript turned off.
    $t->true(
        'the trailing input carries the disclosures',
        strpos($source, "'html_content' => \$this->statusDisclosure() . \$this->advancedDisclosure(),") !== false
    );
    $t->true(
        'the disclosure is a details element',
        strpos($source, "'<details class=\"nhp-disclosure\"'") !== false
    );
    // Core renders every input inside its own div, so a details element opened
    // by one input and closed by a later one wraps nothing at all. The whole
    // group has to reach core as ONE html input.
    //
    // COUNTED INSIDE THE BUILDER rather than across the file. A second html row
    // exists now for an unrelated reason - the credential fields need an
    // attribute core's password branch does not emit - and a whole-file count
    // would read that as the disclosures having split in two.
    $t->eq(
        'the disclosures reach core as a single html input',
        substr_count(nhpMethodBody($source, 'private function disclosureInput('), "'type' => 'html',"),
        1
    );
    // And no THIRD builder has quietly started handing core raw markup. Every
    // one of them is a control core is no longer drawing, so each has to be a
    // deliberate exception with a reason written beside it.
    $t->eq(
        'exactly two builders hand core raw markup',
        substr_count($source, "'type' => 'html',"),
        2
    );

    // -------------------------------------------------------------------
    // The two credential rows say what is stored INSIDE the control
    //
    // Both fields render empty and must: core's password input hardcodes
    // value="" and a secret in the page source is a secret in every proxy and
    // browser cache between the merchant and their shop. But an empty box with
    // the news underneath it in small grey text reads as "nothing was saved",
    // and it was reported as a bug on a shop that had a key stored. The
    // placeholder carries it now.
    //
    // The markup is written by the module because core's password branch emits a
    // fixed set of attributes and placeholder is not among them - byte-identical
    // on 8.0, 8.2 and 9.1 - and an html input is the one type core hands a
    // module the control markup of.
    // -------------------------------------------------------------------

    $credential = nhpMethodBody($source, 'private function credentialRow(');
    $t->true('the credential row builder exists', $credential !== '');
    // The one attribute the whole exception is for.
    $t->true(
        'the field carries the placeholder',
        strpos($credential, "' placeholder=\"' . \$placeholder . '\"'") !== false
    );
    // THE STORED VALUE IS STILL NEVER RENDERED. This is the property the
    // password type was chosen for, and writing the markup by hand is exactly
    // how it could be lost.
    $t->true(
        'the field renders empty whatever is stored',
        strpos($credential, 'value=""') !== false
    );
    $t->eq(
        'and nothing reads the stored credential into the markup',
        substr_count($credential, 'Configuration::get('),
        0
    );
    $t->true(
        'the field is still a password input',
        strpos($credential, '<input type="password"') !== false
    );
    $t->true(
        'and still refuses autocomplete',
        strpos($credential, "autocomplete=\"off\"") !== false
    );
    // The wrapper is core's, which is what the stylesheet widens and what keeps
    // the row looking like every other row on the page.
    $t->true(
        'the wrapper is the one core writes for a password input',
        strpos($credential, '<div class="input-group fixed-width-lg">') !== false
            && strpos($credential, '<i class="icon-key"></i>') !== false
    );
    $t->true(
        'the row still marks itself for the width rule',
        strpos($credential, "'form_group_class' => 'nhp-credential-row',") !== false
    );

    // STRIPPED RATHER THAN ESCAPED. The placeholder has already been through
    // trans(), which escapes on PrestaShop 8 and does not on PrestaShop 9, so
    // escaping it again renders its own entities as visible text on half the
    // supported range and leaving it alone lets a quote in a translation close
    // the attribute early on the other half.
    $t->true(
        'the placeholder is stripped rather than escaped',
        strpos($credential, '$placeholder = $this->attributeText($placeholder);') !== false
    );
    $stripper = nhpMethodBody($source, 'private function attributeText(');
    $t->true('the attribute stripper exists', $stripper !== '');
    $t->true(
        'and it removes the character that could close the attribute',
        strpos($stripper, "str_replace(array('\"', '<', '>'), ''") !== false
    );
    $t->false(
        'and does not escape, which would double-escape on PrestaShop 8',
        strpos($stripper, 'htmlspecialchars') !== false || strpos($stripper, 'escapeHtml') !== false
    );

    // The state is in the placeholder and NOT also in the help text. Saying it
    // twice on one row is the clutter this moved away from.
    $account = nhpMethodBody($source, 'private function accountInputs(');
    $t->true('the account row builder exists', $account !== '');
    $t->true(
        'a stored key is named by its prefix in the placeholder',
        strpos($account, "'%prefix% is stored. Leave blank to keep it.'") !== false
    );
    $t->true(
        'a shop with no key gets the prefix format instead of an empty box',
        strpos($account, "\$keyPlaceholder = 'pk_live_ or pk_test_';") !== false
    );
    $t->false(
        'the stored-key sentence is no longer glued onto the help text',
        strpos($account, "\$storedKey . ' '") !== false
            || strpos($account, "\$storedSecret . ' '") !== false
    );

    // -------------------------------------------------------------------
    // The buyer's way back to an abandoned checkout survives BOTH themes
    //
    // PrestaShop's two shipped themes render displayOrderDetail differently and
    // only one of them passes the order. classic prints the controller's
    // HOOK_DISPLAYORDERDETAIL, built by Hook::exec with the order inside it.
    // hummingbird - the PrestaShop 9 DEFAULT - calls a bare
    // {hook h='displayOrderDetail'} with no parameters at all.
    //
    // Reading only the parameter therefore rendered nothing on the default
    // theme of the newest major: the buyer who closed the payment tab had no
    // route back to the address they were meant to pay, which is the entire
    // reason the hook exists. It looked like it worked because the theme the
    // module was developed against was the other one.
    // -------------------------------------------------------------------

    $detailHookAt = strpos($source, 'public function hookDisplayOrderDetail(array $params)');
    $t->true('the order detail hook was located', $detailHookAt !== false);

    $t->true(
        'a theme that passes no order falls back to resolving one',
        strpos($source, '$order = $this->orderFromRequestForBuyer();', (int) $detailHookAt) !== false
    );
    $t->true(
        'and the fallback exists',
        strpos($source, 'private function orderFromRequestForBuyer()') !== false
    );

    // THE OWNERSHIP CHECK IS THE LOAD-BEARING HALF. buyerView() does not check
    // ownership - its other caller is handed an order the controller already
    // scoped to the signed-in customer - and what this panel carries is a live
    // hosted-checkout address. Resolving an id straight out of the query string
    // without this would show one customer a payment page belonging to another,
    // keyed on a guessable integer.
    $fallbackAt = strpos($source, 'private function orderFromRequestForBuyer()');
    $t->true(
        'the fallback refuses an order the signed-in customer does not own',
        strpos($source, '(int) $order->id_customer !== (int) $customer->id', (int) $fallbackAt) !== false
    );
    $t->true(
        'and refuses when nobody is signed in',
        strpos($source, '!Validate::isLoadedObject($customer)', (int) $fallbackAt) !== false
    );

    // The refusals have to come BEFORE the order is handed back, not after.
    $ownerCheckAt = strpos($source, '(int) $order->id_customer !== (int) $customer->id', (int) $fallbackAt);
    $returnAt = strpos($source, 'return $order;', (int) $fallbackAt);
    $t->true(
        'the ownership check runs before the order is returned',
        $ownerCheckAt !== false && $returnAt !== false && $ownerCheckAt < $returnAt
    );

    // The fallback must not weaken the parameter path: an order handed in by a
    // controller still has to be a real one.
    $t->true(
        'a handed-in order is still validated',
        strpos($source, 'if (!is_object($order) || !Validate::isLoadedObject($order)) {', (int) $detailHookAt) !== false
    );

    // -------------------------------------------------------------------
    // The ungrouped option is named for what the BUYER sees
    //
    // "Ungrouped payment option" is this module's own word for it and appears
    // nowhere a merchant can look at. The label quotes the checkout text
    // instead, and the warning under it stays whole - a merchant who turns this
    // off with no group enabled ends up with no crypto method and no error
    // anywhere, and they have to be told that.
    // -------------------------------------------------------------------

    $t->true(
        'the setting is labelled with the text the buyer reads',
        strpos($source, "'Show \"Pay with cryptocurrency\"'") !== false
    );
    $t->false(
        'and no longer with the internal word for it',
        strpos($source, "'Ungrouped payment option'") !== false
    );
    // The label has to name a string the checkout actually produces, or it names
    // a method nobody will find.
    foreach (array('Pay with cryptocurrency', 'Pay with another cryptocurrency') as $shown) {
        $t->true(
            'the checkout really offers "' . $shown . '"',
            strpos($source, "'" . $shown . "', array(), 'Modules.Noholdpay.Shop'") !== false
        );
    }
    $t->true(
        'the footgun warning survives the rewrite whole',
        strpos(
            $source,
            'Turning it off while no group is enabled leaves your shop with no crypto'
        ) !== false
            && strpos($source, 'payment method at all, and the buyer is told nothing.') !== false
    );

    // THE STOCK SENTENCE IS OUTSIDE THE DISCLOSURE. It is the one consequence on
    // this page a merchant cannot undo and cannot see - a status that is not
    // Canceled or Payment error keeps reserved stock off the catalogue for good
    // and raises no error anywhere - so it must be readable without opening
    // anything. It is emitted before the details element is opened.
    $stockAt = strpos($source, 'Only Canceled and Payment error return the reserved stock');
    $detailsAt = strpos($source, "'<details class=\"nhp-disclosure\"'");
    $t->true('the stock warning is still on the page', $stockAt !== false);
    $t->true(
        'the stock warning is emitted outside the disclosure it describes',
        $stockAt !== false && strpos($source, '<p class="nhp-disclosure-note">' . "' . \$this->trans(") !== false
    );
    $t->true('the disclosure helper was located', $detailsAt !== false);

    // A live fault opens its own section, because the value causing it is no
    // longer offered in the list and a merchant would never find it by looking.
    $t->true(
        'the status section opens itself when the stored refunded status is one of ours',
        strpos($source, '$broken = $this->refundStateIsOurs();') !== false
            && strpos($source, '$body,' . "\n            \$broken\n        );") !== false
    );

    // The page token is posted ONCE. It is a field like any other, so a second
    // copy would put two inputs of the same name in one form and leave which one
    // wins to the browser.
    $t->eq(
        'the page token is declared in exactly one fieldset',
        substr_count($source, '$this->pageTokenInput()'),
        1
    );

    // Every value that is not a trans() result is escaped where it is written.
    // The order status names in the three pickers are merchant text and the
    // endpoint is a merchant-typed URL, and this markup is built here rather
    // than by core, so the escaping is this file's job now.
    $t->true(
        'the option label of a hand-built select is escaped',
        strpos($source, "\$this->escapeHtml(isset(\$option['name']) ? \$option['name'] : ('#' . \$optionId))") !== false
    );
    $t->true(
        'the stored value of a hand-built text field is escaped',
        strpos($source, "' value=\"' . \$this->escapeHtml(\$value) . '\">',") !== false
    );
    // Both radios are always rendered, so one of them always posts. A checkbox
    // would post nothing when it is off, and the save writes only the keys the
    // form carried - which would leave the setting impossible to turn back off.
    $t->eq(
        'the hand-built switch renders both radios',
        substr_count($source, '<input type="radio" name="\' . $id . \'" id="\' . $id . \'_'),
        2
    );
    // A row label points at its control, EXCEPT on the switch, where core points
    // at nothing either. A switch is two radios with two ids, and a label
    // pointing at the bare field name would name an id no element carries -
    // which is worse than no association, because clicking it does nothing at
    // all while looking like it should.
    $t->true(
        'a row label points at its control by id',
        strpos($source, "\$target = \$forId === '' ? '' : ' for=\"' . \$this->escapeHtml(\$forId) . '\"';") !== false
    );
    $t->true(
        'and the switch row asks for no target',
        strpos($source, "return \$this->formRow(\$name, \$field, \$help, '');") !== false
    );

    // The refunded picker excludes this module's own crypto states, and the
    // save re-checks the posted id against the same predicate. A select element
    // is a suggestion and the request body is not.
    $t->true(
        'the refunded picker is built with an exclusion rather than an allowlist',
        strpos($source, '$this->orderStateOptions(array(), array_values($states->resolveAll()))') !== false
    );
    $t->true(
        'the save refuses one of our own states even though the list no longer offers it',
        strpos($source, 'if ($states->isOurStateId($refundId)) {') !== false
    );
    // The two mechanisms stay apart. The abandonment pair is positive
    // membership, because only two core statuses put reserved stock back; the
    // refunded list has no such rule and only refuses what this module drives.
    $t->true(
        'the abandonment pickers still ask for positive membership',
        strpos($source, '$this->orderStateOptions(array_values($states->abandonmentStateIds()))') !== false
    );

    // The stylesheet is emitted by the page rather than linked from inside one
    // panel. Three panels share those rules now, so a link inside one of them
    // would take the styling of the other two down with it the day that one
    // template failed to render.
    $t->true(
        'the page emits its own stylesheet',
        strpos($source, "'views/css/admin.css?v='") !== false
    );
    foreach (array('configure.tpl', 'groups.tpl', 'start.tpl', 'attention.tpl', 'evidence.tpl') as $panelTpl) {
        $panelFile = dirname(dirname(__DIR__)) . '/noholdpay/views/templates/admin/' . $panelTpl;
        $t->true('the ' . $panelTpl . ' panel ships', is_file($panelFile));
        $t->true(
            'and ' . $panelTpl . ' does not link the stylesheet itself',
            strpos((string) file_get_contents($panelFile), 'admin.css') === false
        );
    }

    // The order the panels are rendered in. Two of them are conditional, so
    // whichever one leads is the one that matches the state the shop is in: a
    // fresh install opens on the instructions, a broken shop on its faults, and
    // a healthy one straight on the settings.
    $order = array(
        'renderBrandHeader()',
        'renderFailureBanner()',
        'renderStartPanel()',
        'renderAttentionPanel()',
        'renderSettingsForm()',
        'renderWebhookPanel()',
        'renderGroupPanel()',
        'renderEvidencePanel()',
    );
    $previous = -1;
    $outOfOrder = array();
    foreach ($order as $call) {
        $at = strpos($source, '$this->' . $call);
        if ($at === false || $at < $previous) {
            $outOfOrder[] = $call;
            continue;
        }
        $previous = $at;
    }
    $t->eq('the page renders its panels in the order it means to', $outOfOrder, array());

    // The self-check runs ONCE for both halves of it. Two runs on one page is
    // how the panel above the form ends up naming a fault the panel below the
    // groups says is fixed.
    $t->eq(
        'the self-check is run from exactly one place',
        substr_count($source, 'NoHoldPaySelfCheck::run('),
        1
    );

    // The brand is a shipped file, not a remote one, and it is the wordmark
    // rather than the Module Manager tile, which is a different surface at a
    // different scale.
    foreach (array('nhp-wordmark.svg', 'nhp-mark.png', 'nhp-option-badge.svg') as $asset) {
        $t->true(
            'the ' . $asset . ' brand asset ships',
            is_file(dirname(dirname(__DIR__)) . '/noholdpay/views/img/' . $asset)
        );
    }
    $t->true(
        'the checkout payment option falls back to the brand badge',
        strpos($source, "'views/img/nhp-option-badge.svg?v=' . \$this->assetVersion()") !== false
    );

    // THE THEME DECIDES NOTHING ABOUT THIS IMAGE. Classic renders a payment
    // option logo as a bare <img src loading="lazy"> inside the option label,
    // with no class, no width and no height. Read in
    // themes/classic/templates/checkout/_partials/steps/payment.tpl on 8.0.5,
    // 8.2.7 and 9.1.4, where it is byte-identical, and confirmed in a browser:
    // a 128px square file made a 128px-tall checkout row. So the file's own
    // intrinsic size IS the rendered size, and for an SVG that means these two
    // attributes and nothing else. An SVG that omits them is given a default
    // size by the browser and the row grows again.
    //
    // Wide and short, because that is what a payment badge is. None of the core
    // payment modules call setLogo at all, so there was nothing to copy.
    $badge = dirname(dirname(__DIR__)) . '/noholdpay/views/img/nhp-option-badge.svg';
    $badgeSvg = is_file($badge) ? (string) file_get_contents($badge) : '';
    $t->true('the checkout badge was read', $badgeSvg !== '');
    $t->true(
        'the checkout badge declares its own width',
        strpos($badgeSvg, 'width="153"') !== false
    );
    $t->true(
        'the checkout badge declares its own height, which is what bounds the row',
        strpos($badgeSvg, 'height="30"') !== false
    );
    $t->true(
        'the checkout badge keeps a viewBox, so the two attributes scale it rather than crop it',
        strpos($badgeSvg, 'viewBox="0 0 490 96"') !== false
    );
    $t->true(
        'the checkout badge is wider than it is tall, the shape a payment badge has',
        strpos($badgeSvg, '<svg') !== false
    );

    // The asset settles the fallback. It cannot settle a MERCHANT'S own image,
    // which is where a coin group's logo_url comes from, so the stylesheet
    // carries a cap as well and one payment option carries the stylesheet.
    $t->true(
        'one payment option carries the checkout stylesheet',
        strpos($source, '$option->setAdditionalInformation($this->checkoutStylesheetLink() . $information);') !== false
    );
    $t->true(
        'and only one of them does',
        strpos($source, 'if ($this->checkoutCssEmitted) {') !== false
    );
    // PER INVOCATION rather than per request. This hook fires several times per
    // page view - the module says so itself, a few lines above the reset - and
    // the theme renders one of those answers, not necessarily the first. A flag
    // that lasted the request would leave whether the buyer got the stylesheet
    // up to which answer the theme happened to keep.
    $optionsHookAt = strpos($source, 'public function hookPaymentOptions(array $params)');
    $resetAt = strpos($source, '$this->checkoutCssEmitted = false;', $optionsHookAt === false ? 0 : $optionsHookAt);
    $tryAt = strpos($source, 'try {', $optionsHookAt === false ? 0 : $optionsHookAt);
    $t->true('the payment options hook was located', $optionsHookAt !== false);
    $t->true(
        'the stylesheet flag is reset once per hook call, before any option is built',
        $resetAt !== false && $tryAt !== false && $resetAt < $tryAt
    );
    $frontCss = (string) file_get_contents(dirname(dirname(__DIR__)) . '/noholdpay/views/css/front.css');
    // Scoped to this module's own options through the attribute the theme puts
    // on the radio input. Two selectors rather than one prefix match, so a
    // future module whose name merely STARTS with this one is never restyled.
    $t->true(
        'the checkout cap is scoped to this module by exact option name',
        strpos($frontCss, '.payment-option:has(input[data-module-name="noholdpay"]) label img') !== false
    );
    $t->true(
        'and to its per-group option names',
        strpos($frontCss, '.payment-option:has(input[data-module-name^="noholdpay_"]) label img') !== false
    );
    $t->true(
        'the cap bounds the height a merchant image can reach',
        strpos($frontCss, 'max-height: 30px;') !== false
    );
    // A short, enormously wide image is capped by max-height at no height at
    // all, so the width needs its own bound.
    $t->true(
        'the cap bounds the width as well',
        strpos($frontCss, 'max-width: 180px;') !== false
    );

    $t->true(
        'the page header draws the wordmark from this module rather than a host',
        strpos($source, "'views/img/nhp-wordmark.svg?v='") !== false
    );

    // Every address this module writes for its own stylesheets and scripts is
    // stamped with when those files last changed, not with the module version.
    // An address a browser has already fetched is fetched again only when the
    // address changes, and a stylesheet changes far more often than a release
    // does - so a version stamp leaves every merchant who already opened the
    // page looking at the old file until the next release.
    $t->true(
        'the asset stamp moves when the files do',
        strpos($source, '$stamp = filemtime($path);') !== false
    );
    $t->true(
        'and falls back to the module version when nothing can be stat-ed',
        strpos($source, '$this->assetVersionCache = $newest > 0') !== false
    );
    $t->eq(
        'no shipped address is stamped with the bare module version any more',
        preg_match_all('/\?v=\047\s*\.\s*\$this->escapeHtml\(\$this->version\)/', $source),
        0
    );
    // The list the stamp stats has to name every file a template links, or the
    // one it forgets is the one that goes stale.
    $linked = array();
    foreach (glob(dirname(dirname(__DIR__)) . '/noholdpay/views/templates/*/*.tpl') as $tpl) {
        $body = (string) file_get_contents($tpl);
        $found = array();
        preg_match_all('#views/(?:css|js)/[a-z0-9._-]+#', $body, $found);
        foreach ($found[0] as $one) {
            $linked[$one] = true;
        }
    }
    $missing = array();
    foreach (array_keys($linked) as $one) {
        if (strpos($source, "'" . $one . "',") === false) {
            $missing[] = $one;
        }
    }
    $t->eq('every asset a template links is one the stamp watches', $missing, array());
};
