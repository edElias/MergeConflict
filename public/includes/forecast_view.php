<?php
// ML-04 (MER-67) / DASH-04 (MER-71): Display helpers for the saved forecast run.
// The run comes from getForecastRun() (forecast_run_data.php, contract in
// docs/forecast_interface.md). These helpers only format it: amounts come from the _cents
// fields, nothing is recalculated, and nothing is shown when the run is unavailable.
// The Forecast page and the dashboard preview both use them, so they always show the same run.

require_once __DIR__ . '/format.php';

// Full currency from integer cents, e.g. 2126016002 -> "$21,260,160.02".
function forecast_currency(int $cents): string
{
    return format_currency($cents / 100);
}

// Short currency for tight spaces and chart labels, e.g. "$21.26M", "-$184.0K", "$950".
function forecast_currency_short(int $cents): string
{
    $sign = $cents < 0 ? '-' : '';
    $dollars = abs($cents) / 100;
    foreach ([1_000_000_000 => 'B', 1_000_000 => 'M', 1_000 => 'K'] as $size => $suffix) {
        if ($dollars >= $size) {
            return $sign . '$' . number_format($dollars / $size, $size === 1_000 ? 1 : 2) . $suffix;
        }
    }
    return $sign . '$' . number_format($dollars);
}

// The interval's coverage as a label, e.g. "0.80" -> "80% range (estimate)".
function forecast_range_label(array $run): string
{
    $percent = rtrim(rtrim(number_format((float) $run['model']['interval_nominal_coverage'] * 100, 1), '0'), '.');
    return $percent . '% range (estimate)';
}

// [lower_cents, upper_cents] for a money field that has a range in the run, or null.
// Weeks have ml_estimated_net_lower/_upper. Contract 1.1 adds ending_balance_with_ml_lower/_upper
// to every week and to totals; with a 1.0 file those are absent and no range is shown.
function forecast_range(array $row, string $field): ?array
{
    $lower = $row[$field . '_lower_cents'] ?? null;
    $upper = $row[$field . '_upper_cents'] ?? null;
    return is_int($lower) && is_int($upper) ? [$lower, $upper] : null;
}

// "Nov 1 – Nov 7, 2025" style label for a week of the run.
function forecast_week_label(array $week): string
{
    $first = strtotime($week['first_day']);
    $last = strtotime($week['last_day']);
    return date('M j', $first) . ' – ' . date('M j, Y', $last);
}

// When the run was generated, in the run's own time zone, e.g. "Dec 6, 2026, 6:25 PM CST".
function forecast_generated_label(array $run): string
{
    try {
        $zone = new DateTimeZone($run['timezone']);
    } catch (Exception) {
        $zone = new DateTimeZone('UTC');
    }
    $time = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $run['generated_at'], new DateTimeZone('UTC'));
    return $time ? $time->setTimezone($zone)->format('M j, Y, g:i A T') : $run['generated_at'];
}

// Fund names for the fund ids the run uses, from the funds table: the fund code (GEN, CAP, ...;
// MER-52), or FUND-<id> for an app record on a fund without a code (MER-68). An id with no
// matching fund is shown as the id itself.
function forecast_fund_names(PDO $pdo): array
{
    $names = [];
    try {
        foreach ($pdo->query('SELECT id, fund_code, name FROM funds') as $fund) {
            $names[$fund['fund_code'] ?: 'FUND-' . $fund['id']] = $fund['name'];
        }
    } catch (PDOException) {
        return [];
    }
    return $names;
}

// Inline SVG of the projected balance: the known-only line, the with-ML line, and the
// with-ML range when the run has one. Points are the reference date, then each week's end.
// $compact draws a small version without axis labels (dashboard preview).
function forecast_chart_svg(array $run, bool $compact = false): string
{
    [$width, $height] = $compact ? [320, 110] : [960, 260];
    [$left, $right, $top, $bottom] = $compact ? [4, 4, 8, 8] : [72, 8, 16, 30];

    $dates = [$run['reference_date']];
    $known = [$run['starting_cash_cents']];
    $withMl = [$run['starting_cash_cents']];
    $lower = [$run['starting_cash_cents']];
    $upper = [$run['starting_cash_cents']];
    $hasRange = true;
    foreach ($run['weeks'] as $week) {
        $dates[] = $week['last_day'];
        $known[] = $week['ending_balance_known_only_cents'];
        $withMl[] = $week['ending_balance_with_ml_cents'];
        $range = forecast_range($week, 'ending_balance_with_ml');
        $hasRange = $hasRange && $range !== null;
        [$lower[], $upper[]] = $range ?? [$week['ending_balance_with_ml_cents'], $week['ending_balance_with_ml_cents']];
    }

    $values = array_merge($known, $withMl, $hasRange ? $lower : [], $hasRange ? $upper : []);
    $min = min($values);
    $max = max($values);
    $pad = max(($max - $min) * 0.1, 100000); // at least $1,000 of headroom so a flat line isn't on the edge
    [$min, $max] = [$min - $pad, $max + $pad];

    $plotW = $width - $left - $right;
    $plotH = $height - $top - $bottom;
    $x = fn(int $i) => round($left + $plotW * $i / (count($dates) - 1), 1);
    $y = fn(int $cents) => round($top + $plotH * ($max - $cents) / ($max - $min), 1);
    $line = fn(array $series) => implode(' ', array_map(fn($i) => $x($i) . ',' . $y($series[$i]), array_keys($series)));

    $label = 'Projected cash from ' . forecast_currency($run['starting_cash_cents']) . ' on '
        . format_date($run['reference_date']) . ' to ' . forecast_currency($run['totals']['ending_balance_with_ml_cents'])
        . ' with the ML estimate, or ' . forecast_currency($run['totals']['ending_balance_known_only_cents'])
        . ' from known amounts only, on ' . format_date(end($dates)) . '.';

    $svg = '<svg class="forecast-chart" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="'
        . htmlspecialchars($label) . '" xmlns="http://www.w3.org/2000/svg">';

    if (!$compact) {
        // Three horizontal gridlines with short currency labels, and a date under each point.
        foreach ([0, 0.5, 1] as $step) {
            $cents = (int) round($min + ($max - $min) * $step);
            $gy = $y($cents);
            $svg .= '<line class="forecast-grid" x1="' . $left . '" x2="' . ($width - $right) . '" y1="' . $gy . '" y2="' . $gy . '"/>';
            $svg .= '<text class="forecast-axis" x="' . ($left - 8) . '" y="' . ($gy + 4) . '" text-anchor="end">'
                . htmlspecialchars(forecast_currency_short($cents)) . '</text>';
        }
        foreach ($dates as $i => $date) {
            $anchor = $i === count($dates) - 1 ? 'end' : 'middle'; // keep the last date inside the chart
            $svg .= '<text class="forecast-axis" x="' . $x($i) . '" y="' . ($height - 8) . '" text-anchor="' . $anchor . '">'
                . date('M j', strtotime($date)) . '</text>';
        }
    }

    if ($hasRange) {
        $band = $line($upper) . ' ' . implode(' ', array_map(
            fn($i) => $x($i) . ',' . $y($lower[$i]), array_reverse(array_keys($lower))
        ));
        $svg .= '<polygon class="forecast-band" points="' . $band . '"/>';
    }
    $svg .= '<polyline class="forecast-line-known" points="' . $line($known) . '"/>';
    $svg .= '<polyline class="forecast-line-ml" points="' . $line($withMl) . '"/>';
    if (!$compact) {
        foreach ($withMl as $i => $cents) {
            $svg .= '<circle class="forecast-point-ml" cx="' . $x($i) . '" cy="' . $y($cents) . '" r="3"/>';
        }
    }

    // Hover readout (app.js): a guide line and markers that move to the nearest point.
    $svg .= '<g class="forecast-hover" visibility="hidden" aria-hidden="true">'
        . '<line class="forecast-hover-line" y1="' . $top . '" y2="' . ($height - $bottom) . '"/>'
        . '<circle class="forecast-hover-known" r="' . ($compact ? 3 : 4.5) . '"/>'
        . '<circle class="forecast-hover-ml" r="' . ($compact ? 3 : 4.5) . '"/></g>';
    $svg .= '</svg>';

    // The value at each point, already formatted, for the hover readout.
    $rangeLabel = forecast_range_label($run);
    $points = [];
    foreach ($dates as $i => $date) {
        $points[] = [
            'x' => $x($i), 'y_ml' => $y($withMl[$i]), 'y_known' => $y($known[$i]),
            'title' => format_date($date),
            'note' => $i === 0 ? 'Starting cash (reference date)' : 'End of week ' . $i,
            'ml' => forecast_currency($withMl[$i]),
            'known' => forecast_currency($known[$i]),
            'range' => $hasRange && $i > 0 ? forecast_currency($lower[$i]) . ' to ' . forecast_currency($upper[$i]) : null,
        ];
    }
    $data = ['points' => $points, 'range_label' => $rangeLabel];

    return '<div class="forecast-chart-wrap" tabindex="0" data-forecast-chart="'
        . htmlspecialchars(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '"'
        . ' aria-label="Projected cash chart. Hover, or use the left and right arrow keys, to read each week.">'
        . $svg . '<div class="forecast-tooltip" role="status" aria-live="polite" hidden></div></div>';
}
