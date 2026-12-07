<?php
// ML-04 (MER-67) / DASH-04 (MER-71): Forecast page and dashboard preview.
// Run scripts/init_db.php first. Renders the page body and the preview from the MER-66 TEST
// FIXTURE (never data/forecast/) and from an unavailable run. The database is only read.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/db.php';
require __DIR__ . '/../public/includes/forecast_run_data.php';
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
check(forecast_range($run['totals'], 'ending_balance_with_ml') === null, 'A 1.0 run has no ending-balance range');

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
check(str_contains($page, '<svg class="forecast-chart"') && !str_contains($page, 'forecast-band'),
    'Chart is drawn, with no range band for a 1.0 run');
check(!str_contains($page, 'chart-placeholder') && !str_contains($page, '90 days'), 'No placeholder chart or disabled horizons');

// Week 5 (a weekend) has a real $0.00 ML estimate and is shown as one.
check(preg_match('/Nov 29 – Nov 30, 2025.*?\$0\.00/s', $page) === 1, 'Week 5 shows its $0.00 ML estimate as a normal amount');

// Contract 1.1 adds ending_balance_with_ml_lower/_upper to each week and to totals.
$withRange = $forecast;
foreach ($withRange['run']['weeks'] as &$week) {
    $week['ending_balance_with_ml_lower_cents'] = $week['ending_balance_with_ml_cents'] - 10000000;
    $week['ending_balance_with_ml_upper_cents'] = $week['ending_balance_with_ml_cents'] + 10000000;
}
unset($week);
$withRange['run']['totals']['ending_balance_with_ml_lower_cents'] = 2479764470;
$withRange['run']['totals']['ending_balance_with_ml_upper_cents'] = 2499764470;
$page = render('forecast_detail.php', $withRange, $fundNames);
check(str_contains($page, '80% range (estimate): $24,797,644.70 to $24,997,644.70'), 'A 1.1 run shows the final cash range');
check(str_contains($page, 'forecast-band'), 'A 1.1 run draws the range band');
$preview = render('forecast_preview.php', $withRange);
check(str_contains($preview, '80% range (estimate): $24.80M to $25.00M'), 'The preview shows the final cash range');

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
