<?php
require __DIR__ . '/../public/includes/db.php';

$stmt = $pdo->query("
    SELECT name
    FROM sqlite_master
    WHERE type = 'trigger'
      AND name LIKE '%active_fund%'
    ORDER BY name
");

foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
    echo $name . PHP_EOL;
}

// MER-40: Test that inactive funds cannot receive planning records.
$inactiveFundId = $pdo->query(
    "SELECT id FROM funds WHERE is_active = 0 LIMIT 1"
)->fetchColumn();

if ($inactiveFundId === false) {
    echo "SKIP: No inactive fund available for testing.\n";
} else {
    foreach (['commitments', 'expected_inflows'] as $table) {
        $dateColumn = $table === 'commitments'
            ? 'commitment_date'
            : 'expected_date';

        try {
            // Savepoint ensures the test never leaves a planning record.
            $pdo->exec('SAVEPOINT mer40_test');

            $stmt = $pdo->prepare("
                INSERT INTO $table (fund_id, amount, description, $dateColumn)
                VALUES (?, ?, ?, ?)
            ");

            $stmt->execute([
                $inactiveFundId,
                100,
                'MER-40 validation test',
                '2026-12-15'
            ]);

            echo "FAIL: $table accepted an inactive fund.\n";
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'active fund')) {
                echo "PASS: $table rejected an inactive fund.\n";
            } else {
                echo "FAIL: $table rejected the record for another reason: "
                    . $e->getMessage() . "\n";
            }
        } finally {
            $pdo->exec('ROLLBACK TO SAVEPOINT mer40_test');
            $pdo->exec('RELEASE SAVEPOINT mer40_test');
        }
    }
}

echo "\nMER-40: Current date-validation triggers\n";

$stmt = $pdo->query("
    SELECT name, sql
    FROM sqlite_master
    WHERE type = 'trigger'
      AND name LIKE '%_validate_%'
    ORDER BY name
");

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $trigger) {
    echo "\n" . $trigger['name'] . ":\n";
    echo $trigger['sql'] . "\n";
}

echo "\nSQLite date check:\n";
$result = $pdo->query("
    SELECT date('2026-12-15', '+0 days') AS normalized_date,
           date('2026-12-15', '+0 days') IS NOT '2026-12-15' AS invalid
")->fetch(PDO::FETCH_ASSOC);

print_r($result);