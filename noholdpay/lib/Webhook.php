<?php
/**
 * Inbound webhook authentication for the NoHoldPay PrestaShop module.
 *
 * Header:    X-Webhook-Signature: t=<unix>,v1=<hex>[,v1=<hex>...]
 * Signature: HMAC-SHA256 over the byte string "<t>." . <raw body>, keyed with
 *            the shared secret.
 *
 * Three properties are easy to get wrong and every one of them loses money:
 *
 * - The signature covers the RAW BYTES. Decoding the JSON and re-encoding it
 *   produces a different string, so the caller must read php://input exactly
 *   once and hand those bytes here untouched.
 *
 * - During a secret rotation the platform emits SEVERAL v1 values in one
 *   header, and the one signed with the secret the merchant has already
 *   replaced can come first. A parser that stops at the first candidate
 *   rejects every delivery for the whole rotation window.
 *
 * - The signed string is prefixed with "<t>.". Hashing the body alone verifies
 *   nothing about the timestamp, which is what makes the skew check a replay
 *   defence rather than decoration.
 *
 * Verification returns a machine-readable REASON, not a bool, and that reason
 * leads the HTTP response body so it is visible in the NoHoldPay dashboard's
 * delivery view without the merchant hunting for a log file. A production
 * incident on the OpenCart sibling turned out to be a server clock 331 seconds
 * out of sync, and the reason string is what made it diagnosable in minutes
 * instead of days.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayWebhook
{
    /** Replay window in seconds when the merchant has not configured one. */
    const DEFAULT_TOLERANCE = 300;

    /** Below this the window is so tight that ordinary NTP jitter drops real deliveries. */
    const MIN_TOLERANCE = 60;

    /**
     * Widening the window weakens replay protection, so it is bounded on both
     * sides. Without a ceiling the path of least resistance when NTP drifts is
     * to keep raising the setting rather than fix the clock.
     */
    const MAX_TOLERANCE = 900;

    /** Larger than any legitimate delivery. Checked on the real body length. */
    const MAX_BODY_BYTES = 262144;

    /** Hex length of a SHA-256 digest. A candidate of any other length is not one. */
    const SIGNATURE_HEX_LENGTH = 64;

    /**
     * Longest timestamp we will treat as a timestamp.
     *
     * A unix second stays inside 12 digits until well past any plausible
     * deployment, and keeping the value inside the integer range is what makes
     * the number in `timestamp_skew:<n>s` truthful. A 30-digit `t` would
     * otherwise report a skew derived from an overflowed cast, which is worse
     * than no diagnostic at all.
     */
    const MAX_TIMESTAMP_DIGITS = 12;

    /**
     * Is this delivery authentic, and if not, why not?
     *
     * The check order is deliberate. A missing secret is OUR configuration gap
     * and must never be reported as the caller's malformed header, because the
     * reason string is the only thing the merchant sees and it has to send them
     * to the right screen.
     *
     * @param mixed $rawBody         the bytes read from php://input, untouched
     * @param mixed $signatureHeader the X-Webhook-Signature value
     * @param mixed $secret          the shared webhook secret
     * @param mixed $tolerance       configured replay window; normalised here
     * @param int|null $now          injected clock, so skew is testable without
     *                               touching the system time
     *
     * @return string|null null when the delivery is authentic, else exactly one
     *                     of: no_secret, no_signature_header, empty_body,
     *                     malformed_header, timestamp_skew:<n>s,
     *                     signature_mismatch:bodylen=<n>
     */
    public static function failureReason($rawBody, $signatureHeader, $secret, $tolerance, ?int $now = null)
    {
        $secret = is_string($secret) ? trim($secret) : '';
        if ($secret === '') {
            return 'no_secret';
        }

        $signatureHeader = is_string($signatureHeader) ? trim($signatureHeader) : '';
        if ($signatureHeader === '') {
            return 'no_signature_header';
        }

        // An empty body is refused before the signature check even when the
        // signature over the empty string verifies. There is nothing to act on,
        // and the caller answers a retryable status because a truncating proxy
        // is a receive-side condition the next attempt may not hit.
        if (!is_string($rawBody) || $rawBody === '') {
            return 'empty_body';
        }

        $parsed = self::parseSignatureHeader($signatureHeader);
        if ($parsed === null
            || $parsed['t'] === null
            || !ctype_digit($parsed['t'])
            || strlen($parsed['t']) > self::MAX_TIMESTAMP_DIGITS
            || count($parsed['v1']) === 0
        ) {
            return 'malformed_header';
        }

        $now = ($now === null) ? time() : (int) $now;
        $skew = abs($now - (int) $parsed['t']);
        if ($skew > self::normaliseTolerance($tolerance)) {
            return 'timestamp_skew:' . $skew . 's';
        }

        // The timestamp is part of the signed string, so a captured body cannot
        // be replayed under a fresh timestamp.
        $expected = hash_hmac('sha256', $parsed['t'] . '.' . $rawBody, $secret);

        foreach ($parsed['v1'] as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return null;
            }
        }

        // The body length is in the reason because the commonest real cause of
        // a mismatch is a proxy or a framework having altered the bytes, and
        // the length is the cheapest evidence of that which is safe to publish.
        return 'signature_mismatch:bodylen=' . strlen($rawBody);
    }

    /**
     * Pull the timestamp and every signature candidate out of the header.
     *
     * Accepts both shapes a rotation produces: repeated keys
     * (t=1,v1=a,v1=b) and a bare continuation (t=1,v1=a,b).
     *
     * Candidates are filtered here, not by the caller, so there is exactly one
     * place that decides what a signature looks like. Anything that is not
     * lowercase hex of digest length is not a candidate at all: a half-rotated
     * secret produces a well-formed hex that fails to match, which is a
     * retryable mismatch, whereas junk in the v1 slot means the caller is not
     * speaking this protocol and must not be granted the retry ladder.
     *
     * @param mixed $header
     *
     * @return array|null array('t' => string|null, 'v1' => array) or null when
     *                    nothing recognisable was found. 't' is returned raw and
     *                    is validated by the caller; an empty 't=' comes back as
     *                    '' rather than null so a present-but-blank timestamp is
     *                    distinguishable from an absent one.
     */
    public static function parseSignatureHeader($header)
    {
        if (!is_string($header) || trim($header) === '') {
            return null;
        }

        $timestamp = null;
        $sawTimestamp = false;
        $signatures = array();
        $lastKey = null;

        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            if (strpos($part, '=') !== false) {
                $pair = explode('=', $part, 2);
                $key = trim($pair[0]);
                $value = trim($pair[1]);

                if ($key === 't') {
                    $timestamp = $value;
                    $sawTimestamp = true;
                    $lastKey = 't';
                } elseif ($key === 'v1') {
                    if (self::isSignatureCandidate($value)) {
                        $signatures[] = $value;
                    }
                    // Tracked even when the value is rejected, so a bare
                    // continuation after a malformed first candidate is still
                    // read as a candidate rather than silently dropped.
                    $lastKey = 'v1';
                } else {
                    // An unknown key ends the continuation run. A bare value
                    // after "v0=..." belongs to that key, not to us.
                    $lastKey = $key;
                }
            } elseif ($lastKey === 'v1' && self::isSignatureCandidate($part)) {
                $signatures[] = $part;
            }
        }

        if (!$sawTimestamp && count($signatures) === 0) {
            return null;
        }

        return array('t' => $timestamp, 'v1' => $signatures);
    }

    /**
     * Clamp the configured replay window into the supported range.
     *
     * Missing or non-numeric gives the default rather than the floor, because
     * "unset" is not the same statement as "as tight as allowed".
     *
     * @param mixed $value
     *
     * @return int
     */
    public static function normaliseTolerance($value)
    {
        if (is_int($value)) {
            $seconds = $value;
        } elseif (is_float($value) && is_finite($value)) {
            $seconds = (int) $value;
        } elseif (is_string($value) && is_numeric($value)) {
            $seconds = (int) $value;
        } else {
            return self::DEFAULT_TOLERANCE;
        }

        if ($seconds < self::MIN_TOLERANCE) {
            return self::MIN_TOLERANCE;
        }
        if ($seconds > self::MAX_TOLERANCE) {
            return self::MAX_TOLERANCE;
        }

        return $seconds;
    }

    /**
     * Is the body past the cap?
     *
     * Measured with strlen on the body we actually received. CONTENT_LENGTH is
     * attacker-supplied and gating on it lets a caller declare one byte and
     * send a megabyte, or declare a megabyte and have a real delivery refused.
     *
     * @param mixed $rawBody
     *
     * @return bool
     */
    public static function bodyTooLarge($rawBody)
    {
        if (!is_string($rawBody)) {
            return false;
        }

        return strlen($rawBody) > self::MAX_BODY_BYTES;
    }

    /**
     * Anchored \A..\z, never ^..$: PCRE's $ also matches before a final
     * newline, so a 64-hex candidate with a newline glued to it would pass a
     * ^..$ length check. Both call sites trim() before they get here, so today
     * that value cannot reach this function - the anchor is what keeps that
     * true when a third call site is added.
     *
     * @param string $value
     *
     * @return bool
     */
    private static function isSignatureCandidate($value)
    {
        if (!is_string($value) || $value === '') {
            return false;
        }

        return (bool) preg_match(
            '/\A[0-9a-f]{' . self::SIGNATURE_HEX_LENGTH . '}\z/',
            $value
        );
    }
}
