<?php
require __DIR__ . '/../public/includes/db.php';

$version = $pdo->query('PRAGMA user_version')->fetchColumn();

echo "Current SQLite schema version: $version\n";
echo "Code schema version: " . SCHEMA_VERSION . "\n";