<?php
// DASH-06 (MER-73): The current data version as JSON, for live_refresh.js.
// Signed-in users only. Unlike a page, this check does not count as activity, so pages that
// poll it don't keep an idle session alive (the 10-minute logout still applies).
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$signedIn = !empty($_SESSION['user_id']) && time() - ($_SESSION['last_activity'] ?? 0) <= 600;
session_write_close();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!$signedIn) {
    http_response_code(401);
    echo json_encode(['signed_in' => false]);
    exit;
}

try {
    require __DIR__ . '/includes/db.php';
    require __DIR__ . '/includes/data_version.php';
    echo json_encode(['signed_in' => true, 'version' => data_version($pdo)]);
} catch (Throwable $e) {
    error_log('data_version: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['signed_in' => true, 'error' => 'The data could not be read.']);
}
