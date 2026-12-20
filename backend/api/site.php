<?php
// ═══════════════════════════════════════════════════════
// FitTrack — public site info for the pages: { "demo": true|false, "ai": true|false }
// main.js shows "Demo site: data resets every night." when demo is true,
// and hides the AI Trainer when ai is false.
// (Including demo_reset.php also lets the first visit of the day start the reset.)
// ═══════════════════════════════════════════════════════
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../demo_reset.php';
setCorsHeaders();
header('Cache-Control: no-store');

jsonResponse(['demo' => demoModeOn(), 'ai' => aiEnabled()]);
