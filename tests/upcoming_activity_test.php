<?php
// DASH-03 (MER-70): Upcoming financial activity acceptance tests.
// Run scripts/init_db.php first. All changes are rolled back, so the database is unchanged.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/db.php';
require __DIR__ . '/../public/includes/upcoming_activity_data.php';
require __DIR__ . '/../public/includes/expected_inflow_data.php';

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
    return abs($a - $b) < 0.005;
}

// Names of this test's records (prefix UA) in a group's displayed items.
function names(array $group): array
{
    return array_values(array_filter(array_column($group['items'], 'name'), fn($n) => str_starts_with($n, 'UA ')));
}

$day = fn(int $offset) => date('Y-m-d', strtotime(($offset >= 0 ? '+' : '') . "$offset days"));

try {
    $pdo->beginTransaction();
    echo '=== DASH-03 Acceptance Tests ===' . PHP_EOL;

    // Start from a clean window: only this test's records are upcoming.
    $pdo->exec("UPDATE commitments SET status = 'Cancelled' WHERE status = 'Planned'");
    $pdo->exec("UPDATE expected_inflows SET status = 'Cancelled' WHERE status = 'Expected'");

    $add = $pdo->prepare("INSERT INTO funds (name, opening_balance, restricted_cash, committed_funds) VALUES (?, 100000, 0, 0)");
    $add->execute(['UA Active Fund']);
    $fund = (int) $pdo->lastInsertId();
    $add->execute(['UA Archived Fund']);
    $archived = (int) $pdo->lastInsertId();

    $c = $pdo->prepare('INSERT INTO commitments (fund_id, name, amount, commitment_date, status) VALUES (?, ?, ?, ?, ?)');
    $c->execute([$fund, 'UA Soon', 1000, $day(2), 'Planned']);
    $c->execute([$fund, 'UA Big', 9000, $day(20), 'Planned']);
    $c->execute([$fund, 'UA Today', 50, $day(0), 'Planned']);
    $c->execute([$fund, 'UA Day 30', 70, $day(30), 'Planned']);
    $c->execute([$fund, 'UA Day 31', 5000, $day(31), 'Planned']);     // outside the window
    $c->execute([$fund, 'UA Overdue', 5000, $day(-1), 'Planned']);    // in the past
    $c->execute([$fund, 'UA Done', 7000, $day(5), 'Completed']);      // not eligible
    $c->execute([$fund, 'UA Cancelled', 7000, $day(5), 'Cancelled']); // not eligible
    $c->execute([$archived, 'UA On archived', 8000, $day(6), 'Planned']);
    $i = $pdo->prepare('INSERT INTO expected_inflows (fund_id, source, amount, expected_date, status) VALUES (?, ?, ?, ?, ?)');
    $i->execute([$fund, 'UA Grant', 3000, $day(10), 'Expected']);
    $i->execute([$fund, 'UA Received', 4000, $day(3), 'Received']);   // not eligible
    $pdo->prepare('UPDATE funds SET is_active = 0 WHERE id = ?')->execute([$archived]);

    $u = getUpcomingActivity($pdo);

    // Eligible inflows and commitments are shown separately for the next 30 days.
    check(names($u['commitment']) === ['UA Today', 'UA Soon', 'UA Big', 'UA Day 30'],
        'Commitments due today through day 30 are listed, soonest first');
    check(names($u['inflow']) === ['UA Grant'], 'Expected inflows are listed separately');
    check($u['from'] === $day(0) && $u['to'] === $day(30), 'The window is today through 30 days from today');

    // Database values; inactive records excluded.
    $all = array_merge(names($u['commitment']), names($u['inflow']));
    check(!array_intersect($all, ['UA Done', 'UA Cancelled', 'UA Received']), 'Completed, Cancelled, and Received records are left out');
    check(!in_array('UA On archived', $all, true), "An archived fund's records are left out");
    check(!array_intersect($all, ['UA Overdue', 'UA Day 31']), 'Past-due and later records are left out');

    // Totals.
    check(same($u['commitment']['total'], 10120) && $u['commitment']['count'] === 4, 'Commitments due total and count');
    check(same($u['inflow']['total'], 3000) && $u['inflow']['count'] === 1, 'Expected inflows total and count');
    check(same($u['commitment']['total'], getCommitmentsDueTotal($pdo))
        && same($u['inflow']['total'], getExpectedInflowsTotal($pdo, $u['from'], $u['to'])),
        'Totals match the Inflows & Commitments page totals');

    // Nearest and largest items are identified.
    $ids = array_column($u['commitment']['items'], 'id', 'name');
    check($u['commitment']['nearest_id'] === (int) $ids['UA Today'], 'The soonest commitment is identified');
    check($u['commitment']['largest_id'] === (int) $ids['UA Big'], 'The largest commitment is identified');
    check($u['inflow']['nearest_id'] === $u['inflow']['largest_id'], 'A single record is both soonest and largest');

    // The list is limited, but the largest record is always shown.
    $few = getUpcomingActivity($pdo, 30, 2);
    check(names($few['commitment']) === ['UA Today', 'UA Soon', 'UA Big'] && $few['commitment']['more'] === 1,
        'With a short list, the largest is added and the rest are counted as more');

    // Records link to planning details.
    $rec = get_planning_record($pdo, 'commitment', (int) $ids['UA Big']);
    check($rec !== null && $rec['name'] === 'UA Big', 'Each listed record opens its own details');

    // Nothing in the window.
    $pdo->exec("UPDATE commitments SET status = 'Cancelled' WHERE status = 'Planned'");
    $pdo->exec("UPDATE expected_inflows SET status = 'Cancelled' WHERE status = 'Expected'");
    $empty = getUpcomingActivity($pdo);
    check($empty['commitment']['count'] === 0 && $empty['commitment']['items'] === [] && $empty['commitment']['nearest_id'] === null
        && same($empty['inflow']['total'], 0), 'An empty window has zero totals and no items');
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
