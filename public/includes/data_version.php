<?php
// DASH-06 (MER-73): A short fingerprint of the data the app's pages show. It changes whenever a
// transaction is posted or imported, a fund or a planning record is created or edited, or the
// saved forecast run is replaced. Open pages compare it with the one they were drawn with
// (live_refresh.js) and redraw themselves when it differs.
//
// Transactions can only be added (the database refuses edits and deletes), so their count, last
// id and total are enough. The other tables are small and editable, so every row counts.
// Alerts (ALERT-01 to 03) aren't stored; they come from these tables and the forecast. The date
// is part of the version too, because the "next 30 days" windows (upcoming activity and the
// large-commitment alert, DASH-05) move at midnight.

const DATA_VERSION_TABLES = ['funds', 'commitments', 'expected_inflows', 'fund_projections'];
const DATA_VERSION_FILES = ['data/forecast/cedar_hollow/combined_forecast.json'];

function data_version(PDO $pdo): string
{
    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    $parts = ['today' => date('Y-m-d')];

    if (in_array('transactions', $tables, true)) {
        $parts['transactions'] = $pdo->query('SELECT COUNT(*), MAX(id), TOTAL(amount) FROM transactions')->fetch(PDO::FETCH_NUM);
    }
    foreach (DATA_VERSION_TABLES as $table) {
        if (in_array($table, $tables, true)) {
            $parts[$table] = $pdo->query("SELECT * FROM $table ORDER BY rowid")->fetchAll(PDO::FETCH_NUM);
        }
    }
    clearstatcache();
    foreach (DATA_VERSION_FILES as $file) {
        $path = __DIR__ . '/../../' . $file;
        $parts[$file] = is_file($path) ? [filemtime($path), filesize($path), md5_file($path)] : null;
    }

    return substr(sha1(json_encode($parts)), 0, 16);
}
