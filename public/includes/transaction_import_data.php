<?php

require_once __DIR__ . '/../../scripts/seed_contract.php';

// MER-56: Look up active funds by the codes used in transaction CSVs.
function getTransactionImportFunds(PDO $pdo): array
{
    $funds = $pdo->query(
        'SELECT id, fund_code, opening_balance_date
         FROM funds
         WHERE is_active = 1 AND fund_code IS NOT NULL'
    )->fetchAll(PDO::FETCH_ASSOC);

    return array_column($funds, null, 'fund_code');
}

// MER-56: Validate the file and separate valid rows from rejected rows.
function validateTransactionImport(PDO $pdo, string $path, string $source): array
{
    $source = trim($source);
    if ($source === '') {
        throw new InvalidArgumentException('Enter an import source.');
    }

    $csv = seed_read_csv($path);
    $headerError = seed_header_error($csv['header'], SEED_TRANSACTION_COLUMNS);
    if ($headerError !== null) {
        throw new InvalidArgumentException($headerError);
    }

    $funds = getTransactionImportFunds($pdo);
    $openingDates = [];
    foreach ($funds as $code => $fund) {
        $openingDates[$code] = $fund['opening_balance_date'] ?? '';
    }

    $existing = $pdo->prepare(
        'SELECT source_record_id FROM transactions WHERE import_source = ?'
    );
    $existing->execute([$source]);
    $imported = [$source => array_fill_keys($existing->fetchAll(PDO::FETCH_COLUMN), true)];

    $rejected = seed_transaction_errors($csv['rows'], $openingDates, $source, $imported);

    $accepted = [];
    foreach ($csv['rows'] as $row) {
        if (!isset($rejected[$row['_line']])) {
            $row['database_fund_id'] = (int) $funds[$row['fund_id']]['id'];
            $accepted[] = $row;
        }
    }

    return ['accepted' => $accepted, 'rejected' => $rejected];
}

// MER-56: Post valid CSV rows and report rejected rows by line number.
function importTransactions(PDO $pdo, string $path, string $source): array
{
    $source = trim($source);
    $pdo->beginTransaction();

    try {
        $result = validateTransactionImport($pdo, $path, $source);

        $insert = $pdo->prepare(
            'INSERT INTO transactions (
                fund_id, transaction_date, amount, category, description,
                import_source, source_record_id
             ) VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (import_source, source_record_id) DO NOTHING'
        );

        $posted = 0;
        foreach ($result['accepted'] as $row) {
            $amount = (float) $row['amount'];
            if ($row['transaction_type'] === 'outflow') {
                $amount = -$amount;
            }

            $insert->execute([
                $row['database_fund_id'],
                $row['transaction_date'],
                $amount,
                $row['category'],
                $row['description'],
                $source,
                $row['source_record_id'],
            ]);

            if ($insert->rowCount() === 0) {
                $result['rejected'][$row['_line']] = [
                    'source_record_id' => 'This source record has already been imported.',
                ];
                continue;
            }

            $posted++;
        }

        $pdo->commit();

        return ['posted' => $posted, 'rejected' => $result['rejected']];
    } catch (Throwable $error) {
        $pdo->rollBack();
        throw $error;
    }
}