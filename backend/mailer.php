<?php
// ═══════════════════════════════════════════════════════
// FitTrack — one place that sends email (PHPMailer over SMTP)
// Used by the contact form (mail to the owner) and the password reset.
// ═══════════════════════════════════════════════════════
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/api/phpmailer/exception.php';
require_once __DIR__ . '/api/phpmailer/phpmailer.php';
require_once __DIR__ . '/api/phpmailer/smtp.php';

use PHPMailer\PHPMailer\PHPMailer;

/**
 * Addresses the site must NEVER email. They are login names only:
 *  - ADMIN_EMAIL (admin@hotmail.com) belongs to someone else;
 *  - the demo accounts from database.sql use made-up addresses on real
 *    mail providers, which may belong to real people.
 */
function neverEmailList(): array {
    return array_map('strtolower', [
        ADMIN_EMAIL,
        'johnny@hotmail.com', 'sarah@hotmail.com', 'alex@hotmail.com', 'emma@hotmail.com',
        'lucas@hotmail.com', 'maya@hotmail.com', 'david@hotmail.com', 'elena@hotmail.com',
        'liam@hotmail.com', 'sophia@hotmail.com',
    ]);
}

function mayEmail(string $address): bool {
    return !in_array(strtolower(trim($address)), neverEmailList(), true);
}

/**
 * Send one email. Returns true on success.
 * $attachment = ['path' => tmp file, 'name' => file name] or null.
 * Throws nothing: errors are written to the PHP error log only.
 */
function sendMail(string $to, string $toName, string $subject, string $html, string $text,
                  ?array $replyTo = null, ?array $attachment = null): bool {
    if (!mayEmail($to)) {
        error_log('sendMail: refused to email a blocked address');
        return false;
    }
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USER;
        $mail->Password   = SMTP_PASS;
        $mail->SMTPSecure = (SMTP_PORT == 465) ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = SMTP_PORT;
        $mail->CharSet    = 'UTF-8';

        // "From" must be the SMTP account (or an alias the provider allows)
        $mail->setFrom(SMTP_USER, 'FitTrack');
        if ($replyTo) $mail->addReplyTo($replyTo['email'], $replyTo['name'] ?? '');
        $mail->addAddress($to, $toName);
        if ($attachment) $mail->addAttachment($attachment['path'], $attachment['name']);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $html;
        $mail->AltBody = $text;
        $mail->send();
        return true;
    } catch (\Throwable $e) {
        error_log('sendMail failed: ' . $mail->ErrorInfo);
        return false;
    }
}
