<?php
// PLAN-05 (MER-74): List commitments and expected inflows together, filtered by fund, record
// type, status, and date range, in a chosen order. Uses the record types and statuses from
// PLANNING_TYPES (planning_edit_data.php). Like the totals (MER-59), only records on active
// funds are listed; Completed, Received, and Cancelled records stay listed as history.

require_once __DIR__ . '/planning_edit_data.php';

// Sort options: key => [label, ORDER BY]. Ties fall back to date, then type and id.
const PLANNING_SORTS = [
    'date'        => ['Date (soonest first)', 'date ASC'],
    'date_desc'   => ['Date (latest first)', 'date DESC'],
    'amount_desc' => ['Amount (largest first)', 'amount DESC'],
    'amount'      => ['Amount (smallest first)', 'amount ASC'],
    'name'        => ['Name (A-Z)', 'name COLLATE NOCASE ASC'],
];

// Every status of either type, in a stable order, without repeats (Cancelled is shared).
function planning_statuses(): array
{
    return array_values(array_unique(array_merge(...array_column(PLANNING_TYPES, 'statuses'))));
}

// Active funds for the fund filter, by name.
function getPlanningFilterFunds(PDO $pdo): array
{
    return $pdo->query('SELECT id, name FROM funds WHERE is_active = 1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
}

// Reads the filters from query-string values. Returns [$filters, $values, $errors] like
// transaction_filters(): $filters holds only valid, non-empty filters; $values is what the
// form shows back; $errors explains anything that was left out. Sort defaults to 'date'.
function planning_filters(array $get, array $funds): array
{
    $values = [];
    foreach (['type', 'fund', 'status', 'from', 'to', 'sort'] as $key) {
        $values[$key] = is_string($get[$key] ?? null) ? trim($get[$key]) : '';
    }
    $filters = [];
    $errors = [];

    if ($values['type'] !== '') {
        if (isset(PLANNING_TYPES[$values['type']])) {
            $filters['type'] = $values['type'];
        } else {
            $values['type'] = '';
        }
    }

    if ($values['fund'] !== '') {
        if (ctype_digit($values['fund']) && in_array((int) $values['fund'], array_map('intval', array_column($funds, 'id')), true)) {
            $filters['fund_id'] = (int) $values['fund'];
        } else {
            $errors['fund'] = 'That fund is not active or no longer exists, so all funds are shown.';
            $values['fund'] = '';
        }
    }

    if ($values['status'] !== '') {
        if (in_array($values['status'], planning_statuses(), true)) {
            $filters['status'] = $values['status'];
        } else {
            $values['status'] = '';
        }
    }

    foreach (['from' => 'start', 'to' => 'end'] as $key => $word) {
        if ($values[$key] === '') {
            continue;
        }
        $date = DateTime::createFromFormat('!Y-m-d', $values[$key]);
        if ($date && $date->format('Y-m-d') === $values[$key]) {
            $filters[$key] = $values[$key];
        } else {
            $errors[$key] = "Enter a valid $word date.";
        }
    }
    if (isset($filters['from'], $filters['to']) && $filters['from'] > $filters['to']) {
        $errors['to'] = 'The end date is before the start date, so the date range was not applied.';
        unset($filters['from'], $filters['to']);
    }

    if (!isset(PLANNING_SORTS[$values['sort']])) {
        $values['sort'] = 'date';
    }
    $filters['sort'] = $values['sort'];

    return [$filters, $values, $errors];
}

// Commitments and expected inflows on active funds as one list of
// ['type', 'id', 'name', 'fund_id', 'fund_name', 'date', 'status', 'amount'].
// $filters comes from planning_filters(); all filters combine.
function getPlanningRecords(PDO $pdo, array $filters = []): array
{
    $parts = [];
    foreach (PLANNING_TYPES as $type => $t) {
        if (isset($filters['type']) && $filters['type'] !== $type) {
            continue;
        }
        $parts[] = "SELECT '$type' AS type, r.id, r.{$t['name']} AS name, r.fund_id, f.name AS fund_name,
                           r.{$t['date']} AS date, r.status, r.amount
                    FROM {$t['table']} r JOIN funds f ON f.id = r.fund_id
                    WHERE f.is_active = 1";
    }

    $where = [];
    $params = [];
    if (isset($filters['fund_id'])) {
        $where[] = 'fund_id = :fund_id';
        $params['fund_id'] = $filters['fund_id'];
    }
    if (isset($filters['status'])) {
        $where[] = 'status = :status';
        $params['status'] = $filters['status'];
    }
    if (isset($filters['from'])) {
        $where[] = 'date >= :from';
        $params['from'] = $filters['from'];
    }
    if (isset($filters['to'])) {
        $where[] = 'date <= :to';
        $params['to'] = $filters['to'];
    }
    $order = PLANNING_SORTS[$filters['sort'] ?? 'date'][1] ?? PLANNING_SORTS['date'][1];

    $stmt = $pdo->prepare('SELECT * FROM (' . implode(' UNION ALL ', $parts) . ')'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . " ORDER BY $order, date ASC, type ASC, id ASC");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// True for statuses that are finished history: no longer counted in totals or projections.
function planning_status_is_closed(string $type, string $status): bool
{
    return isset(PLANNING_TYPES[$type]) && $status !== PLANNING_TYPES[$type]['statuses'][0];
}

// Query string for the current filters, e.g. "type=inflow&status=Expected". Sort is left out
// when it is the default. $override replaces values (an empty string removes one).
function planning_list_query(array $values, array $override = []): string
{
    $values = array_merge($values, $override);
    if (($values['sort'] ?? '') === 'date') {
        $values['sort'] = '';
    }
    return http_build_query(array_filter(
        array_intersect_key($values, array_flip(['type', 'fund', 'status', 'from', 'to', 'sort'])),
        fn($v) => $v !== ''
    ));
}
