<?php
// ═══════════════════════════════════════════════════════
// FitTrack — Nightly demo reset (works WITHOUT a cron job)
//
// Only active when config.php has   define('DEMO_MODE', true);
// and the snapshot backend/demo/demo-snapshot.sql exists.
// (Make the snapshot with:  php backend/tools/make_demo_snapshot.php)
//
// Every API file includes this file. The first request of a new day (server time)
// restores the database from the snapshot, then the request carries on normally.
// A file lock makes a second visitor wait until that reset is finished, and then
// see it is already done — so the reset never runs twice.
//
// The reset only touches the database and uploaded files that are not part of the
// snapshot. It never touches config.php or any other code file.
// Optional cron instead (if the host has it): php backend/tools/demo_reset.php
// ═══════════════════════════════════════════════════════
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/site_flags.php';   // demoModeOn()

const DEMO_DIR      = __DIR__ . '/demo';
const DEMO_SNAPSHOT = DEMO_DIR . '/demo-snapshot.sql';
const DEMO_UPLOADS  = __DIR__ . '/../uploads/exercises';

/** Folder for the "last reset" date and the lock: backend/demo/, or the temp folder if that is read-only. */
function demoStateDir(): string {
    if (is_dir(DEMO_DIR) && is_writable(DEMO_DIR)) return DEMO_DIR;
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fittrack_demo_' . substr(md5(__DIR__), 0, 12);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    return $dir;
}

/**
 * Reset the demo data if it has not been reset yet today (or always, with $force).
 * Returns true if this call did the reset. Arguments other than $force are for the tests.
 */
function demoResetIfDue(bool $force = false, ?PDO $db = null, ?string $snapshot = null,
                        ?string $uploadsDir = null, ?string $stateDir = null): bool {
    $snapshot   ??= DEMO_SNAPSHOT;
    $uploadsDir ??= DEMO_UPLOADS;
    $stateDir   ??= demoStateDir();
    if (!is_file($snapshot)) return false;

    $today     = date('Y-m-d');
    $stateFile = $stateDir . DIRECTORY_SEPARATOR . 'last-reset.txt';
    $doneToday = fn() => is_file($stateFile) && trim((string) @file_get_contents($stateFile)) === $today;

    if (!$force && $doneToday()) return false;          // normal case: one tiny file read

    $lock = @fopen($stateDir . DIRECTORY_SEPARATOR . 'reset.lock', 'c');
    if (!$lock) { error_log('demo_reset: cannot create the lock file in ' . $stateDir); return false; }
    try {
        flock($lock, LOCK_EX);                           // a second visitor waits here
        if (!$force && $doneToday()) return false;       // ...and finds it already done
        $ok = demoRestore($db ?? getDB(), $snapshot, $uploadsDir);
        // Written even if the restore failed, so a broken snapshot is retried tomorrow,
        // not on every request (the error is in the PHP error log)
        @file_put_contents($stateFile, $today, LOCK_EX);
        return $ok;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Run the snapshot (one SQL statement per line) in one transaction, then tidy uploads/. */
function demoRestore(PDO $db, string $snapshot, string $uploadsDir): bool {
    $sql = (string) file_get_contents($snapshot);
    $statements = [];
    foreach (preg_split('/\r?\n/', $sql) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '--')) continue;
        $statements[] = $line;
    }
    if (!$statements) { error_log('demo_reset: the snapshot is empty'); return false; }

    try {
        // DELETE (not TRUNCATE) keeps it all in one transaction: visitors see the
        // old data or the new data, never a half-restored database
        $db->beginTransaction();
        foreach ($statements as $st) $db->exec($st);
        $db->commit();
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');
        error_log('demo_reset failed: ' . $e->getMessage());
        return false;
    }

    // Remove pictures visitors uploaded since the last reset (keep the ones the snapshot uses)
    foreach (glob(rtrim($uploadsDir, '/\\') . '/*') ?: [] as $file) {
        $name = basename($file);
        if (is_file($file) && preg_match('/^ex_[A-Za-z0-9_]+\.(jpe?g|png|webp|gif)$/i', $name)
            && !str_contains($sql, $name)) {
            @unlink($file);
        }
    }
    return true;
}

// Included by an API request → reset first if a new day has started
if (PHP_SAPI !== 'cli' && demoModeOn()) {
    demoResetIfDue();
}
