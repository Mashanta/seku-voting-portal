<?php
/**
 * SEKU Voting Portal — Delegate Notification API
 * Sends email notifications to winning delegates when Session 2 opens.
 * Called via POST from admin-dashboard.
 */
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorised']);
    exit;
}

require_once 'db.php';
$db = getDB();

header('Content-Type: application/json');

$type = $_POST['type'] ?? 'session2_open';
$electionId = (int)($_POST['election_id'] ?? 0);
if (!$electionId) {
    echo json_encode(['success' => false, 'message' => 'No election ID']);
    exit;
}

$delegates = getWinningDelegateEmails($db, $electionId);

$sent   = 0;
$failed = 0;
$errors = [];

foreach ($delegates as $d) {
    $to      = $d['email'];
    $name    = $d['first_name'] . ' ' . $d['surname'];
    $adm     = $d['admission_number'];

    if ($type === 'session2_open') {
        $subject = "SEKU Elections — Your Vote Is Needed! Session 2 Now Open";
        $htmlBody = "
<div style='font-family:Arial,sans-serif;max-width:600px;margin:0 auto'>
  <div style='background:linear-gradient(135deg,#0b2a4a,#174a7c);padding:28px 24px;text-align:center'>
    <h1 style='color:#f4b400;margin:0;font-size:22px'>🗳️ SEKU Voting Portal</h1>
    <p style='color:rgba(255,255,255,.8);margin:6px 0 0;font-size:14px'>Students Council Elections</p>
  </div>
  <div style='padding:30px 24px;background:#f9fafb'>
    <h2 style='color:#0b2a4a;margin:0 0 10px'>Congratulations, {$name}!</h2>
    <p style='color:#374151;line-height:1.7;font-size:15px'>
      You have been <strong>elected as a Department Delegate</strong> in Session 1 of the SEKU Students Council Elections.
    </p>
    <div style='background:#d1fae5;border-left:4px solid #059669;padding:14px 18px;border-radius:6px;margin:20px 0'>
      <p style='color:#065f46;margin:0;font-size:15px;font-weight:600'>✅ Vote Session 2 is now OPEN</p>
      <p style='color:#065f46;margin:6px 0 0;font-size:13px'>As a winning delegate, you are authorised to vote for the SGC student council positions.</p>
    </div>
    <p style='color:#374151;font-size:14px'>Log in with your admission number <strong>{$adm}</strong> and navigate to <em>Session 2 — SGC Vote</em>.</p>
    <div style='text-align:center;margin:28px 0'>
      <a href='https://seku-portal.ac.ke/big-six-vote.php'
         style='background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;padding:14px 32px;
                text-decoration:none;border-radius:8px;display:inline-block;font-size:15px;font-weight:600'>
        🗳️ Vote for the SGC Now
      </a>
    </div>
    <p style='color:#6b7280;font-size:12px;text-align:center'>This session closes at a scheduled time — vote promptly.</p>
  </div>
  <div style='background:#f3f4f6;padding:16px 24px;text-align:center;font-size:12px;color:#6b7280'>
    South Eastern Kenya University · Kitui, Kenya<br>
    ICT Helpdesk: ict@seku.ac.ke
  </div>
</div>";
        $textBody = "Dear {$name},\n\nCongratulations! You have been elected as a Department Delegate.\n\nVote Session 2 is now OPEN. Please log into the SEKU Voting Portal to vote for the SGC.\n\nAdmission Number: {$adm}\n\nRegards,\nSEKU Electoral Commission";
    } else {
        $subject  = "SEKU Elections — Session 1 Voting Now Open";
        $htmlBody = "<p>Dear {$name}, Vote Session 1 is now open. Log in to vote.</p>";
        $textBody = "Dear {$name}, Vote Session 1 is now open. Log in to vote.";
    }

    $headers = "From: SEKU Electoral Commission <elections@seku.ac.ke>\r\n"
             . "MIME-Version: 1.0\r\n"
             . "Content-Type: text/html; charset=UTF-8\r\n"
             . "X-Mailer: SEKU-Portal";

    if (@mail($to, $subject, $htmlBody, $headers)) {
        $sent++;
    } else {
        $failed++;
        $errors[] = $to;
    }
}

// Log the notification
$db->prepare("INSERT INTO notification_logs (election_id, type, sent_to) VALUES (?, ?, ?)")
   ->execute([$electionId, $type, $sent]);

echo json_encode([
    'success' => true,
    'sent'    => $sent,
    'failed'  => $failed,
    'total'   => count($delegates),
]);
