<?php
require __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/account.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/transaction_import_data.php';


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? null;
    $source = $_POST['import_source'] ?? null;
    $file = $_FILES['transactions_csv'] ?? null;

    if (!is_string($submittedToken) || !csrf_valid($submittedToken)) {
        $_SESSION['transaction_import_error'] = 'Your session expired. Please try again.';
    } elseif (!is_string($source) || trim($source) === '') {
        $_SESSION['transaction_import_error'] = 'Enter an import source.';
    } elseif (
        ($file['error'] ?? null) !== UPLOAD_ERR_OK
        || !is_string($file['tmp_name'] ?? null)
        || !is_uploaded_file($file['tmp_name'])
    ) {
        $_SESSION['transaction_import_error'] = 'The CSV could not be uploaded. Choose the file and try again.';
    } else {
        try {
            $_SESSION['transaction_import_result'] = importTransactions(
                $pdo,
                $file['tmp_name'],
                $source
            );
        } catch (InvalidArgumentException $error) {
            $_SESSION['transaction_import_error'] = $error->getMessage();
        } catch (Throwable $error) {
            error_log($error->getMessage());
            $_SESSION['transaction_import_error'] = 'The import could not be completed. No transactions were posted.';
        }
    }

    header('Location: transaction_import.php', true, 303);
    exit;
}

$importError = $_SESSION['transaction_import_error'] ?? null;
$importResult = $_SESSION['transaction_import_result'] ?? null;

unset($_SESSION['transaction_import_error'], $_SESSION['transaction_import_result']);

$displayName = $_SESSION['display_name'];
$pageTitle = 'Import transactions';
$activePage = 'transactions';
$token = csrf_token();

require __DIR__ . '/includes/header.php';
require __DIR__ . '/includes/nav.php';
?>

<h1 class="h3 mb-1">Import transactions</h1>
<p class="text-body-secondary mb-4">
  Upload a CSV of posted transactions. A single file can include multiple funds.
</p>

<?php if ($importError !== null): ?>
  <div class="alert alert-danger" role="alert">
    <?= htmlspecialchars($importError) ?>
  </div>
<?php endif; ?>

<?php if ($importResult !== null): ?>
  <div class="alert alert-<?= $importResult['rejected'] ? 'warning' : 'success' ?>" role="status">
    <?= (int) $importResult['posted'] ?> posted,
    <?= count($importResult['rejected']) ?> rejected.
    <a href="transactions.php" class="alert-link">View transaction history</a>
  </div>

  <?php if ($importResult['rejected']): ?>
    <h2 class="h5">Rejected rows</h2>
    <ul>
      <?php foreach ($importResult['rejected'] as $line => $errors): ?>
        <li>
          <strong>Line <?= (int) $line ?>:</strong>
          <?= htmlspecialchars(implode(' ', $errors)) ?>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
<?php endif; ?>

<form action="transaction_import.php" method="post" enctype="multipart/form-data">
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">

  <div class="mb-3">
    <label for="import-source" class="form-label">Import source</label>
    <input id="import-source" name="import_source" type="text" class="form-control"
           placeholder="cedar-hollow-seed" aria-describedby="import-source-help" required>
    <div id="import-source-help" class="form-text">
      Use the same source name each time you import records from the same source.
    </div>
  </div>

  <div class="mb-3">
    <label for="transactions-csv" class="form-label">Transaction CSV</label>
    <input id="transactions-csv" name="transactions_csv" type="file"
           class="form-control" accept=".csv,text/csv" required>
  </div>

  <button type="submit" class="btn btn-primary">Import transactions</button>
  <a href="transactions.php" class="btn btn-outline-secondary">Cancel</a>
</form>

<?php
require __DIR__ . '/includes/nav_end.php';
require __DIR__ . '/includes/footer.php';