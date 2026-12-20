<?php
// ═══════════════════════════════════════════════════════
// FitTrack — reset the demo data now (for a cron job, if the host has one)
//
// CLI only:  php backend/tools/demo_reset.php
// Cron line (every night at 00:00 server time; change the path to the site's folder):
//   0 0 * * * php /home/USERNAME/public_html/backend/tools/demo_reset.php >/dev/null 2>&1
//
// Without cron nothing is lost: the first visitor after midnight triggers the same
// reset (backend/demo_reset.php). Both use the same lock and "last reset" date.
// Only runs when config.php has define('DEMO_MODE', true).
// ═══════════════════════════════════════════════════════
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../demo_reset.php';

if (!demoModeOn()) {
    fwrite(STDERR, "DEMO_MODE is off in backend/config.php, so nothing was reset.\n");
    exit(1);
}
if (!is_file(DEMO_SNAPSHOT)) {
    fwrite(STDERR, "No snapshot at backend/demo/demo-snapshot.sql (make one with make_demo_snapshot.php).\n");
    exit(1);
}
if (demoResetIfDue(true)) {
    echo 'Demo data reset at ' . date('Y-m-d H:i:s') . "\n";
    exit(0);
}
fwrite(STDERR, "The reset failed; see the PHP error log.\n");
exit(1);
