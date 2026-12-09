<?php
/**
 * SEKU Voting Portal — Winner Certificate
 * Accessible by: the winner when logged in, OR anyone with a valid signed URL
 * URL: winner-certificate.php?cid=X&tok=Y   (signed link)
 *      winner-certificate.php                (auto-detects logged-in winner)
 */
if (session_status() === PHP_SESSION_NONE) session_start();

require_once 'db.php';
$db = getDB();

function genToken(int $cid, int $eid, ?int $positionId = null): string {
    return generateCertificateAccessToken($cid, $eid, $positionId);
}

$requestedElectionId = (int)($_GET['eid'] ?? 0);
if ($requestedElectionId > 0) {
    $electionStmt = $db->prepare("SELECT * FROM elections WHERE election_id=? LIMIT 1");
    $electionStmt->execute([$requestedElectionId]);
    $election = $electionStmt->fetch();
} else {
    $election = $db->query("SELECT * FROM elections WHERE is_active=1 LIMIT 1")->fetch();
}
$electionId = $election ? (int)$election['election_id'] : 0;
$error      = '';
$candidate  = null;
$isAdminViewer = isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;

// ── Resolve candidate ─────────────────────────────────────────────────────────
$cidParam  = (int)($_GET['cid'] ?? 0);
$posParam  = (int)($_GET['pos'] ?? 0);
$tokParam  = trim($_GET['tok'] ?? '');
$loggedIn  = isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true;
$userId    = (int)($_SESSION['user_id'] ?? 0);

// Track whether access is via signed public URL (not logged in as the winner)
$isSignedUrlAccess = false;

// Security: logged-in students can only access their own certificate
if ($cidParam && $loggedIn && $userId) {
    $ownerChk = $db->prepare("SELECT student_id FROM candidates WHERE candidate_id=? LIMIT 1");
    $ownerChk->execute([$cidParam]);
    $ownerRow = $ownerChk->fetch();
    if (!$ownerRow || (int)$ownerRow['student_id'] !== $userId) {
        header('Location: winner-certificate.php'); exit;
    }
}

if ($cidParam && $tokParam) {
    // Signed URL access -- view only, NO download allowed
    $isSignedUrlAccess = true;
    if ($posParam > 0) {
        $stmt = $db->prepare("
            SELECT c.*, ballot_position.position_name, ballot_position.position_type,
                   ballot_position.position_id AS certificate_position_id,
                   (s.first_name || ' ' || s.surname) AS full_name,
                   s.admission_number, s.year_of_study, s.grade, s.gender, s.tribe, s.nationality,
                   ballot_school.school_name, ballot_school.school_code, ballot_school.color AS school_color,
                   ballot_department.dept_name,
                   home_department.dept_name AS home_department
            FROM candidates c
            JOIN students s ON c.student_id=s.student_id
            JOIN candidate_ballot_positions ballot_candidate
              ON ballot_candidate.candidate_id=c.candidate_id
             AND ballot_candidate.position_id=? AND ballot_candidate.election_id=?
             AND ballot_candidate.is_winner=1
            JOIN positions ballot_position ON ballot_position.position_id=ballot_candidate.position_id
            JOIN departments ballot_department ON ballot_department.dept_id=ballot_position.dept_id
            JOIN schools ballot_school ON ballot_school.school_id=ballot_department.school_id
            JOIN positions application_position ON application_position.position_id=c.position_id
            JOIN departments home_department ON home_department.dept_id=application_position.dept_id
            WHERE c.candidate_id=? AND ballot_position.position_type='Delegate'
            LIMIT 1
        ");
        $stmt->execute([$posParam, $electionId, $cidParam]);
    } else {
        $stmt = $db->prepare("
            SELECT c.*, p.position_name, p.position_type,
                   p.position_id AS certificate_position_id,
                   (s.first_name || ' ' || s.surname) AS full_name,
                   s.admission_number, s.year_of_study, s.grade, s.gender, s.tribe, s.nationality,
                   sc.school_name, sc.school_code, sc.color AS school_color,
                   d.dept_name, d.dept_name AS home_department
            FROM candidates c
            JOIN students s ON c.student_id=s.student_id
            JOIN positions p ON c.position_id=p.position_id
            JOIN schools sc ON s.school_id=sc.school_id
            JOIN departments d ON s.dept_id=d.dept_id
            WHERE c.candidate_id=? AND p.election_id=?
              AND p.position_type='Big Six' AND c.is_winner=1
            LIMIT 1
        ");
        $stmt->execute([$cidParam, $electionId]);
    }
    $candidate = $stmt->fetch();
    if (!$candidate || !hash_equals(genToken($cidParam, $electionId, $posParam > 0 ? $posParam : null), $tokParam)) {
        $error = 'This certificate link is invalid or has expired.';
        $candidate = null;
    }
} elseif ($loggedIn && $userId) {
    // Logged-in winner — full access including PDF download
    if ($posParam > 0) {
        $stmt = $db->prepare("
            SELECT c.*, ballot_position.position_name, ballot_position.position_type,
                   ballot_position.position_id AS certificate_position_id,
                   (s.first_name || ' ' || s.surname) AS full_name,
                   s.admission_number, s.year_of_study, s.grade, s.gender, s.tribe, s.nationality,
                   ballot_school.school_name, ballot_school.school_code, ballot_school.color AS school_color,
                   ballot_department.dept_name,
                   home_department.dept_name AS home_department
            FROM candidates c
            JOIN students s ON c.student_id=s.student_id
            JOIN candidate_ballot_positions ballot_candidate
              ON ballot_candidate.candidate_id=c.candidate_id
             AND ballot_candidate.position_id=? AND ballot_candidate.election_id=?
             AND ballot_candidate.is_winner=1
            JOIN positions ballot_position ON ballot_position.position_id=ballot_candidate.position_id
            JOIN departments ballot_department ON ballot_department.dept_id=ballot_position.dept_id
            JOIN schools ballot_school ON ballot_school.school_id=ballot_department.school_id
            JOIN positions application_position ON application_position.position_id=c.position_id
            JOIN departments home_department ON home_department.dept_id=application_position.dept_id
            WHERE c.student_id=? AND ballot_position.position_type='Delegate'
            LIMIT 1
        ");
        $stmt->execute([$posParam, $electionId, $userId]);
    } else {
        $stmt = $db->prepare("
            SELECT c.*, p.position_name, p.position_type,
                   p.position_id AS certificate_position_id,
                   (s.first_name || ' ' || s.surname) AS full_name,
                   s.admission_number, s.year_of_study, s.grade, s.gender, s.tribe, s.nationality,
                   sc.school_name, sc.school_code, sc.color AS school_color,
                   d.dept_name, d.dept_name AS home_department
            FROM candidates c
            JOIN students s ON c.student_id=s.student_id
            JOIN positions p ON c.position_id=p.position_id
            JOIN schools sc ON s.school_id=sc.school_id
            JOIN departments d ON s.dept_id=d.dept_id
            WHERE c.student_id=? AND p.election_id=?
              AND p.position_type='Big Six' AND c.is_winner=1
            LIMIT 1
        ");
        $stmt->execute([$userId, $electionId]);
        if (!$stmt->fetch()) {
            $stmt = $db->prepare("
                SELECT c.*, ballot_position.position_name, ballot_position.position_type,
                       ballot_position.position_id AS certificate_position_id,
                       (s.first_name || ' ' || s.surname) AS full_name,
                       s.admission_number, s.year_of_study, s.grade, s.gender, s.tribe, s.nationality,
                       ballot_school.school_name, ballot_school.school_code, ballot_school.color AS school_color,
                       ballot_department.dept_name,
                       home_department.dept_name AS home_department
                FROM candidates c
                JOIN students s ON c.student_id=s.student_id
                JOIN candidate_ballot_positions ballot_candidate
                  ON ballot_candidate.candidate_id=c.candidate_id
                 AND ballot_candidate.election_id=? AND ballot_candidate.is_winner=1
                JOIN positions ballot_position ON ballot_position.position_id=ballot_candidate.position_id
                JOIN departments ballot_department ON ballot_department.dept_id=ballot_position.dept_id
                JOIN schools ballot_school ON ballot_school.school_id=ballot_department.school_id
                JOIN positions application_position ON application_position.position_id=c.position_id
                JOIN departments home_department ON home_department.dept_id=application_position.dept_id
                WHERE c.student_id=? AND ballot_position.position_type='Delegate'
                ORDER BY ballot_position.position_id
                LIMIT 1
            ");
            $stmt->execute([$electionId, $userId]);
        } else {
            $stmt->execute([$userId, $electionId]);
        }
    }
    $candidate = $stmt->fetch();
    if (!$candidate) {
        $error = 'You do not have a winning candidacy in the active election. Only elected winners can download their certificate.';
    }
} else {
    header('Location: login.php'); exit;
}

// ── Prepare cert data ─────────────────────────────────────────────────────────
if ($candidate) {
    if (!$isAdminViewer) {
        $publicationColumn = $candidate['position_type'] === 'Delegate'
            ? 'session1_results_published'
            : 'session2_results_published';
        $publicationStmt = $db->prepare("SELECT {$publicationColumn} FROM elections WHERE election_id=?");
        $publicationStmt->execute([$electionId]);
        if ((int)$publicationStmt->fetchColumn() !== 1) {
            $error = 'This certificate is private until the Chief Registrar publicly announces the election results.';
            $candidate = null;
        }
    }
}

if ($candidate) {
    $cid     = (int)$candidate['candidate_id'];
    $certificatePositionId = (int)($candidate['certificate_position_id'] ?? 0);
    $positionScope = ($candidate['position_type'] === 'Delegate' && $certificatePositionId > 0)
        ? $certificatePositionId
        : null;
    $token   = genToken($cid, $electionId, $positionScope);
    $proto   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $baseUrl = $proto . '://' . $_SERVER['HTTP_HOST'];
    $positionQuery = $positionScope !== null ? '&pos=' . $positionScope : '';
    $verifyUrl = $baseUrl . '/verify-winner.php?cid=' . $cid . '&eid=' . $electionId . $positionQuery . '&tok=' . $token;
    $isBigSix = ($candidate['position_type'] === 'Big Six');
    $certNum = 'SEKU/' . date('Y') . '/' . str_pad($cid, 4, '0', STR_PAD_LEFT)
        . (!$isBigSix && $certificatePositionId > 0 ? '-D' . $certificatePositionId : '');
    $posColor = $isBigSix ? '#0b2a4a' : ($candidate['school_color'] ?: '#0b2a4a');
    $ini = strtoupper(substr(explode(' ',$candidate['full_name'])[0],0,1).substr(explode(' ',$candidate['full_name'],2)[1]??'',0,1));

    // Build unique QR code data — contains all winner details + verification URL
    // This is unique to each winner (cid + cryptographic token)
    $qrData = implode("\n", [
        'SEKU OFFICIAL ELECTION CERTIFICATE',
        'Cert No: ' . $certNum,
        '---',
        'Name: '        . $candidate['full_name'],
        'Admission: '   . $candidate['admission_number'],
        'School: '      . $candidate['school_name'],
        'Department: '  . $candidate['dept_name'],
        'Position: '    . $candidate['position_name'],
        'Year of Study: Year ' . $candidate['year_of_study'],
        'Gender: '      . $candidate['gender'],
        'Nationality: ' . ($candidate['nationality'] ?? 'N/A'),
        '---',
        'Verify: ' . $verifyUrl,
    ]);

    // Vote count
    $vsess = $isBigSix ? 'session2' : 'session1';
    if (!$isBigSix && $certificatePositionId > 0) {
        $vStmt = $db->prepare("SELECT COUNT(*) FROM votes
            WHERE candidate_id=? AND position_id=? AND election_id=? AND vote_session=?");
        $vStmt->execute([$cid, $certificatePositionId, $electionId, $vsess]);
    } else {
        $vStmt = $db->prepare("SELECT COUNT(*) FROM votes
            WHERE candidate_id=? AND election_id=? AND vote_session=?");
        $vStmt->execute([$cid, $electionId, $vsess]);
    }
    $voteCount = (int)$vStmt->fetchColumn();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title><?= $candidate ? 'Election Certificate — '.htmlspecialchars($candidate['full_name']) : 'Certificate Error' ?></title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&family=Playfair+Display:wght@700;800&display=swap" rel="stylesheet">
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:'Inter',sans-serif;background:#e8ecf1;min-height:100vh}

/* Screen toolbar */
.toolbar{background:#0b2a4a;color:#fff;padding:14px 24px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:100}
.toolbar h1{font-size:14px;font-weight:700}
.toolbar p{font-size:11px;opacity:.65;margin-top:2px}
.tb-btns{display:flex;gap:8px}
.btn{display:inline-flex;align-items:center;gap:5px;padding:8px 16px;border-radius:7px;font-size:12px;font-weight:600;cursor:pointer;border:none;text-decoration:none}
.btn-print{background:linear-gradient(135deg,#16a34a,#15803d);color:#fff}
.btn-back{background:rgba(255,255,255,.12);color:#fff;border:1px solid rgba(255,255,255,.25)}
.cert-wrap{max-width:720px;margin:28px auto 60px;padding:0 16px}

/* ── Certificate ─────────────────────────────────────────────────────── */
.cert{background:#fff;border-radius:0;overflow:visible;box-shadow:0 8px 40px rgba(0,0,0,.15);position:relative}

/* Decorative border */
.cert::before{
    content:'';position:absolute;inset:8px;
    border:2px solid rgba(244,180,0,.4);
    border-radius:2px;pointer-events:none;z-index:1
}
.cert::after{
    content:'';position:absolute;inset:12px;
    border:1px solid rgba(11,42,74,.1);
    border-radius:1px;pointer-events:none;z-index:1
}

/* Header band */
.cert-header{
    background:linear-gradient(135deg,#0b2a4a 0%,#174a7c 50%,#0b2a4a 100%);
    padding:28px 40px 24px;
    text-align:center;
    position:relative
}
.cert-header::after{
    content:'';position:absolute;bottom:0;left:0;right:0;height:4px;
    background:linear-gradient(90deg,#f4b400,#ffcc33,#f4b400)
}
.cert-uni-name{font-size:11px;font-weight:600;color:rgba(255,255,255,.7);text-transform:uppercase;letter-spacing:3px;margin-bottom:6px}
.cert-title{font-family:'Playfair Display',serif;font-size:26px;font-weight:800;color:#f4b400;margin-bottom:6px;text-shadow:0 2px 8px rgba(0,0,0,.3)}
.cert-subtitle{font-size:12px;color:rgba(255,255,255,.8);letter-spacing:1px;text-transform:uppercase}
.cert-logo{position:absolute;top:50%;right:40px;transform:translateY(-50%);width:48px;height:48px;background:linear-gradient(135deg,#f4b400,#ffcc33);border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:22px}

/* Body */
.cert-body{padding:32px 40px}

.cert-presents{text-align:center;font-size:13px;color:#6b7280;margin-bottom:20px;letter-spacing:1px;text-transform:uppercase}

/* Winner info area */
.winner-box{display:flex;gap:24px;align-items:flex-start;background:#f8fafc;border:1px solid #e5e7eb;border-radius:12px;padding:20px 24px;margin-bottom:24px}
.winner-photo{width:90px;height:90px;border-radius:50%;object-fit:cover;border:4px solid <?= $candidate ? htmlspecialchars($posColor) : '#0b2a4a' ?>;flex-shrink:0}
.winner-avatar{width:90px;height:90px;border-radius:50%;background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;font-size:28px;font-weight:700;display:flex;align-items:center;justify-content:center;flex-shrink:0}
.winner-details{flex:1}
.winner-name{font-family:'Playfair Display',serif;font-size:22px;font-weight:800;color:#0b2a4a;margin-bottom:4px}
.winner-adm{font-size:12px;color:#6b7280;margin-bottom:10px}
.winner-pos-badge{display:inline-flex;align-items:center;gap:6px;background:<?= $candidate ? htmlspecialchars($posColor) : '#0b2a4a' ?>;color:#fff;padding:6px 14px;border-radius:20px;font-size:13px;font-weight:700;margin-bottom:8px}
.winner-meta{font-size:12px;color:#374151;line-height:1.8}
.winner-meta strong{color:#0b2a4a}

/* Proclamation */
.proclamation{background:linear-gradient(135deg,#f0f7ff,#eff6ff);border:1px solid #bfdbfe;border-radius:10px;padding:18px 24px;text-align:center;margin-bottom:24px}
.proclamation p{font-size:13px;color:#1e40af;line-height:1.7}
.proclamation strong{font-size:14px;color:#0b2a4a}

/* Info grid */
.info-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:24px}
.info-cell{border:1px solid #e5e7eb;border-radius:8px;padding:12px 14px}
.info-cell .lbl{font-size:10px;font-weight:700;color:#6b7280;text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px}
.info-cell .val{font-size:13px;font-weight:600;color:#0b2a4a}

/* QR + cert number area */
.cert-footer-row{display:flex;gap:20px;align-items:flex-start;border-top:1px solid #e5e7eb;padding-top:20px;margin-top:4px}
.qr-block{text-align:center;flex-shrink:0}
.qr-block img{width:110px;height:110px;border:2px solid #0b2a4a;border-radius:8px;padding:4px}
.qr-block .qr-lbl{font-size:9px;color:#6b7280;margin-top:5px;line-height:1.4}
.cert-sigs{flex:1;display:grid;grid-template-columns:1fr 1fr;gap:20px}
.sig-block{text-align:center}
.sig-line{border-bottom:1.5px solid #0b2a4a;margin-bottom:6px;height:36px}
.sig-name{font-size:11px;font-weight:700;color:#0b2a4a}
.sig-title{font-size:10px;color:#6b7280}
.cert-num{font-size:10px;color:#9ca3af;margin-top:12px;text-align:center}

/* Bottom band */
.cert-band{background:linear-gradient(90deg,#f4b400,#ffcc33,#f4b400);height:6px}

/* ── Error state ─────────────────────────────────────────────────────── */
.error-page{text-align:center;padding:60px 30px;font-family:'Inter',sans-serif}
.error-page h2{font-size:22px;color:#0b2a4a;margin-bottom:10px}
.error-page p{color:#6b7280;font-size:14px}

/* ── Print ───────────────────────────────────────────────────────────── */
@media print{
    @page{size:A4;margin:10mm}
    body{background:#fff}
    .toolbar{display:none!important}
    .cert-wrap{max-width:100%;margin:0;padding:0}
    .cert{box-shadow:none}
    .cert-header{-webkit-print-color-adjust:exact;print-color-adjust:exact}
    .winner-pos-badge{-webkit-print-color-adjust:exact;print-color-adjust:exact}
    .proclamation{-webkit-print-color-adjust:exact;print-color-adjust:exact}
    .cert-band{-webkit-print-color-adjust:exact;print-color-adjust:exact}
}
</style>
</head>
<body>

<?php if ($error): ?>
<!-- Screen toolbar -->
<div class="toolbar">
    <div><h1>SEKU Election Certificate</h1><p>South Eastern Kenya University</p></div>
    <div class="tb-btns"><a href="vote-cast.php" class="btn btn-back">← Back</a></div>
</div>
<div class="cert-wrap">
    <div class="cert" style="padding:60px 40px;text-align:center">
        <div style="font-size:48px;margin-bottom:16px">❌</div>
        <h2 style="color:#0b2a4a;font-size:20px;margin-bottom:8px">Certificate Not Available</h2>
        <p style="color:#6b7280;font-size:14px"><?= htmlspecialchars($error) ?></p>
        <a href="vote-cast.php" style="display:inline-block;margin-top:20px;padding:10px 24px;background:#0b2a4a;color:#fff;border-radius:8px;text-decoration:none;font-size:13px;font-weight:600">← Return to Portal</a>
    </div>
</div>
<?php else: ?>

<!-- Screen toolbar -->
<div class="toolbar">
    <div>
        <h1>🏆 Election Certificate — <?= htmlspecialchars($candidate['full_name']) ?></h1>
        <p><?= htmlspecialchars($candidate['position_name']) ?></p>
    </div>
    <div class="tb-btns">
        <a href="vote-cast.php" class="btn btn-back">← Back</a>
        <?php if (!$isSignedUrlAccess): ?>
        <button class="btn btn-print" onclick="window.print()">🖨️ Print / Download PDF</button>
        <?php else: ?>
        <span style="font-size:11px;color:rgba(255,255,255,.55);padding:8px 14px;background:rgba(255,255,255,.08);border-radius:7px">PDF download is only available to the elected winner when logged in</span>
        <?php endif; ?>
    </div>
</div>

<div class="cert-wrap">
<div class="cert">

    <!-- Header -->
    <div class="cert-header">
        <div class="cert-logo">🏛️</div>
        <div class="cert-uni-name">South Eastern Kenya University</div>
        <div class="cert-title">Certificate of Election</div>
        <div class="cert-subtitle">Students Council Elections · <?= htmlspecialchars($election['election_name']) ?></div>
    </div>

    <div class="cert-body">
        <div class="cert-presents">This is to certify that</div>

        <!-- Winner info -->
        <div class="winner-box">
            <?php if ($candidate['passport_photo'] && file_exists($candidate['passport_photo'])): ?>
            <img src="<?= htmlspecialchars($candidate['passport_photo']) ?>" class="winner-photo" alt="">
            <?php else: ?>
            <div class="winner-avatar"><?= $ini ?></div>
            <?php endif; ?>
            <div class="winner-details">
                <div class="winner-name"><?= htmlspecialchars($candidate['full_name']) ?></div>
                <div class="winner-adm">Admission No.: <?= htmlspecialchars($candidate['admission_number']) ?></div>
                <div class="winner-pos-badge">
                    <?= $isBigSix ? '🏆' : '🎓' ?> <?= htmlspecialchars($candidate['position_name']) ?>
                </div>
                <div class="winner-meta">
                    <strong>School:</strong> <?= htmlspecialchars($candidate['school_name']) ?> &nbsp;|&nbsp;
                    <strong>Department:</strong> <?= htmlspecialchars($candidate['dept_name']) ?><br>
                    <strong>Year of Study:</strong> Year <?= $candidate['year_of_study'] ?> &nbsp;|&nbsp;
                    <strong>Gender:</strong> <?= htmlspecialchars($candidate['gender']) ?> &nbsp;|&nbsp;
                    <strong>Nationality:</strong> <?= htmlspecialchars($candidate['nationality'] ?? 'N/A') ?>
                </div>
            </div>
        </div>

        <!-- Proclamation -->
        <div class="proclamation">
            <p>
                Has been <strong>duly elected</strong> by their peers through free, fair, and transparent elections as<br>
                <strong><?= htmlspecialchars($candidate['position_name']) ?></strong>
                <?php if ($isBigSix): ?>
                of the <strong>SEKU Students Council</strong>,
                <?php else: ?>
                of the <strong><?= htmlspecialchars($candidate['dept_name']) ?></strong>,
                <?php endif; ?>
                in the <?= htmlspecialchars($election['election_name']) ?>.<br>
                This officer is duly mandated to represent students in all official capacities.
            </p>
        </div>

        <!-- Info grid -->
        <div class="info-grid">
            <div class="info-cell">
                <div class="lbl">Election</div>
                <div class="val"><?= htmlspecialchars($election['election_name']) ?></div>
            </div>
            <div class="info-cell">
                <div class="lbl">Position Type</div>
                <div class="val"><?= htmlspecialchars($candidate['position_type']) ?></div>
            </div>
            <div class="info-cell">
                <div class="lbl">Votes Received</div>
                <div class="val">🗳️ <?= $voteCount ?> vote(s)</div>
            </div>
            <div class="info-cell">
                <div class="lbl">Date of Certification</div>
                <div class="val"><?= date('j F Y') ?></div>
            </div>
            <?php if ($isBigSix && !empty($candidate['vice_chair_name'])): ?>
            <div class="info-cell" style="grid-column:1/-1">
                <div class="lbl">Appointed Vice Chairperson</div>
                <div class="val"><?= htmlspecialchars($candidate['vice_chair_name']) ?> (<?= htmlspecialchars($candidate['vice_chair_admission']) ?>)</div>
            </div>
            <?php endif; ?>
        </div>

        <!-- QR + Signatures -->
        <div class="cert-footer-row">
            <div class="qr-block">
                <img src="<?= htmlspecialchars('https://api.qrserver.com/v1/create-qr-code/?size=110x110&data='.rawurlencode($qrData).'&bgcolor=ffffff&color=0b2a4a&qzone=2&margin=0') ?>" alt="Verification QR Code">
                <div class="qr-lbl">Scan to verify · contains winner details<br><?= htmlspecialchars($certNum) ?></div>
            </div>
            <div class="cert-sigs">
                <div class="sig-block">
                    <div class="sig-line"></div>
                    <div class="sig-name">Chairperson</div>
                    <div class="sig-title">SEKU Electoral Commission</div>
                </div>
                <div class="sig-block">
                    <div class="sig-line"></div>
                    <div class="sig-name">Dean of Students</div>
                    <div class="sig-title">South Eastern Kenya University</div>
                </div>
                <div class="sig-block" style="margin-top:14px">
                    <div class="sig-line"></div>
                    <div class="sig-name">Returning Officer</div>
                    <div class="sig-title">SEKU Electoral Commission</div>
                </div>
                <div class="sig-block" style="margin-top:14px">
                    <div class="sig-line"></div>
                    <div class="sig-name">Academic Registrar</div>
                    <div class="sig-title">South Eastern Kenya University</div>
                </div>
            </div>
        </div>
        <div class="cert-num">Certificate No. <?= $certNum ?> · Verify at <?= htmlspecialchars($baseUrl) ?>/verify-winner.php</div>
    </div>

    <div class="cert-band"></div>
</div>
</div>

<?php endif; ?>
</body>
</html>
