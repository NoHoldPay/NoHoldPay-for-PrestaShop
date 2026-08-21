<?php
/**
 * The merchant-visible failure channel.
 *
 * Three properties are under test and each one has a failure mode that costs
 * money rather than tidiness.
 *
 * THE COPY IS THE FEATURE. A merchant who is told "signature verification
 * failed" learns nothing and goes looking in the wrong place. So every class in
 * the vocabulary is asserted to carry its own sentence, and the sentences are
 * asserted to be distinct from each other, because two classes sharing one
 * sentence is the same as not having classified them at all.
 *
 * THE THROTTLE IS THE ONLY THING BETWEEN A PUBLIC ENDPOINT AND THE MERCHANT
 * INBOX. PrestaShop mails on a severity-3 entry BEFORE its own duplicate guard
 * runs, so the decision is tested from a table: allowed once, refused inside the
 * hour, allowed again after it, and never suppressing a genuinely different
 * cause that arrives in the same hour.
 *
 * NOTHING OPAQUE COMES BACK OUT. The banner is rendered on a page a merchant
 * screenshots into a support conversation, so a key, a secret and a signature
 * are fed into every entry point and every output is swept for their bytes.
 */

/**
 * Stands in for PrestaShop's driver, so the exact statement the store would have
 * sent is readable in an assertion.
 *
 * addslashes rather than the driver's own quoting, for the same reason the store
 * suite uses it: the property under test is that values reach SQL through the
 * handle, not which escaper the driver installs.
 */
class NoHoldPayFailuresFakeDb implements NoHoldPayDbHandle
{
    /** @var array every statement issued, in order */
    public $queries = array();

    /** @var array queued selectRow results, false when exhausted */
    public $rowQueue = array();

    /** @var bool what write() reports */
    public $writeResult = true;

    /** @var int the driver error number reported after each statement */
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
        $row = array_shift($this->rowQueue);

        return is_array($row) ? $row : false;
    }

    /**
     * @param string $sql
     *
     * @return array|false
     */
    public function selectAll($sql)
    {
        $this->queries[] = $sql;

        return array();
    }

    /**
     * @param string $sql
     *
     * @return bool
     */
    public function write($sql)
    {
        $this->queries[] = $sql;

        return $this->writeResult;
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
}

return function ($t) {
    // Credentials of the shapes this module actually handles. Every one of them
    // is fed into every entry point below, and the assertions look for the TAIL
    // rather than the whole value, so a partially redacted leak still fails.
    $key = 'pk_live_9f8e7d6c5b4a39281706f5e4d3c2b1a0';
    $keyTail = '706f5e4d3c2b1a0';
    $secret = 'whsec_s3cr3tvalue0123456789abcdefghij';
    $signature = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    // Every string anywhere in a returned structure, joined, so one assertion
    // can sweep a whole payload instead of naming its fields.
    $flatten = function ($value) use (&$flatten) {
        if (is_array($value)) {
            $out = '';
            foreach ($value as $key => $item) {
                $out .= ' ' . (string) $key . ' ' . $flatten($item);
            }

            return $out;
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }

        return '';
    };

    $leaks = function ($haystack, $needles) {
        foreach ($needles as $needle) {
            if (strpos($haystack, $needle) !== false) {
                return true;
            }
        }

        return false;
    };

    $credentials = array($key, $keyTail, $secret, $signature);

    $store = function (&$db) {
        $db = new NoHoldPayFailuresFakeDb();

        return new NoHoldPayStore($db);
    };

    // A fixed instant, so nothing here depends on when the suite is run. The
    // stored datetimes are built with date() and read back with strtotime(),
    // which is the same round trip the module makes, so the whole file is
    // independent of the host timezone.
    $now = 1770000000;
    $stamp = function ($at) {
        return date('Y-m-d H:i:s', $at);
    };

    // --- the vocabulary -------------------------------------------------------

    $classes = NoHoldPayFailures::classes();

    $t->eq('the vocabulary is a closed list of eighteen classes', count($classes), 18);
    $t->true(
        'the catch-all is in the list rather than being a silent default',
        in_array(NoHoldPayFailures::CLASS_UNKNOWN, $classes, true)
    );
    $t->eq(
        'the list has no duplicates',
        count(array_unique($classes)),
        count($classes)
    );

    $messages = array();
    $titles = array();
    foreach ($classes as $class) {
        $message = NoHoldPayFailures::adviceFor($class);
        $title = NoHoldPayFailures::titleFor($class);
        $severity = NoHoldPayFailures::severityFor($class);

        $t->true($class . ' carries a sentence', is_string($message) && $message !== '');
        $t->true($class . ' carries a heading', is_string($title) && $title !== '');
        $t->true(
            $class . ' carries one of the two severities',
            $severity === NoHoldPayFailures::SEVERITY_CRITICAL
                || $severity === NoHoldPayFailures::SEVERITY_WARNING
        );

        // Two sentences at least. One sentence describes the fault and reads as
        // informational, which is how a merchant ends up shipping the goods -
        // the second is where the instruction lives.
        $t->true(
            $class . ' says what to do as well as what is wrong',
            substr_count($message, '. ') >= 1 && substr_count($message, '.') >= 2
        );
        $t->true(
            $class . ' copy is plain ascii',
            preg_match('/\A[\x20-\x7E]+\z/', $message) === 1
        );
        // A prose semicolon joining two clauses is a house rule, not a style
        // note: this copy is read by merchants whose first language is not
        // English and it is pasted into support conversations.
        $t->false($class . ' copy joins no clauses with a semicolon', strpos($message, ';') !== false);
        $t->true(
            $class . ' fits the column the shop row stores it in',
            strlen($class) <= NoHoldPayStore::LEN_FAILURE
        );

        $messages[] = $message;
        $titles[] = $title;
    }

    $t->eq(
        'no two classes share a sentence',
        count(array_unique($messages)),
        count($messages)
    );
    $t->eq(
        'no two classes share a heading',
        count(array_unique($titles)),
        count($titles)
    );

    // The three sentences the whole feature exists for. Asserted by their
    // substance rather than byte for byte, so the copy can be improved without
    // the suite forbidding it, but a rewrite that stops naming the secret or the
    // page it lives on fails here.
    $t->true(
        'the missing-secret sentence names the secret and where to paste it',
        strpos(NoHoldPayFailures::adviceFor(NoHoldPayFailures::CLASS_NO_SECRET), 'webhook secret') !== false
            && strpos(NoHoldPayFailures::adviceFor(NoHoldPayFailures::CLASS_NO_SECRET), 'dashboard') !== false
    );
    $t->true(
        'the mismatch sentence names the secret rather than the signature check',
        strpos(
            NoHoldPayFailures::adviceFor(NoHoldPayFailures::CLASS_SIGNATURE_MISMATCH),
            'webhook secret'
        ) !== false
    );
    $t->true(
        'the skew sentence sends the merchant to the clock and not to the replay window',
        strpos(NoHoldPayFailures::adviceFor(NoHoldPayFailures::CLASS_TIMESTAMP_SKEW), 'clock') !== false
            && strpos(
                NoHoldPayFailures::adviceFor(NoHoldPayFailures::CLASS_TIMESTAMP_SKEW),
                'hides the problem'
            ) !== false
    );

    // --- classification -------------------------------------------------------

    $t->eq(
        'a bare reason is its own class',
        NoHoldPayFailures::classify('no_secret'),
        NoHoldPayFailures::CLASS_NO_SECRET
    );
    $t->eq(
        'a call-site prefix is stripped',
        NoHoldPayFailures::classify('webhook_no_secret'),
        NoHoldPayFailures::CLASS_NO_SECRET
    );
    $t->eq(
        'a variable tail is cut so two occurrences are one class',
        NoHoldPayFailures::classify('signature_mismatch:bodylen=512'),
        NoHoldPayFailures::CLASS_SIGNATURE_MISMATCH
    );
    $t->eq(
        'two different tails collapse to the same class',
        NoHoldPayFailures::classify('timestamp_skew:331s'),
        NoHoldPayFailures::classify('timestamp_skew:4s')
    );
    $t->eq(
        'the skew tail resolves to the skew class',
        NoHoldPayFailures::classify('timestamp_skew:331s'),
        NoHoldPayFailures::CLASS_TIMESTAMP_SKEW
    );
    $t->eq(
        'a prefixed reason with a tail resolves through both',
        NoHoldPayFailures::classify('webhook_signature_mismatch:bodylen=0'),
        NoHoldPayFailures::CLASS_SIGNATURE_MISMATCH
    );
    $t->eq(
        'a stripped signature header is its own class',
        NoHoldPayFailures::classify('no_signature_header'),
        NoHoldPayFailures::CLASS_NO_SIGNATURE_HEADER
    );
    $t->eq(
        'a malformed header is a different class from a stripped one',
        NoHoldPayFailures::classify('malformed_header'),
        NoHoldPayFailures::CLASS_MALFORMED_HEADER
    );
    $t->eq(
        'an empty body is its own class',
        NoHoldPayFailures::classify('empty_body'),
        NoHoldPayFailures::CLASS_EMPTY_BODY
    );
    $t->eq(
        'the delivery id refusal keeps the name the handler answers with',
        NoHoldPayFailures::classify(NoHoldPaySettle::COND_NO_DELIVERY_ID),
        NoHoldPayFailures::CLASS_NO_DELIVERY_ID
    );
    $t->eq(
        'the schema refusal keeps the name the handler answers with',
        NoHoldPayFailures::classify(NoHoldPaySettle::COND_SCHEMA_UNVERIFIED),
        NoHoldPayFailures::CLASS_SCHEMA_UNVERIFIED
    );

    // The re-verification verdicts, taken from the constants that define them so
    // a rename at the source cannot silently start arriving here as an unknown.
    $t->eq(
        'a transient verdict is an unreachable api and not a merchant fault',
        NoHoldPayFailures::classify('reverify_' . NoHoldPayVerify::TRANSIENT),
        NoHoldPayFailures::CLASS_API_UNREACHABLE
    );
    $t->eq(
        'a config verdict is a rejected key',
        NoHoldPayFailures::classify('reverify_' . NoHoldPayVerify::CONFIG),
        NoHoldPayFailures::CLASS_API_REJECTED
    );
    $t->eq(
        'a mode mismatch is its own class and not a generic configuration error',
        NoHoldPayFailures::classify('reverify_' . NoHoldPayVerify::MODE_MISMATCH),
        NoHoldPayFailures::CLASS_KEY_MODE_MISMATCH
    );
    $t->eq(
        'a mismatch verdict is about the amount and the reference',
        NoHoldPayFailures::classify('reverify_' . NoHoldPayVerify::MISMATCH),
        NoHoldPayFailures::CLASS_AMOUNT_MISMATCH
    );
    $t->eq(
        'a bare verdict with no prefix resolves the same way',
        NoHoldPayFailures::classify(NoHoldPayVerify::MODE_MISMATCH),
        NoHoldPayFailures::CLASS_KEY_MODE_MISMATCH
    );

    // Every settle refusal is one merchant instruction, so they share a sentence.
    $t->eq(
        'a named settle refusal resolves to the settle class',
        NoHoldPayFailures::classify('settle_' . NoHoldPaySettle::REFUSED_RECONCILE),
        NoHoldPayFailures::CLASS_SETTLE_REFUSED
    );
    $t->eq(
        'another named settle refusal resolves the same way',
        NoHoldPayFailures::classify('settle_' . NoHoldPaySettle::REFUSED_CURRENCY),
        NoHoldPayFailures::CLASS_SETTLE_REFUSED
    );
    // The one place a prefix carries a meaning on its own. A refusal added to the
    // settle layer later must not arrive here as an unknown warning, because
    // every one of them means money has moved and was not recorded.
    $t->eq(
        'a settle refusal this module has never seen still reports as a settle refusal',
        NoHoldPayFailures::classify('settle_some_refusal_added_later'),
        NoHoldPayFailures::CLASS_SETTLE_REFUSED
    );
    $t->eq(
        'a hold for a human is not the same class as a refusal',
        NoHoldPayFailures::classify('settle_manual_review'),
        NoHoldPayFailures::CLASS_MANUAL_REVIEW
    );
    $t->eq(
        'a post-credit failure is its own class, because money moved',
        NoHoldPayFailures::classify('post_credit_failure'),
        NoHoldPayFailures::CLASS_CREDIT_INCOMPLETE
    );
    $t->eq(
        'a reversal is its own class',
        NoHoldPayFailures::classify('payment_reversed'),
        NoHoldPayFailures::CLASS_PAYMENT_REVERSED
    );
    $t->eq(
        'the early-output fault is its own class',
        NoHoldPayFailures::classify('headers_already_sent'),
        NoHoldPayFailures::CLASS_HEADERS_SENT
    );

    // Everything unrecognised, and every shape that is not a reason at all.
    $t->eq('an empty reason is unknown', NoHoldPayFailures::classify(''), NoHoldPayFailures::CLASS_UNKNOWN);
    $t->eq('a null reason is unknown', NoHoldPayFailures::classify(null), NoHoldPayFailures::CLASS_UNKNOWN);
    $t->eq(
        'an array reason is unknown rather than a cast',
        NoHoldPayFailures::classify(array('reason')),
        NoHoldPayFailures::CLASS_UNKNOWN
    );
    $t->eq(
        'a boolean reason is unknown rather than a cast',
        NoHoldPayFailures::classify(true),
        NoHoldPayFailures::CLASS_UNKNOWN
    );
    $t->eq(
        'an unrecognised webhook reason is unknown rather than a guess',
        NoHoldPayFailures::classify('webhook_something_new'),
        NoHoldPayFailures::CLASS_UNKNOWN
    );
    $t->eq(
        'case and surrounding whitespace do not make a second class',
        NoHoldPayFailures::classify('  NO_SECRET  '),
        NoHoldPayFailures::CLASS_NO_SECRET
    );

    // --- the banner -----------------------------------------------------------

    $t->null('no state row means no banner', NoHoldPayFailures::banner(null, $now));
    $t->null('an unreadable state row means no banner', NoHoldPayFailures::banner('nope', $now));
    $t->null(
        'a row with nothing recorded means no banner',
        NoHoldPayFailures::banner(array('last_failure' => null, 'last_failure_at' => null), $now)
    );
    $t->null(
        'a row whose failure sanitises to nothing means no banner',
        NoHoldPayFailures::banner(array('last_failure' => '   ', 'last_failure_at' => $stamp($now)), $now)
    );

    $fresh = NoHoldPayFailures::banner(
        array('last_failure' => 'no_secret', 'last_failure_at' => $stamp($now - 30)),
        $now
    );
    $t->true('a recorded failure produces a banner', is_array($fresh));
    $t->eq('the banner names the class', $fresh['class'], NoHoldPayFailures::CLASS_NO_SECRET);
    $t->eq('a missing secret is critical', $fresh['severity'], NoHoldPayFailures::SEVERITY_CRITICAL);
    $t->eq(
        'the banner carries the class sentence unchanged while it is current',
        $fresh['message'],
        NoHoldPayFailures::adviceFor(NoHoldPayFailures::CLASS_NO_SECRET)
    );
    $t->eq('the banner echoes when it happened', $fresh['recorded_at'], $stamp($now - 30));
    $t->eq('the banner carries the age in seconds', $fresh['age_seconds'], 30);
    $t->false('a failure from half a minute ago is not stale', $fresh['stale']);
    $t->eq('the banner carries a heading', $fresh['title'], NoHoldPayFailures::titleFor('no_secret'));

    $warned = NoHoldPayFailures::banner(
        array('last_failure' => 'malformed_header', 'last_failure_at' => $stamp($now)),
        $now
    );
    $t->eq(
        'a header a scanner produces is a warning and not a critical banner',
        $warned['severity'],
        NoHoldPayFailures::SEVERITY_WARNING
    );

    // A row written by an older module version, or by a call site that stored a
    // raw reason. The banner re-classifies rather than trusting the column.
    $legacy = NoHoldPayFailures::banner(
        array('last_failure' => 'webhook_timestamp_skew', 'last_failure_at' => $stamp($now)),
        $now
    );
    $t->eq(
        'a stored reason still wearing its prefix is re-classified',
        $legacy['class'],
        NoHoldPayFailures::CLASS_TIMESTAMP_SKEW
    );

    // Staleness. The threshold sits well past the delivery ladder, so a banner
    // never goes quiet while the platform is still retrying the thing it names.
    $t->true(
        'the stale threshold is past the whole retry ladder',
        NoHoldPayFailures::STALE_AFTER > 35 * 3600
    );
    $justUnder = NoHoldPayFailures::banner(
        array(
            'last_failure' => 'no_secret',
            'last_failure_at' => $stamp($now - (NoHoldPayFailures::STALE_AFTER - 60)),
        ),
        $now
    );
    $t->false('one minute short of the threshold is still current', $justUnder['stale']);
    $t->eq(
        'and its sentence carries no age clause',
        $justUnder['message'],
        NoHoldPayFailures::adviceFor(NoHoldPayFailures::CLASS_NO_SECRET)
    );

    $stale = NoHoldPayFailures::banner(
        array(
            'last_failure' => 'no_secret',
            'last_failure_at' => $stamp($now - (NoHoldPayFailures::STALE_AFTER + 86400)),
        ),
        $now
    );
    $t->true('past the threshold the banner reports itself stale', $stale['stale']);
    $t->true(
        'the age travels inside the sentence and not only in a field a caller may ignore',
        strpos($stale['message'], 'days ago') !== false
    );
    $t->true(
        'the stale sentence still opens with the same advice',
        strpos($stale['message'], NoHoldPayFailures::adviceFor(NoHoldPayFailures::CLASS_NO_SECRET)) === 0
    );
    $t->eq('a stale banner keeps its class', $stale['class'], NoHoldPayFailures::CLASS_NO_SECRET);
    $t->true(
        'a stale banner names the number of days',
        strpos($stale['message'], ' 8 days ago') !== false
    );

    // A timestamp in the FUTURE is what a shop with the clock fault this module
    // reports would write. It must never read as long ago and go quiet.
    $future = NoHoldPayFailures::banner(
        array('last_failure' => 'timestamp_skew', 'last_failure_at' => $stamp($now + 90000)),
        $now
    );
    $t->false('a failure stamped in the future is not stale', $future['stale']);
    $t->true('and its age is reported as negative rather than clamped', $future['age_seconds'] < 0);

    $undated = NoHoldPayFailures::banner(
        array('last_failure' => 'no_secret', 'last_failure_at' => 'whenever'),
        $now
    );
    $t->eq('an unreadable timestamp is not echoed back', $undated['recorded_at'], '');
    $t->null('and there is no age to report', $undated['age_seconds']);
    $t->false('an undated failure fails towards being shown, not hidden', $undated['stale']);

    // --- the one-shot escalation ---------------------------------------------

    $first = NoHoldPayFailures::escalateDecision(null, 'no_secret', 3600, $now);
    $t->true('the first sighting of a class escalates', $first['escalate']);
    $t->eq('the decision names the class it throttled on', $first['class'], 'no_secret');
    $t->eq(
        'and it hands back exactly the two columns that remember it',
        array_keys($first['state']),
        array('last_escalated', 'escalated_at')
    );
    $t->eq('the remembered class is the canonical one', $first['state']['last_escalated'], 'no_secret');
    $t->eq('the remembered time is the instant it was allowed', $first['state']['escalated_at'], $stamp($now));

    $stateAfterFirst = array('last_escalated' => 'no_secret', 'escalated_at' => $stamp($now));

    $second = NoHoldPayFailures::escalateDecision($stateAfterFirst, 'no_secret', 3600, $now + 1);
    $t->false('the same class one second later is refused', $second['escalate']);
    $t->eq('a refusal writes nothing', $second['state'], array());

    $t->false(
        'the same class fifty nine minutes later is still refused',
        NoHoldPayFailures::escalateDecision($stateAfterFirst, 'no_secret', 3600, $now + 3540)['escalate']
    );
    $t->false(
        'the same class one second before the hour is refused',
        NoHoldPayFailures::escalateDecision($stateAfterFirst, 'no_secret', 3600, $now + 3599)['escalate']
    );
    $t->true(
        'the same class is allowed again once the hour has passed',
        NoHoldPayFailures::escalateDecision($stateAfterFirst, 'no_secret', 3600, $now + 3600)['escalate']
    );

    // A genuinely different cause inside the same hour is NOT suppressed. It is
    // only spaced out, because the state row has one slot and an unspaced
    // alternation between two classes would mail on every request.
    $t->true(
        'a different class inside the same hour is not suppressed',
        NoHoldPayFailures::escalateDecision($stateAfterFirst, 'schema_unverified', 3600, $now + 120)['escalate']
    );
    $t->eq(
        'and the slot then remembers the new class',
        NoHoldPayFailures::escalateDecision(
            $stateAfterFirst,
            'schema_unverified',
            3600,
            $now + 120
        )['state']['last_escalated'],
        'schema_unverified'
    );
    $t->false(
        'but a different class within the minimum gap is spaced out',
        NoHoldPayFailures::escalateDecision($stateAfterFirst, 'schema_unverified', 3600, $now + 5)['escalate']
    );
    $t->true(
        'the gap is short enough that a real second cause is barely delayed',
        NoHoldPayFailures::ESCALATION_MIN_GAP <= 300
    );
    $t->true(
        'a third class arriving after the gap is allowed too',
        NoHoldPayFailures::escalateDecision(
            array('last_escalated' => 'schema_unverified', 'escalated_at' => $stamp($now)),
            'payment_reversed',
            3600,
            $now + 61
        )['escalate']
    );

    // Everything ambiguous refuses, except a row carrying no usable memory at
    // all - which is allowed once so a corrupt row cannot silence the channel
    // for good.
    $t->false(
        'an escalation stamped in the future refuses rather than reading as long ago',
        NoHoldPayFailures::escalateDecision(
            array('last_escalated' => 'no_secret', 'escalated_at' => $stamp($now + 7200)),
            'no_secret',
            3600,
            $now
        )['escalate']
    );
    $t->true(
        'a row with no remembered class is treated as no memory',
        NoHoldPayFailures::escalateDecision(
            array('last_escalated' => '', 'escalated_at' => $stamp($now)),
            'no_secret',
            3600,
            $now
        )['escalate']
    );
    $t->true(
        'a row with an unreadable timestamp is allowed once and rewrites itself',
        NoHoldPayFailures::escalateDecision(
            array('last_escalated' => 'no_secret', 'escalated_at' => 'whenever'),
            'no_secret',
            3600,
            $now
        )['escalate']
    );
    $t->eq(
        'an unclassifiable class still throttles under the catch-all rather than under itself',
        NoHoldPayFailures::escalateDecision(null, 'something nobody wrote a class for', 3600, $now)['class'],
        NoHoldPayFailures::CLASS_UNKNOWN
    );

    // The window is clamped on both sides. A zero window would mail on every
    // occurrence, and an enormous one - which is what a bad cast produces -
    // would silence the channel.
    $t->false(
        'a zero window is floored rather than letting every occurrence through',
        NoHoldPayFailures::escalateDecision($stateAfterFirst, 'no_secret', 0, $now + 5)['escalate']
    );
    $t->false(
        'a nonsense window falls back to the default rather than to nothing',
        NoHoldPayFailures::escalateDecision($stateAfterFirst, 'no_secret', 'soon', $now + 60)['escalate']
    );
    $t->true(
        'and an enormous window cannot silence the class for longer than a day',
        NoHoldPayFailures::escalateDecision(
            $stateAfterFirst,
            'no_secret',
            PHP_INT_MAX,
            $now + 86400
        )['escalate']
    );

    // --- recording, against a real store --------------------------------------

    $db = null;
    $s = $store($db);
    $t->true('a failure is stamped on the shop row', NoHoldPayFailures::record($s, 1, 'no_secret', $now));
    $t->eq('the stamp is one statement', count($db->queries), 1);
    $t->true(
        'and it upserts rather than assuming the row exists',
        strpos($db->queries[0], 'ON DUPLICATE KEY UPDATE') !== false
    );
    $t->true(
        'the canonical class is what reaches the column',
        strpos($db->queries[0], "'no_secret'") !== false
    );
    $t->true(
        'and the time reaches it in the shape the reader expects',
        strpos($db->queries[0], "'" . $stamp($now) . "'") !== false
    );

    $db = null;
    $s = $store($db);
    NoHoldPayFailures::record($s, 1, 'webhook_signature_mismatch:bodylen=512', $now);
    $t->true(
        'a reason with a prefix and a tail is stored as its class',
        strpos($db->queries[0], "'signature_mismatch'") !== false
    );
    $t->false(
        'and the variable tail never reaches the column',
        strpos($db->queries[0], 'bodylen') !== false
    );

    $db = null;
    $s = $store($db);
    $t->true('the banner can be cleared', NoHoldPayFailures::clear($s, 1));
    $t->true(
        'clearing writes a null rather than an empty string',
        strpos($db->queries[0], 'last_failure = NULL') !== false
    );

    $db = null;
    $s = $store($db);
    $db->writeResult = false;
    $t->false('a store refusal is reported, never thrown', NoHoldPayFailures::record($s, 1, 'no_secret', $now));

    $t->false(
        'a caller handing us the wrong shape gets a false rather than a type error',
        NoHoldPayFailures::record(null, 1, 'no_secret', $now)
    );
    $db = null;
    $s = $store($db);
    $t->false(
        'an unusable shop id is refused by the store and reported here',
        NoHoldPayFailures::record($s, array(1), 'no_secret', $now)
    );
    $t->eq('and nothing was written for it', count($db->queries), 0);

    // --- the gate, memory included --------------------------------------------

    $db = null;
    $s = $store($db);
    $t->true(
        'the gate allows the first escalation and records that it did',
        NoHoldPayFailures::escalate($s, 1, 'no_secret', 3600, $now)
    );
    $t->eq('which is one read and one write', count($db->queries), 2);

    $db = null;
    $s = $store($db);
    $db->rowQueue = array(array('last_escalated' => 'no_secret', 'escalated_at' => $stamp($now)));
    $t->false(
        'the gate refuses the same class inside the hour',
        NoHoldPayFailures::escalate($s, 1, 'no_secret', 3600, $now + 10)
    );
    $t->eq('and a refusal writes nothing at all', count($db->queries), 1);

    $db = null;
    $s = $store($db);
    $db->rowQueue = array(array('last_escalated' => 'no_secret', 'escalated_at' => $stamp($now)));
    $t->true(
        'the gate allows the same class once the hour has passed',
        NoHoldPayFailures::escalate($s, 1, 'no_secret', 3600, $now + 3601)
    );

    $db = null;
    $s = $store($db);
    $db->rowQueue = array(array('last_escalated' => 'no_secret', 'escalated_at' => $stamp($now)));
    $db->writeResult = false;
    $t->false(
        'a gate whose memory could not be written answers no, because a yes it cannot remember mails on every request',
        NoHoldPayFailures::escalate($s, 1, 'schema_unverified', 3600, $now + 3600)
    );
    $t->false(
        'and a gate with no store answers no',
        NoHoldPayFailures::escalate(null, 1, 'no_secret', 3600, $now)
    );

    // The gate is installed into the logger, so its shape has to match what the
    // logger calls it with and what the logger accepts back.
    $t->eq(
        'the throttle window is the one the logger asks for',
        NoHoldPayFailures::ESCALATION_WINDOW,
        NoHoldPayLog::ESCALATION_WINDOW
    );

    // --- the health probe -----------------------------------------------------

    $probeMissing = NoHoldPayFailures::healthProbe(array(
        'module_version' => '1.0.0',
        'secret_configured' => true,
        'url_token_configured' => true,
    ));
    $t->eq('no address at all is its own status', $probeMissing['url_status'], NoHoldPayFailures::URL_MISSING);
    $t->false('and the probe does not report ok', $probeMissing['ok']);
    $t->eq('the probe always says which module answered', $probeMissing['module'], 'noholdpay');

    $probeUnusable = NoHoldPayFailures::healthProbe(array(
        'webhook_url' => 'javascript:alert(1)',
        'secret_configured' => true,
        'url_token_configured' => true,
    ));
    $t->eq(
        'an address that is not http is unusable',
        $probeUnusable['url_status'],
        NoHoldPayFailures::URL_UNUSABLE
    );
    $t->eq('an unusable address reports no host', $probeUnusable['host'], '');

    $probeLocal = NoHoldPayFailures::healthProbe(array(
        'webhook_url' => 'https://shop.local/module/noholdpay/webhook?token=' . $signature,
        'secret_configured' => true,
        'url_token_configured' => true,
    ));
    $t->eq(
        'a resolver-local host is reachable-looking but is not public',
        $probeLocal['url_status'],
        NoHoldPayFailures::URL_NOT_PUBLIC
    );
    $t->eq('the probe names the host so the merchant can see which one', $probeLocal['host'], 'shop.local');
    $t->true(
        'the copy names the host inside the sentence',
        strpos($probeLocal['message'], 'shop.local') !== false
    );
    // The whole reason this branch has its own copy: a merchant who reads a
    // generic failure here goes looking for a bug in the module that is not
    // there, and no setting on the page can change the answer.
    $t->true(
        'the copy says plainly that this is not a fault in the module',
        strpos($probeLocal['message'], 'not a fault in this module') !== false
    );
    $t->true(
        'and that no setting works around it',
        strpos($probeLocal['message'], 'work around it') !== false
    );
    $t->eq('an unreachable address is critical', $probeLocal['severity'], NoHoldPayFailures::SEVERITY_CRITICAL);

    $probePrivate = NoHoldPayFailures::healthProbe(array(
        'webhook_url' => 'http://192.168.1.10/module/noholdpay/webhook',
        'secret_configured' => true,
        'url_token_configured' => true,
    ));
    $t->eq(
        'a private address is judged by the same classifier the checkout uses',
        $probePrivate['url_status'],
        NoHoldPayFailures::URL_NOT_PUBLIC
    );

    $public = 'https://shop.example.com/module/noholdpay/webhook?token=' . $signature;

    $probeNoToken = NoHoldPayFailures::healthProbe(array(
        'webhook_url' => $public,
        'secret_configured' => true,
        'url_token_configured' => false,
    ));
    $t->eq('a reachable address with no token is still not ok', $probeNoToken['ok'], false);
    $t->false('and the probe says the token is missing', $probeNoToken['url_token_ok']);
    $t->true(
        'the copy sends the merchant to save the page rather than to the secret',
        strpos($probeNoToken['message'], 'URL token') !== false
    );

    $probeNoSecret = NoHoldPayFailures::healthProbe(array(
        'webhook_url' => $public,
        'secret_configured' => false,
        'url_token_configured' => true,
    ));
    $t->false('a reachable address with no secret is not ok', $probeNoSecret['ok']);
    $t->false('and the probe says the secret is missing', $probeNoSecret['secret_configured']);
    $t->eq(
        'the address itself is still reported as reachable',
        $probeNoSecret['url_status'],
        NoHoldPayFailures::URL_OK
    );

    $probeOk = NoHoldPayFailures::healthProbe(array(
        'webhook_url' => $public,
        'module_version' => '1.0.0',
        'ps_version' => '9.1.4',
        'php_version' => '8.1.33',
        'secret_configured' => true,
        'url_token_configured' => true,
    ));
    $t->true('everything in place reports ok', $probeOk['ok']);
    $t->eq('and carries no severity at all', $probeOk['severity'], NoHoldPayFailures::SEVERITY_NONE);
    $t->eq('the probe echoes the module version', $probeOk['version'], '1.0.0');
    $t->eq('the probe echoes the shop version', $probeOk['ps_version'], '9.1.4');
    $t->eq('the probe echoes the php version', $probeOk['php_version'], '8.1.33');
    $t->eq('the probe echoes the host', $probeOk['host'], 'shop.example.com');
    $t->true(
        'and it tells the merchant to send a real delivery, because nothing here proves reachability',
        strpos($probeOk['message'], 'test delivery') !== false
    );

    $probeHttp = NoHoldPayFailures::healthProbe(array(
        'webhook_url' => 'http://shop.example.com/module/noholdpay/webhook?token=' . $signature,
        'secret_configured' => true,
        'url_token_configured' => true,
    ));
    $t->true('a plain http address still works, so it reports ok', $probeHttp['ok']);
    $t->eq('but it is called out as a warning', $probeHttp['severity'], NoHoldPayFailures::SEVERITY_WARNING);
    $t->true(
        'and the copy says why',
        strpos($probeHttp['message'], 'unencrypted') !== false
    );

    // --- nothing opaque comes back out ---------------------------------------

    // The banner is rendered on a page a merchant screenshots into a support
    // conversation. A reason string is assembled at a dozen call sites, and the
    // day one of them interpolates a header value is the day this assertion
    // stops the credential reaching the page.
    $poisoned = NoHoldPayFailures::banner(
        array(
            'last_failure' => 'signature_mismatch:v1=' . $signature,
            'last_failure_at' => $stamp($now),
        ),
        $now
    );
    $t->eq(
        'a stored reason carrying a signature is still classified correctly',
        $poisoned['class'],
        NoHoldPayFailures::CLASS_SIGNATURE_MISMATCH
    );
    $t->false(
        'and no byte of the signature survives into the banner',
        $leaks($flatten($poisoned), $credentials)
    );

    $keyed = NoHoldPayFailures::banner(
        array('last_failure' => $key, 'last_failure_at' => $stamp($now)),
        $now
    );
    $t->eq('a reason that is nothing but an api key classifies as unknown', $keyed['class'], NoHoldPayFailures::CLASS_UNKNOWN);
    $t->false('and no byte of the key survives into the banner', $leaks($flatten($keyed), $credentials));

    $secreted = NoHoldPayFailures::banner(
        array('last_failure' => $secret, 'last_failure_at' => $secret),
        $now
    );
    $t->false(
        'a secret in either column survives into neither field',
        $leaks($flatten($secreted), $credentials)
    );

    $t->false(
        'a credential handed to the classifier comes back as a class name and nothing else',
        $leaks(
            NoHoldPayFailures::classify($secret) . NoHoldPayFailures::classify($key)
                . NoHoldPayFailures::classify($signature),
            $credentials
        )
    );
    $t->false(
        'nor through the copy accessors',
        $leaks(
            NoHoldPayFailures::adviceFor($secret) . NoHoldPayFailures::titleFor($key)
                . NoHoldPayFailures::severityFor($signature),
            $credentials
        )
    );
    $t->false(
        'nor into the throttle memory, which is written to the same column the banner reads',
        $leaks($flatten(NoHoldPayFailures::escalateDecision(null, $secret, 3600, $now)), $credentials)
    );

    $db = null;
    $s = $store($db);
    NoHoldPayFailures::record($s, 1, 'signature_mismatch:v1=' . $signature . ' key=' . $key, $now);
    $t->false(
        'and nothing opaque reaches the statement the store sends',
        $leaks(implode(' ', $db->queries), $credentials)
    );

    // The health probe is the payload behind a button whose whole output the
    // merchant is invited to copy. The address carries the URL token, which is
    // the value that gates the endpoint, so the address is never echoed - only
    // its host, which cannot be a credential.
    NoHoldPayLog::reset();
    NoHoldPayLog::addSecret($secret);
    $probeLeak = NoHoldPayFailures::healthProbe(array(
        'webhook_url' => 'https://shop.example.com/module/noholdpay/webhook?token=' . $signature
            . '&k=' . $key,
        'module_version' => 'built with ' . $key,
        'ps_version' => 'signed ' . $secret,
        'php_version' => '8.1.33',
        'secret_configured' => true,
        'url_token_configured' => true,
    ));
    $t->false(
        'no credential fed to the probe comes back in any field of its payload',
        $leaks($flatten($probeLeak), $credentials)
    );
    $t->true(
        'the api key is reduced to its mode prefix rather than dropped, which is the one useful half',
        strpos($probeLeak['version'], 'pk_live_') !== false
    );
    $t->false(
        'a registered secret is removed by the scrubber the rest of the module already uses',
        strpos($probeLeak['ps_version'], $secret) !== false
    );
    $t->eq('and the host is still reported', $probeLeak['host'], 'shop.example.com');
    $t->false(
        'the url token never appears anywhere in the payload',
        strpos($flatten($probeLeak), $signature) !== false
    );

    // Static state is shared across case files, so what this file installed is
    // removed rather than left for the next one to discover.
    NoHoldPayLog::reset();
};
