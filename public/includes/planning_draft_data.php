<?php
require_once __DIR__ . '/planning_edit_data.php';

const PLANNING_DRAFT_TTL_SECONDS = 48 * 60 * 60;

// Save a new draft. The form can leave fields blank until submission.
function create_planning_draft(
    PDO $pdo,
    string $type,
    array $fields,
    ?int $fundId = null
): int {
    if (!in_array($type, ['commitment', 'inflow'], true)) {
        throw new InvalidArgumentException('Choose a valid planning record type.');
    }

    $insert = $pdo->prepare(
        'INSERT INTO planning_drafts
            (record_type, title, amount, planned_date, fund_id, description, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );

    $insert->execute([
        $type,
        $fields['title'] ?? '',
        $fields['amount'] ?? '',
        $fields['planned_date'] ?? '',
        $fundId,
        $fields['description'] ?? '',
        time() + PLANNING_DRAFT_TTL_SECONDS,
    ]);

    return (int) $pdo->lastInsertId();
}

// Return the draft only while it is still available to reopen.
function get_planning_draft(PDO $pdo, int $id): ?array
{
    $select = $pdo->prepare(
        'SELECT * FROM planning_drafts WHERE id = ? AND expires_at > ?'
    );
    $select->execute([$id, time()]);

    $draft = $select->fetch(PDO::FETCH_ASSOC);

    return $draft === false ? null : $draft;
}


// Save the full draft form. Return false if the draft is missing or expired.
function update_planning_draft(
    PDO $pdo,
    int $id,
    array $fields,
    ?int $fundId = null
): bool {
    $now = time();

    $update = $pdo->prepare(
        'UPDATE planning_drafts
         SET expires_at = CASE
                 WHEN title IS NOT :title
                   OR amount IS NOT :amount
                   OR planned_date IS NOT :planned_date
                   OR fund_id IS NOT CAST(:fund_id AS INTEGER)
                   OR description IS NOT :description
                 THEN :new_expiration
                 ELSE expires_at
             END,
             title = :title,
             amount = :amount,
             planned_date = :planned_date,
             fund_id = :fund_id,
             description = :description
         WHERE id = :id AND expires_at > :now'
    );

    $update->execute([
        'title' => $fields['title'] ?? '',
        'amount' => $fields['amount'] ?? '',
        'planned_date' => $fields['planned_date'] ?? '',
        'fund_id' => $fundId,
        'description' => $fields['description'] ?? '',
        'new_expiration' => $now + PLANNING_DRAFT_TTL_SECONDS,
        'id' => $id,
        'now' => $now,
    ]);

    return $update->rowCount() === 1;
}

// Remove expired drafts and return the number deleted.
function delete_expired_planning_drafts(PDO $pdo): int
{
    $delete = $pdo->prepare(
        'DELETE FROM planning_drafts WHERE expires_at <= ?'
    );
    $delete->execute([time()]);

    return $delete->rowCount();
}

// Clean up expired drafts before loading the drafts list.
function list_planning_drafts(PDO $pdo): array
{
    delete_expired_planning_drafts($pdo);

    $select = $pdo->prepare(
        'SELECT id, record_type, title, expires_at
         FROM planning_drafts
         WHERE expires_at > ?
         ORDER BY expires_at, id'
    );
    $select->execute([time()]);

    return $select->fetchAll(PDO::FETCH_ASSOC);
}

// Convert a valid draft and remove it in the same database transaction.
function submit_planning_draft(PDO $pdo, int $id): array
{
    $pdo->beginTransaction();

    try {
        $draft = get_planning_draft($pdo, $id);
        if ($draft === null) {
            return ['errors' => ['draft' => 'This draft is missing or has expired.']];
        }

        $type = $draft['record_type'];
        $input = planning_input([
            'name' => $draft['title'],
            'amount' => $draft['amount'],
            'date' => $draft['planned_date'],
            'fund_id' => $draft['fund_id'],
            'description' => $draft['description'],
            'status' => $type === 'commitment' ? 'Planned' : 'Expected',
        ]);

        // A draft has no existing commitment amount to subtract during validation.
        $errors = planning_errors($pdo, $type, ['fund_id' => 0], $input);
        if (!is_finite((float) $input['amount'])) {
            $errors['amount'] = 'Enter a valid amount.';
        }
        if ($errors !== []) {
            return ['errors' => $errors];
        }

        if ($type === 'commitment') {
            $input['due_date'] = $input['date'];
            $recordId = create_commitment($pdo, $input);
        } else {
            $insert = $pdo->prepare(
                "INSERT INTO expected_inflows
                    (source, amount, expected_date, fund_id, description, status)
                 VALUES (?, ?, ?, ?, ?, 'Expected')"
            );
            $insert->execute([
                $input['name'],
                (float) $input['amount'],
                $input['date'],
                (int) $input['fund_id'],
                $input['description'],
            ]);
            $recordId = (int) $pdo->lastInsertId();
        }

        $delete = $pdo->prepare('DELETE FROM planning_drafts WHERE id = ? AND expires_at > ?');
        $delete->execute([$id, time()]);
        if ($delete->rowCount() !== 1) {
            return ['errors' => ['draft' => 'This draft expired before it could be submitted.']];
        }

        $pdo->commit();

        return ['errors' => [], 'record_id' => $recordId, 'record_type' => $type];
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}