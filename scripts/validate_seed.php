<?php
// MER-61: Check a seed transactions CSV against the provisional data contract.
//
//   php scripts/validate_seed.php data/seed/cedar_hollow/transactions.csv
//   php scripts/validate_seed.php data/seed/cedar_hollow/test_cases.csv --after=data/seed/cedar_hollow/transactions.csv
//   php scripts/validate_seed.php data/simulation/cedar_hollow/transactions.csv --source=cedar-hollow-sim-v1 --profile=phase2b
//
// Funds come from funds.csv in the same folder. --source names the import source
// (default cedar-hollow-seed). --profile=phase2b checks categories against the Phase 2B
// list (MER-62 simulated history) instead of contract v0.2's. --after treats another
// file's accepted rows as already imported from that source, so reusing their source
// record IDs counts as a duplicate.
// Prints each rejected row with its reasons, then each fund's totals for the accepted
// rows. Exits with 1 when anything is rejected. Nothing is written to the database.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this script from the terminal.');
}

require __DIR__ . '/seed_contract.php';

$file = null;
$after = [];
$source = SEED_SOURCE;
$categories = SEED_CATEGORIES;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--profile=phase2b') {
        $categories = PHASE2B_CATEGORIES;
    } elseif (str_starts_with($arg, '--after=')) {
        $after[] = substr($arg, strlen('--after='));
    } elseif (str_starts_with($arg, '--source=')) {
        $source = substr($arg, strlen('--source='));
    } else {
        $file = $arg;
    }
}
if ($file === null || $source === '') {
    fwrite(STDERR, "Usage: php scripts/validate_seed.php <transactions.csv> [--source=<name>] [--profile=phase2b] [--after=<already-imported.csv>]\n");
    exit(2);
}

$fundsFile = seed_read_csv(dirname($file) . '/funds.csv');
$problem = seed_header_error($fundsFile['header'], SEED_FUND_COLUMNS);
$fundErrors = $problem ? [] : seed_fund_errors($fundsFile['rows']);
if ($problem || $fundErrors) {
    echo "funds.csv is invalid:\n" . ($problem ? "  $problem\n" : '');
    foreach ($fundErrors as $line => $errors) {
        foreach ($errors as $field => $message) {
            echo "  Line $line, $field: $message\n";
        }
    }
    exit(1);
}
$funds = array_column($fundsFile['rows'], 'opening_balance_date', 'fund_id');

$imported = [];
foreach ($after as $path) {
    seed_transaction_errors(seed_read_csv($path)['rows'], $funds, $source, $imported, null, $categories);
}

$csv = seed_read_csv($file);
if ($problem = seed_header_error($csv['header'], SEED_TRANSACTION_COLUMNS)) {
    echo "Rejected the whole file: $problem\n";
    exit(1);
}
$rejected = seed_transaction_errors($csv['rows'], $funds, $source, $imported, null, $categories);

foreach ($rejected as $line => $errors) {
    foreach ($errors as $field => $message) {
        echo "Line $line, $field: $message\n";
    }
}
$accepted = array_filter($csv['rows'], fn($row) => !isset($rejected[$row['_line']]));
printf("%d accepted, %d rejected\n\n", count($accepted), count($rejected));

// Each fund's totals for the accepted rows.
printf("%-6s %16s %14s %14s %16s\n", 'Fund', 'Opening', 'Inflows', 'Outflows', 'Ending');
foreach ($fundsFile['rows'] as $fund) {
    $totals = ['inflow' => 0, 'outflow' => 0];
    foreach ($accepted as $row) {
        if ($row['fund_id'] === $fund['fund_id']) {
            $totals[$row['transaction_type']] += seed_cents($row['amount']);
        }
    }
    $opening = seed_cents($fund['opening_balance']);
    printf("%-6s %16s %14s %14s %16s\n", $fund['fund_id'], number_format($opening / 100, 2),
        number_format($totals['inflow'] / 100, 2), number_format($totals['outflow'] / 100, 2),
        number_format(($opening + $totals['inflow'] - $totals['outflow']) / 100, 2));
}

exit($rejected ? 1 : 0);
