<?php
/**
 * What this module holds about a buyer, and what erasure means for it.
 *
 * Two answers and one statement, all of them pure. Nothing here reads the
 * database, writes to it, or touches PrestaShop: the caller hands over the rows
 * it has already selected and applies whatever plan comes back. That split is
 * deliberate. The erasure decision is the one decision in this module that can
 * destroy the record linking an inbound webhook to an order, so it is written
 * where it can be exercised exhaustively without a server.
 *
 * The export is built from an ALLOWLIST of field names, never by filtering an
 * input row. A denylist has to be extended every time a column is added, and
 * the failure mode of forgetting is that the new column is published to
 * whoever asked for the export. With an allowlist the failure mode of
 * forgetting is a missing field, which someone notices and nobody is harmed by.
 * It is also what makes the credential question structural rather than
 * vigilant: the API key, the webhook secret, the page token and a signature are
 * not on the list, so no shape of input row can put them in an export.
 *
 * Ownership is proved per row and it fails closed. A row whose id_customer is
 * absent, unparseable or belongs to someone else is dropped from both answers.
 * Exporting one buyer's payment to another is the worst outcome available here,
 * and it is reached by trusting the caller's WHERE clause rather than checking.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayGdpr
{
    /** Module name, so an export carries its own provenance. */
    const MODULE = 'noholdpay';

    /**
     * Byte budgets, taken from the column widths rather than invented.
     *
     * Nothing may be reported longer than the column it came from could have
     * held. MySQL runs with sql_mode '' on a default merchant host, so an
     * over-length value was TRUNCATED silently on the way in, and echoing back
     * something longer than that would mean the value was never stored and the
     * export is describing data the shop does not have.
     */
    const MAX_PAYMENT_ID = 191;
    const MAX_ORDER_ID = 96;
    const MAX_ORDER_REFERENCE = 64;
    const MAX_STATUS = 32;
    const MAX_GROUP = 32;
    const MAX_CURRENCY = 3;
    const MAX_DATETIME = 32;
    const MAX_EMAIL = 255;

    /**
     * The one column erasure clears.
     *
     * Named as a constant because the plan and the reasoning both refer to it,
     * and because a caller applying the plan should not have to spell it.
     */
    const CLEARED_COLUMN = 'checkout_url';

    /** The column erasure stamps. */
    const STAMP_COLUMN = 'anonymised_at';

    /**
     * The export payload for one customer, as a JSON string.
     *
     * The official GDPR module collects what each module returns from
     * actionExportGDPRData and decodes it as JSON before rendering it, so a
     * JSON string is the contract and not a convenience. A caller that wants
     * the structure rather than the wire form calls exportPayload().
     *
     * An envelope is always returned, even for a customer with no payments and
     * even for a customer whose id could not be read. The processing statement
     * is part of the answer: "this shop sends your address to a third party"
     * is true whether or not a row survived, and a bare empty string would
     * report it as false.
     *
     * @param array $customer id and email, as the GDPR module supplies them
     * @param array $rows     payment rows, each carrying id_customer
     *
     * @return string JSON, never an empty string
     */
    public static function exportFor(array $customer, array $rows)
    {
        $payload = self::exportPayload($customer, $rows);

        $flags = 0;
        // The string builder below already scrubs invalid UTF-8, so this is the
        // second of two independent reasons the encoder cannot fail on a byte
        // sequence. It is here because the first one silently becoming a no-op
        // would otherwise turn a merchant's export into an empty string with no
        // diagnostic anywhere.
        if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $flags = constant('JSON_INVALID_UTF8_SUBSTITUTE');
        }

        $json = json_encode($payload, $flags);
        if (!is_string($json) || $json === '') {
            // A fixed ASCII literal, so the refusal itself can never be the
            // thing that fails to encode. The subject is told the export could
            // not be built rather than being shown an empty answer that reads
            // as "this module holds nothing about you".
            return '{"module":"noholdpay","export_error":'
                . '"The payment export could not be encoded. Ask the shop for it directly."}';
        }

        return $json;
    }

    /**
     * The export payload as a structure.
     *
     * @param array $customer
     * @param array $rows
     *
     * @return array
     */
    public static function exportPayload(array $customer, array $rows)
    {
        $idCustomer = self::customerId($customer);
        $records = array();

        if ($idCustomer > 0) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    // A row that is not an array cannot prove ownership, so it
                    // is dropped rather than coerced. A malformed row is a
                    // caller bug and the safe reading of a caller bug is that
                    // this record belongs to somebody else.
                    continue;
                }
                if (self::rowCustomerId($row) !== $idCustomer) {
                    continue;
                }
                $records[] = self::exportRecord($row);
            }
        }

        return array(
            'module' => self::MODULE,
            'customer' => array(
                // The customer id and address only. The array the GDPR module
                // hands over can be a full customer record, which carries the
                // password hash and the secure key, and echoing an input array
                // back is how those end up in a file the shop emails to
                // somebody. Two named reads, never a passthrough.
                'id' => $idCustomer > 0 ? $idCustomer : null,
                'email' => self::text($customer, 'email', self::MAX_EMAIL),
            ),
            'processing_notice' => self::consentText(),
            'payment_count' => count($records),
            'payments' => $records,
        );
    }

    /**
     * The erasure plan for one customer.
     *
     * ANONYMISE, NEVER DELETE, and the reason is not tidiness. The payment row
     * is the only thing that answers "which order does this payment belong
     * to". Delete it while a payment is in flight and the next webhook for it
     * is answered "not our payment", so the buyer's crypto sits with the
     * merchant while the order stays unpaid and nothing in either system ever
     * reconciles the two. There is no repair for that from the shop side. The
     * payment id and the order ids therefore stay, which is also exactly what
     * PrestaShop does with the orders themselves: an erased customer keeps
     * their orders, because an order is an accounting record before it is
     * personal data.
     *
     * What is cleared is the hosted checkout address. It is the one column on
     * the row carrying free text, it arrives from the API rather than from the
     * shop, and it is a live link to a page about this buyer's payment. Every
     * other column is retained on purpose and each one is named below.
     *
     * The plan is data, not an action. The caller applies it, which is what
     * lets every branch here be tested without a database and keeps the one
     * decision that can lose money away from connection handling.
     *
     * @param array  $customer
     * @param array  $rows
     * @param string $now      erasure stamp, 'Y-m-d H:i:s'. Null asks for the
     *                         current UTC time.
     *
     * @return array
     */
    public static function anonymiseFor(array $customer, array $rows, ?string $now = null)
    {
        $idCustomer = self::customerId($customer);
        $stamp = self::stamp($now);

        $updates = array();
        $skipped = 0;
        $alreadyDone = 0;

        foreach ($rows as $row) {
            if (!is_array($row) || $idCustomer < 1 || self::rowCustomerId($row) !== $idCustomer) {
                ++$skipped;
                continue;
            }

            $key = self::intField($row, 'id_nhp_payment');
            if ($key < 1) {
                // Without the primary key the caller cannot address the row, so
                // a plan entry for it would be an instruction nobody can carry
                // out. Counted as skipped so the total still adds up.
                ++$skipped;
                continue;
            }

            $wasAnonymised = self::text($row, self::STAMP_COLUMN, self::MAX_DATETIME) !== null;
            $stillHasUrl = self::text($row, self::CLEARED_COLUMN, 500) !== null;

            if ($wasAnonymised && !$stillHasUrl) {
                ++$alreadyDone;
                continue;
            }

            $set = array(self::CLEARED_COLUMN => null);
            if (!$wasAnonymised) {
                // An already-stamped row keeps its original stamp. That date is
                // the record of when the erasure happened, and overwriting it
                // on a second request would move the evidence forward every
                // time somebody asks again.
                $set[self::STAMP_COLUMN] = $stamp;
            }

            $updates[] = array(
                'id_nhp_payment' => $key,
                // Carried so a caller can log what it touched without going
                // back to the database. Both are RETAINED, not cleared.
                'payment_id' => self::text($row, 'payment_id', self::MAX_PAYMENT_ID),
                'id_order' => self::orderIds($row),
                'set' => $set,
            );
        }

        return array(
            'module' => self::MODULE,
            'customer_id' => $idCustomer > 0 ? $idCustomer : null,
            'anonymised_at' => $stamp,
            'updates' => $updates,
            // Structural, not decorative. An empty delete list is the machine
            // readable form of the rule this whole class exists to hold, and a
            // caller that grows a delete path has to add the key itself.
            'deletes' => array(),
            'update_count' => count($updates),
            'already_anonymised' => $alreadyDone,
            'skipped' => $skipped,
        );
    }

    /**
     * What leaves the shop and where it goes.
     *
     * Read off the request this module actually builds, not off a description
     * of it. Every field named here is a field the create-payment body carries,
     * and the sentence about what is not sent is true because the body has no
     * field for it.
     *
     * @return string
     */
    public static function consentText()
    {
        return 'When you choose to pay with cryptocurrency, this shop sends your order total, its currency,'
            . ' a reference for your order, a short description containing the shop name and your cart number,'
            . ' your email address and your public IP address to NoHoldPay, the payment processor that hosts'
            . ' the payment page. Your name, your postal address, your phone number and the contents of your'
            . ' cart are not sent. This shop stores the payment identifier it receives back, together with the'
            . ' amount you were quoted and the status of the payment. If you ask for your data to be erased,'
            . ' those records are anonymised rather than deleted, because they are the accounting record of a'
            . ' payment. Contact the shop for the retention period that applies to them.';
    }

    // -----------------------------------------------------------------------
    // One payment row
    // -----------------------------------------------------------------------

    /**
     * One payment as the subject should see it.
     *
     * Every key is always present, with null where the shop holds nothing.
     * A fixed shape renders as a table without the sink having to union the
     * keys of every row, and it makes "we hold nothing in this field" visible
     * instead of indistinguishable from "this field was dropped".
     *
     * INCLUDED, and why:
     *   payment_id       the identifier the processor holds for this payment,
     *                    which is what the subject needs to ask the processor
     *                    anything about it
     *   order_id         the reference this shop transmitted to the processor
     *   order_reference  the shop's own reference for the order
     *   id_cart          their cart
     *   id_order         the orders this payment settled, one or several
     *   coin_group       which set of coins they chose to pay with, their choice
     *   status           the outcome of their payment
     *   quoted_amount    what they were asked to pay, with its currency. Fiat
     *                    in the shop's own currency, so it is shown as stored.
     *                    No crypto figure appears anywhere in this export, and
     *                    that is why: a crypto amount is carried in the
     *                    smallest unit, where 13300 is 13,300 satoshi and reads
     *                    as 13,300 bitcoin. The shop does not store the display
     *                    companion for it, so the honest answer is to omit it
     *                    and to point the subject at the processor's own record
     *   the timestamps   when the payment was created, updated, due to expire,
     *                    stamped expired, credited, and anonymised
     *
     * OMITTED, and why:
     *   id_nhp_payment      an auto-increment surrogate key. It says nothing
     *                       about the buyer, and its magnitude discloses how
     *                       many payments the shop has taken, which is the
     *                       merchant's business and not the subject's data
     *   id_shop             shop topology. Not a fact about the buyer
     *   quoted_id_currency  the shop's internal row id for the currency, fully
     *                       described by the three-letter code already present
     *   key_mode            says whether the merchant authenticated with a live
     *                       or a test credential. A property of the shop's key
     *   checkout_url        a live link to a hosted page for this payment. The
     *                       buyer was already sent there, so it is not secret
     *                       from them, but it adds nothing the payment id does
     *                       not already carry and reproducing it into an export
     *                       file widens where that link exists. It is also the
     *                       one field on the row whose content comes from the
     *                       API, so leaving it out means nothing API-supplied is
     *                       re-emitted into a file the shop downloads. Erasure
     *                       clears this column for the same reasons
     *   mint_attempts       a retry counter. Shop-side operational detail
     *   last_failure and    an internal failure class and its time. They
     *   last_failure_at     describe this shop's infrastructure, not the buyer
     *   id_customer         already stated once in the envelope
     *
     * Two other tables hold rows keyed to these payments and neither is
     * enumerated here, because neither adds a fact about the person. The credit
     * ledger holds a transaction id, an order id and an amount. The delivery log
     * holds a delivery id, an event name, a payment id, an order id and a
     * verdict. Every identifier in both already appears above, and the rest is
     * bookkeeping about messages between two servers.
     *
     * @param array $row
     *
     * @return array
     */
    private static function exportRecord(array $row)
    {
        return array(
            'payment_id' => self::text($row, 'payment_id', self::MAX_PAYMENT_ID),
            'order_id' => self::text($row, 'order_id', self::MAX_ORDER_ID),
            'order_reference' => self::text($row, 'order_reference', self::MAX_ORDER_REFERENCE),
            'id_cart' => self::nullableInt($row, 'id_cart'),
            'id_order' => self::orderIds($row),
            'coin_group' => self::text($row, 'id_group', self::MAX_GROUP),
            'status' => self::text($row, 'status', self::MAX_STATUS),
            'quoted_amount' => self::amount($row, 'quoted_amount'),
            'quoted_currency' => self::text($row, 'quoted_currency', self::MAX_CURRENCY),
            'expires_at' => self::text($row, 'expires_at', self::MAX_DATETIME),
            'expired_at' => self::text($row, 'expired_at', self::MAX_DATETIME),
            'credited_at' => self::text($row, 'applied_at', self::MAX_DATETIME),
            'anonymised_at' => self::text($row, self::STAMP_COLUMN, self::MAX_DATETIME),
            'created_at' => self::text($row, 'date_add', self::MAX_DATETIME),
            'updated_at' => self::text($row, 'date_upd', self::MAX_DATETIME),
        );
    }

    // -----------------------------------------------------------------------
    // Reading input
    // -----------------------------------------------------------------------

    /**
     * The customer id the request is about.
     *
     * Two spellings are accepted because two callers exist. The GDPR module
     * supplies 'id', and a shop's own code reaching for this class naturally
     * writes 'id_customer'. Neither is guessed at: a value that is not a
     * positive integer answers 0, and 0 means nothing can be proved to belong
     * to anybody.
     *
     * @param array $customer
     *
     * @return int 0 when there is no usable id
     */
    private static function customerId(array $customer)
    {
        $id = self::intField($customer, 'id');
        if ($id > 0) {
            return $id;
        }

        return self::intField($customer, 'id_customer');
    }

    /**
     * Which customer this row belongs to.
     *
     * @param array $row
     *
     * @return int 0 when the row does not say
     */
    private static function rowCustomerId(array $row)
    {
        return self::intField($row, 'id_customer');
    }

    /**
     * A positive integer field, or 0.
     *
     * The string form is accepted because a database driver returns every
     * column as a string, so refusing "12" would drop every real row. It is
     * accepted only when the whole value is digits: "12abc" casts to 12 in PHP
     * and that cast is how a row belonging to nobody becomes a row belonging to
     * customer 12.
     *
     * A float is refused outright. 12.0 and 12 are the same number and a driver
     * never returns one, so a float here means the caller built the array by
     * hand and got something else wrong too.
     *
     * @param array $source
     * @param mixed $key
     *
     * @return int
     */
    private static function intField(array $source, $key)
    {
        if (!is_string($key) && !is_int($key)) {
            return 0;
        }
        if (!isset($source[$key])) {
            return 0;
        }

        $value = $source[$key];
        if (is_int($value)) {
            return $value > 0 ? $value : 0;
        }
        if (!is_string($value)) {
            return 0;
        }
        // Anchored \A..\z and never ^..$: PCRE's $ also matches immediately
        // before a final newline, so "12\n" would satisfy the caret-dollar form
        // and be read as customer 12.
        if (preg_match('/\A[0-9]{1,10}\z/', $value) !== 1) {
            return 0;
        }

        $id = (int) $value;

        return $id > 0 ? $id : 0;
    }

    /**
     * An integer field for the export, where absent has to stay visible.
     *
     * @param array $source
     * @param mixed $key
     *
     * @return int|null
     */
    private static function nullableInt(array $source, $key)
    {
        $value = self::intField($source, $key);

        return $value > 0 ? $value : null;
    }

    /**
     * A string field, scrubbed and capped, or null when there is nothing.
     *
     * The scrubbing is the API client's, reused rather than restated. It drops
     * control bytes, repairs invalid UTF-8 and caps on a byte budget without
     * splitting a multibyte character. That is what makes the JSON encoder
     * unable to fail on a value read out of a column that was truncated
     * mid-character by a server running with sql_mode ''.
     *
     * @param array $source
     * @param mixed $key
     * @param int   $max
     *
     * @return string|null
     */
    private static function text(array $source, $key, $max)
    {
        $value = NoHoldPayEvents::payloadString($source, $key, $max);

        return $value === '' ? null : $value;
    }

    /**
     * A fiat figure, normalised, or null.
     *
     * Normalised rather than passed through so "49.990000" out of a
     * DECIMAL(20,6) column reads as "49.99" in the export. Anything that is not
     * a well formed non-negative decimal answers null rather than being shown
     * raw, because a figure the shop cannot parse is a figure it cannot stand
     * behind.
     *
     * @param array $source
     * @param mixed $key
     *
     * @return string|null
     */
    private static function amount(array $source, $key)
    {
        if (!is_string($key) && !is_int($key)) {
            return null;
        }
        if (!isset($source[$key]) || !is_scalar($source[$key])) {
            return null;
        }

        return NoHoldPayMoney::normalise($source[$key]);
    }

    /**
     * The orders this payment settled.
     *
     * Two shapes are read because two callers exist. A join that fans out gives
     * one id per row under 'id_order', and a caller that has already grouped
     * them hands over a list under 'orders'. A cart can legitimately become
     * several orders here, so the answer is always a list.
     *
     * Sorted and de-duplicated, so the same payment always reports the same
     * list whatever order the join returned.
     *
     * @param array $row
     *
     * @return int[]
     */
    private static function orderIds(array $row)
    {
        $found = array();

        if (isset($row['orders']) && is_array($row['orders'])) {
            foreach ($row['orders'] as $candidate) {
                $id = self::intField(array('v' => $candidate), 'v');
                if ($id > 0) {
                    $found[$id] = true;
                }
            }
        }

        $single = self::intField($row, 'id_order');
        if ($single > 0) {
            $found[$single] = true;
        }

        // The set was built with the ids as keys, so the values are already
        // unique integers. sort() both orders them and reindexes from zero,
        // which is what keeps this serialising as a JSON array rather than as
        // an object with numeric string keys.
        $out = array_keys($found);
        sort($out, SORT_NUMERIC);

        return $out;
    }

    /**
     * The erasure stamp.
     *
     * PHP's LOCAL clock, which is the one every other DATETIME this module
     * writes is stamped with: the store's own clock is date() and not gmdate(),
     * the checkout writes its columns the same way, and the retention cutoff
     * compares against those columns. A UTC stamp here would put one column of
     * the payment row on a different clock from the created_at and updated_at
     * sitting beside it in the same export, hours apart on any shop not running
     * UTC and with nothing on the surface to say why.
     *
     * A supplied stamp is accepted only in the exact stored shape. Anything
     * else falls back to the current time rather than being written into a
     * DATETIME column, where a malformed value becomes '0000-00-00 00:00:00'
     * on a server running with sql_mode '' and the row then reads as anonymised
     * at the dawn of the calendar.
     *
     * @param string $now
     *
     * @return string
     */
    private static function stamp(?string $now = null)
    {
        if ($now !== null && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $now) === 1) {
            return $now;
        }

        return date('Y-m-d H:i:s');
    }
}
