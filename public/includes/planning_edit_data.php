<?php
// PLAN-03: Validate and save edits to an existing commitment or expected inflow: its
// name, amount, date, fund, description, and status. Only the planning record changes;
// posted transactions are never created or touched.
// A commitment counts toward its fund's committed_funds while it is Planned (PLAN-01
// adds it on create), so an edit moves that amount to match: onto the new fund, at the
// new amount, or off entirely once the commitment is Completed or Cancelled.

require_once __DIR__ . '/commitment_data.php';

// Per record type: its table and columns, and its statuses (PLAN-04). The first status
// is the active one, the only one that counts in planning totals and projections.
const PLANNING_TYPES = [
    'commitment' => [
        'table'      => 'commitments',
        'name'       => 'name',
        'date'       => 'commitment_date',
        'statuses'   => ['Planned', 'Completed', 'Cancelled'],
        'noun'       => 'commitment',
        'name_label' => 'Commitment name',
        'date_label' => 'Due date',
    ],
    'inflow' => [
        'table'      => 'expected_inflows',
        'name'       => 'source',
        'date'       => 'expected_date',
        'statuses'   => ['Expected', 'Received', 'Cancelled'],
        'noun'       => 'expected inflow',
        'name_label' => 'Source or name',
        'date_label' => 'Expected date',
    ],
];

// The record with its fund's name and active flag, or null if it doesn't exist.
function get_planning_record(PDO $pdo, string $type, int $id): ?array
{
    if (!isset(PLANNING_TYPES[$type])) {
        return null;
    }
    $t = PLANNING_TYPES[$type];
    $stmt = $pdo->prepare("
        SELECT r.id, r.{$t['name']} AS name, r.amount, r.{$t['date']} AS date,
               r.fund_id, COALESCE(r.description, '') AS description, r.status,
               f.name AS fund_name, f.is_active AS fund_active
        FROM {$t['table']} r
        JOIN funds f ON f.id = r.fund_id
        WHERE r.id = ?
    ");
    $stmt->execute([$id]);
    $record = $stmt->fetch(PDO::FETCH_ASSOC);

    return $record === false ? null : $record;
}

// Trimmed copy of the editable fields from submitted form data.
function planning_input(array $post): array
{
    return [
        'name'        => trim((string) ($post['name'] ?? '')),
        'amount'      => trim((string) ($post['amount'] ?? '')),
        'date'        => trim((string) ($post['date'] ?? '')),
        'fund_id'     => trim((string) ($post['fund_id'] ?? '')),
        'description' => trim((string) ($post['description'] ?? '')),
        'status'      => trim((string) ($post['status'] ?? '')),
    ];
}

// Field errors for the edited values, keyed by field name. Empty when valid.
function planning_errors(PDO $pdo, string $type, array $record, array $input): array
{
    $t = PLANNING_TYPES[$type];
    $errors = [];

    if ($input['name'] === '') {
        $errors['name'] = 'Enter a name for this ' . $t['noun'] . '.';
    } elseif (mb_strlen($input['name']) > COMMITMENT_NAME_MAX) {
        $errors['name'] = 'Use ' . COMMITMENT_NAME_MAX . ' characters or fewer.';
    }

    $amountValid = preg_match('/^\d+(\.\d{1,2})?$/', $input['amount']) && (float) $input['amount'] > 0;
    if (!$amountValid) {
        $errors['amount'] = 'Enter an amount greater than 0, like 1250.00.';
    }

    $date = DateTime::createFromFormat('!Y-m-d', $input['date']);
    if (!$date || $date->format('Y-m-d') !== $input['date']) {
        $errors['date'] = 'Choose a valid ' . strtolower($t['date_label']) . '.';
    }

    $fund = ctype_digit($input['fund_id']) ? getFundDetails($pdo, (int) $input['fund_id']) : null;
    if ($fund === null || !(int) $fund['is_active']) {
        $errors['fund_id'] = 'Choose an active fund.';
    }

    if (!in_array($input['status'], $t['statuses'], true)) {
        $errors['status'] = 'Choose a status from the list.';
    }

    if (mb_strlen($input['description']) > COMMITMENT_DESCRIPTION_MAX) {
        $errors['description'] = 'Use ' . COMMITMENT_DESCRIPTION_MAX . ' characters or fewer.';
    }

    // As on create, a fund's committed total can't grow past its cash. Only the part of
    // the edit that adds to the fund is checked, so changing other details still works.
    if ($type === 'commitment' && !$errors) {
        $already = (int) $record['fund_id'] === (int) $fund['id'] ? committed_amount($record) : 0.0;
        $added = committed_amount($input) - $already;
        $uncommitted = (float) $fund['current_balance'] - (float) $fund['committed'];
        if ($added > 0 && $added > $uncommitted) {
            $errors['amount'] = $fund['name'] . ' has only ' . format_currency(max(0, $uncommitted + $already))
                . ' uncommitted for this commitment.';
        }
    }

    return $errors;
}

// Saves already-validated values to the existing record. For a commitment, its fund's
// committed total is adjusted in the same database transaction.
function update_planning_record(PDO $pdo, string $type, array $record, array $input): void
{
    $t = PLANNING_TYPES[$type];
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        $pdo->beginTransaction();
    }

    try {
        $stmt = $pdo->prepare("UPDATE {$t['table']}
            SET {$t['name']} = ?, amount = ?, {$t['date']} = ?, fund_id = ?, description = ?, status = ?
            WHERE id = ?");
        $stmt->execute([
            $input['name'],
            (float) $input['amount'],
            $input['date'],
            (int) $input['fund_id'],
            $input['description'],
            $input['status'],
            (int) $record['id'],
        ]);

        if ($type === 'commitment') {
            // Add before subtracting, so a same-fund change never dips below zero midway.
            $adjust = $pdo->prepare('UPDATE funds SET committed_funds = committed_funds + ? WHERE id = ?');
            $adjust->execute([committed_amount($input), (int) $input['fund_id']]);
            $adjust->execute([-committed_amount($record), (int) $record['fund_id']]);
        }

        if ($ownTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownTransaction) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// How much of a commitment counts toward its fund's committed total.
function committed_amount(array $commitment): float
{
    return $commitment['status'] === 'Planned' ? (float) $commitment['amount'] : 0.0;
}
