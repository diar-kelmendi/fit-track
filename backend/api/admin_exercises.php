<?php
// ═══════════════════════════════════════════════════════
// FitTrack — Admin Exercises API
//   GET                anyone: list of admin-added exercises
//   POST               admin: create (no id) or update (id) — multipart/form-data
//   DELETE ?id=N       admin: delete exercise + its image files
//
// Images are saved in uploads/exercises/ :
//   image          card / demo picture       (uploaded)
//   muscle_image   muscles-worked diagram    (uploaded, or generated automatically
//                                             from the "muscles" text: ex_automuscle_*.png)
// ═══════════════════════════════════════════════════════
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../muscle_map.php';
setCorsHeaders();

const EX_CATEGORIES   = ['chest','back','shoulders','biceps','triceps','forearms','core','quads','hamstrings','glutes','calves','cardio','fullbody'];
const EX_DIFFICULTIES = ['beginner','intermediate','advanced'];
const EX_MAX_IMAGE_BYTES = 5 * 1024 * 1024; // 5 MB
const EX_IMAGE_TYPES  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
const EX_UPLOAD_REL   = 'uploads/exercises/';

$method = $_SERVER['REQUEST_METHOD'];
$db = getDB();
$uploadDir = __DIR__ . '/../../' . EX_UPLOAD_REL;

function exerciseRow(array $ex): array {
    $steps = $ex['steps'] ? json_decode($ex['steps'], true) : [];
    return [
        'id'           => (int) $ex['id'],
        'name'         => $ex['name'],
        'category'     => $ex['category'],
        'difficulty'   => $ex['difficulty'],
        'sets_count'   => (int) $ex['sets_count'],
        'reps'         => $ex['reps'],
        'rest'         => $ex['rest'],
        'muscles'      => $ex['muscles'],
        'description'  => $ex['description'],
        'steps'        => is_array($steps) ? $steps : [],
        'image'        => $ex['image'],
        'muscle_image' => $ex['muscle_image'],
        'muscle_image_auto' => isAutoMuscleImage($ex['muscle_image']),
        'created_at'   => $ex['created_at'],
    ];
}

function isAutoMuscleImage(?string $path): bool {
    return $path !== null && strpos(basename($path), 'ex_automuscle_') === 0;
}

/** Delete a file, but only if it really is inside uploads/exercises/. */
function deleteExerciseFile(?string $relPath): void {
    if (!$relPath) return;
    $dir  = realpath(__DIR__ . '/../../' . EX_UPLOAD_REL);
    $file = realpath(__DIR__ . '/../../' . $relPath);
    if ($dir && $file && is_file($file) && strpos($file, $dir . DIRECTORY_SEPARATOR) === 0) {
        @unlink($file);
    }
}

/**
 * Validate and store one uploaded image. Returns the relative path, null if no file was sent.
 * The file type is detected from the file's content (not its name or the browser's claim),
 * and the extension is chosen by us — so nothing but real images can ever be saved.
 */
function storeUploadedImage(string $field, string $prefix, string $uploadDir): ?string {
    if (!isset($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) return null;
    $f = $_FILES[$field];
    $label = $field === 'image' ? 'Card image' : 'Muscles image';

    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
        jsonResponse(['error' => "$label is too large (max 5 MB)."], 400);
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        jsonResponse(['error' => "$label could not be uploaded (error code {$f['error']}). Please try again."], 400);
    }
    if ($f['size'] > EX_MAX_IMAGE_BYTES) {
        jsonResponse(['error' => "$label is too large (max 5 MB)."], 400);
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!isset(EX_IMAGE_TYPES[$mime]) || @getimagesize($f['tmp_name']) === false) {
        jsonResponse(['error' => "$label must be a JPG, PNG, GIF or WebP image."], 400);
    }
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        jsonResponse(['error' => 'The uploads/exercises folder could not be created.'], 500);
    }
    $name = $prefix . bin2hex(random_bytes(8)) . '.' . EX_IMAGE_TYPES[$mime];
    if (!move_uploaded_file($f['tmp_name'], $uploadDir . $name)) {
        jsonResponse(['error' => "$label could not be saved on the server (check folder permissions)."], 500);
    }
    return EX_UPLOAD_REL . $name;
}

/** Generate the muscles diagram from the muscles text. Returns the relative path or null. */
function generateMuscleImage(string $muscles, string $uploadDir): ?string {
    $keys = muscleKeysFromText($muscles);
    if (!$keys) return null;
    if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);
    $name = 'ex_automuscle_' . bin2hex(random_bytes(8)) . '.png';
    return renderMuscleMap($keys, $uploadDir . $name) ? EX_UPLOAD_REL . $name : null;
}

// ── GET — anyone can see admin exercises ─────────────
if ($method === 'GET') {
    $rows = $db->query('SELECT * FROM admin_exercises ORDER BY created_at ASC, id ASC')->fetchAll();
    jsonResponse(['exercises' => array_map('exerciseRow', $rows)]);
}

// ── Everything else: admins only ─────────────────────
$userId = requireAuth();
$stmtAdmin = $db->prepare('SELECT is_admin FROM users WHERE id = ?');
$stmtAdmin->execute([$userId]);
if ((int)($stmtAdmin->fetchColumn()) !== 1) {
    jsonResponse(['error' => 'Forbidden. Admin access required.'], 403);
}

switch ($method) {

    // ── POST — create or update ──────────────────────
    case 'POST':
        // A body bigger than post_max_size arrives completely empty
        if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            jsonResponse(['error' => 'The upload is too large for the server. Use images under 5 MB.'], 413);
        }

        $id     = (int) ($_POST['id'] ?? 0);
        $isEdit = $id > 0;

        $name       = trim($_POST['name'] ?? '');
        $category   = trim($_POST['category'] ?? '');
        $difficulty = trim($_POST['difficulty'] ?? '');
        $sets       = (int) ($_POST['sets'] ?? 3);
        $reps       = trim($_POST['reps'] ?? '');
        $rest       = trim($_POST['rest'] ?? '');
        $muscles    = trim($_POST['muscles'] ?? '');
        $desc       = trim($_POST['description'] ?? '');
        $stepsArr   = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $_POST['steps'] ?? '')), 'strlen'));

        if ($name === '' || mb_strlen($name) > 255)      jsonResponse(['error' => 'Exercise name is required (max 255 characters).'], 400);
        if (!in_array($category, EX_CATEGORIES, true))   jsonResponse(['error' => 'Choose a valid category.'], 400);
        if (!in_array($difficulty, EX_DIFFICULTIES, true)) jsonResponse(['error' => 'Choose a valid difficulty.'], 400);
        if ($sets < 1 || $sets > 20)                     jsonResponse(['error' => 'Sets must be between 1 and 20.'], 400);
        if (mb_strlen($reps) > 50 || mb_strlen($rest) > 50) jsonResponse(['error' => 'Reps and rest must be at most 50 characters.'], 400);
        if ($muscles === '' || mb_strlen($muscles) > 255) jsonResponse(['error' => 'Muscles worked is required (max 255 characters).'], 400);
        if (!$stepsArr)                                   jsonResponse(['error' => 'Add at least one instruction step.'], 400);

        $current = null;
        if ($isEdit) {
            $stmt = $db->prepare('SELECT * FROM admin_exercises WHERE id = ?');
            $stmt->execute([$id]);
            $current = $stmt->fetch();
            if (!$current) jsonResponse(['error' => 'Exercise not found (it may have been deleted).'], 404);
        }

        // Image paths are decided here — the browser only says "keep", "remove" or sends a new file
        $image     = $current['image'] ?? null;
        $muscleImg = $current['muscle_image'] ?? null;
        $oldFiles  = [];

        $newImage  = storeUploadedImage('image', 'ex_', $uploadDir);
        $newMuscle = storeUploadedImage('muscle_image', 'ex_muscle_', $uploadDir);

        if ($newImage) { if ($image) $oldFiles[] = $image; $image = $newImage; }
        elseif (!empty($_POST['remove_image']) && $image) { $oldFiles[] = $image; $image = null; }

        if ($newMuscle) { if ($muscleImg) $oldFiles[] = $muscleImg; $muscleImg = $newMuscle; }
        elseif (!empty($_POST['remove_muscle_image']) && $muscleImg) { $oldFiles[] = $muscleImg; $muscleImg = null; }

        // No uploaded muscles image → generate one from the muscles text
        // (also regenerate an auto image when the muscles text changed)
        $musclesChanged = $current && $current['muscles'] !== $muscles;
        if (!$muscleImg || (isAutoMuscleImage($muscleImg) && $musclesChanged)) {
            if ($muscleImg) $oldFiles[] = $muscleImg;
            $muscleImg = generateMuscleImage($muscles, $uploadDir);
        }

        $steps = json_encode($stepsArr, JSON_UNESCAPED_UNICODE);
        try {
            if ($isEdit) {
                $db->prepare('UPDATE admin_exercises SET name = ?, category = ?, difficulty = ?, sets_count = ?, reps = ?,
                              rest = ?, muscles = ?, description = ?, steps = ?, image = ?, muscle_image = ? WHERE id = ?')
                   ->execute([$name, $category, $difficulty, $sets, $reps, $rest, $muscles, $desc, $steps, $image, $muscleImg, $id]);
            } else {
                $db->prepare('INSERT INTO admin_exercises (name, category, difficulty, sets_count, reps, rest, muscles, description, steps, image, muscle_image)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                   ->execute([$name, $category, $difficulty, $sets, $reps, $rest, $muscles, $desc, $steps, $image, $muscleImg]);
                $id = (int) $db->lastInsertId();
            }
        } catch (PDOException $e) {
            // Saving failed: remove the files we just wrote so no orphans are left
            foreach ([$newImage, $newMuscle] as $f) deleteExerciseFile($f);
            if ($muscleImg !== ($current['muscle_image'] ?? null) && isAutoMuscleImage($muscleImg)) deleteExerciseFile($muscleImg);
            error_log('admin_exercises save: ' . $e->getMessage());
            jsonResponse(['error' => 'Could not save the exercise.'], 500);
        }

        // Only now that the database points at the new files, delete the replaced ones
        foreach ($oldFiles as $f) deleteExerciseFile($f);

        $stmt = $db->prepare('SELECT * FROM admin_exercises WHERE id = ?');
        $stmt->execute([$id]);
        jsonResponse(['success' => true, 'exercise' => exerciseRow($stmt->fetch())], $isEdit ? 200 : 201);
        break;

    // ── DELETE — remove an exercise + its images ─────
    case 'DELETE':
        $id = (int) ($_GET['id'] ?? 0);
        if (!$id) jsonResponse(['error' => 'Exercise ID required'], 400);

        $stmt = $db->prepare('SELECT image, muscle_image FROM admin_exercises WHERE id = ?');
        $stmt->execute([$id]);
        $ex = $stmt->fetch();
        if (!$ex) jsonResponse(['error' => 'Exercise not found.'], 404);

        $db->prepare('DELETE FROM admin_exercises WHERE id = ?')->execute([$id]);
        deleteExerciseFile($ex['image']);
        deleteExerciseFile($ex['muscle_image']);

        jsonResponse(['success' => true]);
        break;

    default:
        jsonResponse(['error' => 'Method not allowed'], 405);
}
