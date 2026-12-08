<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['user_id'])) {
    header('Location: login.php?expired=1');
    exit;
}

if (time() - ($_SESSION['last_activity'] ?? 0) > 600) {
    header('Location: logout.php?reason=idle');
    exit;
}
// DASH-06: A page redrawn in the background by live_refresh.js (it sends X-Live-Refresh) is not
// user activity, so it doesn't extend the idle clock.
if (($_SERVER['HTTP_X_LIVE_REFRESH'] ?? '') !== '1') {
    $_SESSION['last_activity'] = time();
}