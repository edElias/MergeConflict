<?php

require_once __DIR__ . '/transaction_data.php';

// Write the same filtered rows as transaction history, including their notes.
function write_transaction_export($stream, PDO $pdo, array $filters): void
{
    $textCell = static function (?string $value): string {
        $text = $value ?? '';

        // Keep spreadsheet software from treating user-entered text as a formula.
        return preg_match('/^\s*[=+\-@]|^[\t\r\n]/', $text) === 1
            ? "'" . $text
            : $text;
    };

    fputcsv($stream, [
        'Transaction ID', 'Date', 'Fund ID', 'Fund Code', 'Fund', 'Type',
        'Amount', 'Category', 'Description', 'Import Source', 'Source Record ID', 'Note',
    ], ',', '"', '', "\r\n");

    foreach (getTransactions($pdo, $filters) as $row) {
        fputcsv($stream, [
            $row['id'],
            $row['date'],
            $row['fund_id'],
            $row['fund_code'] ?? '',
            $textCell($row['fund_name']),
            $row['type'],
            $row['amount'],
            $textCell($row['category']),
            $textCell($row['description']),
            $textCell($row['import_source']),
            $textCell($row['source_record_id']),
            $textCell($row['note']),
        ], ',', '"', '', "\r\n");
    }
}