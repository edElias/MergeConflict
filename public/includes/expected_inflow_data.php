
<?php

// MER-38: Total expected inflows within a date range.
// Only scheduled inflows with Expected status are included.
function getExpectedInflowsTotal(
    PDO $pdo,
    string $startDate,
    string $endDate
): float {
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(e.amount), 0)
         FROM expected_inflows e
         JOIN funds f ON f.id = e.fund_id
         WHERE e.status = 'Expected'
           AND f.is_active = 1
           AND e.expected_date >= ?
           AND e.expected_date <= ?"
    );

    $stmt->execute([$startDate, $endDate]);

    return (float) $stmt->fetchColumn();
}

// MER-59: Expected inflows on active funds, earliest first, matching getCommitments()
// and the totals above. Records on archived funds stay stored but aren't listed.
function getExpectedInflows(PDO $pdo): array
{
    return $pdo->query("
        SELECT e.id, e.source, e.amount, e.expected_date, e.status, f.name AS fund_name
        FROM expected_inflows e
        JOIN funds f ON f.id = e.fund_id
        WHERE f.is_active = 1
        ORDER BY e.expected_date, e.id
    ")->fetchAll(PDO::FETCH_ASSOC);
}
