<?php
// MER-61: Cedar Hollow seed dataset acceptance tests.
// Run scripts/init_db.php first. The dataset is loaded inside a database transaction that
// is rolled back, so the database is unchanged.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/db.php';
require __DIR__ . '/../scripts/seed_contract.php';
require __DIR__ . '/../public/includes/cash_summary_data.php';
require __DIR__ . '/../public/includes/commitment_data.php';
require __DIR__ . '/../public/includes/expected_inflow_data.php';
require __DIR__ . '/../public/includes/fund_info_data.php';

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . ": $message" . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

const SEED_DIR = __DIR__ . '/../data/seed/cedar_hollow';
const AS_OF = '2026-09-30';

// The six standard funds the approved requirements name (FUND-02).
$fundTwoNames = ['General Fund', 'Capital Projects Fund', 'Water Utility Fund', 'Transportation Fund', 'Grant Fund', 'Parks and Recreation Fund'];

$fundsCsv = seed_read_csv(SEED_DIR . '/funds.csv');
$txCsv = seed_read_csv(SEED_DIR . '/transactions.csv');
$expectedCsv = seed_read_csv(SEED_DIR . '/expected_balances.csv');
$funds = array_column($fundsCsv['rows'], null, 'fund_id');
$rows = $txCsv['rows'];

try {
    echo '=== MER-61 Acceptance Tests ===' . PHP_EOL;

    // A small seed dataset contains transactions across all six CivicFunds funds.
    check(seed_header_error($fundsCsv['header'], SEED_FUND_COLUMNS) === null && seed_fund_errors($fundsCsv['rows']) === [],
        'funds.csv follows the contract');
    check(array_column($fundsCsv['rows'], 'fund_name') === $fundTwoNames, 'funds.csv lists the six FUND-02 funds');
    check(count($rows) >= 30 && count($rows) <= 100, 'The dataset is small (' . count($rows) . ' transactions)');
    $byFund = [];
    foreach ($rows as $row) {
        $byFund[$row['fund_id']][$row['transaction_type']] = true;
    }
    check(array_diff(array_keys($funds), array_keys($byFund)) === [], 'Every fund has transactions');

    // Both inflows and outflows are represented.
    check(array_filter($byFund, fn($types) => count($types) < 2) === [], 'Every fund has both inflows and outflows');

    // Records follow the contract; dates, fund IDs, types, amounts, and categories pass validation.
    $openingDates = array_column($fundsCsv['rows'], 'opening_balance_date', 'fund_id');
    $imported = [];
    check(seed_header_error($txCsv['header'], SEED_TRANSACTION_COLUMNS) === null, 'transactions.csv has the contract columns');
    check(seed_transaction_errors($rows, $openingDates, SEED_SOURCE, $imported) === [],
        'Every transaction passes validation, including the controlled category list');
    check(count($imported[SEED_SOURCE]) === count($rows), 'Every source record ID is unique');
    $dates = array_column($rows, 'transaction_date');
    check(min($dates) >= '2026-07-01' && max($dates) <= AS_OF, 'All transactions fall in the dataset period (2026-07-01 to ' . AS_OF . ')');

    // The published expected balances match the transactions.
    $totals = [];
    foreach ($rows as $row) {
        $totals[$row['fund_id']][$row['transaction_type']] = ($totals[$row['fund_id']][$row['transaction_type']] ?? 0) + seed_cents($row['amount']);
    }
    $mismatch = array_filter($expectedCsv['rows'], fn($e) =>
        seed_cents($e['total_inflows']) !== $totals[$e['fund_id']]['inflow']
        || seed_cents($e['total_outflows']) !== $totals[$e['fund_id']]['outflow']
        || seed_cents($e['balance_2026_09_30']) !== seed_cents($e['opening_balance']) + $totals[$e['fund_id']]['inflow'] - $totals[$e['fund_id']]['outflow']
        || $e['opening_balance'] !== $funds[$e['fund_id']]['opening_balance']);
    check(count($expectedCsv['rows']) === 6 && $mismatch === [], 'expected_balances.csv matches the transactions');

    // Duplicate and invalid-record behavior can be tested.
    $cases = seed_read_csv(SEED_DIR . '/test_cases.csv');
    $outcomes = seed_transaction_errors($cases['rows'], $openingDates, SEED_SOURCE, $imported);
    $expected = [
        3 => 'source_record_id', 4 => 'source_record_id', 5 => 'source_record_id',
        6 => 'transaction_date', 7 => 'transaction_date', 8 => 'transaction_date', 9 => 'transaction_date',
        10 => 'fund_id', 11 => 'fund_id', 12 => 'transaction_type', 13 => 'transaction_type',
        14 => 'amount', 15 => 'amount', 16 => 'amount', 17 => 'amount',
        18 => 'category', 19 => 'description', 20 => 'category', 21 => 'row',
    ];
    check(array_map(fn($errors) => array_keys($errors), $outcomes) === array_map(fn($field) => [$field], $expected),
        'Each test case is rejected for exactly its intended reason');
    check(!isset($outcomes[2]), 'The first copy of a valid row is accepted');
    check(isset($outcomes[3]) && isset($outcomes[4]), 'A repeat within the file and a re-import of an earlier record are rejected as duplicates');
    check(isset($outcomes[20]), 'A category not on the controlled list is rejected');
    $again = $imported;
    check(count(seed_transaction_errors($rows, $openingDates, SEED_SOURCE, $again)) === count($rows),
        'Importing the whole dataset a second time from the same source rejects every row');
    $other = $imported;
    check(seed_transaction_errors($rows, $openingDates, 'another-source', $other) === [],
        'The same source record IDs from a different import source are not duplicates');

    // The importer sample: 10-20 records across funds, including two identical
    // transactions with different source record IDs, which are both real.
    $sample = seed_read_csv(SEED_DIR . '/importer_sample.csv')['rows'];
    $fresh = [];
    check(count($sample) >= 10 && count($sample) <= 20 && count(array_unique(array_column($sample, 'fund_id'))) >= 3,
        'importer_sample.csv has 10-20 records across several funds (' . count($sample) . ' rows)');
    check(seed_transaction_errors($sample, $openingDates, SEED_SOURCE, $fresh) === [], 'Every importer sample row is accepted');
    $details = array_map(fn($r) => implode('|', array_slice($r, 3)), $sample); // Everything after the source record ID.
    $twins = array_filter(array_count_values($details), fn($n) => $n === 2);
    check(count($twins) === 1, 'It has one pair of identical transactions with different source record IDs, both accepted');
    check(count(seed_transaction_errors($sample, $openingDates, SEED_SOURCE, $fresh)) === count($sample),
        'Re-importing the sample from the same source rejects every row');
    $badHeader = SEED_TRANSACTION_COLUMNS;
    array_pop($badHeader);
    check(seed_header_error($badHeader, SEED_TRANSACTION_COLUMNS) !== null
        && seed_header_error(array_merge(SEED_TRANSACTION_COLUMNS, ['notes']), SEED_TRANSACTION_COLUMNS) !== null,
        'A file with missing or extra columns is rejected');

    // Imported records can be displayed in CivicFunds and included in fund-balance calculations.
    // Load them the way manual entry posts a transaction (TRANS-07), then check the app's views.
    $pdo->beginTransaction();
    $planningBefore = [
        (int) $pdo->query('SELECT COUNT(*) FROM commitments')->fetchColumn(),
        (int) $pdo->query('SELECT COUNT(*) FROM expected_inflows')->fetchColumn(),
        getCommitmentsDueTotal($pdo),
        getExpectedInflowsTotal($pdo, date('Y-m-d'), date('Y-m-d', strtotime('+30 days'))),
    ];
    $summaryBefore = getCashSummary($pdo, AS_OF);

    // Funds are matched by name; the app has no fund code yet. Missing ones are added.
    $fundIds = [];
    $balanceBefore = [];
    $addedCodes = [];
    $added = 0;
    foreach ($funds as $code => $fund) {
        $id = $pdo->prepare('SELECT id FROM funds WHERE name = ?');
        $id->execute([$fund['fund_name']]);
        $id = $id->fetchColumn();
        if ($id === false) {
            $pdo->prepare('INSERT INTO funds (name, opening_balance) VALUES (?, ?)')->execute([$fund['fund_name'], $fund['opening_balance']]);
            $id = $pdo->lastInsertId();
            $added += seed_cents($fund['opening_balance']);
            $addedCodes[] = $code;
        }
        $fundIds[$code] = (int) $id;
        $balanceBefore[$code] = (float) getFundDetails($pdo, (int) $id, AS_OF)['current_balance'];
    }

    $countBefore = count(getTransactions($pdo));
    foreach ($rows as $row) {
        create_transaction($pdo, [
            'fund_id' => (string) $fundIds[$row['fund_id']], 'date' => $row['transaction_date'],
            'type' => $row['transaction_type'], 'amount' => $row['amount'],
            'category' => $row['category'], 'description' => $row['description'],
        ]);
    }

    $listed = getTransactions($pdo);
    check(count($listed) === $countBefore + count($rows), 'Every imported row is listed on the Transactions page');
    $shown = array_filter($listed, fn($t) => $t['description'] === 'Transfer to Capital Projects Fund, capital reserve');
    $shown = reset($shown);
    check($shown && $shown['fund_name'] === 'General Fund' && $shown['type'] === 'Outflow' && (float) $shown['amount'] === -150000.0,
        'A listed row shows its fund, type, and signed amount');
    check(getFundTransactions($pdo, $fundIds['WTR'])['total'] >= count(array_filter($rows, fn($r) => $r['fund_id'] === 'WTR')),
        "Each fund's page lists its imported transactions");

    $wrong = [];
    foreach ($expectedCsv['rows'] as $e) {
        $change = (float) getFundDetails($pdo, $fundIds[$e['fund_id']], AS_OF)['current_balance'] - $balanceBefore[$e['fund_id']];
        if (abs($change - (float) $e['total_inflows'] + (float) $e['total_outflows']) > 0.005) {
            $wrong[] = $e['fund_id'];
        }
    }
    check($wrong === [], 'Each fund balance changes by its inflows minus outflows' . ($wrong ? ' (wrong: ' . implode(', ', $wrong) . ')' : ''));
    // Funds created from funds.csv hold only seed data, so they show the published balance.
    if ($addedCodes) {
        $expectedBy = array_column($expectedCsv['rows'], null, 'fund_id');
        $off = array_filter($addedCodes, fn($code) => abs((float) getFundDetails($pdo, $fundIds[$code], AS_OF)['current_balance']
            - (float) $expectedBy[$code]['balance_2026_09_30']) > 0.005);
        check($off === [], 'Funds added from funds.csv (' . implode(', ', $addedCodes) . ') show their expected balances');
    }
    $net = array_sum(array_map(fn($e) => seed_cents($e['total_inflows']) - seed_cents($e['total_outflows']), $expectedCsv['rows']));
    check(seed_cents((string) getCashSummary($pdo, AS_OF)['total_cash']) - seed_cents((string) $summaryBefore['total_cash']) === $net + $added,
        'Dashboard total cash includes the imported transactions');

    // Commitments and expected inflows remain separate from actual posted transactions.
    check([
        (int) $pdo->query('SELECT COUNT(*) FROM commitments')->fetchColumn(),
        (int) $pdo->query('SELECT COUNT(*) FROM expected_inflows')->fetchColumn(),
        getCommitmentsDueTotal($pdo),
        getExpectedInflowsTotal($pdo, date('Y-m-d'), date('Y-m-d', strtotime('+30 days'))),
    ] === $planningBefore, 'Importing leaves commitments and expected inflows unchanged');
    check((float) getCashSummary($pdo, AS_OF)['committed_funds'] === (float) $summaryBefore['committed_funds'],
        'Importing leaves committed amounts unchanged');
    try {
        $pdo->exec("UPDATE transactions SET amount = 0 WHERE description = 'Transfer to Capital Projects Fund, capital reserve'");
        $readOnly = false;
    } catch (PDOException $e) {
        $readOnly = true;
    }
    check($readOnly, 'Imported rows are posted history and cannot be changed');
} catch (Throwable $e) {
    $failed++;
    echo 'FAIL: ' . $e->getMessage() . PHP_EOL;
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

echo PHP_EOL . "Tests passed: $passed" . PHP_EOL . "Tests failed: $failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
