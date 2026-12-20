<?php
// ═══════════════════════════════════════════════════════
// FitTrack — Subscriptions API
//   POST subscribe.php                 buy a plan   { plan, billing, accept_immediate_start: true }
// FitTrack is a school project: no real money is charged, the "payment" is only recorded.
//   POST subscribe.php?action=cancel   stop auto-renew (plan stays until expiry)
//   POST subscribe.php?action=resume   turn auto-renew back on (before expiry)
// Prices are decided here on the server — never trusted from the browser.
// ═══════════════════════════════════════════════════════
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../demo_reset.php'; // nightly demo reset (only when DEMO_MODE is on)
require_once __DIR__ . '/../subscription.php';
setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'POST required'], 405);
}

$userId = requireAuth();
$db     = getDB();
$data   = getJsonInput();
$action = $_GET['action'] ?? '';

processSubscription($db, $userId);

function currentUser(PDO $db, int $userId): array {
    $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    return $stmt->fetch();
}

// ── Cancel: no more renewals, keep the plan until it expires ──
if ($action === 'cancel') {
    $u = currentUser($db, $userId);
    if ((int)$u['is_admin'] === 1) jsonResponse(['error' => 'Admins have Elite while they are admin; there is nothing to cancel.'], 400);
    if ($u['subscription_plan'] === 'free') jsonResponse(['error' => 'You have no active subscription.'], 400);
    $db->prepare('UPDATE users SET subscription_canceled = 1 WHERE id = ?')->execute([$userId]);
    jsonResponse(['success' => true, 'user' => userPayload(currentUser($db, $userId))]);
}

// ── Resume: undo a cancel while the plan is still active ──
if ($action === 'resume') {
    $u = currentUser($db, $userId);
    if ($u['subscription_plan'] === 'free' || !$u['subscription_billing']) {
        jsonResponse(['error' => 'There is no paid subscription to resume.'], 400);
    }
    $db->prepare('UPDATE users SET subscription_canceled = 0 WHERE id = ?')->execute([$userId]);
    jsonResponse(['success' => true, 'user' => userPayload(currentUser($db, $userId))]);
}

if ($action !== '') jsonResponse(['error' => 'Unknown action'], 400);

// ── Purchase ──────────────────────────────────────────
$plan    = $data['plan'] ?? '';
$billing = $data['billing'] ?? 'monthly';

if (!isset(PLAN_PRICES[$plan]))                 jsonResponse(['error' => 'Invalid plan'], 400);
if (!in_array($billing, ['monthly', 'yearly'], true)) jsonResponse(['error' => 'Invalid billing cycle'], 400);
// Terms §4.4: the user must agree that the subscription starts immediately and that
// they lose the right to cancel for a refund. Without that agreement nothing is bought.
if (($data['accept_immediate_start'] ?? false) !== true) {
    jsonResponse(['error' => 'Please confirm that your subscription starts immediately and that you lose the right to cancel for a refund.', 'field' => 'accept_immediate_start'], 400);
}

$amount = planPrice($plan, $billing);
$start  = new DateTime();
$end    = addBillingPeriod($start, $billing);
$startStr = $start->format('Y-m-d H:i:s');
$endStr   = $end->format('Y-m-d H:i:s');

try {
    $db->beginTransaction();
    $stmt = $db->prepare('SELECT * FROM users WHERE id = ? FOR UPDATE');
    $stmt->execute([$userId]);
    $u = $stmt->fetch();

    if ((int)$u['is_admin'] === 1) {
        $db->rollBack();
        jsonResponse(['error' => 'Admins already have Elite while they are admin.'], 400);
    }

    // Double-click guard: the same plan was bought in the last 30 seconds → don't charge again
    $dup = $db->prepare("SELECT id FROM payments WHERE user_id = ? AND plan = ? AND billing_cycle = ? AND type = 'purchase'
                         AND created_at >= (NOW() - INTERVAL 30 SECOND) LIMIT 1");
    $dup->execute([$userId, $plan, $billing]);
    if ($dup->fetch()) {
        $db->commit();
        jsonResponse(['success' => true, 'duplicate' => true, 'user' => userPayload(currentUser($db, $userId)),
                      'subscription' => userPayload(currentUser($db, $userId))['subscription']]);
    }

    $db->prepare("INSERT INTO payments (user_id, amount, plan, billing_cycle, type, period_start, period_end, created_at, immediate_start_accepted_at)
                  VALUES (?, ?, ?, ?, 'purchase', ?, ?, ?, ?)")
       ->execute([$userId, $amount, $plan, $billing, $startStr, $endStr, $startStr, $startStr]);

    // A new purchase replaces the current plan and starts a new period (no refunds — see Terms)
    $db->prepare('UPDATE users SET subscription_plan = ?, subscription_expires = ?, subscription_billing = ?,
                  subscription_canceled = 0, ai_messages_limit = ?, ai_messages_used = 0 WHERE id = ?')
       ->execute([$plan, $endStr, $billing, PLAN_AI_LIMITS[$plan], $userId]);

    $db->commit();
} catch (PDOException $e) {
    if ($db->inTransaction()) $db->rollBack();
    if ($e->getCode() === '23000') { // same user, same second: already charged
        $p = userPayload(currentUser($db, $userId));
        jsonResponse(['success' => true, 'duplicate' => true, 'user' => $p, 'subscription' => $p['subscription']]);
    }
    error_log('subscribe: ' . $e->getMessage());
    jsonResponse(['error' => 'Failed to process subscription. Please try again.'], 500);
}

$payload = userPayload(currentUser($db, $userId));
jsonResponse([
    'success'      => true,
    'amount'       => $amount,
    'user'         => $payload,
    'subscription' => $payload['subscription'],
]);
