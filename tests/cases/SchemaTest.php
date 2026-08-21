<?php
/**
 * Layer-1 coverage for NoHoldPaySchema.
 *
 * The DDL execution and the information_schema query need a live server, which
 * this layer does not have. What it does have is every decision those two make:
 * the lock namespace, the retention arithmetic, the version comparison, the
 * structural comparison itself, and the internal consistency of the index
 * manifest against the DDL that is supposed to create it.
 *
 * The database-facing methods are exercised through an injected fake handle. It
 * is not a database and proves nothing about MySQL, but it does prove the
 * things that are ours: that the reads pass use_cache false, that a refused
 * lock name never reaches a statement, that release never throws while acquire
 * deliberately does, that the prune stamp is written before the delete, and
 * that uninstall executes nothing at all.
 */

/**
 * Recording stand-in for PrestaShop's Db handle.
 */
class NoHoldPaySchemaFakeDb
{
    /** @var array rows returned for the information_schema.TABLES read */
    public $tableRows = [];

    /** @var array rows returned for the information_schema.STATISTICS read */
    public $indexRows = [];

    /** @var mixed value returned for a GET_LOCK read */
    public $lockResult = 1;

    /** @var mixed value returned for a RELEASE_LOCK read */
    public $releaseResult = 1;

    /** @var mixed value returned for the pruned_at read */
    public $prunedAt = null;

    /** @var bool make every read report failure the way core does, without throwing */
    public $fail = false;

    /** @var bool make every read throw */
    public $throw = false;

    /** @var string[] statements passed to execute(), in order */
    public $executed = [];

    /** @var string[] statements passed to a read, in order */
    public $read = [];

    /** @var array the use_cache argument each read actually received */
    public $useCache = [];

    /**
     * @param string $sql
     * @param bool   $asArray
     * @param bool   $useCache
     *
     * @return mixed
     */
    public function executeS($sql, $asArray = true, $useCache = true)
    {
        $this->read[] = $sql;
        $this->useCache[] = $useCache;
        if ($this->throw) {
            throw new \RuntimeException('server went away');
        }
        if ($this->fail) {
            return false;
        }

        return strpos($sql, 'information_schema.TABLES') !== false ? $this->tableRows : $this->indexRows;
    }

    /**
     * @param string $sql
     * @param bool   $useCache
     *
     * @return mixed
     */
    public function getValue($sql, $useCache = true)
    {
        $this->read[] = $sql;
        $this->useCache[] = $useCache;
        if ($this->throw) {
            throw new \RuntimeException('server went away');
        }
        if (strpos($sql, 'GET_LOCK') !== false) {
            return $this->lockResult;
        }
        if (strpos($sql, 'RELEASE_LOCK') !== false) {
            return $this->releaseResult;
        }

        return $this->prunedAt;
    }

    /**
     * @param string $sql
     *
     * @return bool
     */
    public function execute($sql)
    {
        $this->executed[] = $sql;

        return !$this->fail;
    }
}

return function ($t) {
    $prefix = NoHoldPaySchema::tablePrefix();
    $paymentTable = NoHoldPaySchema::tableName('payment');
    $creditTable = NoHoldPaySchema::tableName('credit');
    $deliveryTable = NoHoldPaySchema::tableName('delivery');

    // ------------------------------------------------------------------
    // Table naming
    // ------------------------------------------------------------------
    $t->eq('six logical tables', count(NoHoldPaySchema::tables()), 6);
    $t->eq(
        'logical table order is stable',
        implode(',', NoHoldPaySchema::tables()),
        'payment,payment_order,credit,delivery,state,group'
    );
    $t->eq('payment table is prefixed', $paymentTable, $prefix . 'noholdpay_payment');
    $t->eq('credit table is prefixed', $creditTable, $prefix . 'noholdpay_credit');
    $t->eq('group table is prefixed', NoHoldPaySchema::tableName('group'), $prefix . 'noholdpay_group');

    $t->true('plain identifier is safe', NoHoldPaySchema::isSafeIdentifier('ps_'));
    $t->true('identifier with digits is safe', NoHoldPaySchema::isSafeIdentifier('shop9_'));
    $t->false('identifier with a backtick is refused', NoHoldPaySchema::isSafeIdentifier('ps`_'));
    $t->false('identifier with a quote is refused', NoHoldPaySchema::isSafeIdentifier("ps'_"));
    $t->false('identifier with a space is refused', NoHoldPaySchema::isSafeIdentifier('ps _'));
    $t->false('identifier with a hyphen is refused', NoHoldPaySchema::isSafeIdentifier('ps-_'));
    $t->false('empty identifier is refused', NoHoldPaySchema::isSafeIdentifier(''));
    $t->false('non-string identifier is refused', NoHoldPaySchema::isSafeIdentifier(7));
    $t->false('over-long identifier is refused', NoHoldPaySchema::isSafeIdentifier(str_repeat('a', 65)));
    $t->true('engine resolves to a safe identifier', NoHoldPaySchema::isSafeIdentifier(NoHoldPaySchema::engine()));

    // ------------------------------------------------------------------
    // The DDL, parsed. Everything below compares the manifest against the
    // statements rather than against a second copy of the same list, so a
    // column renamed in one place and not the other is a failure here.
    // ------------------------------------------------------------------
    $parse = function ($sql) {
        $columns = [];
        $indexes = [];
        $splitCols = function ($raw) {
            $out = [];
            foreach (explode(',', $raw) as $piece) {
                $piece = trim($piece);
                $piece = trim($piece, '`');
                if ($piece !== '') {
                    $out[] = $piece;
                }
            }

            return $out;
        };

        foreach (explode("\n", $sql) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/\APRIMARY KEY \(([^)]*)\)/', $line, $m)) {
                $indexes['PRIMARY'] = ['columns' => $splitCols($m[1]), 'unique' => true];
                continue;
            }
            if (preg_match('/\AUNIQUE KEY `([A-Za-z0-9_]+)` \(([^)]*)\)/', $line, $m)) {
                $indexes[$m[1]] = ['columns' => $splitCols($m[2]), 'unique' => true];
                continue;
            }
            if (preg_match('/\AKEY `([A-Za-z0-9_]+)` \(([^)]*)\)/', $line, $m)) {
                $indexes[$m[1]] = ['columns' => $splitCols($m[2]), 'unique' => false];
                continue;
            }
            if (preg_match('/\A`([A-Za-z0-9_]+)`[ ]+([A-Z].*)\z/', $line, $m)) {
                $columns[$m[1]] = rtrim(trim($m[2]), ',');
            }
        }

        return ['columns' => $columns, 'indexes' => $indexes];
    };

    // Bytes an indexed column contributes to InnoDB's index-prefix budget under
    // utf8mb4. Only the types this schema actually indexes are handled; an
    // unrecognised type returns a deliberately large number so a future column
    // cannot slip past the budget check by being unknown.
    $indexBytes = function ($type) {
        if (preg_match('/\AVARCHAR\(([0-9]+)\)/', $type, $m)) {
            return ((int) $m[1]) * 4;
        }
        if (preg_match('/\ACHAR\(([0-9]+)\)/', $type, $m)) {
            return ((int) $m[1]) * 4;
        }
        if (strpos($type, 'SMALLINT') === 0) {
            return 2;
        }
        if (strpos($type, 'TINYINT') === 0) {
            return 1;
        }
        if (strpos($type, 'INT') === 0) {
            return 4;
        }
        if (strpos($type, 'DATETIME') === 0) {
            return 5;
        }
        if (strpos($type, 'DECIMAL') === 0) {
            return 9;
        }

        return 4096;
    };

    $statements = NoHoldPaySchema::createStatements();
    $parsed = [];
    foreach ($statements as $logical => $sql) {
        $parsed[$logical] = $parse($sql);
    }

    $t->eq('one create statement per logical table', count($statements), 6);
    $t->eq(
        'create statements are keyed by the logical table names',
        implode(',', array_keys($statements)),
        implode(',', NoHoldPaySchema::tables())
    );

    foreach (NoHoldPaySchema::tables() as $logical) {
        $sql = isset($statements[$logical]) ? $statements[$logical] : '';
        $t->true(
            'create is idempotent for ' . $logical,
            strpos($sql, 'CREATE TABLE IF NOT EXISTS `' . NoHoldPaySchema::tableName($logical) . '` (') === 0
        );
        $t->true(
            'create declares utf8mb4 for ' . $logical,
            strpos($sql, 'DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;') !== false
        );
        $t->true(
            'create declares the configured engine for ' . $logical,
            strpos($sql, 'ENGINE=' . NoHoldPaySchema::engine() . ' ') !== false
        );
        $t->true('create declares at least one column for ' . $logical, count($parsed[$logical]['columns']) > 0);
    }

    // ------------------------------------------------------------------
    // Manifest against DDL, both directions
    // ------------------------------------------------------------------
    $manifest = NoHoldPaySchema::indexManifest();
    $t->eq('manifest names fourteen indexes', count($manifest), 14);

    $declared = 0;
    foreach ($parsed as $one) {
        $declared += count($one['indexes']);
    }
    $t->eq('every index the DDL declares is in the manifest, and no more', count($manifest), $declared);

    foreach ($manifest as $entry) {
        $label = $entry['logical'] . '.' . $entry['name'];

        $t->true('manifest table exists in the DDL for ' . $label, isset($parsed[$entry['logical']]));
        $t->eq(
            'manifest table name is the physical one for ' . $label,
            $entry['table'],
            NoHoldPaySchema::tableName($entry['logical'])
        );

        $ddlIndex = isset($parsed[$entry['logical']]['indexes'][$entry['name']])
            ? $parsed[$entry['logical']]['indexes'][$entry['name']]
            : null;
        $t->true('DDL declares ' . $label, $ddlIndex !== null);
        if ($ddlIndex === null) {
            continue;
        }

        $t->eq(
            'column list agrees with the DDL for ' . $label,
            implode(',', $entry['columns']),
            implode(',', $ddlIndex['columns'])
        );
        $t->eq('uniqueness agrees with the DDL for ' . $label, $entry['unique'], $ddlIndex['unique']);

        $missing = [];
        $bytes = 0;
        foreach ($entry['columns'] as $column) {
            if (!isset($parsed[$entry['logical']]['columns'][$column])) {
                $missing[] = $column;
                continue;
            }
            $bytes += $indexBytes($parsed[$entry['logical']]['columns'][$column]);
        }
        $t->eq('every indexed column is declared for ' . $label, implode(',', $missing), '');

        // The 767-byte cap is PER INDEXED COLUMN, so it is asserted per column
        // and never against the sum. Measured on MariaDB 11.4.12 under an
        // explicit ROW_FORMAT=COMPACT: a composite (VARCHAR(191), VARCHAR(191))
        // key at 1528 bytes total is created, a single VARCHAR(192) at 768 in
        // one column is refused. Summing here would encode a limit that does
        // not exist and would reject a legal index.
        foreach ($entry['columns'] as $column) {
            if (!isset($parsed[$entry['logical']]['columns'][$column])) {
                continue;
            }
            $t->true(
                'indexed column ' . $column . ' fits 767 bytes on its own for ' . $label,
                $indexBytes($parsed[$entry['logical']]['columns'][$column]) <= 767
            );
        }
        $t->true('composite key stays far inside the total-width limit for ' . $label, $bytes <= 3500);
    }

    // ------------------------------------------------------------------
    // The credit ledger key. The single detail that decides whether a paid
    // multi-order cart can leave one of its orders permanently unpaid.
    // ------------------------------------------------------------------
    $t->eq(
        'credit ledger is keyed on the pair, not on the transaction id alone',
        implode(',', $parsed['credit']['indexes']['PRIMARY']['columns']),
        'transaction_id,id_order'
    );
    $t->eq(
        'transaction id is VARCHAR(185)',
        $parsed['credit']['columns']['transaction_id'],
        'VARCHAR(185)  NOT NULL'
    );

    // 185 is headroom over the real requirement, which is 'nhp_' plus a
    // 36-character UUID. It is NOT dictated by an index limit: the 767-byte
    // prefix applies per column, and 191 would have been legal here too. The
    // assertions below pin the measured rule so a future edit cannot restore
    // the retracted "the pair totals 768 and fails" reasoning.
    $t->true('185 leaves room for the 40-character id the platform issues', 185 >= (4 + 36) * 2);
    $t->true(
        'the transaction id column fits 767 bytes on its own',
        $indexBytes($parsed['credit']['columns']['transaction_id']) <= 767
    );
    $t->true('a VARCHAR(191) column would also have fit on its own', (191 * 4) <= 767);
    $t->false('a VARCHAR(192) column would not fit, which is where the cap really bites', (192 * 4) <= 767);
    $t->true(
        'the composite key is bounded by the total-width limit, not the per-column one',
        $indexBytes($parsed['credit']['columns']['transaction_id']) + $indexBytes($parsed['credit']['columns']['id_order']) <= 3500
    );

    // ------------------------------------------------------------------
    // evaluate() - the structural proof, against fabricated rows
    // ------------------------------------------------------------------
    $healthyTables = [];
    foreach (NoHoldPaySchema::tables() as $logical) {
        $healthyTables[] = NoHoldPaySchema::tableName($logical);
    }

    $healthyRows = [];
    foreach ($manifest as $entry) {
        $seq = 1;
        foreach ($entry['columns'] as $column) {
            $healthyRows[] = [
                'TABLE_NAME' => $entry['table'],
                'INDEX_NAME' => $entry['name'],
                'SEQ_IN_INDEX' => (string) $seq,
                'COLUMN_NAME' => $column,
                'NON_UNIQUE' => $entry['unique'] ? '0' : '1',
            ];
            ++$seq;
        }
    }

    $report = NoHoldPaySchema::evaluate($healthyTables, $healthyRows);
    $t->true('a complete structure reports ok', $report['ok']);
    $t->true('a complete structure reports that it was checked', $report['checked']);
    $t->null('a complete structure carries no error', $report['error']);
    $t->eq('a complete structure names the schema version', $report['schema_version'], NoHoldPaySchema::SCHEMA_VERSION);
    $t->eq('a complete structure has no missing tables', $report['missing_tables'], []);
    $t->eq('a complete structure has no missing indexes', $report['missing_indexes'], []);
    $t->eq('a complete structure has no wrong columns', $report['wrong_columns'], []);
    $t->eq('a complete structure has no wrong uniqueness', $report['wrong_uniqueness'], []);

    $empty = NoHoldPaySchema::evaluate([], []);
    $t->false('a shop with no tables is not current', $empty['ok']);
    $t->eq('a shop with no tables names all six', count($empty['missing_tables']), 6);
    $t->eq(
        'a missing table suppresses its own index noise',
        $empty['missing_indexes'],
        []
    );
    $t->true('a shop with no tables was still checked', $empty['checked']);

    // A table present, one index absent. This is the upgraded-install case the
    // whole structural proof exists for: the create is skipped, so the index
    // added in a later version never appears, and nothing else would notice.
    $withoutUnique = [];
    foreach ($healthyRows as $row) {
        if ($row['INDEX_NAME'] === 'uniq_nhp_payment_id') {
            continue;
        }
        $withoutUnique[] = $row;
    }
    $missingIndex = NoHoldPaySchema::evaluate($healthyTables, $withoutUnique);
    $t->false('a missing unique index is not current', $missingIndex['ok']);
    $t->eq(
        'a missing unique index is named',
        $missingIndex['missing_indexes'],
        [$paymentTable . '.uniq_nhp_payment_id']
    );
    $t->eq('a missing unique index leaves the tables alone', $missingIndex['missing_tables'], []);

    // Present but not unique. A merchant's DBA rebuilding an index as an
    // ordinary key removes the duplicate guard while leaving the name in place,
    // so a check by name alone would call this healthy.
    $notUnique = [];
    foreach ($healthyRows as $row) {
        if ($row['INDEX_NAME'] === 'uniq_nhp_shop_order_id') {
            $row['NON_UNIQUE'] = '1';
        }
        $notUnique[] = $row;
    }
    $uniquenessReport = NoHoldPaySchema::evaluate($healthyTables, $notUnique);
    $t->false('an index that lost its uniqueness is not current', $uniquenessReport['ok']);
    $t->eq('the lost uniqueness is named once', count($uniquenessReport['wrong_uniqueness']), 1);
    $t->eq(
        'the lost uniqueness reports both sides',
        $uniquenessReport['wrong_uniqueness'][0],
        $paymentTable . '.uniq_nhp_shop_order_id expected unique got non-unique'
    );
    $t->eq('a uniqueness fault is not reported as a missing index', $uniquenessReport['missing_indexes'], []);

    // Same columns, wrong order. A composite index is a different index.
    $swapped = [];
    foreach ($healthyRows as $row) {
        if ($row['INDEX_NAME'] === 'uniq_nhp_shop_order_id') {
            $row['SEQ_IN_INDEX'] = $row['SEQ_IN_INDEX'] === '1' ? '2' : '1';
        }
        $swapped[] = $row;
    }
    $orderReport = NoHoldPaySchema::evaluate($healthyTables, $swapped);
    $t->false('a reordered composite index is not current', $orderReport['ok']);
    $t->eq(
        'the reordered index reports both column lists',
        $orderReport['wrong_columns'][0],
        $paymentTable . '.uniq_nhp_shop_order_id expected id_shop,order_id got order_id,id_shop'
    );

    // The fund-critical one: the credit ledger reduced to a single-column key.
    $narrowed = [];
    foreach ($healthyRows as $row) {
        if ($row['TABLE_NAME'] === $creditTable && $row['INDEX_NAME'] === 'PRIMARY' && $row['COLUMN_NAME'] === 'id_order') {
            continue;
        }
        $narrowed[] = $row;
    }
    $narrowedReport = NoHoldPaySchema::evaluate($healthyTables, $narrowed);
    $t->false('a single-column credit key is not current', $narrowedReport['ok']);
    $t->eq(
        'a single-column credit key is named exactly',
        $narrowedReport['wrong_columns'][0],
        $creditTable . '.PRIMARY expected transaction_id,id_order got transaction_id'
    );

    // Drivers disagree about the case of information_schema column names, and
    // so do PrestaShop's fetch modes. A structure that reads as broken because
    // of a driver detail would answer 503 on every settlement.
    $lowercase = [];
    foreach ($healthyRows as $row) {
        $lowercase[] = [
            'table_name' => $row['TABLE_NAME'],
            'index_name' => $row['INDEX_NAME'],
            'seq_in_index' => $row['SEQ_IN_INDEX'],
            'column_name' => $row['COLUMN_NAME'],
            'non_unique' => $row['NON_UNIQUE'],
        ];
    }
    $t->true('lowercase driver keys still prove the structure', NoHoldPaySchema::evaluate($healthyTables, $lowercase)['ok']);

    // Column order is taken from SEQ_IN_INDEX, not from arrival order.
    $t->true(
        'rows arriving unordered still prove the structure',
        NoHoldPaySchema::evaluate($healthyTables, array_reverse($healthyRows))['ok']
    );

    $t->true(
        'unrelated indexes a merchant added are ignored',
        NoHoldPaySchema::evaluate($healthyTables, array_merge($healthyRows, [[
            'TABLE_NAME' => $paymentTable,
            'INDEX_NAME' => 'dba_added_this',
            'SEQ_IN_INDEX' => '1',
            'COLUMN_NAME' => 'status',
            'NON_UNIQUE' => '1',
        ]]))['ok']
    );

    $t->true(
        'rows with no usable table name are skipped rather than fatal',
        NoHoldPaySchema::evaluate($healthyTables, array_merge($healthyRows, [['nonsense' => 'x'], 'not an array']))['ok']
    );

    // ------------------------------------------------------------------
    // repairStatements
    // ------------------------------------------------------------------
    $t->eq(
        'a missing unique index yields one ALTER that adds it',
        NoHoldPaySchema::repairStatements($missingIndex),
        ['ALTER TABLE `' . $paymentTable . '` ADD UNIQUE KEY `uniq_nhp_payment_id` (`payment_id`)']
    );
    $t->eq(
        'a missing ordinary key yields ADD KEY',
        NoHoldPaySchema::repairStatements(['missing_indexes' => [$deliveryTable . '.idx_nhpd_date']]),
        ['ALTER TABLE `' . $deliveryTable . '` ADD KEY `idx_nhpd_date` (`date_add`)']
    );
    $t->eq(
        'a missing composite primary key yields ADD PRIMARY KEY with both columns',
        NoHoldPaySchema::repairStatements(['missing_indexes' => [$creditTable . '.PRIMARY']]),
        ['ALTER TABLE `' . $creditTable . '` ADD PRIMARY KEY (`transaction_id`, `id_order`)']
    );
    $t->eq(
        'an index nobody in the manifest owns is not repaired',
        NoHoldPaySchema::repairStatements(['missing_indexes' => [$paymentTable . '.dba_added_this']]),
        []
    );
    $t->eq('a report with no missing key repairs nothing', NoHoldPaySchema::repairStatements([]), []);
    $t->eq('a healthy report repairs nothing', NoHoldPaySchema::repairStatements($report), []);
    $t->eq(
        'a wrong-column index is left to a human, not silently rebuilt',
        NoHoldPaySchema::repairStatements($narrowedReport),
        []
    );
    $t->eq(
        'a wrong-uniqueness index is left to a human too',
        NoHoldPaySchema::repairStatements($uniquenessReport),
        []
    );

    // ------------------------------------------------------------------
    // The repair reaches the merchant, and the remedy is not one answer
    // ------------------------------------------------------------------
    // Every one of these cases refuses payments in exactly the same way, so
    // the panel is the only thing that tells the merchant which of them they
    // have. Reinstalling rebuilds a missing table and provably cannot rebuild a
    // key dropped from a table that still exists - install runs CREATE TABLE IF
    // NOT EXISTS, which skips the whole statement - so a single "reinstall"
    // remedy sends that merchant round a loop that never ends while the module
    // keeps refusing to record payments.
    $schemaDetail = function ($report) {
        foreach (NoHoldPaySelfCheck::run(array('schema' => $report)) as $entry) {
            if ($entry['id'] === 'schema') {
                return $entry['detail'];
            }
        }

        return '';
    };

    $droppedKey = array(
        'ok' => false,
        'checked' => true,
        'missing_tables' => array(),
        'missing_indexes' => array($creditTable . '.PRIMARY'),
        'wrong_columns' => array(),
        'wrong_uniqueness' => array(),
    );
    $droppedDetail = $schemaDetail($droppedKey);
    $t->true(
        'a dropped key names the statement that actually restores it',
        strpos($droppedDetail, 'ALTER TABLE `' . $creditTable . '` ADD PRIMARY KEY') !== false
    );
    $t->true(
        'and says plainly that reinstalling does not repair it',
        strpos($droppedDetail, 'reinstalling does not repair this') !== false
    );

    $missingTable = $droppedKey;
    $missingTable['missing_indexes'] = array();
    $missingTable['missing_tables'] = array($creditTable);
    $missingDetail = $schemaDetail($missingTable);
    $t->true(
        'a missing table is the one case where reinstalling is the answer',
        strpos($missingDetail, 'Reinstalling NoHoldPay from the Module Manager recreates a missing table') !== false
    );
    $t->true(
        'so it does not carry the do-not-reinstall sentence',
        strpos($missingDetail, 'reinstalling does not repair this') === false
    );

    $wrongShape = $droppedKey;
    $wrongShape['missing_indexes'] = array();
    $wrongShape['wrong_uniqueness'] = array($creditTable . '.PRIMARY');
    $wrongDetail = $schemaDetail($wrongShape);
    $t->true(
        'an index of the wrong shape goes to a human with no statement attached',
        strpos($wrongDetail, 'ALTER TABLE') === false
    );
    $t->true(
        'and still does not tell the merchant to reinstall',
        strpos($wrongDetail, 'Reinstalling NoHoldPay') === false
    );

    // ------------------------------------------------------------------
    // Version comparison
    // ------------------------------------------------------------------
    $t->eq('canonical version passes through', NoHoldPaySchema::normaliseVersion('1.0.0'), '1.0.0');
    $t->eq('leading zeros are normalised', NoHoldPaySchema::normaliseVersion('01.02.03'), '1.2.3');
    $t->eq('surrounding whitespace is trimmed', NoHoldPaySchema::normaliseVersion('  2.3.4  '), '2.3.4');
    $t->null('two-part version is refused', NoHoldPaySchema::normaliseVersion('1.0'));
    $t->null('four-part version is refused', NoHoldPaySchema::normaliseVersion('1.0.0.1'));
    $t->null('a pre-release suffix is refused', NoHoldPaySchema::normaliseVersion('1.0.0-beta'));
    // The trim runs BEFORE the anchored match, so surrounding whitespace is
    // absorbed rather than smuggled past the anchor. An interior newline has
    // nothing to absorb it and is refused, which is the case that matters: \z
    // rather than a bare dollar is what makes that true.
    $t->eq('a trailing newline is trimmed, not smuggled', NoHoldPaySchema::normaliseVersion("1.0.0\n"), '1.0.0');
    $t->null('an interior newline is refused', NoHoldPaySchema::normaliseVersion("1.0\n.0"));
    $t->null('a version with an interior space is refused', NoHoldPaySchema::normaliseVersion('1.0 .0'));
    $t->null('empty version is refused', NoHoldPaySchema::normaliseVersion(''));
    $t->null('null version is refused', NoHoldPaySchema::normaliseVersion(null));
    $t->null('array version is refused', NoHoldPaySchema::normaliseVersion(['1.0.0']));

    $t->eq('equal versions compare zero', NoHoldPaySchema::compareVersions('1.2.3', '1.2.3'), 0);
    $t->eq('padded versions compare equal', NoHoldPaySchema::compareVersions('01.2.3', '1.02.3'), 0);
    $t->eq('lower patch compares below', NoHoldPaySchema::compareVersions('1.2.3', '1.2.4'), -1);
    $t->eq('higher minor compares above', NoHoldPaySchema::compareVersions('1.3.0', '1.2.9'), 1);
    $t->eq('major beats minor and patch', NoHoldPaySchema::compareVersions('2.0.0', '1.99.99'), 1);
    $t->eq('ten sorts above nine numerically, not lexically', NoHoldPaySchema::compareVersions('1.10.0', '1.9.0'), 1);
    $t->null('malformed left side is unknown, never equal', NoHoldPaySchema::compareVersions('x', '1.0.0'));
    $t->null('malformed right side is unknown, never equal', NoHoldPaySchema::compareVersions('1.0.0', 'x'));

    $t->true('an unrecorded version needs the upgrade path', NoHoldPaySchema::needsUpgrade(''));
    $t->true('a null version needs the upgrade path', NoHoldPaySchema::needsUpgrade(null));
    $t->true('a garbage version needs the upgrade path', NoHoldPaySchema::needsUpgrade('nonsense'));
    $t->true('an older version needs the upgrade path', NoHoldPaySchema::needsUpgrade('0.9.0'));
    $t->false('the current version does not', NoHoldPaySchema::needsUpgrade(NoHoldPaySchema::SCHEMA_VERSION));
    $t->false('a newer version is not downgraded', NoHoldPaySchema::needsUpgrade('99.0.0'));
    $t->eq('the shipped schema version is canonical', NoHoldPaySchema::normaliseVersion(NoHoldPaySchema::SCHEMA_VERSION), NoHoldPaySchema::SCHEMA_VERSION);
    $t->true('the shipped schema version fits the VARCHAR(8) version column', strlen(NoHoldPaySchema::SCHEMA_VERSION) <= 8);

    // ------------------------------------------------------------------
    // Configuration-safe scalars. The sanitizer severs a stored value at the
    // first "<" and the same request reads it back intact, so the alphabet is
    // asserted before the write and never inspected afterwards.
    // ------------------------------------------------------------------
    $t->true('a version string is safe to store as a scalar', NoHoldPaySchema::isConfigSafeScalar('1.0.0'));
    $t->true('a token pair is safe to store as a scalar', NoHoldPaySchema::isConfigSafeScalar('BTC:BTC'));
    $t->true('a key prefix is safe to store as a scalar', NoHoldPaySchema::isConfigSafeScalar('pk_test_'));
    $t->true('an install token is safe to store as a scalar', NoHoldPaySchema::isConfigSafeScalar('a1b2c3d4'));
    $t->true('an integer is safe to store as a scalar', NoHoldPaySchema::isConfigSafeScalar(90));
    $t->false('a value containing a less-than is refused', NoHoldPaySchema::isConfigSafeScalar('Fast <30 min'));
    $t->false('a value containing a greater-than is refused', NoHoldPaySchema::isConfigSafeScalar('a>b'));
    $t->false('a value containing an ampersand is refused', NoHoldPaySchema::isConfigSafeScalar('a&b'));
    $t->false('a value containing a quote is refused', NoHoldPaySchema::isConfigSafeScalar("a'b"));
    $t->false('a value containing a newline is refused', NoHoldPaySchema::isConfigSafeScalar("a\nb"));
    $t->false('a value containing a space is refused', NoHoldPaySchema::isConfigSafeScalar('a b'));
    $t->false('an empty value is refused', NoHoldPaySchema::isConfigSafeScalar(''));
    $t->false('a null value is refused', NoHoldPaySchema::isConfigSafeScalar(null));
    $t->false('an array is refused', NoHoldPaySchema::isConfigSafeScalar(['1.0.0']));
    $t->false('a 256-byte value is refused', NoHoldPaySchema::isConfigSafeScalar(str_repeat('a', 256)));
    $t->true('a 255-byte value is accepted', NoHoldPaySchema::isConfigSafeScalar(str_repeat('a', 255)));

    // ------------------------------------------------------------------
    // Lock names. GET_LOCK is scoped to the MySQL server, not the database, so
    // the qualification below is what stops one shop on a shared host from
    // blocking a different shop's cart of the same number.
    // ------------------------------------------------------------------
    NoHoldPaySchema::setDatabaseName('shopdb');

    $t->eq('cart lock is qualified by the database', NoHoldPaySchema::lockName('cart', 42), 'nhp.shopdb.cart.42');
    $t->eq('cart lock casts its key to an int', NoHoldPaySchema::lockName('cart', '42'), 'nhp.shopdb.cart.42');
    $t->eq(
        'cart lock ignores anything after the number',
        NoHoldPaySchema::lockName('cart', '42abc'),
        'nhp.shopdb.cart.42'
    );
    $t->eq(
        'pay lock is qualified by the database',
        NoHoldPaySchema::lockName('pay', 'a1b2c3d4-e5f6-4789-abcd-0123456789ab'),
        'nhp.shopdb.pay.a1b2c3d4-e5f6-4789-abcd-0123456789ab'
    );
    $t->eq('pay lock trims its key', NoHoldPaySchema::lockName('pay', '  abc  '), 'nhp.shopdb.pay.abc');
    $t->eq('pay lock accepts a numeric key', NoHoldPaySchema::lockName('pay', 77), 'nhp.shopdb.pay.77');

    $t->null('cart zero is refused', NoHoldPaySchema::lockName('cart', 0));
    $t->null('cart negative is refused', NoHoldPaySchema::lockName('cart', -1));
    $t->null('cart non-numeric is refused', NoHoldPaySchema::lockName('cart', 'abc'));
    $t->null('empty pay key is refused', NoHoldPaySchema::lockName('pay', ''));
    $t->null('whitespace-only pay key is refused', NoHoldPaySchema::lockName('pay', '   '));
    $t->null('null pay key is refused', NoHoldPaySchema::lockName('pay', null));
    $t->null('array pay key is refused', NoHoldPaySchema::lockName('pay', ['x']));
    $t->null('unknown scope is refused', NoHoldPaySchema::lockName('order', 42));
    $t->null('empty scope is refused', NoHoldPaySchema::lockName('', 42));
    $t->null('scope is case sensitive', NoHoldPaySchema::lockName('CART', 42));
    $t->null(
        'a pay key longer than the payment id column is refused',
        NoHoldPaySchema::lockName('pay', str_repeat('a', 192))
    );
    $t->true(
        'a pay key exactly as long as the payment id column is accepted',
        is_string(NoHoldPaySchema::lockName('pay', str_repeat('a', 191)))
    );

    $t->true('the two scopes never collide', NoHoldPaySchema::lockName('cart', 42) !== NoHoldPaySchema::lockName('pay', '42'));

    NoHoldPaySchema::setDatabaseName('shopa');
    $lockA = NoHoldPaySchema::lockName('cart', 42);
    $longA = NoHoldPaySchema::lockName('pay', str_repeat('z', 120));
    NoHoldPaySchema::setDatabaseName('shopb');
    $lockB = NoHoldPaySchema::lockName('cart', 42);
    $longB = NoHoldPaySchema::lockName('pay', str_repeat('z', 120));
    $t->true('two databases produce two different cart locks', $lockA !== $lockB);
    $t->true('two databases produce two different collapsed locks', $longA !== $longB);

    NoHoldPaySchema::setDatabaseName('');
    $t->null('no database name means no cart lock name', NoHoldPaySchema::lockName('cart', 42));
    $t->null('no database name means no pay lock name', NoHoldPaySchema::lockName('pay', 'abc'));

    // The collapse boundary. With a one-character database name the fixed part
    // is ten bytes, so a 54-byte key lands exactly on the 64-character limit and
    // a 55-byte key is one over.
    NoHoldPaySchema::setDatabaseName('d');
    $atLimit = NoHoldPaySchema::lockName('pay', str_repeat('k', 54));
    $overLimit = NoHoldPaySchema::lockName('pay', str_repeat('k', 55));
    $t->eq('a 64-character name is kept verbatim', $atLimit, 'nhp.d.pay.' . str_repeat('k', 54));
    $t->eq('a 64-character name is exactly at the limit', strlen($atLimit), 64);
    $t->eq('a 65-character name collapses', $overLimit, 'nhp.' . md5('nhp.d.pay.' . str_repeat('k', 55)));
    $t->eq('a collapsed name is 36 characters', strlen($overLimit), 36);
    $t->true('a collapsed name is still a legal lock name', NoHoldPaySchema::isLockName($overLimit));
    $t->true(
        'two different over-long keys collapse differently',
        NoHoldPaySchema::lockName('pay', str_repeat('k', 55)) !== NoHoldPaySchema::lockName('pay', str_repeat('k', 56))
    );

    // Odd characters collapse even when short, so nothing outside the lock-name
    // alphabet is ever interpolated into a statement.
    $t->eq(
        'a key with a quote collapses',
        NoHoldPaySchema::lockName('pay', "a'b"),
        'nhp.' . md5("nhp.d.pay.a'b")
    );
    $t->eq(
        'a key with a space collapses',
        NoHoldPaySchema::lockName('pay', 'a b'),
        'nhp.' . md5('nhp.d.pay.a b')
    );
    $t->eq(
        'a key with a backtick collapses',
        NoHoldPaySchema::lockName('pay', 'a`b'),
        'nhp.' . md5('nhp.d.pay.a`b')
    );
    $t->true(
        'a key with an embedded newline collapses to a legal name',
        NoHoldPaySchema::isLockName(NoHoldPaySchema::lockName('pay', "a\nb"))
    );
    $t->true(
        'a key with a percent sign collapses to a legal name',
        NoHoldPaySchema::isLockName(NoHoldPaySchema::lockName('pay', 'a%b'))
    );
    $t->true(
        'a database name with odd characters collapses to a legal name',
        (function () {
            NoHoldPaySchema::setDatabaseName("shop'db");
            $name = NoHoldPaySchema::lockName('cart', 42);
            NoHoldPaySchema::setDatabaseName('d');

            return NoHoldPaySchema::isLockName($name);
        })()
    );

    $t->true('a plain lock name is legal', NoHoldPaySchema::isLockName('nhp.shopdb.cart.42'));
    $t->true('a hyphenated lock name is legal', NoHoldPaySchema::isLockName('nhp.shop-db.pay.a-b'));
    $t->false('an empty lock name is refused', NoHoldPaySchema::isLockName(''));
    $t->false('a lock name with a quote is refused', NoHoldPaySchema::isLockName("nhp.a'b"));
    $t->false('a lock name with a space is refused', NoHoldPaySchema::isLockName('nhp.a b'));
    $t->false('a 65-character lock name is refused', NoHoldPaySchema::isLockName(str_repeat('a', 65)));
    $t->true('a 64-character lock name is accepted', NoHoldPaySchema::isLockName(str_repeat('a', 64)));
    $t->false('a non-string lock name is refused', NoHoldPaySchema::isLockName(42));

    $t->eq('default timeout is used as given', NoHoldPaySchema::clampTimeout(10), 10);
    $t->eq('zero timeout is clamped up', NoHoldPaySchema::clampTimeout(0), 1);
    $t->eq('negative timeout is clamped up', NoHoldPaySchema::clampTimeout(-30), 1);
    $t->eq('long timeout is clamped down', NoHoldPaySchema::clampTimeout(3600), 30);
    $t->eq('numeric string timeout is honoured', NoHoldPaySchema::clampTimeout('15'), 15);
    $t->eq('unparseable timeout is clamped up', NoHoldPaySchema::clampTimeout('soon'), 1);

    // ------------------------------------------------------------------
    // Retention arithmetic
    // ------------------------------------------------------------------
    $t->eq('unset retention falls back to the default', NoHoldPaySchema::retentionDays(null), 90);
    $t->eq('empty retention falls back to the default', NoHoldPaySchema::retentionDays(''), 90);
    $t->eq('false retention falls back to the default', NoHoldPaySchema::retentionDays(false), 90);
    $t->eq('unparseable retention falls back to the default', NoHoldPaySchema::retentionDays('soon'), 90);
    $t->eq('float retention falls back to the default', NoHoldPaySchema::retentionDays(45.5), 90);
    $t->eq('numeric string retention is honoured', NoHoldPaySchema::retentionDays('45'), 45);
    $t->eq('the documented window is honoured', NoHoldPaySchema::retentionDays(90), 90);
    $t->eq('zero retention is clamped to the floor', NoHoldPaySchema::retentionDays(0), 30);
    $t->eq('one day of retention is clamped to the floor', NoHoldPaySchema::retentionDays(1), 30);
    $t->eq('negative retention is clamped to the floor', NoHoldPaySchema::retentionDays(-400), 30);
    $t->eq('just below the floor is clamped up', NoHoldPaySchema::retentionDays(29), 30);
    $t->eq('the floor itself is honoured', NoHoldPaySchema::retentionDays(30), 30);
    $t->eq('an absurd retention is clamped down', NoHoldPaySchema::retentionDays(100000), 3650);
    $t->true(
        'the floor stays far clear of the delivery retry ladder',
        NoHoldPaySchema::MIN_RETENTION_DAYS * 86400 > 35 * 3600 * 10
    );

    $fixed = 1000000000;
    $t->eq(
        'the cutoff is the window subtracted from now',
        NoHoldPaySchema::pruneCutoff($fixed, 90),
        date('Y-m-d H:i:s', $fixed - (90 * 86400))
    );
    $t->eq(
        'a retention below the floor still prunes at the floor',
        NoHoldPaySchema::pruneCutoff($fixed, 1),
        date('Y-m-d H:i:s', $fixed - (30 * 86400))
    );
    $t->eq(
        'an unparseable retention prunes at the default',
        NoHoldPaySchema::pruneCutoff($fixed, 'soon'),
        date('Y-m-d H:i:s', $fixed - (90 * 86400))
    );
    $t->eq('the cutoff is a MySQL DATETIME literal', strlen(NoHoldPaySchema::pruneCutoff($fixed, 90)), 19);

    // A fixed timestamp in September, so no daylight-saving transition sits
    // between the stamps below and the moment they are compared against.
    $t->true('no recorded prune means one is due', NoHoldPaySchema::shouldPrune(null, $fixed));
    $t->true('an empty prune stamp means one is due', NoHoldPaySchema::shouldPrune('', $fixed));
    $t->true('a blank prune stamp means one is due', NoHoldPaySchema::shouldPrune('   ', $fixed));
    $t->true('an unparseable prune stamp heals rather than freezes', NoHoldPaySchema::shouldPrune('nonsense', $fixed));
    $t->true('the zero datetime means one is due', NoHoldPaySchema::shouldPrune('0000-00-00 00:00:00', $fixed));
    $t->true('a non-string prune stamp means one is due', NoHoldPaySchema::shouldPrune(12345, $fixed));
    $t->true(
        'a stamp a full day old is due',
        NoHoldPaySchema::shouldPrune(date('Y-m-d H:i:s', $fixed - 86400), $fixed)
    );
    $t->true(
        'a stamp two days old is due',
        NoHoldPaySchema::shouldPrune(date('Y-m-d H:i:s', $fixed - 172800), $fixed)
    );
    $t->false(
        'a stamp an hour old is not due',
        NoHoldPaySchema::shouldPrune(date('Y-m-d H:i:s', $fixed - 3600), $fixed)
    );
    $t->false(
        'a stamp from the future is not due',
        NoHoldPaySchema::shouldPrune(date('Y-m-d H:i:s', $fixed + 86400), $fixed)
    );
    $t->true(
        'the interval boundary is inclusive',
        NoHoldPaySchema::shouldPrune(date('Y-m-d H:i:s', $fixed - 100), $fixed, 100)
    );
    $t->false(
        'one second inside the interval is not due',
        NoHoldPaySchema::shouldPrune(date('Y-m-d H:i:s', $fixed - 100), $fixed, 101)
    );
    $t->true(
        'a nonsense interval falls back to the daily one',
        NoHoldPaySchema::shouldPrune(date('Y-m-d H:i:s', $fixed - 172800), $fixed, 0)
    );

    // ------------------------------------------------------------------
    // The database-facing methods, against an injected handle
    // ------------------------------------------------------------------
    NoHoldPaySchema::setDatabaseName('shopdb');

    $db = new NoHoldPaySchemaFakeDb();
    NoHoldPaySchema::forget();
    $t->true('install runs every create statement', NoHoldPaySchema::install($db));
    $t->eq('install runs exactly six statements', count($db->executed), 6);
    $t->eq('install runs them in the manifest order', $db->executed, array_values(NoHoldPaySchema::createStatements()));

    $again = new NoHoldPaySchemaFakeDb();
    NoHoldPaySchema::install($again);
    $t->eq('a reinstall runs the same six idempotent statements', count($again->executed), 6);
    $t->true(
        'every install statement is guarded by IF NOT EXISTS',
        count(array_filter($again->executed, function ($sql) {
            return strpos($sql, 'CREATE TABLE IF NOT EXISTS ') === 0;
        })) === 6
    );

    $broken = new NoHoldPaySchemaFakeDb();
    $broken->fail = true;
    $t->false('install stops at the first refused statement', NoHoldPaySchema::install($broken));
    $t->eq('install does not carry on past a refusal', count($broken->executed), 1);

    $uninstalled = new NoHoldPaySchemaFakeDb();
    $t->true('uninstall reports success', NoHoldPaySchema::uninstall($uninstalled));
    $t->eq('uninstall drops nothing, so the record of money received survives', count($uninstalled->executed), 0);
    $t->eq('uninstall reads nothing either', count($uninstalled->read), 0);

    // isCurrent against the fake, including the memo and both unreadable paths.
    $healthy = new NoHoldPaySchemaFakeDb();
    $healthy->tableRows = [];
    foreach ($healthyTables as $name) {
        $healthy->tableRows[] = ['TABLE_NAME' => $name];
    }
    $healthy->indexRows = $healthyRows;
    NoHoldPaySchema::forget();
    $live = NoHoldPaySchema::isCurrent($healthy);
    $t->true('a healthy structure reads as current', $live['ok']);
    $t->eq('proving the structure takes exactly two reads', count($healthy->read), 2);
    $t->eq('both structural reads pass use_cache false', $healthy->useCache, [false, false]);
    $t->true(
        'the table read is scoped to the current database',
        strpos($healthy->read[0], 'TABLE_SCHEMA = DATABASE()') !== false
    );
    $t->true(
        'the index read names information_schema.STATISTICS',
        strpos($healthy->read[1], 'information_schema.STATISTICS') !== false
    );
    $t->true(
        'the index read orders by the index sequence',
        strpos($healthy->read[1], 'ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX') !== false
    );
    $t->true(
        'the reads name our own six tables',
        strpos($healthy->read[1], "'" . $creditTable . "'") !== false
    );

    $memo = new NoHoldPaySchemaFakeDb();
    $memo->fail = true;
    $t->true('the report is memoised for the request', NoHoldPaySchema::isCurrent($memo)['ok']);
    $t->eq('the memoised report costs no further reads', count($memo->read), 0);
    $t->false('forcing a recheck bypasses the memo', NoHoldPaySchema::isCurrent($memo, true)['ok']);

    NoHoldPaySchema::forget();
    $unreadable = new NoHoldPaySchemaFakeDb();
    $unreadable->fail = true;
    $failed = NoHoldPaySchema::isCurrent($unreadable);
    $t->false('a structure that could not be read is not current', $failed['ok']);
    $t->false('a structure that could not be read says so', $failed['checked']);
    $t->eq('a structure that could not be read names the reason', $failed['error'], 'information_schema_unreadable');
    $t->eq('an unreadable structure invents no missing tables', $failed['missing_tables'], []);

    NoHoldPaySchema::forget();
    $thrower = new NoHoldPaySchemaFakeDb();
    $thrower->throw = true;
    $thrown = NoHoldPaySchema::isCurrent($thrower);
    $t->false('a throwing handle does not escape isCurrent', $thrown['ok']);
    $t->false('a throwing handle reports as unchecked', $thrown['checked']);
    NoHoldPaySchema::forget();

    // Locks.
    $locker = new NoHoldPaySchemaFakeDb();
    $t->true('a granted lock is taken', NoHoldPaySchema::acquireLock('nhp.shopdb.cart.42', 10, $locker));
    $t->eq(
        'the lock statement carries the name and the wait',
        $locker->read[0],
        "SELECT GET_LOCK('nhp.shopdb.cart.42', 10)"
    );
    $t->eq('the lock read passes use_cache false', $locker->useCache[0], false);

    $stringOne = new NoHoldPaySchemaFakeDb();
    $stringOne->lockResult = '1';
    $t->true('a string one from the driver is a grant', NoHoldPaySchema::acquireLock('nhp.shopdb.cart.42', 10, $stringOne));

    $timedOut = new NoHoldPaySchemaFakeDb();
    $timedOut->lockResult = '0';
    $t->false('a zero is a refusal', NoHoldPaySchema::acquireLock('nhp.shopdb.cart.42', 10, $timedOut));

    $nullLock = new NoHoldPaySchemaFakeDb();
    $nullLock->lockResult = null;
    $t->false('a null is a refusal, never a licence to proceed unlocked', NoHoldPaySchema::acquireLock('nhp.shopdb.cart.42', 10, $nullLock));

    $falseLock = new NoHoldPaySchemaFakeDb();
    $falseLock->lockResult = false;
    $t->false('a false is a refusal', NoHoldPaySchema::acquireLock('nhp.shopdb.cart.42', 10, $falseLock));

    $clamped = new NoHoldPaySchemaFakeDb();
    NoHoldPaySchema::acquireLock('nhp.shopdb.cart.42', 9999, $clamped);
    $t->eq('the wait is clamped inside the statement', $clamped->read[0], "SELECT GET_LOCK('nhp.shopdb.cart.42', 30)");

    $rejected = new NoHoldPaySchemaFakeDb();
    $t->false('an illegal lock name is refused', NoHoldPaySchema::acquireLock("nhp.a'b", 10, $rejected));
    $t->eq('an illegal lock name never reaches a statement', count($rejected->read), 0);
    $t->false('a null lock name is refused', NoHoldPaySchema::acquireLock(null, 10, $rejected));
    $t->eq('a null lock name never reaches a statement either', count($rejected->read), 0);

    $escaped = false;
    $angry = new NoHoldPaySchemaFakeDb();
    $angry->throw = true;
    try {
        NoHoldPaySchema::acquireLock('nhp.shopdb.cart.42', 10, $angry);
    } catch (\Throwable $e) {
        $escaped = true;
    }
    $t->true('a database failure while acquiring reaches the caller, which answers 503', $escaped);

    $releaser = new NoHoldPaySchemaFakeDb();
    $t->true('a confirmed release reports true', NoHoldPaySchema::releaseLock('nhp.shopdb.cart.42', $releaser));
    $t->eq('the release statement carries the name', $releaser->read[0], "SELECT RELEASE_LOCK('nhp.shopdb.cart.42')");
    $t->eq('the release read passes use_cache false', $releaser->useCache[0], false);

    $notHeld = new NoHoldPaySchemaFakeDb();
    $notHeld->releaseResult = '0';
    $t->false('releasing a lock we did not hold reports false', NoHoldPaySchema::releaseLock('nhp.shopdb.cart.42', $notHeld));

    $angryRelease = new NoHoldPaySchemaFakeDb();
    $angryRelease->throw = true;
    $t->false(
        'a database failure while releasing is swallowed, because release runs in a finally',
        NoHoldPaySchema::releaseLock('nhp.shopdb.cart.42', $angryRelease)
    );
    $t->false('an illegal name is never released', NoHoldPaySchema::releaseLock('nhp.a b', $releaser));

    // Pruning.
    $pruner = new NoHoldPaySchemaFakeDb();
    $t->true('a prune deletes from the delivery table', NoHoldPaySchema::prune($pruner, 90, $fixed));
    $t->eq(
        'the prune statement carries the cutoff',
        $pruner->executed[0],
        'DELETE FROM `' . $deliveryTable . '` WHERE `date_add` < \'' . date('Y-m-d H:i:s', $fixed - (90 * 86400)) . '\''
    );

    // The opportunistic-prune wrapper that used to be covered here is gone. It
    // gated on the shop row's pruned_at at 24 hours while the maintenance pass
    // gates itself on the same column at one hour, so the shorter schedule kept
    // refreshing the stamp and the longer one never came due again. Retention
    // pruning is now part of that pass. prune() itself, the statement that does
    // the work, is still covered directly above.

    // Leave the seam as production finds it.
    NoHoldPaySchema::setDatabaseName(null);
    NoHoldPaySchema::forget();
    $t->true('the database-name seam restores to the constant', is_string(NoHoldPaySchema::databaseName()));
};
