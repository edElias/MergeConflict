<?php
// MER-66: The saved forecast run at its real path (data/forecast/cedar_hollow/combined_forecast.json).
// Passes when the file written by the Python combination (MER-65) is present and valid, and
// its ML values are the genuine ML-02 forecast in data/models/cedar_hollow/ for the same
// reference date. Fails, with the reader's reason, when the file is missing or invalid.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/forecast_run_data.php';

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . ": $message" . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

echo '=== MER-66 Saved Forecast Run Tests ===' . PHP_EOL;

$result = getForecastRun();
check($result['available'] === true, 'The saved run at ' . FORECAST_RUN_FILE . ' is present and valid'
    . ($result['available'] ? '' : " [{$result['reason']}: {$result['message']}]"));

if ($result['available']) {
    $run = $result['run'];
    $mlFile = __DIR__ . "/../data/models/cedar_hollow/ml_forecast_{$run['reference_date']}.json";
    $ml = is_file($mlFile) ? json_decode(file_get_contents($mlFile), true) : null;
    check($ml !== null, "The ML-02 forecast for {$run['reference_date']} exists in data/models/cedar_hollow/");
    if ($ml !== null) {
        check($run['model']['id'] === $ml['model_id'] && $run['model']['version'] === $ml['model_version']
            && $run['model']['artifact_sha256'] === $ml['model_artifact_sha256']
            && $run['model']['interval_nominal_coverage'] === $ml['interval']['nominal_coverage'],
            'Model identity matches the ML-02 forecast');
        check($run['dataset']['version'] === $ml['dataset_version'] && $run['dataset']['preparation_version'] === $ml['preparation_version'],
            'Dataset and preparation versions match the ML-02 forecast');
        check($run['simulated'] === ($ml['simulated_history'] ?? null), 'The simulated flag matches the ML-02 forecast');
        $same = count($ml['groups']) === 5;
        foreach ($ml['groups'] as $i => $g) {
            $w = $run['weeks'][$i];
            $same = $same && $w['first_day'] === $g['first_day'] && $w['last_day'] === $g['last_day']
                && $w['ml_estimated_net'] === $g['predicted_residual_net']
                && $w['ml_estimated_net_lower'] === $g['lower'] && $w['ml_estimated_net_upper'] === $g['upper'];
        }
        check($same, 'Every week shows the genuine ML-02 estimate and interval, unchanged');
    }
    $cumFile = __DIR__ . '/../data/models/cedar_hollow/cumulative_interval.json';
    $cum = is_file($cumFile) ? json_decode(file_get_contents($cumFile), true) : null;
    check($cum !== null && $cum['model_artifact_sha256'] === $run['model']['artifact_sha256'],
        'The cumulative interval offsets exist for the same model artifact');
    if ($cum !== null) {
        $same = true;
        foreach ($run['weeks'] as $i => $w) {
            [$low, $high] = $cum['offsets_cents'][(string) ($i + 1)];
            $same = $same && $w['ending_balance_with_ml_lower_cents'] === $w['ending_balance_with_ml_cents'] + $low
                && $w['ending_balance_with_ml_upper_cents'] === $w['ending_balance_with_ml_cents'] + $high;
        }
        check($same, 'Every week\'s ending balance range is the frozen model\'s cumulative interval around it');
    }
}

echo PHP_EOL . "Tests passed: $passed" . PHP_EOL . "Tests failed: $failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
