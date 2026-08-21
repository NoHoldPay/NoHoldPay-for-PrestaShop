<?php
/**
 * Merchant API client for the NoHoldPay PrestaShop module.
 *
 * Raw cURL, never Guzzle. PrestaShop 8.2.7 ships guzzlehttp/guzzle in core and
 * PrestaShop 9.1.4 does not, so a module that depends on it works on one major
 * and fatals on the other. One artifact serves both, so it depends on neither.
 *
 * Nothing here throws. A throw out of this class inside the webhook handler
 * becomes a 500, and the delivery ladder then spends 35 hours retrying a request
 * that can never succeed. Every outcome - transport failure, malformed JSON, an
 * unexpected shape - comes back as the same envelope with `ok` false, and
 * callers branch on the stable `code`, never on message text.
 *
 * `status` 0 means the request never completed. The caller's verdict ladder
 * classifies status 0 and status >= 500 as transient, so a response that arrived
 * but is unusable must NOT be reported as status 0 - it did complete, and
 * pretending otherwise sends a permanent failure round the retry ladder forever.
 * The one exception is a transfer that broke mid-body, which is documented at
 * its branch below.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayApi
{
    /** Used whenever the merchant's override is absent or unusable. */
    const DEFAULT_BASE_URL = 'https://api.noholdpay.com';

    /**
     * Both timeouts are load-bearing rather than hygiene. The create call runs
     * while the redirect controller holds a cart-scoped MySQL advisory lock, so
     * an unbounded request pins that lock for a whole worker lifetime and every
     * later attempt on the same cart waits behind it.
     */
    const CONNECT_TIMEOUT = 5;
    const TIMEOUT = 15;

    /**
     * The ceiling the opportunistic maintenance pass runs under instead.
     *
     * That pass rides an admin page load, and neither its batch bound nor its
     * wall-clock budget can interrupt a request already in flight, so the real
     * worst case for the page is the budget plus one full client timeout. On a
     * shop whose API is timing out that measured 15.2 seconds per admin page -
     * which is precisely the shop whose merchant most needs a responsive admin
     * page to find out why.
     *
     * Shortening it costs nothing the pass cares about: a call slower than this
     * is read as transient, which means do nothing and leave the row for the
     * next pass. The money path is deliberately NOT shortened. The webhook's
     * pre-credit re-verification keeps the full ceiling, because there a give-up
     * is a delivery answered 503 and retried against the ladder.
     */
    const MAINTENANCE_CONNECT_TIMEOUT = 3;
    const MAINTENANCE_TIMEOUT = 6;

    /** Search bounds, mirroring what the API itself enforces on `q`. */
    const SEARCH_PER_PAGE = 100;
    const SEARCH_MIN_LENGTH = 3;
    const SEARCH_MAX_LENGTH = 200;

    /** Replacement text for a scrubbed credential. */
    const REDACTED = '[redacted]';

    /**
     * A "secret" shorter than this is not scrubbed. Redacting a one or two byte
     * needle would shred unrelated text and produce a diagnostic that is worse
     * than the one it was protecting.
     */
    const MIN_SECRET_LENGTH = 8;

    /** Sent as the User-Agent when the caller supplies nothing better. */
    const DEFAULT_USER_AGENT = 'noholdpay-prestashop';

    /** @var string base URL, scheme-checked, no trailing slash */
    private $baseUrl;

    /** @var string may be empty; a call refuses rather than send a blank Bearer */
    private $apiKey;

    /** @var string printable ASCII only, so it cannot split the request */
    private $userAgent;

    /** @var int */
    private $connectTimeout = self::CONNECT_TIMEOUT;

    /** @var int */
    private $timeout = self::TIMEOUT;

    /**
     * @param mixed $baseUrl   merchant override, or empty for the default
     * @param mixed $apiKey    pk_live_ / pk_test_ key
     * @param mixed $userAgent module name and version, for the API's own logs
     */
    public function __construct($baseUrl, $apiKey, $userAgent = null)
    {
        $this->baseUrl = self::normaliseBaseUrl($baseUrl);
        $this->apiKey = is_string($apiKey) ? trim($apiKey) : '';
        $this->userAgent = self::normaliseUserAgent($userAgent);
    }

    /**
     * Run this client under a shorter ceiling.
     *
     * Only ever shortens. A value at or above the money-path ceiling, or below
     * one second, is ignored and the defaults stand. The clamp is the point: a
     * caller that could LENGTHEN the ceiling could pin the cart-scoped advisory
     * lock the create call holds for as long as it liked, which is the hazard
     * the constants exist to bound in the first place.
     *
     * @param mixed $connect
     * @param mixed $total
     *
     * @return void
     */
    public function shortenTimeouts($connect, $total)
    {
        $connect = (int) $connect;
        $total = (int) $total;

        if ($connect >= 1 && $connect < self::CONNECT_TIMEOUT) {
            $this->connectTimeout = $connect;
        }
        if ($total >= 1 && $total < self::TIMEOUT) {
            $this->timeout = $total;
        }
    }

    /**
     * @return array the ceilings this client will actually use
     */
    public function timeouts()
    {
        return array('connect' => $this->connectTimeout, 'total' => $this->timeout);
    }

    /**
     * Which mode does this key put the account in?
     *
     * The prefix is the ONLY authority. There is no separate live/test switch,
     * here or on the platform, so a module-side toggle could only ever disagree
     * with the key that is actually authenticating the call.
     *
     * @param mixed $key
     *
     * @return string|null 'live', 'test', or null when the prefix says neither
     */
    public static function keyMode($key)
    {
        if (!is_string($key)) {
            return null;
        }
        $key = trim($key);

        // strpos, not str_starts_with: that builtin is PHP 8.0 and this module
        // runs on 7.2. It parses cleanly here and fatals on the merchant's host.
        if (strpos($key, 'pk_live_') === 0) {
            return 'live';
        }
        if (strpos($key, 'pk_test_') === 0) {
            return 'test';
        }

        return null;
    }

    /**
     * The codes this class produces WITHOUT reaching the network.
     *
     * They all carry status 0, which the verdict ladder reads as transient. That
     * is wrong for every one of them - the same call will fail identically on
     * every retry - so the ladder must test the code before it tests the status.
     * Exposed as data rather than described in prose so the ladder cannot drift
     * from the client as codes are added.
     *
     * @return array
     */
    public static function clientRefusalCodes()
    {
        return ['NO_API_KEY', 'INVALID_API_KEY', 'INVALID_PAYMENT_ID', 'INVALID_QUERY', 'REQUEST_ENCODE_FAILED'];
    }

    /**
     * Remove every occurrence of each secret from a string.
     *
     * Applied to everything that leaves this class, because the API key is the
     * one value in the module that must never reach a log, a message, or a
     * back-office panel. The caller's logger must run merchant-visible text
     * through this too - the client scrubs what it emits, not what someone else
     * assembles from its inputs.
     *
     * @param mixed $text
     * @param array $secrets
     *
     * @return string
     */
    public static function scrub($text, array $secrets)
    {
        $out = is_string($text) ? $text : '';

        foreach ($secrets as $secret) {
            if (!is_string($secret) || strlen($secret) < self::MIN_SECRET_LENGTH) {
                continue;
            }
            $out = str_replace($secret, self::REDACTED, $out);
        }

        return $out;
    }

    /**
     * The base URL every call is sent to, after the override check.
     *
     * @return string
     */
    public function baseUrl()
    {
        return $this->baseUrl;
    }

    /**
     * @return string|null
     */
    public function mode()
    {
        return self::keyMode($this->apiKey);
    }

    /**
     * Is a key configured at all?
     *
     * There is deliberately no accessor for the key itself. The only code that
     * needs its bytes is the header builder below, which never returns them.
     *
     * @return bool
     */
    public function hasApiKey()
    {
        return $this->apiKey !== '';
    }

    /**
     * What a dumper is shown instead of the private properties.
     *
     * No return value of this class carries the key, but the OBJECT still does,
     * and PrestaShop dev mode renders an uncaught throw through a dumper that
     * walks private properties. This closes var_dump(), print_r() and
     * Symfony's VarDumper, all of which honour __debugInfo() - verified on
     * 7.2.34 and 8.5.
     *
     * It does NOT close var_export(), which ignores the method by design
     * because its output has to be valid PHP, nor a PHP 7.2 stack trace, which
     * lists constructor arguments (zend.exception_ignore_args only arrived in
     * 7.4). Neither is reachable from anything this class does - it catches
     * \Throwable around its one outbound call - so the remaining rule is the
     * caller's: never var_export this object and never hand it to a logger.
     *
     * @return array
     */
    public function __debugInfo()
    {
        return [
            'baseUrl' => $this->baseUrl,
            'apiKey' => $this->apiKey === '' ? '' : self::REDACTED,
            'userAgent' => $this->userAgent,
        ];
    }

    /**
     * @param array $body
     *
     * @return array the normalised envelope
     */
    public function createPayment(array $body)
    {
        return $this->request('POST', '/api/v1/payments', $body);
    }

    /**
     * @param mixed $paymentId
     *
     * @return array
     */
    public function getPayment($paymentId)
    {
        $paymentId = is_string($paymentId) ? trim($paymentId) : '';

        // An empty id would build '/api/v1/payments/', which is the LIST route
        // with a trailing slash. That answers 200 with a page of this merchant's
        // payments, and a caller expecting one payment would re-verify a
        // confirmed webhook against a stranger's row.
        if ($paymentId === '') {
            return self::refusal('INVALID_PAYMENT_ID', 'No payment id was supplied.');
        }

        return $this->request('GET', '/api/v1/payments/' . rawurlencode($paymentId));
    }

    /**
     * Substring search across order_id, description and customer_email.
     *
     * The API refuses a query below three characters, and an EMPTY one would
     * not be refused - it would return every payment on the account. The
     * conflict-recovery path adopts a payment by matching what comes back, so
     * handing it an unfiltered page is how one cart adopts another cart's
     * checkout. Refuse locally rather than rely on the server's floor.
     *
     * @param mixed $query
     *
     * @return array
     */
    public function searchPayments($query)
    {
        $query = is_string($query) ? trim($query) : '';

        if (strlen($query) < self::SEARCH_MIN_LENGTH || strlen($query) > self::SEARCH_MAX_LENGTH) {
            return self::refusal('INVALID_QUERY', 'The search query is empty or out of range.');
        }

        return $this->request(
            'GET',
            '/api/v1/payments?per_page=' . self::SEARCH_PER_PAGE . '&q=' . rawurlencode($query)
        );
    }

    /**
     * Cheapest authenticated read for the configuration self-check.
     *
     * The enabled chain list is read-only and account-scoped, so it proves the
     * key, the mode and the base URL in one call while creating nothing. The
     * self-check must never probe by minting a payment: every mint holds
     * capacity against the merchant's in-flight limit and on some chains
     * consumes a per-payment reference from a small pool.
     *
     * @return array
     */
    public function ping()
    {
        return $this->request('GET', '/api/v1/chains');
    }

    /**
     * The single transport. Every call goes through here so the TLS and timeout
     * options below cannot drift between call sites.
     *
     * Overridable rather than private because the whole verification path has to
     * be testable with no network: a suite that can only exercise the happy path
     * is not evidence about the failure paths, and the failure paths are the
     * ones that decide whether a confirmed payment is credited.
     *
     * @param string      $method
     * @param string      $url
     * @param array       $headers
     * @param string|null $body
     *
     * @return array {status: int, body: string|false, error: string}
     */
    protected function transport($method, $url, array $headers, $body)
    {
        $options = $this->curlOptions($method, $url, $headers, $body);
        if ($options === []) {
            return ['status' => 0, 'body' => false, 'error' => 'the cURL extension is not available'];
        }

        $ch = curl_init();
        if ($ch === false) {
            return ['status' => 0, 'body' => false, 'error' => 'curl_init failed'];
        }

        curl_setopt_array($ch, $options);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = (string) curl_error($ch);

        // The handle is deliberately NOT closed by hand. It is function-local,
        // so returning frees it on every supported version: a resource on 7.2
        // through 7.4 and a refcounted object from 8.0. An explicit close would
        // free nothing extra and would RAISE A DEPRECATION on 8.5, which is the
        // one thing this file must never do. Every call this module makes to
        // the platform passes through here, including the re-verification a
        // webhook runs before money is recorded, and a diagnostic on that path
        // is what turns a deliberate retryable refusal into a success the
        // platform never retries. Measured on 8.5.0: the shop's log carried one
        // deprecation for this line on every request that reached the platform.
        // The same reasoning already keeps CURLOPT_PROTOCOLS out of the option
        // set below. A static gate keeps the call from coming back.
        return ['status' => $status, 'body' => $raw, 'error' => $error];
    }

    /**
     * The cURL option set, built in one place and returned so it can be asserted.
     *
     * SSL_VERIFYPEER, SSL_VERIFYHOST and FOLLOWLOCATION are not preferences. A
     * followed redirect replays the Authorization header to whatever host the
     * redirect names, which hands the merchant's live key to that host; and an
     * unverified peer is the same disclosure without needing the redirect.
     *
     * CURLOPT_PROTOCOLS is deliberately absent: the scheme is already fixed by
     * normaliseBaseUrl() and redirects are off, so it would add nothing, while
     * libcurl has deprecated the option and a deprecation notice raised on this
     * path sends headers before PrestaShop opens its output buffer.
     *
     * @param string      $method
     * @param string      $url
     * @param array       $headers
     * @param string|null $body
     *
     * @return array empty when ext-curl is missing
     */
    protected function curlOptions($method, $url, array $headers, $body)
    {
        if (!function_exists('curl_init')) {
            return [];
        }

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => $this->userAgent,
        ];

        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        return $options;
    }

    /**
     * Issue one request and normalise everything that can come back.
     *
     * @param string     $method
     * @param string     $path
     * @param array|null $body
     *
     * @return array
     */
    private function request($method, $path, ?array $body = null)
    {
        if ($this->apiKey === '') {
            return self::refusal('NO_API_KEY', 'No NoHoldPay API key is configured.');
        }

        // A key carrying a control byte would inject a header line into our own
        // authenticated request. Refuse it rather than silently strip it: a
        // mangled credential fails in a way nobody can diagnose.
        if (preg_match('/[^\x21-\x7E]/', $this->apiKey) === 1) {
            return self::refusal('INVALID_API_KEY', 'The configured API key contains unusable characters.');
        }

        $encoded = null;
        if ($body !== null) {
            $encoded = json_encode($body);
            if (!is_string($encoded)) {
                // json_encode returns false on invalid UTF-8 rather than
                // throwing. Sending the coerced "" would be a request that means
                // something entirely different from the one that was asked for.
                return self::refusal('REQUEST_ENCODE_FAILED', 'The request body could not be encoded.');
            }
        }

        $response = null;
        try {
            $response = $this->transport($method, $this->baseUrl . $path, $this->headers($encoded !== null), $encoded);
        } catch (\Throwable $e) {
            // \Throwable, not \Exception: curl_setopt_array raises ValueError on
            // PHP 8 for an option it rejects, and an Error is not an Exception.
            // This class promises never to throw, so the promise is enforced
            // here rather than assumed of everything below it.
            $response = null;
        }

        return $this->interpret($response);
    }

    /**
     * Turn a transport result into the envelope.
     *
     * @param mixed $response
     *
     * @return array
     */
    private function interpret($response)
    {
        $result = self::envelope();

        if (!is_array($response)) {
            $result['code'] = 'TRANSPORT_ERROR';
            $result['message'] = 'Could not reach NoHoldPay.';

            return $result;
        }

        $status = isset($response['status']) ? (int) $response['status'] : 0;
        $raw = isset($response['body']) ? $response['body'] : null;

        // A non-string body means the transfer broke: cURL returns false on a
        // connect failure, a timeout, and on a body that stopped arriving
        // part-way through. libcurl may still report a status code for that last
        // case, and reporting it would classify a truncated response as a
        // permanent HTTP outcome. The request did not complete, so status 0 is
        // the honest answer and the delivery is retried.
        if (!is_string($raw)) {
            $result['code'] = 'TRANSPORT_ERROR';
            $result['message'] = 'Could not reach NoHoldPay.';

            return $result;
        }

        $result['status'] = $status;
        $decoded = json_decode($raw, true);

        if ($status >= 200 && $status < 300) {
            return $this->interpretSuccess($result, $decoded);
        }

        return $this->interpretError($result, $decoded, $status);
    }

    /**
     * A 2xx is only a success if it carries the envelope the platform documents.
     *
     * `ok` stays false for anything else. A captive portal, a proxy error page
     * or a truncated body can all arrive as 200, and reporting one as a success
     * with no data hands the caller a shape it will read as "the payment does
     * not match", which records a mismatch and alerts the merchant about a
     * problem they do not have.
     *
     * @param array $result
     * @param mixed $decoded
     *
     * @return array
     */
    private function interpretSuccess(array $result, $decoded)
    {
        if (!is_array($decoded) || !array_key_exists('data', $decoded) || !is_array($decoded['data'])) {
            $result['code'] = 'INVALID_RESPONSE';
            $result['message'] = 'NoHoldPay returned a response that could not be read.';

            return $result;
        }

        $result['ok'] = true;
        $result['data'] = $decoded['data'];

        if (isset($decoded['meta']) && is_array($decoded['meta'])) {
            $result['meta'] = $decoded['meta'];
        }

        return $result;
    }

    /**
     * @param array $result
     * @param mixed $decoded
     * @param int   $status
     *
     * @return array
     */
    private function interpretError(array $result, $decoded, $status)
    {
        $code = '';
        $message = '';

        if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
            $error = $decoded['error'];
            if (isset($error['code']) && is_string($error['code'])) {
                $code = trim($error['code']);
            }
            if (isset($error['message']) && is_string($error['message'])) {
                $message = trim($error['message']);
            }
        }

        // Never an empty code on a failure. Callers dispatch on the code, and an
        // empty one collapses every unrecognised failure into the same branch as
        // a deliberately handled one.
        if ($code === '') {
            $code = 'API_ERROR';
        }
        if ($message === '') {
            $message = 'NoHoldPay returned HTTP ' . $status . '.';
        }

        $result['code'] = $this->redact($code);
        $result['message'] = $this->redact($message);

        return $result;
    }

    /**
     * @param bool $hasBody
     *
     * @return array
     */
    private function headers($hasBody)
    {
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Accept: application/json',
            // Suppress libcurl's 100-continue handshake. It adds a round trip on
            // any body over 1KB and, when an intermediary never answers it,
            // stalls for a full second before sending. That second is spent
            // holding the cart lock.
            'Expect:',
        ];

        if ($hasBody) {
            $headers[] = 'Content-Type: application/json';
        }

        return $headers;
    }

    /**
     * @param mixed $text
     *
     * @return string
     */
    private function redact($text)
    {
        return self::scrub($text, [$this->apiKey]);
    }

    /**
     * The shape returned on every path, success or failure.
     *
     * @return array
     */
    private static function envelope()
    {
        return [
            'ok' => false,
            'status' => 0,
            'data' => null,
            'meta' => null,
            'code' => null,
            'message' => null,
        ];
    }

    /**
     * A failure decided before anything went on the wire.
     *
     * @param string $code
     * @param string $message
     *
     * @return array
     */
    private static function refusal($code, $message)
    {
        $result = self::envelope();
        $result['code'] = (string) $code;
        $result['message'] = (string) $message;

        return $result;
    }

    /**
     * Syntactic check on the merchant's base-URL override.
     *
     * This is a backstop, NOT the safety gate: whether a live key may be sent to
     * a given host is decided by the caller before it constructs the client. An
     * override that fails either check is IGNORED rather than obeyed, so a
     * mistyped or tampered setting degrades to the correct endpoint instead of
     * shipping the key somewhere else.
     *
     * @param mixed $value
     *
     * @return string
     */
    private static function normaliseBaseUrl($value)
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return self::DEFAULT_BASE_URL;
        }

        // A query or fragment in the base would land in the middle of the URL
        // once a path is appended, producing a request to an endpoint nobody
        // named. Whitespace inside would do the same after cURL parses it.
        //
        // The first character after the scheme may not itself be a slash: the
        // trailing-slash trim below runs afterwards, and 'https:///' would
        // otherwise survive the pattern and trim down to 'https:'.
        //
        // Userinfo is refused with them. Every byte of a request to
        // 'https://api.noholdpay.com@evil.example/' goes to evil.example,
        // including the Authorization header, while the setting reads as the
        // real endpoint to anyone skimming it.
        //
        // Anchored \A..\z, never ^..$: PCRE's $ also matches before a final
        // newline, so a trailing newline would survive into CURLOPT_URL. The
        // trim() above already removes one, so this is the belt to that
        // braces - the anchor holds if the trim is ever moved or dropped.
        if (preg_match('#\Ahttps?://[^\s?\#/@]+[^\s?\#@]*\z#i', $value) !== 1) {
            return self::DEFAULT_BASE_URL;
        }

        return rtrim($value, '/');
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    private static function normaliseUserAgent($value)
    {
        $value = is_string($value) ? trim($value) : '';

        // Anything outside printable ASCII is dropped rather than rejected: the
        // User-Agent is diagnostic, but a newline in it would split our own
        // request into two.
        $value = preg_replace('/[^\x20-\x7E]/', '', $value);
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? self::DEFAULT_USER_AGENT : $value;
    }
}
