<?php
// ═══════════════════════════════════════════════════════
// FitTrack — quick test of the upload safety (backend/upload_guard.php)
// CLI only:  php backend/tools/test_upload_guard.php
// Builds test files in the temp folder, runs them through cleanImageFile(),
// prints PASS/FAIL for each check and exits 1 if anything failed.
// Only HARMLESS test files: the "code" hidden in images is a plain echo of a marker
// text (no system calls, no real web shell), so antivirus programs have nothing to flag.
// ═══════════════════════════════════════════════════════
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../upload_guard.php';

$tmp  = sys_get_temp_dir() . '/ft_upload_test_' . bin2hex(random_bytes(4));
$in   = "$tmp/in";  $out = "$tmp/out";
mkdir($in, 0700, true); mkdir($out, 0700, true);
$fails = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($detail !== '' ? "  ($detail)" : '') . "\n";
    if (!$ok) $fails++;
}
/** Run cleanImageFile; returns [saved name or null, error message or null]. */
function tryClean(string $file): array {
    global $out;
    try { return [cleanImageFile($file, 'Test image', $out, 'ex_'), null]; }
    catch (ImageUploadException $e) { return [null, $e->getMessage()]; }
}
function makeImage(int $w, int $h) {
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 140, 0));
    return $im;
}
/** A PNG file whose header claims $w × $h pixels (the pixel data is not needed for the check). */
function pngHeaderOnly(int $w, int $h): string {
    $chunk = fn($type, $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0))
         . $chunk('IDAT', gzcompress('')) . $chunk('IEND', '');
}
$payload = '<?php echo "FITTRACK_TEST_CODE_RAN"; ?>';   // harmless stand-in for a web shell

// ── Real images are accepted and re-saved ────────────
$im = makeImage(40, 30); imagepng($im, "$in/ok.png"); imagejpeg($im, "$in/ok.jpg"); imagewebp($im, "$in/ok.webp");
foreach (['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'] as $ext => $mime) {
    [$name, $err] = tryClean("$in/ok.$ext");
    $real = $name ? (new finfo(FILEINFO_MIME_TYPE))->file("$out/$name") : '';
    check("real .$ext is accepted and saved as $mime", $name !== null && $real === $mime && str_ends_with($name, ".$ext"), $err ?? $name);
}

// ── Random file names, chosen by the server ──────────
[$a] = tryClean("$in/ok.png"); [$b] = tryClean("$in/ok.png");
check('every saved file gets a new random name', $a && $b && $a !== $b && preg_match('/^ex_[0-9a-f]{24}\.png$/', $a) === 1, "$a / $b");

// ── Hidden content is removed by re-saving ───────────
file_put_contents("$in/polyglot.png", file_get_contents("$in/ok.png") . $payload);
[$name, $err] = tryClean("$in/polyglot.png");
check('PNG with PHP code appended: saved copy has no code', $name && !str_contains(file_get_contents("$out/$name"), '<?php'), $err ?? $name);

$jpg = file_get_contents("$in/ok.jpg");   // put the code in a JPEG comment segment, right after the start marker
file_put_contents("$in/comment.jpg", substr($jpg, 0, 2) . "\xFF\xFE" . pack('n', strlen($payload) + 2) . $payload . substr($jpg, 2));
[$name, $err] = tryClean("$in/comment.jpg");
check('JPEG with PHP code in a comment: saved copy has no code', $name && !str_contains(file_get_contents("$out/$name"), '<?php'), $err ?? $name);

// ── Everything else is rejected with a clear message ─
imagegif($im, "$in/anim.gif");
$cases = [
    'GIF image'                         => ["$in/anim.gif",    null],
    'PHP script renamed to .jpg'        => ["$in/shell.jpg",   $payload],
    'PHP script with a fake GIF header' => ["$in/shell2.png",  "GIF89a" . $payload],
    'SVG drawing (not allowed)'         => ["$in/pic.svg",     '<svg xmlns="http://www.w3.org/2000/svg"><circle cx="5" cy="5" r="4"/></svg>'],
    'HTML page'                         => ["$in/page.png",    '<html><body>hi</body></html>'],
    'PDF document'                      => ["$in/doc.pdf",     "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"],
    'empty file'                        => ["$in/empty.jpg",   ''],
    'PNG header with damaged pixels'    => ["$in/broken.png",  substr(file_get_contents("$in/ok.png"), 0, 60)],
    'over 5 MB'                         => ["$in/big.jpg",     substr($jpg, 0, -2) . str_repeat("\0", IMG_MAX_BYTES) . "\xFF\xD9"],
    'image of 20000 × 20000 pixels'     => ["$in/bomb.png",    pngHeaderOnly(20000, 20000)],
];
foreach ($cases as $label => [$file, $content]) {
    if ($content !== null) file_put_contents($file, $content);
    [$name, $err] = tryClean($file);
    check("rejected: $label", $name === null && $err !== null, $err ?? "was saved as $name");
}

// ── Big photos are scaled down ───────────────────────
imagejpeg(makeImage(3000, 2000), "$in/large.jpg");
[$name, $err] = tryClean("$in/large.jpg");
$size = $name ? getimagesize("$out/$name") : [0, 0];
check('3000 × 2000 photo is saved at most ' . IMG_MAX_SIDE . ' px wide', $name && max($size[0], $size[1]) <= IMG_MAX_SIDE, $err ?? "{$size[0]} × {$size[1]}");

// ── Nothing but images was ever written ──────────────
$written = array_diff(scandir($out), ['.', '..']);
$bad = array_filter($written, fn($f) => !preg_match('/^ex_[0-9a-f]{24}\.(jpg|png|webp)$/', $f));
check('output folder holds only ex_<random>.jpg/png/webp files', !$bad, implode(', ', $bad));

// ── uploads/.htaccess rules ──────────────────────────
$rules = UPLOADS_HTACCESS;
check('uploads/.htaccess text: no listing, no scripts, PHP off, images only',
      str_contains($rules, 'Options -Indexes -ExecCGI') && str_contains($rules, 'php_flag engine off')
      && str_contains($rules, 'RemoveHandler .php') && str_contains($rules, 'Require all denied')
      && str_contains($rules, '\.(jpe?g|png|webp)$'));
$disk = __DIR__ . '/../../uploads/.htaccess';
check('uploads/.htaccess exists in the site', is_file($disk) && trim(file_get_contents($disk)) === trim($rules));

// ── Clean up ─────────────────────────────────────────
foreach ([$in, $out] as $d) { array_map('unlink', glob("$d/*")); rmdir($d); }
rmdir($tmp);

echo $fails ? "\n$fails check(s) FAILED\n" : "\nAll upload checks passed\n";
exit($fails ? 1 : 0);
