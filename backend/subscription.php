<?php
// ═══════════════════════════════════════════════════════
// FitTrack — Subscription & account rules (shared by the API files)
//
// There is no cron job on the server, so renewals/expiry are checked
// "lazily" whenever they matter: on login, when the current user is loaded
// (auth.php?action=me) and when the admin dashboard / user list loads.
//
// Rules
//  * A paid subscription renews automatically at its expiry date, one
//    payment row per period, until it is canceled.
//  * Canceled: the user keeps the plan until the expiry date, then → free.
//  * Plans given by an admin (no billing cycle) never renew → free at expiry.
//  * Admins always have Elite, never pay, never renew.
//  * Banned users are never charged again; they drop to free at expiry.
//  * Never double-charge: every check runs in a transaction that locks the
//    user row, and payments has a UNIQUE (user_id, period_start) key.
// ═══════════════════════════════════════════════════════

require_once __DIR__ . '/config.php';

// Prices in EUR. Yearly = 10 × monthly ("2 months free"), same as pricing.html.
const PLAN_PRICES = [
    'starter' => ['monthly' => 14.99, 'yearly' => 149.90],
    'pro'     => ['monthly' => 29.99, 'yearly' => 299.90],
    'elite'   => ['monthly' => 49.99, 'yearly' => 499.90],
];
const PLAN_AI_LIMITS = ['free' => 0, 'starter' => 15, 'pro' => 50, 'elite' => 999999];
const MAX_RENEWALS_PER_CHECK = 240; // safety cap (20 years of monthly renewals)

const MIN_AGE = 16; // minimum age to have an account (Terms §3, Privacy §10)

/**
 * Check a date of birth (YYYY-MM-DD). Returns null when it is fine,
 * otherwise an error message for the user.
 */
function birthDateError($dob): ?string {
    $dob = (string) $dob;
    $d = DateTime::createFromFormat('!Y-m-d', $dob);
    if (!$d || $d->format('Y-m-d') !== $dob) return 'Please enter a valid date of birth.';
    $today = new DateTime('today');
    if ($d > $today) return 'The date of birth cannot be in the future.';
    if ($d < new DateTime('1900-01-01')) return 'Please enter a valid date of birth.';
    if ($d->diff($today)->y < MIN_AGE) return 'You must be at least ' . MIN_AGE . ' years old to use FitTrack.';
    return null;
}

function isMasterAdminEmail(?string $email): bool {
    return $email !== null && strcasecmp(trim($email), ADMIN_EMAIL) === 0;
}

function planPrice(string $plan, string $billing): ?float {
    return PLAN_PRICES[$plan][$billing] ?? null;
}

/** End of a billing period that starts at $start. */
function addBillingPeriod(DateTime $start, string $billing): DateTime {
    $end = clone $start;
    $end->modify($billing === 'yearly' ? '+1 year' : '+30 days');
    return $end;
}

/** Monthly value of a price (yearly / 12) — used for MRR. */
function monthlyValue(string $plan, string $billing): float {
    $p = planPrice($plan, $billing) ?? 0;
    return $billing === 'yearly' ? $p / 12 : $p;
}

/**
 * Bring one user's subscription up to date (renew / expire).
 * Safe to call as often as you like: it only acts when the expiry date has passed.
 */
function processSubscription(PDO $db, int $userId): void {
    $ownTx = !$db->inTransaction();
    if ($ownTx) $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT * FROM users WHERE id = ? FOR UPDATE');
        $stmt->execute([$userId]);
        $u = $stmt->fetch();
        if (!$u) { if ($ownTx) $db->commit(); return; }

        // Admins: always Elite, no expiry, no billing
        if ((int)$u['is_admin'] === 1) {
            if ($u['subscription_plan'] !== 'elite' || $u['subscription_expires'] !== null
                || $u['subscription_billing'] !== null || (int)$u['subscription_canceled'] !== 0
                || (int)$u['ai_messages_limit'] !== PLAN_AI_LIMITS['elite']) {
                $db->prepare("UPDATE users SET subscription_plan = 'elite', subscription_expires = NULL,
                              subscription_billing = NULL, subscription_canceled = 0, ai_messages_limit = ?
                              WHERE id = ?")->execute([PLAN_AI_LIMITS['elite'], $userId]);
            }
            if ($ownTx) $db->commit();
            return;
        }

        if ($u['subscription_plan'] === 'free' || !$u['subscription_expires']) {
            if ($ownTx) $db->commit();
            return;
        }

        $now     = new DateTime();
        $expires = new DateTime($u['subscription_expires']);
        if ($expires > $now) { if ($ownTx) $db->commit(); return; } // still active

        $canRenew = (int)$u['subscription_canceled'] === 0
                 && (int)$u['is_banned'] === 0
                 && in_array($u['subscription_billing'], ['monthly', 'yearly'], true)
                 && planPrice($u['subscription_plan'], $u['subscription_billing']) !== null;

        if (!$canRenew) {
            // Canceled / banned / admin-given plan → back to free at the expiry date
            $db->prepare("UPDATE users SET subscription_plan = 'free', subscription_expires = NULL,
                          subscription_billing = NULL, subscription_canceled = 0,
                          ai_messages_limit = 0, ai_messages_used = 0 WHERE id = ?")->execute([$userId]);
            if ($ownTx) $db->commit();
            return;
        }

        // Renew: one payment per missed period, each period starting where the last one ended
        $plan    = $u['subscription_plan'];
        $billing = $u['subscription_billing'];
        $amount  = planPrice($plan, $billing);
        $ins = $db->prepare("INSERT INTO payments (user_id, amount, plan, billing_cycle, type, period_start, period_end, created_at)
                             VALUES (?, ?, ?, ?, 'renewal', ?, ?, ?)");
        $periodStart = $expires;
        $n = 0;
        while ($periodStart <= $now && $n < MAX_RENEWALS_PER_CHECK) {
            $periodEnd = addBillingPeriod($periodStart, $billing);
            $startStr  = $periodStart->format('Y-m-d H:i:s');
            // created_at = the day the renewal was due, so monthly revenue lands in the right month
            $ins->execute([$userId, $amount, $plan, $billing, $startStr, $periodEnd->format('Y-m-d H:i:s'), $startStr]);
            $periodStart = $periodEnd;
            $n++;
        }
        $db->prepare('UPDATE users SET subscription_expires = ?, ai_messages_used = 0, ai_messages_limit = ? WHERE id = ?')
           ->execute([$periodStart->format('Y-m-d H:i:s'), PLAN_AI_LIMITS[$plan], $userId]);

        if ($ownTx) $db->commit();
    } catch (PDOException $e) {
        if ($ownTx && $db->inTransaction()) $db->rollBack();
        // 23000 = duplicate key: another request already renewed this period → nothing to do
        if ($e->getCode() !== '23000') error_log('processSubscription(' . $userId . '): ' . $e->getMessage());
    }
}

/** Check every user whose subscription needs attention (used by the admin dashboard). */
function processAllSubscriptions(PDO $db): void {
    $ids = $db->query("SELECT id FROM users
                       WHERE (subscription_plan <> 'free' AND subscription_expires IS NOT NULL AND subscription_expires <= NOW())
                          OR (is_admin = 1 AND (subscription_plan <> 'elite' OR subscription_expires IS NOT NULL OR subscription_billing IS NOT NULL))")
              ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) processSubscription($db, (int)$id);
}

/** Make a user admin: paid subscription stops (no more renewals), Elite while admin. */
function promoteToAdmin(PDO $db, int $userId): void {
    $db->prepare("UPDATE users SET is_admin = 1, subscription_plan = 'elite', subscription_expires = NULL,
                  subscription_billing = NULL, subscription_canceled = 0,
                  ai_messages_limit = ?, ai_messages_used = 0 WHERE id = ?")
       ->execute([PLAN_AI_LIMITS['elite'], $userId]);
}

/** Remove admin: back to the free plan. */
function demoteFromAdmin(PDO $db, int $userId): void {
    $db->prepare("UPDATE users SET is_admin = 0, subscription_plan = 'free', subscription_expires = NULL,
                  subscription_billing = NULL, subscription_canceled = 0,
                  ai_messages_limit = 0, ai_messages_used = 0 WHERE id = ?")
       ->execute([$userId]);
}

/**
 * Delete an account. Its subscription is canceled first (so it can never renew);
 * its payments stay in the payments table (user_id becomes NULL) so revenue is unchanged.
 * Everything else the user owned is removed by ON DELETE CASCADE.
 */
function deleteUserAccount(PDO $db, int $userId): void {
    $ownTx = !$db->inTransaction();
    if ($ownTx) $db->beginTransaction();
    try {
        $db->prepare('UPDATE users SET subscription_canceled = 1, subscription_billing = NULL WHERE id = ?')->execute([$userId]);
        $db->prepare('UPDATE payments SET user_id = NULL WHERE user_id = ?')->execute([$userId]);
        $db->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        if ($ownTx) $db->commit();
    } catch (Throwable $e) {
        if ($ownTx && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** The user object the frontend stores (login + me). */
function userPayload(array $u): array {
    return [
        'id'        => (int) $u['id'],
        'firstname' => $u['firstname'],
        'lastname'  => $u['lastname'],
        'email'     => $u['email'],
        'country'   => $u['country'],
        'dob'       => $u['dob'],
        'joinedAt'  => $u['joined_at'],
        'subscription' => [
            'plan'            => $u['subscription_plan'],
            'expiresAt'       => $u['subscription_expires'],
            'billing'         => $u['subscription_billing'] ?? null,
            'autoRenew'       => !empty($u['subscription_billing']) && (int)$u['subscription_canceled'] === 0 && (int)$u['is_admin'] === 0,
            'aiMessagesUsed'  => (int) $u['ai_messages_used'],
            'aiMessagesLimit' => (int) $u['ai_messages_limit'],
        ],
        'subscriptionCanceled' => (bool) $u['subscription_canceled'],
        'is_admin'  => (bool) $u['is_admin'],
        'is_master' => isMasterAdminEmail($u['email']),
        'termsAcceptedAt' => $u['terms_accepted_at'] ?? null,
        'aiConsentAt'     => $u['ai_consent_at'] ?? null,
        'goalWeight' => isset($u['goal_weight']) && $u['goal_weight'] !== null ? (float) $u['goal_weight'] : null,
        'metrics'   => !empty($u['body_metrics']) ? json_decode($u['body_metrics'], true) : null,
    ];
}
