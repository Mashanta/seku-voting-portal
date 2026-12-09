<?php
if (session_status() === PHP_SESSION_NONE) session_start();
header('Content-Type: application/json; charset=UTF-8');

function noticeResponse(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    noticeResponse(['success' => false, 'message' => 'POST is required.'], 405);
}
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    noticeResponse(['success' => false, 'message' => 'Your admin session has expired. Sign in again.'], 403);
}
if (
    empty($_SESSION['admin_csrf']) ||
    !hash_equals($_SESSION['admin_csrf'], (string)($_POST['csrf_token'] ?? ''))
) {
    noticeResponse(['success' => false, 'message' => 'Session verification failed. Refresh the admin page and try again.'], 403);
}

require_once __DIR__ . '/db.php';
$activitySignerName = trim((string)($_POST['activity_signature'] ?? ''));
$activityConfirmed = (string)($_POST['activity_confirmed'] ?? '') === '1';
if (!$activityConfirmed || mb_strlen($activitySignerName) < 2 || mb_strlen($activitySignerName) > 120) {
    noticeResponse(['success' => false, 'message' => 'Confirm and sign this admin action, then try again.'], 403);
}
if (!isAdminActivitySigningConfigured()) {
    noticeResponse(['success' => false, 'message' => 'Signed admin activity records are unavailable. Contact the system administrator.'], 503);
}

try {
    $db = getDB();
    $electionId = (int)($_POST['election_id'] ?? 0);
    if ($electionId < 1) {
        noticeResponse(['success' => false, 'message' => 'An active election is required.'], 400);
    }

    $stateStmt = $db->prepare("SELECT * FROM elections WHERE election_id=? AND is_active=1 LIMIT 1");
    $stateStmt->execute([$electionId]);
    $state = $stateStmt->fetch();
    if (
        !$state ||
        !(int)$state['applications_open'] ||
        $state['vote_session'] !== 'none' ||
        !hasCurrentElectionConstitution($db, $state)
    ) {
        recordAdminActivity(
            $db,
            'notify_application_opening_email_batch',
            'blocked',
            $activitySignerName,
            true,
            'election:' . $electionId . ';cursor:' . max(0, (int)($_POST['cursor'] ?? 0))
        );
        noticeResponse([
            'success' => false,
            'message' => 'Application notices require an open application window, the current-year constitution, and Vote Session 1 not yet started.',
        ], 409);
    }

    if (!is_file(__DIR__ . '/application-notifications.php') || !is_file(__DIR__ . '/vendor/autoload.php')) {
        noticeResponse([
            'success' => false,
            'message' => 'The application email service is not installed. The application window remains open; configure the mail service before sending notices.',
        ], 503);
    }

    if (trim((string)getenv('SMTP_USER')) === '' || trim((string)getenv('SMTP_PASS')) === '') {
        noticeResponse([
            'success' => false,
            'message' => 'Email is not configured. Add SMTP_USER and SMTP_PASS to Replit Secrets before sending notices.',
        ], 503);
    }

    require_once __DIR__ . '/application-notifications.php';
    $cursor = max(0, (int)($_POST['cursor'] ?? 0));
    $result = sendApplicationOpeningBatch($db, $electionId, $cursor);
    if (empty($result['success'])) {
        recordAdminActivity(
            $db,
            'notify_application_opening_email_batch',
            'blocked',
            $activitySignerName,
            true,
            'election:' . $electionId . ';cursor:' . $cursor
        );
        noticeResponse($result, 409);
    }
    recordAdminActivity(
        $db,
        'notify_application_opening_email_batch',
        empty($result['failed']) ? 'completed' : 'partial',
        $activitySignerName,
        true,
        'election:' . $electionId . ';cursor:' . $cursor
    );
    $result['total_students'] = (int)$db->query('SELECT COUNT(*) FROM students')->fetchColumn();
    if (!empty($result['done'])) unset($_SESSION['admin_application_notice_activity']);
    noticeResponse($result);
} catch (Throwable $e) {
    error_log('Application-opening notification batch failed: ' . $e->getMessage());
    noticeResponse([
        'success' => false,
        'message' => 'Email batch could not be completed. Retry the announcement from the admin dashboard.',
    ], 500);
}
