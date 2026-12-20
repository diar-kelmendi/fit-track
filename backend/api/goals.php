<?php
// ═══════════════════════════════════════════════════════
// FitTrack — Goals API
// ═══════════════════════════════════════════════════════
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../demo_reset.php'; // nightly demo reset (only when DEMO_MODE is on)
setCorsHeaders();

$userId = requireAuth();
$method = $_SERVER['REQUEST_METHOD'];
$db = getDB();

switch ($method) {

    // ── GET all goals for user ────────────────────────
    case 'GET':
        $stmt = $db->prepare('SELECT * FROM goals WHERE user_id = ? ORDER BY created_at DESC');
        $stmt->execute([$userId]);
        $goals = $stmt->fetchAll();

        // Convert numeric fields
        foreach ($goals as &$g) {
            $g['id']            = (int) $g['id'];
            $g['user_id']       = (int) $g['user_id'];
            $g['target']        = (float) $g['target'];
            $g['start_value']   = (float) $g['start_value'];
            $g['current_value'] = (float) $g['current_value'];
        }

        jsonResponse(['goals' => $goals]);
        break;

    // ── POST create a goal ────────────────────────────
    case 'POST':
        $data = getJsonInput();

        $title    = trim($data['title']    ?? '');
        $category = trim($data['category'] ?? '');
        $unit     = trim($data['unit']     ?? '');
        $target   = (float) ($data['target'] ?? 0);
        $current  = (float) ($data['current_value'] ?? 0);
        $startVal = isset($data['start_value']) ? (float)$data['start_value'] : $current;
        $notes    = trim($data['notes']    ?? '');
        $deadline = $data['deadline'] ?? null;
        $icon     = $data['icon']     ?? '';

        if (!$title || !$category) {
            jsonResponse(['error' => 'Title and category are required'], 400);
        }

        $stmt = $db->prepare('INSERT INTO goals (user_id, title, category, unit, target, start_value, current_value, notes, deadline, icon) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $title, $category, $unit, $target, $startVal, $current, $notes ?: null, $deadline ?: null, $icon]);

        $goalId = (int) $db->lastInsertId();

        jsonResponse([
            'success' => true,
            'goal' => [
                'id' => $goalId,
                'user_id' => $userId,
                'title' => $title,
                'category' => $category,
                'unit' => $unit,
                'target' => $target,
                'start_value' => $startVal,
                'current_value' => $current,
                'notes' => $notes,
                'deadline' => $deadline,
                'icon' => $icon,
            ]
        ], 201);
        break;

    // ── PUT update a goal ─────────────────────────────
    case 'PUT':
        $goalId = (int) ($_GET['id'] ?? 0);
        if (!$goalId) jsonResponse(['error' => 'Goal ID required'], 400);

        // Verify ownership
        $stmt = $db->prepare('SELECT id FROM goals WHERE id = ? AND user_id = ?');
        $stmt->execute([$goalId, $userId]);
        if (!$stmt->fetch()) jsonResponse(['error' => 'Goal not found'], 404);

        $data = getJsonInput();
        $fields = [];
        $params = [];

        if (isset($data['title']))         { $fields[] = 'title = ?';         $params[] = $data['title']; }
        if (isset($data['category']))      { $fields[] = 'category = ?';      $params[] = $data['category']; }
        if (isset($data['unit']))          { $fields[] = 'unit = ?';          $params[] = $data['unit']; }
        if (isset($data['target']))        { $fields[] = 'target = ?';        $params[] = (float) $data['target']; }
        if (isset($data['start_value']))   { $fields[] = 'start_value = ?';   $params[] = (float) $data['start_value']; }
        if (isset($data['current_value'])) { $fields[] = 'current_value = ?'; $params[] = (float) $data['current_value']; }
        if (isset($data['notes']))         { $fields[] = 'notes = ?';         $params[] = $data['notes']; }
        if (isset($data['deadline']))      { $fields[] = 'deadline = ?';      $params[] = $data['deadline'] ?: null; }
        if (isset($data['icon']))          { $fields[] = 'icon = ?';          $params[] = $data['icon']; }

        if (empty($fields)) jsonResponse(['error' => 'Nothing to update'], 400);

        $params[] = $goalId;
        $db->prepare('UPDATE goals SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);

        jsonResponse(['success' => true]);
        break;

    // ── DELETE a goal ─────────────────────────────────
    case 'DELETE':
        $goalId = (int) ($_GET['id'] ?? 0);
        if (!$goalId) jsonResponse(['error' => 'Goal ID required'], 400);

        $stmt = $db->prepare('DELETE FROM goals WHERE id = ? AND user_id = ?');
        $stmt->execute([$goalId, $userId]);

        jsonResponse(['success' => true]);
        break;

    default:
        jsonResponse(['error' => 'Method not allowed'], 405);
}
