<?php
/**
 * Schema ownership for the NoHoldPay PrestaShop module.
 *
 * Every DDL statement, every structural assertion, the advisory-lock namespace
 * and the delivery-row retention window live here and nowhere else.
 *
 * Three properties in this file are load-bearing for money, not for tidiness.
 *
 * 1. The credit ledger is keyed on the PAIR (transaction_id, id_order). The
 *    transaction id is per-PAYMENT, and one PrestaShop cart legitimately
 *    produces several orders sharing one reference, so a single-column key
 *    admits exactly one of them. The second order's insert would then die on
 *    the primary key with the credit flag already armed, which forces an
 *    unconditional 200, no retry, and a reconciler that re-hits the surviving
 *    row forever - a fully paid cart leaving an order permanently unpaid.
 *
 * 2. The structure is PROVED, never assumed. A create guarded by "does the
 *    table exist" is a no-op on an upgraded install, so an index added in a
 *    later version never exists on a shop that installed earlier - silently
 *    removing the duplicate-credit guard on exactly the installs that have been
 *    running longest. isCurrent() reads information_schema.STATISTICS and
 *    compares each index by name, column list and uniqueness. Unverifiable is
 *    reported as not current, so the settle path can answer 503 rather than
 *    credit against a structure it could not check.
 *
 * 3. Lock names are database-qualified. GET_LOCK names are scoped to the MySQL
 *    SERVER and not to the database, and shared hosts run many shops on one
 *    server, so an unqualified name lets one shop block another shop's cart.
 *
 * Every method that touches the database takes an injectable handle, so the
 * pure parts - name construction, the retention arithmetic, the version
 * comparison and the structural comparison itself - are exercised by the
 * Layer-1 suite with no server anywhere.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPaySchema
{
    /**
     * Structure version. Bumped only when the DDL or the index manifest below
     * changes, and paired with an upgrade script that repairs live installs.
     * Three-part numeric on purpose: the same shape as module.version, which is
     * VARCHAR(8) in PrestaShop's own schema and truncates anything longer.
     */
    const SCHEMA_VERSION = '1.0.0';

    /**
     * Global, not per-shop. The tables are shared by every shop of a multistore
     * install, so a per-shop record of the structure version would disagree with
     * itself the moment a second shop was added.
     */
    const CONFIG_VERSION_KEY = 'NOHOLDPAY_DB_VERSION';

    /** Delivery rows older than this are pruned. */
    const RETENTION_DAYS = 90;

    /**
     * A delivery row is the duplicate-credit guard for its envelope, so the
     * retention window can never be allowed near the delivery ladder. The
     * platform's ladder covers roughly 35 hours; this floor is three orders of
     * magnitude clear of it, so a mis-set value degrades to "keeps more rows
     * than needed" and never to "re-arms a credit that already happened".
     */
    const MIN_RETENTION_DAYS = 30;

    /** Upper clamp, so a fat-fingered value cannot build an absurd cutoff. */
    const MAX_RETENTION_DAYS = 3650;

    /** Pruning is opportunistic. A payment module has no cron hook. */
    const PRUNE_INTERVAL_SECONDS = 86400;

    /** Redirect path. One cart, one mint. */
    const LOCK_SCOPE_CART = 'cart';

    /**
     * Settle path, keyed on the PAYMENT and never on the order: one settle spans
     * every sibling order of a multi-order cart, and a per-order lock lets two
     * concurrent settle-class deliveries each take a different sibling's lock,
     * believe they are alone, and both walk the whole order set.
     */
    const LOCK_SCOPE_PAY = 'pay';

    /** MySQL refuses a lock name longer than this. */
    const LOCK_NAME_MAX = 64;

    /** Prefix on every lock this module takes, collapsed or not. */
    const LOCK_PREFIX = 'nhp.';

    /** Default seconds to wait for a lock. */
    const LOCK_TIMEOUT_DEFAULT = 10;

    /** Clamp for the wait, so no caller can pin a connection for a worker lifetime. */
    const LOCK_TIMEOUT_MIN = 1;

    /** Clamp for the wait, upper end. */
    const LOCK_TIMEOUT_MAX = 30;

    /**
     * Longest key we will build a lock name from. The payment id column is
     * VARCHAR(191), so anything longer is not a payment of ours and refusing it
     * is the correct answer rather than hashing it into a name that looks real.
     */
    const MAX_LOCK_KEY_BYTES = 191;

    /**
     * Test seam for the lock namespace. null means "read _DB_NAME_".
     *
     * The setter exists so the suite can prove that two databases on one server
     * produce two different lock names for the same cart, which is the whole
     * point of qualifying the name and cannot be shown with a single constant.
     * Nothing in the shipped path calls it.
     *
     * @var string|null
     */
    private static $databaseName = null;

    /**
     * Memoised structural report for this request. isCurrent() is on the settle
     * path and the settle path can run several times per request.
     *
     * @var array|null
     */
    private static $report = null;

    // -----------------------------------------------------------------
    // Table names
    // -----------------------------------------------------------------

    /**
     * Logical table names, in the order everything else reports them.
     *
     * @return string[]
     */
    public static function tables()
    {
        return [
            'payment',
            'payment_order',
            'credit',
            'delivery',
            'state',
            'group',
        ];
    }

    /**
     * @param string $logical one of tables()
     *
     * @return string prefixed physical table name
     */
    public static function tableName($logical)
    {
        return self::tablePrefix() . 'noholdpay_' . (string) $logical;
    }

    /**
     * Is this string usable as a bare SQL identifier?
     *
     * Applied to the table prefix and the storage engine, both of which arrive
     * from constants this module does not own. They are interpolated into DDL
     * that no parameter binding can cover, so they are checked rather than
     * trusted, and a failure refuses instead of escaping.
     *
     * @param mixed $name
     *
     * @return bool
     */
    public static function isSafeIdentifier($name)
    {
        if (!is_string($name) || $name === '') {
            return false;
        }

        return (bool) preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $name);
    }

    /**
     * @return string
     */
    public static function tablePrefix()
    {
        return defined('_DB_PREFIX_') ? (string) _DB_PREFIX_ : '';
    }

    /**
     * @return string
     */
    public static function engine()
    {
        $engine = defined('_MYSQL_ENGINE_') ? (string) _MYSQL_ENGINE_ : 'InnoDB';

        return self::isSafeIdentifier($engine) ? $engine : 'InnoDB';
    }

    // -----------------------------------------------------------------
    // DDL
    // -----------------------------------------------------------------

    /**
     * The create statements, keyed by logical table name.
     *
     * CREATE TABLE IF NOT EXISTS throughout, so install() is idempotent and a
     * reinstall over live data is a no-op rather than a data loss.
     *
     * VARCHAR(191) on every indexed string column and not 255: utf8mb4 times 191
     * is 764 bytes, inside the 767-byte index-prefix limit that the older InnoDB
     * COMPACT and REDUNDANT row formats enforce. Newer defaults allow 3072
     * bytes; we do not depend on that, because a merchant on an inherited
     * COMPACT default would get a hard install failure with no obvious cause.
     *
     * That 767-byte limit is PER INDEXED COLUMN. It is not a budget shared
     * across the columns of a composite key, and treating it as one would
     * wrongly forbid a perfectly legal index. Measured on MariaDB 11.4.12 with
     * an explicit ROW_FORMAT=COMPACT: (VARCHAR(191), VARCHAR(191)) as a primary
     * key is created without complaint at 764 + 764 bytes, while a lone
     * VARCHAR(192) at 768 bytes is refused with "Index column size too large".
     * The credit ledger's 185 therefore buys headroom on a written and indexed
     * column whose value is 'nhp_' plus a 36-character UUID, and nothing more.
     *
     * @return array logical name => SQL
     */
    public static function createStatements()
    {
        $p = self::tablePrefix();
        $e = self::engine();
        $tail = ') ENGINE=' . $e . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;';

        $out = [];

        $out['payment'] = 'CREATE TABLE IF NOT EXISTS `' . $p . 'noholdpay_payment` (
  `id_nhp_payment`     INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `id_shop`            INT UNSIGNED  NOT NULL,
  `id_cart`            INT UNSIGNED  NOT NULL,
  `order_id`           VARCHAR(96)   NOT NULL,
  `payment_id`         VARCHAR(191)  DEFAULT NULL,
  `order_reference`    VARCHAR(64)   DEFAULT NULL,
  `quoted_amount`      DECIMAL(20,6) NOT NULL,
  `quoted_currency`    CHAR(3)       NOT NULL,
  `quoted_id_currency` INT UNSIGNED  NOT NULL,
  `key_mode`           VARCHAR(8)    NOT NULL,
  `id_group`           VARCHAR(32)   DEFAULT NULL,
  `checkout_url`       VARCHAR(500)  DEFAULT NULL,
  `status`             VARCHAR(32)   DEFAULT NULL,
  `mint_attempts`      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `expires_at`         DATETIME      DEFAULT NULL,
  `expired_at`         DATETIME      DEFAULT NULL,
  `applied_at`         DATETIME      DEFAULT NULL,
  `last_failure`       VARCHAR(64)   DEFAULT NULL,
  `last_failure_at`    DATETIME      DEFAULT NULL,
  `anonymised_at`      DATETIME      DEFAULT NULL,
  `date_add`           DATETIME      NOT NULL,
  `date_upd`           DATETIME      NOT NULL,
  PRIMARY KEY (`id_nhp_payment`),
  UNIQUE KEY `uniq_nhp_shop_order_id` (`id_shop`, `order_id`),
  UNIQUE KEY `uniq_nhp_payment_id` (`payment_id`),
  KEY `idx_nhp_cart` (`id_shop`, `id_cart`),
  KEY `idx_nhp_open` (`applied_at`, `expires_at`)
' . $tail;

        $out['payment_order'] = 'CREATE TABLE IF NOT EXISTS `' . $p . 'noholdpay_payment_order` (
  `id_nhp_payment` INT UNSIGNED NOT NULL,
  `id_order`       INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id_nhp_payment`, `id_order`),
  KEY `idx_nhpo_order` (`id_order`)
' . $tail;

        $out['credit'] = 'CREATE TABLE IF NOT EXISTS `' . $p . 'noholdpay_credit` (
  `transaction_id` VARCHAR(185)  NOT NULL,
  `id_order`       INT UNSIGNED  NOT NULL,
  `amount`         DECIMAL(20,6) NOT NULL,
  `date_add`       DATETIME      NOT NULL,
  PRIMARY KEY (`transaction_id`, `id_order`),
  KEY `idx_nhpc_order` (`id_order`)
' . $tail;

        $out['delivery'] = 'CREATE TABLE IF NOT EXISTS `' . $p . 'noholdpay_delivery` (
  `delivery_id` VARCHAR(191) NOT NULL,
  `event`       VARCHAR(64)  NOT NULL,
  `payment_id`  VARCHAR(191) DEFAULT NULL,
  `id_order`    INT UNSIGNED DEFAULT NULL,
  `verdict`     VARCHAR(16)  DEFAULT NULL,
  `date_add`    DATETIME     NOT NULL,
  PRIMARY KEY (`delivery_id`),
  KEY `idx_nhpd_date` (`date_add`)
' . $tail;

        $out['state'] = 'CREATE TABLE IF NOT EXISTS `' . $p . 'noholdpay_state` (
  `id_shop`         INT UNSIGNED NOT NULL,
  `last_failure`    VARCHAR(64)  DEFAULT NULL,
  `last_failure_at` DATETIME     DEFAULT NULL,
  `last_escalated`  VARCHAR(64)  DEFAULT NULL,
  `escalated_at`    DATETIME     DEFAULT NULL,
  `pruned_at`       DATETIME     DEFAULT NULL,
  PRIMARY KEY (`id_shop`)
' . $tail;

        $out['group'] = 'CREATE TABLE IF NOT EXISTS `' . $p . 'noholdpay_group` (
  `id_nhp_group`  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `id_shop`       INT UNSIGNED  NOT NULL,
  `id_group`      VARCHAR(32)   NOT NULL,
  `name`          VARCHAR(64)   NOT NULL,
  `description`   VARCHAR(255)  DEFAULT NULL,
  `logo_url`      VARCHAR(500)  DEFAULT NULL,
  `default_token` VARCHAR(65)   DEFAULT NULL,
  `tokens_csv`    VARCHAR(2048) NOT NULL,
  `min_amount`    DECIMAL(20,6) DEFAULT NULL,
  `restrict`      TINYINT(1)    NOT NULL DEFAULT 1,
  `enabled`       TINYINT(1)    NOT NULL DEFAULT 1,
  `sort_order`    INT           NOT NULL DEFAULT 0,
  PRIMARY KEY (`id_nhp_group`),
  UNIQUE KEY `uniq_nhpg_shop_group` (`id_shop`, `id_group`)
' . $tail;

        return $out;
    }

    /**
     * Every index the structure is expected to carry, by name.
     *
     * This is the manifest isCurrent() proves against. It is written out rather
     * than parsed from the DDL on purpose: the DDL only describes what a FRESH
     * install gets, and the whole point of the check is the install that was
     * created by an older version of this file.
     *
     * PRIMARY is the name MySQL reports for a primary key, so it is the name
     * used here.
     *
     * @return array[] each entry: table (physical), name, columns, unique
     */
    public static function indexManifest()
    {
        $entries = [
            ['payment', 'PRIMARY', ['id_nhp_payment'], true],
            ['payment', 'uniq_nhp_shop_order_id', ['id_shop', 'order_id'], true],
            ['payment', 'uniq_nhp_payment_id', ['payment_id'], true],
            ['payment', 'idx_nhp_cart', ['id_shop', 'id_cart'], false],
            ['payment', 'idx_nhp_open', ['applied_at', 'expires_at'], false],
            ['payment_order', 'PRIMARY', ['id_nhp_payment', 'id_order'], true],
            ['payment_order', 'idx_nhpo_order', ['id_order'], false],
            ['credit', 'PRIMARY', ['transaction_id', 'id_order'], true],
            ['credit', 'idx_nhpc_order', ['id_order'], false],
            ['delivery', 'PRIMARY', ['delivery_id'], true],
            ['delivery', 'idx_nhpd_date', ['date_add'], false],
            ['state', 'PRIMARY', ['id_shop'], true],
            ['group', 'PRIMARY', ['id_nhp_group'], true],
            ['group', 'uniq_nhpg_shop_group', ['id_shop', 'id_group'], true],
        ];

        $out = [];
        foreach ($entries as $entry) {
            $out[] = [
                'logical' => $entry[0],
                'table' => self::tableName($entry[0]),
                'name' => $entry[1],
                'columns' => $entry[2],
                'unique' => $entry[3],
            ];
        }

        return $out;
    }

    // -----------------------------------------------------------------
    // Install and uninstall
    // -----------------------------------------------------------------

    /**
     * Create every table. Idempotent, and safe over an install that already
     * holds data.
     *
     * Deliberately does NOT repair a structure that exists but is out of date.
     * IF NOT EXISTS skips the whole statement, so an index added in a later
     * version is not created here and cannot be. That repair belongs in a
     * versioned upgrade script driven by schemaVersion(), and isCurrent() is
     * what makes the gap visible in the meantime.
     *
     * @param mixed $db handle exposing execute(); null resolves the master
     *
     * @return bool false on the first statement the server refused
     */
    public static function install($db = null)
    {
        $prefix = self::tablePrefix();
        if ($prefix !== '' && !self::isSafeIdentifier($prefix)) {
            return false;
        }

        $handle = self::resolveDb($db);
        self::forget();

        foreach (self::createStatements() as $sql) {
            if (!$handle->execute($sql)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Uninstall drops NOTHING, and that is the decision, not an omission.
     *
     * A merchant who uninstalls to troubleshoot must not lose the record of
     * money that was received. Payment rows, the order links and the credit
     * ledger are that record. The delivery rows are the duplicate-credit guard,
     * so dropping them would let every envelope still inside the platform's
     * retry ladder credit a second time after a reinstall. The group rows are
     * the merchant's own configuration and the state row is their failure
     * banner. Order states are kept for the same reason and are not this
     * class's business.
     *
     * The uninstall confirmation copy states this plainly, so the merchant is
     * told rather than surprised.
     *
     * @param mixed $db unused, present so the call site reads like its sibling
     *
     * @return bool
     */
    public static function uninstall($db = null)
    {
        self::forget();

        return true;
    }

    // -----------------------------------------------------------------
    // Structural proof
    // -----------------------------------------------------------------

    /**
     * Prove the structure against information_schema, and report what is wrong.
     *
     * Returns a structured report rather than a bare bool because the caller has
     * three different jobs: the settle path needs the ok flag to decide between
     * crediting and answering 503, the config page needs to name what is missing
     * so the merchant can act, and an upgrade script needs the list to repair.
     *
     * A report that could not be produced is ok = false. Unverifiable and
     * verified-good must never collapse into one answer on a money path.
     *
     * @param mixed $db    handle exposing executeS(); null resolves the master
     * @param bool  $force skip the per-request memo
     *
     * @return array
     */
    public static function isCurrent($db = null, $force = false)
    {
        if (self::$report !== null && $force !== true) {
            return self::$report;
        }

        $prefix = self::tablePrefix();
        if ($prefix !== '' && !self::isSafeIdentifier($prefix)) {
            self::$report = self::emptyReport('unsafe_table_prefix');

            return self::$report;
        }

        try {
            $handle = self::resolveDb($db);
            $names = [];
            foreach (self::tables() as $logical) {
                $names[] = "'" . self::tableName($logical) . "'";
            }
            $list = implode(', ', $names);

            // The SQL is built first so that each read below fits on one line
            // with its explicit use_cache false. That argument is the whole
            // point of the call: a cached information_schema answer would let a
            // structure that changed mid-request keep reporting the old shape.
            $tableSql = 'SELECT TABLE_NAME FROM information_schema.TABLES'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $list . ')';
            $indexSql = 'SELECT TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE'
                . ' FROM information_schema.STATISTICS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $list . ')'
                . ' ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX';

            $tableRows = $handle->executeS($tableSql, true, false);
            $indexRows = $handle->executeS($indexSql, true, false);

            if (!is_array($tableRows) || !is_array($indexRows)) {
                self::$report = self::emptyReport('information_schema_unreadable');

                return self::$report;
            }

            $existing = [];
            foreach ($tableRows as $row) {
                $name = self::cell($row, 'TABLE_NAME');
                if ($name !== null) {
                    $existing[] = $name;
                }
            }

            self::$report = self::evaluate($existing, $indexRows);
        } catch (\Throwable $e) {
            self::$report = self::emptyReport('information_schema_unreadable');
        }

        return self::$report;
    }

    /**
     * Drop the memoised report. Called after any structural change.
     *
     * @return void
     */
    public static function forget()
    {
        self::$report = null;
    }

    /**
     * Compare live structure against the manifest. Pure.
     *
     * @param array $existingTables physical table names that exist
     * @param array $statisticsRows information_schema.STATISTICS rows
     *
     * @return array
     */
    public static function evaluate(array $existingTables, array $statisticsRows)
    {
        $report = self::emptyReport(null);

        $present = [];
        foreach ($existingTables as $name) {
            if (is_string($name) && $name !== '') {
                $present[$name] = true;
            }
        }

        // Collapse the row set into table.index => {columns, unique}. Rows are
        // ordered by SEQ_IN_INDEX at the server, but the sequence is used here
        // rather than the arrival order, so a caller that hands us an unordered
        // set still gets the right column order.
        $live = [];
        foreach ($statisticsRows as $row) {
            $table = self::cell($row, 'TABLE_NAME');
            $index = self::cell($row, 'INDEX_NAME');
            $column = self::cell($row, 'COLUMN_NAME');
            if ($table === null || $index === null || $column === null) {
                continue;
            }
            $seq = (int) self::cell($row, 'SEQ_IN_INDEX');
            $key = $table . '.' . $index;
            if (!isset($live[$key])) {
                $live[$key] = ['columns' => [], 'unique' => true];
            }
            $live[$key]['columns'][$seq] = $column;
            if ((int) self::cell($row, 'NON_UNIQUE') === 1) {
                $live[$key]['unique'] = false;
            }
        }

        foreach (self::tables() as $logical) {
            $table = self::tableName($logical);
            if (!isset($present[$table])) {
                $report['missing_tables'][] = $table;
            }
        }

        foreach (self::indexManifest() as $wanted) {
            // An index on a table that does not exist is already reported as a
            // missing table. Listing five more lines for it buries the one fact
            // the merchant needs.
            if (!isset($present[$wanted['table']])) {
                continue;
            }

            $key = $wanted['table'] . '.' . $wanted['name'];
            if (!isset($live[$key])) {
                $report['missing_indexes'][] = $key;
                continue;
            }

            $columns = $live[$key]['columns'];
            ksort($columns);
            $actual = implode(',', $columns);
            $expected = implode(',', $wanted['columns']);
            if ($actual !== $expected) {
                $report['wrong_columns'][] = $key . ' expected ' . $expected . ' got ' . $actual;
            }
            if ($live[$key]['unique'] !== $wanted['unique']) {
                $report['wrong_uniqueness'][] = $key
                    . ' expected ' . ($wanted['unique'] ? 'unique' : 'non-unique')
                    . ' got ' . ($live[$key]['unique'] ? 'unique' : 'non-unique');
            }
        }

        $report['ok'] = $report['missing_tables'] === []
            && $report['missing_indexes'] === []
            && $report['wrong_columns'] === []
            && $report['wrong_uniqueness'] === [];
        $report['checked'] = true;

        return $report;
    }

    /**
     * Statements that would add the indexes a report says are missing.
     *
     * Only missing indexes are repairable here. An index whose columns or
     * uniqueness differ from the manifest is left to a human: adding it needs a
     * drop first, and a unique index dropped or widened by a merchant's DBA may
     * be the only thing standing between two rows that would now collide.
     *
     * Adding a UNIQUE index can fail against live duplicate rows. That failure
     * is the point - it means real duplicates exist and someone has to look.
     *
     * @param array $report from evaluate() or isCurrent()
     *
     * @return string[]
     */
    public static function repairStatements(array $report)
    {
        if (!isset($report['missing_indexes']) || !is_array($report['missing_indexes'])) {
            return [];
        }

        $wanted = [];
        foreach (self::indexManifest() as $entry) {
            $wanted[$entry['table'] . '.' . $entry['name']] = $entry;
        }

        $out = [];
        foreach ($report['missing_indexes'] as $key) {
            if (!isset($wanted[$key])) {
                continue;
            }
            $entry = $wanted[$key];
            $columns = '(`' . implode('`, `', $entry['columns']) . '`)';
            if ($entry['name'] === 'PRIMARY') {
                $out[] = 'ALTER TABLE `' . $entry['table'] . '` ADD PRIMARY KEY ' . $columns;
                continue;
            }
            $out[] = 'ALTER TABLE `' . $entry['table'] . '` ADD '
                . ($entry['unique'] ? 'UNIQUE KEY' : 'KEY')
                . ' `' . $entry['name'] . '` ' . $columns;
        }

        return $out;
    }

    // -----------------------------------------------------------------
    // Recorded version
    // -----------------------------------------------------------------

    /**
     * The structure version this install last recorded.
     *
     * @return string '' when nothing usable is recorded
     */
    public static function schemaVersion()
    {
        $stored = Configuration::getGlobalValue(self::CONFIG_VERSION_KEY);
        if (!is_string($stored)) {
            return '';
        }
        $stored = trim($stored);

        return self::normaliseVersion($stored) === null ? '' : $stored;
    }

    /**
     * Record the structure version.
     *
     * @param string $version
     *
     * @return bool
     */
    public static function setSchemaVersion($version)
    {
        $version = self::normaliseVersion($version);
        if ($version === null || !self::isConfigSafeScalar($version)) {
            return false;
        }

        return (bool) Configuration::updateGlobalValue(self::CONFIG_VERSION_KEY, $version);
    }

    /**
     * Is a recorded version older than the one this file describes?
     *
     * An unreadable or absent value counts as older, so the upgrade path runs.
     * A value NEWER than this file does not: the database was written by a later
     * release and running an older install over it would be the wrong direction.
     * Whether the structure is actually right is a separate question, answered
     * by isCurrent() and not by this.
     *
     * @param mixed $stored
     *
     * @return bool
     */
    public static function needsUpgrade($stored)
    {
        $compared = self::compareVersions($stored, self::SCHEMA_VERSION);

        return $compared === null || $compared < 0;
    }

    /**
     * Canonical three-part version, or null.
     *
     * @param mixed $version
     *
     * @return string|null
     */
    public static function normaliseVersion($version)
    {
        if (is_int($version)) {
            $version = (string) $version;
        }
        if (!is_string($version)) {
            return null;
        }
        $version = trim($version);
        if (!preg_match('/\A([0-9]{1,4})\.([0-9]{1,4})\.([0-9]{1,4})\z/', $version, $m)) {
            return null;
        }

        return (int) $m[1] . '.' . (int) $m[2] . '.' . (int) $m[3];
    }

    /**
     * @param mixed $a
     * @param mixed $b
     *
     * @return int|null -1, 0, 1, or null when either side is malformed. null is
     *                  never "equal": every caller must treat it as unknown.
     */
    public static function compareVersions($a, $b)
    {
        $left = self::normaliseVersion($a);
        $right = self::normaliseVersion($b);
        if ($left === null || $right === null) {
            return null;
        }

        $lp = explode('.', $left);
        $rp = explode('.', $right);
        for ($i = 0; $i < 3; ++$i) {
            $lv = (int) $lp[$i];
            $rv = (int) $rp[$i];
            if ($lv !== $rv) {
                return $lv < $rv ? -1 : 1;
            }
        }

        return 0;
    }

    /**
     * Is this scalar provably unchanged by PrestaShop's configuration sanitizer?
     *
     * Configuration::updateValue() writes through a filter that runs strip_tags
     * over the value, so a stored string containing a "<" is severed at that
     * byte and everything after it is lost - measured on a live 9.1.4 install,
     * where a 253-byte value stored 25 bytes. The same request reads back
     * perfectly, because the write seeds the static cache with the pristine
     * input, so the loss only appears on the next page load.
     *
     * Structured data therefore lives in this module's own tables. What is left
     * in Configuration is scalars, and each one is asserted against an alphabet
     * that the sanitizer cannot touch before it is written.
     *
     * @param mixed $value
     *
     * @return bool
     */
    public static function isConfigSafeScalar($value)
    {
        if (is_int($value)) {
            return true;
        }
        if (!is_string($value) || $value === '') {
            return false;
        }

        return (bool) preg_match('/\A[A-Za-z0-9._:-]{1,255}\z/', $value);
    }

    // -----------------------------------------------------------------
    // Advisory locks
    // -----------------------------------------------------------------

    /**
     * Build a lock name for a scope and a key.
     *
     * Database-qualified, always. GET_LOCK names are scoped to the MySQL SERVER
     * and not to the database, and shared hosting puts many shops on one server,
     * so "nhp.cart.42" would let one shop hold a lock that blocks a completely
     * different shop's cart 42 - a checkout that refuses for a reason nobody can
     * see from inside either install.
     *
     * Returns null rather than a degraded name when the namespace or the key
     * cannot be established. The caller refuses; it never proceeds unlocked.
     *
     * @param string $scope self::LOCK_SCOPE_CART or self::LOCK_SCOPE_PAY
     * @param mixed  $key   cart id, or payment id
     *
     * @return string|null
     */
    public static function lockName($scope, $key)
    {
        $database = self::databaseName();
        if ($database === '') {
            return null;
        }

        if ($scope === self::LOCK_SCOPE_CART) {
            $key = (int) $key;
            if ($key < 1) {
                return null;
            }
            $key = (string) $key;
        } elseif ($scope === self::LOCK_SCOPE_PAY) {
            if (is_int($key)) {
                $key = (string) $key;
            }
            if (!is_string($key)) {
                return null;
            }
            $key = trim($key);
            if ($key === '' || strlen($key) > self::MAX_LOCK_KEY_BYTES) {
                return null;
            }
        } else {
            return null;
        }

        $name = self::LOCK_PREFIX . $database . '.' . $scope . '.' . $key;

        // Collapse when the name would exceed the server's limit, and also when
        // any part of it falls outside the lock-name alphabet. The hash is taken
        // over the WHOLE name, so the database, the scope and the key all stay
        // inside it and two different shops can still never collide.
        if (strlen($name) > self::LOCK_NAME_MAX || !self::isLockName($name)) {
            $name = self::LOCK_PREFIX . md5($name);
        }

        return self::isLockName($name) ? $name : null;
    }

    /**
     * Is this a lock name this module is willing to send to the server?
     *
     * The alphabet is what makes the name safe to interpolate. Nothing that
     * fails this check is ever put into a statement.
     *
     * @param mixed $name
     *
     * @return bool
     */
    public static function isLockName($name)
    {
        if (!is_string($name) || $name === '') {
            return false;
        }

        return (bool) preg_match('/\A[A-Za-z0-9._-]{1,' . self::LOCK_NAME_MAX . '}\z/', $name);
    }

    /**
     * The database the lock namespace is built from.
     *
     * @return string '' when it cannot be established
     */
    public static function databaseName()
    {
        if (self::$databaseName !== null) {
            return self::$databaseName;
        }

        return defined('_DB_NAME_') ? (string) _DB_NAME_ : '';
    }

    /**
     * Test seam. Production never calls this.
     *
     * @param mixed $name null restores _DB_NAME_
     *
     * @return void
     */
    public static function setDatabaseName($name)
    {
        self::$databaseName = $name === null ? null : (string) $name;
    }

    /**
     * Take an advisory lock.
     *
     * Db::getInstance(true) - MASTER ONLY. With master false the handle may be a
     * replica connection, a different MySQL session, on which RELEASE_LOCK is a
     * silent no-op and the lock lives until that connection closes.
     *
     * The read passes use_cache false explicitly. GET_LOCK extracts no table
     * name, so a cached result is stored under a map that nothing can ever
     * evict, and two concurrent deliveries would both read the same cached 1 and
     * both believe they hold the lock.
     *
     * (int) $got !== 1 covers BOTH outcomes that are not a grant: 0, the wait
     * expiring, and NULL, an error. Proceeding unlocked on a NULL is not an
     * option - pooled MySQL is the entire shared-hosting market, and racing two
     * credits is not an acceptable degraded mode.
     *
     * @param mixed $name    from lockName()
     * @param int   $timeout seconds to wait, clamped
     * @param mixed $db      handle exposing getValue(); null resolves the master
     *
     * @return bool
     */
    public static function acquireLock($name, $timeout = self::LOCK_TIMEOUT_DEFAULT, $db = null)
    {
        if (!self::isLockName($name)) {
            return false;
        }
        $timeout = self::clampTimeout($timeout);

        $handle = self::resolveDb($db);
        $got = $handle->getValue("SELECT GET_LOCK('" . $name . "', " . $timeout . ')', false);

        return (int) $got === 1;
    }

    /**
     * Release an advisory lock.
     *
     * Never throws. It runs in a finally block, and a throw from there would
     * replace whatever the caller was already handling with a failure about the
     * cleanup - on the settle path, that means losing the reason money did or
     * did not move.
     *
     * @param mixed $name
     * @param mixed $db
     *
     * @return bool true when the server confirmed the release
     */
    public static function releaseLock($name, $db = null)
    {
        if (!self::isLockName($name)) {
            return false;
        }

        try {
            $handle = self::resolveDb($db);
            $released = $handle->getValue("SELECT RELEASE_LOCK('" . $name . "')", false);

            return (int) $released === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param mixed $timeout
     *
     * @return int
     */
    public static function clampTimeout($timeout)
    {
        $timeout = (int) $timeout;
        if ($timeout < self::LOCK_TIMEOUT_MIN) {
            return self::LOCK_TIMEOUT_MIN;
        }
        if ($timeout > self::LOCK_TIMEOUT_MAX) {
            return self::LOCK_TIMEOUT_MAX;
        }

        return $timeout;
    }

    // -----------------------------------------------------------------
    // Retention
    // -----------------------------------------------------------------

    /**
     * Resolve a configured retention window into a usable number of days.
     *
     * Clamped rather than trusted. A delivery row is what stops an envelope
     * still inside the platform's retry ladder from crediting a second time, so
     * a value that shrank the window toward that ladder would re-arm a duplicate
     * credit. Anything unusable falls back to the default, never to zero.
     *
     * @param mixed $configured
     *
     * @return int
     */
    public static function retentionDays($configured)
    {
        if ($configured === null || $configured === '' || $configured === false) {
            return self::RETENTION_DAYS;
        }
        if (is_string($configured) && !preg_match('/\A-?[0-9]{1,7}\z/', trim($configured))) {
            return self::RETENTION_DAYS;
        }
        if (!is_int($configured) && !is_string($configured)) {
            return self::RETENTION_DAYS;
        }

        $days = (int) $configured;
        if ($days < self::MIN_RETENTION_DAYS) {
            return self::MIN_RETENTION_DAYS;
        }
        if ($days > self::MAX_RETENTION_DAYS) {
            return self::MAX_RETENTION_DAYS;
        }

        return $days;
    }

    /**
     * The DATETIME below which delivery rows may be deleted.
     *
     * Local time, not UTC, because every row this module writes stamps its
     * DATETIME columns with the same local clock. Mixing the two would prune
     * against a cutoff hours away from the values it is compared with.
     *
     * @param mixed $nowTs unix timestamp; null means now
     * @param mixed $days  already-resolved retention window
     *
     * @return string
     */
    public static function pruneCutoff($nowTs = null, $days = self::RETENTION_DAYS)
    {
        $nowTs = $nowTs === null ? time() : (int) $nowTs;
        $days = self::retentionDays($days);

        return date('Y-m-d H:i:s', $nowTs - ($days * 86400));
    }

    /**
     * Is a prune due?
     *
     * At most once per interval, because there is no cron hook and the only
     * moment we are certain the module is alive is a request that just did
     * something. An absent or unreadable stamp prunes now and restamps, so a
     * corrupt value heals instead of freezing the pruner forever. A stamp in the
     * future is not due, which is the right answer under a clock that jumped.
     *
     * @param mixed $lastPrunedAt   DATETIME string, or null
     * @param mixed $nowTs          unix timestamp; null means now
     * @param mixed $intervalSeconds
     *
     * @return bool
     */
    public static function shouldPrune($lastPrunedAt, $nowTs = null, $intervalSeconds = self::PRUNE_INTERVAL_SECONDS)
    {
        $nowTs = $nowTs === null ? time() : (int) $nowTs;
        $intervalSeconds = (int) $intervalSeconds;
        if ($intervalSeconds < 1) {
            $intervalSeconds = self::PRUNE_INTERVAL_SECONDS;
        }

        if (!is_string($lastPrunedAt) || trim($lastPrunedAt) === '') {
            return true;
        }
        $last = strtotime(trim($lastPrunedAt));
        if ($last === false) {
            return true;
        }

        return ($nowTs - $last) >= $intervalSeconds;
    }

    /**
     * Delete delivery rows older than the retention window.
     *
     * @param mixed $db
     * @param mixed $days
     * @param mixed $nowTs
     *
     * @return bool
     */
    public static function prune($db = null, $days = self::RETENTION_DAYS, $nowTs = null)
    {
        $cutoff = self::pruneCutoff($nowTs, $days);
        $handle = self::resolveDb($db);

        return (bool) $handle->execute(
            'DELETE FROM `' . self::tableName('delivery') . '` WHERE `date_add` < \'' . $cutoff . '\''
        );
    }

    // maybePrune() was removed here, deliberately, and must not come back.
    //
    // It gated pruning on the shop row's pruned_at at a 24 hour interval, and
    // the maintenance pass now gates ITSELF on the same column at one hour.
    // Two schedules sharing one stamp is not a coincidence to tidy up later: the
    // shorter one keeps refreshing the column, so the longer one never comes due
    // and retention pruning stops for good, silently, on every shop. Nothing
    // fails, nothing logs, the delivery table just grows forever.
    //
    // Pruning is therefore part of the maintenance pass and runs inside it, on
    // the one schedule that owns the stamp. If a second periodic job is ever
    // wanted here, give it its OWN column rather than a second interval on this
    // one.

    // -----------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------

    /**
     * @param mixed $db
     *
     * @return mixed
     */
    private static function resolveDb($db)
    {
        if ($db !== null) {
            return $db;
        }

        // Master only. A replica handle is a different MySQL session, and an
        // advisory lock taken on one is invisible to every other.
        return Db::getInstance(true);
    }

    /**
     * Read one information_schema cell, whatever case the driver returned the
     * key in. MySQL and MariaDB do not agree on that, and neither do the PDO
     * fetch modes PrestaShop can be configured with.
     *
     * @param mixed  $row
     * @param string $key uppercase column name
     *
     * @return string|null
     */
    private static function cell($row, $key)
    {
        if (!is_array($row)) {
            return null;
        }
        if (isset($row[$key]) && is_scalar($row[$key])) {
            return (string) $row[$key];
        }
        $lower = strtolower($key);
        if (isset($row[$lower]) && is_scalar($row[$lower])) {
            return (string) $row[$lower];
        }
        foreach ($row as $name => $value) {
            if (is_string($name) && strtolower($name) === $lower && is_scalar($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * @param mixed $error
     *
     * @return array
     */
    private static function emptyReport($error)
    {
        return [
            'ok' => false,
            'checked' => $error === null,
            'error' => $error === null ? null : (string) $error,
            'schema_version' => self::SCHEMA_VERSION,
            'missing_tables' => [],
            'missing_indexes' => [],
            'wrong_columns' => [],
            'wrong_uniqueness' => [],
        ];
    }
}
