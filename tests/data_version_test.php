<?php
// DASH-06 (MER-73): The data version changes after every kind of change the pages show, and
// only then. Run scripts/init_db.php first. Every change is rolled back.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/db.php';
require __DIR__ . '/../public/includes/data_version.php';
require __DIR__ . '/../public/includes/transaction_data.php';
require __DIR__ . '/../public/includes/commitment_data.php';

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . ": $message" . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

try {
    $pdo->beginTransaction();
    echo '=== DASH-06 Data version Tests ===' . PHP_EOL;

    $start = data_version($pdo);
    check(preg_match('/^[0-9a-f]{16}$/', $start) === 1, 'The version is a 16-character fingerprint');
    check(data_version($pdo) === $start, 'It stays the same while nothing changes');

    $fundId = (int) $pdo->query('SELECT id FROM funds WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn();
    $seen = [$start];
    $changes = [
        'Posting a transaction' => fn() => create_transaction($pdo, transaction_input([
            'fund_id' => (string) $fundId, 'date' => date('Y-m-d'), 'type' => 'inflow', 'amount' => '10.00',
            'category' => 'Test', 'description' => 'DASH-06 test',
        ])),
        'Adding a commitment' => fn() => create_commitment($pdo, [
            'name' => 'DASH-06 test commitment', 'amount' => '25', 'due_date' => date('Y-m-d', strtotime('+3 days')),
            'fund_id' => (string) $fundId, 'description' => '',
        ]),
        "Changing a commitment's status" => fn() => $pdo->exec(
            "UPDATE commitments SET status = 'Completed' WHERE name = 'DASH-06 test commitment'"),
        'Adding an expected inflow' => fn() => $pdo->prepare(
            "INSERT INTO expected_inflows (fund_id, amount, description, expected_date) VALUES (?, 40, 'DASH-06 test', ?)"
        )->execute([$fundId, date('Y-m-d', strtotime('+4 days'))]),
        'Renaming a fund' => fn() => $pdo->prepare('UPDATE funds SET name = name || ? WHERE id = ?')->execute([' (DASH-06)', $fundId]),
    ];
    foreach ($changes as $what => $change) {
        $change();
        $now = data_version($pdo);
        check(!in_array($now, $seen, true), "$what changes the version");
        $seen[] = $now;
    }

    $pdo->rollBack();
    check(data_version($pdo) === $start, 'Undoing the changes gives the starting version back');
} catch (Throwable $e) {
    $failed++;
    echo 'FAIL: ' . $e->getMessage() . PHP_EOL;
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

// The saved forecast run is part of the version (a new run is a change).
check(in_array('data/forecast/cedar_hollow/combined_forecast.json', DATA_VERSION_FILES, true),
    'The saved forecast run is part of the version');

echo PHP_EOL . "Tests passed: $passed" . PHP_EOL . "Tests failed: $failed" . PHP_EOL;
exit($failed ? 1 : 0);
