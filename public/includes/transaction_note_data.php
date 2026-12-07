<?php

// Return the note for a posted transaction, or null if it has no note.
function get_transaction_note(PDO $pdo, int $transactionId): ?string
{
    $select = $pdo->prepare(
        'SELECT note FROM transaction_notes WHERE transaction_id = ?'
    );
    $select->execute([$transactionId]);

    $note = $select->fetchColumn();
    return $note === false ? null : $note;
}

// Add the first note or replace the existing note for this transaction.
function save_transaction_note(PDO $pdo, int $transactionId, string $note): void
{
    $note = trim($note);
    if ($note === '') {
        throw new InvalidArgumentException('Enter a note before saving.');
    }

    $save = $pdo->prepare(
        'INSERT INTO transaction_notes (transaction_id, note)
         SELECT id, :note FROM transactions WHERE id = :id
         ON CONFLICT (transaction_id) DO UPDATE SET note = excluded.note'
    );
    $save->execute(['id' => $transactionId, 'note' => $note]);

    if ($save->rowCount() === 0) {
        throw new InvalidArgumentException('This transaction could not be found.');
    }
}