<?php
require __DIR__ . '/includes/auth.php';
// ALERT-01 to ALERT-03 (MER-79 to MER-81): Active alerts, worked out on each page load.
$displayName = $_SESSION['display_name'];
$pageTitle = 'Alerts';
$activePage = 'alerts';
$liveRefresh = true; // DASH-06: redraws itself when the data changes (live_refresh.js)

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/format.php';
require_once __DIR__ . '/includes/alert_data.php';
$active = getActiveAlerts($pdo);
$activeAlerts = $active; // DASH-05: the sidebar count uses the same result

require __DIR__ . '/includes/header.php';
require __DIR__ . '/includes/nav.php';
?>
<h1 class="h3 mb-1">Alerts</h1>
<p class="text-body-secondary mb-4">Rule-based warnings about projected cash and large upcoming commitments. An alert clears by itself when its condition ends.</p>

<?php if ($active['forecast_error'] !== null): ?>
  <div class="alert alert-warning d-flex" role="alert">
    <i class="bi bi-exclamation-triangle me-2" aria-hidden="true"></i>
    <div>
      <div class="fw-semibold">Low projected balance could not be checked</div>
      <div class="small"><?= htmlspecialchars($active['forecast_error']) ?></div>
    </div>
  </div>
<?php endif; ?>

<div class="card">
  <div class="card-header bg-body">Active alerts (<?= $active['count'] ?>)</div>
  <div class="table-responsive">
    <table class="table align-middle mb-0">
      <thead class="table-light small">
        <tr>
          <th scope="col">Alert</th>
          <th scope="col">Details</th>
          <th scope="col">Fund</th>
          <th scope="col">Date</th>
          <th scope="col" class="text-end">Amount</th>
          <th scope="col"><span class="visually-hidden">Action</span></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($active['alerts'] as $a): ?>
          <?php $amount = format_currency($a['amount_cents'] / 100); ?>
          <tr>
            <?php if ($a['rule'] === 'ALERT-01'): ?>
              <td class="text-nowrap"><span class="badge text-bg-danger"><i class="bi bi-graph-down-arrow me-1" aria-hidden="true"></i>Low projected balance</span></td>
              <td>
                Lowest projected balance in the simulated 30-day forecast
                <div class="small text-body-secondary"><?= $a['weeks_below'] ?> of 5 forecast periods below the threshold. Includes an ML estimate.</div>
              </td>
              <td>Organization-wide</td>
              <td class="text-nowrap"><?= htmlspecialchars(format_date($a['first_day'])) ?> to <?= htmlspecialchars(format_date($a['last_day'])) ?></td>
              <td class="text-end text-nowrap fw-semibold"><?= htmlspecialchars($amount) ?></td>
              <td class="text-end text-nowrap"><a href="forecast.php">View forecast</a></td>
            <?php else: ?>
              <td class="text-nowrap"><span class="badge text-bg-warning"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Large commitment</span></td>
              <td><?= htmlspecialchars($a['name']) ?></td>
              <td><?= htmlspecialchars($a['fund_name']) ?></td>
              <td class="text-nowrap">Due <?= htmlspecialchars(format_date($a['date'])) ?></td>
              <td class="text-end text-nowrap fw-semibold"><?= htmlspecialchars($amount) ?></td>
              <td class="text-end text-nowrap"><a href="planning_edit.php?type=commitment&amp;id=<?= $a['id'] ?>">View commitment</a></td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
        <?php if (!$active['alerts']): ?>
          <tr>
            <td colspan="6" class="text-center text-body-secondary py-5">
              <i class="bi bi-check-circle me-1" aria-hidden="true"></i><?= $active['forecast_error'] === null ? 'No active alerts.' : 'No large commitments due in the next 30 days.' ?>
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<p class="small text-body-secondary mt-3 mb-0">
  Provisional thresholds: projected organization cash below <?= htmlspecialchars(format_currency(ALERT_LOW_BALANCE_CENTS / 100)) ?>
  in the simulated forecast, or a Planned commitment of <?= htmlspecialchars(format_currency(ALERT_LARGE_COMMITMENT_CENTS / 100)) ?>
  or more due in the next <?= UPCOMING_WINDOW_DAYS ?> days.
</p>
<?php
require __DIR__ . '/includes/nav_end.php';
require __DIR__ . '/includes/footer.php';
