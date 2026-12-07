<?php
// DASH-04 (MER-71): Dashboard forecast preview. Expects $forecast from getForecastRun(), the
// same run the Forecast page shows. Weekly organization-wide summary, known amounts apart from
// the ML estimate, projected final cash, the scenario and reference date, and a link to the
// full forecast. When the run is unavailable it says so and shows no numbers.
require_once __DIR__ . '/forecast_view.php';
?>
<div class="card h-100">
  <div class="card-header bg-body d-flex justify-content-between align-items-center">
    <span>30-day forecast</span>
    <a href="forecast.php" class="small">View full forecast<i class="bi bi-chevron-right ms-1"></i></a>
  </div>
  <?php if (!$forecast['available']): ?>
    <div class="card-body">
      <div class="fw-semibold"><i class="bi bi-exclamation-triangle text-warning me-1" aria-hidden="true"></i>Forecast unavailable</div>
      <p class="small text-body-secondary mb-0 mt-1"><?= htmlspecialchars(preg_replace('/^Forecast unavailable: /', '', $forecast['message'])) ?></p>
    </div>
  <?php else: ?>
    <?php
    $run = $forecast['run'];
    $totals = $run['totals'];
    $endRange = forecast_range($totals, 'ending_balance_with_ml');
    $lastDay = end($run['weeks'])['last_day'];
    ?>
    <div class="card-body pb-2">
      <div class="small text-body-secondary">
        <?php if ($run['simulated']): ?>
          <span class="badge text-bg-info-subtle border border-info-subtle text-info-emphasis me-1">Simulated: <?= htmlspecialchars($run['scenario']) ?></span>
        <?php endif; ?>
        As of <?= htmlspecialchars(format_date($run['reference_date'])) ?>
      </div>
      <div class="small text-body-secondary mt-2">Projected cash, <?= htmlspecialchars(format_date($lastDay)) ?></div>
      <div class="fs-4 fw-semibold"><?= htmlspecialchars(forecast_currency($totals['ending_balance_with_ml_cents'])) ?></div>
      <?php if ($endRange): ?>
        <div class="small"><?= htmlspecialchars(forecast_range_label($run) . ': ' . forecast_currency_short($endRange[0]) . ' to ' . forecast_currency_short($endRange[1])) ?></div>
      <?php endif; ?>
      <div class="small text-body-secondary">Known only: <?= htmlspecialchars(forecast_currency($totals['ending_balance_known_only_cents'])) ?></div>
      <div class="mt-2"><?= forecast_chart_svg($run, true) ?></div>
    </div>
    <div class="table-responsive overflow-y-hidden">
      <table class="table table-sm small align-middle mb-0">
        <caption class="visually-hidden">Weekly forecast summary</caption>
        <thead class="table-light">
          <tr>
            <th scope="col" class="ps-3">Week ending</th>
            <th scope="col" class="text-end">Known</th>
            <th scope="col" class="text-end">ML est.</th>
            <th scope="col" class="text-end pe-3">Balance</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($run['weeks'] as $week): ?>
            <?php $knownNet = $week['known_inflows_cents'] - $week['known_outflows_cents']; ?>
            <tr>
              <th scope="row" class="fw-normal ps-3 text-nowrap"><?= htmlspecialchars(date('M j', strtotime($week['last_day']))) ?></th>
              <td class="text-end text-nowrap"><?= htmlspecialchars(($knownNet > 0 ? '+' : '') . forecast_currency_short($knownNet)) ?></td>
              <td class="text-end text-nowrap text-body-secondary"><?= htmlspecialchars(($week['ml_estimated_net_cents'] > 0 ? '+' : '') . forecast_currency_short($week['ml_estimated_net_cents'])) ?></td>
              <td class="text-end text-nowrap pe-3"><?= htmlspecialchars(forecast_currency_short($week['ending_balance_with_ml_cents'])) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="card-footer bg-body small text-body-secondary">
      "Known" is scheduled records; "ML est." is an estimate, not a guarantee.
    </div>
  <?php endif; ?>
</div>
