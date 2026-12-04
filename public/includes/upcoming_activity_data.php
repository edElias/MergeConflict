<?php
// DASH-03 (MER-70): Upcoming financial activity for the dashboard. Eligible records are the
// same ones the planning totals count (getExpectedInflowsTotal, getCommitmentsDueTotal):
// Expected inflows and Planned commitments on active funds, dated from today through the
// next N days. Completed, Received, and Cancelled records and archived funds are left out.

require_once __DIR__ . '/planning_edit_data.php';

const UPCOMING_WINDOW_DAYS = 30;
const UPCOMING_LIST_LIMIT = 5;

// ['from', 'to', 'inflow' => group, 'commitment' => group], where each group is
// ['total' => float, 'count' => int, 'items' => [...], 'more' => int,
//  'nearest_id' => ?int, 'largest_id' => ?int]. Items are the soonest records (up to the
// limit), plus the largest one if it isn't among them; each is
// ['id', 'name', 'fund_name', 'date', 'amount'].
function getUpcomingActivity(PDO $pdo, int $days = UPCOMING_WINDOW_DAYS, int $limit = UPCOMING_LIST_LIMIT): array
{
    $from = date('Y-m-d');
    $to = date('Y-m-d', strtotime("+$days days"));
    $result = ['from' => $from, 'to' => $to];

    foreach (PLANNING_TYPES as $type => $t) {
        $active = $t['statuses'][0]; // Expected / Planned: the status that still counts
        $stmt = $pdo->prepare("
            SELECT r.id, r.{$t['name']} AS name, f.name AS fund_name, r.{$t['date']} AS date, r.amount
            FROM {$t['table']} r
            JOIN funds f ON f.id = r.fund_id
            WHERE f.is_active = 1 AND r.status = :status AND r.{$t['date']} BETWEEN :from AND :to
            ORDER BY r.{$t['date']}, r.id
        ");
        $stmt->execute(['status' => $active, 'from' => $from, 'to' => $to]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $nearest = $rows[0] ?? null;
        $largest = null;
        foreach ($rows as $row) {
            if ($largest === null || (float) $row['amount'] > (float) $largest['amount']) {
                $largest = $row;
            }
        }

        $items = array_slice($rows, 0, $limit);
        if ($largest !== null && !in_array($largest['id'], array_column($items, 'id'), true)) {
            $items[] = $largest;
        }

        $result[$type] = [
            'total'      => array_sum(array_map('floatval', array_column($rows, 'amount'))),
            'count'      => count($rows),
            'items'      => $items,
            'more'       => count($rows) - count($items),
            'nearest_id' => $nearest === null ? null : (int) $nearest['id'],
            'largest_id' => $largest === null ? null : (int) $largest['id'],
        ];
    }

    return $result;
}
