<?php
/**
 * Decimal money comparison for the NoHoldPay PrestaShop module.
 *
 * Every figure on the money path is a decimal STRING. Nothing here converts to
 * float, because the platform quotes fiat at 8 decimal places and a float cannot
 * hold "49.99000000" and "49.99" as the same value reliably at every magnitude.
 *
 * bcmath is not guaranteed on a merchant's host, so the pure-string fallback is
 * live money-path code and is exercised on every CI run, not a decorative
 * safety net.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayMoney
{
    /** Working scale. The platform serialises fiat as numeric(20,8). */
    const SCALE = 8;

    /** Longest integer part we accept. Guards against pathological input. */
    const MAX_INT_DIGITS = 30;

    /**
     * Is this a well-formed non-negative decimal amount?
     *
     * Gate every operand on this BEFORE touching bccomp. On PHP 8 bccomp raises
     * ValueError for a malformed operand, and an uncaught throw inside the
     * webhook handler becomes a 500 that the delivery ladder then retries for
     * 35 hours against a request that can never succeed.
     *
     * Negative values are rejected on purpose. Nothing in this module's money
     * path is legitimately negative, so a minus sign means the caller handed us
     * something it should not have.
     *
     * Anchored \A..\z, never ^..$. PCRE's $ also matches immediately BEFORE a
     * final newline, so "49.99\n" satisfies ^[0-9]+(\.[0-9]+)?$ and walks
     * straight through this gate - the one gate the whole class depends on.
     * What it walks into differs by host, and both outcomes are bad:
     * with bcmath, bccomp() raises ValueError on the operand and the throw
     * escapes the webhook handler as a 500 the delivery ladder then retries for
     * 35 hours; without it, the fallback silently compares the newline as a
     * digit position and reports a correct payment as an underpayment, or
     * returns it from normalise() as a "canonical" amount that is then credited
     * verbatim into an append-only ledger column.
     *
     * @param mixed $value
     *
     * @return bool
     */
    public static function isAmount($value)
    {
        if (is_int($value)) {
            return $value >= 0;
        }
        if (!is_string($value) || $value === '') {
            return false;
        }

        return (bool) preg_match(
            '/\A[0-9]{1,' . self::MAX_INT_DIGITS . '}(?:\.[0-9]{1,18})?\z/',
            $value
        );
    }

    /**
     * Canonical decimal string: no trailing zeros, no trailing dot, no exponent.
     *
     * Never uses (string) $float, whose output is governed by the `precision`
     * ini setting and switches to exponent notation on large values.
     *
     * @param mixed $value
     *
     * @return string|null null when the input is not a usable amount
     */
    public static function normalise($value)
    {
        if (is_float($value) || is_int($value)) {
            if (!is_finite((float) $value) || (float) $value < 0) {
                return null;
            }
            $value = sprintf('%.' . self::SCALE . 'F', $value);
        }

        if (!self::isAmount($value)) {
            return null;
        }

        if (strpos($value, '.') === false) {
            return ltrim($value, '0') === '' ? '0' : ltrim($value, '0');
        }

        $value = rtrim($value, '0');
        $value = rtrim($value, '.');

        list($int, $frac) = array_pad(explode('.', $value, 2), 2, '');
        $int = ltrim($int, '0');
        if ($int === '') {
            $int = '0';
        }

        return $frac === '' ? $int : $int . '.' . $frac;
    }

    /**
     * A decimal amount formatted for a human to read, not for a machine to
     * compare.
     *
     * normalise() strips trailing zeros, because two amounts that differ only
     * in trailing zeros are the same amount. That is the right answer for a
     * comparison and the wrong one for a merchant: it renders an 18.90 EUR
     * order as "18.9 EUR" and a 1200.00 EUR order as "1200 EUR", so the figure
     * disagrees with every other total on the same page and reads like a
     * different order.
     *
     * Pads only, never truncates. An amount carrying MORE decimal places than
     * the currency uses keeps all of them, because hiding a digit is how a real
     * discrepancy goes unnoticed, and the platform quotes fiat at eight decimal
     * places.
     *
     * @param mixed $value
     * @param int   $minDecimals decimal places the quoting currency uses
     *
     * @return string|null null when the input is not a usable amount
     */
    public static function display($value, $minDecimals = 2)
    {
        $amount = self::normalise($value);
        if ($amount === null) {
            return null;
        }

        $minDecimals = (int) $minDecimals;
        if ($minDecimals < 0) {
            $minDecimals = 0;
        }
        if ($minDecimals > self::SCALE) {
            $minDecimals = self::SCALE;
        }
        if ($minDecimals === 0) {
            return $amount;
        }

        $dot = strpos($amount, '.');
        if ($dot === false) {
            return $amount . '.' . str_repeat('0', $minDecimals);
        }

        $have = strlen($amount) - $dot - 1;

        return $have >= $minDecimals
            ? $amount
            : $amount . str_repeat('0', $minDecimals - $have);
    }

    /**
     * Compare two decimal amounts.
     *
     * @param mixed $a
     * @param mixed $b
     *
     * @return int|null -1, 0, 1, or null when either operand is malformed.
     *                  null means MISMATCH at every call site. It must never be
     *                  treated as equal, and it must never be coerced with ==,
     *                  because null == 0 is true in PHP.
     */
    public static function cmp($a, $b)
    {
        if (!self::isAmount($a) || !self::isAmount($b)) {
            return null;
        }

        if (function_exists('bccomp')) {
            $result = bccomp((string) $a, (string) $b, self::SCALE);

            return $result < 0 ? -1 : ($result > 0 ? 1 : 0);
        }

        return self::cmpIntString(self::scaleToInt($a), self::scaleToInt($b));
    }

    /**
     * Sum, for reconciling a multi-order cart against one quote.
     *
     * Both operands are truncated to the working scale BEFORE they are added,
     * which is what the fallback below does structurally and what bcadd does
     * not: bcadd truncates the SUM, so two operands carrying more decimal
     * places than the scale can each contribute half a unit and produce a whole
     * one that neither of them held. Left alone, "100.000000005" twice summed
     * to 200.00000001 with bcmath and to 200 without it - the same reconciliation
     * answering differently on two merchants' hosts. Nothing on the real path
     * carries more than six decimal places, so this is about the two
     * implementations being one implementation, not about a live input.
     *
     * @param string $a
     * @param string $b
     *
     * @return string|null
     */
    public static function add($a, $b)
    {
        if (!self::isAmount($a) || !self::isAmount($b)) {
            return null;
        }

        if (function_exists('bcadd')) {
            return self::normalise(bcadd(
                bcadd((string) $a, '0', self::SCALE),
                bcadd((string) $b, '0', self::SCALE),
                self::SCALE
            ));
        }

        return self::intToDecimal(self::addIntString(self::scaleToInt($a), self::scaleToInt($b)));
    }

    /**
     * Does a summed order set reconcile against the quote, allowing one minor
     * unit of drift per order?
     *
     * PrestaShop rounds each order in a multi-carrier cart independently, so
     * sum(round(part)) can legitimately differ from round(sum). Exact equality
     * would send every multi-carrier order to a human.
     *
     * @param string $sum        summed total_paid across the order set
     * @param string $quoted     the frozen quote
     * @param int    $orderCount how many orders were summed
     * @param int    $precision  the shop's computing precision
     *
     * @return bool false on any malformed operand, so a parse failure refuses
     */
    public static function withinTolerance($sum, $quoted, $orderCount, $precision)
    {
        if (!self::isAmount($sum) || !self::isAmount($quoted)) {
            return false;
        }
        $orderCount = (int) $orderCount;
        $precision = (int) $precision;
        if ($orderCount < 1 || $precision < 0 || $precision > self::SCALE) {
            return false;
        }

        $diff = self::absDiffIntString(self::scaleToInt($sum), self::scaleToInt($quoted));
        $unit = '1' . str_repeat('0', self::SCALE - $precision);
        $allowed = self::mulSmallIntString($unit, $orderCount);

        return self::cmpIntString($diff, $allowed) <= 0;
    }

    /**
     * Decimal string to a fixed-scale non-negative integer string.
     *
     * @param string $value must already have passed isAmount()
     *
     * @return string
     */
    private static function scaleToInt($value)
    {
        $value = (string) $value;
        if (strpos($value, '.') === false) {
            $int = $value;
            $frac = '';
        } else {
            list($int, $frac) = explode('.', $value, 2);
        }

        $frac = substr($frac . str_repeat('0', self::SCALE), 0, self::SCALE);
        $out = ltrim($int . $frac, '0');

        return $out === '' ? '0' : $out;
    }

    /**
     * Fixed-scale integer string back to a canonical decimal string.
     *
     * @param string $value
     *
     * @return string
     */
    private static function intToDecimal($value)
    {
        $value = str_pad($value, self::SCALE + 1, '0', STR_PAD_LEFT);
        $int = substr($value, 0, strlen($value) - self::SCALE);
        $frac = substr($value, strlen($value) - self::SCALE);

        return self::normalise($int . '.' . $frac);
    }

    /**
     * @param string $a
     * @param string $b
     *
     * @return int
     */
    private static function cmpIntString($a, $b)
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        $a = $a === '' ? '0' : $a;
        $b = $b === '' ? '0' : $b;

        if (strlen($a) !== strlen($b)) {
            return strlen($a) < strlen($b) ? -1 : 1;
        }

        $result = strcmp($a, $b);

        return $result < 0 ? -1 : ($result > 0 ? 1 : 0);
    }

    /**
     * @param string $a
     * @param string $b
     *
     * @return string
     */
    private static function addIntString($a, $b)
    {
        $a = strrev($a);
        $b = strrev($b);
        $len = max(strlen($a), strlen($b));
        $carry = 0;
        $out = '';

        for ($i = 0; $i < $len; ++$i) {
            $digit = (int) (isset($a[$i]) ? $a[$i] : 0) + (int) (isset($b[$i]) ? $b[$i] : 0) + $carry;
            $carry = (int) ($digit / 10);
            $out .= (string) ($digit % 10);
        }
        if ($carry > 0) {
            $out .= (string) $carry;
        }

        $out = ltrim(strrev($out), '0');

        return $out === '' ? '0' : $out;
    }

    /**
     * @param string $a
     * @param string $b
     *
     * @return string absolute difference
     */
    private static function absDiffIntString($a, $b)
    {
        if (self::cmpIntString($a, $b) < 0) {
            $swap = $a;
            $a = $b;
            $b = $swap;
        }

        $a = strrev($a);
        $b = strrev($b);
        $borrow = 0;
        $out = '';

        for ($i = 0, $len = strlen($a); $i < $len; ++$i) {
            $digit = (int) $a[$i] - $borrow - (int) (isset($b[$i]) ? $b[$i] : 0);
            if ($digit < 0) {
                $digit += 10;
                $borrow = 1;
            } else {
                $borrow = 0;
            }
            $out .= (string) $digit;
        }

        $out = ltrim(strrev($out), '0');

        return $out === '' ? '0' : $out;
    }

    /**
     * Multiply an integer string by a small non-negative int.
     *
     * @param string $a
     * @param int    $n
     *
     * @return string
     */
    private static function mulSmallIntString($a, $n)
    {
        $n = (int) $n;
        if ($n === 0) {
            return '0';
        }

        $total = '0';
        for ($i = 0; $i < $n; ++$i) {
            $total = self::addIntString($total, $a);
        }

        return $total;
    }
}
