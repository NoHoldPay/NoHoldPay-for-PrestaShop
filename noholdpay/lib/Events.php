<?php
/**
 * Webhook event routing for the NoHoldPay PrestaShop module.
 *
 * Routing is keyed on the envelope's `event` field and NEVER on `data.status`.
 * That is not a style preference: `payment.overpaid` carries
 * `data.status == "confirmed"`, so a status-keyed switch fires the credit path
 * twice for a single overpaid order. Three of the eleven surveyed PrestaShop
 * crypto modules ship exactly that bug. Nothing in this file reads a status
 * field, and the stored terminal status is derived from the ROUTED EVENT so the
 * one place the payload's own status could still leak in is closed too.
 *
 * The action a routed event maps onto is the whole of the decision. The webhook
 * controller owns the PrestaShop side of it - which state id, which note, which
 * lock - because the pure layer must run with nothing but PHP.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayEvents
{
    /** Re-verify against the API, then credit the quote and settle the order set. */
    const ACTION_SETTLE = 'settle';

    /**
     * Settle on its own arm: credit the QUOTE only, note the surplus, never
     * credit the surplus. Separate from ACTION_SETTLE on purpose - collapsing
     * the two is how a status-keyed switch double-credits an overpaid order.
     */
    const ACTION_SETTLE_OVERPAID = 'settle_overpaid';

    /** Note it and move the order to the confirming state. No money recorded. */
    const ACTION_PROGRESS = 'progress';

    /** Note how far short the payment fell, move to the underpaid state, record NOTHING. */
    const ACTION_UNDERPAID = 'underpaid';

    /**
     * Note it and stamp expired_at. Deliberately NOT terminal: a transaction
     * inside the chain's late-grace window revives an expired payment, so
     * cancelling here would strand a payment that is still about to confirm.
     */
    const ACTION_EXPIRED = 'expired';

    /** Note only. The order's state is not touched. */
    const ACTION_NOTE = 'note';

    /** Note it, stamp the row terminal, move to the configured dead state. */
    const ACTION_TERMINAL = 'terminal';

    /** Note it, stamp the row terminal, move to the configured refund state. */
    const ACTION_REFUND = 'refund';

    /** A payment we already credited was undone on-chain. Escalate, never auto-adjust. */
    const ACTION_REVERSAL = 'reversal';

    /** Recognised and deliberately silent - it restates the state set at redirect. */
    const ACTION_IGNORE = 'ignore';

    /**
     * Byte budget for an on-chain reference carried into a note.
     *
     * The longest reference any supported family produces is a base58 Solana
     * signature at 88 characters, so 128 is headroom rather than a squeeze. It
     * exists because the field is attacker-influenced only in the sense that a
     * malformed upstream payload must not be able to push a megabyte into a
     * merchant-visible note.
     */
    const TX_HASH_MAX_BYTES = 128;

    /**
     * The thirteen events, and nothing else.
     *
     * Private, not the public static array the plan sketches. A public static
     * array is writable by any code in the process, and this table is the
     * fund-safety contract - an accidental assignment anywhere in a request
     * would rewrite the credit path's routing for the rest of it.
     *
     * @var array
     */
    private static $routes = [
        // Restates the state already set at redirect, so it produces no note at
        // all. Every other repeated delivery is still recorded: silently
        // dropping them hides the whole pre-confirmation trail, an underpayment
        // included, from the merchant.
        'payment.awaiting' => self::ACTION_IGNORE,
        'payment.detected' => self::ACTION_PROGRESS,
        'payment.confirming' => self::ACTION_PROGRESS,
        'payment.confirmed' => self::ACTION_SETTLE,
        'payment.overpaid' => self::ACTION_SETTLE_OVERPAID,
        'payment.underpaid' => self::ACTION_UNDERPAID,
        'payment.expired_underpaid' => self::ACTION_UNDERPAID,
        'payment.expired' => self::ACTION_EXPIRED,
        'payment.cancelled' => self::ACTION_TERMINAL,
        'payment.failed' => self::ACTION_TERMINAL,
        'payment.refund_requested' => self::ACTION_NOTE,
        'payment.refunded' => self::ACTION_REFUND,
        'payment.expired_reorged' => self::ACTION_REVERSAL,
    ];

    /**
     * What we write into our own `status` column when an event closes a payment
     * out. Every value here is derived from the event name, never from the
     * payload - see the file header for why that distinction is the point.
     *
     * `overpaid` is ours, not the platform's: the platform reports an overpaid
     * payment as `confirmed`. Storing `confirmed` for it would be indistinguish-
     * able from a clean settle in every later report and every support ticket,
     * which is precisely the information the separate arm exists to keep.
     *
     * @var array
     */
    private static $terminal = [
        'payment.confirmed' => 'confirmed',
        'payment.overpaid' => 'overpaid',
        'payment.cancelled' => 'cancelled',
        'payment.failed' => 'failed',
        'payment.refunded' => 'refunded',
        'payment.expired_reorged' => 'expired_reorged',
    ];

    /**
     * Is this one of the thirteen events the platform emits?
     *
     * Non-strings answer false rather than being cast. An array reaching a
     * string cast is a fatal on modern PHP, and this is called on a field lifted
     * straight out of decoded JSON, where an array is one malformed delivery
     * away.
     *
     * @param mixed $event
     *
     * @return bool
     */
    public static function isKnown($event)
    {
        if (!is_string($event)) {
            return false;
        }

        return isset(self::$routes[$event]);
    }

    /**
     * The action for an event.
     *
     * @param mixed $event
     *
     * @return string|null null for anything we do not recognise. Distinct from
     *                     ACTION_IGNORE, which is a recognised event we
     *                     deliberately do nothing about: an unknown event is a
     *                     platform we have not caught up with, and the caller
     *                     has to record it rather than treat it as handled.
     */
    public static function routeFor($event)
    {
        if (!self::isKnown($event)) {
            return null;
        }

        return self::$routes[$event];
    }

    /**
     * Does this event move money?
     *
     * The only predicate the credit path may branch on. It reads the event and
     * nothing else, so an overpaid delivery arriving with `status: confirmed`
     * cannot reach the plain settle arm however the caller is written.
     *
     * @param mixed $event
     *
     * @return bool
     */
    public static function isSettleClass($event)
    {
        $action = self::routeFor($event);

        return $action === self::ACTION_SETTLE || $action === self::ACTION_SETTLE_OVERPAID;
    }

    /**
     * The status we persist when an event closes a payment out.
     *
     * @param mixed $event
     *
     * @return string|null null for every non-terminal event, including
     *                     `payment.expired` (late grace can revive it) and
     *                     `payment.underpaid` (a top-up can confirm it). A row
     *                     stamped terminal too early is a row the reuse
     *                     predicate lets a buyer mint a second payment against
     *                     while the first is still live.
     */
    public static function terminalStatusFor($event)
    {
        if (!is_string($event) || !isset(self::$terminal[$event])) {
            return null;
        }

        return self::$terminal[$event];
    }

    /**
     * May this event move an order that has ALREADY been paid?
     *
     * Everything else is refused by the settled-order guard and becomes a note
     * at the current status. The reachable failure without it: `payment.expired`
     * is delivered, hits a transient 503, `payment.confirmed` settles ten
     * minutes later, and the expired retry lands inside the ~35h ladder and
     * cancels a paid order, restoring stock, with the merchant holding the
     * crypto.
     *
     * @param mixed $event
     *
     * @return bool
     */
    public static function maySupersedeSettledOrder($event)
    {
        return $event === 'payment.refunded' || $event === 'payment.expired_reorged';
    }

    /**
     * Should this delivery leave a merchant-visible note even when it changes
     * nothing?
     *
     * True for every recognised event except `payment.awaiting`. False for an
     * unrecognised one only because the caller has its own louder path for
     * those; this predicate answers for the routed arms.
     *
     * @param mixed $event
     *
     * @return bool
     */
    public static function recordsNote($event)
    {
        $action = self::routeFor($event);

        return $action !== null && $action !== self::ACTION_IGNORE;
    }

    /**
     * Every event name, in table order.
     *
     * @return array
     */
    public static function known()
    {
        return array_keys(self::$routes);
    }

    /**
     * The merchant-facing caption for each display companion field.
     *
     * ONE table, because three different surfaces render these figures - an
     * order note written from a webhook, an order note written from the credit
     * decision, and the back-office payment panel - and a merchant meets more
     * than one of them for the same payment, sometimes on the same screen in
     * the same request. Two of them once said "Shortfall" and one said
     * "Short by" for the identical number, which reads as two different facts.
     * The caption lives here so a fourth surface cannot re-diverge.
     *
     * The FIELD LIST stays with each caller, because which figures belong on a
     * surface is genuinely per-surface: the panel names the amount still to
     * pay, a settlement note has no business repeating it. Only the wording is
     * shared.
     *
     * Companions only. The raw fields beside them carry the smallest unit, so
     * the raw field for a Bitcoin payment of about eight dollars reads as
     * thirteen thousand coins, and the decimal count lives on the coin record
     * where none of these surfaces can see it.
     *
     * @param array $fields wire field names, in the order to render them
     *
     * @return array field name to caption, unknown fields dropped
     */
    public static function figureCaptions(array $fields)
    {
        $captions = [
            'display_amount' => 'Amount to pay',
            'display_amount_received' => 'Received',
            'display_overpaid_amount' => 'Surplus',
            'display_shortfall' => 'Short by',
        ];

        $out = [];
        foreach ($fields as $field) {
            if (is_string($field) && isset($captions[$field])) {
                $out[$field] = $captions[$field];
            }
        }

        return $out;
    }

    /**
     * A value safe to put in a note, a log line or an outbound field.
     *
     * Cast, scrubbed to valid UTF-8, control characters folded to spaces, then
     * capped to a BYTE budget without splitting a multibyte character. A
     * character cap is the wrong tool: the API and our own columns count bytes,
     * and a store name in Japanese, Cyrillic or Greek is 2-3 bytes per character
     * and passes a character cap while still overflowing.
     *
     * Anything non-scalar reads as absent. A JSON null or a nested object
     * reaching a string cast raises a conversion notice on modern PHP, and a
     * notice printed on the webhook endpoint corrupts the response body the
     * platform parses - and sends headers, after which every deliberate 503
     * degrades to a 200 and the delivery is discarded with no retry.
     *
     * Never call this on a money figure. A float operand is cast with whatever
     * the `precision` ini says, which is exactly the class of silent corruption
     * NoHoldPayMoney exists to keep off the money path.
     *
     * @param mixed $value
     * @param mixed $max   byte budget
     *
     * @return string '' when there is nothing usable to say
     */
    public static function wireString($value, $max)
    {
        if (!is_scalar($value)) {
            return '';
        }

        $max = (int) $max;
        if ($max < 1) {
            return '';
        }

        $text = self::collapseSpaces(self::stripControl(self::scrubUtf8((string) $value)));
        if ($text === '' || strlen($text) <= $max) {
            return $text;
        }

        if (function_exists('mb_strcut')) {
            return trim(mb_strcut($text, 0, $max, 'UTF-8'));
        }

        return self::capBytesWithoutMbstring($text, $max);
    }

    /**
     * Read one scalar off a decoded payload and make it safe to display.
     *
     * @param array $payload
     * @param mixed $key
     * @param mixed $max     byte budget
     *
     * @return string '' when the key is absent, null, or carries a non-scalar.
     *                A JSON null is absent on purpose: isset() answers false for
     *                it, which is the reading we want.
     */
    public static function payloadString(array $payload, $key, $max)
    {
        if (!is_string($key) && !is_int($key)) {
            return '';
        }
        if (!isset($payload[$key]) || !is_scalar($payload[$key])) {
            return '';
        }

        return self::wireString($payload[$key], $max);
    }

    /**
     * The on-chain reference, from wherever this payload carries it.
     *
     * Two shapes reach the note builder and both are read: `tx_hash` at the top
     * level of a webhook `data` object, and a `transactions[]` list on the full
     * payment object returned by the API. A payload carrying neither, or
     * carrying `transactions` as something other than a list of arrays, answers
     * null rather than raising anything.
     *
     * @param array $payload
     *
     * @return string|null
     */
    public static function transactionHash(array $payload)
    {
        $direct = self::payloadString($payload, 'tx_hash', self::TX_HASH_MAX_BYTES);
        if ($direct !== '') {
            return $direct;
        }

        if (isset($payload['transactions']) && is_array($payload['transactions'])) {
            foreach ($payload['transactions'] as $transaction) {
                if (!is_array($transaction)) {
                    continue;
                }
                $hash = self::payloadString($transaction, 'tx_hash', self::TX_HASH_MAX_BYTES);
                if ($hash !== '') {
                    return $hash;
                }
            }
        }

        return null;
    }

    /**
     * Drop every byte that is not part of a well-formed UTF-8 character.
     *
     * Scrub rather than reject: one bad byte in a merchant's store name should
     * cost that byte, not the whole note. Overlongs, surrogate halves and
     * anything past U+10FFFF are dropped too - they are what a strict decoder
     * rejects, and utf8mb4 is a strict decoder, so a column write would fail on
     * them later where nobody is watching.
     *
     * @param string $value
     *
     * @return string
     */
    private static function scrubUtf8($value)
    {
        $len = strlen($value);
        $out = '';
        $i = 0;

        while ($i < $len) {
            $lead = ord($value[$i]);

            if ($lead < 0x80) {
                $out .= $value[$i];
                ++$i;
                continue;
            }

            // 0x80-0xBF is a continuation byte with no lead; 0xC0 and 0xC1 can
            // only ever start an overlong; 0xF5 and above is past U+10FFFF.
            if ($lead < 0xC2 || $lead > 0xF4) {
                ++$i;
                continue;
            }

            if ($lead <= 0xDF) {
                $need = 1;
                $lo = 0x80;
                $hi = 0xBF;
            } elseif ($lead <= 0xEF) {
                $need = 2;
                // 0xE0 0x80-0x9F is an overlong. 0xED 0xA0-0xBF is a surrogate
                // half, which is not a character at all.
                $lo = $lead === 0xE0 ? 0xA0 : 0x80;
                $hi = $lead === 0xED ? 0x9F : 0xBF;
            } else {
                $need = 3;
                $lo = $lead === 0xF0 ? 0x90 : 0x80;
                $hi = $lead === 0xF4 ? 0x8F : 0xBF;
            }

            // Truncated at the end of the string.
            if ($i + $need >= $len) {
                ++$i;
                continue;
            }

            $second = ord($value[$i + 1]);
            if ($second < $lo || $second > $hi) {
                ++$i;
                continue;
            }

            $ok = true;
            for ($k = 2; $k <= $need; ++$k) {
                $byte = ord($value[$i + $k]);
                if ($byte < 0x80 || $byte > 0xBF) {
                    $ok = false;
                    break;
                }
            }
            if (!$ok) {
                ++$i;
                continue;
            }

            $out .= substr($value, $i, $need + 1);
            $i += $need + 1;
        }

        return $out;
    }

    /**
     * Fold control characters to a space.
     *
     * A newline in a note body reflows a back-office panel, and a NUL truncates
     * the value at whatever reads it next. Both become one space, so the words
     * either side stay separated instead of running together.
     *
     * The second pattern is the C1 block, which is two bytes in UTF-8. It is
     * unambiguous here because the input has already been scrubbed: 0xC2 never
     * appears as a continuation byte, so 0xC2 followed by 0x80-0x9F can only be
     * a C1 character.
     *
     * @param string $value
     *
     * @return string
     */
    private static function stripControl($value)
    {
        $out = preg_replace('/[\x00-\x1F\x7F]/', ' ', $value);
        if (!is_string($out)) {
            return '';
        }

        $out = preg_replace('/\xC2[\x80-\x9F]/', ' ', $out);
        if (!is_string($out)) {
            return '';
        }

        return $out;
    }

    /**
     * One space between words, none at either end.
     *
     * @param string $value
     *
     * @return string
     */
    private static function collapseSpaces($value)
    {
        $out = preg_replace('/ {2,}/', ' ', $value);
        if (!is_string($out)) {
            return '';
        }

        return trim($out);
    }

    /**
     * The mbstring-free byte cap, split out so the suite exercises it on every
     * run rather than only on a host that happens to lack the extension.
     *
     * @param string $value    already valid UTF-8, longer than $maxBytes
     * @param int    $maxBytes
     *
     * @return string
     */
    private static function capBytesWithoutMbstring($value, $maxBytes)
    {
        $cut = substr($value, 0, $maxBytes);

        // Only walk back when the cut landed INSIDE a character. A complete
        // multibyte character ends on a continuation byte, so walking back
        // unconditionally throws away a character that fitted perfectly - the
        // regression this branch exists to pin. The test is the first byte we
        // dropped: if it is a continuation byte (10xxxxxx) then a character
        // straddles the boundary.
        if (isset($value[$maxBytes]) && (ord($value[$maxBytes]) & 0xC0) === 0x80) {
            while ($cut !== '' && (ord($cut[strlen($cut) - 1]) & 0xC0) === 0x80) {
                $cut = substr($cut, 0, -1);
            }
            if ($cut !== '' && (ord($cut[strlen($cut) - 1]) & 0xC0) === 0xC0) {
                $cut = substr($cut, 0, -1);
            }
        }

        return trim($cut);
    }
}
