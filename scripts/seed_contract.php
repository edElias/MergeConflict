<?php
// MER-61: CivicFunds data contract (v0.2) for seed and simulated posted transactions.
// v0.2 applies the MER-60 answers (2026-11-30): duplicates are a source record ID seen
// before from the same import source, and categories come from a controlled list.
// Other field rules match manual transaction entry (TRANS-07,
// public/includes/transaction_data.php), so an importer (TRANS-06) can apply the same
// ones. See data/seed/cedar_hollow/README.md.

require_once __DIR__ . '/../public/includes/transaction_data.php';

const SEED_FUND_COLUMNS = ['fund_id', 'fund_name', 'opening_balance', 'opening_balance_date'];
const SEED_TRANSACTION_COLUMNS = [
    'source_record_id', 'transaction_date', 'fund_id', 'transaction_type', 'amount', 'category', 'description',
];
const SEED_CATEGORIES = [
    'Bond proceeds', 'Capital improvements', 'Charges for services', 'Contracted services',
    'Engineering services', 'Fees and permits', 'Grant program costs', 'Grants', 'Intergovernmental',
    'Payroll', 'Property taxes', 'Rentals', 'Repairs and maintenance', 'Sales taxes', 'Supplies',
    'Transfers in', 'Transfers out', 'Treatment chemicals', 'Utilities', 'Utility charges',
];
// MER-62: the 17 Phase 2B categories used by the 2022-2025 simulated history
// (data/simulation/cedar_hollow/). Codes and the proposed mapping to SEED_CATEGORIES are in
// its category_register.csv. Only validate_seed.php --profile=phase2b uses this list.
const PHASE2B_CATEGORIES = [
    'Local tax receipts', 'Licenses and permits', 'Service fees and fines', 'Water service collections',
    'Transportation distributions', 'Recreation fees', 'Parking receipts', 'Grant reimbursement',
    'Other nonrecurring receipts', 'Wages and benefits', 'Operating contracts', 'Supplies and maintenance',
    'Utility operations', 'Capital milestones', 'Emergency response costs', 'Program operations',
    'Internal transfer',
];
// The import source for the Cedar Hollow files: the name given when they're imported.
const SEED_SOURCE = 'cedar-hollow-seed';

// Reads a CSV file into its header and rows. Each row maps column name => trimmed value,
// plus '_line' (its line in the file) and '_fields' (how many fields it had).
function seed_read_csv(string $path): array
{
    $handle = fopen($path, 'r');
    if ($handle === false) {
        throw new RuntimeException("Can't open $path");
    }
    $header = fgetcsv($handle, null, ',', '"', '') ?: [];
    if (isset($header[0])) {
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]); // Byte-order mark some spreadsheets add.
    }

    $rows = [];
    $line = 1;
    while (($fields = fgetcsv($handle, null, ',', '"', '')) !== false) {
        $line++;
        if ($fields === [null]) {
            continue; // Blank line.
        }
        $row = ['_line' => $line, '_fields' => count($fields)];
        foreach ($header as $i => $column) {
            $row[$column] = trim((string) ($fields[$i] ?? ''));
        }
        $rows[] = $row;
    }
    fclose($handle);

    return ['header' => $header, 'rows' => $rows];
}

// Why the header isn't exactly the expected columns in order, or null when it is.
function seed_header_error(array $header, array $expected): ?string
{
    if ($header === $expected) {
        return null;
    }
    $problems = [];
    if ($missing = array_diff($expected, $header)) {
        $problems[] = 'missing ' . implode(', ', $missing);
    }
    if ($extra = array_diff($header, $expected)) {
        $problems[] = 'unexpected ' . implode(', ', $extra);
    }
    return 'The header must be ' . implode(',', $expected) . ' (' . ($problems ? implode('; ', $problems) : 'wrong order') . ').';
}

// Field errors for fund rows, keyed by line. Empty when every row is valid.
function seed_fund_errors(array $rows): array
{
    $rejected = [];
    $seen = [];
    foreach ($rows as $row) {
        $errors = [];
        if (!preg_match('/^[A-Z]{2,10}$/', $row['fund_id'])) {
            $errors['fund_id'] = 'Use 2 to 10 capital letters, like GEN.';
        } elseif (isset($seen[$row['fund_id']])) {
            $errors['fund_id'] = 'Duplicate fund identifier ' . $row['fund_id'] . '.';
        }
        if ($row['fund_name'] === '') {
            $errors['fund_name'] = 'Enter the fund name.';
        }
        if (!seed_is_money($row['opening_balance'], true)) {
            $errors['opening_balance'] = 'Use an amount of 0 or more with up to 2 decimals, like 1250.00.';
        }
        if (!seed_is_date($row['opening_balance_date'])) {
            $errors['opening_balance_date'] = 'Use a real date in YYYY-MM-DD form.';
        }
        $seen[$row['fund_id']] = true;
        if ($errors) {
            $rejected[$row['_line']] = $errors;
        }
    }
    return $rejected;
}

// Field errors for transaction rows, keyed by line. Empty when every row is accepted.
// $funds maps fund_id => opening balance date. $source names where the rows come from.
// $imported holds [source => [source_record_id => true]] already imported; each accepted
// row is added, so a later row with the same source and ID is a duplicate. The same ID
// from a different source is not. Dates after $today (default: today) are rejected.
// $categories is the controlled category list (default: contract v0.2).
function seed_transaction_errors(array $rows, array $funds, string $source, array &$imported, ?string $today = null,
    array $categories = SEED_CATEGORIES): array
{
    $today ??= date('Y-m-d');
    $rejected = [];

    foreach ($rows as $row) {
        if ($row['_fields'] !== count(SEED_TRANSACTION_COLUMNS)) {
            $rejected[$row['_line']] = ['row' => 'Has ' . $row['_fields'] . ' fields; expected ' . count(SEED_TRANSACTION_COLUMNS) . '.'];
            continue;
        }
        $errors = [];

        $id = $row['source_record_id'];
        if ($id === '') {
            $errors['source_record_id'] = 'Enter a source record ID.';
        } elseif (!preg_match('/^[A-Za-z0-9-]{1,40}$/', $id)) {
            $errors['source_record_id'] = 'Use up to 40 letters, digits, and hyphens.';
        } elseif (isset($imported[$source][$id])) {
            $errors['source_record_id'] = "Duplicate source record: $id from $source was already imported or appears earlier in this file.";
        }

        $fund = $row['fund_id'];
        if ($fund === '') {
            $errors['fund_id'] = 'Enter a fund identifier.';
        } elseif (!isset($funds[$fund])) {
            $errors['fund_id'] = "Unknown fund identifier $fund.";
        }

        $date = $row['transaction_date'];
        if (!seed_is_date($date)) {
            $errors['transaction_date'] = 'Use a real date in YYYY-MM-DD form.';
        } elseif ($date > $today) {
            $errors['transaction_date'] = 'Posted transactions cannot be dated in the future.';
        } elseif (isset($funds[$fund]) && $date < $funds[$fund]) {
            $errors['transaction_date'] = "Dated before $fund's opening balance date ({$funds[$fund]}).";
        }

        if (!isset(TRANSACTION_TYPES[$row['transaction_type']])) {
            $errors['transaction_type'] = 'Use inflow or outflow.';
        }

        if (!seed_is_money($row['amount'])) {
            $errors['amount'] = 'Use an amount greater than 0 with up to 2 decimals and no symbols, like 1250.00.';
        }

        if ($row['category'] === '') {
            $errors['category'] = 'Enter a category.';
        } elseif (!in_array($row['category'], $categories, true)) {
            $errors['category'] = $categories === SEED_CATEGORIES
                ? 'Use a category from the controlled list (data/seed/cedar_hollow/README.md).'
                : 'Use a category from the Phase 2B list (data/simulation/cedar_hollow/README.md).';
        }

        if ($row['description'] === '') {
            $errors['description'] = 'Enter a description.';
        } elseif (mb_strlen($row['description']) > TRANSACTION_DESCRIPTION_MAX) {
            $errors['description'] = 'Use ' . TRANSACTION_DESCRIPTION_MAX . ' characters or fewer.';
        }

        if ($errors) {
            $rejected[$row['_line']] = $errors;
        } else {
            $imported[$source][$id] = true;
        }
    }

    return $rejected;
}

function seed_is_date(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value;
}

// A plain decimal with up to 2 places: greater than 0, or 0 or more when $allowZero.
function seed_is_money(string $value, bool $allowZero = false): bool
{
    return preg_match('/^\d+(\.\d{1,2})?$/', $value) && ($allowZero || (float) $value > 0);
}

// Amount in whole cents, so totals add up exactly.
function seed_cents(string $amount): int
{
    return (int) round((float) $amount * 100);
}
