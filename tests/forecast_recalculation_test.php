<?php
// MER-68: recalculateForecastRun() acceptance tests: the saved run with planning records
// layered on top. No database: uses the TEST FIXTURE in tests/fixtures/forecast/ and
// planning records written here. Nothing is written apart from a temporary file.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/forecast_current_data.php';

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . ": $message" . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

const FIXTURE = __DIR__ . '/fixtures/forecast/combined_forecast.TEST_FIXTURE.json';
const BALANCES = ['ending_balance_known_only', 'ending_balance_with_ml', 'ending_balance_with_ml_lower', 'ending_balance_with_ml_upper'];

$temp = tempnam(sys_get_temp_dir(), 'mer68');

// A planning record as forecast_planning_records() returns it.
function record(string $type, int $id, string $date, float $amount, ?string $status = null, ?string $code = 'GEN'): array
{
    return ['type' => $type, 'id' => $id, 'name' => "Test $type $id", 'amount' => $amount, 'date' => $date,
        'status' => $status ?? PLANNING_TYPES[$type]['statuses'][0], 'fund_id' => 1, 'fund_code' => $code];
}

// Each week's value of $key in cents.
function column(array $run, string $key): array
{
    return array_column($run['weeks'], $key . '_cents');
}

// $after - $before, week by week.
function diff(array $before, array $after): array
{
    return array_map(fn($a, $b) => $b - $a, $before, $after);
}

// The run with the MER-68 additions removed (origin on items, planning_adjustment).
function without_additions(array $run): array
{
    unset($run['planning_adjustment']);
    foreach (['known_items', 'overdue_items'] as $list) {
        $run[$list] = array_map(function ($item) { unset($item['origin']); return $item; }, $run[$list]);
    }
    return $run;
}

// Written as a contract v1.1 file and read back by getForecastRun(): the reader's own checks.
function reader_accepts(array $run): array
{
    global $temp;
    file_put_contents($temp, json_encode(forecast_contract_doc($run), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    return getForecastRun($temp);
}

try {
    echo '=== MER-68 Recalculation Tests ===' . PHP_EOL;

    $saved = getForecastRun(FIXTURE)['run'];
    check(is_array($saved) && $saved['weeks'][2]['first_day'] === '2025-11-15' && $saved['weeks'][2]['last_day'] === '2025-11-21',
        'The fixture loads (week 3 is 2025-11-15 to 2025-11-21)');

    // No planning records: the saved run, plus the additions.
    $run = recalculateForecastRun($saved, []);
    check(without_additions($run) === $saved, 'With no planning records the run is identical to the saved one apart from the added fields');
    check($run['planning_adjustment'] === ['records_applied' => 0, 'records_overdue' => 0,
        'known_inflows_added' => '0.00', 'known_inflows_added_cents' => 0, 'known_outflows_added' => '0.00', 'known_outflows_added_cents' => 0],
        'The adjustment summary says nothing was added');
    check(array_unique(array_column(array_merge($run['known_items'], $run['overdue_items']), 'origin')) === ['saved_run'],
        'Every saved item is marked as coming from the saved run');

    // A commitment in week 3.
    $run = recalculateForecastRun($saved, [record('commitment', 7, '2025-11-18', 12345.67)]);
    foreach (BALANCES as $key) {
        check(diff(column($saved, $key), column($run, $key)) === [0, 0, -1234567, -1234567, -1234567],
            "A week 3 commitment of 12345.67 lowers $key in weeks 3 to 5 by exactly its amount");
    }
    check(diff(column($saved, 'known_outflows'), column($run, 'known_outflows')) === [0, 0, 1234567, 0, 0]
        && column($saved, 'known_inflows') === column($run, 'known_inflows'), 'It raises week 3 known outflows only');
    check(column($saved, 'ml_estimated_net') === column($run, 'ml_estimated_net')
        && column($saved, 'ml_estimated_net_lower') === column($run, 'ml_estimated_net_lower')
        && column($saved, 'ml_estimated_net_upper') === column($run, 'ml_estimated_net_upper'), 'The ML estimates and intervals are unchanged');
    check($run['totals']['known_outflows_cents'] === $saved['totals']['known_outflows_cents'] + 1234567
        && $run['totals']['ending_balance_with_ml_cents'] === $saved['totals']['ending_balance_with_ml_cents'] - 1234567
        && $run['totals']['ending_balance_with_ml_lower_cents'] === $saved['totals']['ending_balance_with_ml_lower_cents'] - 1234567
        && $run['totals']['ending_balance_with_ml_upper_cents'] === $saved['totals']['ending_balance_with_ml_upper_cents'] - 1234567
        && $run['totals']['ml_estimated_net_cents'] === $saved['totals']['ml_estimated_net_cents'], 'The totals follow');
    check($run['weeks'][2]['known_outflows'] === '719369.48' && $run['totals']['ending_balance_with_ml'] === '24885299.03',
        'The money strings match the cents');
    $item = array_values(array_filter($run['known_items'], fn($i) => $i['origin'] === 'planning_records'));
    check($item === [['origin' => 'planning_records', 'planning_id' => 'CF-COMMITMENT-7', 'kind' => 'commitment', 'fund_id' => 'GEN',
        'name' => 'Test commitment 7', 'amount' => '12345.67', 'amount_cents' => 1234567, 'effective_date' => '2025-11-18', 'week' => 3]],
        'The commitment is listed as a known item from the planning records, in week 3');
    check(array_column($run['known_items'], 'effective_date') === ['2025-11-12', '2025-11-17', '2025-11-18', '2025-11-20', '2025-11-21', '2025-11-28', '2025-11-28'],
        'Known items stay in date order');
    check($run['planning_adjustment']['records_applied'] === 1 && $run['planning_adjustment']['known_outflows_added'] === '12345.67'
        && $run['planning_adjustment']['known_inflows_added_cents'] === 0, 'The summary counts it');
    check(reader_accepts($run)['available'] === true, 'The recalculated run passes every rule the reader enforces for a saved run');

    // An expected inflow in week 3.
    $run = recalculateForecastRun($saved, [record('inflow', 7, '2025-11-15', 500.05)]);
    foreach (BALANCES as $key) {
        check(diff(column($saved, $key), column($run, $key)) === [0, 0, 50005, 50005, 50005], "A week 3 expected inflow of 500.05 raises $key in weeks 3 to 5");
    }
    check(diff(column($saved, 'known_inflows'), column($run, 'known_inflows')) === [0, 0, 50005, 0, 0]
        && column($saved, 'known_outflows') === column($run, 'known_outflows'), 'It raises week 3 known inflows only');
    check(array_column(array_filter($run['known_items'], fn($i) => $i['origin'] === 'planning_records'), 'planning_id') === ['CF-INFLOW-7']
        && $run['known_items'][1]['kind'] === 'expected_inflow', 'It is listed as an expected inflow; ids differ from the commitment with the same number');
    check(reader_accepts($run)['available'] === true, 'The run passes the reader\'s rules');

    // A record on the reference date, and one earlier, are overdue.
    $run = recalculateForecastRun($saved, [record('commitment', 8, '2025-10-31', 1000), record('inflow', 9, '2024-01-02', 2000)]);
    check(without_additions($run)['weeks'] === $saved['weeks'] && $run['totals'] === $saved['totals'],
        'Records dated on or before the reference date change no week or total');
    check(array_column($run['overdue_items'], 'planning_id') === ['CF-INFLOW-9', 'CHS-PC-0190', 'CF-COMMITMENT-8']
        && !isset($run['overdue_items'][2]['week']) && $run['overdue_items'][2]['origin'] === 'planning_records',
        'They are listed as overdue items, in date order, without a week');
    check($run['planning_adjustment']['records_applied'] === 0 && $run['planning_adjustment']['records_overdue'] === 2,
        'The summary counts them as overdue, not applied');
    check(reader_accepts($run)['available'] === true, 'The run passes the reader\'s rules');

    // Ignored: after the last day, and statuses that don't count.
    $ignored = [record('commitment', 10, '2025-12-01', 1000), record('inflow', 11, '2026-12-06', 1000)];
    foreach (array_slice(PLANNING_TYPES['commitment']['statuses'], 1) as $i => $status) {
        $ignored[] = record('commitment', 20 + $i, '2025-11-18', 1000, $status);
        $ignored[] = record('commitment', 30 + $i, '2025-10-01', 1000, $status);
    }
    foreach (array_slice(PLANNING_TYPES['inflow']['statuses'], 1) as $i => $status) {
        $ignored[] = record('inflow', 40 + $i, '2025-11-18', 1000, $status);
    }
    $ignored[] = record('commitment', 50, '2025-11-18', 1000, 'Draft');
    $run = recalculateForecastRun($saved, $ignored);
    check(without_additions($run) === $saved && $run['planning_adjustment']['records_applied'] === 0 && $run['planning_adjustment']['records_overdue'] === 0,
        'Records after 2025-11-30 and records that are Completed, Received, Cancelled or another status are ignored');

    // The last forecast day counts; several records in one week add up; exact cents.
    $run = recalculateForecastRun($saved, [
        record('commitment', 60, '2025-11-30', 0.10), record('commitment', 61, '2025-11-29', 0.20),
        record('inflow', 62, '2025-11-29', 0.30), record('inflow', 63, '2025-11-30', 1234567.89),
    ]);
    check(diff(column($saved, 'known_outflows'), column($run, 'known_outflows')) === [0, 0, 0, 0, 30]
        && diff(column($saved, 'known_inflows'), column($run, 'known_inflows')) === [0, 0, 0, 0, 123456819],
        'Several records in week 5 add up exactly (0.10 + 0.20 outflows = 0.30; 0.30 + 1234567.89 inflows)');
    check(diff(column($saved, 'ending_balance_with_ml'), column($run, 'ending_balance_with_ml')) === [0, 0, 0, 0, 123456789]
        && $run['totals']['ending_balance_known_only_cents'] === $saved['totals']['ending_balance_known_only_cents'] + 123456789,
        'Week 5 and the totals move by exactly 1234567.89');
    check($run['planning_adjustment']['records_applied'] === 4 && $run['planning_adjustment']['known_inflows_added'] === '1234568.19'
        && $run['planning_adjustment']['known_outflows_added'] === '0.30', 'The summary adds up in cents');
    check(reader_accepts($run)['available'] === true, 'The run passes the reader\'s rules');

    // Amounts stored as REAL convert like the app's balance code (seed_cents: rounded to the cent).
    $run = recalculateForecastRun($saved, [record('commitment', 70, '2025-11-03', 19.99), record('commitment', 71, '2025-11-03', 0.1 + 0.2)]);
    check(column($run, 'known_outflows')[0] === 2029, 'REAL amounts become whole cents (19.99 + 0.1 + 0.2 = 20.29)');

    // A record whose fund has no code gets FUND-<id>; a blank name gets a label.
    $r = record('inflow', 80, '2025-11-03', 5, null, null);
    $r['name'] = '';
    $run = recalculateForecastRun($saved, [$r]);
    check($run['known_items'][0]['fund_id'] === 'FUND-1' && $run['known_items'][0]['name'] === 'Expected inflow #80',
        'A fund without a code is shown as FUND-<id>, and a blank name as the record type and number');

    // Records that can't be placed.
    foreach (['not a date' => record('commitment', 90, '2025-13-01', 5), 'an unknown type' => ['type' => 'transfer'] + record('commitment', 91, '2025-11-03', 5)] as $what => $bad) {
        try {
            recalculateForecastRun($saved, [$bad]);
            check(false, "A record with $what is refused");
        } catch (RuntimeException $e) {
            check(true, "A record with $what is refused: {$e->getMessage()}");
        }
    }
    $clash = $saved;
    $clash['known_items'][0]['planning_id'] = 'CF-COMMITMENT-92';
    try {
        recalculateForecastRun($clash, [record('commitment', 92, '2025-11-03', 5)]);
        check(false, 'A planning ID that is already in the run is refused');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'rule 6'), 'A planning ID that is already in the run is refused by the contract check: ' . $e->getMessage());
    }
} catch (Throwable $e) {
    $failed++;
    echo 'FAIL: ' . $e->getMessage() . PHP_EOL;
} finally {
    @unlink($temp);
}

echo PHP_EOL . "Tests passed: $passed" . PHP_EOL . "Tests failed: $failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
