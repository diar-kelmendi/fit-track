<?php
// ═══════════════════════════════════════════════════════
// FitTrack — on/off switches from config.php (with safe defaults when a switch is missing)
//   DEMO_MODE   true = public demo copy: nightly data reset, demo banner, demo-admin protection
//   AI_ENABLED  false = AI Trainer hidden in the pages and ai.php refuses every request
// ═══════════════════════════════════════════════════════
require_once __DIR__ . '/config.php';

function demoModeOn(): bool {
    return defined('DEMO_MODE') && DEMO_MODE === true;
}

/** Missing switch = on, so an existing config.php keeps working as before. */
function aiEnabled(): bool {
    return !defined('AI_ENABLED') || AI_ENABLED !== false;
}
