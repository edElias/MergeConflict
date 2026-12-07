<?php
// ALERT-01 to ALERT-03 (MER-79, MER-80, MER-81): Rule-based alerts.
// Alerts are worked out from the current data on every read and never stored. An alert is
// there while its condition holds, is gone when it doesn't, and can't be duplicated.
// Reading alerts changes nothing in the database.

require_once __DIR__ . '/forecast_current_data.php';
require_once __DIR__ . '/upcoming_activity_data.php';

// PROVISIONAL thresholds, in cents, until decision OD-05 is recorded. Both come from the
// Cedar Hollow simulated history (data/simulation, data/prepared) through October 31, 2025.
// Low balance: daily closing cash was under $15,000,000 on about 2% of days.
const ALERT_LOW_BALANCE_CENTS = 1500000000;
// Large commitment: 39 of 159 commitments (about the top quarter) were $250,000 or more.
const ALERT_LARGE_COMMITMENT_CENTS = 25000000;

// ['alerts' => [...], 'count' => int, 'forecast_error' => ?string]. The low-balance alert
// comes first, then commitments by due date. forecast_error is set when the low-balance rule
// couldn't be checked, so a page never reports "no alerts" for a rule that didn't run.
// The dashboard indicator (DASH-05, MER-72) can use 'count' and 'forecast_error'.
function getActiveAlerts(PDO $pdo, ?array $forecast = null): array
{
    $forecast ??= getCurrentForecast($pdo);
    $low = $forecast['available'] ? lowBalanceAlert($forecast['run']) : null;
    $alerts = array_merge($low === null ? [] : [$low], largeCommitmentAlerts($pdo));

    return [
        'alerts' => $alerts,
        'count' => count($alerts),
        'forecast_error' => $forecast['available'] ? null : $forecast['message'],
    ];
}

// ALERT-01: One organization-wide alert when any forecast week's projected ending balance
// (known activity plus the ML estimate) is below the threshold. It reports the lowest week.
function lowBalanceAlert(array $run, int $threshold = ALERT_LOW_BALANCE_CENTS): ?array
{
    $below = array_filter($run['weeks'], fn($w) => $w['ending_balance_with_ml_cents'] < $threshold);
    if (!$below) {
        return null;
    }
    usort($below, fn($a, $b) => $a['ending_balance_with_ml_cents'] <=> $b['ending_balance_with_ml_cents']);

    return [
        'key' => 'low_balance',
        'rule' => 'ALERT-01',
        'first_day' => $below[0]['first_day'],
        'last_day' => $below[0]['last_day'],
        'amount_cents' => $below[0]['ending_balance_with_ml_cents'],
        'weeks_below' => count($below),
    ];
}

// ALERT-02: One alert for each Planned commitment at or above the threshold, on an active
// fund, due from today through the next 30 days (the dashboard's "Next 30 days" window).
// Drafts are kept in their own table, so they never count.
function largeCommitmentAlerts(PDO $pdo, int $threshold = ALERT_LARGE_COMMITMENT_CENTS): array
{
    $upcoming = getUpcomingActivity($pdo, UPCOMING_WINDOW_DAYS, PHP_INT_MAX);
    $alerts = [];
    foreach ($upcoming['commitment']['items'] as $c) {
        $cents = (int) round((float) $c['amount'] * 100);
        if ($cents >= $threshold) {
            $alerts[] = [
                'key' => 'commitment_' . $c['id'],
                'rule' => 'ALERT-02',
                'id' => (int) $c['id'],
                'name' => $c['name'] !== '' ? $c['name'] : '(untitled)',
                'fund_name' => $c['fund_name'],
                'date' => $c['date'],
                'amount_cents' => $cents,
            ];
        }
    }
    return $alerts;
}
