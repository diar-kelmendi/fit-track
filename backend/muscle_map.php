<?php
// ═══════════════════════════════════════════════════════
// FitTrack — Muscle map renderer
// Turns a "muscles worked" text (e.g. "Pectorals, Triceps, Front Delts")
// into a body-map PNG with those muscles highlighted.
//
// The base drawing and one transparent overlay per muscle live in
// backend/muscle_map/ and are built once by backend/tools/build_muscle_maps.php.
// ═══════════════════════════════════════════════════════

define('MUSCLE_MAP_DIR', __DIR__ . '/muscle_map');

// Every muscle region that exists on the drawing
const MUSCLE_REGIONS = [
    'chest', 'front_delts', 'side_delts', 'rear_delts', 'biceps', 'forearms', 'triceps',
    'abs', 'obliques', 'hip_flexors', 'quads', 'adductors', 'tibialis',
    'traps', 'upper_back', 'lats', 'lower_back', 'glutes', 'hamstrings', 'calves',
];

/**
 * Words people write in the "muscles" field → regions on the drawing.
 * Checked in order; a phrase can light up several regions.
 */
function muscleKeywordMap(): array {
    return [
        // Whole-body / group words
        'full body'          => ['chest','front_delts','side_delts','rear_delts','biceps','triceps','forearms','abs','obliques','quads','traps','upper_back','lats','lower_back','glutes','hamstrings','calves'],
        'full core'          => ['abs','obliques','lower_back'],
        'cardiovascular'     => [],  // the heart, not a muscle on the map
        'all three deltoid'  => ['front_delts','side_delts','rear_delts'],
        'all deltoid'        => ['front_delts','side_delts','rear_delts'],
        'legs'               => ['quads','hamstrings','glutes','calves'],
        'arms'               => ['biceps','triceps','forearms'],
        'hips'               => ['glutes','hip_flexors'],
        'core'               => ['abs','obliques'],
        // Chest
        'pectoral'           => ['chest'],
        'pecs'               => ['chest'],
        'chest'              => ['chest'],
        'serratus'           => ['obliques'],
        // Shoulders
        'front delt'         => ['front_delts'],
        'anterior delt'      => ['front_delts'],
        'lateral delt'       => ['side_delts'],
        'side delt'          => ['side_delts'],
        'rear delt'          => ['rear_delts'],
        'posterior delt'     => ['rear_delts'],
        'rotator cuff'       => ['upper_back','rear_delts'],
        'external rotator'   => ['upper_back','rear_delts'],
        'deltoid'            => ['front_delts','side_delts','rear_delts'],
        'delts'              => ['front_delts','side_delts','rear_delts'],
        'shoulder'           => ['front_delts','side_delts','rear_delts'],
        // Arms
        'brachioradialis'    => ['forearms'],
        'brachialis'         => ['biceps'],
        'bicep'              => ['biceps'],
        'tricep'             => ['triceps'],
        'forearm'            => ['forearms'],
        'wrist'              => ['forearms'],
        'finger'             => ['forearms'],
        'grip'               => ['forearms'],
        // Core
        'rectus abdominis'   => ['abs'],
        'transverse abdominis' => ['abs'],
        'lower abs'          => ['abs'],
        'abs'                => ['abs'],
        'abdominal'          => ['abs'],
        'oblique'            => ['obliques'],
        'hip flexor'         => ['hip_flexors'],
        // Back
        'upper trap'         => ['traps'],
        'mid trap'           => ['traps','upper_back'],
        'trapezius'          => ['traps'],
        'traps'              => ['traps'],
        'levator scapulae'   => ['traps'],
        'neck'               => ['traps'],
        'rhomboid'           => ['upper_back','traps'],
        'teres'              => ['upper_back'],
        'upper back'         => ['upper_back','traps'],
        'lats'               => ['lats'],
        'latissimus'         => ['lats'],
        'erector'            => ['lower_back'],
        'lower back'         => ['lower_back'],
        'spinal'             => ['lower_back'],
        'back'               => ['lats','upper_back','traps','lower_back'],
        // Legs
        'glute'              => ['glutes'],
        'quadricep'          => ['quads'],
        'quads'              => ['quads'],
        'adductor'           => ['adductors'],
        'inner thigh'        => ['adductors'],
        'hamstring'          => ['hamstrings'],
        'gastrocnemius'      => ['calves'],
        'soleus'             => ['calves'],
        'calves'             => ['calves'],
        'calf'               => ['calves'],
        'tibialis'           => ['tibialis'],
        'shin'               => ['tibialis'],
    ];
}

/** "Pectorals, Triceps, Front Delts" → ['chest','triceps','front_delts'] */
function muscleKeysFromText(string $text): array {
    $keys = [];
    $map  = muscleKeywordMap();
    foreach (preg_split('/[,;\/&+]|\band\b/i', strtolower($text)) as $part) {
        $part = ' ' . trim(preg_replace('/\s+/', ' ', $part)) . ' ';
        if (trim($part) === '') continue;
        foreach ($map as $word => $regions) {
            if (strpos($part, $word) !== false) {
                foreach ($regions as $r) $keys[$r] = true;
                // the most specific phrase wins for this part (map is ordered specific → general
                // inside each group), so stop at the first match
                break;
            }
        }
    }
    return array_keys($keys);
}

/**
 * Render a body map with the given regions highlighted and save it as PNG.
 * Returns true on success.
 */
function renderMuscleMap(array $keys, string $outPath): bool {
    if (!function_exists('imagecreatefrompng')) return false;
    $basePath = MUSCLE_MAP_DIR . '/base.png';
    if (!is_file($basePath)) return false;

    $img = imagecreatefrompng($basePath);
    if (!$img) return false;
    imagealphablending($img, true);

    foreach ($keys as $key) {
        if (!in_array($key, MUSCLE_REGIONS, true)) continue;
        $maskPath = MUSCLE_MAP_DIR . '/' . $key . '.png';
        if (!is_file($maskPath)) continue;
        $mask = imagecreatefrompng($maskPath);
        if (!$mask) continue;
        imagecopy($img, $mask, 0, 0, 0, 0, imagesx($mask), imagesy($mask));
        imagedestroy($mask);
    }

    imagesavealpha($img, false);
    $ok = imagepng($img, $outPath, 9);
    imagedestroy($img);
    return $ok;
}
