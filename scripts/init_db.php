<?php
require __DIR__ . '/../public/includes/db.php';

$pdo->exec('CREATE TABLE IF NOT EXISTS users (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    username      TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    display_name  TEXT NOT NULL
)');

$stmt = $pdo->prepare(
    'INSERT OR IGNORE INTO users (username, password_hash, display_name) VALUES (?, ?, ?)'
);
$stmt->execute(['admin', password_hash('password123', PASSWORD_DEFAULT), 'Admin User']);

 // MER-25: Fund balances for DASH-01.
 $pdo->exec('CREATE TABLE IF NOT EXISTS funds (
     id INTEGER PRIMARY KEY AUTOINCREMENT,
     name TEXT NOT NULL UNIQUE,
     opening_balance REAL NOT NULL DEFAULT 0,
     restricted_cash REAL NOT NULL DEFAULT 0,
     committed_funds REAL NOT NULL DEFAULT 0,
     CHECK (restricted_cash >= 0),
     CHECK (committed_funds >= 0)
 )');


 // FUND-02: Add active status to existing funds.
$columns = $pdo->query("PRAGMA table_info(funds)")
               ->fetchAll(PDO::FETCH_ASSOC);

$hasActiveColumn = false;

foreach ($columns as $column) {
    if ($column['name'] === 'is_active') {
        $hasActiveColumn = true;
        break;
    }
}



if (!$hasActiveColumn) {
    $pdo->exec(
        'ALTER TABLE funds
         ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1
         CHECK (is_active IN (0, 1))'
    );
}


 // Sprint 1 mock data, allocated across the four supported funds.
 $funds = [
     ['General Fund', 1500000, 200000, 600000],
     ['Special Revenue Fund', 1000000, 700000, 400000],
     ['Capital Projects Fund', 1250000, 500000, 575000],
     ['Debt Service Fund', 500000, 200000, 300000],
 ];

 $stmt = $pdo->prepare(
     'INSERT OR IGNORE INTO funds
      (name, opening_balance, restricted_cash, committed_funds)
      VALUES (?, ?, ?, ?)'
 );

 foreach ($funds as $fund) {
     $stmt->execute($fund);
 }

// Add the newer columns/tables (profile fields, fund type, projections, reset
// attempts). Same code db.php runs automatically; see public/includes/schema.php.
ensure_schema($pdo);

// MER-26: Fill in the mock admin's profile once; later edits from the profile page are kept.
$pdo->exec("UPDATE users
    SET first_name = 'Admin', last_name = 'User', phone = '(555) 010-0000'
    WHERE username = 'admin' AND first_name = ''");

// Sample custom funds: one active (shown on the Funds page), one closed (hidden).
$stmt = $pdo->prepare(
    'INSERT OR IGNORE INTO funds
     (name, opening_balance, restricted_cash, committed_funds, fund_type, is_active)
     VALUES (?, ?, ?, ?, ?, ?)'
);
$stmt->execute(['Downtown Parks Grant', 250000, 250000, 120000, 'custom', 1]);
$stmt->execute(['Riverfront Festival 2025', 0, 0, 0, 'custom', 0]);

// FIN-02 (MER-49): Restricted cash now comes from each fund's restriction designation.
// Sample classification: only the General Fund is unrestricted; the special-purpose
// funds are restricted. Applied once, while all of them still have the default
// 'unrestricted', so a designation changed on the Edit fund page is kept on later runs.
$restrictedFunds = ['Special Revenue Fund', 'Capital Projects Fund', 'Debt Service Fund', 'Downtown Parks Grant'];
$marks = implode(', ', array_fill(0, count($restrictedFunds), '?'));
$stillDefault = $pdo->prepare("SELECT COUNT(*) FROM funds WHERE name IN ($marks) AND restriction = 'unrestricted'");
$stillDefault->execute($restrictedFunds);
$present = $pdo->prepare("SELECT COUNT(*) FROM funds WHERE name IN ($marks)");
$present->execute($restrictedFunds);
$count = (int) $present->fetchColumn();
if ($count > 0 && (int) $stillDefault->fetchColumn() === $count) {
    $pdo->prepare("UPDATE funds SET restriction = 'restricted' WHERE name IN ($marks)")->execute($restrictedFunds);
}

// MER-29: Projected 30-day balances — DUMMY VALUES until the ML forecast (MER-17)
// is ready; the forecast should replace these rows and set source = 'ml'.
$projections = [
    'General Fund'          => 1420000,
    'Special Revenue Fund'  => 1050000,
    'Capital Projects Fund' => 980000,
    'Debt Service Fund'     => 140000,
    'Downtown Parks Grant'  => 210000,
];

$stmt = $pdo->prepare(
    "INSERT OR IGNORE INTO fund_projections (fund_id, projected_30_day, source)
     SELECT id, ?, 'dummy' FROM funds WHERE name = ?"
);

foreach ($projections as $name => $projected) {
    $stmt->execute([$projected, $name]);
}


 
 // FUND-02: Transactions associated with funds.
$pdo->exec('CREATE TABLE IF NOT EXISTS transactions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    fund_id INTEGER NOT NULL,
    amount REAL NOT NULL,
    description TEXT,
    transaction_date TEXT NOT NULL,
    FOREIGN KEY (fund_id) REFERENCES funds(id)
)');
ensure_transaction_rules($pdo);



// MER-40: Commitments planning-record foundation.
$pdo->exec("CREATE TABLE IF NOT EXISTS commitments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    fund_id INTEGER NOT NULL,
    amount REAL NOT NULL CHECK (amount > 0),
    description TEXT,
    commitment_date TEXT NOT NULL
        CHECK (length(commitment_date) = 10 AND commitment_date GLOB '????-??-??'),
    name TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'Planned',
    FOREIGN KEY (fund_id) REFERENCES funds(id)
)");


// MER-40: Expected inflows planning-record foundation.
$pdo->exec("CREATE TABLE IF NOT EXISTS expected_inflows (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    fund_id INTEGER NOT NULL,
    amount REAL NOT NULL CHECK (amount > 0),
    description TEXT,
    expected_date TEXT NOT NULL
        CHECK (length(expected_date) = 10 AND expected_date GLOB '????-??-??'),
    source TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'Expected',
    FOREIGN KEY (fund_id) REFERENCES funds(id)
)");

// MER-40: Apply planning rules after both tables exist.
ensure_planning_fund_rules($pdo);
ensure_planning_value_rules($pdo);
ensure_planning_indexes($pdo);


// FUND-06: Sample history for the closed custom fund, so its preserved records can be reviewed.
$pdo->exec("UPDATE funds SET archived_at = '2026-10-02'
    WHERE name = 'Riverfront Festival 2025' AND is_active = 0 AND archived_at IS NULL");

$fundId = $pdo->query("SELECT id FROM funds WHERE name = 'Riverfront Festival 2025'")->fetchColumn();
$hasHistory = $pdo->prepare('SELECT COUNT(*) FROM transactions WHERE fund_id = ?');
$hasHistory->execute([$fundId]);

if ((int) $hasHistory->fetchColumn() === 0) {
    $stmt = $pdo->prepare(
        'INSERT INTO transactions (fund_id, amount, description, transaction_date, category) VALUES (?, ?, ?, ?, ?)'
    );
    $stmt->execute([$fundId, 38400, 'Sponsorship receipts', '2025-08-29', 'Sponsorships']);
    $stmt->execute([$fundId, -38400, 'Festival vendor payments', '2025-09-12', 'Event services']);
}

// MER-34: Sample records for the active funds, dated relative to today so the
// "next 30 days" totals have something to show. Each fund's commitments add up to
// its committed_funds, and a fund only gets samples if it has no records of that kind.
// Commitments and inflows get their title in name/source (PLAN-01, PLAN-02). Names avoid
// month words, since the dates move with the day the script runs.
$day = fn(int $offset) => date('Y-m-d', strtotime(($offset >= 0 ? '+' : '') . "$offset days"));

$samples = [
    'General Fund' => [
        'transactions' => [
            [-132400, 'Payroll', -6, 'Payroll'], [48250, 'Sales tax receipt', -10, 'Taxes'],
            [-6180, 'Utility payment', -12, 'Utilities'], [3900, 'Permit fees', -18, 'Fees and permits'],
            [-21760, 'Vendor payment', -25, 'Contracted services'], [-2310, 'Office supplies', -40, 'Supplies'],
        ],
        'commitments' => [
            [85000, 'Road salt contract', 12], [140000, 'Upcoming payroll', 21],
            [35000, 'Fleet maintenance', 26], [340000, 'Building HVAC replacement', 70],
        ],
        'inflows' => [[120000, 'Property tax distribution', 14], [60000, 'State revenue sharing', 25]],
    ],
    'Special Revenue Fund' => [
        'transactions' => [[31600, 'Motor fuel tax receipt', -17, 'Taxes']],
        'commitments' => [[150000, 'Street lighting upgrade', 18], [250000, 'Library programs', 90]],
        'inflows' => [[120000, 'Motor fuel tax distribution', 9], [80000, 'Hotel tax receipts', 23]],
    ],
    'Capital Projects Fund' => [
        'transactions' => [[-74300, 'Road resurfacing invoice', -14, 'Capital improvements']],
        'commitments' => [
            [300000, 'Road resurfacing phase 2', 16], [45000, 'Bridge inspection', 28],
            [230000, 'Fire station design', 75],
        ],
        'inflows' => [[75000, 'Bond proceeds draw', 20]],
    ],
    'Debt Service Fund' => [
        'transactions' => [[-18750, 'Bond interest payment', -45, 'Debt service']],
        'commitments' => [[300000, 'Bond principal and interest', 19]],
        'inflows' => [[40000, 'Debt service property tax levy', 20]],
    ],
    'Downtown Parks Grant' => [
        'transactions' => [[25000, 'Park grant draw', -11, 'Grants']],
        'commitments' => [[60000, 'Trail contractor', 15], [60000, 'Playground equipment', 45]],
        'inflows' => [[20000, 'Park grant reimbursement', 27]],
    ],
];

$tables = [
    // kind => [table, date column, title column]
    'transactions' => ['transactions', 'transaction_date', 'description'],
    'commitments'  => ['commitments', 'commitment_date', 'name'],
    'inflows'      => ['expected_inflows', 'expected_date', 'source'],
];

foreach ($samples as $name => $kinds) {
    $find = $pdo->prepare('SELECT id FROM funds WHERE name = ?');
    $find->execute([$name]);
    $fundId = $find->fetchColumn();
    if ($fundId === false) {
        continue;
    }

    foreach ($kinds as $kind => $rows) {
        [$table, $dateColumn, $titleColumn] = $tables[$kind];
        $existing = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE fund_id = ?");
        $existing->execute([$fundId]);
        if ((int) $existing->fetchColumn() > 0) {
            continue;
        }
        
        // Use the sample description as the commitment name or expected inflow source.
        // All sample records still keep their description.

        $labelColumn = match ($kind) {
            'commitments' => ', name',
            'inflows' => ', source',
            default => '',
        };
        $labelPlaceholder = $labelColumn === '' ? '' : ', ?';

        $insert = $pdo->prepare(
            "INSERT INTO $table (fund_id, amount, description, $dateColumn$labelColumn)
             VALUES (?, ?, ?, ?$labelPlaceholder)"
        );

        // Transactions also get a category (TRANS-07); planning records don't have one.
        $hasCategory = $kind === 'transactions';
        $insert = $pdo->prepare("INSERT INTO $table (fund_id, amount, $titleColumn, $dateColumn"
            . ($hasCategory ? ', category) VALUES (?, ?, ?, ?, ?)' : ') VALUES (?, ?, ?, ?)'));
        foreach ($rows as $row) {
            [$amount, $title, $offset] = $row;
            $insert->execute(array_merge([$fundId, $amount, $title, $day($offset)], $hasCategory ? [$row[3]] : []));
        }
    }
}

// Records saved before names/sources existed (including earlier MER-34 samples) kept
// their title in description; copy it over so lists that show the name aren't blank.
$pdo->exec("UPDATE commitments SET name = description WHERE name = '' AND COALESCE(description, '') != ''");
$pdo->exec("UPDATE expected_inflows SET source = description WHERE source = '' AND COALESCE(description, '') != ''");

echo "Done\n";
