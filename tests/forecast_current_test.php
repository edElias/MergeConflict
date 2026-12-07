<?php
// MER-68: getCurrentForecast() acceptance tests against the app database.
// Run scripts/init_db.php first. Uses the TEST FIXTURE in tests/fixtures/forecast/ as the
// saved run. All database changes are rolled back, so the database is unchanged.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/db.php';
require __DIR__ . '/../public/includes/forecast_current_data.php';
require __DIR__ . '/../public/includes/fund_archive_data.php';

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . ": $message" . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

const FIXTURE = __DIR__ . '/fixtures/forecast/combined_forecast.TEST_FIXTURE.json';

// Week by week change of $key in cents between two runs.
function moved(array $before, array $after, string $key): array
{
    return array_map(fn($a, $b) => $b - $a, array_column($before['weeks'], $key . '_cents'), array_column($after['weeks'], $key . '_cents'));
}

// The item with this planning ID, or null.
function item(array $run, string $id): ?array
{
    foreach (array_merge($run['known_items'], $run['overdue_items']) as $item) {
        if ($item['planning_id'] === $id) {
            return $item;
        }
    }
    return null;
}

try {
    $pdo->beginTransaction();
    echo '=== MER-68 Current Forecast Tests ===' . PHP_EOL;

    $before = getCurrentForecast($pdo, FIXTURE);
    check($before['available'] === true && array_keys($before) === array_keys(getForecastRun(FIXTURE)),
        'With the database as it is, the forecast is available in the same shape as getForecastRun()');
    $base = $before['run'];
    echo "  (planning records already applied: {$base['planning_adjustment']['records_applied']}, overdue: {$base['planning_adjustment']['records_overdue']})" . PHP_EOL;

    $fund = (int) $pdo->query("SELECT id FROM funds WHERE is_active = 1 AND fund_code IS NOT NULL ORDER BY id LIMIT 1")->fetchColumn();
    $code = $pdo->query("SELECT fund_code FROM funds WHERE id = $fund")->fetchColumn();

    // Add a commitment in week 3 (2025-11-15 to 2025-11-21) the way the Add Commitment page does.
    $id = create_commitment($pdo, ['fund_id' => (string) $fund, 'name' => 'MER-68 test commitment', 'amount' => '4321.09',
        'due_date' => '2025-11-18', 'description' => '']);
    $run = getCurrentForecast($pdo, FIXTURE)['run'];
    check(moved($base, $run, 'ending_balance_with_ml') === [0, 0, -432109, -432109, -432109]
        && moved($base, $run, 'ending_balance_with_ml_lower') === [0, 0, -432109, -432109, -432109]
        && moved($base, $run, 'known_outflows') === [0, 0, 432109, 0, 0],
        'Adding a commitment dated 2025-11-18 lowers weeks 3 to 5 and the range by 4321.09 and raises week 3 outflows');
    check($run['totals']['ending_balance_known_only_cents'] === $base['totals']['ending_balance_known_only_cents'] - 432109
        && $run['planning_adjustment']['records_applied'] === $base['planning_adjustment']['records_applied'] + 1,
        'The totals and the summary follow');
    check(item($run, "CF-COMMITMENT-$id") === ['origin' => 'planning_records', 'planning_id' => "CF-COMMITMENT-$id", 'kind' => 'commitment',
        'fund_id' => $code, 'name' => 'MER-68 test commitment', 'amount' => '4321.09', 'amount_cents' => 432109,
        'effective_date' => '2025-11-18', 'week' => 3], "It is listed in week 3 with its fund code ($code)");

    // Edit it the way the edit page does: new amount and a date in week 4.
    $record = get_planning_record($pdo, 'commitment', $id);
    update_planning_record($pdo, 'commitment', $record, ['name' => 'MER-68 test commitment', 'amount' => '1000.50',
        'date' => '2025-11-25', 'fund_id' => (string) $fund, 'description' => '', 'status' => 'Planned']);
    $run = getCurrentForecast($pdo, FIXTURE)['run'];
    check(moved($base, $run, 'ending_balance_known_only') === [0, 0, 0, -100050, -100050]
        && moved($base, $run, 'known_outflows') === [0, 0, 0, 100050, 0] && item($run, "CF-COMMITMENT-$id")['week'] === 4,
        'Editing it to 1000.50 on 2025-11-25 moves the change to week 4 at the new amount');

    // Completed: it no longer counts.
    update_planning_record($pdo, 'commitment', get_planning_record($pdo, 'commitment', $id), ['name' => 'MER-68 test commitment',
        'amount' => '1000.50', 'date' => '2025-11-25', 'fund_id' => (string) $fund, 'description' => '', 'status' => 'Completed']);
    $run = getCurrentForecast($pdo, FIXTURE)['run'];
    check($run === $base, 'Marking it Completed drops it out: the forecast is as before');

    // An expected inflow, then its fund archived.
    $pdo->prepare("INSERT INTO expected_inflows (fund_id, source, amount, expected_date, description, status) VALUES (?, ?, ?, ?, '', 'Expected')")
        ->execute([$fund, 'MER-68 test inflow', 2500.25, '2025-11-03']);
    $inflow = (int) $pdo->lastInsertId();
    $run = getCurrentForecast($pdo, FIXTURE)['run'];
    check(moved($base, $run, 'ending_balance_with_ml_upper') === [250025, 250025, 250025, 250025, 250025]
        && moved($base, $run, 'known_inflows') === [250025, 0, 0, 0, 0] && item($run, "CF-INFLOW-$inflow")['kind'] === 'expected_inflow',
        'Adding an expected inflow dated 2025-11-03 raises weeks 1 to 5 by 2500.25');
    $pdo->prepare("UPDATE expected_inflows SET status = 'Received' WHERE id = ?")->execute([$inflow]);
    check(getCurrentForecast($pdo, FIXTURE)['run'] === $base, 'Marking it Received drops it out');
    $pdo->prepare("UPDATE expected_inflows SET status = 'Expected' WHERE id = ?")->execute([$inflow]);
    archive_fund($pdo, $fund);
    $run = getCurrentForecast($pdo, FIXTURE)['run'];
    check(item($run, "CF-INFLOW-$inflow") === null && moved($base, $run, 'known_inflows') === [0, 0, 0, 0, 0],
        'Records on an archived fund do not count, as on the planning pages');
    reactivate_fund($pdo, $fund);

    // Overdue and outside the window.
    $pdo->prepare("INSERT INTO expected_inflows (fund_id, source, amount, expected_date, description, status) VALUES (?, ?, ?, ?, '', 'Expected')")
        ->execute([$fund, 'MER-68 overdue inflow', 75, '2025-10-31']);
    $overdue = (int) $pdo->lastInsertId();
    $later = create_commitment($pdo, ['fund_id' => (string) $fund, 'name' => 'MER-68 later', 'amount' => '75', 'due_date' => '2025-12-01', 'description' => '']);
    $run = getCurrentForecast($pdo, FIXTURE)['run'];
    check(item($run, "CF-INFLOW-$overdue") !== null && !isset(item($run, "CF-INFLOW-$overdue")['week'])
        && item($run, "CF-COMMITMENT-$later") === null && moved($base, $run, 'ending_balance_with_ml') === array_fill(0, 5, 250025)
        && $run['totals']['known_inflows_cents'] === $base['totals']['known_inflows_cents'] + 250025,
        'A record on the reference date is listed as overdue and counted nowhere; one after 2025-11-30 is ignored');

    // An unavailable saved run passes through unchanged.
    $missing = __DIR__ . '/fixtures/forecast/no_such_file.json';
    check(getCurrentForecast($pdo, $missing) === getForecastRun($missing), 'An unavailable saved run is returned unchanged (file_missing)');

    // A failed recalculation: a database without the planning tables.
    $broken = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $result = getCurrentForecast($broken, FIXTURE);
    check($result['available'] === false && $result['state'] === 'unavailable' && $result['reason'] === 'recalculation_failed'
        && $result['rule'] === null && $result['run'] === null
        && str_starts_with($result['message'], 'Forecast unavailable: the forecast could not be updated with the current commitments and expected inflows: the commitments and expected inflows could not be read from the database'),
        'A database error gives recalculation_failed, a plain message and no numbers: ' . $result['message']);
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
