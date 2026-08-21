<?php
/**
 * What the Test-webhook-URL button learned from calling the shop's own webhook.
 *
 * The commonest integration failure by far is a webhook address that was never
 * reachable at all, and from inside the shop every one of its causes looks
 * exactly like a wrong secret. So the button makes the round trip and this class
 * reads the result - and the ONE property that matters is that it never answers
 * "the test failed". Four things can come back, they have completely different
 * fixes, and a merchant handed a single failure sentence goes looking in the
 * wrong place for all but one of them:
 *
 *   reached and healthy    our own module answered its health probe. Whatever
 *                          remains wrong is a stored credential, and that half
 *                          of the answer is the failure channel's to write.
 *   token refused          something reached this module but the address it
 *                          arrived on no longer carries the token this shop
 *                          signs it with. Almost always a proxy or a security
 *                          module eating the query string.
 *   not our module         something answered, and it was not this controller.
 *                          A directory rule, maintenance mode, a geolocation
 *                          filter or a rewrite that never reaches the module.
 *   unreachable            nothing answered at all. DNS, the firewall, the
 *                          certificate, or a host that cannot call itself.
 *
 * The local half of the verdict - is the address usable, is it public, is a
 * token stored, is a secret stored - is NOT decided here. It already has one
 * implementation in the failure channel, this calls it, and a second opinion
 * would be a second thing to keep in step with the platform.
 *
 * PURE. Everything is a static over values the caller gathered, so every branch
 * is reachable from a table with no network, no database and no PrestaShop.
 *
 * Nothing from the response body is ever echoed back. The body can be a whole
 * theme page, or an error page naming absolute paths, and this payload is what
 * a merchant screenshots into a support conversation.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayWebhookProbe
{
    /** Our own module answered its health probe. */
    const REACHED_HEALTHY = 'reached_healthy';

    /** This module answered, and refused the address the request arrived on. */
    const REACHED_TOKEN_REFUSED = 'reached_token_refused';

    /** Something answered and it was not this controller. */
    const REACHED_NOT_OURS = 'reached_not_ours';

    /** Nothing answered at all. */
    const UNREACHABLE = 'unreachable';

    /** No request was worth making, and the local half says why. */
    const NOT_ATTEMPTED = 'not_attempted';

    /**
     * The body the URL-token gate answers a mismatch with.
     *
     * Matched exactly rather than by substring. A themed 404 page can easily
     * contain any word we might look for, and reading one as our own refusal
     * would send the merchant to fix a token that was never wrong.
     */
    const BODY_TOKEN_MISMATCH = 'url_token_mismatch';

    /** The body the same gate answers with when it could not READ the token. */
    const BODY_TOKEN_UNREADABLE = 'url_token_unreadable';

    /**
     * Longest body still worth trying to read as our health probe.
     *
     * The probe answer is a couple of hundred bytes. Anything larger is a page,
     * and a page is not our controller whatever it decodes to, so the size test
     * comes first and no large body is ever handed to the JSON parser.
     */
    const MAX_PROBE_BODY = 4096;

    /** Longest transport error quoted back to the merchant. */
    const MAX_ERROR = 120;

    /**
     * Is a round trip worth making at all?
     *
     * Asked separately so the caller can decide not to spend a request, and
     * decided by the failure channel's own classifier rather than by a rule
     * written here.
     *
     * @param array $facts the health-probe facts
     *
     * @return bool
     */
    public static function worthAttempting(array $facts)
    {
        $local = NoHoldPayFailures::healthProbe($facts);

        return isset($local['url_status']) && $local['url_status'] === NoHoldPayFailures::URL_OK;
    }

    /**
     * The whole answer, from the local facts and one response.
     *
     * The response is whatever the caller's transport produced, normalised to
     * status, error and body. A null response means no request was made.
     *
     * @param array $facts    the health-probe facts, webhook_url included
     * @param mixed $response array(status, error, body), or null
     *
     * @return array outcome, ok, host, status, message
     */
    public static function verdict(array $facts, $response = null)
    {
        $local = NoHoldPayFailures::healthProbe($facts);
        $host = isset($local['host']) && is_string($local['host']) ? $local['host'] : '';
        $named = $host === '' ? 'this shop address' : $host;

        // The local half refused before any request. Its sentence is the whole
        // answer, because nothing a round trip could add would change the fix.
        if (!isset($local['url_status']) || $local['url_status'] !== NoHoldPayFailures::URL_OK) {
            return self::answer(self::NOT_ATTEMPTED, false, $host, 0, self::localMessage($local));
        }

        if (!is_array($response)) {
            return self::answer(
                self::NOT_ATTEMPTED,
                false,
                $host,
                0,
                'This shop did not try to call its own webhook address, so nothing was learned about'
                    . ' whether NoHoldPay can reach it. Try the test again.'
            );
        }

        $status = self::intField($response, 'status');
        $body = self::stringField($response, 'body');
        $error = self::stringField($response, 'error');

        if ($status < 100) {
            return self::answer(self::UNREACHABLE, false, $host, 0, self::unreachableMessage($named, $error));
        }

        if (self::isOurProbe($status, $body)) {
            // Reached, and it really was this module. Whatever is left wrong is
            // a stored credential or a plain http address, and the failure
            // channel already has exactly one sentence for each of those.
            return self::answer(
                self::REACHED_HEALTHY,
                isset($local['ok']) && $local['ok'] === true,
                $host,
                $status,
                'NoHoldPay can reach this shop. ' . self::localMessage($local)
            );
        }

        if ($status === 404 && self::bodyIs($body, self::BODY_TOKEN_MISMATCH)) {
            return self::answer(
                self::REACHED_TOKEN_REFUSED,
                false,
                $host,
                $status,
                'The request reached this module at ' . $named . ', but the private token in the webhook'
                    . ' address was not there when it arrived, so the delivery was refused. Something'
                    . ' between the internet and PHP is removing the query string. Ask your host about any'
                    . ' proxy, cache or web application firewall in front of this shop. Nothing on this'
                    . ' page can work around it.'
            );
        }

        // Only on a refusal status. This module answers that body with a 503,
        // and a SUCCESS status carrying it means something in front of the shop
        // rewrote the status - which is the far more serious finding, because
        // NoHoldPay reads a success as delivered and stops retrying. That case
        // has to fall through to the not-ours arm, which says exactly that.
        if ($status >= 400 && self::bodyIs($body, self::BODY_TOKEN_UNREADABLE)) {
            return self::answer(
                self::REACHED_TOKEN_REFUSED,
                false,
                $host,
                $status,
                'The request reached this module at ' . $named . ', but the module could not read the'
                    . ' private token this shop signs its webhook address with, so it refused the delivery'
                    . ' rather than accept one it could not check. The self-check above reports the'
                    . ' database structure, which is the usual cause.'
            );
        }

        return self::answer(
            self::REACHED_NOT_OURS,
            false,
            $host,
            $status,
            self::notOursMessage($named, $status)
        );
    }

    // -----------------------------------------------------------------------
    // The copy
    // -----------------------------------------------------------------------

    /**
     * @param string $named host, or a stand-in phrase
     * @param string $error the transport's own words, already bounded
     *
     * @return string
     */
    private static function unreachableMessage($named, $error)
    {
        $message = 'Nothing answered at ' . $named . ', so NoHoldPay would not be able to deliver a payment'
            . ' notification to this shop either. Check that the address resolves from outside your'
            . ' network, that the certificate is valid and not expired, and that no firewall blocks'
            . ' inbound https. Some hosts also refuse to let a shop call its own public address, in'
            . ' which case NoHoldPay may still reach it - send a test delivery from your NoHoldPay'
            . ' dashboard to be sure.';

        $error = self::safe($error, self::MAX_ERROR);
        if ($error !== '') {
            $message .= ' The connection reported: ' . $error . '.';
        }

        return $message;
    }

    /**
     * @param string $named
     * @param int    $status
     *
     * @return string
     */
    private static function notOursMessage($named, $status)
    {
        $lead = 'Something answered at ' . $named . ' with HTTP ' . (int) $status
            . ', but it was not this module, so a payment notification would never reach it.';

        if ($status === 403) {
            return $lead . ' A 403 on a module address is usually the directory rules that ship with'
                . ' PrestaShop 9 blocking it, or a security module. Ask your host to allow requests to'
                . ' the module controller address.';
        }
        if ($status === 503) {
            return $lead . ' A 503 is usually maintenance mode. This module answers payment notifications'
                . ' even under maintenance, so a 503 here points at a proxy or a security module in front'
                . ' of the shop rather than at PrestaShop itself.';
        }
        if ($status === 404) {
            return $lead . ' A 404 means the address never reached this module at all. Save this page'
                . ' once to rebuild the address, copy it into your NoHoldPay dashboard again, and check'
                . ' that friendly URLs are switched on under Shop Parameters, Traffic and SEO.';
        }
        if ($status >= 200 && $status < 300) {
            return $lead . ' A success answer that is not this module means the address is being served'
                . ' by something else, usually a cache, a landing page or a redirect. NoHoldPay would read'
                . ' that as a delivered notification and stop retrying, so this has to be fixed before'
                . ' taking live payments.';
        }

        return $lead . ' Check what is serving that address before taking live payments.';
    }

    /**
     * @param array $local the failure channel's own answer
     *
     * @return string
     */
    private static function localMessage(array $local)
    {
        $message = isset($local['message']) && is_string($local['message']) ? trim($local['message']) : '';

        return $message === ''
            ? 'This shop could not describe its own webhook address.'
            : $message;
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Did OUR controller answer its health probe?
     *
     * Three conditions, all required. A 200 alone proves nothing - a cache or a
     * landing page answers 200 too, and that is the worst case of all, because
     * NoHoldPay would read it as a delivered notification. The size test runs
     * before the parse so no page-sized body is ever handed to the decoder.
     *
     * @param int    $status
     * @param string $body
     *
     * @return bool
     */
    private static function isOurProbe($status, $body)
    {
        if ((int) $status !== 200) {
            return false;
        }
        if ($body === '' || strlen($body) > self::MAX_PROBE_BODY) {
            return false;
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return false;
        }

        return isset($decoded['module']) && $decoded['module'] === 'noholdpay';
    }

    /**
     * Is the body exactly this one word?
     *
     * Trimmed and compared whole. A themed error page can contain any word this
     * module answers with, and reading one as our own refusal sends the merchant
     * to fix something that was never wrong.
     *
     * @param string $body
     * @param string $expected
     *
     * @return bool
     */
    private static function bodyIs($body, $expected)
    {
        return trim($body) === $expected;
    }

    /**
     * @param string $outcome
     * @param bool   $ok
     * @param string $host
     * @param int    $status
     * @param string $message
     *
     * @return array
     */
    private static function answer($outcome, $ok, $host, $status, $message)
    {
        return array(
            'outcome' => $outcome,
            'ok' => $ok === true,
            'host' => self::safe($host, NoHoldPayFailures::MAX_HOST),
            'status' => (int) $status,
            'message' => $message,
        );
    }

    /**
     * @param array  $response
     * @param string $key
     *
     * @return int
     */
    private static function intField(array $response, $key)
    {
        if (!isset($response[$key])) {
            return 0;
        }
        if (is_int($response[$key])) {
            return $response[$key];
        }
        if (is_string($response[$key]) && preg_match('/\A[0-9]{1,6}\z/', $response[$key]) === 1) {
            return (int) $response[$key];
        }

        return 0;
    }

    /**
     * @param array  $response
     * @param string $key
     *
     * @return string
     */
    private static function stringField(array $response, $key)
    {
        return isset($response[$key]) && is_string($response[$key]) ? $response[$key] : '';
    }

    /**
     * Make a value safe to put on a page, through the module's one scrubber.
     *
     * @param mixed $value
     * @param int   $max
     *
     * @return string
     */
    private static function safe($value, $max)
    {
        if (!is_string($value)) {
            return '';
        }

        $clean = preg_replace('/[^\x20-\x7E]/', ' ', $value);
        if (!is_string($clean)) {
            return '';
        }

        // Assigned before it is trimmed. preg_replace answers null on a
        // backtrack limit, and handing null to trim() is a deprecation on the
        // newest PHP this module supports.
        $collapsed = preg_replace('/[[:space:]]+/', ' ', $clean);
        if (!is_string($collapsed)) {
            return '';
        }

        $clean = trim($collapsed);
        if ($clean === '') {
            return '';
        }

        $scrubbed = NoHoldPayLog::scrub($clean);
        if (!is_string($scrubbed) || $scrubbed === '') {
            return '';
        }

        return substr($scrubbed, 0, (int) $max);
    }
}
