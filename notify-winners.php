<?php
/**
 * SEKU Voting Portal — Notify All Winners
 * Admin-only. Sends a personalised congratulations email to every winner
 * (Delegates + Big Six) with their certificate link and QR code image.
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

$activitySignerName = trim((string)($_POST['activity_signature'] ?? ''));
$activityConfirmed = (string)($_POST['activity_confirmed'] ?? '') === '1';
if (
    empty($_SESSION['admin_csrf']) ||
    !hash_equals($_SESSION['admin_csrf'], (string)($_POST['csrf_token'] ?? '')) ||
    !$activityConfirmed ||
    mb_strlen($activitySignerName) < 2 ||
    mb_strlen($activitySignerName) > 120 ||
    !isAdminActivitySigningConfigured()
) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Confirm and sign this admin action, then try again.']);
    exit;
}

$electionId = (int)($_POST['election_id'] ?? 0);
if (!$electionId) {
    recordAdminActivity($db, 'notify_winners', 'blocked', $activitySignerName, true, null);
    echo json_encode(['success' => false, 'message' => 'No election ID provided.']);
    exit;
}

$election = $db->prepare("SELECT * FROM elections WHERE election_id = ? LIMIT 1");
$election->execute([$electionId]);
$election = $election->fetch();
if (!$election) {
    recordAdminActivity($db, 'notify_winners', 'blocked', $activitySignerName, true, 'election:' . $electionId);
    echo json_encode(['success' => false, 'message' => 'Election not found.']);
    exit;
}
if (
    ($election['vote_session'] ?? '') !== 'session2_closed' ||
    (int)($election['session1_results_published'] ?? 0) !== 1 ||
    (int)($election['session2_results_published'] ?? 0) !== 1
) {
    recordAdminActivity($db, 'notify_winners', 'blocked', $activitySignerName, true, 'election:' . $electionId);
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => 'Announce both sessions’ results publicly before emailing winner certificates.']);
    exit;
}

// ── Fetch ALL winners (Delegates + Big Six) with full details ─────────────────
$stmt = $db->prepare("
    WITH delegate_wins AS (
        SELECT DISTINCT ballot_candidate.candidate_id, ballot_candidate.position_id, p.position_name
        FROM candidate_ballot_positions ballot_candidate
        JOIN positions p ON p.position_id=ballot_candidate.position_id
        WHERE ballot_candidate.election_id=? AND p.position_type='Delegate'
          AND ballot_candidate.is_winner=1
    ),
    delegate_summary AS (
        SELECT candidate_id, MIN(position_id) AS certificate_position_id,
               GROUP_CONCAT(position_name, ', ') AS position_name
        FROM delegate_wins
        GROUP BY candidate_id
    )
    SELECT * FROM (
    SELECT c.candidate_id,
           (s.first_name || ' ' || s.surname) AS full_name,
           s.first_name, s.surname, s.email,
           s.admission_number, s.year_of_study, s.gender, s.nationality,
           sc.school_name, d.dept_name,
           p.position_name, p.position_type,
           p.position_id AS certificate_position_id
    FROM candidates c
    JOIN students s ON c.student_id=s.student_id
    JOIN positions p ON c.position_id=p.position_id
    JOIN schools sc ON s.school_id=sc.school_id
    JOIN departments d ON s.dept_id=d.dept_id
    WHERE p.election_id=? AND p.position_type='Big Six' AND c.is_winner=1
    UNION ALL
    SELECT c.candidate_id,
           (s.first_name || ' ' || s.surname) AS full_name,
           s.first_name, s.surname, s.email,
           s.admission_number, s.year_of_study, s.gender, s.nationality,
           sc.school_name, d.dept_name,
           delegate_summary.position_name, 'Delegate',
           delegate_summary.certificate_position_id
    FROM delegate_summary
    JOIN candidates c ON c.candidate_id=delegate_summary.candidate_id
    JOIN students s ON c.student_id=s.student_id
    JOIN positions application_position ON application_position.position_id=c.position_id
    JOIN schools sc ON s.school_id=sc.school_id
    JOIN departments d ON s.dept_id=d.dept_id
    ) AS election_winners
    ORDER BY CASE position_type WHEN 'Big Six' THEN 0 ELSE 1 END, position_name
");
$stmt->execute([$electionId, $electionId]);
$winners = $stmt->fetchAll();

if (empty($winners)) {
    recordAdminActivity($db, 'notify_winners', 'no_winners', $activitySignerName, true, 'election:' . $electionId);
    echo json_encode(['success' => false, 'message' => 'No winners found for this election yet.']);
    exit;
}

// ── Base URL for cert links ────────────────────────────────────────────────────
$proto   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$baseUrl = $proto . '://' . $_SERVER['HTTP_HOST'];

function genCertToken(int $cid, int $eid, ?int $positionId = null): string {
    return generateCertificateAccessToken($cid, $eid, $positionId);
}

// ── Send emails ───────────────────────────────────────────────────────────────
$sent   = 0;
$failed = 0;
$errors = [];

foreach ($winners as $w) {
    $cid      = (int)$w['candidate_id'];
    $certificatePositionId = $w['position_type'] === 'Delegate'
        ? (int)$w['certificate_position_id']
        : null;
    $token    = genCertToken($cid, $electionId, $certificatePositionId);
    $certNum  = 'SEKU/' . date('Y') . '/' . str_pad($cid, 4, '0', STR_PAD_LEFT)
        . ($certificatePositionId !== null ? '-D' . $certificatePositionId : '');
    $positionQuery = $certificatePositionId !== null ? '&pos=' . $certificatePositionId : '';
    $certUrl  = $baseUrl . '/winner-certificate.php?cid=' . $cid . '&eid=' . $electionId . $positionQuery . '&tok=' . $token;
    $verifyUrl= $baseUrl . '/verify-winner.php?cid='      . $cid . '&eid=' . $electionId . $positionQuery . '&tok=' . $token;
    $isBigSix = ($w['position_type'] === 'Big Six');
    $posEmoji = $isBigSix ? '🏆' : '🎓';

    // Build QR data (same as winner-certificate.php)
    $qrData = implode("\n", [
        'SEKU OFFICIAL ELECTION CERTIFICATE',
        'Cert No: ' . $certNum,
        '---',
        'Name: '        . $w['full_name'],
        'Admission: '   . $w['admission_number'],
        'School: '      . $w['school_name'],
        'Department: '  . $w['dept_name'],
        'Position: '    . $w['position_name'],
        'Year of Study: Year ' . $w['year_of_study'],
        'Gender: '      . $w['gender'],
        'Nationality: ' . ($w['nationality'] ?? 'N/A'),
        '---',
        'Verify: '      . $verifyUrl,
    ]);
    $qrImgUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=160x160&data='
              . rawurlencode($qrData)
              . '&bgcolor=ffffff&color=0b2a4a&qzone=2&margin=0';

    $name = htmlspecialchars($w['full_name']);
    $pos  = htmlspecialchars($w['position_name']);
    $adm  = htmlspecialchars($w['admission_number']);
    $dept = htmlspecialchars($w['dept_name']);
    $sch  = htmlspecialchars($w['school_name']);
    $yr   = $w['year_of_study'];
    $gen  = htmlspecialchars($w['gender']);
    $nat  = htmlspecialchars($w['nationality'] ?? 'N/A');
    $elec = htmlspecialchars($election['election_name']);

    $accolade = $isBigSix
        ? "You have been <strong>elected to the SEKU Students Council</strong> as <strong>{$pos}</strong>."
        : "You have been <strong>elected as a {$pos}</strong> representing your department.";

    $htmlBody = "
<div style='font-family:Arial,sans-serif;max-width:640px;margin:0 auto;background:#f0f2f5'>

  <!-- Header -->
  <div style='background:linear-gradient(135deg,#0b2a4a 0%,#174a7c 50%,#0b2a4a 100%);padding:32px 24px;text-align:center'>
    <div style='font-size:11px;font-weight:600;color:rgba(255,255,255,.6);text-transform:uppercase;letter-spacing:3px;margin-bottom:8px'>South Eastern Kenya University</div>
    <h1 style='color:#f4b400;margin:0;font-size:26px;font-weight:800'>🏛️ SEKU Voting Portal</h1>
    <p style='color:rgba(255,255,255,.75);margin:6px 0 0;font-size:13px'>Official Election Notification — {$elec}</p>
    <div style='height:4px;background:linear-gradient(90deg,#f4b400,#ffcc33,#f4b400);margin-top:18px;margin-left:-24px;margin-right:-24px'></div>
  </div>

  <!-- Congratulations body -->
  <div style='background:#fff;padding:32px 28px'>

    <div style='text-align:center;margin-bottom:24px'>
      <div style='display:inline-block;background:linear-gradient(135deg,#d1fae5,#a7f3d0);border:2px solid #10b981;border-radius:50px;padding:10px 24px;font-size:15px;font-weight:700;color:#065f46'>
        {$posEmoji} &nbsp; Congratulations, {$name}!
      </div>
    </div>

    <p style='color:#374151;line-height:1.8;font-size:15px;margin:0 0 16px'>
      Dear <strong>{$name}</strong>,<br><br>
      We are delighted to officially inform you that {$accolade}
      This is a result of a free, fair, and transparent election conducted by the SEKU Electoral Commission.
    </p>

    <!-- Winner details box -->
    <div style='background:#f8fafc;border:1px solid #e5e7eb;border-radius:10px;padding:18px 20px;margin:24px 0'>
      <div style='font-size:11px;font-weight:700;color:#6b7280;text-transform:uppercase;letter-spacing:.5px;margin-bottom:12px'>Your Official Details</div>
      <table style='width:100%;border-collapse:collapse;font-size:13px'>
        <tr><td style='padding:5px 0;color:#6b7280;width:140px'>Full Name</td><td style='padding:5px 0;color:#0b2a4a;font-weight:600'>{$name}</td></tr>
        <tr><td style='padding:5px 0;color:#6b7280'>Admission No.</td><td style='padding:5px 0;color:#0b2a4a;font-weight:600'>{$adm}</td></tr>
        <tr><td style='padding:5px 0;color:#6b7280'>School</td><td style='padding:5px 0;color:#0b2a4a;font-weight:600'>{$sch}</td></tr>
        <tr><td style='padding:5px 0;color:#6b7280'>Department</td><td style='padding:5px 0;color:#0b2a4a;font-weight:600'>{$dept}</td></tr>
        <tr><td style='padding:5px 0;color:#6b7280'>Position Won</td><td style='padding:5px 0;font-weight:700;color:#059669'>{$posEmoji} {$pos}</td></tr>
        <tr><td style='padding:5px 0;color:#6b7280'>Year of Study</td><td style='padding:5px 0;color:#0b2a4a;font-weight:600'>Year {$yr}</td></tr>
        <tr><td style='padding:5px 0;color:#6b7280'>Gender</td><td style='padding:5px 0;color:#0b2a4a;font-weight:600'>{$gen}</td></tr>
        <tr><td style='padding:5px 0;color:#6b7280'>Nationality</td><td style='padding:5px 0;color:#0b2a4a;font-weight:600'>{$nat}</td></tr>
        <tr><td style='padding:5px 0;color:#6b7280'>Certificate No.</td><td style='padding:5px 0;color:#0b2a4a;font-weight:600'>{$certNum}</td></tr>
      </table>
    </div>

    <!-- QR code + cert link -->
    <div style='background:linear-gradient(135deg,#eff6ff,#dbeafe);border:1px solid #bfdbfe;border-radius:10px;padding:22px;text-align:center;margin:24px 0'>
      <p style='color:#1e40af;font-weight:700;font-size:14px;margin:0 0 14px'>Your Personalised Certificate &amp; QR Code</p>
      <img src='{$qrImgUrl}' alt='Certificate QR Code' width='160' height='160'
           style='border:3px solid #0b2a4a;border-radius:8px;padding:4px;background:#fff;display:block;margin:0 auto 14px'>
      <p style='color:#374151;font-size:12px;margin:0 0 16px;line-height:1.6'>
        This QR code is <strong>unique to you</strong>. It embeds all your official details and links to your verified certificate.<br>
        Anyone can scan it to confirm your election result instantly.
      </p>
      <a href='{$certUrl}'
         style='display:inline-block;background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;
                padding:13px 30px;text-decoration:none;border-radius:8px;font-size:14px;font-weight:700'>
        📄 &nbsp; View My Certificate
      </a>
      <p style='color:#6b7280;font-size:11px;margin:12px 0 0'>
        To <strong>download / print the PDF</strong>, please log into the SEKU Voting Portal with your admission number and visit your certificate from there.
      </p>
    </div>

    <div style='background:#fef3c7;border-left:4px solid #f59e0b;padding:14px 16px;border-radius:6px;margin-top:20px'>
      <p style='color:#92400e;margin:0;font-size:13px;line-height:1.6'>
        <strong>Important:</strong> Please keep your certificate link and QR code safe. Only you (when logged in) can download the official PDF.
        If you have any questions, contact the Electoral Commission at <a href='mailto:ict@seku.ac.ke' style='color:#92400e'>ict@seku.ac.ke</a>.
      </p>
    </div>
  </div>

  <!-- Footer -->
  <div style='background:#0b2a4a;padding:18px 24px;text-align:center'>
    <p style='color:rgba(255,255,255,.6);margin:0;font-size:11px;line-height:1.8'>
      <strong style='color:#f4b400'>SEKU Electoral Commission</strong><br>
      South Eastern Kenya University · P.O. Box 170-90200, Kitui, Kenya<br>
      ICT Helpdesk: ict@seku.ac.ke &nbsp;|&nbsp; This is an automated message — do not reply.
    </p>
  </div>

</div>";

    $textBody = "Dear {$w['full_name']},\n\n"
        . "Congratulations! You have been elected as {$w['position_name']}.\n\n"
        . "Your Details:\n"
        . "  Admission:   {$w['admission_number']}\n"
        . "  School:      {$w['school_name']}\n"
        . "  Department:  {$w['dept_name']}\n"
        . "  Position:    {$w['position_name']}\n"
        . "  Year:        Year {$w['year_of_study']}\n"
        . "  Gender:      {$w['gender']}\n"
        . "  Nationality: {$w['nationality']}\n"
        . "  Cert No.:    {$certNum}\n\n"
        . "View your certificate: {$certUrl}\n"
        . "Verify (QR scan):      {$verifyUrl}\n\n"
        . "To download the PDF, log into the SEKU Voting Portal.\n\n"
        . "SEKU Electoral Commission\nKitui, Kenya";

    $subject = "{$posEmoji} Congratulations! You have been elected — {$w['position_name']} | SEKU Elections";
    $headers = "From: SEKU Electoral Commission <elections@seku.ac.ke>\r\n"
             . "Reply-To: ict@seku.ac.ke\r\n"
             . "MIME-Version: 1.0\r\n"
             . "Content-Type: text/html; charset=UTF-8\r\n"
             . "X-Mailer: SEKU-Portal/2025";

    if (@mail($w['email'], $subject, $htmlBody, $headers)) {
        $sent++;
    } else {
        $failed++;
        $errors[] = $w['email'] . ' (' . $w['full_name'] . ')';
    }
}

// ── Log the notification ───────────────────────────────────────────────────────
$db->prepare("INSERT INTO notification_logs (election_id, type, sent_to) VALUES (?, 'winner_certificates', ?)")
   ->execute([$electionId, $sent]);

recordAdminActivity(
    $db,
    'notify_winners',
    $failed > 0 ? 'partial' : 'completed',
    $activitySignerName,
    true,
    'election:' . $electionId . ';sent:' . $sent . ';failed:' . $failed
);

echo json_encode([
    'success' => true,
    'sent'    => $sent,
    'failed'  => $failed,
    'total'   => count($winners),
    'errors'  => $errors,
]);
