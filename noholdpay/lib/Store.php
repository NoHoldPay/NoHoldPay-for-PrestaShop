<?php
/**
 * Every database statement the NoHoldPay PrestaShop module issues.
 *
 * THE CONTRACT, and it is the whole reason this class exists: a method that
 * cannot answer THROWS. It never returns null, false or an empty array to mean
 * "the database failed", because the caller cannot then tell "this payment is
 * not ours" apart from "the server is down", and those two demand opposite
 * answers - 200 and discard the delivery forever, versus 503 and let the
 * platform redeliver. The WHMCS sibling shipped the null-for-error version and
 * silently discarded confirmed payments with it.
 *
 * PrestaShop's own driver makes that mistake unavoidable unless it is corrected
 * here. Db::query() routes a failed statement into Db::displayError(), which
 * throws only when _PS_MODE_DEV_ is on. On a production shop it returns
 * quietly, so getRow() hands back false and execute() hands back a value that
 * looks ordinary. Every call below therefore checks the driver's error number
 * after the fact rather than trusting the return value.
 *
 * Three kinds of refusal, because the caller answers differently to each:
 * a failure is retryable (503), an input refusal never is (the same bytes fail
 * identically on every redelivery), and a duplicate is a fund-safety guard
 * firing exactly as designed.
 *
 * Values reach SQL only through bind() and only as escaped, quoted literals or
 * as integer casts. Db::insert() and Db::update() are deliberately unused: they
 * escape the column keys and interpolate the values raw, so the escaping would
 * be ours anyway while the statement text stopped being visible here.
 *
 * The exception, the handle interface, the production handle and the store live
 * in one file on purpose. The test bootstrap loads lib/*.php in filename order,
 * so a handle that implements an interface declared in a later file would fatal
 * on load, and splitting them would make the load order load-bearing.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayStoreException extends \Exception
{
    /** The database could not answer. Retryable, so the webhook answers 503. */
    const KIND_FAILURE = 'failure';

    /** A value we refused to store. NEVER retryable - the same bytes fail the same way. */
    const KIND_INPUT = 'input';

    /** A unique key refused a second row. The guard firing, not a fault. */
    const KIND_DUPLICATE = 'duplicate';

    /** @var string one of the three kinds above */
    private $kind;

    /**
     * The driver's message is deliberately NOT chained in.
     *
     * MySQL's duplicate-key text quotes the offending key back, PrestaShop's
     * error text carries the whole statement when dev mode is on, and this
     * message travels to the module log, which a merchant can have emailed to
     * themselves. The kind plus the operation name is what a reader needs.
     *
     * @param string $message
     * @param string $kind
     */
    public function __construct($message, $kind = self::KIND_FAILURE)
    {
        parent::__construct((string) $message);
        $this->kind = (string) $kind;
    }

    /**
     * @return string
     */
    public function kind()
    {
        return $this->kind;
    }

    /**
     * @return bool
     */
    public function isDuplicate()
    {
        return $this->kind === self::KIND_DUPLICATE;
    }

    /**
     * Should the caller answer 503 and let the platform redeliver?
     *
     * A duplicate and an input refusal are both permanent. Retrying either one
     * burns the whole 35-hour ladder against a request that cannot change.
     *
     * @return bool
     */
    public function isRetryable()
    {
        return $this->kind === self::KIND_FAILURE;
    }
}

/**
 * The whole database surface this module depends on.
 *
 * Small on purpose. Every method the store could reach for is a method a test
 * has to be able to stand in for, and a surface that grows is one where a read
 * eventually goes out without $use_cache = false.
 */
interface NoHoldPayDbHandle
{
    /**
     * Escape a value for interpolation between single quotes. ESCAPE ONLY.
     *
     * @param string $value
     *
     * @return string
     */
    public function escape($value);

    /**
     * Read one row.
     *
     * THE STATEMENT MUST NOT CARRY ITS OWN `LIMIT`. PrestaShop's Db::getRow()
     * appends ' LIMIT 1' unconditionally - `rtrim($sql, ...) . ' LIMIT 1'`,
     * identical on 8.0.5, 8.2.7 and 9.1.4 - so a statement that already ends in
     * LIMIT 1 arrives at the server as `... LIMIT 1 LIMIT 1` and is a syntax
     * error. Every read below is single-row by construction anyway, because it
     * matches on a unique key.
     *
     * The failure is invisible to a suite with an in-memory handle, and it is
     * not a cosmetic one: these reads are the webhook's ownership oracle and
     * the duplicate-credit guard, and a syntax error makes both of them throw
     * on every delivery. The store's contract turns that into a 503, so the
     * platform retries rather than the module crediting wrongly - but nothing
     * would ever settle.
     *
     * @param string $sql
     *
     * @return array|false false when nothing matched
     */
    public function selectRow($sql);

    /**
     * @param string $sql
     *
     * @return array|false
     */
    public function selectAll($sql);

    /**
     * @param string $sql
     *
     * @return bool
     */
    public function write($sql);

    /**
     * @return int
     */
    public function insertId();

    /**
     * @return int
     */
    public function affectedRows();

    /**
     * The driver's error number for the statement just issued, 0 when none.
     *
     * @return int
     */
    public function errorNumber();
}

/**
 * The production handle: PrestaShop's own driver, master connection only.
 *
 * Db::getInstance(true) is not a preference. With false the driver may hand
 * back a slave connection, which is a different MySQL session - one where the
 * settle lock we took does not exist and RELEASE_LOCK is a no-op.
 */
class NoHoldPayStoreDb implements NoHoldPayDbHandle
{
    /**
     * pSQL's second argument is html_ok, and it must be true.
     *
     * With the default false, Db::escape() runs strip_tags(nl2br($string)) and
     * REWRITES the value. A coin group named "Fast <30 min" comes back severed
     * at the "<". That is not a theoretical read of the source: it was measured
     * on a live 9.1.4 shop, where a 253-byte payload stored 25 bytes and every
     * group in it was lost. html_ok = true escapes and does nothing else.
     *
     * @param string $value
     *
     * @return string
     */
    public function escape($value)
    {
        return pSQL((string) $value, true);
    }

    /**
     * getRow() appends its own ' LIMIT 1', so no statement here carries one.
     * See the interface for what a second one does.
     *
     * @param string $sql
     *
     * @return array|false
     */
    public function selectRow($sql)
    {
        return Db::getInstance(true)->getRow($sql, false);
    }

    /**
     * @param string $sql
     *
     * @return array|false
     */
    public function selectAll($sql)
    {
        return Db::getInstance(true)->executeS($sql, true, false);
    }

    /**
     * The second argument here is a cache-invalidation flag, not a read cache.
     * True so that any other caller's cached read of these tables is dropped.
     *
     * @param string $sql
     *
     * @return bool
     */
    public function write($sql)
    {
        return (bool) Db::getInstance(true)->execute($sql, true);
    }

    /**
     * @return int
     */
    public function insertId()
    {
        return (int) Db::getInstance(true)->Insert_ID();
    }

    /**
     * @return int
     */
    public function affectedRows()
    {
        return (int) Db::getInstance(true)->Affected_Rows();
    }

    /**
     * @return int
     */
    public function errorNumber()
    {
        return (int) Db::getInstance(true)->getNumberError();
    }
}

class NoHoldPayStore
{
    /** MySQL's duplicate-entry error. The only driver number this class reads. */
    const ERR_DUPLICATE_ENTRY = 1062;

    /**
     * Column widths, in bytes.
     *
     * Checked before every write because sql_mode is '' on a default merchant
     * host - verified live, not inferred - so MySQL TRUNCATES an over-length
     * value and reports nothing. On a key column that is a fund-safety fault
     * rather than a data-quality one: two payment ids sharing a long prefix
     * would collapse to one row, and a real event would then be dismissed as a
     * duplicate with no error anywhere.
     *
     * VARCHAR(n) counts CHARACTERS and strlen() counts BYTES, so these checks
     * are conservative in the safe direction: a value that fits in bytes always
     * fits in characters. Counting characters would need mbstring, which is not
     * guaranteed on a merchant's host.
     */
    const LEN_ORDER_ID = 96;
    const LEN_PAYMENT_ID = 191;
    const LEN_ORDER_REFERENCE = 64;
    const LEN_CURRENCY = 3;
    const LEN_KEY_MODE = 8;
    const LEN_GROUP_ID = 32;
    const LEN_CHECKOUT_URL = 500;
    const LEN_STATUS = 32;
    const LEN_FAILURE = 64;
    const LEN_DELIVERY_ID = 191;
    const LEN_EVENT = 64;
    const LEN_VERDICT = 16;
    const LEN_GROUP_NAME = 64;
    const LEN_GROUP_DESCRIPTION = 255;
    const LEN_GROUP_LOGO_URL = 500;
    const LEN_GROUP_DEFAULT_TOKEN = 65;
    const LEN_GROUP_TOKENS_CSV = 2048;

    /**
     * The credit ledger's transaction id, 185 and not 191.
     *
     * The reason is headroom, NOT an index limit. The value is 'nhp_' plus a
     * 36-character UUID, so 40 characters is the real requirement and 185 is
     * already more than four times that.
     *
     * Do not "correct" this to a byte-budget rule. The 767-byte index prefix
     * the older InnoDB COMPACT and REDUNDANT row formats enforce is PER
     * INDEXED COLUMN, not a budget shared across a composite key. Measured on
     * MariaDB 11.4.12 with an explicit ROW_FORMAT=COMPACT: a composite
     * (VARCHAR(191), VARCHAR(191)) primary key - 764 + 764 bytes - is created
     * without complaint, while a single VARCHAR(192) at 768 bytes in one
     * column is refused with "Index column size too large. The maximum column
     * size is 767 bytes". The total key width is bounded by a separate and far
     * larger limit that nothing here approaches. An earlier revision of this
     * comment claimed the pair at 191 totalled 768 and failed; that is false,
     * and carrying it forward would wrongly forbid putting a 191-character
     * column into any composite index.
     */
    const LEN_TRANSACTION_ID = 185;

    /** DECIMAL(20,6): fourteen digits before the point, six after. */
    const AMOUNT_INT_DIGITS = 14;
    const AMOUNT_SCALE = 6;

    /**
     * The most rows a maintenance pass may ever be handed to choose from.
     *
     * A ceiling on the read, not on the work. The pass has its own far smaller
     * batch and its own wall clock, and this only stops a shop with a large
     * backlog from pulling the whole backlog into memory inside somebody else's
     * page load.
     */
    const MAX_CANDIDATE_POOL = 200;

    /** @var NoHoldPayDbHandle */
    private $db;

    /**
     * @param NoHoldPayDbHandle $db
     */
    public function __construct(NoHoldPayDbHandle $db)
    {
        $this->db = $db;
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    /**
     * @param int $idNhpPayment
     *
     * @return array|null null means no such row, never "the lookup failed"
     */
    public function findById($idNhpPayment)
    {
        return $this->row(
            'findById',
            $this->bind('SELECT * FROM :t_payment WHERE id_nhp_payment = :id', array(
                'id' => $this->id($idNhpPayment, 'id_nhp_payment'),
            ))
        );
    }

    /**
     * The ownership oracle for an incoming webhook.
     *
     * Deliberately NOT scoped to a shop. payment_id carries a shop-independent
     * unique key, and the webhook is sessionless - it learns which shop it is
     * in FROM this row, so requiring the shop first would be circular.
     *
     * @param string $paymentId
     *
     * @return array|null
     */
    public function findByPaymentId($paymentId)
    {
        $paymentId = is_string($paymentId) ? $paymentId : '';

        // An empty id would otherwise match every row whose payment_id is the
        // empty string, and every intent row that never reached the API has
        // exactly that. Refuse before the query rather than adopt a stranger.
        if ($paymentId === '' || strlen($paymentId) > self::LEN_PAYMENT_ID) {
            return null;
        }

        return $this->row(
            'findByPaymentId',
            $this->bind('SELECT * FROM :t_payment WHERE payment_id = :payment_id', array(
                'payment_id' => $this->text($paymentId, 'payment_id', self::LEN_PAYMENT_ID),
            ))
        );
    }

    /**
     * Every row this cart has ever produced, newest first.
     *
     * All of them, not just the newest: a cart can carry several rows once a
     * conflicting order_id has been suffixed, and an older row may still be the
     * one a buyer has open in another tab. Which of them is reusable is a
     * policy question, and the policy does not live here.
     *
     * @param int $idShop
     * @param int $idCart
     *
     * @return array
     */
    public function findByCart($idShop, $idCart)
    {
        return $this->rows(
            'findByCart',
            $this->bind(
                'SELECT * FROM :t_payment WHERE id_shop = :id_shop AND id_cart = :id_cart'
                    . ' ORDER BY id_nhp_payment DESC',
                array(
                    'id_shop' => $this->id($idShop, 'id_shop'),
                    'id_cart' => $this->id($idCart, 'id_cart'),
                )
            )
        );
    }

    /**
     * The pool one maintenance pass may examine, for one shop.
     *
     * A SUPERSET filter and nothing else. The rule that decides which of these
     * rows may actually be acted on is a pure one and lives with the pass, which
     * re-applies every condition to whatever comes back - so this query is
     * allowed to be loose, and must never be the only thing standing between a
     * pass and a row it has no business touching. Widening it cannot widen what
     * the pass acts on. Narrowing it CAN hide a row from the pass forever, which
     * is why the age bound below is deliberately the weakest of the several
     * timestamps a row carries.
     *
     * The age bound reads date_add alone, while the pass ages a row on the
     * LATEST stamp it carries. That is sound in one direction only, and it is
     * this one: every other stamp is written after the row was created, so a row
     * whose latest stamp is old enough necessarily has a date_add at least as
     * old. Filtering on any of the later stamps instead would drop rows the pass
     * wants.
     *
     * THE ORDER IS A DIFFERENT MATTER, AND IT IS LOAD-BEARING. The pass takes
     * the first rows of this pool and then discards, by that same latest stamp,
     * every one it may not act on. Ordering by date_add therefore hands the
     * front of a bounded pool to the rows that were created earliest, which are
     * exactly the long-closed ones - a payment closed out months ago keeps its
     * old date_add forever and is refused on every pass for as long as it lives.
     * Measured on a live shop: thirty-eight closed-out rows took thirty-eight of
     * the forty pool slots, and six payments that genuinely needed rescuing were
     * invisible to a pass with room for five. Once the closed-out rows outnumber
     * the pool the reconciler goes blind permanently, which is precisely the
     * confirmed-while-unreachable payment it was written to save. So the order
     * is the pass's own anchor, oldest first, and the column list comes from the
     * pass rather than being restated here.
     *
     * This narrows nothing. The WHERE clause is untouched, so the pool is the
     * same set of rows; only which forty of them are handed over changes, and a
     * row whose anchor is old sorts ahead of one whose anchor is recent - the
     * same comparison the pass makes.
     *
     * applied_at IS NULL is the guard that keeps a credited payment out of the
     * pool, and it is the same column the settle path stamps. A row with no
     * payment_id was never minted with the platform and there is nothing to ask
     * about it, so it is excluded here rather than fetched and discarded.
     *
     * @param int    $idShop
     * @param string $notAfter        DATETIME; rows created at or before it
     * @param array  $excludeStatuses statuses the caller considers closed
     * @param int    $limit           hard bound on rows returned
     *
     * @return array
     */
    public function reconcileCandidates($idShop, $notAfter, array $excludeStatuses, $limit)
    {
        $limit = (int) $limit;
        if ($limit < 1) {
            return array();
        }
        if ($limit > self::MAX_CANDIDATE_POOL) {
            $limit = self::MAX_CANDIDATE_POOL;
        }

        $params = array(
            'id_shop' => $this->id($idShop, 'id_shop'),
            'not_after' => $this->datetime($notAfter, 'not_after'),
            'limit' => (string) $limit,
        );

        $where = 'WHERE id_shop = :id_shop AND applied_at IS NULL'
            . " AND payment_id IS NOT NULL AND payment_id <> ''"
            . ' AND date_add <= :not_after';

        $excluded = $this->statusList($excludeStatuses);
        if ($excluded !== '') {
            // status IS NULL has to be spelled out. A NOT IN test against a NULL
            // column answers NULL rather than true, so a row that never got a
            // status back from the platform would be filtered out by the very
            // clause meant to exclude the CLOSED ones - and a row with no status
            // is exactly the one a pass most needs to look at.
            $where .= ' AND (status IS NULL OR status NOT IN (:excluded))';
            $params['excluded'] = $excluded;
        }

        return $this->rows(
            'reconcileCandidates',
            $this->bind(
                'SELECT * FROM :t_payment ' . $where
                    . ' ORDER BY ' . self::anchorExpression()
                    . ' ASC, id_nhp_payment ASC LIMIT :limit',
                $params
            )
        );
    }

    /**
     * The pass's age anchor, as one SQL scalar.
     *
     * Built from the pass's own column list so there is one definition of what
     * a row's age is. Every nullable column is folded onto date_add rather than
     * left null, because GREATEST answers null the moment any argument is null -
     * which would sort every row that has never failed and never expired into
     * one indistinguishable heap, and on MySQL that heap sorts FIRST.
     *
     * date_add is NOT NULL by schema and is the fold target for that reason.
     *
     * No user input reaches this. The column names come from a hardcoded list in
     * the pass, and anything not already a column of this table would fail the
     * query outright rather than change its meaning.
     *
     * @return string
     */
    private static function anchorExpression()
    {
        $columns = NoHoldPayReconcile::anchorColumns();

        $parts = array();
        foreach ($columns as $column) {
            $column = preg_replace('/[^a-z0-9_]/', '', (string) $column);
            if ($column === '' || $column === 'date_add') {
                continue;
            }
            $parts[] = 'COALESCE(`' . $column . '`, `date_add`)';
        }

        if ($parts === array()) {
            return '`date_add`';
        }

        return 'GREATEST(`date_add`, ' . implode(', ', $parts) . ')';
    }

    /**
     * Render a status set as the inside of an IN list.
     *
     * Every member goes through the same escaper every other value does, and
     * anything that is not a storable status is dropped rather than refused: the
     * caller of this is a maintenance pass riding on somebody else's page load,
     * and one unusable entry in a list is not worth failing that page over. A
     * dropped entry only ever costs an extra row in the pool, which the pass then
     * discards itself.
     *
     * @param array $statuses
     *
     * @return string '' when nothing usable was supplied
     */
    private function statusList(array $statuses)
    {
        $out = array();

        foreach ($statuses as $status) {
            if (!is_string($status) || $status === '' || strlen($status) > self::LEN_STATUS) {
                continue;
            }
            if (strpos($status, "\0") !== false) {
                continue;
            }
            $out[] = "'" . $this->db->escape($status) . "'";
        }

        return implode(',', $out);
    }

    /**
     * Every PrestaShop order this payment created.
     *
     * One cart can legitimately become several orders sharing one reference, so
     * this is the set the settle path reconciles and credits, and it is read
     * from our own table - never from Order::getIdByCartId(), which passes
     * $use_cache = true on PrestaShop 8 and can hand back a stale answer.
     *
     * @param int $idNhpPayment
     *
     * @return int[]
     */
    public function ordersForPayment($idNhpPayment)
    {
        $rows = $this->rows(
            'ordersForPayment',
            $this->bind(
                'SELECT id_order FROM :t_payment_order WHERE id_nhp_payment = :id ORDER BY id_order ASC',
                array('id' => $this->id($idNhpPayment, 'id_nhp_payment'))
            )
        );

        $out = array();
        foreach ($rows as $row) {
            if (isset($row['id_order'])) {
                $out[] = (int) $row['id_order'];
            }
        }

        return $out;
    }

    /**
     * The payment behind one PrestaShop order.
     *
     * The inverse of ordersForPayment(), for the surfaces that start from an
     * order the merchant or the buyer is looking at rather than from a webhook.
     *
     * Newest first, and only one is answered. A cart that conflicted on its
     * reference can carry several payment rows, and an order is linked to
     * whichever of them created it - but a repaired link can leave an order
     * named by more than one, and the newest is the one whose checkout a buyer
     * still has open. Nothing on the money path reads this: settlement resolves
     * the other way round, from the payment to its whole order set.
     *
     * @param int $idOrder
     *
     * @return array|null null means no such row, never "the lookup failed"
     */
    public function paymentForOrder($idOrder)
    {
        return $this->row(
            'paymentForOrder',
            $this->bind(
                'SELECT p.* FROM :t_payment p'
                    . ' INNER JOIN :t_payment_order o ON o.id_nhp_payment = p.id_nhp_payment'
                    . ' WHERE o.id_order = :id_order ORDER BY p.id_nhp_payment DESC',
                array('id_order' => $this->id($idOrder, 'id_order'))
            )
        );
    }

    /**
     * Every payment row belonging to one customer, oldest first.
     *
     * The pool for the two data-subject answers, and nothing else reads it.
     *
     * OUR TABLE HOLDS NO CUSTOMER COLUMN, deliberately: a payment belongs to a
     * cart, and the cart is what carries the buyer. So the owner is proved by
     * joining the core cart table rather than by trusting a copy of the id that
     * could have been written at mint time and then diverged. A cart with no
     * customer never reaches this join, and no such cart can have minted a
     * payment anyway - the redirect refuses a cart whose customer is absent.
     * A guest checkout has a customer row like any other, so guest payments are
     * included rather than invisible.
     *
     * NOT SCOPED TO A SHOP, and that is the whole point on the erasure side. A
     * customer of a multistore installation can have paid on more than one of
     * its shops, and an erasure that ran under the ambient shop would leave the
     * sibling shop's rows untouched with nothing to tell anybody. Both answers
     * are about a person, not about a storefront.
     *
     * NO LIMIT. Every other bounded read in this class feeds a decision that
     * only needs a sample, and this one feeds a legal answer that has to be
     * complete: a capped export silently reports fewer payments than the shop
     * holds, and a capped erasure silently leaves rows behind. The set is
     * bounded in nature by one person's own carts.
     *
     * Each row carries id_customer, so the caller can re-prove ownership per
     * row instead of trusting this WHERE clause, and an orders list, because
     * one cart can legitimately have become several orders.
     *
     * @param int $idCustomer
     *
     * @return array
     */
    public function paymentsForCustomer($idCustomer)
    {
        $rows = $this->rows(
            'paymentsForCustomer',
            $this->bind(
                'SELECT p.*, c.id_customer AS id_customer FROM :t_payment p'
                    . ' INNER JOIN :core_cart c ON c.id_cart = p.id_cart'
                    . ' WHERE c.id_customer = :id_customer'
                    . ' ORDER BY p.id_nhp_payment ASC',
                array('id_customer' => $this->id($idCustomer, 'id_customer'))
            )
        );

        return $this->withOrderIds($rows);
    }

    /**
     * Attach each row's order ids under an 'orders' key.
     *
     * One statement for the whole set rather than one per row. The alternative
     * fans the link table out into the payment query, which returns a payment
     * once per order it settled - and a caller that renders one record per row
     * then reports the same payment twice to the person who asked for their
     * data.
     *
     * A payment with no order keeps an empty list rather than losing the key,
     * so the shape does not depend on whether the buyer got as far as an order.
     *
     * @param array $rows
     *
     * @return array
     */
    private function withOrderIds(array $rows)
    {
        if ($rows === array()) {
            return array();
        }

        $keys = array();
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['id_nhp_payment'])) {
                // Rendered through id(), which refuses anything that is not a
                // positive integer, so the list below is built from validated
                // literals rather than from whatever the driver returned.
                $keys[$this->id($row['id_nhp_payment'], 'id_nhp_payment')] = true;
            }
        }
        if ($keys === array()) {
            return $rows;
        }

        $links = $this->rows(
            'ordersForCustomerPayments',
            $this->bind(
                'SELECT id_nhp_payment, id_order FROM :t_payment_order'
                    . ' WHERE id_nhp_payment IN (' . implode(',', array_keys($keys)) . ')'
                    . ' ORDER BY id_order ASC',
                array()
            )
        );

        $byPayment = array();
        foreach ($links as $link) {
            if (!is_array($link) || !isset($link['id_nhp_payment'], $link['id_order'])) {
                continue;
            }
            $byPayment[(int) $link['id_nhp_payment']][] = (int) $link['id_order'];
        }

        $out = array();
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = isset($row['id_nhp_payment']) ? (int) $row['id_nhp_payment'] : 0;
            $row['orders'] = isset($byPayment[$key]) ? $byPayment[$key] : array();
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Every credit this payment recorded, by order.
     *
     * Read for display only. The ledger itself is the duplicate-credit guard and
     * that guard is the unique key, never a read.
     *
     * @param string $txId
     *
     * @return array rows of id_order, amount, date_add
     */
    public function creditsForTransaction($txId)
    {
        $txId = is_string($txId) ? $txId : '';
        if ($txId === '' || strlen($txId) > self::LEN_TRANSACTION_ID) {
            return array();
        }

        return $this->rows(
            'creditsForTransaction',
            $this->bind(
                'SELECT id_order, amount, date_add FROM :t_credit WHERE transaction_id = :transaction_id'
                    . ' ORDER BY id_order ASC',
                array('transaction_id' => $this->text($txId, 'transaction_id', self::LEN_TRANSACTION_ID))
            )
        );
    }

    /**
     * The deliveries recorded for one payment, newest first.
     *
     * Bounded by the caller, because this feeds a panel rather than a decision,
     * and the bound is applied AFTER the read rather than in the statement.
     * That is a choice here, not a rule of the class. The rule is narrower and
     * applies to the SINGLE-ROW reader only: getRow() appends its own LIMIT
     * unconditionally, so a statement handed to it must not carry one or it
     * arrives as two and is a syntax error. A set read goes out through
     * executeS(), which appends nothing, so it is free to bound itself and one
     * of them has to - reconcileCandidates does exactly that. The suite
     * enforces the rule by inspecting the statements that actually reached the
     * single-row reader rather than by scanning the source for the word, which
     * could not tell the two readers apart.
     *
     * Slicing in PHP costs nothing here because the set is naturally tiny. One
     * row is stored per delivery ENVELOPE and a payment emits at most the
     * thirteen events, so a retry ladder that ran to exhaustion still leaves one
     * row per event rather than one per attempt.
     *
     * @param string $paymentId
     * @param int    $max
     *
     * @return array rows of delivery_id, event, verdict, date_add
     */
    public function deliveriesForPayment($paymentId, $max)
    {
        $paymentId = is_string($paymentId) ? $paymentId : '';
        if ($paymentId === '' || strlen($paymentId) > self::LEN_PAYMENT_ID) {
            return array();
        }

        $max = (int) $max;
        if ($max < 1) {
            return array();
        }

        $rows = $this->rows(
            'deliveriesForPayment',
            $this->bind(
                'SELECT delivery_id, event, verdict, date_add FROM :t_delivery'
                    . ' WHERE payment_id = :payment_id ORDER BY date_add DESC, delivery_id DESC',
                array('payment_id' => $this->text($paymentId, 'payment_id', self::LEN_PAYMENT_ID))
            )
        );

        return count($rows) > $max ? array_slice($rows, 0, $max) : $rows;
    }

    /**
     * Has this exact delivery envelope been processed to completion before?
     *
     * A READ, and only a read. The write is recordEvent() and it runs after the
     * credit commits. Fusing the two - the INSERT IGNORE plus affected-rows
     * trick - inverts the whole guard: the first attempt records the id, then
     * answers 503 because the re-verification call timed out, and the platform's
     * redelivery of the same envelope id is then dismissed as a duplicate. A
     * confirmed payment is discarded with no alert and no retry left.
     *
     * @param string $deliveryId
     *
     * @return bool
     */
    public function eventSeen($deliveryId)
    {
        $deliveryId = is_string($deliveryId) ? $deliveryId : '';
        if ($deliveryId === '' || strlen($deliveryId) > self::LEN_DELIVERY_ID) {
            return false;
        }

        $row = $this->row(
            'eventSeen',
            $this->bind('SELECT delivery_id FROM :t_delivery WHERE delivery_id = :delivery_id', array(
                'delivery_id' => $this->text($deliveryId, 'delivery_id', self::LEN_DELIVERY_ID),
            ))
        );

        return $row !== null;
    }

    /**
     * Has this order already been credited for this payment?
     *
     * A READ, for answering that question. It is explicitly NOT the
     * duplicate-credit guard, and it must never be wired in as one. The guard
     * is the credit table's own PRIMARY KEY on the pair, fired by
     * insertCreditLedgerRow() - see the reasoning there. The whole value of
     * that arrangement is that the database refuses the second credit rather
     * than a SELECT of ours deciding it, so it holds even when our own
     * bookkeeping failed. A check-then-insert here would give back exactly the
     * window the key closes: two deliveries for one payment can be inside this
     * read at the same moment, both see nothing, and both go on to credit.
     *
     * No production path calls it today. It is kept because the question is a
     * real one for diagnosis and because the answer has to be read from the
     * ledger the credit itself wrote, never from our applied_at stamp, which is
     * written after the money moves and can therefore be missing on a row that
     * was credited.
     *
     * @param string $txId
     * @param int    $idOrder
     *
     * @return bool
     */
    public function creditAlreadyRecorded($txId, $idOrder)
    {
        $txId = is_string($txId) ? $txId : '';
        if ($txId === '' || strlen($txId) > self::LEN_TRANSACTION_ID) {
            return false;
        }

        $row = $this->row(
            'creditAlreadyRecorded',
            $this->bind(
                'SELECT id_order FROM :t_credit WHERE transaction_id = :transaction_id'
                    . ' AND id_order = :id_order',
                array(
                    'transaction_id' => $this->text($txId, 'transaction_id', self::LEN_TRANSACTION_ID),
                    'id_order' => $this->id($idOrder, 'id_order'),
                )
            )
        );

        return $row !== null;
    }

    /**
     * How many times has a checkout been minted for this cart?
     *
     * Summed across the cart's rows, because a conflicting order_id produces a
     * new row and a per-row count would restart the bound each time. Attempts
     * are counted rather than rows: a create that never returns stores nothing
     * on the platform, so counting rows leaves a crawler walking cart URLs
     * unbounded, and every mint holds capacity against the merchant's in-flight
     * limit.
     *
     * @param int $idShop
     * @param int $idCart
     *
     * @return int
     */
    public function mintAttemptsForCart($idShop, $idCart)
    {
        $row = $this->row(
            'mintAttemptsForCart',
            $this->bind(
                'SELECT COALESCE(SUM(mint_attempts), 0) AS attempts FROM :t_payment'
                    . ' WHERE id_shop = :id_shop AND id_cart = :id_cart',
                array(
                    'id_shop' => $this->id($idShop, 'id_shop'),
                    'id_cart' => $this->id($idCart, 'id_cart'),
                )
            )
        );

        return $row === null || !isset($row['attempts']) ? 0 : (int) $row['attempts'];
    }

    /**
     * @param int $idShop
     *
     * @return array|null
     */
    public function getState($idShop)
    {
        return $this->row(
            'getState',
            $this->bind('SELECT * FROM :t_state WHERE id_shop = :id_shop', array(
                'id_shop' => $this->id($idShop, 'id_shop'),
            ))
        );
    }

    /**
     * @param int  $idShop
     * @param bool $enabledOnly
     *
     * @return array
     */
    public function groupsForShop($idShop, $enabledOnly)
    {
        $sql = $enabledOnly
            ? 'SELECT * FROM :t_group WHERE id_shop = :id_shop AND enabled = 1'
                . ' ORDER BY sort_order ASC, id_nhp_group ASC'
            : 'SELECT * FROM :t_group WHERE id_shop = :id_shop'
                . ' ORDER BY sort_order ASC, id_nhp_group ASC';

        return $this->rows(
            'groupsForShop',
            $this->bind($sql, array('id_shop' => $this->id($idShop, 'id_shop')))
        );
    }

    /**
     * The authorization lookup behind a posted group slug.
     *
     * The slug selects and this row authorizes, so an unresolved slug must read
     * as "no such group" and fail the checkout closed rather than open an
     * unrestricted one.
     *
     * @param int    $idShop
     * @param string $idGroup
     *
     * @return array|null
     */
    public function findGroup($idShop, $idGroup)
    {
        $idGroup = is_string($idGroup) ? $idGroup : '';
        if ($idGroup === '' || strlen($idGroup) > self::LEN_GROUP_ID) {
            return null;
        }

        return $this->row(
            'findGroup',
            $this->bind(
                'SELECT * FROM :t_group WHERE id_shop = :id_shop AND id_group = :id_group',
                array(
                    'id_shop' => $this->id($idShop, 'id_shop'),
                    'id_group' => $this->text($idGroup, 'id_group', self::LEN_GROUP_ID),
                )
            )
        );
    }

    // -----------------------------------------------------------------------
    // Writes on the payment row
    // -----------------------------------------------------------------------

    /**
     * The intent row, written BEFORE the API call.
     *
     * It is what makes a failed create recoverable: the exact order_id we are
     * about to send is on disk, so the conflict path can compare byte for byte
     * against our own row instead of guessing from a pattern.
     *
     * @param array $intent id_shop, id_cart, order_id, quoted_amount,
     *                      quoted_currency, quoted_id_currency, key_mode,
     *                      id_group (optional)
     *
     * @return int the new id_nhp_payment
     */
    public function insertIntent(array $intent)
    {
        $now = $this->now();

        $sql = $this->bind(
            'INSERT INTO :t_payment (id_shop, id_cart, order_id, quoted_amount, quoted_currency,'
                . ' quoted_id_currency, key_mode, id_group, mint_attempts, date_add, date_upd)'
                . ' VALUES (:id_shop, :id_cart, :order_id, :quoted_amount, :quoted_currency,'
                . ' :quoted_id_currency, :key_mode, :id_group, 0, :now, :now)',
            array(
                'id_shop' => $this->id($this->field($intent, 'id_shop'), 'id_shop'),
                'id_cart' => $this->id($this->field($intent, 'id_cart'), 'id_cart'),
                'order_id' => $this->text($this->field($intent, 'order_id'), 'order_id', self::LEN_ORDER_ID),
                'quoted_amount' => $this->amount($this->field($intent, 'quoted_amount'), 'quoted_amount'),
                'quoted_currency' => $this->text(
                    $this->field($intent, 'quoted_currency'),
                    'quoted_currency',
                    self::LEN_CURRENCY
                ),
                'quoted_id_currency' => $this->id(
                    $this->field($intent, 'quoted_id_currency'),
                    'quoted_id_currency'
                ),
                'key_mode' => $this->text($this->field($intent, 'key_mode'), 'key_mode', self::LEN_KEY_MODE),
                'id_group' => $this->textOrNull($this->field($intent, 'id_group'), 'id_group', self::LEN_GROUP_ID),
                'now' => $this->datetime($now, 'date_add'),
            )
        );

        $this->run('insertIntent', $sql);

        $id = $this->lastInsertId('insertIntent');
        if ($id < 1) {
            // The statement reported success and produced no key. Nothing above
            // can proceed without one, and answering 0 would have the caller
            // write an order link against a row that does not exist.
            throw new NoHoldPayStoreException('noholdpay store: insertIntent produced no row id');
        }

        return $id;
    }

    /**
     * Everything the create response tells us, in one statement.
     *
     * expires_at is not bookkeeping. The reuse predicate and the reconciler's
     * sweep are both keyed on it, so a NULL there means every redirect mints
     * afresh until the attempt cap and the reconciler selects nothing at all.
     *
     * @param int    $idNhpPayment
     * @param string $paymentId
     * @param string $checkoutUrl
     * @param mixed  $expiresAt 'Y-m-d H:i:s' or null
     * @param mixed  $status
     *
     * @return void
     */
    public function updateIntent($idNhpPayment, $paymentId, $checkoutUrl, $expiresAt, $status)
    {
        $sql = $this->bind(
            'UPDATE :t_payment SET payment_id = :payment_id, checkout_url = :checkout_url,'
                . ' expires_at = :expires_at, status = :status, date_upd = :now'
                . ' WHERE id_nhp_payment = :id',
            array(
                'payment_id' => $this->text($paymentId, 'payment_id', self::LEN_PAYMENT_ID),
                'checkout_url' => $this->textOrNull($checkoutUrl, 'checkout_url', self::LEN_CHECKOUT_URL),
                'expires_at' => $this->datetimeOrNull($expiresAt, 'expires_at'),
                'status' => $this->textOrNull($status, 'status', self::LEN_STATUS),
                'now' => $this->datetime($this->now(), 'date_upd'),
                'id' => $this->id($idNhpPayment, 'id_nhp_payment'),
            )
        );

        $this->run('updateIntent', $sql);
    }

    /**
     * Stamp applied_at and the terminal status together, in one statement.
     *
     * One statement because applied_at is the guard the second settle-class
     * event of a payment reads, and a status written without it, or an
     * applied_at written without the status, is a half-armed guard.
     *
     * The WHERE carries applied_at IS NULL, so the answer is genuinely "this
     * call is the one that stamped it". False is not a failure: it means a
     * concurrent delivery got there first, which the caller reports as already
     * applied and answers 200.
     *
     * @param int   $idNhpPayment
     * @param mixed $status
     *
     * @return bool true when this call stamped the row
     */
    public function markApplied($idNhpPayment, $status)
    {
        $now = $this->now();

        $sql = $this->bind(
            'UPDATE :t_payment SET applied_at = :now, status = :status, date_upd = :now'
                . ' WHERE id_nhp_payment = :id AND applied_at IS NULL',
            array(
                'now' => $this->datetime($now, 'applied_at'),
                'status' => $this->textOrNull($status, 'status', self::LEN_STATUS),
                'id' => $this->id($idNhpPayment, 'id_nhp_payment'),
            )
        );

        $this->run('markApplied', $sql);

        return $this->rowsAffected('markApplied') > 0;
    }

    /**
     * @param int   $idNhpPayment
     * @param mixed $status
     *
     * @return void
     */
    public function markStatus($idNhpPayment, $status)
    {
        $sql = $this->bind(
            'UPDATE :t_payment SET status = :status, date_upd = :now WHERE id_nhp_payment = :id',
            array(
                'status' => $this->textOrNull($status, 'status', self::LEN_STATUS),
                'now' => $this->datetime($this->now(), 'date_upd'),
                'id' => $this->id($idNhpPayment, 'id_nhp_payment'),
            )
        );

        $this->run('markStatus', $sql);
    }

    /**
     * An expiry is recorded, never acted on here.
     *
     * A transaction inside the chain's late-grace window revives an expired
     * payment, so this stamps a time and a status and nothing else. Cancelling
     * belongs to the reconciler, and only after the API re-confirms.
     *
     * @param int   $idNhpPayment
     * @param mixed $status
     *
     * @return void
     */
    public function stampExpired($idNhpPayment, $status)
    {
        $now = $this->now();

        $sql = $this->bind(
            'UPDATE :t_payment SET expired_at = :now, status = :status, date_upd = :now'
                . ' WHERE id_nhp_payment = :id',
            array(
                'now' => $this->datetime($now, 'expired_at'),
                'status' => $this->textOrNull($status, 'status', self::LEN_STATUS),
                'id' => $this->id($idNhpPayment, 'id_nhp_payment'),
            )
        );

        $this->run('stampExpired', $sql);
    }

    /**
     * Carry out an erasure on one payment row.
     *
     * ANONYMISE, NEVER DELETE. The row is what tells an inbound webhook which
     * order a payment belongs to, so deleting it mid-flight leaves the buyer's
     * crypto with the merchant while the order stays unpaid and nothing in
     * either system can reconcile the two. What is cleared is the hosted
     * checkout address, which is the one column on the row carrying free text
     * that arrived from outside the shop. WHICH columns those are is decided in
     * the erasure class, not here, and the suite pins the two against each
     * other so they cannot drift apart.
     *
     * The stamp is applied through COALESCE, so a row that was already erased
     * keeps the date it was erased ON. Overwriting it would move the evidence
     * forward every time somebody asked again, and the request is one a person
     * may legitimately repeat.
     *
     * date_upd is bumped like every other write here. It is not one of the
     * columns the reconciler ages a row on, so this cannot move a payment's
     * place in the safety-net queue.
     *
     * @param int    $idNhpPayment
     * @param string $anonymisedAt DATETIME
     *
     * @return void
     */
    public function anonymisePayment($idNhpPayment, $anonymisedAt)
    {
        $sql = $this->bind(
            'UPDATE :t_payment SET checkout_url = NULL,'
                . ' anonymised_at = COALESCE(anonymised_at, :stamp), date_upd = :now'
                . ' WHERE id_nhp_payment = :id',
            array(
                'stamp' => $this->datetime($anonymisedAt, 'anonymised_at'),
                'now' => $this->datetime($this->now(), 'date_upd'),
                'id' => $this->id($idNhpPayment, 'id_nhp_payment'),
            )
        );

        $this->run('anonymisePayment', $sql);
    }

    /**
     * The last thing that went wrong on this payment, for the merchant panel.
     *
     * The reason is CLIPPED rather than refused, and that is the one deliberate
     * exception to this class's reject-over-length rule. It is a diagnostic, not
     * a key, and it is written on a path where something has already failed:
     * throwing here would replace the diagnostic with a second fault and the
     * merchant would be left with neither.
     *
     * @param int   $idNhpPayment
     * @param mixed $failure
     *
     * @return void
     */
    public function recordFailure($idNhpPayment, $failure)
    {
        $now = $this->now();

        $sql = $this->bind(
            'UPDATE :t_payment SET last_failure = :failure, last_failure_at = :now, date_upd = :now'
                . ' WHERE id_nhp_payment = :id',
            array(
                'failure' => $this->clipped($failure, self::LEN_FAILURE),
                'now' => $this->datetime($now, 'last_failure_at'),
                'id' => $this->id($idNhpPayment, 'id_nhp_payment'),
            )
        );

        $this->run('recordFailure', $sql);
    }

    /**
     * @param int   $idNhpPayment
     * @param mixed $reference the PrestaShop order reference, reconciliation metadata only
     *
     * @return void
     */
    public function setOrderReference($idNhpPayment, $reference)
    {
        $sql = $this->bind(
            'UPDATE :t_payment SET order_reference = :reference, date_upd = :now WHERE id_nhp_payment = :id',
            array(
                'reference' => $this->textOrNull($reference, 'order_reference', self::LEN_ORDER_REFERENCE),
                'now' => $this->datetime($this->now(), 'date_upd'),
                'id' => $this->id($idNhpPayment, 'id_nhp_payment'),
            )
        );

        $this->run('setOrderReference', $sql);
    }

    /**
     * Claim one mint attempt against this row, refusing past the cap.
     *
     * The bound is in the WHERE rather than in a read-then-write pair, so the
     * row itself refuses the thirteenth attempt. The cart-wide bound is the sum
     * from mintAttemptsForCart(), taken under the cart lock the redirect
     * controller already holds - which is what makes that read-then-write safe.
     *
     * @param int $idNhpPayment
     * @param int $max
     *
     * @return bool false means the cap refused this attempt
     */
    public function claimMintAttempt($idNhpPayment, $max)
    {
        $max = (int) $max;
        if ($max < 1) {
            throw new NoHoldPayStoreException(
                'noholdpay store: claimMintAttempt needs a positive cap',
                NoHoldPayStoreException::KIND_INPUT
            );
        }

        $sql = $this->bind(
            'UPDATE :t_payment SET mint_attempts = mint_attempts + 1, date_upd = :now'
                . ' WHERE id_nhp_payment = :id AND mint_attempts < :max',
            array(
                'now' => $this->datetime($this->now(), 'date_upd'),
                'id' => $this->id($idNhpPayment, 'id_nhp_payment'),
                'max' => (string) $max,
            )
        );

        $this->run('claimMintAttempt', $sql);

        return $this->rowsAffected('claimMintAttempt') > 0;
    }

    // -----------------------------------------------------------------------
    // Writes on the satellite tables
    // -----------------------------------------------------------------------

    /**
     * Bind one PrestaShop order to this payment.
     *
     * Idempotent by design: the pair is the primary key, and the binding is
     * legitimately re-attempted over an order set that is already bound - a
     * buyer returning to a checkout whose orders were created on an earlier
     * pass runs the same bind again. A duplicate here decides nothing about
     * money, so it is success. Every other error still throws - this is not
     * INSERT IGNORE, which would swallow those too.
     *
     * @param int $idNhpPayment
     * @param int $idOrder
     *
     * @return void
     */
    public function linkOrder($idNhpPayment, $idOrder)
    {
        $sql = $this->bind(
            'INSERT INTO :t_payment_order (id_nhp_payment, id_order) VALUES (:id, :id_order)',
            array(
                'id' => $this->id($idNhpPayment, 'id_nhp_payment'),
                'id_order' => $this->id($idOrder, 'id_order'),
            )
        );

        try {
            $this->run('linkOrder', $sql);
        } catch (\Throwable $e) {
            if ($e instanceof NoHoldPayStoreException && $e->isDuplicate()) {
                return;
            }

            throw $e;
        }
    }

    /**
     * Record that this delivery envelope has been fully processed.
     *
     * Runs AFTER the credit commits, never before. Once money has moved no path
     * may answer non-2xx, so a duplicate here - a concurrent delivery that got
     * there first - is success rather than a fault.
     *
     * delivery_id and payment_id are refused when over-length because they are
     * how a row is found again. event and verdict are clipped because they are
     * read by a human and losing the row entirely would be worse.
     *
     * $idOrder is WRITE-ONLY today, and knowingly so. The only caller passes
     * null, because a delivery is recorded per ENVELOPE and one envelope can
     * settle several sibling orders in a multi-order cart, so there is no single
     * order the row belongs to. No statement selects the column back. It is
     * carried rather than dropped because the parameter is where a per-order
     * delivery record would attach if one is ever wanted, and because dropping
     * a column costs a schema version for nothing: nothing branches on it, it
     * carries no index, and it is not in the structural manifest.
     *
     * @param string $deliveryId
     * @param mixed  $event
     * @param mixed  $paymentId
     * @param mixed  $idOrder
     * @param mixed  $verdict
     *
     * @return void
     */
    public function recordEvent($deliveryId, $event, $paymentId, $idOrder, $verdict)
    {
        $sql = $this->bind(
            'INSERT INTO :t_delivery (delivery_id, `event`, payment_id, id_order, verdict, date_add)'
                . ' VALUES (:delivery_id, :event, :payment_id, :id_order, :verdict, :now)',
            array(
                'delivery_id' => $this->text($deliveryId, 'delivery_id', self::LEN_DELIVERY_ID),
                'event' => $this->clipped($event, self::LEN_EVENT),
                'payment_id' => $this->textOrNull($paymentId, 'payment_id', self::LEN_PAYMENT_ID),
                'id_order' => $this->idOrNull($idOrder, 'id_order'),
                'verdict' => $this->clipped($verdict, self::LEN_VERDICT),
                'now' => $this->datetime($this->now(), 'date_add'),
            )
        );

        try {
            $this->run('recordEvent', $sql);
        } catch (\Throwable $e) {
            if ($e instanceof NoHoldPayStoreException && $e->isDuplicate()) {
                return;
            }

            throw $e;
        }
    }

    /**
     * The duplicate-credit guard, inserted immediately before addOrderPayment.
     *
     * MySQL refuses the second credit of the same order, rather than a SELECT
     * of ours deciding it - the point is that it survives our own bookkeeping
     * failing. Scanning the order's existing payments is not an alternative:
     * core reads them through Db::executeS() with the query cache on and the
     * module cannot pass false into that call, and order_payment carries no
     * index on transaction_id at all.
     *
     * A duplicate is NOT swallowed here. It is the guard firing, the caller has
     * to see it, and it is reported as its own kind so that it can never be
     * confused with a database that stopped answering.
     *
     * The key is the PAIR. Keyed on the transaction id alone it would also
     * refuse the FIRST credit of every sibling order in a multi-order cart,
     * which is the same defect wearing the opposite mask.
     *
     * @param string $txId    'nhp_' . paymentId, the same for every sibling order
     * @param int    $idOrder
     * @param string $amount  THIS order's own total, as a decimal string
     *
     * @return void
     */
    public function insertCreditLedgerRow($txId, $idOrder, $amount)
    {
        $sql = $this->bind(
            'INSERT INTO :t_credit (transaction_id, id_order, amount, date_add)'
                . ' VALUES (:transaction_id, :id_order, :amount, :now)',
            array(
                'transaction_id' => $this->text($txId, 'transaction_id', self::LEN_TRANSACTION_ID),
                'id_order' => $this->id($idOrder, 'id_order'),
                'amount' => $this->amount($amount, 'amount'),
                'now' => $this->datetime($this->now(), 'date_add'),
            )
        );

        $this->run('insertCreditLedgerRow', $sql);
    }

    // -----------------------------------------------------------------------
    // Shop-scoped state and coin groups
    // -----------------------------------------------------------------------

    /**
     * The columns putState() will write, and how each one is rendered.
     *
     * An allowlist because a column name cannot be escaped the way a value can.
     * putState() walks THIS list and picks up matching keys from the caller's
     * array, so a caller-supplied key never reaches the statement even in
     * principle.
     *
     * @return array
     */
    public static function stateColumns()
    {
        return array(
            'last_failure' => 'failure',
            'last_failure_at' => 'datetime',
            'last_escalated' => 'failure',
            'escalated_at' => 'datetime',
            'pruned_at' => 'datetime',
        );
    }

    /**
     * Upsert the shop's state row.
     *
     * @param int   $idShop
     * @param array $fields any subset of stateColumns()
     *
     * @return void
     */
    public function putState($idShop, array $fields)
    {
        $allowed = self::stateColumns();

        // An unknown key is refused loudly rather than dropped. Silently
        // ignoring it would let a typo look like a successful write, and the
        // escalation this table drives would then simply never fire.
        foreach ($fields as $key => $unused) {
            if (!isset($allowed[$key])) {
                throw new NoHoldPayStoreException(
                    'noholdpay store: putState was given an unknown column',
                    NoHoldPayStoreException::KIND_INPUT
                );
            }
        }

        // The statement names all five columns every time, so its text stays a
        // constant and nothing assembles SQL from a variable. Two literals per
        // column carry the difference: on a fresh row an untouched column is
        // NULL, and on an existing row it is assigned its own current value, so
        // a caller writing one field cannot blank the other four. A key present
        // with a null value is a deliberate clear and is written as NULL in both
        // halves.
        $params = array('id_shop' => $this->id($idShop, 'id_shop'));
        $touched = false;

        foreach ($allowed as $column => $rendering) {
            if (array_key_exists($column, $fields)) {
                $literal = $rendering === 'datetime'
                    ? $this->datetimeOrNull($fields[$column], $column)
                    : $this->clipped($fields[$column], self::LEN_FAILURE);
                $touched = true;
            } else {
                $literal = 'NULL';
            }

            $params['v_' . $column] = $literal;
            // The keep case is the column's own name, taken from this class's
            // own map. It is never a caller's string.
            $params['u_' . $column] = array_key_exists($column, $fields) ? $literal : $column;
        }

        if (!$touched) {
            return;
        }

        $sql = $this->bind(
            'INSERT INTO :t_state (id_shop, last_failure, last_failure_at, last_escalated,'
                . ' escalated_at, pruned_at)'
                . ' VALUES (:id_shop, :v_last_failure, :v_last_failure_at, :v_last_escalated,'
                . ' :v_escalated_at, :v_pruned_at)'
                . ' ON DUPLICATE KEY UPDATE last_failure = :u_last_failure,'
                . ' last_failure_at = :u_last_failure_at, last_escalated = :u_last_escalated,'
                . ' escalated_at = :u_escalated_at, pruned_at = :u_pruned_at',
            $params
        );

        $this->run('putState', $sql);
    }

    /**
     * Upsert one coin group.
     *
     * Groups live in a table and not in Configuration because
     * Configuration::updateValue() writes through pSQL() with html_ok false,
     * which runs strip_tags(). A group named "Fast <30 min" was measured
     * destroying every group in the same value on a live shop, and the same
     * request read the pristine input back from the static cache - so the loss
     * only appears on the NEXT page load. A restricted group silently becoming
     * unrestricted is the one failure direction that must never happen.
     *
     * @param int   $idShop
     * @param array $group
     *
     * @return void
     */
    public function saveGroup($idShop, array $group)
    {
        $params = array(
            'id_shop' => $this->id($idShop, 'id_shop'),
            'id_group' => $this->text($this->field($group, 'id_group'), 'id_group', self::LEN_GROUP_ID),
            'name' => $this->text($this->field($group, 'name'), 'name', self::LEN_GROUP_NAME),
            'description' => $this->textOrNull(
                $this->field($group, 'description'),
                'description',
                self::LEN_GROUP_DESCRIPTION
            ),
            'logo_url' => $this->textOrNull($this->field($group, 'logo_url'), 'logo_url', self::LEN_GROUP_LOGO_URL),
            'default_token' => $this->textOrNull(
                $this->field($group, 'default_token'),
                'default_token',
                self::LEN_GROUP_DEFAULT_TOKEN
            ),
            'tokens_csv' => $this->text(
                $this->field($group, 'tokens_csv'),
                'tokens_csv',
                self::LEN_GROUP_TOKENS_CSV
            ),
            'min_amount' => $this->amountOrNull($this->field($group, 'min_amount'), 'min_amount'),
            // A group stored without an explicit restrict flag is RESTRICTED.
            // Defaulting the other way would widen every legacy merchant's coin
            // restriction on upgrade, silently.
            'restrict' => $this->flag($this->field($group, 'restrict'), true),
            'enabled' => $this->flag($this->field($group, 'enabled'), true),
            'sort_order' => (string) (int) $this->field($group, 'sort_order'),
        );

        $sql = $this->bind(
            'INSERT INTO :t_group (id_shop, id_group, name, description, logo_url, default_token,'
                . ' tokens_csv, min_amount, `restrict`, enabled, sort_order)'
                . ' VALUES (:id_shop, :id_group, :name, :description, :logo_url, :default_token,'
                . ' :tokens_csv, :min_amount, :restrict, :enabled, :sort_order)'
                . ' ON DUPLICATE KEY UPDATE name = :name, description = :description,'
                . ' logo_url = :logo_url, default_token = :default_token, tokens_csv = :tokens_csv,'
                . ' min_amount = :min_amount, `restrict` = :restrict, enabled = :enabled,'
                . ' sort_order = :sort_order',
            $params
        );

        $this->run('saveGroup', $sql);
    }

    /**
     * @param int    $idShop
     * @param string $idGroup
     *
     * @return void
     */
    public function deleteGroup($idShop, $idGroup)
    {
        $sql = $this->bind(
            'DELETE FROM :t_group WHERE id_shop = :id_shop AND id_group = :id_group',
            array(
                'id_shop' => $this->id($idShop, 'id_shop'),
                'id_group' => $this->text($idGroup, 'id_group', self::LEN_GROUP_ID),
            )
        );

        $this->run('deleteGroup', $sql);
    }

    // -----------------------------------------------------------------------
    // Statement assembly
    // -----------------------------------------------------------------------

    /**
     * The clock. Overridable so the suite can pin it.
     *
     * PHP's clock rather than MySQL's NOW(), matching core, so that a shop whose
     * database session runs a different timezone from PHP cannot make our
     * expires_at comparisons read against two different notions of now.
     *
     * @return string
     */
    protected function now()
    {
        return date('Y-m-d H:i:s');
    }

    /**
     * Substitute already-rendered literals into a statement template.
     *
     * Every template is a constant string and every value arrives as a literal
     * produced by text() / amount() / id(), so nothing a caller supplies is ever
     * concatenated into SQL.
     *
     * One single pass, via preg_replace_callback rather than a str_replace loop.
     * A loop rescans its own output, so an escaped value that happens to contain
     * ':status' would be substituted again on a later iteration - the injection
     * this whole layer exists to prevent, reintroduced by the substitution
     * itself.
     *
     * @param string $template
     * @param array  $params
     *
     * @return string
     */
    private function bind($template, array $params)
    {
        $used = array();

        $sql = preg_replace_callback(
            '/:([a-z0-9_]+)/',
            function ($m) use ($params, &$used) {
                $name = $m[1];

                if (strpos($name, 't_') === 0) {
                    return NoHoldPayStore::tableFor(substr($name, 2));
                }
                // Two namespaces, because the two sets of tables answer to
                // different owners: :t_ names a table this module created and
                // may write, :core_ names one PrestaShop created that this
                // module may only read. A parameter may not be called core_
                // anything, which no statement here needs and which the unused
                // parameter check below would report anyway.
                if (strpos($name, 'core_') === 0) {
                    return NoHoldPayStore::coreTableFor(substr($name, 5));
                }
                if (!array_key_exists($name, $params)) {
                    throw new NoHoldPayStoreException(
                        'noholdpay store: statement referenced an unbound placeholder',
                        NoHoldPayStoreException::KIND_INPUT
                    );
                }
                $used[$name] = true;

                return $params[$name];
            },
            (string) $template
        );

        if (!is_string($sql)) {
            throw new NoHoldPayStoreException('noholdpay store: statement could not be assembled');
        }

        // A parameter nobody read is a template that lost a placeholder, which
        // would otherwise write a default over live data and look like it worked.
        if (count($used) !== count($params)) {
            throw new NoHoldPayStoreException(
                'noholdpay store: statement left a parameter unused',
                NoHoldPayStoreException::KIND_INPUT
            );
        }

        return $sql;
    }

    /**
     * The physical name behind a :t_ placeholder.
     *
     * Both the list and the name come from the schema that creates the tables,
     * so a statement here cannot end up naming a table nobody installs. A table
     * name is an identifier and cannot be quoted the way a value can, which is
     * why it is resolved from a fixed list rather than from anything a caller
     * passes.
     *
     * @param string $key
     *
     * @return string
     */
    public static function tableFor($key)
    {
        if (!is_string($key) || !in_array($key, NoHoldPaySchema::tables(), true)) {
            throw new NoHoldPayStoreException(
                'noholdpay store: statement named an unknown table',
                NoHoldPayStoreException::KIND_INPUT
            );
        }

        return '`' . NoHoldPaySchema::tableName($key) . '`';
    }

    /**
     * The physical name behind a :core_ placeholder.
     *
     * A core table this module READS and never writes. The list is one entry
     * long and adding to it is a decision, not a convenience: every core table
     * is somebody else's schema, and a statement of ours that writes to one is
     * a payment module quietly editing the shop.
     *
     * The prefix is a constant this module does not own, and an identifier
     * cannot be quoted the way a value can, so it is checked rather than
     * trusted and a bad one refuses instead of being escaped into a statement.
     *
     * @param string $key
     *
     * @return string
     */
    public static function coreTableFor($key)
    {
        if (!is_string($key) || !in_array($key, self::coreTables(), true)) {
            throw new NoHoldPayStoreException(
                'noholdpay store: statement named an unknown core table',
                NoHoldPayStoreException::KIND_INPUT
            );
        }

        $name = NoHoldPaySchema::tablePrefix() . $key;
        if (!NoHoldPaySchema::isSafeIdentifier($name)) {
            throw new NoHoldPayStoreException(
                'noholdpay store: the table prefix is not a usable identifier',
                NoHoldPayStoreException::KIND_INPUT
            );
        }

        return '`' . $name . '`';
    }

    /**
     * The core tables any statement in this class may name.
     *
     * @return string[]
     */
    public static function coreTables()
    {
        return array('cart');
    }

    /**
     * @param array  $source
     * @param string $key
     *
     * @return mixed null when absent
     */
    private function field(array $source, $key)
    {
        return array_key_exists($key, $source) ? $source[$key] : null;
    }

    /**
     * A required string, escaped and quoted.
     *
     * @param mixed  $value
     * @param string $label column name, for the refusal message
     * @param int    $max
     *
     * @return string
     */
    private function text($value, $label, $max)
    {
        if (!is_string($value) && !is_int($value)) {
            throw new NoHoldPayStoreException(
                'noholdpay store: ' . $label . ' is not a storable value',
                NoHoldPayStoreException::KIND_INPUT
            );
        }

        $value = (string) $value;

        // A NUL byte survives escaping and then truncates the value in any
        // client that treats it as a terminator, leaving a key that can never be
        // matched again by the code that wrote it.
        if (strpos($value, "\0") !== false) {
            throw new NoHoldPayStoreException(
                'noholdpay store: ' . $label . ' contains a null byte',
                NoHoldPayStoreException::KIND_INPUT
            );
        }

        if (strlen($value) > (int) $max) {
            throw new NoHoldPayStoreException(
                'noholdpay store: ' . $label . ' is longer than its column',
                NoHoldPayStoreException::KIND_INPUT
            );
        }

        return "'" . $this->db->escape($value) . "'";
    }

    /**
     * @param mixed  $value
     * @param string $label
     * @param int    $max
     *
     * @return string
     */
    private function textOrNull($value, $label, $max)
    {
        if ($value === null || $value === '') {
            return 'NULL';
        }

        return $this->text($value, $label, $max);
    }

    /**
     * A diagnostic string, cut to fit rather than refused.
     *
     * Deliberately the opposite policy from text(), and only for columns nothing
     * is ever looked up by. The cut is ours, taken here, rather than MySQL's
     * silent one - sql_mode is '' on a default host, so the alternative is not
     * "an error", it is a shorter value nobody is told about.
     *
     * @param mixed $value
     * @param int   $max
     *
     * @return string
     */
    private function clipped($value, $max)
    {
        if (!is_string($value) && !is_int($value)) {
            return 'NULL';
        }

        $value = str_replace("\0", '', (string) $value);
        if ($value === '') {
            return 'NULL';
        }

        return "'" . $this->db->escape(substr($value, 0, (int) $max)) . "'";
    }

    /**
     * A money figure, as a quoted decimal string.
     *
     * Never a float, at any point on the way in. The column is DECIMAL(20,6) and
     * sql_mode is '', so a value carrying more than six decimal places is
     * ROUNDED on write with no error - 49.9999999 becomes 50.000000 - and one
     * carrying more than fourteen integer digits is clamped to the column's
     * maximum. Both are refusals here.
     *
     * @param mixed  $value
     * @param string $label
     *
     * @return string
     */
    private function amount($value, $label)
    {
        if (!NoHoldPayMoney::isAmount($value)) {
            throw new NoHoldPayStoreException(
                'noholdpay store: ' . $label . ' is not a storable amount',
                NoHoldPayStoreException::KIND_INPUT
            );
        }

        $value = (string) $value;
        if (strpos($value, '.') === false) {
            $int = $value;
            $frac = '';
        } else {
            list($int, $frac) = explode('.', $value, 2);
        }

        $int = ltrim($int, '0');
        $frac = rtrim($frac, '0');

        if (strlen($int) > self::AMOUNT_INT_DIGITS || strlen($frac) > self::AMOUNT_SCALE) {
            throw new NoHoldPayStoreException(
                'noholdpay store: ' . $label . ' does not fit the amount column',
                NoHoldPayStoreException::KIND_INPUT
            );
        }

        return "'" . $this->db->escape($value) . "'";
    }

    /**
     * @param mixed  $value
     * @param string $label
     *
     * @return string
     */
    private function amountOrNull($value, $label)
    {
        if ($value === null || $value === '') {
            return 'NULL';
        }

        return $this->amount($value, $label);
    }

    /**
     * A positive row identifier.
     *
     * Zero is refused rather than cast through. (int) null and (int) 'abc' are
     * both 0, and an id of 0 does not fail - it writes a credit-ledger row
     * against order zero, or reads a payment row that matches nothing, both
     * quietly.
     *
     * @param mixed  $value
     * @param string $label
     *
     * @return string
     */
    private function id($value, $label)
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/\A[0-9]{1,18}\z/', $value) === 1)) {
            throw new NoHoldPayStoreException(
                'noholdpay store: ' . $label . ' is not a row identifier',
                NoHoldPayStoreException::KIND_INPUT
            );
        }

        $value = (int) $value;
        if ($value < 1) {
            throw new NoHoldPayStoreException(
                'noholdpay store: ' . $label . ' is not a positive row identifier',
                NoHoldPayStoreException::KIND_INPUT
            );
        }

        return (string) $value;
    }

    /**
     * @param mixed  $value
     * @param string $label
     *
     * @return string
     */
    private function idOrNull($value, $label)
    {
        // Zero is an ABSENT id here, not order zero. This variant is only used
        // for columns where nothing is a legitimate answer, and it is written on
        // the delivery record, which runs after the money has already moved -
        // where a caller's (int) cast of a null must not become a refusal.
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return 'NULL';
        }

        return $this->id($value, $label);
    }

    /**
     * A DATETIME, in the one format MySQL takes without interpretation.
     *
     * Validated rather than passed through: an unparseable datetime is stored as
     * '0000-00-00 00:00:00' under sql_mode '', and the reuse predicate and the
     * reconciler both compare against this column, so a zero date reads as
     * "expired in the year zero" and every row it names is swept.
     *
     * @param mixed  $value
     * @param string $label
     *
     * @return string
     */
    private function datetime($value, $label)
    {
        if (!is_string($value)
            || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $value) !== 1
        ) {
            throw new NoHoldPayStoreException(
                'noholdpay store: ' . $label . ' is not a storable datetime',
                NoHoldPayStoreException::KIND_INPUT
            );
        }

        return "'" . $this->db->escape($value) . "'";
    }

    /**
     * @param mixed  $value
     * @param string $label
     *
     * @return string
     */
    private function datetimeOrNull($value, $label)
    {
        if ($value === null || $value === '') {
            return 'NULL';
        }

        return $this->datetime($value, $label);
    }

    /**
     * @param mixed $value
     * @param bool  $whenMissing the value an absent flag takes
     *
     * @return string
     */
    private function flag($value, $whenMissing)
    {
        if ($value === null) {
            return $whenMissing ? '1' : '0';
        }

        return $value ? '1' : '0';
    }

    // -----------------------------------------------------------------------
    // Execution
    // -----------------------------------------------------------------------

    /**
     * @param string $operation
     * @param string $sql
     *
     * @return array|null null means no row matched
     */
    private function row($operation, $sql)
    {
        $result = $this->guard($operation, 'selectRow', $sql);

        return is_array($result) ? $result : null;
    }

    /**
     * @param string $operation
     * @param string $sql
     *
     * @return array
     */
    private function rows($operation, $sql)
    {
        $result = $this->guard($operation, 'selectAll', $sql);

        return is_array($result) ? $result : array();
    }

    /**
     * @param string $operation
     * @param string $sql
     *
     * @return void
     */
    private function run($operation, $sql)
    {
        $this->guard($operation, 'write', $sql);
    }

    /**
     * The key the last insert produced.
     *
     * Wrapped for the same reason the statement itself is. This class promises
     * one exception type, and a driver raising here rather than on the insert
     * would otherwise reach the webhook handler as a 500 - which the delivery
     * ladder retries for 35 hours.
     *
     * @param string $operation
     *
     * @return int
     */
    private function lastInsertId($operation)
    {
        try {
            return (int) $this->db->insertId();
        } catch (\Throwable $e) {
            throw new NoHoldPayStoreException('noholdpay store: ' . $operation . ' could not read its row id');
        }
    }

    /**
     * @param string $operation
     *
     * @return int
     */
    private function rowsAffected($operation)
    {
        try {
            return (int) $this->db->affectedRows();
        } catch (\Throwable $e) {
            throw new NoHoldPayStoreException('noholdpay store: ' . $operation . ' could not read its row count');
        }
    }

    /**
     * Issue one statement and turn every way it can go wrong into a throw.
     *
     * The error number is read AFTER the call and independently of what the call
     * returned, because PrestaShop's driver only throws when dev mode is on. On
     * a production shop a failed read returns false, which is indistinguishable
     * from "no such row" - the exact collapse this class exists to prevent.
     *
     * @param string $operation
     * @param string $method
     * @param string $sql
     *
     * @return mixed
     */
    private function guard($operation, $method, $sql)
    {
        $result = null;
        $threw = false;

        try {
            if ($method === 'selectRow') {
                $result = $this->db->selectRow($sql);
            } elseif ($method === 'selectAll') {
                $result = $this->db->selectAll($sql);
            } else {
                $result = $this->db->write($sql);
            }
        } catch (\Throwable $e) {
            // \Throwable, not \Exception. PrestaShop throws its own exception in
            // dev mode, but a driver handed a malformed statement raises a
            // TypeError or an ArgumentCountError, and an Error is not an
            // Exception - it would escape the webhook handler as a 500 that the
            // ladder then retries for 35 hours.
            $threw = true;
        }

        $errorNumber = 0;
        try {
            $errorNumber = (int) $this->db->errorNumber();
        } catch (\Throwable $e) {
            $threw = true;
        }

        if ($errorNumber === self::ERR_DUPLICATE_ENTRY) {
            throw new NoHoldPayStoreException(
                'noholdpay store: ' . $operation . ' was refused by a unique key',
                NoHoldPayStoreException::KIND_DUPLICATE
            );
        }

        if ($threw || $errorNumber !== 0 || ($method === 'write' && $result !== true)) {
            throw new NoHoldPayStoreException('noholdpay store: ' . $operation . ' could not be completed');
        }

        return $result;
    }
}
