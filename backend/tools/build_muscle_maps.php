<?php
// ═══════════════════════════════════════════════════════
// FitTrack — builds backend/muscle_map/ from images/body-map-blank.png
//   base.png         the body drawing with nothing highlighted
//   <region>.png     one transparent overlay per muscle region
//
// CLI only:  php backend/tools/build_muscle_maps.php [--debug out.png]
// Only needs to run again if the drawing or the regions below change.
// ═══════════════════════════════════════════════════════
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../muscle_map.php';

const HIGHLIGHT = [255, 140, 0];   // FitTrack orange
const LIGHT     = 165;             // pixels brighter than this are "inside a shape"

$src = __DIR__ . '/../../images/body-map-blank.png';
$img = imagecreatefrompng($src) or die("Cannot read $src\n");
$W = imagesx($img); $H = imagesy($img);

// ── 1. Base: remove the orange highlight that the source drawing has ──
$base = imagecreatetruecolor($W, $H);
$lum  = array_fill(0, $W * $H, 255);
for ($y = 0; $y < $H; $y++) {
    for ($x = 0; $x < $W; $x++) {
        $c = imagecolorsforindex($img, imagecolorat($img, $x, $y));
        if ($c['alpha'] > 100) { $v = 255; }
        else {
            $mx = max($c['red'], $c['green'], $c['blue']);
            $mn = min($c['red'], $c['green'], $c['blue']);
            // coloured pixel → keep only its darkness (orange fill → white, orange/black edge → grey)
            $v = ($mx - $mn > 40) ? $mx : intdiv($c['red'] + $c['green'] + $c['blue'], 3);
        }
        $lum[$y * $W + $x] = $v;
        imagesetpixel($base, $x, $y, imagecolorallocate($base, $v, $v, $v));
    }
}

// ── 2. Background = light pixels connected to the image border ──
$bg = array_fill(0, $W * $H, false);
$stack = [];
for ($x = 0; $x < $W; $x++) { $stack[] = $x; $stack[] = ($H - 1) * $W + $x; }
for ($y = 0; $y < $H; $y++) { $stack[] = $y * $W; $stack[] = $y * $W + $W - 1; }
while ($stack) {
    $i = array_pop($stack);
    if ($bg[$i] || $lum[$i] < LIGHT) continue;
    $bg[$i] = true;
    $x = $i % $W; $y = intdiv($i, $W);
    if ($x > 0)      $stack[] = $i - 1;
    if ($x < $W - 1) $stack[] = $i + 1;
    if ($y > 0)      $stack[] = $i - $W;
    if ($y < $H - 1) $stack[] = $i + $W;
}
$inside = function (int $i) use ($bg, $lum) { return !$bg[$i] && $lum[$i] >= LIGHT; };

// ── 3. Regions ──
// seed: flood-fill from a point [x, y] (stays inside the outlined shape),
//       optionally limited to a clip box: [x, y, x1, y1, x2, y2]
// box:  every inside-the-body pixel in the box [x1, y1, x2, y2]
// poly: every inside-the-body pixel inside the polygon [[x, y], ...]
// Front figure is on the left (centre x≈285), back figure on the right (centre x≈802).
$R = [
    'chest'       => ['seed' => [[250, 250], [320, 250]]],
    'front_delts' => ['seed' => [[178, 240], [392, 240]]],
    'side_delts'  => ['seed' => [[170, 248], [400, 248], [714, 240], [890, 240]]],
    'rear_delts'  => ['seed' => [[714, 240], [890, 240]]],
    'biceps'      => ['box'  => [[112, 268, 200, 345], [370, 268, 458, 345]]],
    'forearms'    => ['box'  => [[60, 345, 205, 428], [365, 345, 512, 428],
                                 [575, 345, 712, 428], [892, 345, 1030, 428]]],
    'triceps'     => ['box'  => [[640, 262, 718, 340], [886, 262, 965, 340]]],
    'abs'         => ['poly' => [[[240, 298], [330, 298], [330, 400], [298, 446], [272, 446], [240, 400]]]],
    'obliques'    => ['box'  => [[203, 300, 240, 420], [330, 300, 368, 420]]],
    // thigh shapes: outer (vastus lateralis), middle (rectus femoris), knee teardrop (vastus medialis), inner strip (adductors)
    'hip_flexors' => ['seed' => [[235, 470, 180, 436, 258, 505], [336, 470, 313, 436, 391, 505]]],
    'quads'       => ['seed' => [[205, 520, 176, 436, 258, 600], [235, 500, 176, 436, 258, 600], [242, 575, 176, 436, 258, 600],
                                 [366, 520, 313, 436, 395, 600], [336, 500, 313, 436, 395, 600], [329, 575, 313, 436, 395, 600]]],
    'adductors'   => ['seed' => [[262, 500, 248, 436, 286, 600], [309, 500, 285, 436, 323, 600]]],
    'tibialis'    => ['box'  => [[190, 610, 268, 790], [298, 610, 378, 790]]],
    'traps'       => ['seed' => [[770, 215], [834, 215]]],
    'upper_back'  => ['box'  => [[742, 262, 862, 322]]],   // rhomboids / mid traps area
    'lats'        => ['seed' => [[745, 345], [859, 345]]],
    'lower_back'  => ['seed' => [[790, 420], [814, 420]], 'poly' => [[[802, 335], [834, 440], [770, 440]]]],
    'glutes'      => ['seed' => [[755, 470], [849, 470]]],
    'hamstrings'  => ['box'  => [[706, 505, 801, 622], [803, 505, 900, 622]]],
    'calves'      => ['box'  => [[700, 625, 801, 800], [803, 625, 905, 800]]],
];

function pointInPolygon(int $x, int $y, array $poly): bool {
    $in = false; $n = count($poly);
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        [$xi, $yi] = $poly[$i]; [$xj, $yj] = $poly[$j];
        if ((($yi > $y) !== ($yj > $y)) && ($x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi)) $in = !$in;
    }
    return $in;
}

$maxSeedArea = 25000; // a seed that fills more than this has leaked: report it
$masks = [];
foreach ($R as $key => $def) {
    $m = [];
    foreach ($def['seed'] ?? [] as $seed) {
        [$sx, $sy] = $seed;
        [$cx1, $cy1, $cx2, $cy2] = count($seed) === 6 ? array_slice($seed, 2) : [0, 0, $W - 1, $H - 1];
        $start = $sy * $W + $sx;
        if (!$inside($start)) { fwrite(STDERR, "WARN $key seed ($sx,$sy) is not inside a shape\n"); continue; }
        $seen = []; $stack = [$start]; $n = 0;
        while ($stack) {
            $i = array_pop($stack);
            if (isset($seen[$i]) || !$inside($i)) continue;
            $x = $i % $W; $y = intdiv($i, $W);
            if ($x < $cx1 || $x > $cx2 || $y < $cy1 || $y > $cy2) continue;
            $seen[$i] = true; $n++;
            if ($x > 0) $stack[] = $i - 1;
            if ($x < $W - 1) $stack[] = $i + 1;
            if ($i >= $W) $stack[] = $i - $W;
            if ($i < ($H - 1) * $W) $stack[] = $i + $W;
        }
        if ($n > $maxSeedArea) { fwrite(STDERR, "WARN $key seed ($sx,$sy) filled $n px (leak?)\n"); }
        $m += $seen;
        echo str_pad($key, 12), " seed ($sx,$sy): $n px\n";
    }
    foreach ($def['box'] ?? [] as [$x1, $y1, $x2, $y2]) {
        $n = 0;
        for ($y = $y1; $y <= $y2; $y++) for ($x = $x1; $x <= $x2; $x++) {
            $i = $y * $W + $x;
            if ($inside($i)) { $m[$i] = true; $n++; }
        }
        echo str_pad($key, 12), " box [$x1,$y1,$x2,$y2]: $n px\n";
    }
    foreach ($def['poly'] ?? [] as $poly) {
        $xs = array_column($poly, 0); $ys = array_column($poly, 1); $n = 0;
        for ($y = min($ys); $y <= max($ys); $y++) for ($x = min($xs); $x <= max($xs); $x++) {
            $i = $y * $W + $x;
            if ($inside($i) && pointInPolygon($x, $y, $poly)) { $m[$i] = true; $n++; }
        }
        echo str_pad($key, 12), " poly: $n px\n";
    }
    $masks[$key] = $m;
}

// ── 4. Write files ──
$dir = MUSCLE_MAP_DIR;
if (!is_dir($dir)) mkdir($dir, 0755, true);
imagepng($base, "$dir/base.png", 9);

foreach ($masks as $key => $m) {
    $ov = imagecreatetruecolor($W, $H);
    imagealphablending($ov, false);
    imagesavealpha($ov, true);
    imagefill($ov, 0, 0, imagecolorallocatealpha($ov, 0, 0, 0, 127));
    foreach ($m as $i => $_) {
        // keep the drawing's shading: darker source pixels → darker orange
        $f = $lum[$i] / 255;
        $col = imagecolorallocatealpha($ov, (int)(HIGHLIGHT[0] * $f), (int)(HIGHLIGHT[1] * $f), (int)(HIGHLIGHT[2] * $f), 0);
        imagesetpixel($ov, $i % $W, intdiv($i, $W), $col);
    }
    imagepng($ov, "$dir/$key.png", 9);
}
echo "Wrote base + " . count($masks) . " region overlays to $dir\n";

// ── Optional debug sheet: every region in its own colour + seed points ──
$dbgIdx = array_search('--debug', $argv);
if ($dbgIdx !== false && isset($argv[$dbgIdx + 1])) {
    $d = imagecreatefrompng("$dir/base.png");
    $palette = [[255,0,0],[0,170,0],[0,0,255],[255,140,0],[160,0,200],[0,180,180],[200,200,0],[255,0,160],[120,70,0],[0,90,160]];
    $k = 0;
    foreach ($masks as $key => $m) {
        [$r, $g, $b] = $palette[$k++ % count($palette)];
        $c = imagecolorallocate($d, $r, $g, $b);
        foreach ($m as $i => $_) imagesetpixel($d, $i % $W, intdiv($i, $W), $c);
    }
    $red = imagecolorallocate($d, 255, 0, 0);
    foreach ($R as $def) foreach ($def['seed'] ?? [] as [$sx, $sy]) imagefilledellipse($d, $sx, $sy, 7, 7, imagecolorallocate($d, 0, 0, 0));
    imagepng($d, $argv[$dbgIdx + 1]);
    echo "Debug sheet: {$argv[$dbgIdx + 1]}\n";
}
