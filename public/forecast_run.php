<?php
// MER-66: The saved Python forecast run as JSON, for the Forecast page and dashboard.
// Signed-in users only. Reads data/forecast/cedar_hollow/combined_forecast.json through
// getForecastRun(); runs no Python, makes no network calls, and writes nothing.
// MER-68: Returns getCurrentForecast(): the saved run recalculated with the current
// commitments and expected inflows on every request, so it is never stale.
// 200 with the run when it is available; 503 with the reason when it is not.
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/db.php';
require __DIR__ . '/includes/forecast_current_data.php';

$result = getCurrentForecast($pdo);

http_response_code($result['available'] ? 200 : 503);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
