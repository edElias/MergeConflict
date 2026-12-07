<?php
// PLAN-03: Edit planning records acceptance tests.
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
    return abs($a - $b) < 0.001;
}

$day = fn(int $offset) => date('Y-m-d', strtotime(($offset >= 0 ? '+' : '') . "$offset days"));

// Every posted transaction, so the test can show none were added or changed.
function transactions_snapshot(PDO $pdo): array
{
    return $pdo->query('SELECT * FROM transactions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

// Edits the record with the given changes; returns the validation errors (saved only when none).
function edit(PDO $pdo, string $type, int $id, array $changes): array
{
    $record = get_planning_record($pdo, $type, $id);
    $input = planning_input(array_merge([
        'name'        => $record['name'],
        'amount'      => (string) $record['amount'],
        'date'        => $record['date'],
        'fund_id'     => (string) $record['fund_id'],
        'description' => $record['description'],
        'status'      => $record['status'],
    ], $changes));
    $errors = planning_errors($pdo, $type, $record, $input);
    if (!$errors) {
        update_planning_record($pdo, $type, $record, $input);
    }
    return $errors;
}

$committed = fn(int $fundId) => (float) getFundDetails($pdo, $fundId)['committed'];

try {
    $pdo->beginTransaction();
    echo '=== PLAN-03 Acceptance Tests ===' . PHP_EOL;

    // Two fresh funds, so every total below comes only from the records added here.
    $addFund = $pdo->prepare('INSERT INTO funds (name, opening_balance, restricted_cash, committed_funds) VALUES (?, 100000, 0, 0)');
    $addFund->execute(['Plan Edit Fund A']);
    $fundA = (int) $pdo->lastInsertId();
    $addFund->execute(['Plan Edit Fund B']);
    $fundB = (int) $pdo->lastInsertId();
    $archivedId = (int) $pdo->query('SELECT id FROM funds WHERE is_active = 0')->fetchColumn();

    $commitmentId = create_commitment($pdo, [
        'name' => 'Paving contract', 'amount' => '10000', 'due_date' => $day(10),
        'fund_id' => (string) $fundA, 'description' => '',
    ]);
    $pdo->prepare("INSERT INTO expected_inflows (fund_id, amount, source, description, expected_date, status) VALUES (?, 5000, 'Grant draw', '', ?, 'Expected')")
        ->execute([$fundA, $day(5)]);
    $inflowId = (int) $pdo->lastInsertId();

    $transactionsBefore = transactions_snapshot($pdo);
    $balanceA = getFundDetails($pdo, $fundA)['current_balance'];
    $summaryBefore = getCashSummary($pdo);
    $dueBefore = getCommitmentsDueTotal($pdo);
    $inflowsBefore = getExpectedInflowsTotal($pdo, $day(0), $day(30));
    $commitmentCount = (int) $pdo->query('SELECT COUNT(*) FROM commitments')->fetchColumn();
    $inflowCount = (int) $pdo->query('SELECT COUNT(*) FROM expected_inflows')->fetchColumn();

    // Records load by type and id.
    check(get_planning_record($pdo, 'commitment', $commitmentId)['name'] === 'Paving contract', 'A commitment loads for editing');
    check(get_planning_record($pdo, 'inflow', $inflowId)['name'] === 'Grant draw', 'An expected inflow loads for editing');
    check(get_planning_record($pdo, 'transaction', $commitmentId) === null, 'An unknown record type loads nothing');
    check(get_planning_record($pdo, 'commitment', 999999) === null, 'A missing record loads nothing');

    // Editable information includes the name, amount, date, fund, description, and status.
    // Valid changes are saved to the existing planning record.
    $errors = edit($pdo, 'commitment', $commitmentId, [
        'name' => 'Paving contract (revised)', 'amount' => '12500.50', 'date' => $day(20),
        'description' => 'Bid came in higher',
    ]);
    check($errors === [], 'A valid commitment edit passes validation');
    $row = get_planning_record($pdo, 'commitment', $commitmentId);
    check($row['name'] === 'Paving contract (revised)', 'Name is saved');
    check(same((float) $row['amount'], 12500.50), 'Amount is saved');
    check($row['date'] === $day(20), 'Due date is saved');
    check($row['description'] === 'Bid came in higher', 'Description is saved');
    check((int) $pdo->query('SELECT COUNT(*) FROM commitments')->fetchColumn() === $commitmentCount, 'The existing record is updated; no new record is added');

    // Changes to active commitments update the planning information used by the dashboard.
    check(same($committed($fundA), 12500.50), "Fund's committed total follows the new amount");
    check(same((float) getCashSummary($pdo)['committed_funds'], (float) $summaryBefore['committed_funds'] + 2500.50), 'Dashboard committed funds follows the new amount');
    check(same(getCommitmentsDueTotal($pdo), $dueBefore + 2500.50), 'Commitments due in 30 days follows the new amount');
    check(same(getFundPlanningTotals($pdo, $fundA)['expected_outflows'], 12500.50), "Fund's expected outflows follow the new amount");

    // Moving a commitment to another fund moves its committed amount.
    check(edit($pdo, 'commitment', $commitmentId, ['fund_id' => (string) $fundB]) === [], 'A commitment can move to another active fund');
    check(same($committed($fundA), 0) && same($committed($fundB), 12500.50), 'Its committed amount moves with it');

    // Only Planned commitments count; others stay visible in history.
    check(edit($pdo, 'commitment', $commitmentId, ['status' => 'Cancelled']) === [], 'Status can change to Cancelled');
    check(get_planning_record($pdo, 'commitment', $commitmentId)['status'] === 'Cancelled', 'Status is saved');
    check(same($committed($fundB), 0), 'A Cancelled commitment no longer counts as committed');
    check(same(getCommitmentsDueTotal($pdo), $dueBefore - 10000), 'A Cancelled commitment is not in commitments due');
    check(same(getFundPlanningTotals($pdo, $fundB)['expected_outflows'], 0), "A Cancelled commitment is not in the fund's expected outflows");
    check(isset(array_column(getCommitments($pdo), null, 'id')[$commitmentId]), 'A Cancelled commitment is still listed');
    check(edit($pdo, 'commitment', $commitmentId, ['status' => 'Completed']) === [] && same($committed($fundB), 0), 'Completed does not count as committed either');
    check(edit($pdo, 'commitment', $commitmentId, ['status' => 'Planned', 'fund_id' => (string) $fundA]) === []
        && same($committed($fundA), 12500.50) && same($committed($fundB), 0), 'Returning it to Planned counts it again');

    // Changes to expected inflows update the planning information used by the forecast.
    $errors = edit($pdo, 'inflow', $inflowId, [
        'name' => 'State grant draw', 'amount' => '7000', 'date' => $day(12),
        'fund_id' => (string) $fundB, 'description' => 'Second draw',
    ]);
    check($errors === [], 'A valid expected inflow edit passes validation');
    $row = get_planning_record($pdo, 'inflow', $inflowId);
    check($row['name'] === 'State grant draw' && same((float) $row['amount'], 7000) && $row['date'] === $day(12)
        && (int) $row['fund_id'] === $fundB && $row['description'] === 'Second draw', 'Inflow source, amount, date, fund, and description are saved');
    check((int) $pdo->query('SELECT COUNT(*) FROM expected_inflows')->fetchColumn() === $inflowCount, 'The existing inflow is updated; no new record is added');
    check(same(getExpectedInflowsTotal($pdo, $day(0), $day(30)), $inflowsBefore + 2000), 'Forecast expected inflows follow the new amount');
    check(same(getFundPlanningTotals($pdo, $fundA)['expected_inflows'], 0) && same(getFundPlanningTotals($pdo, $fundB)['expected_inflows'], 7000),
        "Each fund's expected inflows follow the move");
    check(same($committed($fundA), 12500.50) && same($committed($fundB), 0), 'Editing an inflow does not change committed totals');
    check(edit($pdo, 'inflow', $inflowId, ['status' => 'Received']) === [], 'Inflow status can change to Received');
    check(same(getExpectedInflowsTotal($pdo, $day(0), $day(30)), $inflowsBefore - 5000), 'A Received inflow is not in forecast expected inflows');
    check(same(getFundPlanningTotals($pdo, $fundB)['expected_inflows'], 0), "A Received inflow is not in the fund's expected inflows");
    check(count(getFundExpectedInflows($pdo, $fundB)) === 1, 'A Received inflow is still listed');

    // Invalid amounts, dates, fund references, or required fields are rejected with a message.
    $uncommittedA = (float) getFundDetails($pdo, $fundA)['current_balance'] - $committed($fundA);
    $invalid = [
        'Blank name'                   => ['name' => '   ', 'field' => 'name'],
        'Name too long'                => ['name' => str_repeat('x', COMMITMENT_NAME_MAX + 1), 'field' => 'name'],
        'Missing amount'               => ['amount' => '', 'field' => 'amount'],
        'Zero amount'                  => ['amount' => '0', 'field' => 'amount'],
        'Negative amount'              => ['amount' => '-50', 'field' => 'amount'],
        'Non-numeric amount'           => ['amount' => 'abc', 'field' => 'amount'],
        'Amount with three decimals'   => ['amount' => '10.555', 'field' => 'amount'],
        'Amount over uncommitted cash' => ['amount' => number_format(12500.50 + $uncommittedA + 0.01, 2, '.', ''), 'field' => 'amount'],
        'Missing date'                 => ['date' => '', 'field' => 'date'],
        'Impossible date'              => ['date' => '2026-02-30', 'field' => 'date'],
        'Missing fund'                 => ['fund_id' => '', 'field' => 'fund_id'],
        'Unknown fund'                 => ['fund_id' => '999999', 'field' => 'fund_id'],
        'Archived fund'                => ['fund_id' => (string) $archivedId, 'field' => 'fund_id'],
        'Inflow status on a commitment' => ['status' => 'Expected', 'field' => 'status'],
        'Missing status'               => ['status' => '', 'field' => 'status'],
        'Description too long'         => ['description' => str_repeat('x', COMMITMENT_DESCRIPTION_MAX + 1), 'field' => 'description'],
    ];
    $before = get_planning_record($pdo, 'commitment', $commitmentId);
    foreach ($invalid as $label => $change) {
        $field = $change['field'];
        unset($change['field']);
        $errors = edit($pdo, 'commitment', $commitmentId, $change);
        check(isset($errors[$field]) && $errors[$field] !== '', "$label is rejected with a message");
    }
    check(get_planning_record($pdo, 'commitment', $commitmentId) === $before && same($committed($fundA), 12500.50), 'Rejected edits change nothing');
    $errors = edit($pdo, 'inflow', $inflowId, ['status' => 'Planned']);
    check(isset($errors['status']), 'A commitment status on an inflow is rejected');
    $errors = edit($pdo, 'inflow', $inflowId, ['name' => '']);
    check(isset($errors['name']), 'A blank inflow source is rejected');

    // A commitment may grow into all of its fund's uncommitted cash, and other details
    // can change even when the fund has nothing left uncommitted.
    check(edit($pdo, 'commitment', $commitmentId, ['amount' => number_format(12500.50 + $uncommittedA, 2, '.', '')]) === [],
        "Raising it to use all of the fund's uncommitted cash is accepted");
    check(edit($pdo, 'commitment', $commitmentId, ['name' => 'Paving contract (final)']) === [],
        'Other details can change when the fund has nothing uncommitted');

    // Records on archived funds are identified so the page can keep them read-only.
    // A record can only be saved on an active fund, so archive the fund afterwards.
    $addFund->execute(['Plan Edit Archived Fund']);
    $oldFundId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO commitments (fund_id, amount, commitment_date, name) VALUES (?, 100, ?, 'Old commitment')")
        ->execute([$oldFundId, $day(10)]);
    $oldCommitmentId = (int) $pdo->lastInsertId();
    archive_fund($pdo, $oldFundId);
    check((int) get_planning_record($pdo, 'commitment', $oldCommitmentId)['fund_active'] === 0, 'A record on an archived fund is marked inactive');

    // Editing never creates or modifies a posted transaction, and balances are unchanged.
    check(transactions_snapshot($pdo) === $transactionsBefore, 'No posted transaction was added or changed');
    check(getFundDetails($pdo, $fundA)['current_balance'] === $balanceA, "Fund's balance is unchanged");
    check(same((float) getCashSummary($pdo)['total_cash'], (float) $summaryBefore['total_cash']), 'Dashboard total cash is unchanged');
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
