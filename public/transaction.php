<?php
require __DIR__ . '/includes/auth.php';
// TRANS-03 (MER-76): One posted transaction, opened from the transaction history. Shows every
// stored field and where the record came from (entered here, imported, or a simulated
// import). Read-only: there is no form, and the database refuses changes (schema.php).
// "Back to transactions" keeps the history's filters, which are passed along in the URL.
$displayName = $_SESSION['display_name'];
$activePage = 'transactions';
$liveRefresh = true; // DASH-06: redraws itself when the data changes (live_refresh.js)

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/format.php';
require_once __DIR__ . '/includes/transaction_data.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$transaction = $id ? getTransaction($pdo, $id) : null;

[, $values] = transaction_filters($_GET, getTransactionFilterFunds($pdo));
$query = transaction_list_query($values);
$backUrl = 'transactions.php' . ($query === '' ? '' : '?' . $query);

if ($transaction === null) {
    http_response_code(404);
}

$title = $transaction ? ($transaction['description'] ?: 'Transaction #' . $transaction['id']) : 'Transaction not found';
$pageTitle = $title;
$origin = $transaction ? transaction_origin($transaction) : null;
$outflow = $transaction && (float) $transaction['amount'] < 0;

require __DIR__ . '/includes/header.php';
require __DIR__ . '/includes/nav.php';
?>
<nav aria-label="breadcrumb">
  <ol class="breadcrumb small">
    <li class="breadcrumb-item"><a href="<?= htmlspecialchars($backUrl) ?>">Transactions</a></li>
    <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($title) ?></li>
  </ol>
</nav>

<?php if ($transaction === null): ?>
  <h1 class="h3">Transaction not found</h1>
  <p class="text-body-secondary">This transaction doesn't exist or the link is incorrect.</p>
  <a href="<?= htmlspecialchars($backUrl) ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to transactions</a>
<?php else: ?>
  <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
    <h1 class="h3 mb-0"><?= htmlspecialchars($title) ?></h1>
    <span class="badge text-bg-light border">
      <i class="bi <?= $outflow ? 'bi-arrow-up-right' : 'bi-arrow-down-left' ?> me-1" aria-hidden="true"></i><?= htmlspecialchars($transaction['type']) ?>
    </span>
    <?php if ($origin['simulated']): ?>
      <span class="badge text-bg-warning"><i class="bi bi-cpu me-1" aria-hidden="true"></i>Simulated import</span>
    <?php elseif ($origin['imported']): ?>
      <span class="badge text-bg-light border"><i class="bi bi-file-earmark-arrow-down me-1" aria-hidden="true"></i>Imported</span>
    <?php endif; ?>
    <a href="<?= htmlspecialchars($backUrl) ?>" class="btn btn-sm btn-outline-secondary ms-auto">
      <i class="bi bi-arrow-left me-1"></i>Back to transactions
    </a>
  </div>
  <p class="text-body-secondary small mb-4">
    <i class="bi bi-lock me-1" aria-hidden="true"></i>Posted transactions are read-only. Their values can't be changed.
  </p>

  <div class="row g-3">
    <div class="col-12 col-lg-7">
      <div class="card h-100">
        <div class="card-header bg-body fw-semibold">Transaction details</div>
        <div class="card-body">
          <dl class="row mb-0">
            <dt class="col-sm-4 text-body-secondary fw-normal">Amount</dt>
            <dd class="col-sm-8 fs-5 fw-semibold"><?= htmlspecialchars(format_currency((float) $transaction['amount'])) ?></dd>

            <dt class="col-sm-4 text-body-secondary fw-normal">Direction</dt>
            <dd class="col-sm-8"><?= $outflow ? 'Outflow (money out of the fund)' : 'Inflow (money into the fund)' ?></dd>

            <dt class="col-sm-4 text-body-secondary fw-normal">Date</dt>
            <dd class="col-sm-8"><?= htmlspecialchars(format_date($transaction['date'])) ?></dd>

            <dt class="col-sm-4 text-body-secondary fw-normal">Fund</dt>
            <dd class="col-sm-8">
              <a href="fund.php?id=<?= (int) $transaction['fund_id'] ?>"><?= htmlspecialchars($transaction['fund_name']) ?></a>
              <?php if (!(int) $transaction['fund_is_active']): ?>
                <span class="badge text-bg-light border ms-1">Archived</span>
              <?php endif; ?>
            </dd>

            <dt class="col-sm-4 text-body-secondary fw-normal">Category</dt>
            <dd class="col-sm-8"><?= htmlspecialchars($transaction['category'] !== '' ? $transaction['category'] : '—') ?></dd>

            <dt class="col-sm-4 text-body-secondary fw-normal">Description</dt>
            <dd class="col-sm-8"><?= htmlspecialchars(($transaction['description'] ?? '') !== '' ? $transaction['description'] : '—') ?></dd>

            <dt class="col-sm-4 text-body-secondary fw-normal">Transaction ID</dt>
            <dd class="col-sm-8 mb-0">#<?= (int) $transaction['id'] ?></dd>
          </dl>
        </div>
      </div>
    </div>

    <div class="col-12 col-lg-5">
      <div class="card h-100">
        <div class="card-header bg-body fw-semibold">Source</div>
        <div class="card-body">
          <?php if ($origin['imported']): ?>
            <?php if ($origin['simulated']): ?>
              <div class="alert alert-warning small py-2" role="note">
                <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
                This record comes from a simulated dataset, not real financial activity.
              </div>
            <?php endif; ?>
            <dl class="row mb-0">
              <?php foreach ($origin['fields'] as $label => $value): ?>
                <dt class="col-sm-5 text-body-secondary fw-normal"><?= htmlspecialchars($label) ?></dt>
                <dd class="col-sm-7"><?= htmlspecialchars($value) ?></dd>
              <?php endforeach; ?>
            </dl>
          <?php else: ?>
            <p class="mb-0">Entered in CivicFunds <span class="text-body-secondary">(not imported)</span>.</p>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
<?php endif; ?>
<?php
require __DIR__ . '/includes/nav_end.php';
require __DIR__ . '/includes/footer.php';
