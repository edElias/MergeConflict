<?php
// Additive schema changes (new columns/tables) that the app needs on top of the
// base tables created by scripts/init_db.php. Runs automatically from db.php, so a
// database created before these changes keeps working without re-running init_db.
// Bump SCHEMA_VERSION whenever a change is added below.
// 8 (PLAN-03): no new change; MER-38's expected_inflows columns were added without a
// bump, so databases already at 7 never got them.

const SCHEMA_VERSION = 11;

function ensure_schema(PDO $pdo): void
{
    if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() >= SCHEMA_VERSION) {
        return;
    }

    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('users', $tables, true) || !in_array('funds', $tables, true)) {
        return; // Base tables not created yet; init_db.php calls this again after creating them.
    }

    $columns = fn(string $table) => array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name');
    $addColumns = function (string $table, array $definitions) use ($pdo, $columns): void {
        $existing = $columns($table);
        foreach ($definitions as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                $pdo->exec("ALTER TABLE $table ADD COLUMN $column $definition");
            }
        }
    };

    // MER-26: Profile & settings fields.
    $addColumns('users', [
        'first_name'  => "TEXT NOT NULL DEFAULT ''",
        'last_name'   => "TEXT NOT NULL DEFAULT ''",
        'phone'       => "TEXT NOT NULL DEFAULT ''",
        'role'        => "TEXT NOT NULL DEFAULT 'Finance Director'",
        'avatar_file' => 'TEXT',
    ]);

    // MER-26: Password reset code attempts, tracked per account (not per browser
    // session) so starting over or resending a code can't reset the limit.
    $pdo->exec('CREATE TABLE IF NOT EXISTS password_resets (
        user_id           INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
        code_sent_at      INTEGER NOT NULL,
        attempts          INTEGER NOT NULL DEFAULT 0,
        window_started_at INTEGER NOT NULL
    )');

    // MER-29: Fund type and active flag for DASH-02 fund summaries.
    $addColumns('funds', [
        'fund_type' => "TEXT NOT NULL DEFAULT 'standard' CHECK (fund_type IN ('standard', 'custom'))",
        'is_active' => 'INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1))',
    ]);

    // MER-29: Projected 30-day balance per fund. Holds dummy values until the ML
    // forecast (MER-17) replaces them and sets source = 'ml'.
    $pdo->exec("CREATE TABLE IF NOT EXISTS fund_projections (
        fund_id          INTEGER PRIMARY KEY REFERENCES funds(id) ON DELETE CASCADE,
        projected_30_day REAL NOT NULL,
        source           TEXT NOT NULL DEFAULT 'dummy',
        updated_at       TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");

    // FUND-04: Editable fund details (restriction designation and description).
    $addColumns('funds', [
        'restriction' => "TEXT NOT NULL DEFAULT 'unrestricted' CHECK (restriction IN ('unrestricted', 'restricted'))",
        'description' => "TEXT NOT NULL DEFAULT ''",
    ]);

    //FUND-03: Store the selected category for custom funds.
    $addColumns('funds', [
        'fund_category' => "TEXT NOT NULL DEFAULT 'Other'",
        ]);

    // FUND-06: When a fund was archived. Empty for active funds, and for funds
    // archived before this column existed.
    $addColumns('funds', ['archived_at' => 'TEXT']);

    // PLAN-01: Commitment name and status. A database with no commitments table yet
    // gets these columns when scripts/init_db.php creates the table.
    if (in_array('commitments', $tables, true)) {
        $addColumns('commitments', [
            'name'   => "TEXT NOT NULL DEFAULT ''",
            'status' => "TEXT NOT NULL DEFAULT 'Planned'",
        ]);
    }

    // FIN-01: Balances are calculated from transactions (see fund_balance.php), so the
    // stored total_cash becomes opening_balance: the fund's cash before its recorded
    // transactions. It is set so every fund's balance today is unchanged.
    if (in_array('total_cash', $columns('funds'), true)) {
        migrate_total_cash_to_opening_balance($pdo, in_array('transactions', $tables, true));
    }


    // MER-51: Existing funds have no recorded opening balance date.
    $addColumns('funds', [
        'opening_balance_date' => "TEXT CHECK (
            opening_balance_date IS NULL OR (
                opening_balance_date GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]'
                AND date(opening_balance_date, '+0 days') IS opening_balance_date
            )
        )",
        'fund_code' => "TEXT CHECK(
            fund_code is NULL OR (
                length(fund_code) BETWEEN 2 AND 10
                AND fund_code NOT GLOB '*[^A-Z]*'
            )
        )",
    ]);
    
    $pdo->exec(
        'CREATE UNIQUE INDEX IF NOT EXISTS idx_funds_fund_code ON funds (fund_code)'
    );

    if (in_array('transactions', $tables, true)) {
        ensure_transaction_rules($pdo);
    }



    // MER-38 (Plan-02): Expected inflow details
    // Create the table if it does not exist yet.
    $pdo->exec("CREATE TABLE IF NOT EXISTS expected_inflows (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        fund_id INTEGER NOT NULL REFERENCES funds(id),
        amount REAL NOT NULL CHECK (amount > 0),
        description TEXT,
        expected_date TEXT NOT NULL,
        source TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'Expected'
    )");
    
    // Add missing fields to databases created before MER-38
    $addColumns('expected_inflows', [
        'source' => "TEXT NOT NULL DEFAULT '' ",
        'status' => "TEXT NOT NULL DEFAULT 'Expected'"
    ]);

    // MER-40: Index planning records for future filtering and forecasts.
    if (in_array('commitments', $tables, true)) {
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_commitments_fund_date
            ON commitments (fund_id, commitment_date)'
        );

        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_commitments_status
            ON commitments (status)'
        );
    }

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_inflows_fund_date
        ON expected_inflows (fund_id, expected_date)'
    );

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_inflows_status
        ON expected_inflows (status)'
    );

    // MER-40: Enforce active-fund associations.
    ensure_planning_fund_rules($pdo);
    ensure_planning_value_rules($pdo);

    // MER-75: Store unfinished planning records until submission or expiration.
    $pdo->exec("CREATE TABLE IF NOT EXISTS planning_drafts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        record_type TEXT NOT NULL CHECK (record_type IN ('commitment', 'inflow')),
        title TEXT NOT NULL DEFAULT '',
        amount TEXT NOT NULL DEFAULT '',
        planned_date TEXT NOT NULL DEFAULT '',
        fund_id INTEGER REFERENCES funds(id),
        description TEXT NOT NULL DEFAULT '',
        expires_at INTEGER NOT NULL
    )");

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_planning_drafts_expires_at
         ON planning_drafts (expires_at)'
    );

    // MER-77: Store one editable note per posted transaction.
    $pdo->exec('CREATE TABLE IF NOT EXISTS transaction_notes (
        transaction_id INTEGER PRIMARY KEY REFERENCES transactions(id),
        note TEXT NOT NULL
    )');

    $pdo->exec('PRAGMA user_version = ' . SCHEMA_VERSION);
}




// TRANS-07: Adds the transaction category, and makes posted transactions read-only:
// the database refuses to change or remove one. scripts/init_db.php also calls this
// right after it creates the transactions table.
function ensure_transaction_rules(PDO $pdo): void
{
    $columns = array_column($pdo->query('PRAGMA table_info(transactions)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('category', $columns, true)) {
        $pdo->exec("ALTER TABLE transactions ADD COLUMN category TEXT NOT NULL DEFAULT ''");
    }


    // MER-51: Keep the import source and its original record ID together.
    if (!in_array('import_source', $columns, true)) {
        $pdo->exec('ALTER TABLE transactions ADD COLUMN import_source TEXT');
    }

    if (!in_array('source_record_id', $columns, true)) {
        $pdo->exec("ALTER TABLE transactions ADD COLUMN source_record_id TEXT CHECK (
            (import_source IS NULL AND source_record_id IS NULL)
            OR (
                import_source IS NOT NULL AND length(trim(import_source)) > 0
                AND source_record_id IS NOT NULL AND length(trim(source_record_id)) > 0
            )
        )");
    }

    $pdo->exec(
        'CREATE UNIQUE INDEX IF NOT EXISTS idx_transactions_import_record
         ON transactions (import_source, source_record_id)'
    );

    foreach (['UPDATE', 'DELETE'] as $action) {
        $pdo->exec('CREATE TRIGGER IF NOT EXISTS transactions_no_' . strtolower($action) . "
            BEFORE $action ON transactions
            BEGIN SELECT RAISE(ABORT, 'Posted transactions are read-only.'); END");
    }
}


// MER-40: New planning records must reference active funds.
function ensure_planning_fund_rules(PDO $pdo): void
{
    foreach (['commitments', 'expected_inflows'] as $table) {
        $exists = $pdo->prepare(
            "SELECT COUNT(*) FROM sqlite_master
             WHERE type = 'table' AND name = ?"
        );
        $exists->execute([$table]);

        if (!(int) $exists->fetchColumn()) {
            continue;
        }

        foreach (['INSERT', 'UPDATE OF fund_id'] as $action) {
            $suffix = $action === 'INSERT' ? 'insert' : 'fund_update';

            $pdo->exec("
                CREATE TRIGGER IF NOT EXISTS {$table}_active_fund_{$suffix}
                BEFORE $action ON $table
                BEGIN
                    SELECT RAISE(ABORT, 'Planning record requires an active fund.')
                    WHERE NOT EXISTS (
                        SELECT 1 FROM funds
                        WHERE id = NEW.fund_id AND is_active = 1
                    );
                END
            ");
        }
    }
}


 // MER-40: Enforce valid planning amounts and dates.
function ensure_planning_value_rules(PDO $pdo): void
{
    $records = [
        'commitments' => 'commitment_date',
        'expected_inflows' => 'expected_date',
    ];

    foreach ($records as $table => $dateColumn) {
        $exists = $pdo->prepare(
            "SELECT COUNT(*) FROM sqlite_master
             WHERE type = 'table' AND name = ?"
        );
        $exists->execute([$table]);

        if (!(int) $exists->fetchColumn()) {
            continue;
        }

        foreach (['INSERT', 'UPDATE'] as $action) {
            $suffix = strtolower($action);

            $pdo->exec("
                CREATE TRIGGER IF NOT EXISTS {$table}_validate_{$suffix}
                BEFORE $action ON $table
                BEGIN
                    SELECT RAISE(ABORT, 'Amount must be positive.')
                    WHERE NEW.amount IS NULL
                       OR typeof(NEW.amount) NOT IN ('integer', 'real')
                       OR NEW.amount <= 0;

                    SELECT RAISE(ABORT, 'Invalid planning date.')
                    WHERE NEW.$dateColumn IS NULL
                       OR NEW.$dateColumn NOT GLOB
                          '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]'
                       OR date(NEW.$dateColumn, '+0 days')
                          IS NOT NEW.$dateColumn;
                END
            ");
        }
    }
}

// MER-40: Index planning records for future filtering.
function ensure_planning_indexes(PDO $pdo): void
{
    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_commitments_fund_date
         ON commitments (fund_id, commitment_date)'
    );

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_commitments_status
         ON commitments (status)'
    );

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_inflows_fund_date
         ON expected_inflows (fund_id, expected_date)'
    );

    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_inflows_status
         ON expected_inflows (status)'
    );
}

// FIN-01: Renames funds.total_cash to opening_balance and drops the CHECKs that held
// restricted and committed amounts to total_cash, which a calculated balance can't
// enforce. SQLite can't drop a CHECK in place, so the table is rebuilt: create a copy
// with the new definition, copy the rows, drop the old table, rename the copy
// (https://www.sqlite.org/lang_altertable.html#otheralter). Foreign keys are off
// while the old table is gone; ids are copied unchanged, so references still match.
function migrate_total_cash_to_opening_balance(PDO $pdo, bool $hasTransactions): void
{
    $sql = $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'funds'")->fetchColumn();
    $changes = [
        'CREATE TABLE funds ('                                            => 'CREATE TABLE funds_new (',
        'total_cash REAL NOT NULL DEFAULT 0,'                             => 'opening_balance REAL NOT NULL DEFAULT 0,',
        'CHECK (total_cash >= 0),'                                        => '',
        'CHECK (restricted_cash >= 0 AND restricted_cash <= total_cash),' => 'CHECK (restricted_cash >= 0),',
        'CHECK (committed_funds >= 0 AND committed_funds <= total_cash)'  => 'CHECK (committed_funds >= 0)',
    ];
    foreach ($changes as $from => $to) {
        if (substr_count($sql, $from) !== 1) {
            throw new RuntimeException("FIN-01: Unexpected funds table definition (looking for \"$from\").");
        }
        $sql = str_replace($from, $to, $sql);
    }

    // Opening balance = old total_cash minus the transactions already counted in it.
    $posted = $hasTransactions
        ? 'COALESCE((SELECT SUM(t.amount) FROM transactions t WHERE t.fund_id = funds.id AND t.transaction_date <= :today), 0)'
        : '0';
    $columns = array_column($pdo->query('PRAGMA table_info(funds)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $target = array_map(fn($c) => $c === 'total_cash' ? 'opening_balance' : $c, $columns);
    $source = array_map(fn($c) => $c === 'total_cash' ? "total_cash - $posted" : $c, $columns);

    $foreignKeys = (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn();
    $pdo->exec('PRAGMA foreign_keys = OFF');
    try {
        $pdo->beginTransaction();
        $pdo->exec($sql);
        $copy = $pdo->prepare('INSERT INTO funds_new (' . implode(', ', $target) . ') SELECT ' . implode(', ', $source) . ' FROM funds');
        $copy->execute($hasTransactions ? ['today' => date('Y-m-d')] : []);
        $pdo->exec('DROP TABLE funds');
        $pdo->exec('ALTER TABLE funds_new RENAME TO funds');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } finally {
        $pdo->exec('PRAGMA foreign_keys = ' . $foreignKeys);
    }



}
