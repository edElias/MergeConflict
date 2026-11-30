<?php
require __DIR__ . '/includes/auth.php';
// PLAN-03: Edit a commitment or expected inflow. ?type=commitment|inflow&id=…
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/account.php';
require_once __DIR__ . '/includes/form.php';
require_once __DIR__ . '/includes/planning_edit_data.php';

$type = (string) filter_input(INPUT_GET, 'type');
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$record = $id ? get_planning_record($pdo, $type, $id) : null;
$errors = [];

if ($record === null) {
    http_response_code(404);
} elseif ((int) $record['fund_active']) {
    $t = PLANNING_TYPES[$type];
    $form = [
        'name'        => $record['name'],
        'amount'      => number_format((float) $record['amount'], 2, '.', ''),
        'date'        => $record['date'],
        'fund_id'     => (string) $record['fund_id'],
        'description' => $record['description'],
        'status'      => $record['status'],
    ];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $form = planning_input($_POST);

        if (!csrf_valid($_POST['csrf_token'] ?? null)) {
            $errors['form'] = 'Your session expired. Please try again.';
        } else {
            $errors = planning_errors($pdo, $type, $record, $form);
        }

        if (!$errors) {
            update_planning_record($pdo, $type, $record, $form);
            header('Location: inflows.php?type=' . $type . '&updated=' . $id);
            exit;
        }
        if (!isset($errors['form'])) {
            $errors['form'] = 'Some changes need fixing. Nothing was saved.';
        }
    }
}

$displayName = $_SESSION['display_name'];
$pageTitle = $record ? 'Edit ' . $record['name'] : 'Record not found';
$activePage = 'planning';
$token = csrf_token();
$funds = getFundSummaries($pdo);

require __DIR__ . '/includes/header.php';
require __DIR__ . '/includes/nav.php';
?>
<nav aria-label="breadcrumb">
  <ol class="breadcrumb small">
    <li class="breadcrumb-item"><a href="inflows.php">Inflows &amp; Commitments</a></li>
    <li class="breadcrumb-item active" aria-current="page"><?= $record ? 'Edit ' . PLANNING_TYPES[$type]['noun'] : 'Record not found' ?></li>
  </ol>
</nav>

<?php if ($record === null): ?>
  <h1 class="h3">Record not found</h1>
  <p class="text-body-secondary">This commitment or expected inflow doesn't exist or the link is incorrect.</p>
  <a href="inflows.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to Inflows &amp; Commitments</a>
<?php elseif (!(int) $record['fund_active']): ?>
  <h1 class="h3"><?= htmlspecialchars($record['name']) ?></h1>
  <div class="alert alert-secondary" role="status">
    This record belongs to <?= htmlspecialchars($record['fund_name']) ?>, which is archived.
    Reactivate the fund to edit its records.
  </div>
  <a href="fund.php?id=<?= (int) $record['fund_id'] ?>" class="btn btn-outline-secondary">View <?= htmlspecialchars($record['fund_name']) ?></a>
<?php else: ?>
  <h1 class="h3 mb-1">Edit <?= $t['noun'] ?></h1>
  <p class="text-body-secondary mb-4">
    Changes update this record and the planning totals that use it. Posted transactions and balances are not changed.
  </p>

  <?php if (isset($errors['form'])): ?>
    <div class="alert alert-danger d-flex align-items-center" role="alert">
      <i class="bi bi-exclamation-triangle me-2"></i><div><?= htmlspecialchars($errors['form']) ?></div>
    </div>
  <?php endif; ?>

  <div class="row"><div class="col-12 col-lg-8 col-xl-6">
  <div class="card">
    <div class="card-body">
      <form action="planning_edit.php?type=<?= $type ?>&amp;id=<?= (int) $record['id'] ?>" method="post" novalidate>
        <input type="hidden" name="csrf_token" value="<?= $token ?>">

        <?php form_field('name', $t['name_label'], $form['name'], $errors, ['autofocus' => true]); ?>

        <?php
        $selects = [
            'fund_id' => ['Fund', array_column($funds, 'name', 'id'), null],
            'status'  => ['Status', array_combine($t['statuses'], $t['statuses']),
                'Only ' . $t['statuses'][0] . ' records count in planning totals. Changing the status does not record a transaction.'],
        ];
        ?>
        <?php foreach ($selects as $field => [$label, $options, $hint]): ?>
          <?php $error = $errors[$field] ?? null; ?>
          <div class="mb-3">
            <label for="f-<?= $field ?>" class="form-label fw-semibold small"><?= $label ?></label>
            <select id="f-<?= $field ?>" name="<?= $field ?>" class="form-select <?= $error ? 'is-invalid' : '' ?>"
                    <?= $error ? 'aria-describedby="f-' . $field . '-error"' : ($hint ? 'aria-describedby="f-' . $field . '-hint"' : '') ?>>
              <?php if ($field === 'fund_id'): ?><option value="">Choose a fund</option><?php endif; ?>
              <?php foreach ($options as $value => $text): ?>
                <option value="<?= htmlspecialchars((string) $value) ?>" <?= $form[$field] === (string) $value ? 'selected' : '' ?>><?= htmlspecialchars($text) ?></option>
              <?php endforeach; ?>
            </select>
            <?php if ($error): ?>
              <div id="f-<?= $field ?>-error" class="invalid-feedback"><i class="bi bi-exclamation-triangle me-1"></i><?= htmlspecialchars($error) ?></div>
            <?php elseif ($hint): ?>
              <div id="f-<?= $field ?>-hint" class="form-text"><?= htmlspecialchars($hint) ?></div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>

        <div class="row g-3 mb-3">
          <?php form_field('amount', 'Amount ($)', $form['amount'], $errors, ['type' => 'number', 'class' => 'col-sm-6']); ?>
          <?php form_field('date', $t['date_label'], $form['date'], $errors, ['type' => 'date', 'class' => 'col-sm-6']); ?>
        </div>

        <?php $error = $errors['description'] ?? null; ?>
        <div class="mb-4">
          <label for="f-description" class="form-label fw-semibold small">Description <span class="fw-normal text-body-secondary">(optional)</span></label>
          <textarea id="f-description" name="description" rows="3" class="form-control <?= $error ? 'is-invalid' : '' ?>"
                    aria-describedby="f-description-<?= $error ? 'error' : 'hint' ?>"><?= htmlspecialchars($form['description']) ?></textarea>
          <?php if ($error): ?>
            <div id="f-description-error" class="invalid-feedback"><i class="bi bi-exclamation-triangle me-1"></i><?= htmlspecialchars($error) ?></div>
          <?php else: ?>
            <div id="f-description-hint" class="form-text">Up to <?= COMMITMENT_DESCRIPTION_MAX ?> characters.</div>
          <?php endif; ?>
        </div>

        <div class="d-flex gap-2">
          <button type="submit" class="btn btn-primary">Save changes</button>
          <a href="inflows.php" class="btn btn-outline-secondary">Cancel</a>
        </div>
      </form>
    </div>
  </div>
  </div></div>
<?php endif; ?>
<?php
require __DIR__ . '/includes/nav_end.php';
require __DIR__ . '/includes/footer.php';
