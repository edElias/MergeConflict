<?php
// ML-04 (MER-67): The full 30-day forecast. Expects $forecast from getForecastRun() and
// $fundNames from forecast_fund_names(). Known amounts (posted cash and planning records) are
// shown apart from the ML estimate; the ML part is labeled as an estimate everywhere it appears.
// When the run is unavailable, the reason is shown and no forecast numbers are.
require_once __DIR__ . '/forecast_view.php';
?>
<?php if (!$forecast['available']): ?>
  <div class="alert alert-warning d-flex" role="alert">
    <i class="bi bi-exclamation-triangle me-2" aria-hidden="true"></i>
    <div>
      <div class="fw-semibold">Forecast unavailable</div>
      <div class="small"><?= htmlspecialchars(preg_replace('/^Forecast unavailable: /', '', $forecast['message'])) ?></div>
    </div>
  </div>
<?php else: ?>
  <?php
  $run = $forecast['run'];
  $totals = $run['totals'];
  $rangeLabel = forecast_range_label($run);
  $endRange = forecast_range($totals, 'ending_balance_with_ml');
  $lastDay = end($run['weeks'])['last_day'];
  $knownNet = $totals['known_inflows_cents'] - $totals['known_outflows_cents'];
  $kinds = ['expected_inflow' => 'Expected inflow', 'commitment' => 'Commitment'];
  // MER-68: getCurrentForecast() adds this app's Planned commitments and Expected inflows that
  // fall in the forecast's dates; those items have origin 'planning_records'.
  $adjustment = $run['planning_adjustment'] ?? null;
  $addedCount = $adjustment ? $adjustment['records_applied'] + $adjustment['records_overdue'] : 0;
  $fromApp = fn(array $item) => ($item['origin'] ?? '') === 'planning_records'
      ? ' <span class="badge text-bg-light border ms-1">Added in CivicFunds</span>' : '';
  ?>

  <?php if ($run['simulated']): ?>
    <div class="alert alert-info d-flex" role="note">
      <i class="bi bi-info-circle me-2" aria-hidden="true"></i>
      <div>
        <span class="fw-semibold">Simulated scenario: <?= htmlspecialchars($run['scenario']) ?>.</span>
        This forecast is built on simulated history, not this organization's live records. Its dates and
        starting cash come from the simulation, so they don't match the balances elsewhere in the app.
      </div>
    </div>
  <?php endif; ?>

  <?php if ($adjustment !== null): ?>
    <p class="small text-body-secondary mb-2">
      <i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>
      <?php if ($addedCount > 0): ?>
        Updated with <?= $addedCount ?> <?= $addedCount === 1 ? 'commitment or expected inflow' : 'commitments and expected inflows' ?>
        entered in CivicFunds, marked "Added in CivicFunds". A record that is also part of the scenario is counted twice.
      <?php else: ?>
        Recalculated with this app's commitments and expected inflows each time the page loads. None of them fall
        within or before the forecast period, so this is the saved run unchanged.
      <?php endif; ?>
    </p>
  <?php endif; ?>

  <dl class="forecast-meta d-flex flex-wrap column-gap-4 row-gap-1 small text-body-secondary mb-4">
    <div><dt class="d-inline fw-normal">Reference date:</dt>
      <dd class="d-inline text-body ms-1"><?= htmlspecialchars(format_date($run['reference_date'])) ?></dd></div>
    <div><dt class="d-inline fw-normal">Forecast period:</dt>
      <dd class="d-inline text-body ms-1"><?= htmlspecialchars(format_date($run['weeks'][0]['first_day'])) ?> to <?= htmlspecialchars(format_date($lastDay)) ?></dd></div>
    <div><dt class="d-inline fw-normal">Generated:</dt>
      <dd class="d-inline text-body ms-1"><?= htmlspecialchars(forecast_generated_label($run)) ?></dd></div>
    <div><dt class="d-inline fw-normal">Model:</dt>
      <dd class="d-inline text-body ms-1"><?= htmlspecialchars($run['model']['id'] . ' v' . $run['model']['version']) ?></dd></div>
  </dl>

  <div class="row g-3 mb-4">
    <div class="col-12 col-sm-6 col-xl-3">
      <div class="card h-100"><div class="card-body">
        <div class="text-body-secondary small">Starting cash</div>
        <div class="fs-4 fw-semibold mt-1"><?= htmlspecialchars(forecast_currency($run['starting_cash_cents'])) ?></div>
        <div class="text-body-secondary small mt-1">Posted cash at the end of <?= htmlspecialchars(format_date($run['reference_date'])) ?></div>
      </div></div>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
      <div class="card h-100"><div class="card-body">
        <div class="text-body-secondary small">Known activity (30 days)</div>
        <div class="fs-4 fw-semibold mt-1"><?= htmlspecialchars(($knownNet > 0 ? '+' : '') . forecast_currency($knownNet)) ?></div>
        <div class="text-body-secondary small mt-1">
          <?= htmlspecialchars(forecast_currency($totals['known_inflows_cents'])) ?> in,
          <?= htmlspecialchars(forecast_currency($totals['known_outflows_cents'])) ?> out, from scheduled records
        </div>
      </div></div>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
      <div class="card h-100 forecast-estimate"><div class="card-body">
        <div class="text-body-secondary small">ML estimated net <span class="badge text-bg-light border ms-1">Estimate</span></div>
        <div class="fs-4 fw-semibold mt-1"><?= htmlspecialchars(($totals['ml_estimated_net_cents'] > 0 ? '+' : '') . forecast_currency($totals['ml_estimated_net_cents'])) ?></div>
        <div class="text-body-secondary small mt-1">Routine activity that isn't scheduled; not a scheduled amount</div>
      </div></div>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
      <div class="card h-100 forecast-estimate"><div class="card-body">
        <div class="text-body-secondary small">Projected cash, <?= htmlspecialchars(format_date($lastDay)) ?></div>
        <div class="fs-4 fw-semibold mt-1"><?= htmlspecialchars(forecast_currency($totals['ending_balance_with_ml_cents'])) ?></div>
        <?php if ($endRange): ?>
          <div class="small mt-1"><?= htmlspecialchars($rangeLabel . ': ' . forecast_currency($endRange[0]) . ' to ' . forecast_currency($endRange[1])) ?></div>
        <?php endif; ?>
        <div class="text-body-secondary small mt-1">Known only: <?= htmlspecialchars(forecast_currency($totals['ending_balance_known_only_cents'])) ?></div>
      </div></div>
    </div>
  </div>

  <div class="card mb-4">
    <div class="card-header bg-body">Projected cash by week</div>
    <div class="card-body">
      <?= forecast_chart_svg($run) ?>
      <ul class="forecast-legend list-inline small text-body-secondary mb-0 mt-2">
        <li class="list-inline-item"><span class="forecast-key forecast-key-ml" aria-hidden="true"></span>With ML estimate</li>
        <li class="list-inline-item"><span class="forecast-key forecast-key-known" aria-hidden="true"></span>Known amounts only</li>
        <?php if ($endRange): ?>
          <li class="list-inline-item"><span class="forecast-key forecast-key-band" aria-hidden="true"></span><?= htmlspecialchars($rangeLabel) ?></li>
        <?php endif; ?>
      </ul>
    </div>
  </div>

  <div class="card mb-4">
    <div class="card-header bg-body">Weekly ending balances</div>
    <div class="table-responsive">
      <table class="table align-middle mb-0">
        <thead class="table-light small">
          <tr>
            <th scope="col">Week</th>
            <th scope="col" class="text-end">Known inflows</th>
            <th scope="col" class="text-end">Known outflows</th>
            <th scope="col" class="text-end">ML estimate</th>
            <th scope="col" class="text-end">Balance, known only</th>
            <th scope="col" class="text-end">Balance, with ML</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($run['weeks'] as $week): ?>
            <?php $mlRange = forecast_range($week, 'ml_estimated_net'); $balRange = forecast_range($week, 'ending_balance_with_ml'); ?>
            <tr>
              <th scope="row" class="fw-normal text-nowrap">
                <?= htmlspecialchars(forecast_week_label($week)) ?>
                <?php if ($week['days'] !== 7): ?><span class="small text-body-secondary">(<?= (int) $week['days'] ?> days)</span><?php endif; ?>
              </th>
              <td class="text-end text-nowrap"><?= htmlspecialchars(forecast_currency($week['known_inflows_cents'])) ?></td>
              <td class="text-end text-nowrap"><?= htmlspecialchars(forecast_currency($week['known_outflows_cents'])) ?></td>
              <td class="text-end text-nowrap forecast-estimate-cell">
                <?= htmlspecialchars(forecast_currency($week['ml_estimated_net_cents'])) ?>
                <?php if ($mlRange): ?>
                  <div class="small text-body-secondary"><?= htmlspecialchars(forecast_currency_short($mlRange[0])) ?> to <?= htmlspecialchars(forecast_currency_short($mlRange[1])) ?></div>
                <?php endif; ?>
              </td>
              <td class="text-end text-nowrap"><?= htmlspecialchars(forecast_currency($week['ending_balance_known_only_cents'])) ?></td>
              <td class="text-end text-nowrap fw-semibold">
                <?= htmlspecialchars(forecast_currency($week['ending_balance_with_ml_cents'])) ?>
                <?php if ($balRange): ?>
                  <div class="small fw-normal text-body-secondary"><?= htmlspecialchars(forecast_currency_short($balRange[0])) ?> to <?= htmlspecialchars(forecast_currency_short($balRange[1])) ?></div>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot class="table-group-divider">
          <tr class="fw-semibold">
            <th scope="row">30-day total</th>
            <td class="text-end text-nowrap"><?= htmlspecialchars(forecast_currency($totals['known_inflows_cents'])) ?></td>
            <td class="text-end text-nowrap"><?= htmlspecialchars(forecast_currency($totals['known_outflows_cents'])) ?></td>
            <td class="text-end text-nowrap"><?= htmlspecialchars(forecast_currency($totals['ml_estimated_net_cents'])) ?></td>
            <td class="text-end text-nowrap"><?= htmlspecialchars(forecast_currency($totals['ending_balance_known_only_cents'])) ?></td>
            <td class="text-end text-nowrap"><?= htmlspecialchars(forecast_currency($totals['ending_balance_with_ml_cents'])) ?></td>
          </tr>
        </tfoot>
      </table>
    </div>
    <div class="card-footer bg-body small text-body-secondary">
      Small figures under the ML estimate and the with-ML balance are the <?= htmlspecialchars($rangeLabel) ?>.
    </div>
  </div>

  <div class="card mb-4">
    <div class="card-header bg-body">Known items in the forecast</div>
    <div class="table-responsive">
      <table class="table align-middle mb-0">
        <thead class="table-light small">
          <tr>
            <th scope="col">Date</th>
            <th scope="col">Name</th>
            <th scope="col">Fund</th>
            <th scope="col">Type</th>
            <th scope="col" class="text-end">Amount</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($run['known_items'] as $item): ?>
            <tr>
              <td class="text-nowrap"><?= htmlspecialchars(format_date($item['effective_date'])) ?></td>
              <td><?= htmlspecialchars($item['name']) ?><?= $fromApp($item) ?></td>
              <td><?= htmlspecialchars($fundNames[$item['fund_id']] ?? $item['fund_id']) ?></td>
              <td class="text-nowrap"><?= htmlspecialchars($kinds[$item['kind']]) ?></td>
              <td class="text-end text-nowrap"><?= htmlspecialchars(forecast_currency($item['amount_cents'])) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$run['known_items']): ?>
            <tr><td colspan="5" class="text-center text-body-secondary py-4">No commitments or expected inflows fall in these 30 days.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <?php if ($run['overdue_items']): ?>
    <div class="card mb-4 border-warning-subtle">
      <div class="card-header bg-warning-subtle">
        Overdue as of <?= htmlspecialchars(format_date($run['reference_date'])) ?>
        <span class="small text-body-secondary">(not included in any week or total)</span>
      </div>
      <ul class="list-group list-group-flush">
        <?php foreach ($run['overdue_items'] as $item): ?>
          <li class="list-group-item d-flex flex-wrap gap-2">
            <span class="me-auto">
              <?= htmlspecialchars($item['name']) ?><?= $fromApp($item) ?>
              <span class="d-block small text-body-secondary">
                <?= htmlspecialchars($kinds[$item['kind']]) ?> · <?= htmlspecialchars($fundNames[$item['fund_id']] ?? $item['fund_id']) ?>
                · was due <?= htmlspecialchars(format_date($item['effective_date'])) ?>
              </span>
            </span>
            <span class="text-nowrap"><?= htmlspecialchars(forecast_currency($item['amount_cents'])) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <div class="small text-body-secondary">
    <p class="mb-1">
      <strong>Known amounts</strong> are posted cash and scheduled commitments and expected inflows.
      <strong>The ML estimate</strong> covers routine activity that isn't scheduled. It is an estimate, not a
      guarantee: actual cash can land outside the <?= htmlspecialchars($rangeLabel) ?>.
    </p>
    <p class="mb-0">
      The ML estimate is organization-wide only; there are no per-fund predictions. Commitments lower cash and
      expected inflows raise it; both are listed as positive amounts.
    </p>
  </div>
<?php endif; ?>
