<?php
// ═══════════════════════════════════════════════════════
// FitTrack — Upload safety (used by every upload: admin exercise images, contact attachments)
//
// Every uploaded file must be a real JPG, PNG or WebP image:
//   1. size limit (5 MB) and a pixel limit (no "decompression bombs")
//   2. the real type is read from the file's content with finfo,
//      never from its name or what the browser claims
//   3. the picture is decoded and RE-SAVED with GD: only the pixels are kept, so
//      anything hidden inside the file (scripts, EXIF/metadata, extra data) is gone
//   4. it is stored under a random name with an extension WE choose
//   5. uploads/.htaccess forbids running scripts there and listing the folder
// Anything else is refused with a clear message (ImageUploadException).
// ═══════════════════════════════════════════════════════

const IMG_TYPES      = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
const IMG_MAX_BYTES  = 5 * 1024 * 1024;   // 5 MB
const IMG_MAX_PIXELS = 25000000;          // 25 megapixels (a phone photo is about 12)
const IMG_MAX_SIDE   = 1600;              // bigger images are scaled down when re-saved
const UPLOADS_ROOT   = __DIR__ . '/../uploads';

class ImageUploadException extends RuntimeException {
    public int $httpCode;
    public function __construct(string $message, int $httpCode = 400) {
        parent::__construct($message);
        $this->httpCode = $httpCode;
    }
}

/**
 * Take one uploaded file from $_FILES[$field], check it and save a clean copy in $destDir.
 * Returns the new file name (no folder), or null if no file was sent.
 * Throws ImageUploadException with a message that can be shown to the user.
 */
function saveUploadedImage(string $field, string $label, string $destDir, string $prefix): ?string {
    if (!isset($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) return null;
    $f = $_FILES[$field];
    if (is_array($f['error'])) throw new ImageUploadException("$label: send one file only.");

    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
        throw new ImageUploadException("$label is too large (max 5 MB).");
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        throw new ImageUploadException("$label could not be uploaded (error code {$f['error']}). Please try again.");
    }
    return cleanImageFile($f['tmp_name'], $label, $destDir, $prefix);
}

/**
 * Check that $srcPath is a real JPG/PNG/WebP image and write a re-encoded copy to $destDir
 * under a random name. Returns that file name. Does not change or delete $srcPath.
 */
function cleanImageFile(string $srcPath, string $label, string $destDir, string $prefix): string {
    $onlyImages = "$label must be a JPG, PNG or WebP image.";

    $size = @filesize($srcPath);
    if ($size === false || $size === 0) throw new ImageUploadException("$label is empty or could not be read.");
    if ($size > IMG_MAX_BYTES)          throw new ImageUploadException("$label is too large (max 5 MB).");

    if (!class_exists('finfo') || !function_exists('imagecreatetruecolor')) {
        error_log('upload_guard: the PHP extensions fileinfo and gd are required');
        throw new ImageUploadException('Image uploads are not available on this server right now.', 500);
    }

    // The real type, from the bytes in the file
    $mime = @(new finfo(FILEINFO_MIME_TYPE))->file($srcPath);   // false if unreadable (e.g. locked by antivirus)
    if (!is_string($mime) || !isset(IMG_TYPES[$mime])) throw new ImageUploadException($onlyImages);

    $info = @getimagesize($srcPath);
    if ($info === false || ($info['mime'] ?? '') !== $mime || $info[0] < 1 || $info[1] < 1) {
        throw new ImageUploadException($onlyImages);
    }
    [$w, $h] = $info;
    if ($w * $h > IMG_MAX_PIXELS) {
        throw new ImageUploadException("$label has too many pixels ({$w} × {$h}). Please use a smaller image.");
    }

    // Decode the pixels. A file that only pretends to be an image fails here.
    $img = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($srcPath),
        'image/png'  => @imagecreatefrompng($srcPath),
        'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($srcPath) : false,
    };
    if (!$img) throw new ImageUploadException("$label could not be read as an image (it may be damaged, or an animated WebP).");

    // Phone photos store "rotate me" in EXIF; the re-saved copy has no EXIF, so apply it now
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($srcPath);
        $turn = [3 => 180, 6 => -90, 8 => 90][(int) ($exif['Orientation'] ?? 1)] ?? 0;
        if ($turn) {
            $rotated = imagerotate($img, $turn, 0);
            if ($rotated) { imagedestroy($img); $img = $rotated; }
        }
    }

    // Copy the pixels onto a fresh canvas (scaled down if very large).
    // Only these pixels are written to disk — nothing else from the uploaded file.
    $sw = imagesx($img); $sh = imagesy($img);
    $scale = min(1, IMG_MAX_SIDE / max($sw, $sh));
    $dw = max(1, (int) round($sw * $scale)); $dh = max(1, (int) round($sh * $scale));
    $out = imagecreatetruecolor($dw, $dh);
    if ($mime === 'image/jpeg') {
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
    } else {
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
    }
    imagecopyresampled($out, $img, 0, 0, 0, 0, $dw, $dh, $sw, $sh);
    imagedestroy($img);

    if (!is_dir($destDir) && !@mkdir($destDir, 0755, true)) {
        imagedestroy($out);
        throw new ImageUploadException('The upload folder could not be created (check folder permissions).', 500);
    }
    ensureUploadsProtected();

    $ext  = IMG_TYPES[$mime];
    $name = $prefix . bin2hex(random_bytes(12)) . '.' . $ext;
    $dest = rtrim($destDir, '/\\') . DIRECTORY_SEPARATOR . $name;
    $saved = match ($ext) {
        'jpg'  => imagejpeg($out, $dest, 85),
        'png'  => imagepng($out, $dest, 6),
        'webp' => function_exists('imagewebp') && imagewebp($out, $dest, 85),
    };
    imagedestroy($out);
    if (!$saved || !is_file($dest)) {
        @unlink($dest);
        throw new ImageUploadException("$label could not be saved on the server (check folder permissions).", 500);
    }
    @chmod($dest, 0644);
    return $name;
}

/** The rules for uploads/. Written by ensureUploadsProtected() if the file is missing. */
const UPLOADS_HTACCESS = <<<'HTACCESS'
# FitTrack - uploads/ holds pictures only.
# Nothing in here may ever run as a script, and the folder is never listed.
Options -Indexes -ExecCGI

# PHP off in this folder (where PHP runs as an Apache module)
<IfModule mod_php.c>
    php_flag engine off
</IfModule>
<IfModule mod_php7.c>
    php_flag engine off
</IfModule>

# Never hand a file from here to a script handler
<IfModule mod_mime.c>
    RemoveHandler .php .phtml .phar .pht .php3 .php4 .php5 .php7 .php8 .pl .py .cgi .sh .shtml
    RemoveType .php .phtml .phar .pht .php3 .php4 .php5 .php7 .php8
</IfModule>

# Only image files (random names made by FitTrack) can be downloaded; everything else is refused
Require all denied
<FilesMatch "(?i)^[a-z0-9_-]+\.(jpe?g|png|webp)$">
    Require all granted
</FilesMatch>

<IfModule mod_headers.c>
    Header set X-Content-Type-Options "nosniff"
    Header set Content-Security-Policy "default-src 'none'"
</IfModule>
HTACCESS;

/** Make sure uploads/.htaccess exists (e.g. if an FTP program skipped hidden files). */
function ensureUploadsProtected(): void {
    $file = UPLOADS_ROOT . '/.htaccess';
    if (is_dir(UPLOADS_ROOT) && !is_file($file)) {
        @file_put_contents($file, UPLOADS_HTACCESS . "\n");
    }
}
