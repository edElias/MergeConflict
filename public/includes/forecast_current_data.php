<?php
// MER-68 (ML-05): The current forecast: the saved Python run (getForecastRun()) with the
// app's own commitments and expected inflows layered on top, recalculated on every read.
// Nothing runs in Python, nothing is stored and the saved file is never changed, so an
// added or edited planning record shows in the next read.
//
// The saved run is the baseline. Its starting cash, ML estimates and ML ranges are kept;
// the run's reference_date plays the role of "today" (never the real date):
// - a planning record that counts (the active status in PLANNING_TYPES, on an active fund)
//   dated inside one of the run's five weeks is added to that week as a known item;
// - one dated on or before the reference date is listed in overdue_items and counted
//   nowhere, as the saved run does;
// - later records and records that don't count are left out.
// The known amounts, the ending balances (the ML range moves with the known balance) and
// the totals are then recomputed in integer cents and checked against contract v1.1 again.

require_once __DIR__ . '/forecast_run_data.php';
require_once __DIR__ . '/planning_edit_data.php';
require_once __DIR__ . '/../../scripts/seed_contract.php';

// The saved run's forecast item kind for each PLANNING_TYPES type.
const FORECAST_PLANNING_KINDS = ['commitment' => 'commitment', 'inflow' => 'expected_inflow'];

// Same shape as getForecastRun(). An unavailable saved run is returned unchanged; when the
// planning records can't be applied, reason is 'recalculation_failed' and there are no numbers.
function getCurrentForecast(PDO $pdo, ?string $path = null): array
{
    $result = getForecastRun($path);
    if (!$result['available']) {
        return $result;
    }

    try {
        $result['run'] = recalculateForecastRun($result['run'], forecast_planning_records($pdo));
        return $result;
    } catch (Throwable $e) {
        $detail = $e instanceof PDOException
            ? 'the commitments and expected inflows could not be read from the database (' . $e->getMessage() . ')'
            : $e->getMessage();
        return [
            'available' => false, 'state' => 'unavailable', 'reason' => 'recalculation_failed', 'rule' => null,
            'message' => 'Forecast unavailable: the forecast could not be updated with the current commitments and expected inflows: '
                . rtrim($detail, '.') . '. No forecast numbers are shown until this is fixed.',
            'run' => null,
        ];
    }
}

// Planning records on active funds, as recalculateForecastRun() takes them:
// ['type' => PLANNING_TYPES key, 'id', 'name', 'amount', 'date', 'status', 'fund_id', 'fund_code'].
function forecast_planning_records(PDO $pdo): array
{
    $records = [];
    foreach (PLANNING_TYPES as $type => $t) {
        $rows = $pdo->query("
            SELECT r.id, r.{$t['name']} AS name, r.amount, r.{$t['date']} AS date, r.status, r.fund_id, f.fund_code
            FROM {$t['table']} r
            JOIN funds f ON f.id = r.fund_id
            WHERE f.is_active = 1
            ORDER BY r.{$t['date']}, r.id
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $records[] = ['type' => $type] + $row;
        }
    }
    return $records;
}

// Pure: a validated run (getForecastRun()['run']) plus planning records gives the
// recalculated run. Throws when a record can't be placed or the result breaks the contract.
function recalculateForecastRun(array $run, array $records): array
{
    $origin = fn(array $item) => ['origin' => 'saved_run'] + $item;
    $run['known_items'] = array_map($origin, $run['known_items']);
    $run['overdue_items'] = array_map($origin, $run['overdue_items']);

    $lastDay = $run['weeks'][4]['last_day'];
    $added = ['inflow' => array_fill(1, 5, 0), 'commitment' => array_fill(1, 5, 0)];
    $applied = $overdue = 0;

    foreach ($records as $r) {
        $t = PLANNING_TYPES[$r['type']] ?? null;
        if ($t === null) {
            throw new RuntimeException("a planning record has the unknown type \"{$r['type']}\"");
        }
        if ($r['status'] !== $t['statuses'][0]) {
            continue; // Completed, Received, Cancelled: no longer counts
        }
        $label = "{$t['noun']} #{$r['id']}";
        if (!forecast_is_date((string) $r['date'])) {
            throw new RuntimeException("$label has the date \"{$r['date']}\", which is not a calendar date written YYYY-MM-DD");
        }
        if ($r['date'] > $lastDay) {
            continue;
        }
        $cents = seed_cents((string) $r['amount']);
        $item = [
            'origin' => 'planning_records',
            'planning_id' => 'CF-' . strtoupper($r['type']) . '-' . $r['id'],
            'kind' => FORECAST_PLANNING_KINDS[$r['type']],
            'fund_id' => $r['fund_code'] ?: 'FUND-' . $r['fund_id'],
            'name' => $r['name'] !== '' ? $r['name'] : ucfirst($label),
            'amount' => forecast_money($cents),
            'amount_cents' => $cents,
            'effective_date' => $r['date'],
        ];
        if ($r['date'] <= $run['reference_date']) {
            $run['overdue_items'][] = $item;
            $overdue++;
            continue;
        }
        foreach ($run['weeks'] as $w) {
            if ($r['date'] >= $w['first_day'] && $r['date'] <= $w['last_day']) {
                $item['week'] = $w['week'];
            }
        }
        if (!isset($item['week'])) {
            throw new RuntimeException("$label dated {$r['date']} does not fall in any week of the forecast");
        }
        $run['known_items'][] = $item;
        $added[$r['type']][$item['week']] += $cents;
        $applied++;
    }

    // Earliest first; on the same day the saved run's items stay first (usort is stable).
    usort($run['known_items'], fn($a, $b) => strcmp($a['effective_date'], $b['effective_date']));
    usort($run['overdue_items'], fn($a, $b) => strcmp($a['effective_date'], $b['effective_date']));

    $set = function (array &$row, string $key, int $cents): void {
        $row[$key] = forecast_money($cents);
        $row[$key . '_cents'] = $cents;
    };
    $change = 0; // cumulative known inflows minus outflows added so far
    foreach ($run['weeks'] as $i => &$w) {
        $n = $i + 1;
        $change += $added['inflow'][$n] - $added['commitment'][$n];
        $set($w, 'known_inflows', $w['known_inflows_cents'] + $added['inflow'][$n]);
        $set($w, 'known_outflows', $w['known_outflows_cents'] + $added['commitment'][$n]);
        foreach (['ending_balance_known_only', 'ending_balance_with_ml', 'ending_balance_with_ml_lower', 'ending_balance_with_ml_upper'] as $key) {
            $set($w, $key, $w[$key . '_cents'] + $change);
        }
    }
    unset($w);

    $inflowsAdded = array_sum($added['inflow']);
    $outflowsAdded = array_sum($added['commitment']);
    $totals = &$run['totals'];
    $set($totals, 'known_inflows', $totals['known_inflows_cents'] + $inflowsAdded);
    $set($totals, 'known_outflows', $totals['known_outflows_cents'] + $outflowsAdded);
    foreach (['ending_balance_known_only', 'ending_balance_with_ml', 'ending_balance_with_ml_lower', 'ending_balance_with_ml_upper'] as $key) {
        $set($totals, $key, $run['weeks'][4][$key . '_cents']);
    }
    unset($totals);

    $run['planning_adjustment'] = ['records_applied' => $applied, 'records_overdue' => $overdue];
    $set($run['planning_adjustment'], 'known_inflows_added', $inflowsAdded);
    $set($run['planning_adjustment'], 'known_outflows_added', $outflowsAdded);

    // The result must be a valid contract v1.1 run, like a saved one.
    try {
        forecast_validate(forecast_contract_doc($run));
    } catch (ForecastRunInvalid $e) {
        throw new RuntimeException('the recalculated forecast failed its check: ' . $e->getMessage(), 0, $e);
    }
    return $run;
}

// The run as contract v1.1 JSON would decode: without the _cents twins and the MER-68 additions.
function forecast_contract_doc(array $run): object
{
    $strip = function (array $row) use (&$strip): array {
        $out = [];
        foreach ($row as $key => $value) {
            if ($key === 'origin' || $key === 'planning_adjustment' || str_ends_with((string) $key, '_cents')) {
                continue;
            }
            $out[$key] = is_array($value) ? $strip($value) : $value;
        }
        return $out;
    };
    return json_decode(json_encode($strip($run)), false);
}
