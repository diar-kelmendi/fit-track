<?php
// ═══════════════════════════════════════════════════════
// FitTrack — regenerate images/exerciseid{N}.png for every built-in exercise
// from the "muscles" text in scripts/exercises-db.js.
//
// CLI only:  php backend/tools/generate_exercise_images.php
// Run it again whenever an exercise's muscles change.
// ═══════════════════════════════════════════════════════
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../muscle_map.php';

$js = file_get_contents(__DIR__ . '/../../scripts/exercises-db.js');
preg_match_all("/\\{\\s*id:\\s*(\\d+),.*?muscles:'([^']*)'/s", $js, $m, PREG_SET_ORDER);

$outDir = __DIR__ . '/../../images';
$fail = 0;
foreach ($m as [$_, $id, $muscles]) {
    $keys = muscleKeysFromText($muscles);
    if (!$keys) { echo "WARN #$id: no known muscle in \"$muscles\"\n"; $fail++; }
    if (!renderMuscleMap($keys, "$outDir/exerciseid$id.png")) { echo "FAIL #$id\n"; $fail++; continue; }
    echo "#$id  $muscles  →  " . implode(', ', $keys) . "\n";
}
echo count($m) . " exercises processed, $fail problems\n";
exit($fail ? 1 : 0);
