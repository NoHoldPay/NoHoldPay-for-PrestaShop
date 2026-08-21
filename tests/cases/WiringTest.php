<?php
/**
 * Layer-1 cases for the wiring that hangs the reconciler and the failure
 * channel off requests that were already happening.
 *
 * The wiring itself lives in the module class and in the webhook controller,
 * neither of which can be loaded without a shop, so everything worth guarding
 * was put where it can be reached with nothing but PHP: the round-trip verdict
 * behind the Test webhook URL button, the maintenance pool query, the
 * background-sweep self-check, and the two shared rules the logger enforces -
 * that the debug toggle gates information and never an error, and that an
 * escalation cannot happen twice inside its window.
 *
 * What is left in the two files it cannot reach is checked by READING them,
 * because the properties that matter there are about ORDER: the reconciler runs
 * after the answer is decided and never before it, and the escalation memory
 * has exactly one implementation.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

/**
 * Stands in for PrestaShop's driver.
 *
 * Declared here rather than borrowed from another case file, because the runner
 * includes case files one at a time and a --filter run of this one would
 * otherwise fatal on a class that was never loaded.
 *
 * escape() is addslashes so the difference between an escaped and an unescaped
 * value is visible in an assertion.
 */
class NoHoldPayWiringFakeDb implements NoHoldPayDbHandle
{
    /** @var array every statement issued, in order */
    public $queries = array();

    /** @var array queued selectAll results */
    public $allQueue = array();

    /** @var int */
    public $error = 0;

    /**
     * @param string $value
     *
     * @return string
     */
    public function escape($value)
    {
        return addslashes($value);
    }

    /**
     * @param string $sql
     *
     * @return array|false
     */
    public function selectRow($sql)
    {
        $this->queries[] = $sql;

        return false;
    }

    /**
     * @param string $sql
     *
     * @return array|false
     */
    public function selectAll($sql)
    {
        $this->queries[] = $sql;
        $rows = array_shift($this->allQueue);

        return $rows === null ? array() : $rows;
    }

    /**
     * @param string $sql
     *
     * @return bool
     */
    public function write($sql)
    {
        $this->queries[] = $sql;

        return true;
    }

    /**
     * @return int
     */
    public function insertId()
    {
        return 1;
    }

    /**
     * @return int
     */
    public function affectedRows()
    {
        return 1;
    }

    /**
     * @return int
     */
    public function errorNumber()
    {
        return $this->error;
    }

    /**
     * @return string
     */
    public function last()
    {
        return $this->queries ? end($this->queries) : '';
    }
}

/**
 * Health-probe facts describing a shop whose address is fine.
 *
 * @param array $over
 *
 * @return array
 */
function nhpWiringFacts(array $over = array())
{
    $facts = array(
        'webhook_url' => 'https://shop.example.com/module/noholdpay/webhook?token=' . str_repeat('a', 32),
        'module_version' => '1.0.0',
        'ps_version' => '9.1.4',
        'php_version' => '8.5.8',
        'secret_configured' => true,
        'url_token_configured' => true,
    );

    foreach ($over as $key => $value) {
        $facts[$key] = $value;
    }

    return $facts;
}

/**
 * One normalised transport answer.
 *
 * @param int    $status
 * @param string $body
 * @param string $error
 *
 * @return array
 */
function nhpWiringResponse($status, $body = '', $error = '')
{
    return array('status' => $status, 'body' => $body, 'error' => $error);
}

/**
 * The body our own health probe answers with.
 *
 * Built from the same field names the webhook controller emits rather than
 * copied loosely, because the whole verdict turns on recognising it.
 *
 * @return string
 */
function nhpWiringProbeBody()
{
    $body = json_encode(array(
        'module' => 'noholdpay',
        'version' => '1.0.0',
        'ps_version' => '9.1.4',
        'php_version' => '8.5.8',
        'secret_configured' => true,
        'url_token_ok' => true,
    ));

    return is_string($body) ? $body : '';
}

/**
 * @param array  $checks
 * @param string $id
 *
 * @return string
 */
function nhpWiringStatusOf(array $checks, $id)
{
    foreach ($checks as $check) {
        if (isset($check['id']) && $check['id'] === $id) {
            return $check['status'];
        }
    }

    return 'missing';
}

/**
 * @param array  $checks
 * @param string $id
 *
 * @return string
 */
function nhpWiringDetailOf(array $checks, $id)
{
    foreach ($checks as $check) {
        if (isset($check['id']) && $check['id'] === $id) {
            return $check['detail'];
        }
    }

    return '';
}

return function ($t) {
    // -------------------------------------------------------------------
    // The maintenance pool query
    // -------------------------------------------------------------------
    //
    // A SUPERSET filter, and its one job is to be cheap without hiding a row
    // from the pass that re-filters it. Every assertion below is about one of
    // the two ways that can go wrong: a condition that excludes too much, or a
    // bound that is not really a bound.

    $db = new NoHoldPayWiringFakeDb();
    $store = new NoHoldPayStore($db);

    $rows = $store->reconcileCandidates(3, '2026-08-13 09:00:00', array('confirmed', 'refunded'), 10);
    $sql = $db->last();

    $t->eq('an empty result set reads as no candidates', $rows, array());
    $t->true('the pool is scoped to one shop', strpos($sql, 'id_shop = 3') !== false);
    $t->true(
        'a credited payment is never in the pool',
        strpos($sql, 'applied_at IS NULL') !== false
    );
    $t->true(
        'a row that never reached the platform is never in the pool',
        strpos($sql, "payment_id IS NOT NULL AND payment_id <> ''") !== false
    );
    $t->true(
        'the age bound reads the creation stamp',
        strpos($sql, "date_add <= '2026-08-13 09:00:00'") !== false
    );
    // The ORDER is the half that decides which rows a BOUNDED pool actually
    // hands over, and it has to be the same quantity the pass ages rows on.
    // Ordering on the creation stamp alone gives the front of the pool to rows
    // closed out long ago - they keep an old date_add forever and are refused on
    // every pass - until they outnumber the pool and the payment that genuinely
    // needs rescuing is never reached. Observed on a live shop: thirty-eight
    // closed-out rows held thirty-eight of forty slots and six real candidates
    // were invisible.
    $t->true(
        'the pool is ordered by the pass age anchor, not by the creation stamp alone',
        strpos($sql, 'ORDER BY GREATEST(`date_add`,') !== false
    );
    $t->true(
        'ties are broken on the row id so two shops sort alike',
        strpos($sql, ' ASC, id_nhp_payment ASC') !== false
    );
    $t->true(
        'the creation stamp is not the sole sort key any more',
        strpos($sql, 'ORDER BY date_add ASC') === false
    );

    // Standing assertion: ONE definition of what a row's age is. The pure pass
    // owns the column list; the statement above must be built from that list and
    // not from a second copy of it that can drift.
    foreach (NoHoldPayReconcile::anchorColumns() as $anchorColumn) {
        $t->true(
            'the age anchor in SQL carries the column ' . $anchorColumn,
            strpos($sql, '`' . $anchorColumn . '`') !== false
        );
    }

    // Every nullable member folded onto the one column the schema declares NOT
    // NULL. GREATEST answers NULL the moment any argument is NULL, and on MySQL
    // a NULL sort key sorts FIRST - so a row that had never failed and never
    // expired would jump the queue ahead of one that has been waiting for days.
    foreach (array('expires_at', 'expired_at', 'last_failure_at') as $nullableColumn) {
        $t->true(
            'the age anchor folds ' . $nullableColumn . ' onto the creation stamp',
            strpos($sql, 'COALESCE(`' . $nullableColumn . '`, `date_add`)') !== false
        );
    }
    $t->true('the read is bounded in the statement', strpos($sql, 'LIMIT 10') !== false);

    // The NULL arm is the whole reason this clause is written out rather than
    // left as a bare NOT IN. A NOT IN test against NULL answers NULL, not true,
    // so a row that never got a status back would be filtered out by the clause
    // meant to exclude the CLOSED ones - and a row with no status is exactly the
    // one the pass most needs to look at.
    $t->true(
        'a row with no status survives the closed-status filter',
        strpos($sql, "(status IS NULL OR status NOT IN ('confirmed','refunded'))") !== false
    );

    // A pass that examines a handful of rows must never be able to read a
    // shop's whole history into memory to do it.
    $db = new NoHoldPayWiringFakeDb();
    $store = new NoHoldPayStore($db);
    $store->reconcileCandidates(1, '2026-08-13 09:00:00', array(), 100000);
    $t->true(
        'the pool bound is clamped however large the caller asks for',
        strpos($db->last(), 'LIMIT ' . NoHoldPayStore::MAX_CANDIDATE_POOL) !== false
    );

    // Nothing is asked for, so nothing is asked. A statement issued here would
    // be a database round trip on every page load that wanted no rows.
    $db = new NoHoldPayWiringFakeDb();
    $store = new NoHoldPayStore($db);
    $t->eq('a zero bound returns nothing', $store->reconcileCandidates(1, '2026-08-13 09:00:00', array(), 0), array());
    $t->eq('a zero bound issues no statement', count($db->queries), 0);
    $t->eq(
        'a negative bound returns nothing',
        $store->reconcileCandidates(1, '2026-08-13 09:00:00', array(), -5),
        array()
    );
    $t->eq('a negative bound issues no statement', count($db->queries), 0);

    // With nothing to exclude the clause is absent entirely. It must not be left
    // in the template with an empty list, which is a syntax error, nor with an
    // unbound placeholder, which the statement assembler refuses.
    $db = new NoHoldPayWiringFakeDb();
    $store = new NoHoldPayStore($db);
    $store->reconcileCandidates(1, '2026-08-13 09:00:00', array(), 5);
    $t->true('an empty exclusion list omits the clause', strpos($db->last(), 'status NOT IN') === false);
    $t->true('an empty exclusion list still reads the pool', strpos($db->last(), 'applied_at IS NULL') !== false);
    $t->true('an empty exclusion list leaves no placeholder behind', strpos($db->last(), ':excluded') === false);

    // The status list is caller-supplied. It reaches SQL through the same
    // escaper every other value does, and anything unusable is dropped rather
    // than refused - the caller is maintenance riding on somebody else's page
    // load, and one bad entry costs an extra row in the pool, never that page.
    $db = new NoHoldPayWiringFakeDb();
    $store = new NoHoldPayStore($db);
    $store->reconcileCandidates(1, '2026-08-13 09:00:00', array("con'firmed"), 5);
    $t->true(
        'a status carrying a quote is escaped, not concatenated',
        strpos($db->last(), "status NOT IN ('con\\'firmed')") !== false
    );

    $db = new NoHoldPayWiringFakeDb();
    $store = new NoHoldPayStore($db);
    $store->reconcileCandidates(1, '2026-08-13 09:00:00', array('', null, 42, str_repeat('x', 33), 'expired'), 5);
    $t->true(
        'only the usable statuses reach the clause',
        strpos($db->last(), "status NOT IN ('expired')") !== false
    );

    $db = new NoHoldPayWiringFakeDb();
    $store = new NoHoldPayStore($db);
    $store->reconcileCandidates(1, '2026-08-13 09:00:00', array("has\0nul"), 5);
    $t->true(
        'a status carrying a null byte is dropped rather than truncated into the clause',
        strpos($db->last(), 'status NOT IN') === false
    );

    // The two arguments that decide WHICH rows come back are refused rather than
    // coerced. A shop id of zero would read every shop's payments, and a
    // datetime the database reads differently from PHP would shift the whole
    // age bound.
    $threw = false;
    try {
        $store->reconcileCandidates(0, '2026-08-13 09:00:00', array(), 5);
    } catch (\Throwable $e) {
        $threw = $e instanceof NoHoldPayStoreException;
    }
    $t->true('a shop id below one is refused', $threw);

    $threw = false;
    try {
        $store->reconcileCandidates(1, '13/08/2026', array(), 5);
    } catch (\Throwable $e) {
        $threw = $e instanceof NoHoldPayStoreException;
    }
    $t->true('an unparseable age bound is refused', $threw);

    // The rows come back exactly as the driver produced them. The pass re-filters
    // and re-sorts whatever it is handed, and a store that quietly reshaped the
    // pool would be a second selector nobody knew about.
    $db = new NoHoldPayWiringFakeDb();
    $db->allQueue[] = array(array('id_nhp_payment' => '7'), array('id_nhp_payment' => '9'));
    $store = new NoHoldPayStore($db);
    $t->eq(
        'the pool is handed back untouched',
        $store->reconcileCandidates(1, '2026-08-13 09:00:00', array(), 5),
        array(array('id_nhp_payment' => '7'), array('id_nhp_payment' => '9'))
    );

    // -------------------------------------------------------------------
    // The background-sweep self-check
    // -------------------------------------------------------------------

    // Only the two facts this check reads. The rest of the panel is exercised
    // where the whole fact set lives, and repeating it here would mean two
    // copies of a healthy shop to keep in step.
    $healthy = NoHoldPaySelfCheck::run(array('state_readable' => true));
    $t->eq(
        'a shop that has never swept still passes',
        nhpWiringStatusOf($healthy, 'maintenance_pass'),
        NoHoldPaySelfCheck::PASS
    );
    $t->true(
        'and is told why that is normal',
        strpos(nhpWiringDetailOf($healthy, 'maintenance_pass'), 'has not run on this shop yet') !== false
    );

    $facts = array('state_readable' => true, 'maintenance_ran_at' => '2026-08-13 09:00:00');
    $ran = NoHoldPaySelfCheck::run($facts);
    $t->eq(
        'a shop that has swept passes',
        nhpWiringStatusOf($ran, 'maintenance_pass'),
        NoHoldPaySelfCheck::PASS
    );
    $t->true(
        'and the merchant is shown when',
        strpos(nhpWiringDetailOf($ran, 'maintenance_pass'), '2026-08-13 09:00:00') !== false
    );

    // "We could not check" and "we checked and it is fine" must never render as
    // the same row, and this is the one branch where they could. A stamp on an
    // unreadable row is a contradiction, so the unreadable half has to win.
    $t->eq(
        'an unreadable row cannot report on the sweep',
        nhpWiringStatusOf(
            NoHoldPaySelfCheck::run(array('state_readable' => false, 'maintenance_ran_at' => '2026-08-13 09:00:00')),
            'maintenance_pass'
        ),
        NoHoldPaySelfCheck::FAIL
    );
    $t->eq(
        'and a missing readable flag is read as unreadable',
        nhpWiringStatusOf(NoHoldPaySelfCheck::run(array()), 'maintenance_pass'),
        NoHoldPaySelfCheck::FAIL
    );

    // The stamp is a database value rendered into a sentence, so it is bounded
    // and flattened before it gets there.
    $facts = array('state_readable' => true, 'maintenance_ran_at' => "2026-08-13\n09:00:00");
    $t->true(
        'a stamp carrying a newline cannot break the detail into two lines',
        strpos(nhpWiringDetailOf(NoHoldPaySelfCheck::run($facts), 'maintenance_pass'), "\n") === false
    );

    $facts = array('state_readable' => true, 'maintenance_ran_at' => str_repeat('9', 4000));
    $t->true(
        'a stamp of any length cannot bury the sentence that explains it',
        strlen(nhpWiringDetailOf(NoHoldPaySelfCheck::run($facts), 'maintenance_pass')) < 500
    );

    // -------------------------------------------------------------------
    // The Test webhook URL verdict: nothing was worth asking
    // -------------------------------------------------------------------
    //
    // The four outcomes exist because their fixes are unrelated. A single
    // "test failed" sends a merchant to check a secret when the address was
    // never reachable, which is the failure this whole button exists to end.

    $t->false(
        'an address that could not be built is not worth a request',
        NoHoldPayWebhookProbe::worthAttempting(nhpWiringFacts(array('webhook_url' => '')))
    );
    $t->false(
        'an address that is not http is not worth a request',
        NoHoldPayWebhookProbe::worthAttempting(nhpWiringFacts(array('webhook_url' => 'ftp://shop.example.com/x')))
    );
    $t->false(
        'a private address is not worth a request',
        NoHoldPayWebhookProbe::worthAttempting(nhpWiringFacts(array('webhook_url' => 'http://localhost/webhook')))
    );
    $t->true(
        'a public https address is worth a request',
        NoHoldPayWebhookProbe::worthAttempting(nhpWiringFacts())
    );
    $t->true(
        'a missing secret does not stop the request being worth making',
        NoHoldPayWebhookProbe::worthAttempting(nhpWiringFacts(array('secret_configured' => false)))
    );

    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(array('webhook_url' => '')));
    $t->eq('no address means no attempt', $verdict['outcome'], NoHoldPayWebhookProbe::NOT_ATTEMPTED);
    $t->false('no address is never ok', $verdict['ok']);
    $t->true(
        'and the merchant is told to save the page to mint one',
        strpos($verdict['message'], 'has no webhook address yet') !== false
    );

    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(array('webhook_url' => 'http://localhost/webhook')));
    $t->eq('a private address means no attempt', $verdict['outcome'], NoHoldPayWebhookProbe::NOT_ATTEMPTED);
    $t->true(
        'and the merchant is told no setting on the page can fix it',
        strpos($verdict['message'], 'not reachable from the internet') !== false
    );

    // A caller that decided not to make the request, and then asked anyway, has
    // learned nothing. That must not read as a healthy shop.
    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), null);
    $t->eq('a missing response is not a verdict', $verdict['outcome'], NoHoldPayWebhookProbe::NOT_ATTEMPTED);
    $t->false('a missing response is never ok', $verdict['ok']);
    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), 'nonsense');
    $t->eq('a response of the wrong shape is not a verdict', $verdict['outcome'], NoHoldPayWebhookProbe::NOT_ATTEMPTED);

    // -------------------------------------------------------------------
    // Could not be reached at all
    // -------------------------------------------------------------------

    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(0, '', 'Could not resolve host'));
    $t->eq('nothing answered', $verdict['outcome'], NoHoldPayWebhookProbe::UNREACHABLE);
    $t->false('nothing answered is never ok', $verdict['ok']);
    $t->true(
        'the host is named so the merchant knows what to look up',
        strpos($verdict['message'], 'shop.example.com') !== false
    );
    $t->true(
        'the certificate is named, because verifying it is what NoHoldPay does too',
        strpos($verdict['message'], 'certificate') !== false
    );
    $t->true(
        'the transport says what it saw',
        strpos($verdict['message'], 'Could not resolve host') !== false
    );
    $t->true(
        'and a shop that cannot call itself is told the test may be wrong',
        strpos($verdict['message'], 'refuse to let a shop call its own public address') !== false
    );

    // A status below a real HTTP code is the transport reporting nothing, not a
    // server answering. Reading it as an answer would send the merchant hunting
    // for a server that never spoke.
    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(0, 'partial body'));
    $t->eq('a zero status is unreachable whatever arrived', $verdict['outcome'], NoHoldPayWebhookProbe::UNREACHABLE);

    // The transport's own words are merchant-visible, so they go through the
    // module's one scrubber like everything else on this page.
    NoHoldPayLog::reset();
    NoHoldPayLog::addSecret('whsec_topsecretvalue');
    $verdict = NoHoldPayWebhookProbe::verdict(
        nhpWiringFacts(),
        nhpWiringResponse(0, '', 'refused while sending whsec_topsecretvalue')
    );
    $t->true(
        'a credential inside a transport error never reaches the page',
        strpos($verdict['message'], 'whsec_topsecretvalue') === false
    );
    NoHoldPayLog::reset();

    // -------------------------------------------------------------------
    // Reached, and it really was us
    // -------------------------------------------------------------------

    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(200, nhpWiringProbeBody()));
    $t->eq('our own probe answered', $verdict['outcome'], NoHoldPayWebhookProbe::REACHED_HEALTHY);
    $t->true('a shop with everything stored is ok', $verdict['ok']);
    $t->true(
        'the answer leads with the fact the merchant came for',
        strpos($verdict['message'], 'NoHoldPay can reach this shop.') === 0
    );

    // Reached is not the same as working. The remaining fault is a stored
    // credential, and the sentence for it belongs to the failure channel.
    $verdict = NoHoldPayWebhookProbe::verdict(
        nhpWiringFacts(array('secret_configured' => false)),
        nhpWiringResponse(200, nhpWiringProbeBody())
    );
    $t->eq('reached with no secret is still reached', $verdict['outcome'], NoHoldPayWebhookProbe::REACHED_HEALTHY);
    $t->false('but it is not ok', $verdict['ok']);
    $t->true(
        'and the secret is what the merchant is told to fix',
        strpos($verdict['message'], 'no webhook secret is stored') !== false
    );

    $verdict = NoHoldPayWebhookProbe::verdict(
        nhpWiringFacts(array('url_token_configured' => false)),
        nhpWiringResponse(200, nhpWiringProbeBody())
    );
    $t->false('reached with no url token is not ok', $verdict['ok']);
    $t->true(
        'and the token is what the merchant is told to mint',
        strpos($verdict['message'], 'No webhook URL token is stored') !== false
    );

    $verdict = NoHoldPayWebhookProbe::verdict(
        nhpWiringFacts(array('webhook_url' => 'http://shop.example.com/module/noholdpay/webhook?token=x')),
        nhpWiringResponse(200, nhpWiringProbeBody())
    );
    $t->eq('a plain http shop is still reached', $verdict['outcome'], NoHoldPayWebhookProbe::REACHED_HEALTHY);
    $t->true(
        'and is told every notification travels unencrypted',
        strpos($verdict['message'], 'unencrypted') !== false
    );

    // -------------------------------------------------------------------
    // Reached, but the token did not arrive with the request
    // -------------------------------------------------------------------

    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(404, 'url_token_mismatch'));
    $t->eq('the token gate refused', $verdict['outcome'], NoHoldPayWebhookProbe::REACHED_TOKEN_REFUSED);
    $t->false('a refused token is never ok', $verdict['ok']);
    $t->true(
        'and the merchant is pointed at whatever eats the query string',
        strpos($verdict['message'], 'removing the query string') !== false
    );
    $t->true(
        'and told nothing on this page can work around it',
        strpos($verdict['message'], 'Nothing on this page can work around it') !== false
    );

    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(404, "  url_token_mismatch \n"));
    $t->eq(
        'surrounding whitespace does not hide our own refusal',
        $verdict['outcome'],
        NoHoldPayWebhookProbe::REACHED_TOKEN_REFUSED
    );

    // The body is compared WHOLE. A themed error page can easily contain any
    // word this module answers with, and reading one as our own refusal sends
    // the merchant to fix a token that was never wrong.
    $verdict = NoHoldPayWebhookProbe::verdict(
        nhpWiringFacts(),
        nhpWiringResponse(404, '<html><body>url_token_mismatch is not the page you asked for</body></html>')
    );
    $t->eq(
        'a page merely containing the word is not our refusal',
        $verdict['outcome'],
        NoHoldPayWebhookProbe::REACHED_NOT_OURS
    );

    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(503, 'url_token_unreadable'));
    $t->eq(
        'a module that could not read its own token is a token refusal',
        $verdict['outcome'],
        NoHoldPayWebhookProbe::REACHED_TOKEN_REFUSED
    );
    $t->true(
        'and the merchant is sent to the database structure check',
        strpos($verdict['message'], 'database structure') !== false
    );

    // The same body under a SUCCESS status is a different and worse finding:
    // something rewrote the status, and NoHoldPay reads a success as delivered.
    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(200, 'url_token_unreadable'));
    $t->eq(
        'a refusal body under a success status is reported as not ours',
        $verdict['outcome'],
        NoHoldPayWebhookProbe::REACHED_NOT_OURS
    );
    $t->true(
        'a rewritten status is reported as a delivery NoHoldPay would stop retrying',
        strpos($verdict['message'], 'stop retrying') !== false
    );

    // -------------------------------------------------------------------
    // Reached, but something else answered
    // -------------------------------------------------------------------

    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(403, '<html>Forbidden</html>'));
    $t->eq('a forbidden answer is not ours', $verdict['outcome'], NoHoldPayWebhookProbe::REACHED_NOT_OURS);
    $t->true('the status is quoted', strpos($verdict['message'], 'HTTP 403') !== false);
    $t->true(
        'and the directory rules are named, because that is the usual cause',
        strpos($verdict['message'], 'directory rules') !== false
    );

    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(503, '<html>Maintenance</html>'));
    $t->eq('a maintenance page is not ours', $verdict['outcome'], NoHoldPayWebhookProbe::REACHED_NOT_OURS);
    $t->true(
        'and the merchant is told this module answers under maintenance anyway',
        strpos($verdict['message'], 'even under maintenance') !== false
    );

    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(404, '<html>Not found</html>'));
    $t->eq('a themed 404 is not ours', $verdict['outcome'], NoHoldPayWebhookProbe::REACHED_NOT_OURS);
    $t->true(
        'and friendly URLs are named',
        strpos($verdict['message'], 'friendly URLs') !== false
    );

    // The worst case of all: a 200 from something that is not us. NoHoldPay
    // reads a 200 as delivered and stops retrying, so this has to be loud.
    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(200, '<html>Welcome</html>'));
    $t->eq('a 200 from a page is not ours', $verdict['outcome'], NoHoldPayWebhookProbe::REACHED_NOT_OURS);
    $t->false('and it is certainly not ok', $verdict['ok']);
    $t->true(
        'and the merchant is told NoHoldPay would call that delivered',
        strpos($verdict['message'], 'stop retrying') !== false
    );

    $other = json_encode(array('module' => 'someone_else', 'url_token_ok' => true));
    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(200, (string) $other));
    $t->eq(
        'another module answering json is not ours',
        $verdict['outcome'],
        NoHoldPayWebhookProbe::REACHED_NOT_OURS
    );

    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(200, ''));
    $t->eq('an empty 200 is not ours', $verdict['outcome'], NoHoldPayWebhookProbe::REACHED_NOT_OURS);

    // The size test runs before the parse, so a page-sized body is never handed
    // to the decoder however well formed it happens to be.
    $huge = '{"module":"noholdpay","pad":"' . str_repeat('x', NoHoldPayWebhookProbe::MAX_PROBE_BODY) . '"}';
    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(200, $huge));
    $t->eq(
        'a page-sized body is not our probe whatever it decodes to',
        $verdict['outcome'],
        NoHoldPayWebhookProbe::REACHED_NOT_OURS
    );

    $verdict = NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(500, 'upstream error'));
    $t->eq('any other status is not ours', $verdict['outcome'], NoHoldPayWebhookProbe::REACHED_NOT_OURS);
    $t->true('and it is still named', strpos($verdict['message'], 'HTTP 500') !== false);

    // A driver that reports the status as a string is still reporting a status.
    $verdict = NoHoldPayWebhookProbe::verdict(
        nhpWiringFacts(),
        array('status' => '200', 'body' => nhpWiringProbeBody(), 'error' => '')
    );
    $t->eq(
        'a numeric string status is read',
        $verdict['outcome'],
        NoHoldPayWebhookProbe::REACHED_HEALTHY
    );

    $verdict = NoHoldPayWebhookProbe::verdict(
        nhpWiringFacts(),
        array('status' => null, 'body' => null, 'error' => null)
    );
    $t->eq('an unreadable response reads as unreachable', $verdict['outcome'], NoHoldPayWebhookProbe::UNREACHABLE);

    // Every answer carries the same four keys, whichever branch produced it, so
    // no caller has to test for their presence.
    $shapes = array(
        NoHoldPayWebhookProbe::verdict(nhpWiringFacts(array('webhook_url' => ''))),
        NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(0, '', 'x')),
        NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(200, nhpWiringProbeBody())),
        NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(404, 'url_token_mismatch')),
        NoHoldPayWebhookProbe::verdict(nhpWiringFacts(), nhpWiringResponse(403, 'no')),
    );
    foreach ($shapes as $index => $shape) {
        $t->true(
            'verdict ' . $index . ' carries an outcome, an ok flag, a status and a message',
            is_string($shape['outcome']) && is_bool($shape['ok'])
                && is_int($shape['status']) && is_string($shape['message']) && $shape['message'] !== ''
        );
        $t->true(
            'verdict ' . $index . ' says something a merchant can act on',
            strlen($shape['message']) > 60
        );
    }

    // -------------------------------------------------------------------
    // The debug toggle
    // -------------------------------------------------------------------
    //
    // It gates the informational level and nothing else. An error suppressed by
    // a logging preference is a fault nobody is ever told about, which is the
    // exact failure the merchant-visible channel exists to prevent.

    // The toggle the merchant sees and the key the logger reads have to be the
    // same string. They are declared in two files, and a drift between them is
    // completely silent: the checkbox saves, the logger keeps reading a key
    // nobody writes, and debug logging is simply switched off forever.
    $t->eq(
        'the stored toggle and the key the logger reads are one key',
        NoHoldPayLog::DEBUG_KEY,
        NoHoldPaySettings::KEY_DEBUG
    );

    $written = array();
    $sink = function ($message, $severity) use (&$written) {
        $written[] = array('message' => $message, 'severity' => $severity);
    };

    NoHoldPayLog::reset();
    NoHoldPayLog::setSink($sink);
    NoHoldPayLog::setDebug(false);

    $t->false('an informational line is suppressed with the toggle off', NoHoldPayLog::info('a sweep ran'));
    $t->eq('and nothing reached the sink', count($written), 0);

    $t->true('a warning is never suppressed', NoHoldPayLog::warning('a sweep stopped on an error'));
    $t->true('an error is never suppressed', NoHoldPayLog::error('maintenance_pass_failed', 'it broke'));
    $t->eq('both reached the sink', count($written), 2);

    $written = array();
    NoHoldPayLog::setDebug(true);
    $t->true('an informational line is written with the toggle on', NoHoldPayLog::info('a sweep ran'));
    $t->eq('and it reached the sink', count($written), 1);
    $t->eq('at the informational level', $written[0]['severity'], NoHoldPayLog::SEVERITY_INFO);

    NoHoldPayLog::reset();

    // -------------------------------------------------------------------
    // The one-shot escalation rule
    // -------------------------------------------------------------------
    //
    // Installed as the logger's gate, so a call site cannot escalate around it
    // by simply raising an error. Driven here through the logger rather than by
    // calling the gate directly, because that is the only path the rest of the
    // module uses.

    $written = array();
    $db = new NoHoldPayWiringFakeDb();
    $store = new NoHoldPayStore($db);
    $state = array();

    NoHoldPayLog::reset();
    NoHoldPayLog::setSink($sink);
    NoHoldPayLog::setDebug(false);
    NoHoldPayLog::setEscalationGate(function ($class, $window, $now) use ($store, &$state) {
        $decision = NoHoldPayFailures::escalateDecision($state, $class, $window, $now);
        if ($decision['escalate'] !== true) {
            return false;
        }
        $state = array_merge($state, $decision['state']);

        return true;
    });

    NoHoldPayLog::setClock(1000000);
    NoHoldPayLog::error('signature_mismatch', 'the secret does not match');
    $t->eq('the first occurrence escalates', $written[0]['severity'], NoHoldPayLog::SEVERITY_ERROR);

    NoHoldPayLog::setClock(1000060);
    NoHoldPayLog::error('signature_mismatch', 'the secret does not match');
    $t->eq(
        'the same class inside the window is written but not escalated',
        $written[1]['severity'],
        NoHoldPayLog::SEVERITY_WARNING
    );

    NoHoldPayLog::setClock(1000000 + NoHoldPayFailures::ESCALATION_WINDOW);
    NoHoldPayLog::error('signature_mismatch', 'the secret does not match');
    $t->eq(
        'the same class escalates again once the window has passed',
        $written[2]['severity'],
        NoHoldPayLog::SEVERITY_ERROR
    );

    // A different fault is not the same fault. Suppressing it would mean one
    // noisy class silenced every other for an hour.
    NoHoldPayLog::setClock(1000000 + NoHoldPayFailures::ESCALATION_WINDOW + NoHoldPayFailures::ESCALATION_MIN_GAP);
    NoHoldPayLog::error('schema_unverified', 'the tables cannot be proven');
    $t->eq(
        'a different class is spaced out rather than suppressed',
        $written[3]['severity'],
        NoHoldPayLog::SEVERITY_ERROR
    );

    // A gate that cannot answer must never mean yes, or a public endpoint mails
    // the merchant once per request.
    $written = array();
    NoHoldPayLog::setEscalationGate(function ($class, $window, $now) {
        throw new \RuntimeException('the state row is unreadable');
    });
    NoHoldPayLog::error('signature_mismatch', 'the secret does not match');
    $t->eq(
        'a gate that raises refuses the escalation',
        $written[0]['severity'],
        NoHoldPayLog::SEVERITY_WARNING
    );

    // The store-backed gate refuses rather than raising when it cannot write,
    // which is what the two entry points install.
    $db = new NoHoldPayWiringFakeDb();
    $db->error = 1054;
    $broken = new NoHoldPayStore($db);
    $t->false(
        'an unwritable state row refuses the escalation instead of raising',
        NoHoldPayFailures::escalate($broken, 1, 'signature_mismatch', null, 1000000)
    );
    $t->false(
        'a store of the wrong shape refuses rather than raising',
        NoHoldPayFailures::escalate('not a store', 1, 'signature_mismatch', null, 1000000)
    );
    $t->false(
        'and so does recording the banner',
        NoHoldPayFailures::record($broken, 1, 'signature_mismatch', 1000000)
    );

    NoHoldPayLog::reset();

    // -------------------------------------------------------------------
    // The wiring that cannot be loaded, read as source
    // -------------------------------------------------------------------
    //
    // Both properties below are about ORDER, which no runtime assertion reachable
    // from here can see. A reconciler that ran before the answer was decided
    // could turn a settled payment into a retry, and that is the one thing this
    // phase may never do.

    $moduleFile = dirname(dirname(__DIR__)) . '/noholdpay/noholdpay.php';
    $webhookFile = dirname(dirname(__DIR__)) . '/noholdpay/controllers/front/webhook.php';
    $module = is_file($moduleFile) ? (string) file_get_contents($moduleFile) : '';
    $webhook = is_file($webhookFile) ? (string) file_get_contents($webhookFile) : '';

    $t->true('the module file was read', $module !== '');
    $t->true('the webhook controller was read', $webhook !== '');

    // The sweep is invoked from exactly the two entry points a payment module
    // can be certain it is alive on, and from nowhere else.
    $t->eq(
        'the sweep is invoked twice, once per entry point',
        substr_count($module, 'runOpportunisticMaintenance') + substr_count($webhook, 'runOpportunisticMaintenance'),
        // Once as the declaration, once from the configuration page, once from
        // the webhook, plus the docblock reference in neither.
        3
    );

    // In the webhook, the answer array is built BEFORE the sweep runs, so there
    // is nothing left for the sweep to change.
    $answerAt = strpos($webhook, "\$answer = array(");
    $sweepAt = strpos($webhook, 'settle_maintenance');
    $t->true('the webhook decides its answer before it sweeps', $answerAt !== false && $sweepAt > $answerAt);

    // And the sweep is inside the wrapper whose whole job is that a failure in
    // it cannot change the answer.
    $t->true(
        'the webhook sweep runs inside the swallowing wrapper',
        strpos($webhook, "quietly('settle_maintenance'") !== false
    );

    // On the configuration page the same rule is spatial: the sweep is after
    // both panels have been rendered into the string that is returned.
    $formAt = strpos($module, 'renderSettingsForm()');
    $moduleSweepAt = strpos($module, '$this->runOpportunisticMaintenance(');
    $t->true(
        'the configuration page builds its panels before it sweeps',
        $formAt !== false && $moduleSweepAt > $formAt
    );

    // The escalation memory has exactly one implementation. A second one is how
    // a public endpoint starts mailing the merchant once per request again.
    $t->true(
        'the webhook escalates through the shared gate',
        strpos($webhook, 'NoHoldPayFailures::escalate(') !== false
    );
    $t->true(
        'and keeps no escalation memory of its own',
        strpos($webhook, 'last_escalated') === false
    );
    $t->true(
        'the webhook records the banner through the shared writer',
        strpos($webhook, 'NoHoldPayFailures::record(') !== false
    );
    $t->true(
        'and writes no banner column of its own',
        strpos($webhook, "'last_failure' =>") === false
    );
    $t->true(
        'the module installs the same gate for its own pages',
        strpos($module, 'NoHoldPayFailures::escalate(') !== false
    );

    // The pass is bounded by both of its bounds, and neither may be raised past
    // what the pass itself will accept.
    $t->true(
        'the sweep is bounded by a batch',
        strpos($module, 'self::MAINTENANCE_BATCH') !== false
    );
    $t->true(
        'the sweep is bounded by a wall clock',
        strpos($module, 'self::MAINTENANCE_BUDGET_SECONDS') !== false
    );

    // -------------------------------------------------------------------
    // The sweep proves the structure before it can credit anything
    //
    // It is the third credit-capable entry point and it was the one without
    // this. The notification endpoint proves the tables before it settles and
    // so does the Re-verify button, and both say why: the guard that stops one
    // payment being recorded twice is an index, and an index nobody verified is
    // one that may not be there. The sweep credits through the SAME settle
    // object as the other two, from a page the merchant simply opened.
    //
    // Two properties, and the order between them is the point of the second.
    // -------------------------------------------------------------------

    $sweepBody = $moduleSweepAt === false ? '' : substr($module, $moduleSweepAt);
    $passAt = strpos($module, 'public function runOpportunisticMaintenance(');
    $pass = $passAt === false ? '' : substr($module, $passAt);
    $passEnd = $pass === '' ? false : strpos($pass, "\n    /**");
    $pass = $passEnd === false ? $pass : substr($pass, 0, $passEnd);

    $t->true('the sweep body was found', $pass !== '' && $sweepBody !== '');

    $schemaAt = strpos($pass, 'NoHoldPaySchema::isCurrent(');
    $t->true('the sweep proves its own tables', $schemaAt !== false);

    // Memoised and not forced. The self-check panel on the page this rides has
    // already asked in the same request, and forcing a second read of
    // information_schema on every sweep buys an answer that cannot have
    // changed.
    $t->true(
        'and asks for the answer this request already has',
        strpos($pass, 'NoHoldPaySchema::isCurrent(null, false)') !== false
    );

    // BEFORE the candidates are selected, because everything the pass does with
    // a candidate writes - it credits, or it closes an order out, and both land
    // in the tables that could not be proven.
    $candidatesAt = strpos($pass, 'reconcileCandidates(');
    $t->true(
        'and proves them before it selects anything to act on',
        $schemaAt !== false && $candidatesAt !== false && $candidatesAt > $schemaAt
    );

    // AFTER the retention delete, so a shop with a damaged structure still has
    // its delivery history pruned. That delete is what the throttle stamp was
    // originally minted for and it touches no payment.
    $pruneAt = strpos($pass, '$reconciler->prune()');
    $t->true(
        'and prunes before it refuses',
        $pruneAt !== false && $schemaAt > $pruneAt
    );

    // An unproven structure is REPORTED. A safety net that silently declines to
    // run is a fault nobody is ever told about, which is the failure the whole
    // merchant-visible channel exists to prevent - so this line is not gated by
    // the debug toggle the ordinary sweep line is.
    $t->true(
        'a sweep that refused says so',
        strpos($pass, '$this->reportSchemaUnverifiedSweep(') !== false
    );
    $reportAt = strpos($module, 'private function reportSchemaUnverifiedSweep(');
    $report = $reportAt === false ? '' : substr($module, $reportAt, 1400);
    $t->true(
        'and says so at a level the debug toggle does not gate',
        strpos($report, 'NoHoldPayLog::warning(') !== false
    );

    // -------------------------------------------------------------------
    // The sweep re-binds orders that were created without a link
    //
    // The checkout creates the PrestaShop order and then binds it, and a read
    // that fails between those two steps leaves an order in the awaiting status
    // holding its reserved stock, named by nothing. Both of this module's order
    // panels resolve an order to its payment THROUGH the link table, so it is
    // invisible, and the pass walks the other way and finds an empty order set,
    // so it does nothing either. Until this, only the buyer coming back could
    // fix it - and the buyer had just been sent away rather than to pay.
    // -------------------------------------------------------------------

    $t->true(
        'the sweep repairs a payment whose orders are not linked to it',
        strpos($pass, '$this->bindOrphanedOrders($store, $rows);') !== false
    );

    // BEFORE the pass runs, because a payment with no order set is one the pass
    // can do nothing useful with: it settles through that set and closes out
    // through it too.
    $bindAt = strpos($pass, '$this->bindOrphanedOrders(');
    $runAt = strpos($pass, '$reconciler->run(');
    $t->true(
        'and repairs before the pass acts on the same rows',
        $bindAt !== false && $runAt !== false && $runAt > $bindAt
    );

    $repairAt = strpos($module, 'private function bindOrphanedOrders(');
    $repair = $repairAt === false ? '' : substr($module, $repairAt);
    $repairEnd = $repair === '' ? false : strpos($repair, "\n    /**");
    $repair = $repairEnd === false ? $repair : substr($repair, 0, $repairEnd);
    $t->true('the repair was found', $repair !== '');

    // Anchored on the reference the row stored FOR ITSELF, and on the cart
    // beside it. The reference column of the orders table is indexed without a
    // unique constraint, so two carts can collide on one reference and a
    // payment that adopted a stranger's order would move that order's status on
    // every later event.
    $t->true(
        'the repair binds by the reference the row itself stored',
        strpos($repair, "\$row['order_reference']") !== false
    );
    $t->true(
        'and never without one',
        strpos($repair, "\$reference === ''") !== false
    );
    $t->true(
        'and qualifies the reference with the cart',
        strpos($repair, '$this->ordersForReference($reference, $idCart)') !== false
    );

    $lookupAt = strpos($module, 'private function ordersForReference(');
    $lookup = $lookupAt === false ? '' : substr($module, $lookupAt, 1200);
    $t->true(
        'and the lookup puts the cart in the statement rather than only in a filter',
        strpos($lookup, '`id_cart` = ') !== false
    );
    // Master handle, query cache off. A cached answer here is a repair that
    // binds nothing and reports that it did.
    $t->true(
        'and reads master with the query cache off',
        strpos($lookup, 'Db::getInstance(true)->executeS($sql, true, false)') !== false
    );

    // Never a second payment behind one order. That is the shape a double
    // credit has, and it is the one thing a repair must not be able to create.
    $t->true(
        'the repair leaves an order that already names a payment alone',
        strpos($repair, '$store->paymentForOrder($idOrder) !== null') !== false
    );
    // And leaves the whole set alone rather than binding the rest of it. One
    // cart can be several orders under one reference, and splitting that set
    // across two payments is worse than the state being repaired. The check
    // covers the set before anything is written, so a refusal leaves nothing
    // half done.
    $claimAt = strpos($repair, '$claimed = false;');
    $writeAt = strpos($repair, '$store->linkOrder($idRow, $idOrder);');
    $t->true(
        'and refuses the whole set before it writes any of it',
        $claimAt !== false && $writeAt !== false && $writeAt > $claimAt
    );
    // And it does nothing at all for a payment that already has its orders,
    // which is also the cheap conjunct that keeps the ordinary case to one
    // indexed lookup.
    $t->true(
        'and does nothing for a payment that already has its orders',
        strpos($repair, '$store->ordersForPayment($idRow) !== array()') !== false
    );
};
