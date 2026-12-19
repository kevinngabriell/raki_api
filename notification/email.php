<?php

require_once(__DIR__ . '/../connection/db.php');
require_once(__DIR__ . '/../vendor/autoload.php');
require_once(__DIR__ . '/../general.php');
require_once(__DIR__ . '/../config.php');
require_once(__DIR__ . '/../log.php');

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

/**
 * Send an email via SMTP.
 *
 * @param string|array $to      Single address string or [['email'=>..,'name'=>..], ...]
 * @param string       $subject
 * @param string       $body    HTML body
 * @param string       $altBody Plain-text fallback
 * @return array{success: bool, error?: string}
 */
function sendEmail($to, string $subject, string $body, string $altBody = ''): array {
    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USER;
        $mail->Password   = SMTP_PASS;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS; // SSL port 465
        $mail->Port       = SMTP_PORT;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);

        if (is_string($to)) {
            $mail->addAddress($to);
        } else {
            foreach ($to as $recipient) {
                $mail->addAddress($recipient['email'], $recipient['name'] ?? '');
            }
        }

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $body;
        $mail->AltBody = $altBody ?: strip_tags($body);

        $mail->send();
        return ['success' => true];

    } catch (Exception $e) {
        return ['success' => false, 'error' => $mail->ErrorInfo];
    }
}

// ── Skip HTTP handling when included by another file ─────────────────────────
$isCli  = php_sapi_name() === 'cli';
$isHttp = !$isCli
    && isset($_SERVER['SCRIPT_FILENAME'])
    && basename($_SERVER['SCRIPT_FILENAME']) === basename(__FILE__);

if (!$isCli && !$isHttp) {
    return;
}

if ($isCli || !$isHttp) {
    return; // CLI or included: only sendEmail() is needed
}

// ── HTTP endpoint: POST /notification/email.php ───────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// A3-002: this used to let any signed-in user send any HTML to any address from the company SMTP account (an open mail
// relay). Nothing in the dashboard calls it, so the HTTP entry point is gone. sendEmail() above stays for internal callers
// (OTP / report mails), which build their own fixed content.
RequestLogger::setOutcome(410);
jsonResponse(410, 'Endpoint ini sudah dinonaktifkan.');
