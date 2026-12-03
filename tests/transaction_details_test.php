<?php
// TRANS-03 (MER-76): View transaction details acceptance tests.
// Run scripts/init_db.php first. All changes (including the temporary source columns
// below) are rolled back, so the database is unchanged.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this test from the terminal.');
}

require __DIR__ . '/../public/includes/db.php';
require __DIR__ . '/../public/includes/transaction_data.php';

$passed = 0;
$failed = 0;

function check(bool $condition, string $message): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . ": $message" . PHP_EOL;
    $condition ? $passed++ : $failed++;
}

function refused(PDO $pdo, string $sql): bool
{
    try {
        $pdo->exec($sql);
        return false;
    } catch (PDOException $e) {
        return str_contains($e->getMessage(), 'read-only');
    }
}

try {
    $pdo->beginTransaction();
    echo '=== TRANS-03 Acceptance Tests ===' . PHP_EOL;

    $pdo->exec("INSERT INTO funds (name, opening_balance, restricted_cash, committed_funds) VALUES ('TD Fund', 0, 0, 0)");
    $fund = (int) $pdo->lastInsertId();

    // Import provenance columns are still being decided (MER-51); add two of the
    // recognized ones for this test only.
    $pdo->exec("ALTER TABLE transactions ADD COLUMN import_source TEXT NOT NULL DEFAULT ''");
    $pdo->exec("ALTER TABLE transactions ADD COLUMN source_record_id TEXT NOT NULL DEFAULT ''");

    $add = $pdo->prepare('INSERT INTO transactions (fund_id, transaction_date, amount, category, description, import_source, source_record_id)
                          VALUES (?, ?, ?, ?, ?, ?, ?)');
    $add->execute([$fund, '2026-04-02', -250.75, 'Supplies', 'TD printer toner', '', '']);
    $manual = (int) $pdo->lastInsertId();
    $add->execute([$fund, '2026-04-03', 182400, 'Property taxes', 'TD county distribution', 'cedar-hollow-seed', 'CH-GEN-0001']);
    $simulated = (int) $pdo->lastInsertId();
    $add->execute([$fund, '2026-04-04', 900, 'Grants', 'TD state grant', 'state-portal-2026', 'SP-77']);
    $imported = (int) $pdo->lastInsertId();

    // Open an individual posted record with its stored fields.
    $t = getTransaction($pdo, $manual);
    check($t !== null, 'An individual transaction can be opened');
    check($t['date'] === '2026-04-02' && $t['fund_name'] === 'TD Fund' && (float) $t['amount'] === -250.75
        && $t['type'] === 'Outflow' && $t['category'] === 'Supplies' && $t['description'] === 'TD printer toner',
        'It has its date, fund, amount, direction, category, and description');
    check((int) $t['id'] === $manual && (int) $t['fund_id'] === $fund, 'It keeps its own id and fund id');
    check(getTransaction($pdo, $simulated)['type'] === 'Inflow', 'An inflow is identified as an inflow');
    check(getTransaction($pdo, PHP_INT_MAX) === null, 'An unknown id opens nothing');

    // Stored source fields are shown as applicable, and simulated imports are identified.
    $o = transaction_origin($t);
    check(!$o['imported'] && !$o['simulated'] && $o['fields'] === [], 'A record entered in CivicFunds has no import source');
    $o = transaction_origin(getTransaction($pdo, $simulated));
    check($o['imported'] && $o['simulated'], 'A Cedar Hollow import is identified as simulated');
    check($o['fields'] === ['Import source' => 'cedar-hollow-seed', 'Source record ID' => 'CH-GEN-0001'],
        'Its import source and source record ID are shown');
    $o = transaction_origin(getTransaction($pdo, $imported));
    check($o['imported'] && !$o['simulated'], 'A non-simulated import is identified as imported, not simulated');
    check(transaction_origin(['description' => 'x'])['imported'] === false,
        'Records without source columns (current schema) count as entered in CivicFunds');

    // Archived funds' transactions can still be opened.
    $pdo->prepare('UPDATE funds SET is_active = 0 WHERE id = ?')->execute([$fund]);
    check((int) getTransaction($pdo, $manual)['fund_is_active'] === 0, "An archived fund's transaction opens and is marked archived");

    // Original values are read-only.
    check(refused($pdo, "UPDATE transactions SET amount = 1 WHERE id = $manual"), 'Changing a value is refused');
    check(refused($pdo, "DELETE FROM transactions WHERE id = $manual"), 'Deleting the transaction is refused');
    $page = file_get_contents(__DIR__ . '/../public/transaction.php');
    check(!preg_match('/<form|<input|<textarea|<select/i', $page), 'The detail page has no form or input to edit values');

    // Return to the history with the same filters.
    $funds = getTransactionFilterFunds($pdo);
    [, $values] = transaction_filters(['id' => '5', 'fund' => (string) $fund, 'type' => 'outflow', 'q' => 'toner & ink'], $funds);
    check(transaction_list_query($values) === 'q=toner+%26+ink&fund=' . $fund . '&type=outflow',
        'The way back keeps the history filters');
    [, $values] = transaction_filters(['type' => 'refund', 'from' => 'bad-date'], $funds);
    check(transaction_list_query($values) === 'from=bad-date', 'An unknown type is dropped from the way back');
    [, $values] = transaction_filters([], $funds);
    check(transaction_list_query($values) === '', 'With no filters the way back is the full history');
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
