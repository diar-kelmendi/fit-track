<?php
// ═══════════════════════════════════════════════════════
// FitTrack — quick test of the nightly demo reset (backend/demo_reset.php)
// CLI only:  php backend/tools/test_demo_reset.php
//
// Works on a THROWAWAY database (zz_fittrack_demo_test), never on the real one:
// builds it from database.sql, restores backend/demo/demo-snapshot.sql into it,
// changes data, checks the reset puts it back, runs only once a day, lets only
// one of several simultaneous visitors reset, cleans uploads and leaves config.php alone.
// Needs a MySQL user that may create databases (Laragon: root).
// ═══════════════════════════════════════════════════════
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../demo_reset.php';

const TEST_DB = 'zz_fittrack_demo_test';

function testPdo(): PDO {
    return new PDO('mysql:host=' . DB_HOST . ';dbname=' . TEST_DB . ';charset=utf8mb4', DB_USER, DB_PASS,
                   [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

// ── Child process for the "simultaneous visitors" test ──
if (($argv[1] ?? '') === '--child') {
    usleep(random_int(0, 20000));
    echo demoResetIfDue(false, testPdo(), DEMO_SNAPSHOT, $argv[3], $argv[2]) ? 'RESET' : 'skip';
    exit;
}

$fails = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($detail !== '' ? "  ($detail)" : '') . "\n";
    if (!$ok) $fails++;
}
function counts(PDO $db): array {
    $c = [];
    foreach ($db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as [$t]) {
        $c[$t] = (int) $db->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
    }
    ksort($c);
    return $c;
}

if (!is_file(DEMO_SNAPSHOT)) { echo "No snapshot yet: run php backend/tools/make_demo_snapshot.php first\n"; exit(1); }
$configHash = md5_file(__DIR__ . '/../config.php');

// ── Throwaway database with the real schema ──────────
$server = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
$server->exec('CREATE DATABASE `' . TEST_DB . '` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$schema = file_get_contents(__DIR__ . '/../database.sql');
$schema = preg_replace('/^CREATE DATABASE[\s\S]*?;\s*$/m', '', $schema, 1);
$schema = preg_replace('/^USE `[^`]+`;\s*$/m', '', $schema, 1);
$db = testPdo();
$db->exec($schema);
$db = testPdo();   // fresh connection after the multi-statement script

$tmp = sys_get_temp_dir() . '/ft_demo_test_' . bin2hex(random_bytes(4));
$state = "$tmp/state"; $uploads = "$tmp/uploads";
mkdir($state, 0700, true); mkdir($uploads, 0700, true);

try {
    // ── 1. Snapshot loads and every table holds exactly the snapshot's rows ──
    check('snapshot restores into a fresh database', demoRestore($db, DEMO_SNAPSHOT, $uploads));
    $snap = counts($db);
    $expected = array_fill_keys(array_keys($snap), 0);
    foreach (preg_split('/\r?\n/', file_get_contents(DEMO_SNAPSHOT)) as $line) {
        if (preg_match('/^INSERT INTO `([a-z_]+)`/', $line, $mm)) $expected[$mm[1]] += substr_count($line, '), (') + 1;
    }
    check('row counts match the snapshot (seed rows from database.sql are gone)', $snap === $expected, json_encode($snap));

    // ── 2. Visitors change things, upload a picture ──
    $db->exec('DELETE FROM payments');
    $db->exec("UPDATE users SET firstname = 'CHANGED'");
    $snapSql = file_get_contents(DEMO_SNAPSHOT);
    preg_match('/uploads\/exercises\/(ex_[A-Za-z0-9_]+\.(?:jpe?g|png|webp|gif))/', $snapSql, $m);
    $kept = $m[1] ?? null;
    if ($kept) file_put_contents("$uploads/$kept", 'x');
    file_put_contents("$uploads/ex_visitor_upload_123.png", 'x');
    file_put_contents("$uploads/.htaccess", 'rules');

    check('first request of the day resets', demoResetIfDue(false, $db, DEMO_SNAPSHOT, $uploads, $state) === true);
    check('data is back to the snapshot', counts($db) === $snap
          && (int) $db->query("SELECT COUNT(*) FROM users WHERE firstname = 'CHANGED'")->fetchColumn() === 0);
    check('visitor upload removed', !is_file("$uploads/ex_visitor_upload_123.png"));
    check('snapshot pictures and .htaccess kept', ($kept === null || is_file("$uploads/$kept")) && is_file("$uploads/.htaccess"),
          $kept ? "kept $kept" : 'snapshot uses no pictures');
    check('second request the same day does nothing', demoResetIfDue(false, $db, DEMO_SNAPSHOT, $uploads, $state) === false);
    check('"last reset" date is today', trim(file_get_contents("$state/last-reset.txt")) === date('Y-m-d'));

    // ── 3. Next day (pretend), six visitors at the same moment ──
    file_put_contents("$state/last-reset.txt", date('Y-m-d', strtotime('-1 day')));
    $db->exec("UPDATE users SET firstname = 'CHANGED'");
    $procs = [];
    for ($i = 0; $i < 6; $i++) {
        $procs[] = proc_open([PHP_BINARY, __FILE__, '--child', $state, $uploads], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $outPipes[$i] = $pipes;
    }
    $results = [];
    foreach ($procs as $i => $p) {
        $results[] = trim(stream_get_contents($outPipes[$i][1])) . trim(stream_get_contents($outPipes[$i][2]));
        proc_close($p);
    }
    $resets = count(array_filter($results, fn($r) => $r === 'RESET'));
    check('6 simultaneous visitors → exactly 1 reset (lock works)', $resets === 1, implode(',', $results));
    check('data reset after the race', (int) $db->query("SELECT COUNT(*) FROM users WHERE firstname = 'CHANGED'")->fetchColumn() === 0);

    // ── 4. Forced reset (what the cron job does) ──
    check('forced reset works even if already done today', demoResetIfDue(true, $db, DEMO_SNAPSHOT, $uploads, $state) === true);

    // ── 5. Broken snapshot: no half reset ──
    file_put_contents("$tmp/broken.sql", "DELETE FROM `users`\nTHIS IS NOT SQL\n");
    $before = counts($db);
    check('broken snapshot fails safely', demoRestore($db, "$tmp/broken.sql", $uploads) === false && counts($db) === $before,
          'users still there: rolled back');

    check('config.php not touched', md5_file(__DIR__ . '/../config.php') === $configHash);
    check('demo mode is OFF on this computer (local data is never reset)', !demoModeOn());
} finally {
    $server->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
    foreach ([$state, $uploads] as $d) { foreach (glob("$d/{,.}*", GLOB_BRACE) as $f) if (is_file($f)) unlink($f); rmdir($d); }
    @unlink("$tmp/broken.sql"); rmdir($tmp);
}

echo $fails ? "\n$fails check(s) FAILED\n" : "\nAll demo reset checks passed\n";
exit($fails ? 1 : 0);
