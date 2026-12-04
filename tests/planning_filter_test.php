<?php
// PLAN-05 (MER-74): View and filter planning records acceptance tests.
// Run scripts/init_db.php first. All changes are rolled back, so the database is unchanged.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/db.php';
require __DIR__ . '/../public/includes/planning_list_data.php';

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . ": $message" . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

// Names of the listed test records (prefix PF), in the order shown.
function shown(PDO $pdo, array $get): array
{
    [$filters] = planning_filters($get, getPlanningFilterFunds($pdo));
    $names = array_column(getPlanningRecords($pdo, $filters), 'name');
    return array_values(array_filter($names, fn($n) => str_starts_with($n, 'PF ')));
}

try {
    $pdo->beginTransaction();
    echo '=== PLAN-05 Acceptance Tests ===' . PHP_EOL;

    $add = $pdo->prepare("INSERT INTO funds (name, opening_balance, restricted_cash, committed_funds) VALUES (?, 100000, 0, 0)");
    $add->execute(['PF Fund A']);
    $a = (int) $pdo->lastInsertId();
    $add->execute(['PF Fund B']);
    $b = (int) $pdo->lastInsertId();

    $c = $pdo->prepare('INSERT INTO commitments (fund_id, name, amount, commitment_date, status) VALUES (?, ?, ?, ?, ?)');
    $c->execute([$a, 'PF Paving', 5000, '2027-03-10', 'Planned']);
    $c->execute([$a, 'PF Old repair', 800, '2027-01-05', 'Completed']);
    $c->execute([$b, 'PF Cancelled study', 2500, '2027-02-20', 'Cancelled']);
    $i = $pdo->prepare('INSERT INTO expected_inflows (fund_id, source, amount, expected_date, status) VALUES (?, ?, ?, ?, ?)');
    $i->execute([$a, 'PF Grant', 9000, '2027-02-01', 'Expected']);
    $i->execute([$b, 'PF Tax receipt', 300, '2027-03-15', 'Received']);

    // Display commitments and expected inflows together (default: soonest first).
    $all = shown($pdo, []);
    check($all === ['PF Old repair', 'PF Grant', 'PF Cancelled study', 'PF Paving', 'PF Tax receipt'],
        'Commitments and expected inflows are listed together, soonest first');

    // Filter by fund, type, status, and date range.
    check(shown($pdo, ['type' => 'inflow']) === ['PF Grant', 'PF Tax receipt'], 'Type filter: expected inflows');
    check(shown($pdo, ['type' => 'commitment']) === ['PF Old repair', 'PF Cancelled study', 'PF Paving'], 'Type filter: commitments');
    check(shown($pdo, ['fund' => (string) $b]) === ['PF Cancelled study', 'PF Tax receipt'], 'Fund filter');
    check(shown($pdo, ['status' => 'Cancelled']) === ['PF Cancelled study'], 'Status filter');
    check(shown($pdo, ['status' => 'Received']) === ['PF Tax receipt'], 'Status filter works for inflow statuses');
    check(shown($pdo, ['from' => '2027-02-01', 'to' => '2027-03-10']) === ['PF Grant', 'PF Cancelled study', 'PF Paving'],
        'Date range includes both end dates');

    // Filters combine, and results match them.
    check(shown($pdo, ['type' => 'commitment', 'fund' => (string) $a, 'status' => 'Planned']) === ['PF Paving'],
        'Type, fund, and status combine');
    check(shown($pdo, ['type' => 'inflow', 'status' => 'Planned']) === [], 'An impossible combination shows nothing');
    [$filters] = planning_filters(['fund' => (string) $a, 'from' => '2027-02-01'], getPlanningFilterFunds($pdo));
    $rows = array_filter(getPlanningRecords($pdo, $filters), fn($r) => str_starts_with($r['name'], 'PF '));
    check($rows !== [] && array_filter($rows, fn($r) => (int) $r['fund_id'] !== $a || $r['date'] < '2027-02-01') === [],
        'Every displayed record matches the selected filters');

    // Sorting.
    check(shown($pdo, ['sort' => 'date_desc']) === array_reverse($all), 'Sort: latest first');
    check(shown($pdo, ['sort' => 'amount_desc']) === ['PF Grant', 'PF Paving', 'PF Cancelled study', 'PF Old repair', 'PF Tax receipt'],
        'Sort: largest amount first');
    check(shown($pdo, ['sort' => 'name']) === ['PF Cancelled study', 'PF Grant', 'PF Old repair', 'PF Paving', 'PF Tax receipt'],
        'Sort: name A-Z');
    check(shown($pdo, ['sort' => 'bogus']) === $all, 'An unknown sort falls back to soonest first');

    // Historical records are kept and distinguished; records open on their detail page.
    check(in_array('PF Old repair', $all, true) && in_array('PF Tax receipt', $all, true), 'Completed and Received records stay listed');
    check(planning_status_is_closed('commitment', 'Completed') && planning_status_is_closed('inflow', 'Cancelled')
        && !planning_status_is_closed('commitment', 'Planned') && !planning_status_is_closed('inflow', 'Expected'),
        'Finished statuses are marked as history; Planned and Expected are not');
    $row = array_values(array_filter(getPlanningRecords($pdo), fn($r) => $r['name'] === 'PF Grant'))[0];
    check(get_planning_record($pdo, $row['type'], (int) $row['id'])['name'] === 'PF Grant', 'A listed record opens its own details');

    // Planning records are not postings, and archived funds' records leave the list.
    $before = (int) $pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn();
    getPlanningRecords($pdo, ['status' => 'Completed']);
    check((int) $pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn() === $before, 'Listing never creates posted transactions');
    $pdo->prepare('UPDATE funds SET is_active = 0 WHERE id = ?')->execute([$b]);
    check(shown($pdo, []) === ['PF Old repair', 'PF Grant', 'PF Paving'], "An archived fund's records leave the active list");

    // Invalid values are ignored with a message; clearing returns the full list.
    $funds = getPlanningFilterFunds($pdo);
    [$filters, $values, $errors] = planning_filters(['fund' => (string) $b, 'status' => 'Lost', 'from' => '2027-13-01'], $funds);
    check(array_keys($filters) === ['sort'] && isset($errors['fund'], $errors['from']) && $values['status'] === '',
        'An archived fund, unknown status, or invalid date is not applied');
    [$filters, , $errors] = planning_filters(['from' => '2027-03-01', 'to' => '2027-01-01'], $funds);
    check(!isset($filters['from']) && isset($errors['to']), 'An end date before the start date is not applied, with a message');
    check(shown($pdo, ['type' => '', 'fund' => '', 'status' => '', 'from' => '', 'to' => '']) === shown($pdo, []),
        'Empty (cleared) filters show the full list');
    check(planning_list_query(['type' => 'inflow', 'status' => 'Expected', 'sort' => 'date'], ['type' => '']) === 'status=Expected',
        'Switching type tabs keeps the other filters');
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
