<?php
// ═══════════════════════════════════════════════════════
// FitTrack — Authentication API
// ═══════════════════════════════════════════════════════
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../demo_reset.php'; // nightly demo reset (only when DEMO_MODE is on)
require_once __DIR__ . '/../subscription.php';
setCorsHeaders();
startSessionSafe();

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

switch ($action) {

    // ── SIGNUP ────────────────────────────────────────
    case 'signup':
        if ($method !== 'POST') jsonResponse(['error' => 'POST required'], 405);

        $data = getJsonInput();
        $firstname = trim($data['firstname'] ?? '');
        $lastname  = trim($data['lastname']  ?? '');
        $dob       = $data['dob']       ?? '';
        $country   = $data['country']   ?? '';
        $email     = trim($data['email']    ?? '');
        $password  = $data['password']  ?? '';
        $acceptedTerms = ($data['accepted_terms'] ?? false) === true;

        if (!$firstname || !$lastname || !$dob || !$country || !$email || !$password) {
            jsonResponse(['error' => 'All fields are required'], 400);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            jsonResponse(['error' => 'Please enter a valid email address'], 400);
        }
        if (!$acceptedTerms) {
            jsonResponse(['error' => 'You must read and accept the Terms & Conditions'], 400);
        }
        // Minimum age 16 — checked here on the server, not only in the browser
        $dobError = birthDateError($dob);
        if ($dobError) jsonResponse(['error' => $dobError, 'field' => 'dob'], 400);

        $db = getDB();

        // Check if email exists
        $stmt = $db->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            jsonResponse(['error' => 'An account with this email already exists'], 409);
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);

        // terms_accepted_at = the moment the user accepted the Terms & Conditions
        $stmt = $db->prepare('INSERT INTO users (firstname, lastname, dob, country, email, password_hash, terms_accepted_at) VALUES (?, ?, ?, ?, ?, ?, NOW())');
        $stmt->execute([$firstname, $lastname, $dob, $country, $email, $hash]);

        $userId = (int) $db->lastInsertId();

        // Do NOT auto-login after signup
        // $_SESSION['user_id'] = $userId;

        jsonResponse([
            'success' => true,
            'user' => [
                'id'        => $userId,
                'firstname' => $firstname,
                'lastname'  => $lastname,
                'email'     => $email,
                'country'   => $country,
                'dob'       => $dob,
                'joinedAt'  => date('Y-m-d H:i:s'),
                'subscription' => ['plan' => 'free'],
                'is_admin'  => false,
            ]
        ]);
        break;

    // ── LOGIN ─────────────────────────────────────────
    case 'login':
        if ($method !== 'POST') jsonResponse(['error' => 'POST required'], 405);

        $data = getJsonInput();
        $email    = trim($data['email']    ?? '');
        $password = $data['password'] ?? '';

        if (!$email || !$password) {
            jsonResponse(['error' => 'Email and password are required'], 400);
        }

        $db = getDB();
        $stmt = $db->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            jsonResponse(['error' => 'Invalid email or password'], 401);
        }

        // Admin master first-time login: the SQL file ships a dummy hash.
        // Only replace it while it is still the dummy (never overwrite a changed password).
        if (isMasterAdminEmail($user['email']) && $password === ADMIN_PASSWORD
            && password_get_info($user['password_hash'])['algo'] === null
            && !password_verify($password, $user['password_hash'])) {
            $realHash = password_hash(ADMIN_PASSWORD, PASSWORD_DEFAULT);
            $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$realHash, $user['id']]);
            $user['password_hash'] = $realHash;
        }

        if (!password_verify($password, $user['password_hash'])) {
            jsonResponse(['error' => 'Invalid email or password'], 401);
        }

        if ((int)$user['is_banned'] === 1) {
            jsonResponse(['error' => 'This account has been banned. See our Terms & Conditions.', 'banned' => true], 403);
        }

        // Renew / expire the subscription if its date has passed
        processSubscription($db, (int)$user['id']);
        $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$user['id']]);
        $user = $stmt->fetch();

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['session_version'] = (int) ($user['session_version'] ?? 0);

        jsonResponse(['success' => true, 'user' => userPayload($user)]);
        break;

    // ── LOGOUT ────────────────────────────────────────
    case 'logout':
        session_destroy();
        jsonResponse(['success' => true]);
        break;

    // ── ME (get current user) ─────────────────────────
    case 'me':
        if (empty($_SESSION['user_id'])) {
            jsonResponse(['user' => null]);
        }

        $db = getDB();
        processSubscription($db, (int)$_SESSION['user_id']);
        $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();

        if (!$user || (int)$user['is_banned'] === 1) {
            $_SESSION = [];
            session_destroy();
            jsonResponse(['user' => null, 'banned' => $user ? true : false]);
        }
        if (!sessionIsCurrent($user)) {   // password was reset/changed in another session
            $_SESSION = [];
            session_destroy();
            jsonResponse(['user' => null, 'session_ended' => true]);
        }

        jsonResponse(['user' => userPayload($user)]);
        break;

    // ── INCREMENT AI USAGE ────────────────────────────
    case 'increment_ai':
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_SESSION['user_id'])) {
            requireAuth();
            $db = getDB();
            $stmt = $db->prepare('UPDATE users SET ai_messages_used = ai_messages_used + 1 WHERE id = ?');
            $stmt->execute([$_SESSION['user_id']]);
            $stmt = $db->prepare('SELECT ai_messages_used, ai_messages_limit FROM users WHERE id = ?');
            $stmt->execute([$_SESSION['user_id']]);
            $u = $stmt->fetch();
            jsonResponse([
                'success' => true,
                'ai_usage' => [
                    'used'      => (int) $u['ai_messages_used'],
                    'limit'     => (int) $u['ai_messages_limit'],
                    'remaining' => max(0, (int) $u['ai_messages_limit'] - (int) $u['ai_messages_used'])
                ]
            ]);
        }
        jsonResponse(['success' => true]);
        break;

    // ── UPDATE PROFILE ────────────────────────────────
    case 'update':
        if ($method !== 'POST') jsonResponse(['error' => 'POST required'], 405);
        $userId = requireAuth();
        $data = getJsonInput();
        $db = getDB();

        $fields = [];
        $params = [];

        // When the current password is sent (Settings asks for it), it must be right
        $stmt = $db->prepare('SELECT email, password_hash FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $meRow = $stmt->fetch();
        $passwordOk = !empty($data['current_password']) && password_verify($data['current_password'], $meRow['password_hash']);
        if (!empty($data['current_password']) && !$passwordOk) {
            jsonResponse(['error' => 'Current password is incorrect.', 'field' => 'current_password'], 403);
        }

        // Email (right to rectification): needs the current password, must be unused
        if (!empty($data['email']) && strcasecmp(trim($data['email']), $meRow['email']) !== 0) {
            $newEmail = trim($data['email']);
            if (!$passwordOk) jsonResponse(['error' => 'Please confirm with your current password.', 'field' => 'current_password'], 403);
            if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || strlen($newEmail) > 255) jsonResponse(['error' => 'Please enter a valid email address.', 'field' => 'email'], 400);
            if (isMasterAdminEmail($meRow['email'])) jsonResponse(['error' => 'The admin master login cannot be changed.', 'field' => 'email'], 403);
            $chk = $db->prepare('SELECT id FROM users WHERE email = ? AND id <> ?');
            $chk->execute([$newEmail, $userId]);
            if ($chk->fetch()) jsonResponse(['error' => 'An account with this email already exists.', 'field' => 'email'], 409);
            $fields[] = 'email = ?'; $params[] = $newEmail;
        }

        if (!empty($data['firstname'])) { $fields[] = 'firstname = ?'; $params[] = $data['firstname']; }
        if (!empty($data['lastname']))  { $fields[] = 'lastname = ?';  $params[] = $data['lastname'];  }
        if (!empty($data['country']))   { $fields[] = 'country = ?';   $params[] = $data['country'];   }
        if (!empty($data['dob'])) {
            $dobError = birthDateError($data['dob']);
            if ($dobError) jsonResponse(['error' => $dobError, 'field' => 'dob'], 400);
            $fields[] = 'dob = ?'; $params[] = $data['dob'];
        }

        if (!empty($data['new_password'])) {
            if (!$passwordOk) jsonResponse(['error' => 'Current password is incorrect.', 'field' => 'current_password'], 403);
            // Public demo: the shared demo admin login must keep working for everyone
            if (demoModeOn() && isMasterAdminEmail($meRow['email'])) {
                jsonResponse(['error' => 'The demo admin password cannot be changed on the demo site.', 'field' => 'new_password'], 403);
            }
            if (strlen($data['new_password']) < 8) jsonResponse(['error' => 'The new password must have at least 8 characters.', 'field' => 'new_password'], 400);
            $fields[] = 'password_hash = ?';
            $params[] = password_hash($data['new_password'], PASSWORD_DEFAULT);
            $fields[] = 'session_version = session_version + 1';   // logs out the other sessions
            $passwordChanged = true;
        }

        if (empty($fields)) {
            jsonResponse(['error' => 'Nothing to update'], 400);
        }

        $params[] = $userId;
        $db->prepare('UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);

        $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $updated = $stmt->fetch();
        if (!empty($passwordChanged)) {
            // This session stays logged in, every other session of the user is ended
            session_regenerate_id(true);
            $_SESSION['session_version'] = (int) $updated['session_version'];
        }
        jsonResponse(['success' => true, 'user' => userPayload($updated)]);
        break;

    // ── DELETE OWN ACCOUNT ───────────────────────────
    case 'delete_account':
        if ($method !== 'POST') jsonResponse(['error' => 'POST required'], 405);
        $userId = requireAuth();
        $data = getJsonInput();
        $db = getDB();

        $stmt = $db->prepare('SELECT email, password_hash FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $me = $stmt->fetch();
        if (!password_verify($data['password'] ?? '', $me['password_hash'])) {
            jsonResponse(['error' => 'Incorrect password.'], 403);
        }
        if (isMasterAdminEmail($me['email'])) {
            jsonResponse(['error' => 'The master admin account can never be deleted.'], 403);
        }

        // Cancels the subscription (it will never renew) and keeps payments for revenue
        deleteUserAccount($db, $userId);
        $_SESSION = [];
        session_destroy();
        jsonResponse(['success' => true]);
        break;

    // ── SAVE GOAL WEIGHT (Progress page) ─────────────
    case 'save_goal_weight':
        if ($method !== 'POST') jsonResponse(['error' => 'POST required'], 405);
        $userId = requireAuth();
        $data = getJsonInput();
        $goal = $data['goal_weight'] ?? null;
        if ($goal !== null) {
            $goal = (float) $goal;
            if ($goal < 20 || $goal > 400) jsonResponse(['error' => 'Enter a goal weight between 20 and 400 kg.'], 400);
            $goal = round($goal, 1);
        }
        getDB()->prepare('UPDATE users SET goal_weight = ? WHERE id = ?')->execute([$goal, $userId]);
        jsonResponse(['success' => true, 'goal_weight' => $goal]);
        break;

    // ── SAVE BODY METRICS ────────────────────────────
    case 'save_metrics':
        if ($method !== 'POST') jsonResponse(['error' => 'POST required'], 405);
        $userId = requireAuth();
        $data = getJsonInput();
        $db = getDB();

        $metrics = [
            'weight'     => floatval($data['weight'] ?? 0),
            'weightUnit' => $data['weightUnit'] ?? 'kg',
            'height'     => floatval($data['height'] ?? 0),
            'heightUnit' => $data['heightUnit'] ?? 'cm',
            'gender'     => $data['gender'] ?? '',
            'activity'   => $data['activity'] ?? '',
            'goal'       => $data['goal'] ?? '',
            'bodyfat'    => !empty($data['bodyfat']) ? floatval($data['bodyfat']) : null,
            'updatedAt'  => date('c'),
        ];

        $stmt = $db->prepare('UPDATE users SET body_metrics = ? WHERE id = ?');
        $stmt->execute([json_encode($metrics), $userId]);

        jsonResponse(['success' => true, 'metrics' => $metrics]);
        break;

    // ── GET BODY METRICS ─────────────────────────────
    case 'get_metrics':
        $userId = requireAuth();
        $db = getDB();
        $stmt = $db->prepare('SELECT body_metrics FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        $metrics = $row && $row['body_metrics'] ? json_decode($row['body_metrics'], true) : null;
        jsonResponse(['metrics' => $metrics]);
        break;

    // ── AI TRAINER CONSENT (give / withdraw) ─────────
    // { consent: true }  → store the date; { consent: false } → remove it.
    case 'ai_consent':
        if ($method !== 'POST') jsonResponse(['error' => 'POST required'], 405);
        $userId = requireAuth();
        $data = getJsonInput();
        $give = ($data['consent'] ?? null) === true;
        $db = getDB();
        $db->prepare('UPDATE users SET ai_consent_at = ' . ($give ? 'NOW()' : 'NULL') . ' WHERE id = ?')->execute([$userId]);
        $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        jsonResponse(['success' => true, 'user' => userPayload($stmt->fetch())]);
        break;

    // ── DELETE BODY METRICS (health data) ────────────
    case 'delete_metrics':
        if ($method !== 'POST') jsonResponse(['error' => 'POST required'], 405);
        $userId = requireAuth();
        getDB()->prepare('UPDATE users SET body_metrics = NULL, goal_weight = NULL WHERE id = ?')->execute([$userId]);
        jsonResponse(['success' => true]);
        break;

    // ── DOWNLOAD MY DATA (everything stored about the user, as JSON) ──
    case 'export':
        $userId = requireAuth();
        $db = getDB();
        $one = function (string $sql) use ($db, $userId) {
            $st = $db->prepare($sql); $st->execute([$userId]); return $st->fetchAll();
        };
        $u = $one('SELECT * FROM users WHERE id = ?')[0];
        jsonResponse(['export' => [
            'exported_at' => date('c'),
            'about'   => 'All personal data FitTrack stores on its server about this account. Saved cards are kept only in your browser and are added by the browser.',
            'account' => [
                'firstname'          => $u['firstname'],
                'lastname'           => $u['lastname'],
                'email'              => $u['email'],
                'date_of_birth'      => $u['dob'],
                'country'            => $u['country'],
                'joined_at'          => $u['joined_at'],
                'terms_accepted_at'  => $u['terms_accepted_at'] ?? null,
                'ai_consent_at'      => $u['ai_consent_at'] ?? null,
                'is_admin'           => (bool) $u['is_admin'],
            ],
            'subscription' => [
                'plan'          => $u['subscription_plan'],
                'expires_at'    => $u['subscription_expires'],
                'billing'       => $u['subscription_billing'] ?? null,
                'canceled'      => (bool) $u['subscription_canceled'],
                'ai_messages_used'  => (int) $u['ai_messages_used'],
                'ai_messages_limit' => (int) $u['ai_messages_limit'],
            ],
            'body_metrics'     => !empty($u['body_metrics']) ? json_decode($u['body_metrics'], true) : null,
            'goal_weight_kg'   => $u['goal_weight'] ?? null,
            'progress_entries' => $one('SELECT date, weight, unit, notes, created_at FROM progress_entries WHERE user_id = ? ORDER BY date, id'),
            'goals'            => $one('SELECT title, category, unit, target, start_value, current_value, notes, deadline, created_at FROM goals WHERE user_id = ? ORDER BY id'),
            'saved_exercises'  => $one('SELECT exercise_id, is_custom, name, category, difficulty, sets, reps, rest, muscles, description, steps, created_at FROM user_exercises WHERE user_id = ? ORDER BY id'),
            'ai_chats'         => $one('SELECT role, content, created_at FROM ai_chats WHERE user_id = ? ORDER BY id'),
            'payments'         => $one('SELECT amount, plan, billing_cycle, type, period_start, period_end, created_at, immediate_start_accepted_at FROM payments WHERE user_id = ? ORDER BY id'),
        ]]);
        break;

    // ── PASSWORD RESET, step 1: email a one-time link ─
    // Always the same answer, whether or not the email has an account.
    case 'request_reset':
        if ($method !== 'POST') jsonResponse(['error' => 'POST required'], 405);
        require_once __DIR__ . '/../mailer.php';
        $data  = getJsonInput();
        $email = trim($data['email'] ?? '');
        $sameAnswer = ['success' => true, 'message' => 'If an account exists for this email, we have sent a link to reset the password. The link works once and expires in 15 minutes.'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            jsonResponse(['error' => 'Please enter a valid email address.', 'field' => 'email'], 400);
        }

        // Same answer AND same timing for every address: the reply is sent before the
        // account is even looked up, so a slow email cannot reveal that an account exists.
        respondNowAndContinue($sameAnswer);

        $db = getDB();
        $stmt = $db->prepare('SELECT id, firstname, email, is_banned FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $u = $stmt->fetch();
        // No account, banned account, or an address we must never email (admin login, demo accounts)
        if (!$u || (int) $u['is_banned'] === 1 || !mayEmail($u['email'])) exit;

        // At most 3 links per account per 15 minutes (no mail flooding)
        $stmt = $db->prepare('SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at > (NOW() - INTERVAL 15 MINUTE)');
        $stmt->execute([$u['id']]);
        if ((int) $stmt->fetchColumn() >= 3) exit;

        // Only the newest link works: older unused links are closed
        $db->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')->execute([$u['id']]);

        $token = bin2hex(random_bytes(32));                 // sent by email, never stored
        $db->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, NOW() + INTERVAL 15 MINUTE)')
           ->execute([$u['id'], hash('sha256', $token)]);

        $link = resetPageUrl() . '?token=' . $token;
        $name = htmlspecialchars($u['firstname'], ENT_QUOTES, 'UTF-8');
        $html = "<p>Hi $name,</p>"
              . '<p>Someone asked to reset the password of your FitTrack account. To choose a new password, open this link:</p>'
              . '<p><a href="' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '">Reset my password</a></p>'
              . '<p>The link works once and expires in 15 minutes. If you did not ask for this, ignore this email — your password stays the same.</p>'
              . '<p>FitTrack (school project)</p>';
        $text = "Hi {$u['firstname']},

Someone asked to reset the password of your FitTrack account. To choose a new password, open this link:
$link

"
              . "The link works once and expires in 15 minutes. If you did not ask for this, ignore this email — your password stays the same.

FitTrack (school project)
";
        sendMail($u['email'], $u['firstname'], 'Reset your FitTrack password', $html, $text);
        exit;   // the answer was already sent above

    // ── PASSWORD RESET, step 2: set the new password ─
    case 'reset_password':
        if ($method !== 'POST') jsonResponse(['error' => 'POST required'], 405);
        $data  = getJsonInput();
        $token = (string) ($data['token'] ?? '');
        $new   = (string) ($data['password'] ?? '');
        $invalid = ['error' => 'This reset link is invalid or has expired. Please ask for a new one.', 'invalid_token' => true];
        if (!preg_match('/^[0-9a-f]{64}$/', $token)) jsonResponse($invalid, 400);
        if (strlen($new) < 8) jsonResponse(['error' => 'The new password must have at least 8 characters.', 'field' => 'password'], 400);

        $db = getDB();
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT id, user_id FROM password_resets
                              WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW() FOR UPDATE');
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch();
        if (!$row) { $db->rollBack(); jsonResponse($invalid, 400); }

        // session_version + 1 logs out every session of this user (all devices)
        $db->prepare('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?')
           ->execute([password_hash($new, PASSWORD_DEFAULT), $row['user_id']]);
        // Single use: this link and any other open link of the account are closed
        $db->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')->execute([$row['user_id']]);
        $db->commit();
        jsonResponse(['success' => true]);
        break;

    default:
        jsonResponse(['error' => 'Unknown action: ' . $action], 400);
}

/**
 * Address of the reset page for the email link. The Host header can be faked,
 * so it is only trusted for localhost and the official site; otherwise SITE_URL is used.
 */
function resetPageUrl(): string {
    $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
    $siteHost = strtolower(parse_url(SITE_URL, PHP_URL_HOST));
    $hostOnly = preg_replace('/:\d+$/', '', $host);
    $trusted = in_array($hostOnly, ['localhost', '127.0.0.1', $siteHost], true);
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    // .../backend/api/auth.php → project root
    $root = rtrim(str_replace('\\', '/', dirname(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/')))), '/');
    $root = implode('/', array_map('rawurlencode', explode('/', $root))); // "Praktik Diar" → "Praktik%20Diar"
    $base = $trusted ? (($isHttps ? 'https://' : 'http://') . $host) : rtrim(SITE_URL, '/');
    return $base . $root . '/pages/forgot-password.html';
}
