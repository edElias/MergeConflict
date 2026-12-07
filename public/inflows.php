<?php
require __DIR__ . '/includes/auth.php';
// MER-15: Inflows & Commitments page, laid out per the Figma design.
// PLAN-01 / PLAN-02: Commitments and expected inflows can be added and are listed here.
// PLAN-03: Each record opens on planning_edit.php, which names the record that was just edited.
// PLAN-05 (MER-74): One list of both record types, filtered by type, fund, status, and date
// range, in a chosen order. The filters are a GET form, so they combine, stay in the URL, and
// "Clear filters" returns the full list. Completed, Received, and Cancelled records stay
// listed as history; planning records are plans, not posted transactions.
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/format.php';
require_once __DIR__ . '/includes/commitment_data.php';
require_once __DIR__ . '/includes/expected_inflow_data.php';
require_once __DIR__ . '/includes/planning_list_data.php';

$funds = getPlanningFilterFunds($pdo);
[$filters, $values, $filterErrors] = planning_filters($_GET, $funds);
$records = getPlanningRecords($pdo, $filters);
$filtering = array_diff_key($filters, ['sort' => true]) !== [];
$total = $filtering ? count(getPlanningRecords($pdo)) : count($records);

// Confirmations for a record that was just saved (PLAN-01, PLAN-02) or edited (PLAN-03).
$createdId = filter_input(INPUT_GET, 'created', FILTER_VALIDATE_INT);
$created = $createdId ? get_planning_record($pdo, 'commitment', $createdId) : null;
$inflowCreatedId = filter_input(INPUT_GET, 'inflow_created', FILTER_VALIDATE_INT);
$inflowCreated = $inflowCreatedId ? get_planning_record($pdo, 'inflow', $inflowCreatedId) : null;
$updatedId = filter_input(INPUT_GET, 'updated', FILTER_VALIDATE_INT);
$updated = $updatedId ? get_planning_record($pdo, (string) filter_input(INPUT_GET, 'type'), $updatedId) : null;

// Next-30-day totals of Planned commitments and Expected inflows on active funds.
$summaries = [
    'Commitments due'  => getCommitmentsDueTotal($pdo),
    'Expected inflows' => getExpectedInflowsTotal($pdo, date('Y-m-d'), date('Y-m-d', strtotime('+30 days'))),
];

$typeTabs = ['' => 'All'] + array_map(fn($t) => ucfirst($t['noun']) . 's', PLANNING_TYPES);
$typeTabs['inflow'] = 'Expected inflows';

$displayName = $_SESSION['display_name'];
$pageTitle = 'Inflows & Commitments';
$activePage = 'planning';
$liveRefresh = true; // DASH-06: redraws itself when the data changes (live_refresh.js)

require __DIR__ . '/includes/header.php';
require __DIR__ . '/includes/nav.php';
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-1">
  <h1 class="h3 mb-0 me-auto">Inflows &amp; Commitments</h1>
  <a href="commitment_new.php" class="btn btn-sm btn-outline-secondary">
    <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add commitment
  </a>
  <a href="create_inflow.php" class="btn btn-sm btn-primary">
    <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add expected inflow
  </a>
</div>
<p class="text-body-secondary mb-4">Upcoming money in and out across active funds.</p>

<?php if ($created): ?>
  <div class="alert alert-success d-flex align-items-center" role="status">
    <i class="bi bi-check-circle me-2"></i>
    <div><?= htmlspecialchars($created['name']) ?> was saved as a <?= htmlspecialchars($created['status']) ?> commitment on <?= htmlspecialchars($created['fund_name']) ?>.</div>
  </div>
<?php endif; ?>

<?php if ($inflowCreated): ?>
  <div class="alert alert-success d-flex align-items-center" role="status">
    <i class="bi bi-check-circle me-2"></i>
    <div><?= htmlspecialchars($inflowCreated['name']) ?> was saved as an <?= htmlspecialchars($inflowCreated['status']) ?> inflow on <?= htmlspecialchars($inflowCreated['fund_name']) ?>.</div>
  </div>
<?php endif; ?>

<?php if ($updated): ?>
  <div class="alert alert-success d-flex align-items-center" role="status">
    <i class="bi bi-check-circle me-2"></i>
    <div>Changes to <?= htmlspecialchars($updated['name']) ?> were saved. It is <?= htmlspecialchars($updated['status']) ?> on <?= htmlspecialchars($updated['fund_name']) ?>.</div>
  </div>
<?php endif; ?>

<div class="row g-3 mb-4">
  <?php foreach ($summaries as $label => $amount): ?>
    <div class="col-12 col-sm-6">
      <div class="card h-100">
        <div class="card-body">
          <div class="text-body-secondary small"><?= htmlspecialchars($label) ?></div>
          <div class="fs-4 fw-semibold mt-1"><?= htmlspecialchars(format_currency($amount)) ?></div>
          <div class="text-body-secondary small mt-1">Next 30 days</div>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<nav class="d-flex flex-wrap gap-2 mb-2" aria-label="Show record type">
  <?php foreach ($typeTabs as $key => $label): ?>
    <?php $isActive = $values['type'] === $key; $query = planning_list_query($values, ['type' => $key]); ?>
    <a href="inflows.php<?= $query === '' ? '' : '?' . htmlspecialchars($query) ?>"
       class="btn btn-sm rounded-pill <?= $isActive ? 'btn-dark' : 'btn-outline-secondary' ?>"
       <?= $isActive ? 'aria-current="page"' : '' ?>><?= htmlspecialchars($label) ?></a>
  <?php endforeach; ?>
</nav>

<form data-auto-submit action="inflows.php" method="get" class="d-flex flex-wrap align-items-end gap-2 mb-2" aria-label="Filter planning records">
  <?php if ($values['type'] !== ''): ?>
    <input type="hidden" name="type" value="<?= htmlspecialchars($values['type']) ?>">
  <?php endif; ?>
  <select class="form-select w-auto" name="fund" aria-label="Filter by fund">
    <option value="">Fund: All</option>
    <?php foreach ($funds as $fund): ?>
      <option value="<?= (int) $fund['id'] ?>" <?= $values['fund'] === (string) $fund['id'] ? 'selected' : '' ?>><?= htmlspecialchars($fund['name']) ?></option>
    <?php endforeach; ?>
  </select>
  <select class="form-select w-auto" name="status" aria-label="Filter by status">
    <option value="">Status: All</option>
    <?php foreach (planning_statuses() as $status): ?>
      <option value="<?= htmlspecialchars($status) ?>" <?= $values['status'] === $status ? 'selected' : '' ?>><?= htmlspecialchars($status) ?></option>
    <?php endforeach; ?>
  </select>
  <div class="input-group w-auto">
    <label class="input-group-text bg-body" for="filter-from">From</label>
    <input type="date" class="form-control <?= isset($filterErrors['from']) ? 'is-invalid' : '' ?>" id="filter-from"
           name="from" value="<?= htmlspecialchars($values['from']) ?>">
  </div>
  <div class="input-group w-auto">
    <label class="input-group-text bg-body" for="filter-to">To</label>
    <input type="date" class="form-control <?= isset($filterErrors['to']) ? 'is-invalid' : '' ?>" id="filter-to"
           name="to" value="<?= htmlspecialchars($values['to']) ?>">
  </div>
  <select class="form-select w-auto" name="sort" aria-label="Sort by">
    <?php foreach (PLANNING_SORTS as $key => [$label]): ?>
      <option value="<?= $key ?>" <?= $values['sort'] === $key ? 'selected' : '' ?>>Sort: <?= htmlspecialchars($label) ?></option>
    <?php endforeach; ?>
  </select>
  <?php // Filters apply on change (app.js, data-auto-submit). The hidden button keeps Enter working; ?>
  <?php // the noscript one is the Apply button for browsers without JavaScript. ?>
  <button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true">Apply filters</button>
  <noscript><button type="submit" class="btn btn-outline-primary"><i class="bi bi-funnel me-1" aria-hidden="true"></i>Apply</button></noscript>
</form>

<?php if ($filterErrors): ?>
  <div class="alert alert-warning py-2 small" role="alert">
    <?php foreach ($filterErrors as $message): ?>
      <div><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i><?= htmlspecialchars($message) ?></div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php // "Clear filters" sits beside the count, not in the filter row, so showing it never moves the controls. ?>
<div class="d-flex flex-wrap align-items-baseline gap-2 mb-2 small">
  <p class="text-body-secondary mb-0" role="status">
    <?= $filtering
        ? 'Showing ' . count($records) . ' of ' . $total . ' ' . ($total === 1 ? 'record' : 'records')
        : 'Showing all ' . $total . ' ' . ($total === 1 ? 'record' : 'records') ?>
  </p>
  <?php if ($filtering || $filterErrors || planning_list_query($values) !== ''): ?>
    <a href="inflows.php"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Clear filters</a>
  <?php endif; ?>
</div>

<div class="card">
  <div class="table-responsive">
    <table class="table align-middle mb-0">
      <thead class="table-light small">
        <tr>
          <th scope="col">Type</th>
          <th scope="col">Name</th>
          <th scope="col">Fund</th>
          <th scope="col">Date</th>
          <th scope="col">Status</th>
          <th scope="col" class="text-end">Amount</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($records as $record): ?>
          <?php
          $closed = planning_status_is_closed($record['type'], $record['status']);
          $isInflow = $record['type'] === 'inflow';
          ?>
          <tr class="<?= $closed ? 'text-body-secondary' : '' ?>">
            <td class="text-nowrap">
              <i class="bi <?= $isInflow ? 'bi-arrow-down-left' : 'bi-arrow-up-right' ?> me-1" aria-hidden="true"></i><?= $isInflow ? 'Expected inflow' : 'Commitment' ?>
            </td>
            <td>
              <a href="planning_edit.php?type=<?= $record['type'] ?>&amp;id=<?= (int) $record['id'] ?>"><?= htmlspecialchars($record['name'] !== '' ? $record['name'] : '(untitled)') ?></a>
            </td>
            <td><?= htmlspecialchars($record['fund_name']) ?></td>
            <td class="text-nowrap"><?= htmlspecialchars(format_date($record['date'])) ?></td>
            <td>
              <span class="badge <?= $closed ? 'text-bg-light border' : ($isInflow ? 'bg-primary-subtle text-primary' : 'text-bg-secondary') ?>">
                <?php if ($closed): ?><i class="bi bi-clock-history me-1" aria-hidden="true"></i><?php endif; ?><?= htmlspecialchars($record['status']) ?>
              </span>
            </td>
            <td class="text-end text-nowrap"><?= htmlspecialchars(format_currency((float) $record['amount'])) ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$records): ?>
          <tr>
            <td colspan="6" class="text-center text-body-secondary py-5">
              <?php if ($filtering): ?>
                No records match these filters. <a href="inflows.php">Clear filters</a>
              <?php else: ?>
                No commitments or expected inflows have been recorded yet.
              <?php endif; ?>
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<p class="small text-body-secondary mt-3 mb-0">
  These are planned amounts, not posted transactions: they don't change cash balances. Completed,
  received, and cancelled records stay listed as history. Actual cash activity is on the
  <a href="transactions.php">Transactions</a> page.
</p>
<?php
require __DIR__ . '/includes/nav_end.php';
require __DIR__ . '/includes/footer.php';
