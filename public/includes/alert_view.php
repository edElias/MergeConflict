<?php
// DASH-05 (MER-72): How active alerts are shown outside the Alerts page: a panel at the top of
// the dashboard and a count next to "Alerts" in the sidebar. Both use getActiveAlerts()
// (alert_data.php), so they always match the Alerts page. Every state has its own icon and
// words, so none of them relies on color alone.

require_once __DIR__ . '/format.php';
require_once __DIR__ . '/alert_data.php';

// 'active' (at least one alert), 'unchecked' (no alerts found, but the low-balance rule
// couldn't run) or 'none'. A rule that didn't run is never shown as "no alerts".
function alert_state(array $active): string
{
    if ($active['count'] > 0) {
        return 'active';
    }
    return $active['forecast_error'] !== null ? 'unchecked' : 'none';
}

function alert_count_label(int $count): string
{
    return $count === 1 ? '1 active alert' : "$count active alerts";
}

// One line about one alert, e.g. "Large commitment: Bridge repair, $300,000.00 due Dec 10, 2026".
function alert_summary(array $alert): string
{
    $amount = format_currency($alert['amount_cents'] / 100);
    if ($alert['rule'] === 'ALERT-01') {
        return 'Low projected balance: ' . $amount . ' for ' . format_date($alert['first_day'])
            . ' to ' . format_date($alert['last_day']);
    }
    return 'Large commitment: ' . $alert['name'] . ', ' . $amount . ' due ' . format_date($alert['date']);
}

function alert_link(array $alert): string
{
    return $alert['rule'] === 'ALERT-01'
        ? 'forecast.php'
        : 'planning_edit.php?type=commitment&id=' . (int) $alert['id'];
}

// The dashboard panel. Shows up to $limit alerts; the rest are counted.
function alert_panel_html(array $active, int $limit = 3): string
{
    $state = alert_state($active);
    $e = fn(string $s) => htmlspecialchars($s);

    if ($state === 'none') {
        return '<div class="alert-panel alert-panel-none card mb-4" data-alert-state="none">'
            . '<div class="card-body d-flex flex-wrap align-items-center gap-2 py-2">'
            . '<i class="bi bi-check-circle-fill text-success" aria-hidden="true"></i>'
            . '<span class="fw-semibold me-auto">No active alerts</span>'
            . '<a href="alerts.php" class="small">View alerts<i class="bi bi-chevron-right ms-1" aria-hidden="true"></i></a>'
            . '</div></div>';
    }

    if ($state === 'unchecked') {
        return '<div class="alert-panel alert alert-warning d-flex flex-wrap align-items-start gap-2 mb-4" role="alert" data-alert-state="unchecked">'
            . '<i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>'
            . '<div class="me-auto"><div class="fw-semibold">Alerts could not be fully checked</div>'
            . '<div class="small">No large commitments are due in the next ' . UPCOMING_WINDOW_DAYS
            . ' days, but the low projected balance check didn\'t run: ' . $e($active['forecast_error']) . '</div></div>'
            . '<a href="alerts.php" class="btn btn-sm btn-outline-dark">View alerts</a>'
            . '</div>';
    }

    $items = '';
    foreach (array_slice($active['alerts'], 0, $limit) as $alert) {
        $icon = $alert['rule'] === 'ALERT-01' ? 'bi-graph-down-arrow' : 'bi-exclamation-triangle';
        $items .= '<li class="d-flex gap-2"><i class="bi ' . $icon . '" aria-hidden="true"></i>'
            . '<a href="' . $e(alert_link($alert)) . '" class="alert-link fw-normal">' . $e(alert_summary($alert)) . '</a></li>';
    }
    $more = $active['count'] - min($limit, $active['count']);
    if ($more > 0) {
        $items .= '<li class="text-body-secondary">and ' . $more . ' more</li>';
    }
    $unchecked = $active['forecast_error'] !== null
        ? '<div class="small mt-2"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>The low projected balance check didn\'t run: '
            . $e($active['forecast_error']) . '</div>'
        : '';

    return '<div class="alert-panel alert alert-danger mb-4" role="alert" data-alert-state="active">'
        . '<div class="d-flex flex-wrap align-items-start gap-2">'
        . '<i class="bi bi-bell-fill fs-5 lh-1" aria-hidden="true"></i>'
        . '<div class="me-auto"><div class="fw-semibold">' . alert_count_label($active['count']) . '</div>'
        . '<ul class="list-unstyled small mb-0 mt-1 d-grid gap-1">' . $items . '</ul>' . $unchecked . '</div>'
        . '<a href="alerts.php" class="btn btn-sm btn-danger">View all alerts</a>'
        . '</div></div>';
}

// The count next to "Alerts" in the sidebar: the number of alerts, "!" when a rule couldn't
// run, nothing when there are none. The hidden text says what the badge means.
function alert_nav_badge_html(array $active): string
{
    $state = alert_state($active);
    if ($state === 'none') {
        return '';
    }
    if ($state === 'unchecked') {
        return '<span class="badge rounded-pill text-bg-warning" title="Alerts could not be fully checked">'
            . '<span aria-hidden="true">!</span><span class="visually-hidden">, could not be fully checked</span></span>';
    }
    $label = alert_count_label($active['count']);
    return '<span class="badge rounded-pill text-bg-danger" title="' . $label . '">'
        . '<span aria-hidden="true">' . $active['count'] . '</span><span class="visually-hidden">, ' . $label . '</span></span>';
}
