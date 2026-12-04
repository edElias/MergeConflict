<?php
// DASH-03 (MER-70): "Next 30 days" on the dashboard. Expects $upcoming from
// getUpcomingActivity(). Inflows and commitments are shown separately, each with its total,
// its soonest records, and labels for the soonest and largest one. Each record opens its
// details; "View all" opens Inflows & Commitments with the same records filtered (PLAN-05).
require_once __DIR__ . '/format.php';

$groups = [
    'inflow' => ['Expected inflows', 'bi-arrow-down-left', 'Expected',
                 'No expected inflows in the next ' . UPCOMING_WINDOW_DAYS . ' days.'],
    'commitment' => ['Commitments due', 'bi-arrow-up-right', 'Planned',
                     'No commitments due in the next ' . UPCOMING_WINDOW_DAYS . ' days.'],
];
?>
<section class="mb-4" aria-labelledby="upcoming-heading">
  <div class="d-flex flex-wrap align-items-baseline gap-2 mb-2">
    <h2 id="upcoming-heading" class="h5 mb-0">Next <?= UPCOMING_WINDOW_DAYS ?> days</h2>
    <span class="text-body-secondary small">
      <?= htmlspecialchars(format_date($upcoming['from'])) ?> to <?= htmlspecialchars(format_date($upcoming['to'])) ?>.
      Planned amounts only; they don't change cash until posted.
    </span>
  </div>
  <div class="row g-3">
    <?php foreach ($groups as $type => [$title, $icon, $status, $emptyText]): ?>
      <?php
      $group = $upcoming[$type];
      $allUrl = 'inflows.php?' . http_build_query(['type' => $type, 'status' => $status,
                                                   'from' => $upcoming['from'], 'to' => $upcoming['to']]);
      ?>
      <div class="col-12 col-md-6">
        <div class="card h-100">
          <div class="card-header bg-body d-flex justify-content-between align-items-center">
            <span><i class="bi <?= $icon ?> me-1" aria-hidden="true"></i><?= htmlspecialchars($title) ?></span>
            <a href="<?= htmlspecialchars($allUrl) ?>" class="small">View all<i class="bi bi-chevron-right ms-1"></i></a>
          </div>
          <div class="card-body pb-2 flex-grow-0">
            <div class="fs-4 fw-semibold"><?= htmlspecialchars(format_currency($group['total'])) ?></div>
            <div class="text-body-secondary small">
              <?= $group['count'] ?> <?= $group['count'] === 1 ? 'record' : 'records' ?>
            </div>
          </div>
          <?php if (!$group['items']): ?>
            <div class="card-body pt-0 text-body-secondary small"><?= htmlspecialchars($emptyText) ?></div>
          <?php else: ?>
            <ul class="list-group list-group-flush">
              <?php foreach ($group['items'] as $item): ?>
                <?php $id = (int) $item['id']; ?>
                <li class="list-group-item">
                  <a href="planning_edit.php?type=<?= $type ?>&amp;id=<?= $id ?>"
                     class="d-flex align-items-start gap-2 text-decoration-none text-body">
                    <span class="me-auto">
                      <span class="d-block"><?= htmlspecialchars($item['name'] !== '' ? $item['name'] : '(untitled)') ?></span>
                      <span class="d-block small text-body-secondary">
                        <?= htmlspecialchars(format_date($item['date'])) ?> · <?= htmlspecialchars($item['fund_name']) ?>
                      </span>
                      <?php if ($id === $group['nearest_id']): ?>
                        <span class="badge text-bg-light border mt-1"><i class="bi bi-clock me-1" aria-hidden="true"></i>Soonest</span>
                      <?php endif; ?>
                      <?php if ($id === $group['largest_id']): ?>
                        <span class="badge text-bg-light border mt-1"><i class="bi bi-arrow-up me-1" aria-hidden="true"></i>Largest</span>
                      <?php endif; ?>
                    </span>
                    <span class="text-nowrap fw-semibold"><?= htmlspecialchars(format_currency((float) $item['amount'])) ?></span>
                  </a>
                </li>
              <?php endforeach; ?>
            </ul>
            <?php if ($group['more'] > 0): ?>
              <div class="card-footer bg-body small">
                <a href="<?= htmlspecialchars($allUrl) ?>"><?= $group['more'] ?> more<i class="bi bi-chevron-right ms-1"></i></a>
              </div>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</section>
