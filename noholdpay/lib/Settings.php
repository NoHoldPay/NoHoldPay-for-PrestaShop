<?php
/**
 * Configuration storage policy for the NoHoldPay PrestaShop module.
 *
 * ONE RULE, and it is why this class exists at all: PrestaShop's configuration
 * table holds SCALARS whose alphabet is provably unchanged by the sanitizer
 * every write passes through, and nothing else. Structured data lives in the
 * module's own tables.
 *
 * Configuration::updateValue() writes through pSQL() with html_ok false, which
 * runs strip_tags(). Measured on a live 9.1.4 shop, not inferred from source: a
 * 253-byte value containing the characters "Fast <30 min" stored TWENTY-FIVE
 * bytes, severed exactly where the angle bracket began, and everything after it
 * was lost. In that same request the value read back perfect, all 253 bytes,
 * because updateValue seeds the static cache with the pristine input. The loss
 * appears only on the NEXT page load, which is how this bug class survives
 * review and lands on a merchant instead.
 *
 * Two independent gates therefore stand in front of every write:
 *
 *   isStorableScalar()  the alphabet check. Pure, testable, and the one a
 *                       reader can reason about.
 *   isFixedPoint()      the AUTHORITY. It runs the candidate through the
 *                       shop's own sanitizer and demands the bytes come back
 *                       identical, so a sanitizer that does something this
 *                       file never anticipated is caught rather than assumed
 *                       away.
 *
 * A value that fails either gate is REFUSED and the merchant is told which
 * field. It is never silently trimmed, never partially written and never
 * replaced by a default - a credential that stores as a shorter string than the
 * one the merchant pasted authenticates nothing, and the merchant would have no
 * way to tell that from a wrong key.
 *
 * Every normaliser returns null for a value it will not accept, rather than a
 * fallback. A fallback here reads as a successful save and leaves the merchant
 * looking at a setting they did not choose.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPaySettings
{
    /**
     * Per-shop keys. A multistore install can run a different NoHoldPay account
     * per shop, so these are written with Configuration::updateValue() inside
     * the resolved shop context and never globally.
     */
    const KEY_API_KEY = 'NOHOLDPAY_API_KEY';
    const KEY_API_BASE = 'NOHOLDPAY_API_BASE';
    const KEY_WEBHOOK_SECRET = 'NOHOLDPAY_WEBHOOK_SECRET';
    const KEY_WEBHOOK_TOLERANCE = 'NOHOLDPAY_WEBHOOK_TOLERANCE';
    const KEY_MINIMUM_TOTAL = 'NOHOLDPAY_MIN_TOTAL';

    /**
     * The ungrouped payment option, and it defaults to ON.
     *
     * The reading of this value is NOT here: an absent key has to mean ON, and
     * PrestaShop's configuration reader answers false for a key nobody wrote,
     * so a plain truth test on it would take the only payment method off every
     * fresh install. The coin-group layer owns that rule and every reader goes
     * through it.
     */
    const KEY_CATCH_ALL = 'NOHOLDPAY_CATCH_ALL';

    const KEY_STATE_CANCELLED = 'NOHOLDPAY_STATE_CANCELLED';
    const KEY_STATE_FAILED = 'NOHOLDPAY_STATE_FAILED';
    const KEY_STATE_REFUNDED = 'NOHOLDPAY_STATE_REFUNDED';

    /**
     * The debug toggle. The logger declares this same literal as its own
     * DEBUG_KEY and reads the row without ever seeing this class, so the string
     * is written out in two files: the settings form writes it through here,
     * the logger reads it through there. A drift between the two is completely
     * silent - the checkbox would save and the logger would go on reading a key
     * nobody writes - so the suite asserts the two constants equal rather than
     * leaving the copy to be noticed by eye.
     */
    const KEY_DEBUG = 'NOHOLDPAY_DEBUG_LOG';

    /**
     * The webhook URL token, and it is GLOBAL rather than per-shop.
     *
     * The webhook arrives sessionless and learns its shop from the payment row,
     * so the token gate has to run before any shop context exists. A per-shop
     * token would have to be looked up by a shop we have not resolved yet.
     */
    const KEY_URL_TOKEN = 'NOHOLDPAY_URL_TOKEN';

    /**
     * The token that makes an outbound order reference unique across installs,
     * and it is GLOBAL rather than per-shop for a different reason.
     *
     * Two shops sharing one API key both number a cart 42, so a cart-only
     * reference would let one shop's conflict recovery adopt the other shop's
     * payment. Every shop of a multistore install is one install to the
     * platform, and their cart ids come from one sequence, so one token for the
     * whole install is exactly the scope the uniqueness needs.
     */
    const KEY_INSTALL_TOKEN = 'NOHOLDPAY_INSTALL_TOKEN';

    /** The configuration value column is TEXT, but nothing here needs length. */
    const MAX_SCALAR = 255;

    /** Bytes of entropy behind the webhook URL token. */
    const URL_TOKEN_BYTES = 16;

    /** Hex characters the token is rendered as. */
    const URL_TOKEN_LENGTH = 32;

    /**
     * Shortest secret the page token will derive from.
     *
     * The shop's cookie key is 64 characters, so this is a floor against a shop
     * whose configuration was hand-edited rather than a real bound.
     */
    const MIN_TOKEN_SECRET = 16;

    /**
     * The platform stores the first sixteen characters of an API key as that
     * key's own indexed identifier and shows exactly those characters in its
     * dashboard, so echoing them back is what lets a merchant match the key in
     * this shop against the key in their account. It is an identifier, not a
     * credential, and the remaining fifty-six characters never leave the
     * database.
     */
    const KEY_FINGERPRINT_LENGTH = 16;

    /**
     * Characters refused in any stored scalar.
     *
     * The angle brackets are what strip_tags cuts on. The quotes and the
     * backslash are what escaping rewrites, so a value carrying one can never
     * be a fixed point anyway and refusing it early produces a message that
     * names the field instead of a mystery. The backtick is refused because
     * nothing this module stores has a use for it and it is an identifier
     * quote in MySQL.
     */
    const FORBIDDEN_BYTES = '<>"\'\\`';

    /**
     * Every key written per shop, in the order the configuration page shows
     * them.
     *
     * @return string[]
     */
    public static function shopKeys()
    {
        return array(
            self::KEY_API_KEY,
            self::KEY_API_BASE,
            self::KEY_WEBHOOK_SECRET,
            self::KEY_WEBHOOK_TOLERANCE,
            self::KEY_MINIMUM_TOTAL,
            self::KEY_CATCH_ALL,
            self::KEY_DEBUG,
            self::KEY_STATE_CANCELLED,
            self::KEY_STATE_FAILED,
            self::KEY_STATE_REFUNDED,
        );
    }

    /**
     * @return string[]
     */
    public static function globalKeys()
    {
        return array(self::KEY_URL_TOKEN, self::KEY_INSTALL_TOKEN);
    }

    /**
     * The two keys uninstall removes.
     *
     * Everything else survives an uninstall, because a merchant who uninstalls
     * to troubleshoot must get their settings back on reinstall. Credentials
     * are the exception: a live API key left in the database of a shop that no
     * longer runs this module can still mint payments, and re-pasting two
     * fields is a small price for that not being true.
     *
     * @return string[]
     */
    public static function credentialKeys()
    {
        return array(self::KEY_API_KEY, self::KEY_WEBHOOK_SECRET);
    }

    /**
     * Values written at install for keys the shop does not already carry.
     *
     * Deliberately no credentials and no state ids. A credential has no safe
     * default, and the state ids are resolved from the shop's own order states
     * at install time, which is not a literal.
     *
     * @return array key to value
     */
    public static function defaults()
    {
        return array(
            self::KEY_API_BASE => '',
            self::KEY_WEBHOOK_TOLERANCE => (string) NoHoldPayWebhook::DEFAULT_TOLERANCE,
            self::KEY_MINIMUM_TOTAL => '0',
            // Written at install so the stored value and the effective value
            // agree from the first page load. The reader still treats an absent
            // key as ON, because a shop that upgraded into this build never had
            // an install to seed it and must not lose its payment method.
            self::KEY_CATCH_ALL => '1',
            self::KEY_DEBUG => '0',
        );
    }

    /**
     * Every hook the module registers at install.
     *
     * Shared by install() and the configuration self-check, so the panel can
     * never report on a different list from the one that was registered. A
     * disabled hook row makes the payment method vanish from the checkout with
     * no error anywhere, which is the single hardest failure for a merchant to
     * diagnose unaided.
     *
     * registerGDPRConsent is registered and never implemented, on purpose. It
     * is how the official GDPR module discovers which modules hold customer
     * data, and PrestaShop's own build documentation makes registering it
     * mandatory.
     *
     * @return string[]
     */
    public static function hooks()
    {
        return array(
            'paymentOptions',
            'displayPaymentReturn',
            'displayOrderDetail',
            'displayAdminOrderMainBottom',
            'actionExportGDPRData',
            'actionDeleteGDPRCustomer',
            'registerGDPRConsent',
        );
    }

    /**
     * The hooks whose absence makes the payment method unusable rather than
     * merely degraded.
     *
     * paymentOptions is the whole method. Without displayPaymentReturn a buyer
     * returning from the hosted checkout sees no "waiting for confirmations"
     * panel, which is confusing but not a lost sale, so it is reported as a
     * warning and not as a blocker.
     *
     * @return string[]
     */
    public static function criticalHooks()
    {
        return array('paymentOptions');
    }

    /**
     * The back-office screens whose edit permission governs a module's settings.
     *
     * Written as a list because there is no single answer. `AdminModules` is
     * the legacy controller that still RENDERS a module's configuration page,
     * and it has no tab row at all - Tab::getIdFromClassName('AdminModules')
     * answers 0 on 8.0.5, 8.2.7 and 9.1.4 alike, measured on all three. The
     * permission actually lives on the module manager, which is
     * `AdminModulesManage` with `AdminModulesSf` as its parent.
     *
     * Naming only the legacy controller does not fail loudly. It fails by
     * refusing every employee who is not a superadmin, on a diagnostic button,
     * with a message about permissions - which reads as a deliberate policy
     * rather than as a lookup that found nothing.
     *
     * @return string[]
     */
    public static function moduleManagerTabs()
    {
        return array('AdminModulesManage', 'AdminModulesSf', 'AdminModules');
    }

    /**
     * Is this value one the configuration table can hold without rewriting it?
     *
     * Bytes, not characters. VARCHAR limits and every sanitizer in the path
     * work on bytes, and counting characters would need mbstring, which is not
     * guaranteed on a merchant's host.
     *
     * A space is refused along with every other byte at or below 0x20. Nothing
     * this module stores has a legitimate space in it - not an API key, not a
     * URL, not a decimal amount, not an integer - and refusing the whole class
     * means a value pasted with a trailing space or a stray newline is caught
     * by the caller's trim() rather than stored as a credential that will never
     * authenticate.
     *
     * @param mixed $value
     *
     * @return bool
     */
    public static function isStorableScalar($value)
    {
        if (is_int($value)) {
            return true;
        }
        if (!is_string($value)) {
            return false;
        }
        if ($value === '') {
            return true;
        }
        if (strlen($value) > self::MAX_SCALAR) {
            return false;
        }

        // Anchored \A..\z, never ^..$: PCRE's $ also matches immediately before
        // a final newline, so "pk_live_...\n" would satisfy a ^..$ form of this
        // pattern and be stored as a credential carrying a byte that splits a
        // header downstream.
        if (preg_match('/\A[\x21-\x7E]+\z/', $value) !== 1) {
            return false;
        }

        return strpbrk($value, self::FORBIDDEN_BYTES) === false;
    }

    /**
     * Does the shop's own sanitizer leave this value alone?
     *
     * This is the authority, and the alphabet check above is the explanation.
     * The sanitizer is injected rather than called directly so the rule is
     * exercised by the suite against a stand-in that behaves like the real one,
     * with no shop anywhere.
     *
     * Fails closed on every ambiguity: a sanitizer that is not callable, that
     * throws, or that returns something other than a string is treated as a
     * refusal. The alternative is writing a value nobody proved survives.
     *
     * @param mixed $value
     * @param mixed $sanitizer callable taking the value and returning it
     *
     * @return bool
     */
    public static function isFixedPoint($value, $sanitizer)
    {
        if (!is_string($value) || !is_callable($sanitizer)) {
            return false;
        }

        $sanitised = null;
        try {
            $sanitised = call_user_func($sanitizer, $value);
        } catch (\Throwable $e) {
            // \Throwable, not \Exception: a sanitizer handed the wrong shape
            // raises a TypeError, and an Error is not an Exception.
            return false;
        }

        return is_string($sanitised) && $sanitised === $value;
    }

    /**
     * @param mixed $value
     *
     * @return string|null null when the key is not one this module can send
     */
    public static function normaliseApiKey($value)
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return '';
        }
        if (!self::isStorableScalar($value)) {
            return null;
        }

        // The prefix is the only thing that decides live or test, here and on
        // the platform, so a key whose prefix says neither is refused at the
        // form rather than stored to fail silently on the first checkout.
        return NoHoldPayApi::keyMode($value) === null ? null : $value;
    }

    /**
     * The merchant's API base override.
     *
     * An empty value means the shipped endpoint. A value that is not safe to
     * send a live key to is REFUSED here, and separately IGNORED at runtime by
     * the client. Two layers on purpose: refusing tells the merchant, and
     * ignoring covers a value that reached the column some other way.
     *
     * @param mixed $value
     *
     * @return string|null
     */
    public static function normaliseApiBase($value)
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return '';
        }
        $value = rtrim($value, '/');
        if ($value === '' || !self::isStorableScalar($value)) {
            return null;
        }

        return NoHoldPayUrl::isSafeApiBase($value) ? $value : null;
    }

    /**
     * @param mixed $value
     *
     * @return string|null
     */
    public static function normaliseSecret($value)
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return '';
        }

        return self::isStorableScalar($value) ? $value : null;
    }

    /**
     * The replay window, clamped by the same code the receiver clamps with.
     *
     * Returned as a string because that is what the configuration table holds,
     * and because reading an int back out of it would be a second conversion
     * nobody can see.
     *
     * @param mixed $value
     *
     * @return string
     */
    public static function normaliseTolerance($value)
    {
        return (string) NoHoldPayWebhook::normaliseTolerance($value);
    }

    /**
     * The order total below which the payment method is not offered.
     *
     * A comma is accepted as the decimal separator because half of Europe types
     * one, and a merchant who types 10,50 and gets a silent 10 has been given
     * a floor five times smaller than the one they chose.
     *
     * @param mixed $value
     *
     * @return string|null canonical decimal string, or null when unusable
     */
    public static function normaliseMinimumTotal($value)
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return '0';
        }
        if (strpos($value, ',') !== false) {
            $value = str_replace(',', '.', $value);
        }

        $normalised = NoHoldPayMoney::normalise($value);
        if ($normalised === null || !self::isStorableScalar($normalised)) {
            return null;
        }

        return $normalised;
    }

    /**
     * @param mixed $value
     *
     * @return string '1' or '0', both fixed points under the sanitizer
     */
    public static function normaliseFlag($value)
    {
        if ($value === true || $value === 1 || $value === '1' || $value === 'on') {
            return '1';
        }

        return '0';
    }

    /**
     * Resolve a posted order-state id against the ids the caller allows.
     *
     * POSITIVE membership, never "not one of the bad ones". The two abandonment
     * pickers hand this the two ids that restore stock, and every other id -
     * including PrestaShop's own refund state, and every logable state - leaves
     * the reserved inventory held for good with no error anywhere. A picker
     * that quietly accepted one of those would surface weeks later as stock
     * that never came back.
     *
     * Falls back to the caller's default only when the default is itself
     * allowed, and answers 0 otherwise, which the caller reports as a refusal.
     *
     * @param mixed $value
     * @param array $allowedIds
     * @param mixed $default
     *
     * @return int 0 when nothing usable could be resolved
     */
    public static function normaliseStateId($value, array $allowedIds, $default)
    {
        $allowed = array();
        foreach ($allowedIds as $id) {
            $id = (int) $id;
            if ($id > 0 && !in_array($id, $allowed, true)) {
                $allowed[] = $id;
            }
        }
        if ($allowed === array()) {
            return 0;
        }

        $posted = 0;
        if (is_int($value)) {
            $posted = $value;
        } elseif (is_string($value) && preg_match('/\A[0-9]{1,10}\z/', trim($value)) === 1) {
            $posted = (int) trim($value);
        }

        if (in_array($posted, $allowed, true)) {
            return $posted;
        }

        $default = (int) $default;

        return in_array($default, $allowed, true) ? $default : 0;
    }

    /**
     * The public half of a stored API key.
     *
     * @param mixed $key
     *
     * @return string '' when there is nothing safe to show
     */
    public static function keyFingerprint($key)
    {
        $key = is_string($key) ? trim($key) : '';
        if (NoHoldPayApi::keyMode($key) === null || strlen($key) < self::KEY_FINGERPRINT_LENGTH) {
            return '';
        }

        return substr($key, 0, self::KEY_FINGERPRINT_LENGTH);
    }

    /**
     * The token a back-office page hands its own buttons.
     *
     * NOT PrestaShop's page token, and the difference is the whole reason this
     * exists. PrestaShop 9 returns a RANDOMIZED form of its token from every
     * call - two calls in two requests of one session answer two different
     * strings that both validate through its own checker - so a value rendered
     * into a page can never be compared with hash_equals against a freshly
     * generated one. Measured on 9.1.4: two loads of the same order page carried
     * two different tokens. On PrestaShop 8 the same call is a deterministic
     * hash, so a comparison there works and the failure is invisible until the
     * button reaches a PrestaShop 9 shop, where every action answers "this page
     * has expired".
     *
     * PrestaShop's own token still guards the request: it travels in the address
     * the button posts to, and the platform checks it before any module code
     * runs. This one is the second gate, and it is ours, so it cannot drift with
     * a platform change we do not control.
     *
     * Bound to the employee and derived from the shop's own cookie secret, which
     * is the same construction PrestaShop's legacy token uses. Fails closed on
     * every ambiguity: no employee, no secret, or a hashing extension that is
     * not there all answer the empty string, and every caller treats an empty
     * token as a refusal rather than as a token that matches nothing.
     *
     * @param mixed $employeeId
     * @param mixed $secret     the shop's cookie key
     *
     * @return string '' when no token could be produced
     */
    public static function pageToken($employeeId, $secret)
    {
        $employeeId = is_int($employeeId) || (is_string($employeeId) && $employeeId !== '')
            ? (int) $employeeId
            : 0;
        if ($employeeId < 1) {
            return '';
        }
        if (!is_string($secret) || strlen($secret) < self::MIN_TOKEN_SECRET) {
            return '';
        }
        if (!function_exists('hash_hmac')) {
            return '';
        }

        $token = hash_hmac('sha256', 'noholdpay:page:' . $employeeId, $secret);

        return is_string($token) ? $token : '';
    }

    /**
     * @param mixed $value
     *
     * @return bool
     */
    public static function isUrlToken($value)
    {
        if (!is_string($value)) {
            return false;
        }

        return (bool) preg_match('/\A[0-9a-f]{' . self::URL_TOKEN_LENGTH . '}\z/', $value);
    }

    /**
     * Render random bytes as the webhook URL token.
     *
     * Hex rather than base64 for one reason: the token travels in a URL and is
     * stored in the configuration table, and hex is a fixed point under both
     * the sanitizer and every URL encoder, while base64 is a fixed point under
     * neither.
     *
     * @param mixed $bytes
     *
     * @return string|null null when the caller could not produce enough entropy
     */
    public static function urlTokenFromBytes($bytes)
    {
        if (!is_string($bytes) || strlen($bytes) !== self::URL_TOKEN_BYTES) {
            return null;
        }

        $token = bin2hex($bytes);

        return self::isUrlToken($token) ? $token : null;
    }
}
