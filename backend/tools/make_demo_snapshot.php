<?php
// ═══════════════════════════════════════════════════════
// FitTrack — save the current database as the clean demo snapshot
//
// CLI only:  php backend/tools/make_demo_snapshot.php [output file]
// Default output: backend/demo/demo-snapshot.sql
//
// Set the demo data up the way it should look every morning (accounts, admin,
// payments, ...), then run this. With DEMO_MODE on, the site goes back to exactly
// this state every night (see backend/demo_reset.php).
//
// The snapshot holds emails and password hashes: it is in .gitignore — never commit it.
// It copies REAL accounts. For a public or teacher copy use make_fake_demo_snapshot.php instead.
// Format: one SQL statement per line (the reset reads it line by line).
// ═══════════════════════════════════════════════════════
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../config.php';

// Tables whose rows are never part of the demo (they are emptied on every reset)
const SNAPSHOT_SKIP_ROWS = ['password_resets'];

$out = $argv[1] ?? __DIR__ . '/../demo/demo-snapshot.sql';
$db  = getDB();

$tables = $db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
$tables = array_map(fn($r) => $r[0], $tables);
sort($tables);

$q = fn(string $name) => '`' . str_replace('`', '``', $name) . '`';
$lines = [
    '-- FitTrack demo snapshot, made ' . date('Y-m-d H:i') . ' (server time).',
    '-- Restored every night when DEMO_MODE is on. Contains emails and password hashes: never commit it.',
    'SET FOREIGN_KEY_CHECKS = 0',
];
foreach ($tables as $t) $lines[] = 'DELETE FROM ' . $q($t);

$total = 0;
foreach ($tables as $t) {
    if (in_array($t, SNAPSHOT_SKIP_ROWS, true)) continue;
    $rows = $db->query('SELECT * FROM ' . $q($t))->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) continue;
    $cols = '(' . implode(', ', array_map($q, array_keys($rows[0]))) . ')';
    foreach (array_chunk($rows, 50) as $chunk) {
        $values = [];
        foreach ($chunk as $row) {
            $values[] = '(' . implode(', ', array_map(
                fn($v) => $v === null ? 'NULL' : $db->quote((string) $v), $row)) . ')';
        }
        $stmt = 'INSERT INTO ' . $q($t) . ' ' . $cols . ' VALUES ' . implode(', ', $values);
        if (preg_match('/[\r\n]/', $stmt)) {   // quote() escapes newlines, so this should never happen
            fwrite(STDERR, "A value in table $t contains a raw line break; snapshot not written.\n");
            exit(1);
        }
        $lines[] = $stmt;
    }
    $total += count($rows);
    echo str_pad($t, 20) . count($rows) . " rows\n";
}
$lines[] = 'SET FOREIGN_KEY_CHECKS = 1';

if (!is_dir(dirname($out))) mkdir(dirname($out), 0755, true);
file_put_contents($out, implode("\n", $lines) . "\n");
echo "Snapshot written: $total rows in " . count($tables) . " tables → " . realpath($out) . "\n";
