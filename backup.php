<?php
require_once __DIR__ . '/config.php';
require_admin();
$pdo = db();
$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
$filename = 'myfinance-backup-' . date('Y-m-d-His') . '.sql';
header('Content-Type: application/sql; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('X-Content-Type-Options: nosniff');
echo "-- MyFinance database backup\n-- Generated " . date('c') . "\nSET FOREIGN_KEY_CHECKS=0;\n";
foreach ($tables as $table) {
    $safe = str_replace('`','``',$table);
    $create = $pdo->query("SHOW CREATE TABLE `{$safe}`")->fetch(PDO::FETCH_NUM);
    echo "\nDROP TABLE IF EXISTS `{$safe}`;\n" . $create[1] . ";\n";
    $rows = $pdo->query("SELECT * FROM `{$safe}`");
    foreach ($rows as $row) {
        $cols = array_map(fn($c) => '`' . str_replace('`','``',$c) . '`', array_keys($row));
        $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), array_values($row));
        echo "INSERT INTO `{$safe}` (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ");\n";
    }
}
echo "\nSET FOREIGN_KEY_CHECKS=1;\n";
log_activity('database_backup', 'Administrator downloaded a database backup');
