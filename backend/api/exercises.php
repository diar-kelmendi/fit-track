<?php
// ═══════════════════════════════════════════════════════
// FitTrack — Exercises API
// ═══════════════════════════════════════════════════════
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../demo_reset.php'; // nightly demo reset (only when DEMO_MODE is on)
setCorsHeaders();

$userId = requireAuth();
$method = $_SERVER['REQUEST_METHOD'];
$db = getDB();

switch ($method) {

    // ── GET user's custom/saved exercises ─────────────
    case 'GET':
        $stmt = $db->prepare('SELECT * FROM user_exercises WHERE user_id = ? ORDER BY created_at DESC');
        $stmt->execute([$userId]);
        $exercises = $stmt->fetchAll();

        foreach ($exercises as &$ex) {
            $ex['id']          = (int) $ex['id'];
            $ex['user_id']     = (int) $ex['user_id'];
            $ex['exercise_id'] = $ex['exercise_id'] ? (int) $ex['exercise_id'] : null;
            $ex['is_custom']   = (bool) $ex['is_custom'];
            $ex['sets']        = $ex['sets'] ? (int) $ex['sets'] : null;
            if ($ex['steps']) {
                $ex['steps'] = json_decode($ex['steps'], true);
            }
        }

        jsonResponse(['exercises' => $exercises]);
        break;

    // ── POST save a custom exercise ──────────────────
    case 'POST':
        $data = getJsonInput();

        $exerciseId = $data['exercise_id'] ?? null;
        $isCustom   = (bool) ($data['is_custom'] ?? false);
        $name       = trim($data['name']       ?? '');
        $category   = trim($data['category']   ?? '');
        $difficulty = trim($data['difficulty'] ?? '');
        $sets       = $data['sets']  ?? null;
        $reps       = $data['reps']  ?? null;
        $rest       = $data['rest']  ?? null;
        $muscles    = $data['muscles'] ?? null;
        $desc       = $data['description'] ?? null;
        $steps      = isset($data['steps']) ? json_encode($data['steps']) : null;

        if ($isCustom && !$name) {
            jsonResponse(['error' => 'Exercise name is required for custom exercises'], 400);
        }

        $stmt = $db->prepare('INSERT INTO user_exercises (user_id, exercise_id, is_custom, name, category, difficulty, sets, reps, rest, muscles, description, steps) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $exerciseId, (int) $isCustom, $name ?: null, $category ?: null, $difficulty ?: null, $sets, $reps, $rest, $muscles, $desc, $steps]);

        jsonResponse(['success' => true, 'id' => (int) $db->lastInsertId()], 201);
        break;

    // ── DELETE remove a saved exercise ────────────────
    case 'DELETE':
        $id = (int) ($_GET['id'] ?? 0);
        if (!$id) jsonResponse(['error' => 'Exercise ID required'], 400);

        $stmt = $db->prepare('DELETE FROM user_exercises WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);

        jsonResponse(['success' => true]);
        break;

    default:
        jsonResponse(['error' => 'Method not allowed'], 405);
}
