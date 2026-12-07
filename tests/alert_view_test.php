<?php
// DASH-05 (MER-72): Dashboard alert panel and sidebar alert count.
// Run scripts/init_db.php first. All changes are rolled back, so the database is unchanged.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/db.php';
require __DIR__ . '/../public/includes/alert_view.php';
require __DIR__ . '/../public/includes/data_version.php';

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . ": $message" . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

$day = fn(int $offset) => date('Y-m-d', strtotime("+$offset days"));
$text = fn(string $html) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));

try {
    $pdo->beginTransaction();
    echo '=== DASH-05 Dashboard alert indication Tests ===' . PHP_EOL;
    $pdo->exec("UPDATE commitments SET status = 'Cancelled' WHERE status = 'Planned'");
    $fund = (int) $pdo->query('SELECT id FROM funds WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn();
    $fundName = (string) $pdo->query("SELECT name FROM funds WHERE id = $fund")->fetchColumn();

    // No alerts
    $none = getActiveAlerts($pdo);
    $panel = alert_panel_html($none);
    check(alert_state($none) === 'none', 'With no alerts the state is "none"');
    check(str_contains($text($panel), 'No active alerts') && str_contains($panel, 'bi-check-circle-fill')
        && !str_contains($panel, 'role="alert"'), 'The no-alert panel says so in words, with its own icon, and is not announced');
    check(str_contains($panel, 'href="alerts.php"'), 'The no-alert panel still links to the Alerts page');
    check(alert_nav_badge_html($none) === '', 'The sidebar shows no count when there are no alerts');

    // Active alerts, from the real rules
    $add = $pdo->prepare('INSERT INTO commitments (fund_id, name, amount, commitment_date, status) VALUES (?, ?, ?, ?, ?)');
    $add->execute([$fund, 'AV <b>Bridge</b> repair', 300000, $day(3), 'Planned']);
    $id = (int) $pdo->lastInsertId();
    $one = getActiveAlerts($pdo);
    $panel = alert_panel_html($one);
    check(alert_state($one) === 'active' && $one['count'] === 1, 'A large commitment makes one active alert');
    check(str_contains($panel, 'role="alert"') && str_contains($panel, 'bi-bell-fill') && str_contains($text($panel), '1 active alert'),
        'The active panel is announced, has a bell icon and says how many alerts there are');
    check(str_contains($text($panel), 'Large commitment: AV <b>Bridge</b> repair, $300,000.00 due ' . format_date($day(3))),
        'It names the alert, amount and due date');
    check(!str_contains($panel, '<b>Bridge</b>'), 'Commitment names are escaped');
    check(str_contains($panel, 'href="planning_edit.php?type=commitment&amp;id=' . $id . '"')
        && str_contains($text($panel), 'View all alerts'), 'Each alert opens its details, and the panel links to all alerts');
    $badge = alert_nav_badge_html($one);
    check(str_contains($text($badge), '1, 1 active alert') && str_contains($badge, '<span aria-hidden="true">1</span>'),
        'The sidebar shows the count, with words for screen readers');

    // More alerts than the panel lists
    foreach ([4, 5, 6] as $d) {
        $add->execute([$fund, "AV Large $d", 260000, $day($d), 'Planned']);
    }
    $four = getActiveAlerts($pdo);
    $panel = alert_panel_html($four);
    check($four['count'] === 4 && str_contains($text($panel), '4 active alerts') && str_contains($text($panel), 'and 1 more')
        && !str_contains($panel, 'AV Large 6'), 'The panel lists three alerts and counts the rest');
    check(str_contains($text(alert_nav_badge_html($four)), '4, 4 active alerts'), 'The sidebar count matches the Alerts page');

    // Update when conditions change
    $pdo->exec("UPDATE commitments SET status = 'Completed' WHERE name LIKE 'AV %'");
    check(alert_state(getActiveAlerts($pdo)) === 'none', 'Completing the commitments clears the indicator');

    // The low-balance rule couldn't run
    $bad = getActiveAlerts($pdo, getCurrentForecast($pdo, __DIR__ . '/no_such_forecast.json'));
    $panel = alert_panel_html($bad);
    check(alert_state($bad) === 'unchecked' && str_contains($text($panel), 'could not be fully checked')
        && !str_contains($text($panel), 'No active alerts'), 'A rule that did not run is never shown as "no alerts"');
    check(str_contains($text(alert_nav_badge_html($bad)), 'could not be fully checked'), 'The sidebar flags it too');

    // A low-balance alert reads correctly
    $low = ['rule' => 'ALERT-01', 'first_day' => '2025-11-08', 'last_day' => '2025-11-14', 'amount_cents' => 1234567];
    check(alert_summary($low) === 'Low projected balance: $12,345.67 for Nov 8, 2025 to Nov 14, 2025'
        && alert_link($low) === 'forecast.php', 'A low projected balance alert shows the period and links to the forecast');
} catch (Throwable $e) {
    $failed++;
    echo 'FAIL: ' . $e->getMessage() . PHP_EOL;
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

check(alert_count_label(1) === '1 active alert' && alert_count_label(2) === '2 active alerts', 'Counts read naturally');

echo PHP_EOL . "Tests passed: $passed" . PHP_EOL . "Tests failed: $failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
