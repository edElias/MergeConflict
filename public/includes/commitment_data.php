<?php
// PLAN-01: Validate, save, and list commitments.
// A commitment's due date is stored in commitments.commitment_date. While it is Planned,
// its amount counts in the fund's committed total that the dashboard, Funds page, and
// fund details show (MER-59, fund_committed_sql()).

require_once __DIR__ . '/fund_summary_data.php';
require_once __DIR__ . '/format.php';

const COMMITMENT_NAME_MAX = 100;
const COMMITMENT_DESCRIPTION_MAX = 500;

// Trimmed copy of the fields from submitted form data.
function commitment_input(array $post): array
{
    return [
        'name'        => trim((string) ($post['name'] ?? '')),
        'amount'      => trim((string) ($post['amount'] ?? '')),
        'due_date'    => trim((string) ($post['due_date'] ?? '')),
        'fund_id'     => trim((string) ($post['fund_id'] ?? '')),
        'description' => trim((string) ($post['description'] ?? '')),
    ];
}

// Field errors for a new commitment, keyed by field name. Empty when valid.
function commitment_errors(PDO $pdo, array $input): array
{
    $errors = [];

    if ($input['name'] === '') {
        $errors['name'] = 'Enter a name for this commitment.';
    } elseif (mb_strlen($input['name']) > COMMITMENT_NAME_MAX) {
        $errors['name'] = 'Use ' . COMMITMENT_NAME_MAX . ' characters or fewer.';
    }

    $amountValid = preg_match('/^\d+(\.\d{1,2})?$/', $input['amount']) && (float) $input['amount'] > 0;
    if (!$amountValid) {
        $errors['amount'] = 'Enter an amount greater than 0, like 1250.00.';
    }

    $date = DateTime::createFromFormat('!Y-m-d', $input['due_date']);
    if (!$date || $date->format('Y-m-d') !== $input['due_date']) {
        $errors['due_date'] = 'Choose a due date.';
    }

    $fund = ctype_digit($input['fund_id']) ? getFundDetails($pdo, (int) $input['fund_id']) : null;
    if ($fund === null || !(int) $fund['is_active']) {
        $errors['fund_id'] = 'Choose an active fund.';
    } elseif ($amountValid) {
        // A fund's Planned commitments can't exceed its cash.
        $uncommitted = (float) $fund['current_balance'] - (float) $fund['committed'];
        if ((float) $input['amount'] > $uncommitted) {
            $errors['amount'] = $fund['name'] . ' has only ' . format_currency($uncommitted) . ' uncommitted.';
        }
    }

    if (mb_strlen($input['description']) > COMMITMENT_DESCRIPTION_MAX) {
        $errors['description'] = 'Use ' . COMMITMENT_DESCRIPTION_MAX . ' characters or fewer.';
    }

    return $errors;
}

// Saves already-validated values as a Planned commitment. Returns the new id.
function create_commitment(PDO $pdo, array $input): int
{
    $stmt = $pdo->prepare(
        "INSERT INTO commitments (fund_id, name, amount, commitment_date, description, status)
         VALUES (?, ?, ?, ?, ?, 'Planned')"
    );
    $stmt->execute([
        (int) $input['fund_id'],
        $input['name'],
        (float) $input['amount'],
        $input['due_date'],
        $input['description'],
    ]);
    return (int) $pdo->lastInsertId();
}

// Commitments on active funds, earliest due date first.
function getCommitments(PDO $pdo): array
{
    return $pdo->query('
        SELECT c.id, c.name, c.amount, c.commitment_date AS due_date, c.status, f.name AS fund_name
        FROM commitments c
        JOIN funds f ON f.id = c.fund_id
        WHERE f.is_active = 1
        ORDER BY c.commitment_date, c.id
    ')->fetchAll(PDO::FETCH_ASSOC);
}

// Total of Planned commitments on active funds that fall due from today through the next
// 30 days. Completed and Cancelled ones no longer count (PLAN-03).
function getCommitmentsDueTotal(PDO $pdo): float
{
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(c.amount), 0)
        FROM commitments c
        JOIN funds f ON f.id = c.fund_id
        WHERE f.is_active = 1 AND c.status = 'Planned' AND c.commitment_date BETWEEN ? AND ?
    ");
    $stmt->execute([date('Y-m-d'), date('Y-m-d', strtotime('+30 days'))]);
    return (float) $stmt->fetchColumn();
}
