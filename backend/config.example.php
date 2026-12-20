<?php
// ═══════════════════════════════════════════════════════
// FitTrack — Backend Configuration (EXAMPLE)
// Copy this file to config.php and fill in your own values.
// config.php is not in git: never commit real passwords or keys.
// ═══════════════════════════════════════════════════════

// ── Database ──────────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_NAME', 'praktik_diar');
define('DB_USER', 'root');
define('DB_PASS', '');      // your MySQL password (Laragon and XAMPP: empty by default)

// ── NVIDIA API ────────────────────────────────────────
define('NVIDIA_API_KEY', 'nvapi-your-key-here');   // free key from https://build.nvidia.com
define('NVIDIA_API_URL', 'https://integrate.api.nvidia.com/v1/chat/completions');
define('NVIDIA_MODEL',   'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning');

// ── SMTP Configuration ────────────────────────────────
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_USER', 'your-address@gmail.com');
define('SMTP_PASS', 'your-gmail-app-password');   // a Gmail app password, not your normal password
define('SMTP_PORT', 465); // or 587

// ── Admin credentials (for first-time hash) ──────────
define('ADMIN_EMAIL',    'your-admin@example.com');
define('ADMIN_PASSWORD', 'choose-a-strong-admin-password'); // used once, on the admin's first login

// ── Public demo site ──────────────────────────────────
// true  = the site restores the demo data from backend/demo/demo-snapshot.sql
//         every night (first request after midnight, or the cron job in
//         backend/tools/demo_reset.php) and shows "Demo site: data resets every night."
// false = normal site (keep false on your own computer, or your data is reset too)
define('DEMO_MODE', false);

// ── AI Trainer ────────────────────────────────────────
// false = the AI Trainer is hidden on every page and backend/api/ai.php refuses
//         all requests (nothing is sent to NVIDIA). true = AI Trainer on.
define('AI_ENABLED', true);

// ── PDO Connection ────────────────────────────────────
function getDB() {
    static $pdo = null;
    if ($pdo === null) {
        try {
            // First try to connect to the database directly
            $pdo = new PDO(
                'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
        } catch (PDOException $e) {
            // If database doesn't exist, auto-create it from database.sql
            if ($e->getCode() == 1049) {
                try {
                    $tmpPdo = new PDO(
                        'mysql:host=' . DB_HOST . ';charset=utf8mb4',
                        DB_USER,
                        DB_PASS,
                        [
                            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                            PDO::ATTR_EMULATE_PREPARES   => false,
                        ]
                    );

                    // Read and execute the SQL setup file
                    $sqlFile = __DIR__ . '/database.sql';
                    if (file_exists($sqlFile)) {
                        $sql = file_get_contents($sqlFile);
                        $tmpPdo->exec($sql);
                    } else {
                        // Fallback: create database only
                        $tmpPdo->exec("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` DEFAULT CHARACTER SET utf8mb4 DEFAULT COLLATE utf8mb4_unicode_ci");
                    }

                    $tmpPdo = null; // Close temp connection

                    // Now connect to the newly created database
                    $pdo = new PDO(
                        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                        DB_USER,
                        DB_PASS,
                        [
                            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                            PDO::ATTR_EMULATE_PREPARES   => false,
                        ]
                    );
                } catch (PDOException $e2) {
                    http_response_code(500);
                    echo json_encode(['error' => 'Database auto-setup failed: ' . $e2->getMessage()]);
                    exit;
                }
            } else {
                http_response_code(500);
                echo json_encode(['error' => 'Database connection failed: ' . $e->getMessage()]);
                exit;
            }
        }
        // Make MySQL's NOW() use the same clock as PHP (they can be in different
        // time zones), so dates written by PHP and by SQL always agree.
        $pdo->exec("SET time_zone = '" . (new DateTime())->format('P') . "'");
    }
    return $pdo;
}

// ── Site / email settings ─────────────────────────────
// Official website of the project.
define('SITE_URL', 'https://diarkelmendi.shkolladigjitaleprizren.com');
// Every email the site sends to the owner (contact form, ...) goes here.
// NOTE: never send mail to ADMIN_EMAIL — it is only the admin login name,
// and that address belongs to someone else.
define('OWNER_EMAIL', 'your-address@example.com'); // contact-form messages are sent here

// ── CORS: only the site's own origin ──────────────────
// The frontend is served from the same host as this API, so browsers only need
// "same origin". A request whose Origin header names any other website is
// refused, which also stops other sites from using a visitor's login session.
function isAllowedOrigin(string $origin): bool {
    $o = parse_url($origin);
    if (!$o || empty($o['host'])) return false;
    $originHostPort = strtolower($o['host'] . (isset($o['port']) ? ':' . $o['port'] : ''));
    $ownHost = strtolower($_SERVER['HTTP_HOST'] ?? '');
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $ownScheme = $isHttps ? 'https' : 'http';
    if ($originHostPort === $ownHost && strtolower($o['scheme'] ?? '') === $ownScheme) return true;
    // The official site (in case the API is reached through it)
    return rtrim(strtolower($origin), '/') === strtolower(SITE_URL);
}

function setCorsHeaders() {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');

    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '') {
        if (!isAllowedOrigin($origin)) {
            http_response_code(403);
            echo json_encode(['error' => 'Requests from other websites are not allowed.']);
            exit;
        }
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Credentials: true');
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

// ── Session helpers ───────────────────────────────────
// The session cookie (PHPSESSID) is the only cookie FitTrack sets.
// HttpOnly: scripts cannot read it. SameSite=Lax: not sent with requests
// made by other websites. Lifetime 0: deleted when the browser closes.
function startSessionSafe() {
    if (session_status() === PHP_SESSION_NONE) {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

function requireAuth() {
    startSessionSafe();
    if (empty($_SESSION['user_id'])) {
        http_response_code(401);
        echo json_encode(['error' => 'Not authenticated']);
        exit;
    }
    // The account may have been deleted or banned since this session started,
    // or its password reset/changed (which ends every other session)
    $stmt = getDB()->prepare('SELECT is_banned, session_version FROM users WHERE id = ?');
    $stmt->execute([(int) $_SESSION['user_id']]);
    $row = $stmt->fetch();
    if ($row && !sessionIsCurrent($row)) {
        $_SESSION = [];
        session_destroy();
        http_response_code(401);
        echo json_encode(['error' => 'Your password was changed, so you were logged out. Please log in again.', 'session_ended' => true]);
        exit;
    }
    if (!$row || (int) $row['is_banned'] === 1) {
        $_SESSION = [];
        session_destroy();
        http_response_code($row ? 403 : 401);
        echo json_encode($row
            ? ['error' => 'This account has been banned.', 'banned' => true]
            : ['error' => 'Not authenticated']);
        exit;
    }
    return (int) $_SESSION['user_id'];
}

/** True if this session started after the user's last password reset/change. */
function sessionIsCurrent(array $userRow): bool {
    return (int) ($_SESSION['session_version'] ?? 0) === (int) ($userRow['session_version'] ?? 0);
}

/**
 * Sends the JSON answer to the browser right away and lets the script keep running.
 * Used where the response must not reveal anything through its timing (password reset
 * requests): the answer is sent before any account lookup or email is done.
 */
function respondNowAndContinue(array $data, int $code = 200): void {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    ignore_user_abort(true);
    @set_time_limit(60);
    if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
    @ini_set('zlib.output_compression', '0');
    $body = json_encode($data);
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    echo $body;
    flush();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
}

// ── JSON input helper ─────────────────────────────────
function getJsonInput() {
    $raw = file_get_contents('php://input');
    return json_decode($raw, true) ?? [];
}

// ── JSON response helper ──────────────────────────────
function jsonResponse($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data);
    exit;
}
