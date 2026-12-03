
<?php
require __DIR__ . '/../public/includes/db.php';

$fundId = $pdo->query(
    "SELECT id FROM funds WHERE is_active = 1 LIMIT 1"
)->fetchColumn();

if ($fundId === false) {
    exit("SKIP: No active fund available.\n");
}

foreach ([
    'commitments' => 'commitment_date',
    'expected_inflows' => 'expected_date'
] as $table => $dateColumn) {

    foreach ([
        'zero amount' => [0, '2026-12-15'],
        'negative amount' => [-100, '2026-12-15'],
        'empty date' => [100, ''],
        'invalid date format' => [100, 'December 15']
    ] as $test => [$amount, $date]) {

        $pdo->exec('SAVEPOINT mer40_constraint_test');

        try {
            $stmt = $pdo->prepare("
                INSERT INTO $table
                    (fund_id, amount, description, $dateColumn)
                VALUES (?, ?, ?, ?)
            ");

            $stmt->execute([
                $fundId,
                $amount,
                'MER-40 constraint test',
                $date
            ]);

            echo "FAIL: $table accepted $test.\n";

        } catch (PDOException $e) {
            echo "PASS: $table rejected $test.\n";

        } finally {
            $pdo->exec(
                'ROLLBACK TO SAVEPOINT mer40_constraint_test'
            );
            $pdo->exec(
                'RELEASE SAVEPOINT mer40_constraint_test'
            );
        }
    }
}


echo "\nMER-40: Default status and index tests\n";

$fundId = $pdo->query(
    "SELECT id FROM funds WHERE is_active = 1 LIMIT 1"
)->fetchColumn();

foreach ([
    'commitments' => ['commitment_date', 'Planned'],
    'expected_inflows' => ['expected_date', 'Expected']
] as $table => [$dateColumn, $expectedStatus]) {

    $pdo->exec('SAVEPOINT mer40_status_test');

    try {
        $stmt = $pdo->prepare("
            INSERT INTO $table (fund_id, amount, description, $dateColumn)
            VALUES (?, ?, ?, ?)
        ");

        $stmt->execute([
            $fundId,
            100,
            'MER-40 status test',
            '2026-12-15'
        ]);

        $recordId = $pdo->lastInsertId();

        $check = $pdo->prepare(
            "SELECT status FROM $table WHERE id = ?"
        );
        $check->execute([$recordId]);

        $actual = $check->fetchColumn();

        echo ($actual === $expectedStatus ? 'PASS' : 'FAIL')
            . ": $table defaults to $expectedStatus\n";

    } catch (Throwable $e) {
        echo "FAIL: $table status test: {$e->getMessage()}\n";
    } finally {
        $pdo->exec('ROLLBACK TO SAVEPOINT mer40_status_test');
        $pdo->exec('RELEASE SAVEPOINT mer40_status_test');
    }
}

$indexes = [
    'idx_commitments_fund_date',
    'idx_commitments_status',
    'idx_inflows_fund_date',
    'idx_inflows_status'
];

foreach ($indexes as $index) {
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM sqlite_master
         WHERE type = 'index' AND name = ?"
    );
    $stmt->execute([$index]);

    echo ((int) $stmt->fetchColumn() === 1 ? 'PASS' : 'FAIL')
        . ": Index $index exists\n";
}
