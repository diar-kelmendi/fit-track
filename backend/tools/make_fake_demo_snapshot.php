<?php
// ═══════════════════════════════════════════════════════
// FitTrack — build a demo snapshot from MADE-UP data only (for public / teacher copies)
//
// CLI only:  php backend/tools/make_fake_demo_snapshot.php [output file]
// Default output: backend/demo/demo-snapshot.sql
//
// Nothing comes from the real database: every name is "Demo ...", every email is
// @example.com (a domain reserved for examples, no real mailbox), dates are relative to today.
// Two accounts can log in, each with a NEW random password printed ONCE below
// (it is not stored anywhere; only its bcrypt hash goes into the snapshot):
//   demo-admin@example.com      demo admin  (set ADMIN_EMAIL to this: it is then the protected "admin master")
//   demo-customer@example.com   demo customer (Pro plan, payments, progress, goals, body metrics)
// The other demo users get an unusable random password (nobody can log in as them).
//
// Same kinds of data as a real site: an admin, paying users on every plan and both billing
// cycles (purchases + renewals), a free user, progress entries, goals and one admin exercise.
// ═══════════════════════════════════════════════════════
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../subscription.php';   // PLAN_PRICES, PLAN_AI_LIMITS, addBillingPeriod()

const ADMIN_LOGIN    = 'demo-admin@example.com';
const CUSTOMER_LOGIN = 'demo-customer@example.com';
const MUSCLE_IMAGE   = 'uploads/exercises/ex_automuscle_c203e31c50283451.png'; // generated triceps diagram

$out = $argv[1] ?? __DIR__ . '/../demo/demo-snapshot.sql';
$now = new DateTime();
$fmt = fn(DateTime $d) => $d->format('Y-m-d H:i:s');
$ago = fn(string $mod) => (clone $now)->modify($mod);

/** A strong random password: 20 characters, upper + lower + digits + symbols, no look-alikes. */
function strongPassword(): string {
    $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnpqrstuvwxyz', '23456789', '!#%+=?@*-'];
    $all = implode('', $sets);
    $chars = array_map(fn($s) => $s[random_int(0, strlen($s) - 1)], $sets);   // one of each kind
    while (count($chars) < 20) $chars[] = $all[random_int(0, strlen($all) - 1)];
    for ($i = count($chars) - 1; $i > 0; $i--) { $j = random_int(0, $i); [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]]; }
    return implode('', $chars);
}
/** SQL literal (values here are our own made-up text). */
function lit($v): string {
    if ($v === null) return 'NULL';
    if (is_bool($v)) return $v ? '1' : '0';
    if (is_int($v) || is_float($v)) return (string) $v;
    return "'" . strtr((string) $v, ["\\" => "\\\\", "'" => "\\'", "\0" => "\\0", "\n" => "\\n", "\r" => "\\r"]) . "'";
}
function insertLine(string $table, array $rows): string {
    $cols = array_keys($rows[0]);
    $vals = array_map(fn($r) => '(' . implode(', ', array_map('lit', array_values($r))) . ')', $rows);
    return "INSERT INTO `$table` (`" . implode('`, `', $cols) . '`) VALUES ' . implode(', ', $vals);
}

$adminPass    = strongPassword();
$customerPass = strongPassword();
$unusable     = fn() => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);

// ── Users ─────────────────────────────────────────────
// [id, first, last, dob, country, email, plan, billing, joined (days ago), canceled, ai used]
$people = [
    [2,  'Demo', 'Customer', '1998-04-12', 'Kosovo',  CUSTOMER_LOGIN,          'pro',     'monthly', 105, 0, 4],
    [3,  'Demo', 'User 1',   '1995-09-03', 'Albania', 'demo.user1@example.com', 'starter', 'monthly', 110, 0, 6],
    [4,  'Demo', 'User 2',   '1992-01-21', 'Germany', 'demo.user2@example.com', 'pro',     'yearly',  200, 0, 22],
    [5,  'Demo', 'User 3',   '2000-06-30', 'Italy',   'demo.user3@example.com', 'elite',   'yearly',  150, 0, 84],
    [6,  'Demo', 'User 4',   '1997-11-08', 'Austria', 'demo.user4@example.com', 'starter', 'yearly',  100, 0, 5],
    [7,  'Demo', 'User 5',   '1994-03-17', 'Sweden',  'demo.user5@example.com', 'elite',   'monthly',  80, 0, 45],
    [8,  'Demo', 'User 6',   '2001-08-25', 'France',  'demo.user6@example.com', 'pro',     'monthly',  40, 1, 12],
    [9,  'Demo', 'User 7',   '1999-12-02', 'Spain',   'demo.user7@example.com', 'starter', 'monthly',  25, 0, 3],
    [10, 'Demo', 'User 8',   '1993-05-14', 'Croatia', 'demo.user8@example.com', 'elite',   'yearly',   60, 0, 112],
    [11, 'Demo', 'User 9',   '2003-02-09', 'Norway',  'demo.user9@example.com', 'free',    null,       15, 0, 0],
];

$users = [[
    'id' => 1, 'firstname' => 'Demo', 'lastname' => 'Admin', 'dob' => '1990-01-01', 'country' => 'Kosovo',
    'email' => ADMIN_LOGIN, 'password_hash' => password_hash($adminPass, PASSWORD_DEFAULT),
    'subscription_plan' => 'elite', 'subscription_expires' => null, 'subscription_billing' => null,
    'ai_messages_used' => 0, 'ai_messages_limit' => PLAN_AI_LIMITS['elite'], 'is_admin' => 1,
    'body_metrics' => null, 'subscription_canceled' => 0, 'joined_at' => $fmt($ago('-200 days')),
    'terms_accepted_at' => $fmt($ago('-200 days')), 'is_banned' => 0, 'banned_at' => null,
    'goal_weight' => 75.0, 'ai_consent_at' => $fmt($ago('-200 days')), 'session_version' => 0,
]];
$payments = [];
foreach ($people as [$id, $first, $last, $dob, $country, $email, $plan, $billing, $days, $canceled, $used]) {
    $joined  = $ago("-$days days")->setTime(random_int(8, 20), random_int(0, 59));
    $expires = null;
    if ($billing) {
        // purchase, then one renewal per period until the current period covers today
        $start = clone $joined; $type = 'purchase';
        while ($start <= $now) {
            $end = addBillingPeriod(clone $start, $billing);
            $payments[] = ['user_id' => $id, 'amount' => planPrice($plan, $billing), 'plan' => $plan,
                           'billing_cycle' => $billing, 'type' => $type, 'period_start' => $fmt($start),
                           'period_end' => $fmt($end), 'created_at' => $fmt($start),
                           'immediate_start_accepted_at' => $fmt($start)];
            $start = $end; $type = 'renewal';
        }
        $expires = $fmt($start);
    }
    $isCustomer = $email === CUSTOMER_LOGIN;
    $users[] = [
        'id' => $id, 'firstname' => $first, 'lastname' => $last, 'dob' => $dob, 'country' => $country,
        'email' => $email, 'password_hash' => $isCustomer ? password_hash($customerPass, PASSWORD_DEFAULT) : $unusable(),
        'subscription_plan' => $plan, 'subscription_expires' => $expires, 'subscription_billing' => $billing,
        'ai_messages_used' => $used, 'ai_messages_limit' => PLAN_AI_LIMITS[$plan], 'is_admin' => 0,
        'body_metrics' => $isCustomer ? json_encode(['weight' => 79.6, 'weightUnit' => 'kg', 'height' => 178,
            'heightUnit' => 'cm', 'gender' => 'male', 'activity' => 'moderate', 'goal' => 'lose_weight',
            'bodyfat' => 18.5, 'updatedAt' => $ago('-3 days')->format('c')]) : null,
        'subscription_canceled' => $canceled, 'joined_at' => $fmt($joined), 'terms_accepted_at' => $fmt($joined),
        'is_banned' => 0, 'banned_at' => null, 'goal_weight' => $isCustomer ? 76.0 : null,
        'ai_consent_at' => null, 'session_version' => 0,
    ];
}
usort($payments, fn($a, $b) => strcmp($a['created_at'], $b['created_at']));
foreach ($payments as $i => &$p) $p = ['id' => $i + 1] + $p;
unset($p);

// ── Progress entries (weight log), goals, one admin exercise ──
$progress = [];
foreach ([[42, 82.4, 'Start of the plan'], [35, 81.9, null], [28, 81.1, 'Added a cardio day'], [21, 80.8, null],
          [14, 80.2, null], [7, 79.9, 'Good week'], [1, 79.6, null]] as [$d, $w, $note]) {
    $progress[] = ['user_id' => 2, 'date' => $ago("-$d days")->format('Y-m-d'), 'weight' => $w, 'unit' => 'kg',
                   'notes' => $note, 'created_at' => $fmt($ago("-$d days"))];
}
foreach ([[14, 76.8], [7, 76.1], [2, 75.7]] as [$d, $w]) {
    $progress[] = ['user_id' => 1, 'date' => $ago("-$d days")->format('Y-m-d'), 'weight' => $w, 'unit' => 'kg',
                   'notes' => null, 'created_at' => $fmt($ago("-$d days"))];
}
foreach ($progress as $i => &$p) $p = ['id' => $i + 1] + $p;
unset($p);

$goals = [
    ['id' => 1, 'user_id' => 2, 'title' => 'Lose 5kg', 'category' => 'weight', 'unit' => 'kg', 'target' => 77,
     'start_value' => 82.4, 'current_value' => 79.6, 'notes' => 'Demo goal', 'deadline' => $ago('+60 days')->format('Y-m-d'),
     'icon' => '⚖️', 'created_at' => $fmt($ago('-42 days'))],
    ['id' => 2, 'user_id' => 2, 'title' => 'Run 5km', 'category' => 'cardio', 'unit' => 'km', 'target' => 5,
     'start_value' => 2, 'current_value' => 3.5, 'notes' => null, 'deadline' => $ago('+30 days')->format('Y-m-d'),
     'icon' => '🏃', 'created_at' => $fmt($ago('-30 days'))],
];

$adminExercises = [[
    'id' => 1, 'name' => 'Demo Cable Pushdown', 'category' => 'triceps', 'difficulty' => 'beginner', 'sets_count' => 3,
    'reps' => '12-15', 'rest' => '60s', 'muscles' => 'Triceps',
    'description' => 'A demo exercise added from the admin panel.',
    'steps' => json_encode(['Stand facing a cable machine with the bar at the top.', 'Keep your elbows at your sides.',
                            'Push the bar down until your arms are straight.', 'Return slowly and repeat.']),
    'image' => null, 'muscle_image' => MUSCLE_IMAGE, 'created_at' => $fmt($ago('-30 days')),
]];

// ── Write the snapshot (one statement per line, like make_demo_snapshot.php) ──
$tables = ['admin_exercises', 'ai_chats', 'goals', 'password_resets', 'payments', 'progress_entries', 'user_exercises', 'users'];
$lines = [
    '-- FitTrack demo snapshot with MADE-UP data only, made ' . date('Y-m-d H:i') . ' (server time).',
    '-- Restored every night when DEMO_MODE is on. No real names, emails or passwords.',
    'SET FOREIGN_KEY_CHECKS = 0',
];
foreach ($tables as $t) $lines[] = "DELETE FROM `$t`";
$lines[] = insertLine('users', $users);
$lines[] = insertLine('payments', $payments);
$lines[] = insertLine('progress_entries', $progress);
$lines[] = insertLine('goals', $goals);
$lines[] = insertLine('admin_exercises', $adminExercises);
$lines[] = 'SET FOREIGN_KEY_CHECKS = 1';

if (!is_dir(dirname($out))) mkdir(dirname($out), 0755, true);
file_put_contents($out, implode("\n", $lines) . "\n");

printf("Fake snapshot written: %d users, %d payments, %d progress entries, %d goals, %d admin exercise → %s\n",
       count($users), count($payments), count($progress), count($goals), count($adminExercises), realpath($out));
echo "\nNew demo logins (shown only now, not saved anywhere):\n";
echo '  admin     ' . ADMIN_LOGIN . "     $adminPass\n";
echo '  customer  ' . CUSTOMER_LOGIN . "  $customerPass\n";
