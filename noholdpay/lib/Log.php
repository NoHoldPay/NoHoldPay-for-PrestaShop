<?php
/**
 * Logging for the NoHoldPay PrestaShop module.
 *
 * Two things make this more than a wrapper around PrestaShopLogger::addLog.
 *
 * SCRUBBING. The API key, the Authorization header and the webhook secret are
 * the three values that must never be readable by anyone with access to the
 * log table, and the log table is readable from the back office by any employee
 * with the Logs tab. Scrubbing therefore happens HERE, by pattern, on every
 * value that passes through, rather than being a rule call sites are trusted to
 * remember. The realistic leak is not someone logging the key on purpose - it is
 * an exception message, a var-dumped request array, or a cURL diagnostic that
 * quotes the request it just sent.
 *
 * SEVERITY. PrestaShopLogger::addLog() mails the merchant when the shop's
 * PS_LOGS_BY_EMAIL threshold is at or below the entry's severity, and it sends
 * that mail BEFORE the duplicate guard, so the mail is not suppressed by
 * anything. A shop with that threshold at 3 therefore mails on every severity-3
 * entry, and an endpoint a stranger can POST to is one loop away from mailing
 * the merchant a few thousand times. So severity 3 and above is emitted at most
 * once per window per distinct failure class, and only when a gate that can
 * remember across requests says so.
 *
 * Nothing here throws. This runs inside the webhook handler, where a throw
 * becomes a 500 and the delivery ladder then spends 35 hours retrying a request
 * that can never succeed. A logger is the last thing that should be able to
 * cause that, so every public entry point catches \Throwable and returns false.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayLog
{
    /**
     * Severity policy. PrestaShop's own scale, used with a fixed meaning:
     *
     * 1 informational - routine tracing. A quote minted, a delivery accepted, a
     *   state transition observed. Written ONLY when the merchant has turned the
     *   debug toggle on, because on a busy shop this is one row per request.
     *
     * 2 warning - a refusal, and anything a hostile caller can trigger at will:
     *   a bad signature, a timestamp skew, a delivery naming a payment we do not
     *   own, a transient verification failure. Always written, never suppressed
     *   by the debug toggle, because an attack that leaves no trace is worse
     *   than a noisy log. Deliberately NOT severity 1 for that reason, and
     *   deliberately not 3 either: it must stay below any threshold that mails.
     *
     * 3 error - a distinct failure class the merchant has to act on. A mismatch
     *   verdict, a settlement that could not be recorded, a schema that cannot
     *   be verified. Throttled, see the escalation gate below.
     *
     * 4 major - money is already at risk and the merchant must act now. A
     *   confirmed payment that could not be attached to an order, an order state
     *   that did not move after validateOrder returned. Throttled identically.
     *
     *   RESERVED, not in use: major() exists and no call site emits it, so
     *   nothing this module writes today lands above severity 3. That matters
     *   to one merchant in particular - PrestaShop mails a log entry only when
     *   the configured PS_LOGS_BY_EMAIL threshold is at or below the entry's
     *   severity, so a shop that set that threshold to 4 to be mailed about the
     *   worst class of fault is currently mailed about nothing at all. The two
     *   conditions named above are the ones that belong here, and both are
     *   decided in the controllers rather than in this layer. The constant
     *   itself is load-bearing regardless: it is the ceiling normaliseSeverity()
     *   clamps to.
     */
    const SEVERITY_INFO = 1;
    const SEVERITY_WARNING = 2;
    const SEVERITY_ERROR = 3;
    const SEVERITY_MAJOR = 4;

    /** One escalated entry per failure class per hour, not per occurrence. */
    const ESCALATION_WINDOW = 3600;

    /** Configuration key for the debug toggle. Its value is '1' or '0'. */
    const DEBUG_KEY = 'NOHOLDPAY_DEBUG_LOG';

    /** Replacement text for a scrubbed credential. */
    const REDACTED = '[redacted]';

    /** Marker appended to anything this class cut short. */
    const TRUNCATED = '...';

    /** Longest single context value. */
    const MAX_VALUE = 120;

    /** Longest message, before its context is appended. */
    const MAX_MESSAGE = 400;

    /** Longest finished line. */
    const MAX_LINE = 1000;

    /** Longest context key. */
    const MAX_KEY = 48;

    /**
     * Longest failure class. The shop-state row stores the escalated class in a
     * VARCHAR(64), and MySQL runs with sql_mode '' on a default merchant host,
     * so an over-length class would be TRUNCATED silently there rather than
     * refused - and two failure classes that truncate to the same 64 bytes would
     * then share one throttle slot, silencing the second one for an hour.
     */
    const MAX_CLASS = 64;

    /** Members rendered from one array before the rest is summarised. */
    const MAX_ITEMS = 25;

    /** How far into a nested structure the scrubber walks. */
    const MAX_DEPTH = 3;

    /**
     * Shortest hex run treated as a signature candidate.
     *
     * Kept well under the 64 a real one has, so a partial or a differently sized
     * digest is still caught, and applied ONLY to the v1= slot of the signature
     * header. A blanket rule on 64-hex would redact transaction hashes and
     * payment ids, which are the two most useful things a payment log can carry.
     */
    const MIN_SIGNATURE_HEX = 16;

    /** @var callable|null test sink, or null to write to PrestaShop */
    private static $sink = null;

    /** @var bool|null explicit debug override, or null to ask configuration */
    private static $debug = null;

    /** @var callable|null the escalation gate; absent means never escalate */
    private static $gate = null;

    /** @var int|null injected clock, so the gate is testable without waiting */
    private static $now = null;

    /** @var string[] exact secret values to remove wherever they appear */
    private static $secrets = array();

    /**
     * Drop every injected dependency and every registered secret.
     *
     * This class is static state, which is what lets any call site log without
     * being handed a logger. A test that installs a sink and does not remove it
     * would otherwise capture another test's writes.
     *
     * @return void
     */
    public static function reset()
    {
        self::$sink = null;
        self::$debug = null;
        self::$gate = null;
        self::$now = null;
        self::$secrets = array();
    }

    /**
     * Send finished lines somewhere other than PrestaShop.
     *
     * @param mixed $sink callable($message, $severity), or null for the default
     *
     * @return void
     */
    public static function setSink($sink)
    {
        self::$sink = is_callable($sink) ? $sink : null;
    }

    /**
     * Override the configuration-backed debug toggle.
     *
     * @param mixed $enabled true, false, or null to fall back to configuration
     *
     * @return void
     */
    public static function setDebug($enabled)
    {
        self::$debug = ($enabled === null) ? null : ($enabled === true);
    }

    /**
     * Install the gate that decides whether a failure class may be escalated.
     *
     * The gate is called as gate($class, $windowSeconds, $now) and must return
     * exactly true to allow the escalation, having recorded that it did so. It
     * lives outside this class because the decision needs memory that survives
     * the request, which means a database row, and nothing in this layer is
     * allowed to touch one.
     *
     * @param mixed $gate callable, or null to remove it
     *
     * @return void
     */
    public static function setEscalationGate($gate)
    {
        self::$gate = is_callable($gate) ? $gate : null;
    }

    /**
     * @param mixed $now unix seconds, or null to use the system clock
     *
     * @return void
     */
    public static function setClock($now)
    {
        self::$now = ($now === null) ? null : (int) $now;
    }

    /**
     * Register a value to be removed wherever it appears, whatever it looks like.
     *
     * The patterns below recognise the SHAPES of our credentials. A webhook
     * secret has no shape - the merchant pastes whatever the platform generated -
     * so the only way to scrub it is to know its bytes. Register the configured
     * key and secret once at boot and every later log line is covered.
     *
     * @param mixed $secret
     *
     * @return void
     */
    public static function addSecret($secret)
    {
        if (!is_string($secret)) {
            return;
        }
        $secret = trim($secret);
        if ($secret === '') {
            return;
        }
        if (!in_array($secret, self::$secrets, true)) {
            self::$secrets[] = $secret;
        }
    }

    /**
     * Is routine tracing switched on?
     *
     * Defaults to OFF and fails to OFF. The toggle is stored as the scalar '1'
     * or '0', which are both fixed points under PrestaShop's configuration
     * sanitiser, so this value is safe to keep in Configuration rather than in a
     * module table.
     *
     * @return bool
     */
    public static function debugEnabled()
    {
        if (self::$debug !== null) {
            return self::$debug === true;
        }

        try {
            if (!class_exists('Configuration')) {
                return false;
            }
            $value = call_user_func(array('Configuration', 'get'), self::DEBUG_KEY);
        } catch (\Throwable $e) {
            return false;
        }

        return $value === '1' || $value === 1 || $value === true;
    }

    /**
     * @param mixed $message
     * @param array $context
     *
     * @return bool true when the entry reached a sink
     */
    public static function info($message, array $context = array())
    {
        return self::write(self::SEVERITY_INFO, $message, $context);
    }

    /**
     * @param mixed $message
     * @param array $context
     *
     * @return bool
     */
    public static function warning($message, array $context = array())
    {
        return self::write(self::SEVERITY_WARNING, $message, $context);
    }

    /**
     * The failure class comes first because it is mandatory, not decorative:
     * it is the throttle key, and an entry with no class can never be escalated.
     *
     * @param mixed $failureClass
     * @param mixed $message
     * @param array $context
     *
     * @return bool
     */
    public static function error($failureClass, $message, array $context = array())
    {
        return self::write(self::SEVERITY_ERROR, $message, $context, $failureClass);
    }

    /**
     * @param mixed $failureClass
     * @param mixed $message
     * @param array $context
     *
     * @return bool
     */
    public static function major($failureClass, $message, array $context = array())
    {
        return self::write(self::SEVERITY_MAJOR, $message, $context, $failureClass);
    }

    /**
     * Write one entry.
     *
     * @param mixed $severity
     * @param mixed $message
     * @param array $context
     * @param mixed $failureClass required for severity 3 and above
     *
     * @return bool
     */
    public static function write($severity, $message, array $context = array(), $failureClass = null)
    {
        try {
            $severity = self::normaliseSeverity($severity);

            // Only severity 1 is gated. An error suppressed by a merchant's
            // debug preference is a fault nobody is ever told about, which is
            // the failure this module's whole merchant-visible channel exists
            // to prevent.
            if ($severity === self::SEVERITY_INFO && !self::debugEnabled()) {
                return false;
            }

            $line = self::format($message, $context);
            if ($line === '') {
                return false;
            }

            return self::emit($line, self::effectiveSeverity($severity, $failureClass));
        } catch (\Throwable $e) {
            // \Throwable, not \Exception: a TypeError from a call site handing
            // us the wrong shape is an Error, and this class promises never to
            // turn a recoverable condition into a 500.
            return false;
        }
    }

    /**
     * Remove every credential from a value, whatever its shape.
     *
     * Structure is preserved so a caller can scrub a request array and still
     * read it. Scalars come back as STRINGS - an int, a bool and a null are all
     * rendered here rather than at the point of use, so a value's log form is
     * decided in one place and cannot depend on PHP's cast rules or, for floats,
     * on the `precision` ini setting.
     *
     * @param mixed $value
     *
     * @return array|string
     */
    public static function scrub($value)
    {
        return self::scrubAny($value, 0);
    }

    /**
     * Build the finished line: the message, then its context as key=value pairs.
     *
     * @param mixed $message
     * @param array $context
     *
     * @return string
     */
    public static function format($message, array $context)
    {
        $line = self::text($message, self::MAX_MESSAGE);

        $flat = array();
        self::flatten(self::scrub($context), '', $flat);

        $parts = array();
        foreach ($flat as $key => $value) {
            // Quoted only when it would otherwise be unreadable, so the common
            // case stays greppable as key=value.
            if ($value === '' || strpos($value, ' ') !== false) {
                $value = '"' . $value . '"';
            }
            $parts[] = $key . '=' . $value;
        }

        if ($parts !== array()) {
            $line = trim($line . ' ' . implode(' ', $parts));
        }

        if (strlen($line) > self::MAX_LINE) {
            $line = substr($line, 0, self::MAX_LINE - strlen(self::TRUNCATED)) . self::TRUNCATED;
        }

        return $line;
    }

    /**
     * Decide the severity an entry is actually written at.
     *
     * Severity 3 and above is DOWNGRADED to a warning rather than dropped when
     * it may not be escalated. The evidence is still recorded either way - what
     * the gate controls is only whether this entry is allowed to reach the
     * threshold that mails the merchant.
     *
     * Everything unusual fails to the downgrade: no gate installed, no failure
     * class, a gate that threw, a gate that returned anything other than exactly
     * true. The gate is the thing standing between a public endpoint and a mail
     * per request, so an ambiguous answer from it must never mean yes.
     *
     * @param int   $severity
     * @param mixed $failureClass
     *
     * @return int
     */
    private static function effectiveSeverity($severity, $failureClass)
    {
        if ($severity < self::SEVERITY_ERROR) {
            return $severity;
        }

        $gate = self::$gate;
        if ($gate === null) {
            return self::SEVERITY_WARNING;
        }

        $class = self::classKey($failureClass);
        if ($class === '') {
            return self::SEVERITY_WARNING;
        }

        $allowed = false;
        try {
            $allowed = call_user_func($gate, $class, self::ESCALATION_WINDOW, self::now()) === true;
        } catch (\Throwable $e) {
            $allowed = false;
        }

        return $allowed ? $severity : self::SEVERITY_WARNING;
    }

    /**
     * Hand the finished line to whoever is listening.
     *
     * $allowDuplicate is TRUE on purpose, and it is not the obvious choice.
     * PrestaShopLogger::addLog() consults it only to decide whether to write the
     * database row - the mail has already been sent by then - so passing false
     * buys no protection against the mail flood at all. What it does buy is a
     * COUNT(*) over an unindexed message column on every call, and a rule that
     * each distinct message is stored once EVER. On an attack, that means the
     * first probe is recorded and the following ten thousand are not, which
     * destroys exactly the evidence the log existed to keep. The flood is bounded
     * by the severity policy above instead.
     *
     * @param string $message
     * @param int    $severity
     *
     * @return bool
     */
    private static function emit($message, $severity)
    {
        $sink = self::$sink;

        try {
            if ($sink !== null) {
                call_user_func($sink, $message, $severity);

                return true;
            }

            if (!class_exists('PrestaShopLogger')) {
                return false;
            }

            call_user_func(
                array('PrestaShopLogger', 'addLog'),
                $message,
                $severity,
                null,
                null,
                null,
                true
            );
        } catch (\Throwable $e) {
            // A sink that throws is a broken sink, not a broken payment.
            return false;
        }

        return true;
    }

    /**
     * @param mixed $value
     * @param int   $depth
     *
     * @return array|string
     */
    private static function scrubAny($value, $depth)
    {
        if (is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                return '[nested]';
            }

            $out = array();
            $seen = 0;
            foreach ($value as $key => $item) {
                if ($seen >= self::MAX_ITEMS) {
                    $out['truncated'] = self::TRUNCATED;
                    break;
                }
                ++$seen;

                $name = self::keyName($key);
                // A value under a credential-shaped key is replaced WHOLE,
                // including a nested structure under it, because the shape of a
                // secret is not something this class gets to assume.
                $out[$name] = self::isSecretKey($key) ? self::REDACTED : self::scrubAny($item, $depth + 1);
            }

            return $out;
        }

        if (is_string($value)) {
            return self::text($value, self::MAX_VALUE);
        }
        if ($value === null) {
            return 'null';
        }
        if ($value === true) {
            return 'true';
        }
        if ($value === false) {
            return 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                return 'not-a-number';
            }

            return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
        }
        if (is_object($value)) {
            // get_class, never __toString: a hostile or merely half-built object
            // can throw from there, and an object reaching a log line is already
            // a call site that did not think about what it was logging.
            return self::text('object(' . get_class($value) . ')', self::MAX_VALUE);
        }

        return self::text(gettype($value), self::MAX_VALUE);
    }

    /**
     * Turn the scrubbed structure into dotted key=value pairs.
     *
     * @param mixed  $value
     * @param string $prefix
     * @param array  $out
     *
     * @return void
     */
    private static function flatten($value, $prefix, array &$out)
    {
        if (!is_array($value)) {
            $key = $prefix === '' ? 'value' : $prefix;
            $out[$key] = (string) $value;

            return;
        }

        foreach ($value as $key => $item) {
            $name = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            self::flatten($item, $name, $out);
        }
    }

    /**
     * Sanitise a string and cap it.
     *
     * Redaction runs BEFORE the cap. The other order is what silently leaks: a
     * secret straddling the cut would have its head kept and its tail dropped,
     * leaving a partial credential in the log and no pattern left to match.
     *
     * Every byte outside printable ASCII becomes '?'. That is not cosmetic
     * either. A newline in a logged value forges a second log line, and a value
     * arriving from the wire is exactly where a forged line would come from.
     * It also removes any question of a multi-byte character being cut in half
     * by the cap, which would otherwise put invalid UTF-8 into a utf8mb4 column
     * that sql_mode '' then truncates without complaint.
     *
     * @param mixed $value
     * @param int   $max
     *
     * @return string
     */
    private static function text($value, $max)
    {
        if (!is_string($value)) {
            $value = is_int($value) ? (string) $value : '';
        }

        $clean = preg_replace('/[^\x20-\x7E]/', '?', $value);
        if (!is_string($clean)) {
            return '';
        }

        $clean = self::redact($clean);

        // The double quote is the one character the pair format reserves, so it
        // is swapped for an apostrophe. AFTER redaction, not before: a merchant
        // pastes their webhook secret by hand and one carrying a double quote
        // would no longer match its own registered bytes if this ran first.
        $clean = str_replace('"', "'", $clean);

        $max = (int) $max;
        if ($max < 1) {
            return '';
        }
        if (strlen($clean) > $max) {
            $keep = $max - strlen(self::TRUNCATED);
            $clean = ($keep > 0 ? substr($clean, 0, $keep) : '') . self::TRUNCATED;
            $clean = substr($clean, 0, $max);
        }

        return $clean;
    }

    /**
     * Remove every credential shape this module can produce.
     *
     * Order matters. Registered secrets go first, as exact bytes, because a
     * pattern can only ever catch what it was told to look for. Bearer runs
     * before the Authorization line so the narrower rule wins and the header
     * does not end up doubly redacted.
     *
     * NoHoldPayApi must already be loaded when this runs. Both loaders - the
     * module's own require block and the test bootstrap - take the whole lib
     * directory at once, so this is a statement about load ORDER, not an
     * optional dependency, and reusing the client's exact-value scrubber is
     * deliberate: a second copy of the minimum-length rule is a second thing to
     * get wrong.
     *
     * @param string $text
     *
     * @return string
     */
    private static function redact($text)
    {
        // Exact-value removal is the API client's, reused rather than restated.
        // It also carries the minimum-length rule that stops a two-byte
        // "secret" from shredding every line it appears in.
        $out = NoHoldPayApi::scrub($text, self::$secrets);

        $patterns = array(
            // The key's own mode prefix is kept. It leaks nothing, and "this
            // shop is authenticating with a live key" is the single most useful
            // fact when a merchant reports that nothing settles.
            '/pk_(live|test)_[A-Za-z0-9_\-]{4,}/' => 'pk_$1_' . self::REDACTED,
            '/(Bearer)[ \t]+[^\s,;]+/i' => '$1 ' . self::REDACTED,
            // Everything after the colon goes, not just the first token. An
            // opaque credential may legitimately contain a comma or a space, so
            // stopping at one of those would keep the tail of the very value
            // this rule exists to remove. The cost is the rest of that one
            // context value, which is a diagnostic; the alternative cost is the
            // merchant's key. Control bytes are already gone by this point, so
            // "to the end" here means the end of the value, not of a log file.
            '/(Authorization)[ \t]*:[ \t]*.*/i' => '$1: ' . self::REDACTED,
            '/(v1)[ \t]*=[ \t]*[0-9a-fA-F]{' . self::MIN_SIGNATURE_HEX . ',}/' => '$1=' . self::REDACTED,
        );

        foreach ($patterns as $pattern => $replacement) {
            $replaced = preg_replace($pattern, $replacement, $out);
            if (is_string($replaced)) {
                $out = $replaced;
            }
        }

        return $out;
    }

    /**
     * Does this key name suggest its value is a credential?
     *
     * Over-redaction is the correct failure here, so the needles are matched as
     * substrings of the flattened name. That does catch innocent names that
     * happen to contain one, and the consequence is a diagnostic field reading
     * [redacted] rather than a credential reaching the log. A field that needs
     * to stay readable must therefore not be named after a credential.
     *
     * @param mixed $key
     *
     * @return bool
     */
    private static function isSecretKey($key)
    {
        if (!is_string($key) && !is_int($key)) {
            return false;
        }

        $name = strtolower(preg_replace('/[^A-Za-z0-9]/', '', (string) $key));
        if (!is_string($name) || $name === '') {
            return false;
        }

        $needles = array(
            'key',
            'secret',
            'token',
            'password',
            'passwd',
            'auth',
            'bearer',
            'hmac',
            'sig',
            'credential',
            'cookie',
            'session',
        );

        foreach ($needles as $needle) {
            if (strpos($name, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $key
     *
     * @return string
     */
    private static function keyName($key)
    {
        if (!is_string($key) && !is_int($key)) {
            return 'field';
        }

        $name = preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) $key);
        if (!is_string($name) || $name === '') {
            return 'field';
        }

        return substr($name, 0, self::MAX_KEY);
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    private static function classKey($value)
    {
        if (!is_string($value) && !is_int($value)) {
            return '';
        }

        $class = strtolower(preg_replace('/[^A-Za-z0-9_.\-:]/', '', (string) $value));
        if (!is_string($class) || $class === '') {
            return '';
        }

        return substr($class, 0, self::MAX_CLASS);
    }

    /**
     * @param mixed $severity
     *
     * @return int
     */
    private static function normaliseSeverity($severity)
    {
        $severity = is_int($severity) || (is_string($severity) && ctype_digit($severity))
            ? (int) $severity
            : self::SEVERITY_WARNING;

        if ($severity < self::SEVERITY_INFO) {
            return self::SEVERITY_INFO;
        }
        if ($severity > self::SEVERITY_MAJOR) {
            return self::SEVERITY_MAJOR;
        }

        return $severity;
    }

    /**
     * @return int
     */
    private static function now()
    {
        return self::$now === null ? time() : self::$now;
    }
}
