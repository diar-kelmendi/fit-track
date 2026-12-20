<?php
// ═══════════════════════════════════════════════════════
// FitTrack — Admin API
//   GET  ?action=dashboard     stats (revenue from the payments table)
//   GET  ?action=users         user list (+ what the current admin may do to each)
//   POST ?action=update_user   change plan / admin rights   (admin password required)
//   POST ?action=ban_user      ban                          (admin password required)
//   POST ?action=unban_user    unban                        (admin password required)
//   POST ?action=delete_user   delete account               (admin password required)
//
// Protection rules (enforced here, the UI only mirrors them):
//  * The admin master (ADMIN_EMAIL) can never be de-adminned, banned or deleted.
//  * No admin can de-admin, ban or delete themselves.
//  * Admins can de-admin other admins (except the master).
//  * Admins cannot be banned or deleted while they are admin — de-admin them first.
// ═══════════════════════════════════════════════════════
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../demo_reset.php'; // nightly demo reset (only when DEMO_MODE is on)
require_once __DIR__ . '/../subscription.php';
setCorsHeaders();

$userId = requireAuth();
$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];

$stmt = $db->prepare('SELECT id, email, is_admin, password_hash FROM users WHERE id = ?');
$stmt->execute([$userId]);
$me = $stmt->fetch();
if (!$me || (int)$me['is_admin'] !== 1) {
    jsonResponse(['error' => 'Forbidden. Admin access required.'], 403);
}
$meIsMaster = isMasterAdminEmail($me['email']);

$action = $_GET['action'] ?? '';

/** Every change needs the logged-in admin's own password (checked with password_verify). */
function requireAdminPassword(array $me, array $data): void {
    $pass = (string)($data['admin_password'] ?? '');
    if ($pass === '') jsonResponse(['error' => 'Enter your admin password to confirm.'], 403);
    if (!password_verify($pass, $me['password_hash'])) jsonResponse(['error' => 'Incorrect admin password.'], 403);
}

function loadTarget(PDO $db, int $id): array {
    if ($id <= 0) jsonResponse(['error' => 'User ID required'], 400);
    $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $t = $stmt->fetch();
    if (!$t) jsonResponse(['error' => 'User not found.'], 404);
    return $t;
}

/** What the current admin is allowed to do to $t — used by the API and sent to the UI. */
function permissionsFor(array $me, array $t): array {
    $isMe     = (int)$t['id'] === (int)$me['id'];
    $isMaster = isMasterAdminEmail($t['email']);
    $isAdmin  = (int)$t['is_admin'] === 1;
    return [
        'can_change_plan' => !$isAdmin,                         // admins always have Elite
        'can_promote'     => !$isAdmin && (int)$t['is_banned'] === 0,
        'can_demote'      => $isAdmin && !$isMaster && !$isMe,
        'can_ban'         => !$isAdmin && !$isMe && (int)$t['is_banned'] === 0,
        'can_unban'       => (int)$t['is_banned'] === 1,
        'can_delete'      => !$isAdmin && !$isMe && !$isMaster,
    ];
}

switch ($action) {

    // ── Dashboard stats ──────────────────────────────
    case 'dashboard':
        // No cron job: bring every subscription up to date before counting
        processAllSubscriptions($db);

        $users = $db->query('SELECT id, joined_at, subscription_plan, subscription_billing, subscription_canceled,
                                    subscription_expires, is_admin, is_banned FROM users')->fetchAll();

        $totalRevenue = (float)$db->query('SELECT COALESCE(SUM(amount), 0) FROM payments')->fetchColumn();
        $thisMonth = (float)$db->query("SELECT COALESCE(SUM(amount), 0) FROM payments
                                        WHERE created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')
                                          AND created_at <  DATE_FORMAT(NOW(), '%Y-%m-01') + INTERVAL 1 MONTH")->fetchColumn();
        $revenueByPlan = $db->query("SELECT plan, billing_cycle, COUNT(*) AS payments,
                                            SUM(type = 'renewal') AS renewals, SUM(amount) AS total
                                     FROM payments GROUP BY plan, billing_cycle
                                     ORDER BY FIELD(plan, 'starter', 'pro', 'elite'), billing_cycle")->fetchAll();
        $revenueByMonth = $db->query("SELECT DATE_FORMAT(created_at, '%Y-%m') AS month, SUM(amount) AS total
                                      FROM payments
                                      WHERE created_at >= DATE_FORMAT(NOW(), '%Y-%m-01') - INTERVAL 5 MONTH
                                      GROUP BY month ORDER BY month")->fetchAll();

        // MRR: what active, auto-renewing (= not canceled) paid subscriptions bring in per month
        $mrr = 0.0; $activeSubs = 0; $canceling = 0;
        $planCounts = ['free' => 0, 'starter' => 0, 'pro' => 0, 'elite' => 0, 'admin' => 0];
        foreach ($users as $u) {
            if ((int)$u['is_admin'] === 1) { $planCounts['admin']++; continue; }
            $planCounts[$u['subscription_plan']] = ($planCounts[$u['subscription_plan']] ?? 0) + 1;
            if ($u['subscription_plan'] === 'free' || (int)$u['is_banned'] === 1) continue;
            $activeSubs++;
            if (!$u['subscription_billing']) continue;            // given by an admin: no revenue
            if ((int)$u['subscription_canceled'] === 1) { $canceling++; continue; } // won't renew
            $mrr += monthlyValue($u['subscription_plan'], $u['subscription_billing']);
        }

        foreach ($revenueByPlan as &$r) {
            $r['payments'] = (int)$r['payments'];
            $r['renewals'] = (int)$r['renewals'];
            $r['total']    = round((float)$r['total'], 2);
        }
        foreach ($revenueByMonth as &$r) $r['total'] = round((float)$r['total'], 2);

        jsonResponse([
            'success' => true,
            'users'   => array_map(fn($u) => [
                'id' => (int)$u['id'], 'joined_at' => $u['joined_at'], 'subscription_plan' => $u['subscription_plan'],
                'is_admin' => (int)$u['is_admin'], 'is_banned' => (int)$u['is_banned'],
            ], $users),
            'stats'   => [
                'total_users'        => count($users),
                'total_revenue'      => round($totalRevenue, 2),
                'revenue_this_month' => round($thisMonth, 2),
                'mrr'                => round($mrr, 2),
                'active_subs'        => $activeSubs,
                'canceling_subs'     => $canceling,
                'plan_counts'        => $planCounts,
            ],
            'revenue'          => $revenueByPlan,
            'revenue_by_month' => $revenueByMonth,
        ]);
        break;

    // ── User list ────────────────────────────────────
    case 'users':
        processAllSubscriptions($db);
        $rows = $db->query('SELECT id, firstname, lastname, email, subscription_plan, subscription_expires,
                                   subscription_billing, subscription_canceled, is_admin, is_banned, banned_at,
                                   terms_accepted_at, joined_at
                            FROM users ORDER BY joined_at DESC')->fetchAll();
        $out = [];
        foreach ($rows as $t) {
            $out[] = [
                'id'                    => (int)$t['id'],
                'firstname'             => $t['firstname'],
                'lastname'              => $t['lastname'],
                'email'                 => $t['email'],
                'subscription_plan'     => $t['subscription_plan'],
                'subscription_expires'  => $t['subscription_expires'],
                'subscription_billing'  => $t['subscription_billing'],
                'subscription_canceled' => (int)$t['subscription_canceled'],
                'is_admin'              => (int)$t['is_admin'],
                'is_banned'             => (int)$t['is_banned'],
                'banned_at'             => $t['banned_at'],
                'terms_accepted_at'     => $t['terms_accepted_at'],
                'joined_at'             => $t['joined_at'],
                'is_master'             => isMasterAdminEmail($t['email']),
                'is_me'                 => (int)$t['id'] === (int)$me['id'],
                'permissions'           => permissionsFor($me, $t),
            ];
        }
        jsonResponse(['success' => true, 'users' => $out, 'me_is_master' => $meIsMaster]);
        break;

    // ── Change plan / admin rights ───────────────────
    case 'update_user':
        if ($method !== 'POST') jsonResponse(['error' => 'POST required'], 405);
        $data = getJsonInput();
        requireAdminPassword($me, $data);
        $t = loadTarget($db, (int)($data['user_id'] ?? 0));
        $perm = permissionsFor($me, $t);

        $wantAdmin = isset($data['is_admin']) && $data['is_admin'] !== '' ? (int)$data['is_admin'] : (int)$t['is_admin'];
        $plan      = (string)($data['plan'] ?? '');
        $wasAdmin  = (int)$t['is_admin'];

        if ($wasAdmin === 1 && $wantAdmin === 0) {
            if (isMasterAdminEmail($t['email'])) jsonResponse(['error' => 'The admin master can never be de-adminned.'], 403);
            if ((int)$t['id'] === (int)$me['id'])  jsonResponse(['error' => 'You cannot de-admin yourself.'], 403);
            demoteFromAdmin($db, (int)$t['id']);                       // → free plan
            jsonResponse(['success' => true, 'message' => 'Admin rights removed. The user is now on the Free plan.']);
        }

        if ($wasAdmin === 0 && $wantAdmin === 1) {
            if (!$perm['can_promote']) jsonResponse(['error' => 'Unban this user before making them an admin.'], 403);
            promoteToAdmin($db, (int)$t['id']);                        // paid sub stops renewing, Elite while admin
            jsonResponse(['success' => true, 'message' => 'User promoted to admin. Their subscription was canceled and they now have Elite.']);
        }

        if ($wantAdmin === 1) {
            // Still an admin: plan is always Elite, nothing else to change
            jsonResponse(['success' => true, 'message' => 'No changes (admins always have Elite).']);
        }

        // Regular user: plan change. Plans given by an admin are free gifts:
        // no payment, 30 days, no auto-renew, back to Free afterwards.
        if (!isset(PLAN_AI_LIMITS[$plan])) jsonResponse(['error' => 'Invalid plan.'], 400);
        if ($plan === $t['subscription_plan']) {
            jsonResponse(['success' => true, 'message' => 'No changes.']);
        }
        if ($plan === 'free') {
            $db->prepare("UPDATE users SET subscription_plan = 'free', subscription_expires = NULL, subscription_billing = NULL,
                          subscription_canceled = 0, ai_messages_limit = 0, ai_messages_used = 0 WHERE id = ?")
               ->execute([$t['id']]);
            jsonResponse(['success' => true, 'message' => 'User moved to the Free plan. Their subscription will not renew.']);
        }
        $expires = (new DateTime())->modify('+30 days')->format('Y-m-d H:i:s');
        $db->prepare('UPDATE users SET subscription_plan = ?, subscription_expires = ?, subscription_billing = NULL,
                      subscription_canceled = 0, ai_messages_limit = ?, ai_messages_used = 0 WHERE id = ?')
           ->execute([$plan, $expires, PLAN_AI_LIMITS[$plan], $t['id']]);
        jsonResponse(['success' => true, 'message' => 'Plan given for 30 days (free of charge, no auto-renew).']);
        break;

    // ── Ban / unban ──────────────────────────────────
    case 'ban_user':
    case 'unban_user':
        if ($method !== 'POST') jsonResponse(['error' => 'POST required'], 405);
        $data = getJsonInput();
        requireAdminPassword($me, $data);
        $t = loadTarget($db, (int)($data['user_id'] ?? 0));

        if ($action === 'ban_user') {
            if (isMasterAdminEmail($t['email']))  jsonResponse(['error' => 'The admin master can never be banned.'], 403);
            if ((int)$t['id'] === (int)$me['id'])  jsonResponse(['error' => 'You cannot ban yourself.'], 403);
            if ((int)$t['is_admin'] === 1)          jsonResponse(['error' => 'Admins cannot be banned. Remove their admin rights first.'], 403);
            if ((int)$t['is_banned'] === 1)         jsonResponse(['error' => 'This user is already banned.'], 400);
            // Banned: can't log in, subscription stops renewing (no refund — see Terms)
            $db->prepare('UPDATE users SET is_banned = 1, banned_at = NOW(), subscription_canceled = 1 WHERE id = ?')
               ->execute([$t['id']]);
            jsonResponse(['success' => true, 'message' => 'User banned. Their subscription will not renew.']);
        }

        if ((int)$t['is_banned'] === 0) jsonResponse(['error' => 'This user is not banned.'], 400);
        $db->prepare('UPDATE users SET is_banned = 0, banned_at = NULL WHERE id = ?')->execute([$t['id']]);
        jsonResponse(['success' => true, 'message' => 'User unbanned. Their subscription stays canceled; they can buy a new one.']);
        break;

    // ── Delete account ───────────────────────────────
    case 'delete_user':
        if ($method !== 'POST') jsonResponse(['error' => 'POST required'], 405);
        $data = getJsonInput();
        requireAdminPassword($me, $data);
        $t = loadTarget($db, (int)($data['user_id'] ?? 0));

        if (isMasterAdminEmail($t['email']))  jsonResponse(['error' => 'The admin master can never be deleted.'], 403);
        if ((int)$t['id'] === (int)$me['id'])  jsonResponse(['error' => 'You cannot delete your own account from the admin panel.'], 403);
        if ((int)$t['is_admin'] === 1)          jsonResponse(['error' => 'Admins cannot be deleted. Remove their admin rights first.'], 403);

        deleteUserAccount($db, (int)$t['id']); // cancels subscription, keeps payments (revenue unchanged)
        jsonResponse(['success' => true, 'message' => 'Account deleted. Their subscription was canceled; revenue history is kept.']);
        break;

    default:
        jsonResponse(['error' => 'Unknown action'], 400);
}
