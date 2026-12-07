<?php
require __DIR__ . '/includes/auth.php';
// MER-17: Page shell from the Figma design.
// ML-04 (MER-67): The current 30-day forecast (getCurrentForecast(), MER-66/MER-68: the saved run
// recalculated with this app's commitments and expected inflows), with known amounts
// apart from the ML estimate, the reference date and generation time, weekly ending balances,
// and the simulated-scenario label. The run is organization-wide; its cash is the scenario's,
// not the app's live balances. When the run is missing or invalid the page says so and shows
// no forecast numbers.
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/forecast_current_data.php';
require_once __DIR__ . '/includes/forecast_view.php';

$forecast = getCurrentForecast($pdo);
$fundNames = forecast_fund_names($pdo);

$displayName = $_SESSION['display_name'];
$pageTitle = 'Forecast';
$activePage = 'forecast';
$liveRefresh = true; // DASH-06: redraws itself when the data changes (live_refresh.js)

require __DIR__ . '/includes/header.php';
require __DIR__ . '/includes/nav.php';
?>
<h1 class="h3 mb-1">Forecast</h1>
<p class="text-body-secondary mb-3">Projected organization-wide cash for the next 30 days, with known amounts shown apart from the ML estimate.</p>

<?php require __DIR__ . '/includes/forecast_detail.php'; ?>
<?php
require __DIR__ . '/includes/nav_end.php';
require __DIR__ . '/includes/footer.php';
