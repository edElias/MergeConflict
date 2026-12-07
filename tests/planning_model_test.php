<?php
// MER-59: Commitments and expected inflows in the financial model, acceptance tests.
// Run scripts/init_db.php first. All changes are rolled back, so the database is unchanged.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/db.php';
require __DIR__ . '/../public/includes/planning_edit_data.php';
require __DIR__ . '/../public/includes/cash_summary_data.php';
require __DIR__ . '/../public/includes/expected_inflow_data.php';
require __DIR__ . '/../public/includes/fund_info_data.php';
require __DIR__ . '/../public/includes/fund_archive_data.php';

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . ": $message" . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

function same(float $a, float $b): bool
{
    return abs($a - $b) < 0.005;
}

// True when the statement is refused by the database.
function rejected(PDO $pdo, string $sql, array $params): bool
{
    try {
        $pdo->prepare($sql)->execute($params);
        return false;
    } catch (PDOException $e) {
        return true;
    }
}

$day = fn(int $offset) => date('Y-m-d', strtotime(($offset >= 0 ? '+' : '') . "$offset days"));

try {
    $pdo->beginTransaction();
    echo '=== MER-59 Acceptance Tests ===' . PHP_EOL;

    // An active fund whose stored committed_funds is deliberately wrong, and an archived one.
    $addFund = $pdo->prepare('INSERT INTO funds (name, opening_balance, restricted_cash, committed_funds, is_active) VALUES (?, ?, 0, ?, ?)');
    $addFund->execute(['Model Test Fund', 50000, 99999, 1]);
    $fund = (int) $pdo->lastInsertId();
    $addFund->execute(['Model Archived Fund', 8000, 0, 0]);
    $archived = (int) $pdo->lastInsertId();

    $transactions = $pdo->query('SELECT * FROM transactions ORDER BY id')->fetchAll();
    $summaryBefore = getCashSummary($pdo);
    $dueBefore = getCommitmentsDueTotal($pdo);
    $inflowsBefore = getExpectedInflowsTotal($pdo, $day(0), $day(30));
    $balance = fn() => (float) getFundDetails($pdo, $fund)['current_balance'];
    $committed = fn() => (float) getFundDetails($pdo, $fund)['committed'];

    // Commitments and expected inflows are stored and retrieved from SQLite.
    $commitmentId = create_commitment($pdo, [
        'name' => 'Model commitment', 'amount' => '6000', 'due_date' => $day(10),
        'fund_id' => (string) $fund, 'description' => '',
    ]);
    $pdo->prepare("INSERT INTO expected_inflows (fund_id, amount, source, description, expected_date, status) VALUES (?, 2500, 'Model inflow', '', ?, 'Expected')")
        ->execute([$fund, $day(12)]);
    $inflowId = (int) $pdo->lastInsertId();
    check(isset(array_column(getCommitments($pdo), null, 'id')[$commitmentId]), 'A saved commitment is read back from SQLite');
    check(isset(array_column(getExpectedInflows($pdo), null, 'id')[$inflowId]), 'A saved expected inflow is read back from SQLite');

    // Each planning record references a valid fund.
    check(rejected($pdo, "INSERT INTO commitments (fund_id, amount, commitment_date, name) VALUES (999999, 1, ?, 'x')", [$day(1)]),
        'A commitment for a fund that does not exist is refused');
    check(rejected($pdo, "INSERT INTO expected_inflows (fund_id, amount, expected_date, source) VALUES (999999, 1, ?, 'x')", [$day(1)]),
        'An expected inflow for a fund that does not exist is refused');
    check(rejected($pdo, "INSERT INTO commitments (fund_id, amount, commitment_date, name) VALUES (NULL, 1, ?, 'x')", [$day(1)]),
        'A commitment without a fund is refused');
    check(rejected($pdo, 'UPDATE expected_inflows SET fund_id = 999999 WHERE id = ?', [$inflowId]),
        'A planning record cannot be moved to a fund that does not exist');
    $orphans = $pdo->query('SELECT * FROM pragma_foreign_key_check WHERE "table" IN (\'commitments\', \'expected_inflows\')')->fetchAll();
    check($orphans === [], 'Every stored planning record points at an existing fund');
    $errors = commitment_errors($pdo, commitment_input([
        'name' => 'x', 'amount' => '1', 'due_date' => $day(1), 'fund_id' => (string) $archived, 'description' => '',
    ]));
    check(isset($errors['fund_id']), 'New planning records must use an active fund');

    // Planned commitments are included in committed/uncommitted calculations.
    check(same($committed(), 6000), "The fund's committed amount is its Planned commitments, not the stored value");
    $summary = getCashSummary($pdo);
    check(same((float) $summary['committed_funds'], (float) $summaryBefore['committed_funds'] + 6000), 'Dashboard committed includes the Planned commitment');
    check(same((float) $summary['uncommitted_balance'], (float) $summary['total_cash'] - (float) $summary['committed_funds']),
        'Uncommitted = total cash - committed');

    // Expected inflows remain separate from current cash; commitments don't decrease it.
    check(same($balance(), 50000), "The fund's cash balance ignores its commitment and expected inflow");
    check(same((float) $summary['total_cash'], (float) $summaryBefore['total_cash']), 'Dashboard total cash ignores them too');
    check(same($committed(), 6000), 'An expected inflow does not change the committed amount');

    // Only posted transactions change actual fund balances.
    $pdo->prepare("INSERT INTO transactions (fund_id, transaction_date, amount, category, description) VALUES (?, ?, -1500, 'Test', 'Model payment')")
        ->execute([$fund, $day(0)]);
    check(same($balance(), 48500), 'A posted transaction changes the balance');
    check(same($committed(), 6000), 'A posted transaction does not change the committed amount');

    // Completed, Received, and Cancelled records no longer affect projections or committed totals.
    check(same(getCommitmentsDueTotal($pdo), $dueBefore + 6000) && same(getExpectedInflowsTotal($pdo, $day(0), $day(30)), $inflowsBefore + 2500),
        'Planned and Expected records count in the 30-day totals');
    foreach (['Completed', 'Cancelled'] as $status) {
        $pdo->prepare('UPDATE commitments SET status = ? WHERE id = ?')->execute([$status, $commitmentId]);
        check(same($committed(), 0) && same(getCommitmentsDueTotal($pdo), $dueBefore)
            && same(getFundPlanningTotals($pdo, $fund)['expected_outflows'], 0), "A $status commitment leaves committed and 30-day totals");
    }
    foreach (['Received', 'Cancelled'] as $status) {
        $pdo->prepare('UPDATE expected_inflows SET status = ? WHERE id = ?')->execute([$status, $inflowId]);
        check(same(getExpectedInflowsTotal($pdo, $day(0), $day(30)), $inflowsBefore)
            && same(getFundPlanningTotals($pdo, $fund)['expected_inflows'], 0), "A $status inflow leaves the 30-day totals");
    }
    check(count(getFundCommitments($pdo, $fund)) === 1 && count(getFundExpectedInflows($pdo, $fund)) === 1,
        'They stay in the fund\'s history');
    check(same($balance(), 48500), 'Changing status does not change the balance');
    $pdo->prepare("UPDATE commitments SET status = 'Planned' WHERE id = ?")->execute([$commitmentId]);
    $pdo->prepare("UPDATE expected_inflows SET status = 'Expected' WHERE id = ?")->execute([$inflowId]);

    // Funds page, dashboard, and planning views use the same records. Records saved on a
    // fund before it was archived stay stored but leave the active views.
    // A record can only be saved on an active fund, so reactivate the fund, save, and archive it again.
    $committedTotal = (float) getCashSummary($pdo)['committed_funds'];
    reactivate_fund($pdo, $archived);
    $pdo->prepare("INSERT INTO commitments (fund_id, amount, commitment_date, name) VALUES (?, 700, ?, 'Archived commitment')")
        ->execute([$archived, $day(5)]);
    $pdo->prepare("INSERT INTO expected_inflows (fund_id, amount, expected_date, source) VALUES (?, 300, ?, 'Archived inflow')")
        ->execute([$archived, $day(5)]);
    archive_fund($pdo, $archived);
    $fundsPage = getFundSummaries($pdo);
    $planned = $pdo->query("SELECT fund_id, SUM(amount) FROM commitments WHERE status = 'Planned' GROUP BY fund_id")->fetchAll(PDO::FETCH_KEY_PAIR);
    check(array_filter($fundsPage, fn($f) => !same((float) $f['committed'], (float) ($planned[$f['id']] ?? 0))) === [],
        'Every fund on the Funds page shows the sum of its Planned commitments');
    check(array_filter($fundsPage, fn($f) => !same((float) $f['committed'], (float) getFundDetails($pdo, (int) $f['id'])['committed'])) === [],
        'The Funds page and each fund page show the same committed amount');
    check(same((float) getCashSummary($pdo)['committed_funds'], array_sum(array_column($fundsPage, 'committed'))),
        "Dashboard committed is the sum of the Funds page's committed amounts");
    $windows = array_map(fn($f) => getFundPlanningTotals($pdo, (int) $f['id']), $fundsPage);
    check(same(getCommitmentsDueTotal($pdo), array_sum(array_column($windows, 'expected_outflows'))),
        "Commitments due on the planning page is the sum of the fund pages' expected outflows");
    check(same(getExpectedInflowsTotal($pdo, $day(0), $day(30)), array_sum(array_column($windows, 'expected_inflows'))),
        "Expected inflows on the planning page is the sum of the fund pages' expected inflows");
    $listedFunds = array_merge(array_column(getCommitments($pdo), 'fund_name'), array_column(getExpectedInflows($pdo), 'fund_name'));
    check(!in_array('Model Archived Fund', $listedFunds, true) && array_diff(array_unique($listedFunds), array_column($fundsPage, 'name')) === [],
        'The planning lists show only records on active funds, like their totals');
    check(count(getFundCommitments($pdo, $archived)) === 1 && count(getFundExpectedInflows($pdo, $archived)) === 1,
        "An archived fund's planning records stay stored");
    check(same((float) getCashSummary($pdo)['committed_funds'], $committedTotal), "An archived fund's commitments stay out of dashboard committed");

    // The implementation does not duplicate or overwrite posted transaction history.
    $now = $pdo->query('SELECT * FROM transactions ORDER BY id')->fetchAll();
    check(array_slice($now, 0, count($transactions)) === $transactions && count($now) === count($transactions) + 1,
        'Earlier transactions are untouched and only the one posted here was added');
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
