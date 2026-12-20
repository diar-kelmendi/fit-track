<?php
// ═══════════════════════════════════════════════════════
// FitTrack — Progress API (weight entries, per user, stored in the database)
//   GET                     all entries of the logged-in user
//   POST                    add one entry          { date, weight, unit, notes }
//   POST ?action=import     one-time import of old localStorage entries { entries: [...] }
//   DELETE ?id=N            delete one entry
//   DELETE ?all=1           delete all entries of the user
// ═══════════════════════════════════════════════════════
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../demo_reset.php'; // nightly demo reset (only when DEMO_MODE is on)
setCorsHeaders();

$userId = requireAuth();
$method = $_SERVER['REQUEST_METHOD'];
$db = getDB();

/** Validate one entry; returns [date, weight, unit, notes] or an error string. */
function cleanEntry(array $e) {
    $date = (string)($e['date'] ?? '');
    $d = DateTime::createFromFormat('Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) return 'Please choose a valid date.';
    if ($d > new DateTime('tomorrow')) return 'The date cannot be in the future.';
    if ($d < new DateTime('1900-01-01')) return 'Please choose a valid date.';

    $unit = ($e['unit'] ?? 'kg') === 'lbs' ? 'lbs' : 'kg';
    if (!isset($e['weight']) || !is_numeric($e['weight'])) return 'Weight is required.';
    $weight = round((float)$e['weight'], 1);
    [$min, $max] = $unit === 'lbs' ? [44, 880] : [20, 400];
    if ($weight < $min || $weight > $max) return "Weight must be between $min and $max $unit.";

    $notes = trim((string)($e['notes'] ?? $e['note'] ?? ''));
    if (mb_strlen($notes) > 500) $notes = mb_substr($notes, 0, 500);
    return [$date, $weight, $unit, $notes !== '' ? $notes : null];
}

switch ($method) {

    case 'GET':
        $stmt = $db->prepare('SELECT id, date, weight, unit, notes FROM progress_entries WHERE user_id = ? ORDER BY date ASC, id ASC');
        $stmt->execute([$userId]);
        $entries = $stmt->fetchAll();
        foreach ($entries as &$e) {
            $e['id']     = (int) $e['id'];
            $e['weight'] = $e['weight'] !== null ? (float) $e['weight'] : null;
        }
        jsonResponse(['entries' => $entries]);
        break;

    case 'POST':
        $data = getJsonInput();

        // One-time move of old localStorage progress into the database.
        // Entries that already exist (same date + weight) are skipped, so repeating it is harmless.
        if (($_GET['action'] ?? '') === 'import') {
            $items = is_array($data['entries'] ?? null) ? array_slice($data['entries'], 0, 2000) : [];
            $exists = $db->prepare('SELECT 1 FROM progress_entries WHERE user_id = ? AND date = ? AND ABS(weight - ?) < 0.05 AND unit = ? LIMIT 1');
            $ins    = $db->prepare('INSERT INTO progress_entries (user_id, date, weight, unit, notes) VALUES (?, ?, ?, ?, ?)');
            $added = 0; $skipped = 0;
            $db->beginTransaction();
            foreach ($items as $item) {
                $c = is_array($item) ? cleanEntry($item) : 'invalid';
                if (!is_array($c)) { $skipped++; continue; }
                $exists->execute([$userId, $c[0], $c[1], $c[2]]);
                if ($exists->fetch()) { $skipped++; continue; }
                $ins->execute([$userId, $c[0], $c[1], $c[2], $c[3]]);
                $added++;
            }
            $db->commit();
            jsonResponse(['success' => true, 'imported' => $added, 'skipped' => $skipped]);
        }

        $c = cleanEntry($data);
        if (!is_array($c)) jsonResponse(['error' => $c], 400);
        $db->prepare('INSERT INTO progress_entries (user_id, date, weight, unit, notes) VALUES (?, ?, ?, ?, ?)')
           ->execute([$userId, $c[0], $c[1], $c[2], $c[3]]);
        jsonResponse(['success' => true, 'id' => (int) $db->lastInsertId()], 201);
        break;

    case 'DELETE':
        if (!empty($_GET['all'])) {
            $db->prepare('DELETE FROM progress_entries WHERE user_id = ?')->execute([$userId]);
            jsonResponse(['success' => true]);
        }
        $id = (int) ($_GET['id'] ?? 0);
        if (!$id) jsonResponse(['error' => 'Entry ID required'], 400);
        $stmt = $db->prepare('DELETE FROM progress_entries WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        if ($stmt->rowCount() === 0) jsonResponse(['error' => 'Entry not found.'], 404);
        jsonResponse(['success' => true]);
        break;

    default:
        jsonResponse(['error' => 'Method not allowed'], 405);
}
