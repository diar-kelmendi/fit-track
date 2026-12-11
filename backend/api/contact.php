<?php
// ═══════════════════════════════════════════════════════
// FitTrack — Contact form → email to the site owner (OWNER_EMAIL)
// ═══════════════════════════════════════════════════════
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../mailer.php';

setCorsHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'POST required'], 405);
}

$firstName = trim($_POST['first_name'] ?? '');
$lastName  = trim($_POST['last_name'] ?? '');
$email     = trim($_POST['email'] ?? '');
$subject   = trim($_POST['subject'] ?? '');
$message   = trim($_POST['message'] ?? '');

if ($firstName === '' || $lastName === '' || $email === '' || $subject === '' || $message === '') {
    jsonResponse(['error' => 'Please fill in all required fields.'], 400);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    jsonResponse(['error' => 'Please enter a valid email address.'], 400);
}
// Keep header fields on one line (no header injection) and of sensible length
$firstName = mb_substr(str_replace(["\r", "\n"], ' ', $firstName), 0, 100);
$lastName  = mb_substr(str_replace(["\r", "\n"], ' ', $lastName), 0, 100);
$subject   = mb_substr(str_replace(["\r", "\n"], ' ', $subject), 0, 200);
$message   = mb_substr($message, 0, 5000);

$attachment = null;
if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
    if ($_FILES['attachment']['size'] > 5 * 1024 * 1024) {
        jsonResponse(['error' => 'The file is too large. The maximum size is 5 MB.'], 400);
    }
    $attachment = [
        'path' => $_FILES['attachment']['tmp_name'],
        'name' => basename($_FILES['attachment']['name']),
    ];
}

$h = fn($v) => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$html = '<h2>New message from the FitTrack contact form</h2>'
      . '<p><strong>Name:</strong> ' . $h($firstName) . ' ' . $h($lastName) . '</p>'
      . '<p><strong>Email:</strong> ' . $h($email) . '</p>'
      . '<p><strong>Subject:</strong> ' . $h($subject) . '</p><hr>'
      . '<p><strong>Message:</strong></p><p>' . nl2br($h($message)) . '</p>';
$text = "New message from the FitTrack contact form\n\n"
      . "Name: $firstName $lastName\nEmail: $email\nSubject: $subject\n\n$message\n";

// Always to the owner — never to ADMIN_EMAIL (see mailer.php)
$ok = sendMail(OWNER_EMAIL, 'FitTrack owner', 'New contact message: ' . $subject, $html, $text,
               ['email' => $email, 'name' => "$firstName $lastName"], $attachment);

if (!$ok) {
    jsonResponse(['error' => 'Your message could not be sent. Please try again later.'], 500);
}
jsonResponse(['success' => true, 'message' => 'Message has been sent']);
