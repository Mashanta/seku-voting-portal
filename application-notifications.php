<?php
require_once __DIR__ . '/emailer.php';

const APPLICATION_NOTICE_BATCH_SIZE = 20;

/**
 * Return the candidate application URL only when APP_URL is configured to a
 * usable public HTTP(S) base URL. Never mail the local development fallback.
 */
function applicationCandidateUrl(): ?string {
    $baseUrl = rtrim(trim(APP_URL), '/');
    $parts = parse_url($baseUrl);

    if (
        !is_array($parts) ||
        !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) ||
        empty($parts['host']) ||
        isset($parts['user']) ||
        isset($parts['pass']) ||
        isset($parts['query']) ||
        isset($parts['fragment'])
    ) {
        return null;
    }

    $host = strtolower($parts['host']);
    if (
        $host === 'localhost' ||
        str_ends_with($host, '.localhost') ||
        in_array($host, ['127.0.0.1', '::1'], true)
    ) {
        return null;
    }

    return $baseUrl . '/candidate.php';
}

/**
 * Send one resumable batch of application-opening emails.
 *
 * Sent student IDs are persisted in notification_logs so retries skip
 * successful deliveries. Failed or invalid addresses remain eligible for a
 * later retry (invalid addresses are counted as skipped).
 */
function sendApplicationOpeningBatch(
    PDO $db,
    int $electionId,
    int $cursor = 0,
    ?callable $sendEmail = null
): array {
    if ($electionId < 1) {
        return ['success' => false, 'message' => 'An active election is required.'];
    }

    $stateStmt = $db->prepare(
        'SELECT applications_open, vote_session
         FROM elections
         WHERE election_id = ? AND is_active = 1
         LIMIT 1'
    );
    $stateStmt->execute([$electionId]);
    $state = $stateStmt->fetch();
    if (!$state || !(int)$state['applications_open'] || $state['vote_session'] !== 'none') {
        return [
            'success' => false,
            'message' => 'Application notices can only be sent while applications are open and before Vote Session 1 starts.',
        ];
    }

    if ($sendEmail === null && (trim(SMTP_USER) === '' || trim(SMTP_PASS) === '')) {
        return [
            'success' => false,
            'message' => 'Email is not configured. Add SMTP_USER and SMTP_PASS to Replit Secrets.',
        ];
    }

    $totalStudents = (int)$db->query('SELECT COUNT(*) FROM students')->fetchColumn();
    $studentsStmt = $db->prepare(
        'SELECT student_id, first_name, surname, email
         FROM students
         WHERE student_id > ?
         ORDER BY student_id
         LIMIT ' . APPLICATION_NOTICE_BATCH_SIZE
    );
    $studentsStmt->execute([max(0, $cursor)]);
    $students = $studentsStmt->fetchAll();

    if (!$students) {
        return [
            'success' => true,
            'sent' => 0,
            'failed' => 0,
            'skipped' => 0,
            'processed' => 0,
            'done' => true,
            'cursor' => max(0, $cursor),
            'total_students' => $totalStudents,
        ];
    }

    $alreadySentStmt = $db->prepare(
        "SELECT 1 FROM notification_logs
         WHERE election_id = ? AND type = 'application_open' AND sent_to = ?
         LIMIT 1"
    );
    $logStmt = $db->prepare(
        "INSERT INTO notification_logs (election_id, type, sent_to)
         VALUES (?, 'application_open', ?)"
    );

    $portalUrl = applicationCandidateUrl();
    $mailer = null;
    if ($sendEmail === null) {
        $mailer = new Emailer();
        $sendEmail = static function (
            string $email,
            string $name,
            string $subject,
            string $htmlBody,
            string $textBody
        ) use ($mailer): array {
            return $mailer->sendHtmlEmail($email, $name, $subject, $htmlBody, $textBody);
        };
    }

    $sent = 0;
    $failed = 0;
    $skipped = 0;
    $processed = 0;
    $nextCursor = max(0, $cursor);

    try {
        foreach ($students as $student) {
            $studentId = (int)$student['student_id'];
            $nextCursor = $studentId;
            $processed++;

            $alreadySentStmt->execute([$electionId, $studentId]);
            if ($alreadySentStmt->fetchColumn()) {
                $skipped++;
                continue;
            }

            $email = trim((string)$student['email']);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $skipped++;
                continue;
            }

            $name = trim((string)$student['first_name'] . ' ' . (string)$student['surname']);
            if ($name === '') {
                $name = 'Student';
            }

            $safeName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $applicationAction = $portalUrl !== null
                ? '<p style="margin:24px 0"><a href="' .
                    htmlspecialchars($portalUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') .
                    '" style="display:inline-block;padding:12px 18px;border-radius:7px;background:#0b2a4a;color:#fff;text-decoration:none;font-weight:700">Open Candidate Applications</a></p>'
                : '<p>Sign in to the SEKU Voting Portal and select “Apply as Candidate” to submit your application.</p>';

            $htmlBody = '<!doctype html><html lang="en"><body style="margin:0;background:#f3f4f6;font-family:Arial,sans-serif;color:#172033">'
                . '<div style="max-width:600px;margin:24px auto;padding:28px;background:#fff;border-radius:10px">'
                . '<div style="padding:20px;background:#0b2a4a;color:#fff;border-radius:7px">'
                . '<h1 style="margin:0;font-size:22px">SEKU Voting Portal</h1>'
                . '<p style="margin:6px 0 0;color:#e5e7eb">Electoral Commission</p></div>'
                . '<h2 style="margin:24px 0 12px;color:#0b2a4a">Candidate applications are open</h2>'
                . '<p>Hello ' . $safeName . ',</p>'
                . '<p>The candidate application window is open. You may now apply for an eligible delegate or SGC position.</p>'
                . $applicationAction
                . '<p style="color:#6b7280;font-size:13px">Please sign in with your student account. Eligibility rules and available positions are shown in the portal.</p>'
                . '</div></body></html>';

            $textBody = "Hello {$name},\n\n"
                . "The SEKU candidate application window is open. You may now apply for an eligible delegate or SGC position.\n\n"
                . ($portalUrl !== null
                    ? "Open candidate applications: {$portalUrl}\n\n"
                    : "Sign in to the SEKU Voting Portal and select “Apply as Candidate”.\n\n")
                . "Please sign in with your student account. Eligibility rules and available positions are shown in the portal.";

            $mailResult = $sendEmail(
                $email,
                $name,
                'Candidate applications are open — SEKU Voting Portal',
                $htmlBody,
                $textBody
            );

            if (empty($mailResult['success'])) {
                $failed++;
                continue;
            }

            $logStmt->execute([$electionId, $studentId]);
            $sent++;
        }
    } finally {
        if ($mailer instanceof Emailer) {
            $mailer->close();
        }
    }

    return [
        'success' => true,
        'sent' => $sent,
        'failed' => $failed,
        'skipped' => $skipped,
        'processed' => $processed,
        'done' => count($students) < APPLICATION_NOTICE_BATCH_SIZE,
        'cursor' => $nextCursor,
        'total_students' => $totalStudents,
    ];
}
