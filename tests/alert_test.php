<?php
// ALERT-01 to ALERT-03 (MER-79 to MER-81): Alert rule acceptance tests.
// Run scripts/init_db.php first. All changes are rolled back, so the database is unchanged.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/db.php';
require __DIR__ . '/../public/includes/alert_data.php';
require __DIR__ . '/../public/includes/planning_draft_data.php';

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . ": $message" . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

$day = fn(int $offset) => date('Y-m-d', strtotime(($offset >= 0 ? '+' : '') . "$offset days"));
$names = fn() => array_column(largeCommitmentAlerts($pdo), 'name');

try {
    $pdo->beginTransaction();
    echo '=== ALERT-01 to ALERT-03 Acceptance Tests ===' . PHP_EOL;
    $pdo->exec("UPDATE commitments SET status = 'Cancelled' WHERE status = 'Planned'");
    $pdo->exec("UPDATE expected_inflows SET status = 'Cancelled' WHERE status = 'Expected'");

    $add = $pdo->prepare('INSERT INTO funds (name, opening_balance, restricted_cash, committed_funds) VALUES (?, 50000000, 0, 0)');
    $add->execute(['AL Active Fund']);
    $fund = (int) $pdo->lastInsertId();
    $add->execute(['AL Archived Fund']);
    $archived = (int) $pdo->lastInsertId();
    $cash = fn() => $pdo->query('SELECT COUNT(*), TOTAL(amount) FROM transactions')->fetch(PDO::FETCH_NUM);
    $cashBefore = $cash();

    // ALERT-02
    $c = $pdo->prepare('INSERT INTO commitments (fund_id, name, amount, commitment_date, status) VALUES (?, ?, ?, ?, ?)');
    $c->execute([$fund, 'AL Below', 249999.99, $day(5), 'Planned']);
    $c->execute([$fund, 'AL At', 250000, $day(0), 'Planned']);
    $at = (int) $pdo->lastInsertId();
    $c->execute([$fund, 'AL Above', 250000.01, $day(30), 'Planned']);
    $c->execute([$fund, 'AL Day 31', 900000, $day(31), 'Planned']);
    $c->execute([$fund, 'AL Overdue', 900000, $day(-1), 'Planned']);
    $c->execute([$fund, 'AL Completed', 900000, $day(5), 'Completed']);
    $c->execute([$fund, 'AL Cancelled', 900000, $day(5), 'Cancelled']);
    $c->execute([$archived, 'AL On archived', 900000, $day(5), 'Planned']);
    $pdo->prepare('UPDATE funds SET is_active = 0 WHERE id = ?')->execute([$archived]);
    create_planning_draft($pdo, 'commitment', ['title' => 'AL Draft', 'amount' => '900000', 'planned_date' => $day(5)], $fund);

    check($names() === ['AL At', 'AL Above'],
        'Only Planned commitments at or above the threshold, due today through day 30, on active funds');
    $a = largeCommitmentAlerts($pdo)[0];
    check($a['id'] === $at && $a['amount_cents'] === 25000000 && $a['date'] === $day(0) && $a['fund_name'] === 'AL Active Fund',
        'The alert identifies the commitment, amount, due date and fund');

    // ALERT-03
    $keys = fn() => array_column(getActiveAlerts($pdo)['alerts'], 'key');
    check($keys() === $keys() && $keys() === array_unique($keys()), 'Evaluating again adds no duplicates');
    $set = fn(string $col, $v) => $pdo->prepare("UPDATE commitments SET $col = ? WHERE id = ?")->execute([$v, $at]);
    foreach (['Completed', 'Cancelled'] as $status) {
        $set('status', $status);
        check($names() === ['AL Above'], "$status clears the alert");
        $set('status', 'Planned');
        check($names() === ['AL At', 'AL Above'], 'Back to Planned brings it back');
    }
    $set('amount', 1000);
    check($names() === ['AL Above'], 'Lowering the amount clears the alert');
    $set('amount', 250000);
    $set('commitment_date', $day(45));
    check($names() === ['AL Above'], 'Moving the due date out of the window clears the alert');

    // ALERT-01: the real saved forecast, with planning records applied by getCurrentForecast().
    $pdo->exec("UPDATE commitments SET status = 'Cancelled' WHERE status = 'Planned'");
    $f = getCurrentForecast($pdo);
    check($f['available'] && lowBalanceAlert($f['run']) === null, 'The saved forecast has no low-balance alert');
    $week = $f['run']['weeks'][0];
    $gap = $week['ending_balance_with_ml_cents'] - ALERT_LOW_BALANCE_CENTS;
    $c->execute([$fund, 'AL Forecast', $gap / 100, $week['first_day'], 'Planned']);
    $id = (int) $pdo->lastInsertId();
    check(getActiveAlerts($pdo)['count'] === 0, 'A projected balance exactly at the threshold is not low');
    $pdo->prepare('UPDATE commitments SET amount = ? WHERE id = ?')->execute([($gap + 1) / 100, $id]);
    $r = getActiveAlerts($pdo);
    $low = $r['alerts'][0] ?? [];
    check($r['count'] === 1 && $low['key'] === 'low_balance' && $low['amount_cents'] === ALERT_LOW_BALANCE_CENTS - 1
        && $low['first_day'] === $week['first_day'] && $low['last_day'] === $week['last_day'],
        'One cent below raises one alert with the period and projected balance');
    $many = lowBalanceAlert($f['run'], PHP_INT_MAX);
    check($many['weeks_below'] === 5 && $many['amount_cents'] === min(array_column($f['run']['weeks'], 'ending_balance_with_ml_cents')),
        'Several low weeks make one alert, for the lowest week');
    $pdo->prepare("UPDATE commitments SET status = 'Cancelled' WHERE id = ?")->execute([$id]);
    check(getActiveAlerts($pdo)['count'] === 0, 'The low-balance alert clears when the forecast recovers');

    $bad = getActiveAlerts($pdo, getCurrentForecast($pdo, __DIR__ . '/no_such_forecast.json'));
    check($bad['count'] === 0 && $bad['forecast_error'] !== null, 'A missing forecast is reported, not treated as no alert');
    check($cash() === $cashBefore, 'Alerts change no posted cash');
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
