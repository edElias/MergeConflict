<?php
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/transaction_export_data.php';

$funds = getTransactionFilterFunds($pdo);
[$filters] = transaction_filters($_GET, $funds);

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="transactions.csv"');

$output = fopen('php://output', 'w');
fwrite($output, "\xEF\xBB\xBF");
write_transaction_export($output, $pdo, $filters);
fclose($output);
exit;