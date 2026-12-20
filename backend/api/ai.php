<?php
// ═══════════════════════════════════════════════════════
// FitTrack — AI Chat Proxy (NVIDIA NIM Models)
// ═══════════════════════════════════════════════════════
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../demo_reset.php'; // nightly demo reset (only when DEMO_MODE is on)
setCorsHeaders();

// AI_ENABLED = false in config.php: the AI Trainer is switched off, nothing is ever sent to NVIDIA
if (!aiEnabled()) {
    jsonResponse(['error' => 'The AI Trainer is turned off on this site.', 'ai_disabled' => true], 403);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'POST required'], 405);
}

require_once __DIR__ . '/../subscription.php';

// Must be logged in (and not banned); the user id always comes from the session
$userId = requireAuth();
$data = getJsonInput();
$messages   = $data['messages'] ?? [];
$maxTokens  = (int) ($data['max_tokens'] ?? 1024);
$temp       = (float) ($data['temperature'] ?? 0.6);
$topP       = (float) ($data['top_p'] ?? 0.7);

if (empty($messages)) {
    jsonResponse(['error' => 'Messages array is required'], 400);
}

// ── Resolve user & check limits ───────────────────────
processSubscription(getDB(), $userId); // an expired plan must not keep its AI messages
$userRow = null;
$used = 0;
$limit = 50;
$isAdmin = false;

if (!empty($userId)) {
    try {
        $db = getDB();
        $stmt = $db->prepare('SELECT id, dob, body_metrics, subscription_plan, ai_messages_used, ai_messages_limit, is_admin, ai_consent_at FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $userRow = $stmt->fetch();

        if ($userRow) {
            // Nothing is sent to NVIDIA until the user has agreed to the AI Trainer notice
            if (empty($userRow['ai_consent_at'])) {
                jsonResponse(['error' => 'Please read and accept the AI Trainer notice before sending a message.', 'needs_consent' => true], 403);
            }

            $isAdmin = (bool) $userRow['is_admin'];
            $used    = (int) $userRow['ai_messages_used'];
            $limit   = (int) $userRow['ai_messages_limit'];

            if (!$isAdmin && $used >= $limit) {
                jsonResponse([
                    'error' => 'You have used all your AI messages for this month.',
                    'ai_usage' => [
                        'used'      => $used,
                        'limit'     => $limit,
                        'remaining' => 0
                    ]
                ], 429);
            }

            // ── Inject live body metrics from DB into system prompt ──
            if (!empty($userRow['body_metrics'])) {
                $bm = json_decode($userRow['body_metrics'], true);
                if ($bm && (!empty($bm['weight']) || !empty($bm['height']) || !empty($bm['goal']))) {
                    // Data minimisation: only the age is sent — no name, no date of birth
                    $ageStr = 'Unknown';
                    if (!empty($userRow['dob'])) {
                        try {
                            $ageStr = (new DateTime())->diff(new DateTime($userRow['dob']))->y . ' years old';
                        } catch (Exception $ex) {}
                    }

                    $wStr = !empty($bm['weight']) ? $bm['weight'] . ' ' . ($bm['weightUnit'] ?? 'kg') : 'Not set';
                    $hStr = !empty($bm['height']) ? $bm['height'] . ' ' . ($bm['heightUnit'] ?? 'cm') : 'Not set';
                    $gStr = !empty($bm['gender']) ? ucfirst($bm['gender']) : 'Not set';
                    $goalStr = !empty($bm['goal']) ? str_replace('_', ' ', $bm['goal']) : 'Not set';
                    $actStr = !empty($bm['activity']) ? ucfirst($bm['activity']) : 'Not set';
                    $bfStr = !empty($bm['bodyfat']) ? $bm['bodyfat'] . '%' : 'Not set';

                    $metricsDirective = "\n\nCRITICAL USER STATS FROM PROFILE SETTINGS (DO NOT ASK FOR THESE! THEY ARE ALREADY GIVEN):"
                        . "\n- Age: " . $ageStr
                        . "\n- Current Weight: " . $wStr
                        . "\n- Height: " . $hStr
                        . "\n- Gender: " . $gStr
                        . "\n- Primary Fitness Goal: " . $goalStr
                        . "\n- Activity Level: " . $actStr
                        . "\n- Body Fat: " . $bfStr
                        . "\nSTRICT RULE: The user has ALREADY entered their height, weight, age, and goal in their profile settings. DO NOT ask the user for their weight, height, age, or fitness goal! IMMEDIATELY use their exact stats above in your workout recommendations, calorie estimates, and advice.";

                    $systemFound = false;
                    foreach ($messages as &$m) {
                        if (($m['role'] ?? '') === 'system') {
                            $m['content'] .= $metricsDirective;
                            $systemFound = true;
                            break;
                        }
                    }
                    unset($m);
                    if (!$systemFound) {
                        array_unshift($messages, ['role' => 'system', 'content' => $metricsDirective]);
                    }
                }
            }
        }
    } catch (PDOException $e) {
        // Without the database, consent and limits cannot be checked: send nothing
        jsonResponse(['error' => 'The AI Trainer is unavailable right now. Please try again later.'], 503);
    }
}

// ── Model candidate list with automatic fallback ─────
$requestedModel = $data['model'] ?? null;
$invalidModels = [
    'nvidia/llama-3.1-nemotron-70b-instruct',
    'deepseek-ai/deepseek-v4-pro',
    'meta/llama-3.3-70b-instruct'
];

if ($requestedModel && in_array($requestedModel, $invalidModels, true)) {
    $requestedModel = null;
}

$primaryModel = defined('NVIDIA_MODEL') ? NVIDIA_MODEL : 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning';

$modelsToTry = array_values(array_unique(array_filter([
    $requestedModel,
    $primaryModel,
    'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning',
    'nvidia/nemotron-3.5-lightning-30b-a3b'
])));

$successData = null;
$lastError = 'AI service unavailable';
$lastHttpCode = 502;

foreach ($modelsToTry as $candidateModel) {
    $payload = json_encode([
        'model'       => $candidateModel,
        'max_tokens'  => $maxTokens,
        'temperature' => $temp,
        'top_p'       => $topP,
        'messages'    => $messages,
    ]);

    $ch = curl_init(NVIDIA_API_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 35,
        CURLOPT_SSL_VERIFYPEER => true,   // health data: always check NVIDIA's certificate
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . NVIDIA_API_KEY,
        ],
    ]);

    $response  = curl_exec($ch);
    $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($curlError) {
        $lastError = 'Connection failed: ' . $curlError;
        $lastHttpCode = 502;
        continue;
    }

    if ($httpCode === 200 && !empty($response)) {
        $decoded = json_decode($response, true);
        if (!empty($decoded['choices'][0]['message']['content'])) {
            $content = $decoded['choices'][0]['message']['content'];

            // Clean up internal reasoning tags or thinking process prefixes if present
            $content = preg_replace('/<think>[\s\S]*?<\/think>/i', '', $content);
            if (preg_match('/^Here\'s a thinking process:[\s\S]*?\n\n/i', $content, $m)) {
                $content = preg_replace('/^Here\'s a thinking process:[\s\S]*?\n\n/i', '', $content);
            }
            $decoded['choices'][0]['message']['content'] = trim($content);

            $successData = $decoded;
            break;
        }
    }

    // Capture error message from response if available
    if (!empty($response)) {
        $errJson = json_decode($response, true);
        $lastError = $errJson['error']['message'] ?? $errJson['detail'] ?? $errJson['message'] ?? 'HTTP ' . $httpCode;
        $lastHttpCode = $httpCode ?: 502;
    }
}

if (!$successData) {
    jsonResponse(['error' => 'AI error: ' . $lastError], $lastHttpCode);
}

// ── On successful response: increment user usage in DB ──
$newUsed = $used;
if ($userRow && !$isAdmin) {
    $newUsed = $used + 1;
    try {
        $db = getDB();
        $db->prepare('UPDATE users SET ai_messages_used = ? WHERE id = ?')
           ->execute([$newUsed, $userRow['id']]);
    } catch (Exception $e) {
        // Continue even if logging fails
    }
} elseif ($isAdmin) {
    $limit = 999999;
    $newUsed = 0;
}

$remaining = $isAdmin ? 999999 : max(0, $limit - $newUsed);

$successData['ai_usage'] = [
    'used'      => $newUsed,
    'limit'     => $limit,
    'remaining' => $remaining
];

jsonResponse($successData);
