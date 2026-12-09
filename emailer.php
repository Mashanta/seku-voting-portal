<?php
require_once __DIR__ . '/config.php';
use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/vendor/autoload.php';

class Emailer {
    private $mailer;
    
    public function __construct() {
        if (SMTP_USER === '' || SMTP_PASS === '') {
            throw new RuntimeException(
                'Email is not configured. Add SMTP_USER and SMTP_PASS to Replit Secrets. For Gmail, use an app password.'
            );
        }
        if (filter_var(SMTP_USER, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException(
                'SMTP_USER must be a full sender email address.'
            );
        }
        if (filter_var(SMTP_FROM, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException(
                'SMTP_FROM must be a valid sender email address.'
            );
        }

        $this->mailer = new PHPMailer(true);
        $this->setupSMTP();
    }
    
    private function setupSMTP() {
        $this->mailer->isSMTP();
        $this->mailer->Host = SMTP_HOST;
        $this->mailer->SMTPAuth = true;
        $this->mailer->Username = SMTP_USER;
        $this->mailer->Password = SMTP_PASS;
        $this->mailer->SMTPSecure = SMTP_PORT === 465
            ? PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer::ENCRYPTION_STARTTLS;
        $this->mailer->Port = SMTP_PORT;
        $this->mailer->setFrom(SMTP_FROM, SMTP_FROM_NAME);
        $this->mailer->CharSet = PHPMailer::CHARSET_UTF8;
        $this->mailer->SMTPKeepAlive = true;
    }

    public function sendHtmlEmail($toEmail, $toName, $subject, $htmlBody, $textBody = '') {
        try {
            $this->mailer->clearAllRecipients();
            $this->mailer->clearAttachments();
            $this->mailer->addAddress($toEmail, $toName);
            $this->mailer->isHTML(true);
            $this->mailer->Subject = $subject;
            $this->mailer->Body = $htmlBody;
            $this->mailer->AltBody = $textBody !== ''
                ? $textBody
                : trim(preg_replace('/\s+/', ' ', strip_tags($htmlBody)));

            $this->mailer->send();
            return ['success' => true, 'message' => 'Email sent'];
        } catch (\Throwable $e) {
            $message = $this->mailer->ErrorInfo ?: $e->getMessage();
            error_log('Email sending failed: ' . $message);
            return ['success' => false, 'message' => 'Failed to send email: ' . $message];
        } finally {
            $this->mailer->clearAllRecipients();
            $this->mailer->clearAttachments();
        }
    }

    public function close(): void {
        $this->mailer->smtpClose();
    }

    public function sendVerificationEmail($toEmail, $toName, $token) {
        $safeName = htmlspecialchars($toName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $verifyUrl = APP_URL . '/verify.php?token=' . urlencode($token);
        $safeUrl = htmlspecialchars($verifyUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $htmlBody = "
            <div style='font-family:Arial,sans-serif;max-width:600px;margin:0 auto'>
                <div style='background:#0b2a4a;padding:30px;text-align:center'>
                    <h1 style='color:#fff;margin:0'>SEKU Voting Portal</h1>
                </div>
                <div style='padding:30px;background:#f9fafb'>
                    <h2 style='color:#0b2a4a'>Hello {$safeName},</h2>
                    <p>Verify your email address to complete registration and start voting.</p>
                    <p><a href='{$safeUrl}' style='color:#2563eb'>Verify my email</a></p>
                    <p style='color:#6b7280;font-size:14px'>This link expires in 24 hours.</p>
                </div>
            </div>";

        return $this->sendHtmlEmail(
            $toEmail,
            $toName,
            'Verify Your SEKU Voting Portal Account',
            $htmlBody,
            "Hello {$toName},\n\nVerify your email by visiting: {$verifyUrl}\n\nThis link expires in 24 hours."
        );
    }
}