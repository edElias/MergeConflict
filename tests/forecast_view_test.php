<?php
// ML-04 (MER-67) / DASH-04 (MER-71): Forecast page and dashboard preview, including the MER-68
// recalculation with app records.
// Run scripts/init_db.php first. Renders the page body and the preview from the MER-66 TEST
// FIXTURE (never data/forecast/) and from an unavailable run. The database is only read.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/db.php';
require __DIR__ . '/../public/includes/forecast_current_data.php';
require __DIR__ . '/../public/includes/forecast_view.php';

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . ": $message" . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

// Output of a page partial for $forecast.
function render(string $partial, array $forecast, array $fundNames = []): string
{
    ob_start();
    require __DIR__ . '/../public/includes/' . $partial;
    return ob_get_clean();
}

const FIXTURE = __DIR__ . '/fixtures/forecast/combined_forecast.TEST_FIXTURE.json';

$forecast = getForecastRun(FIXTURE);
check($forecast['available'], 'The test fixture loads');
$run = $forecast['run'];
$fundNames = forecast_fund_names($pdo);

// Formatting helpers.
check(forecast_currency(2126016002) === '$21,260,160.02', 'Cents format as full currency');
check(forecast_currency(-18404896) === '-$184,048.96', 'Negative cents keep their sign');
check(forecast_currency(0) === '$0.00', 'Zero formats as $0.00');
check(forecast_currency_short(2489764470) === '$24.90M', 'Millions shorten to $24.90M');
check(forecast_currency_short(-18404896) === '-$184.0K', 'Thousands shorten to -$184.0K');
check(forecast_currency_short(95000) === '$950', 'Small amounts stay whole dollars');
check(forecast_range_label($run) === '80% range (estimate)', 'Interval coverage 0.80 reads "80% range (estimate)"');
check(forecast_week_label($run['weeks'][4]) === 'Nov 29 – Nov 30, 2025', 'Week 5 is labeled with its two dates');
check(preg_match('/^Dec 6, 2026, \d{1,2}:\d{2} (AM|PM) CST$/', forecast_generated_label($run)) === 1,
    'Generation time is shown in the run\'s time zone (' . forecast_generated_label($run) . ')');
check(forecast_range($run['weeks'][0], 'ml_estimated_net') === [-32611947, -3694355], 'Weekly ML range is read from cents');
check(forecast_range($run['totals'], 'ending_balance_with_ml') === [2451300025, 2538091890], 'Final cash range is read from cents');
check(forecast_range(['x_cents' => 1], 'x') === null, 'A field without a range gives no range');

// The full forecast page (MER-67).
$page = render('forecast_detail.php', $forecast, $fundNames);
check(str_contains($page, 'Simulated scenario: cedar-hollow-demo'), 'Page names the simulated scenario');
check(str_contains($page, 'Reference date:') && str_contains($page, 'Oct 31, 2025'), 'Page shows the reference date');
check(str_contains($page, 'Generated:'), 'Page shows when the run was generated');
check(substr_count($page, '<tr>') >= 6 && str_contains($page, 'Nov 1 – Nov 7, 2025'), 'Page lists the weeks');
foreach ($run['weeks'] as $week) {
    check(str_contains($page, forecast_currency($week['ending_balance_with_ml_cents'])),
        "Week {$week['week']} ending balance with ML is shown");
}
check(str_contains($page, '$24,897,644.70') && str_contains($page, '$23,356,794.34'),
    'Projected final cash is shown with and without the ML estimate');
check(str_contains($page, 'Known activity') && str_contains($page, 'ML estimated net'),
    'Known activity and the ML estimate have separate summaries');
check(str_contains($page, 'Estimate</span>'), 'The ML figures are labeled as an estimate');
check(str_contains($page, 'not a') && str_contains($page, 'guarantee'), 'Page says estimates are not guarantees');
check(str_contains($page, '2025 general obligation bond proceeds, draw 2'), 'Known items are listed');
check(str_contains($page, 'Overdue as of') && str_contains($page, 'not included in any week or total'),
    'Overdue items are listed apart, as not counted');
check(!isset($fundNames['CAP']) || str_contains($page, $fundNames['CAP']), 'Fund codes are shown as fund names');
check(str_contains($page, '<svg class="forecast-chart"') && str_contains($page, 'forecast-band'),
    'Chart is drawn with the range band');
check(str_contains($page, '80% range (estimate): $24,513,000.25 to $25,380,918.90'), 'Page shows the final cash range');

// Hover readout data: one point per date, already formatted, matching the run.
preg_match('/data-forecast-chart="([^"]+)"/', $page, $m);
$hover = json_decode(html_entity_decode($m[1] ?? ''), true);
check(count($hover['points'] ?? []) === 6, 'Chart carries hover values for the reference date and the five week ends');
$lastPoint = end($hover['points']);
check(($hover['points'][0]['ml'] ?? null) === '$21,260,160.02' && $hover['points'][0]['range'] === null,
    'The first hover point is the starting cash, with no range');
check($lastPoint['title'] === 'Nov 30, 2025' && $lastPoint['ml'] === '$24,897,644.70' && $lastPoint['known'] === '$23,356,794.34'
    && $lastPoint['range'] === '$24,513,000.25 to $25,380,918.90' && $hover['range_label'] === '80% range (estimate)',
    'The last hover point shows the projected cash, its range, and the known-only balance');
check(!str_contains($page, 'chart-placeholder') && !str_contains($page, '90 days'), 'No placeholder chart or disabled horizons');

// Week 5 (a weekend) has a real $0.00 ML estimate and is shown as one.
check(preg_match('/Nov 29 – Nov 30, 2025.*?\$0\.00/s', $page) === 1, 'Week 5 shows its $0.00 ML estimate as a normal amount');

// Without a range (a run with the ending-balance range removed), none is shown or drawn.
$noRange = $forecast;
foreach ($noRange['run']['weeks'] as &$week) {
    unset($week['ending_balance_with_ml_lower_cents'], $week['ending_balance_with_ml_upper_cents']);
}
unset($week);
unset($noRange['run']['totals']['ending_balance_with_ml_lower_cents'], $noRange['run']['totals']['ending_balance_with_ml_upper_cents']);
$page = render('forecast_detail.php', $noRange, $fundNames);
check(!str_contains($page, 'forecast-band') && !str_contains($page, 'range (estimate):'), 'No range is shown when the run has none');

// MER-68: an app commitment dated in the forecast period is added, labeled, and moves the balances.
$current = $forecast;
$current['run'] = recalculateForecastRun($run, [[
    'type' => 'commitment', 'id' => 9001, 'name' => 'Test road salt contract', 'amount' => 1000.00,
    'date' => '2025-11-18', 'status' => 'Planned', 'fund_id' => 1, 'fund_code' => 'GEN',
]]);
$page = render('forecast_detail.php', $current, $fundNames);
check(str_contains($page, 'Test road salt contract <span class="badge text-bg-light border ms-1">Added in CivicFunds</span>'),
    'An app record is listed and labeled "Added in CivicFunds"');
check(preg_match('/Updated with 1 commitment or expected inflow\s+entered in CivicFunds/', $page) === 1, 'Page says it was updated with app records');
check(str_contains($page, '$24,896,644.70'), 'Projected final cash drops by the $1,000.00 commitment');
check(!str_contains(render('forecast_detail.php', ['run' => recalculateForecastRun($run, [])] + $forecast, $fundNames), 'Added in CivicFunds'),
    'With no app records in range, no item is labeled as added');

// The preview shows the range too.
$preview = render('forecast_preview.php', $forecast);
check(str_contains($preview, '80% range (estimate): $24.51M to $25.38M'), 'The preview shows the final cash range');

// The dashboard preview (MER-71).
$preview = render('forecast_preview.php', $forecast);
check(str_contains($preview, 'Simulated: cedar-hollow-demo') && str_contains($preview, 'As of Oct 31, 2025'),
    'Preview names the scenario and reference date');
check(str_contains($preview, '$24,897,644.70'), 'Preview shows projected final cash from the same run');
check(str_contains($preview, 'Known only: $23,356,794.34'), 'Preview shows the known-only final cash apart');
check(substr_count($preview, '<th scope="row"') === 5, 'Preview has one row per week');
check(str_contains($preview, 'href="forecast.php"'), 'Preview links to the full forecast');

// Unavailable: the reason, and no forecast numbers.
$missing = getForecastRun(__DIR__ . '/fixtures/forecast/does_not_exist.json');
foreach (['forecast_detail.php' => 'Page', 'forecast_preview.php' => 'Preview'] as $partial => $what) {
    $html = render($partial, $missing);
    check(str_contains($html, 'Forecast unavailable') && str_contains($html, 'no saved forecast run was found'),
        "$what says the forecast is unavailable and why");
    check(preg_match('/\$\d/', $html) === 0 && !str_contains($html, '<svg'), "$what shows no forecast numbers or chart");
}

echo PHP_EOL . "Tests passed: $passed" . PHP_EOL . "Tests failed: $failed" . PHP_EOL;
exit($failed ? 1 : 0);
