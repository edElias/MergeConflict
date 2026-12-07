<?php
// MER-66: Saved Python forecast run reader acceptance tests.
// Run scripts/init_db.php first. Uses the TEST FIXTURE in tests/fixtures/forecast/ and
// temporary copies of it; never touches data/forecast/. The database is only read.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/db.php';
require __DIR__ . '/../public/includes/cash_summary_data.php';
require __DIR__ . '/../public/includes/forecast_run_data.php';

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . ": $message" . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

const FIXTURE = __DIR__ . '/fixtures/forecast/combined_forecast.TEST_FIXTURE.json';

$temp = tempnam(sys_get_temp_dir(), 'mer66');

// Loads the fixture after $change edits it (as decoded JSON arrays); returns the reader's result.
function load_changed(callable $change): array
{
    global $temp;
    $doc = json_decode(file_get_contents(FIXTURE), true);
    $change($doc);
    file_put_contents($temp, json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    return getForecastRun($temp);
}

// The file is rejected for $reason (and $rule), with a message and no numbers.
function check_rejected(array $result, string $reason, ?int $rule, string $what): void
{
    $ok = $result['available'] === false && $result['state'] === 'unavailable' && $result['reason'] === $reason
        && $result['rule'] === $rule && $result['run'] === null
        && str_starts_with((string) $result['message'], 'Forecast unavailable: ');
    check($ok, "$what -> $reason" . ($rule ? " (rule $rule)" : '') . ($ok ? '' : ' [got ' . json_encode(array_diff_key($result, ['run' => 1])) . ']'));
}

try {
    echo '=== MER-66 Acceptance Tests ===' . PHP_EOL;

    $cashBefore = getCashSummary($pdo);
    $fixtureHash = sha1_file(FIXTURE);
    $fixtureTime = filemtime(FIXTURE);

    // A valid run loads with exact values.
    $result = getForecastRun(FIXTURE);
    $run = $result['run'];
    check($result['available'] === true && $result['state'] === 'available' && $result['reason'] === null
        && $result['message'] === null && is_array($run), 'The valid fixture loads as an available run');
    check($run['reference_date'] === '2025-10-31' && $run['generated_at'] === '2026-12-07T00:00:00Z'
        && $run['timezone'] === 'America/Chicago' && $run['horizon_days'] === 30,
        'Reference date, generation time, time zone and horizon are exposed');
    check($run['scenario'] === 'cedar-hollow-demo' && $run['simulated'] === true, 'Scenario name and simulated flag are exposed');
    check($run['dataset'] === ['source_namespace' => 'cedar-hollow-sim-v1', 'version' => '1.0.0', 'preparation_version' => '1.0.0'],
        'Dataset identity is exposed');
    check($run['model']['id'] === 'cedar-hollow-org-residual' && $run['model']['version'] === '1.0.0'
        && $run['model']['artifact_sha256'] === 'f89c85fde42d1bfd7425a8cf6bfbc90b9afe7d60ef76934dcc4b0f3409f82b12'
        && $run['model']['interval_nominal_coverage'] === '0.80', 'Model identity is exposed');
    check($run['starting_cash'] === '21260160.02' && $run['starting_cash_cents'] === 2126016002, 'Starting cash as string and integer cents');
    check(array_column($run['weeks'], 'first_day') === ['2025-11-01', '2025-11-08', '2025-11-15', '2025-11-22', '2025-11-29']
        && array_column($run['weeks'], 'last_day') === ['2025-11-07', '2025-11-14', '2025-11-21', '2025-11-28', '2025-11-30']
        && array_column($run['weeks'], 'days') === [7, 7, 7, 7, 2], 'Five weeks with their dates and day counts');
    check(array_column($run['weeks'], 'ml_estimated_net_cents') === [-18404896, 151467650, 4323977, 16698305, 0]
        && array_column($run['weeks'], 'ml_estimated_net_lower_cents') === [-32611947, 137004200, -10027492, 2346836, 0]
        && array_column($run['weeks'], 'ml_estimated_net_upper_cents') === [-3694355, 166178191, 19034518, 31408846, 0],
        'ML estimated net and its interval are signed integer cents, exactly as saved');
    check(array_column($run['weeks'], 'known_inflows_cents') === [0, 250000000, 0, 30365813, 0]
        && array_column($run['weeks'], 'known_outflows_cents') === [0, 0, 70702381, 0, 0],
        'Known inflows and outflows are positive magnitudes per week');
    check(array_column($run['weeks'], 'ending_balance_known_only_cents') === [2126016002, 2376016002, 2305313621, 2335679434, 2335679434]
        && array_column($run['weeks'], 'ending_balance_with_ml_cents') === [2107611106, 2509078756, 2442700352, 2489764470, 2489764470],
        'Ending balances (known only, and with ML) in cents');
    check(array_column($run['weeks'], 'ending_balance_with_ml_lower_cents') === [2093404055, 2486138898, 2411104210, 2451467588, 2451300025]
        && array_column($run['weeks'], 'ending_balance_with_ml_upper_cents') === [2122321647, 2531439060, 2472396933, 2534444412, 2538091890]
        && $run['weeks'][4]['ending_balance_with_ml_lower'] === '24513000.25' && $run['weeks'][4]['ending_balance_with_ml_upper'] === '25380918.90',
        'The 80% range of the ending balance with ML, as strings and integer cents');
    check($run['weeks'][2]['known_outflows'] === '707023.81' && $run['weeks'][0]['ml_estimated_net'] === '-184048.96',
        'Money strings are kept exactly as saved');
    check(count($run['known_items']) === 6 && $run['known_items'][3]['planning_id'] === 'CHS-PC-0191'
        && $run['known_items'][3]['amount_cents'] === 62202381 && $run['known_items'][3]['week'] === 3,
        'Known items with amounts in cents and their week');
    check(count($run['overdue_items']) === 1 && $run['overdue_items'][0]['amount_cents'] === 49761905
        && $run['overdue_items'][0]['effective_date'] === '2025-10-21', 'Overdue items are listed separately');
    check($run['totals']['known_inflows_cents'] === 280365813 && $run['totals']['known_outflows_cents'] === 70702381
        && $run['totals']['ml_estimated_net_cents'] === 154085036 && $run['totals']['ending_balance_with_ml_cents'] === 2489764470,
        'Totals in cents (overdue items excluded)');
    check($run['totals']['ending_balance_with_ml_lower'] === '24513000.25' && $run['totals']['ending_balance_with_ml_lower_cents'] === 2451300025
        && $run['totals']['ending_balance_with_ml_upper'] === '25380918.90' && $run['totals']['ending_balance_with_ml_upper_cents'] === 2538091890,
        'Totals carry the final ending balance range (week 5\'s)');
    $floats = 0;
    array_walk_recursive($run, function ($v) use (&$floats) { $floats += is_float($v) ? 1 : 0; });
    check($floats === 0, 'No value in the run is a float');

    // File-level failures.
    check_rejected(getForecastRun(__DIR__ . '/fixtures/forecast/no_such_file.json'), 'file_missing', null, 'Missing file');
    check_rejected(getForecastRun(__DIR__ . '/fixtures/forecast'), 'file_unreadable', null, 'A directory instead of a file');
    copy(FIXTURE, $temp);
    chmod($temp, 0000);
    if (!is_readable($temp)) {
        check_rejected(getForecastRun($temp), 'file_unreadable', null, 'A file without read permission');
    } else {
        echo 'SKIP: read-permission test (running as a user who can read any file)' . PHP_EOL;
    }
    chmod($temp, 0600);
    file_put_contents($temp, '{"schema_version": "1.0",');
    check_rejected(getForecastRun($temp), 'invalid_json', null, 'Truncated JSON');
    file_put_contents($temp, '[1, 2]');
    check_rejected(getForecastRun($temp), 'invalid_json', null, 'JSON that is not an object');
    file_put_contents($temp, '');
    check_rejected(getForecastRun($temp), 'invalid_json', null, 'Empty file');

    // Version and structure.
    check_rejected(load_changed(function (&$d) { $d['schema_version'] = '2.0'; }), 'wrong_version', 1, 'schema_version 2.0');
    check_rejected(load_changed(function (&$d) { $d['schema_version'] = '1.0'; }), 'wrong_version', 1, 'schema_version 1.0 (no ending balance range)');
    check_rejected(load_changed(function (&$d) { $d['document'] = 'civicfunds.ml_forecast'; }), 'wrong_version', 1, 'Another document');
    check_rejected(load_changed(function (&$d) { unset($d['schema_version']); }), 'wrong_version', 1, 'No schema_version');
    check_rejected(load_changed(function (&$d) { unset($d['weeks'][2]['ml_estimated_net']); }), 'missing_field', null, 'A week without ml_estimated_net');
    check_rejected(load_changed(function (&$d) { unset($d['weeks'][1]['ending_balance_with_ml_lower']); }), 'missing_field', null, 'A week without ending_balance_with_ml_lower');
    check_rejected(load_changed(function (&$d) { unset($d['totals']['ending_balance_with_ml_upper']); }), 'missing_field', null, 'Totals without ending_balance_with_ml_upper');
    check_rejected(load_changed(function (&$d) { $d['weeks'][0]['ending_balance_with_ml_upper'] = 21223216.47; }), 'wrong_type', null, 'An ending balance bound as a JSON number');
    check_rejected(load_changed(function (&$d) { unset($d['dataset']['version']); }), 'missing_field', null, 'No dataset version');
    check_rejected(load_changed(function (&$d) { unset($d['overdue_items']); }), 'missing_field', null, 'No overdue_items');
    check_rejected(load_changed(function (&$d) { $d['simulated'] = 'true'; }), 'wrong_type', null, 'simulated as a string');
    check_rejected(load_changed(function (&$d) { $d['horizon_days'] = '30'; }), 'wrong_type', null, 'horizon_days as a string');
    check_rejected(load_changed(function (&$d) { $d['starting_cash'] = 21260160.02; }), 'wrong_type', null, 'Money as a JSON number');
    check_rejected(load_changed(function (&$d) { $d['known_items'][0]['amount'] = 2500000; }), 'wrong_type', null, 'Item amount as a JSON number');
    check_rejected(load_changed(function (&$d) { $d['weeks'] = ['week' => 1]; }), 'wrong_type', null, 'weeks as an object');
    check_rejected(load_changed(function (&$d) { $d['model'] = null; }), 'wrong_type', null, 'model as null');
    check_rejected(load_changed(function (&$d) { $d['forecast_by_fund'] = []; }), 'unexpected_field', null, 'An extra top-level field');

    // Values.
    foreach (['21,260,160.02', '21260160.2', '21260160', '$21260160.02', '2.126016002E7', ' 21260160.02', '-0.00'] as $bad) {
        check_rejected(load_changed(function (&$d) use ($bad) { $d['starting_cash'] = $bad; }), 'invalid_value', null, "Money written \"$bad\"");
    }
    check_rejected(load_changed(function (&$d) { $d['reference_date'] = '2025-02-30'; }), 'invalid_value', null, 'A reference date that does not exist');
    check_rejected(load_changed(function (&$d) { $d['reference_date'] = '10/31/2025'; }), 'invalid_value', null, 'A reference date in another format');
    check_rejected(load_changed(function (&$d) { $d['generated_at'] = '2026-12-07 00:00:00'; }), 'invalid_value', null, 'generated_at without T and Z');
    check_rejected(load_changed(function (&$d) { $d['scenario'] = ''; }), 'invalid_value', null, 'An empty scenario');
    check_rejected(load_changed(function (&$d) { $d['known_items'][1]['amount'] = '-37500.00'; }), 'invalid_value', null, 'A negative item amount');

    // Contract rules 2 to 8.
    check_rejected(load_changed(function (&$d) { $d['currency'] = 'EUR'; }), 'rule_violation', 2, 'Currency other than USD');
    check_rejected(load_changed(function (&$d) { $d['horizon_days'] = 31; }), 'rule_violation', 3, 'Horizon of 31 days');
    check_rejected(load_changed(function (&$d) { array_pop($d['weeks']); }), 'rule_violation', 4, 'Four weeks');
    check_rejected(load_changed(function (&$d) { $d['weeks'][] = $d['weeks'][4]; }), 'rule_violation', 4, 'Six weeks');
    check_rejected(load_changed(function (&$d) { $d['weeks'][1]['week'] = 3; }), 'rule_violation', 4, 'Weeks numbered out of order');
    check_rejected(load_changed(function (&$d) { $d['weeks'][0]['first_day'] = '2025-10-31'; $d['weeks'][0]['days'] = 8; }),
        'rule_violation', 4, 'Week 1 starting on the reference date');
    check_rejected(load_changed(function (&$d) { $d['weeks'][2]['first_day'] = '2025-11-16'; $d['weeks'][2]['days'] = 6; }),
        'rule_violation', 4, 'A gap between weeks 2 and 3');
    check_rejected(load_changed(function (&$d) { $d['weeks'][4]['days'] = 3; }), 'rule_violation', 4, 'Week 5 days not matching its dates');
    check_rejected(load_changed(function (&$d) { $d['weeks'][4]['last_day'] = '2025-12-01'; $d['weeks'][4]['days'] = 3; }),
        'rule_violation', 4, 'Week 5 ending after reference date + 30 days');
    check_rejected(load_changed(function (&$d) { $d['weeks'][0]['ml_estimated_net_lower'] = '-100000.00'; }),
        'rule_violation', 5, 'Lower bound above the ML estimate');
    check_rejected(load_changed(function (&$d) { $d['weeks'][1]['ml_estimated_net_upper'] = '1514676.49'; }),
        'rule_violation', 5, 'Upper bound below the ML estimate');
    check_rejected(load_changed(function (&$d) { $d['weeks'][1]['ending_balance_with_ml_lower'] = '25090787.57'; }),
        'rule_violation', 5, 'Ending balance lower bound above the ending balance with ML');
    check_rejected(load_changed(function (&$d) { $d['weeks'][4]['ending_balance_with_ml_upper'] = '24897644.69'; }),
        'rule_violation', 5, 'Ending balance upper bound below the ending balance with ML');
    check_rejected(load_changed(function (&$d) { $d['known_items'][1]['kind'] = 'transfer'; }), 'rule_violation', 6, 'An unknown item kind');
    check_rejected(load_changed(function (&$d) { $d['overdue_items'][0]['kind'] = 'payment'; }), 'rule_violation', 6, 'An unknown overdue item kind');
    check_rejected(load_changed(function (&$d) { $d['overdue_items'][0]['planning_id'] = 'CHS-PI-0180'; }),
        'rule_violation', 6, 'A planning ID in both known and overdue items');
    check_rejected(load_changed(function (&$d) { $d['known_items'][2]['planning_id'] = 'CHS-PC-0186'; }),
        'rule_violation', 6, 'A duplicate planning ID within known items');
    check_rejected(load_changed(function (&$d) { $d['known_items'][1]['week'] = 2; }), 'rule_violation', 6, 'An item placed in the wrong week');
    check_rejected(load_changed(function (&$d) { $d['known_items'][1]['week'] = 6; }), 'rule_violation', 6, 'An item placed in week 6');
    check_rejected(load_changed(function (&$d) { $d['overdue_items'][0]['effective_date'] = '2025-11-01'; }),
        'rule_violation', 6, 'An overdue item dated after the reference date');
    check_rejected(load_changed(function (&$d) { $d['weeks'][2]['known_outflows'] = '707023.80'; }),
        'rule_violation', 7, "A week's known outflows not matching its commitments");
    check_rejected(load_changed(function (&$d) { $d['weeks'][3]['known_inflows'] = '85733.63'; }),
        'rule_violation', 7, "A week's known inflows not matching its expected inflows");
    check_rejected(load_changed(function (&$d) { $d['weeks'][1]['ending_balance_known_only'] = '23760160.03'; }),
        'rule_violation', 7, 'A known-only ending balance off by one cent');
    check_rejected(load_changed(function (&$d) { $d['weeks'][3]['ending_balance_with_ml'] = '23356794.34'; $d['weeks'][3]['ending_balance_with_ml_lower'] = '23000000.00'; }),
        'rule_violation', 7, 'An ending balance with ML that leaves out the ML estimate');
    check_rejected(load_changed(function (&$d) { $d['totals']['ml_estimated_net'] = '1540850.35'; }),
        'rule_violation', 7, 'Total ML estimate not matching the weeks');
    check_rejected(load_changed(function (&$d) { $d['totals']['ending_balance_known_only'] = '23356794.35'; }),
        'rule_violation', 7, "Total ending balance not matching week 5's");
    check_rejected(load_changed(function (&$d) { $d['totals']['ending_balance_with_ml_lower'] = '24513000.24'; }),
        'rule_violation', 7, "Total ending balance lower bound not matching week 5's");
    check_rejected(load_changed(function (&$d) { $d['totals']['ending_balance_with_ml_upper'] = '25344444.12'; }),
        'rule_violation', 7, "Total ending balance upper bound not matching week 5's (week 4's instead)");
    check_rejected(load_changed(function (&$d) { $d['totals']['known_outflows'] = '1204642.86'; }),
        'rule_violation', 7, 'The overdue commitment counted in total known outflows');
    check_rejected(load_changed(function (&$d) { $d['weeks'][0]['known_outflows'] = '497619.05'; }),
        'rule_violation', 7, 'The overdue commitment counted in week 1');
    check_rejected(load_changed(function (&$d) { $d['model']['artifact_sha256'] = strtoupper($d['model']['artifact_sha256']); }),
        'rule_violation', 8, 'Upper-case model hash');
    check_rejected(load_changed(function (&$d) { $d['model']['interval_nominal_coverage'] = '80%'; }),
        'rule_violation', 8, 'Interval coverage written as a percentage');

    // Sign convention: a negative ML estimate decreases the balance; outflows are positive and decrease it.
    $w1 = $run['weeks'][0];
    check($w1['ending_balance_with_ml_cents'] === $run['starting_cash_cents'] + $w1['ml_estimated_net_cents']
        && $w1['ending_balance_with_ml_cents'] < $run['starting_cash_cents'], 'A negative ML estimate lowers the balance');
    $w3 = $run['weeks'][2];
    check($w3['known_outflows_cents'] > 0 && $w3['ending_balance_known_only_cents']
        === $run['weeks'][1]['ending_balance_known_only_cents'] - $w3['known_outflows_cents'], 'Positive known outflows lower the balance');

    // Reading never writes the file or the database.
    check(sha1_file(FIXTURE) === $fixtureHash && filemtime(FIXTURE) === $fixtureTime, 'The forecast file is unchanged after reading');
    check(getCashSummary($pdo) === $cashBefore, 'Organization cash summary is unchanged after reading');
    check(!str_contains(file_get_contents(__DIR__ . '/../public/includes/forecast_run_data.php'), '$pdo'),
        'The reader does not use the database');
} catch (Throwable $e) {
    $failed++;
    echo 'FAIL: ' . $e->getMessage() . PHP_EOL;
} finally {
    @chmod($temp, 0600);
    unlink($temp);
}

echo PHP_EOL . "Tests passed: $passed" . PHP_EOL . "Tests failed: $failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
