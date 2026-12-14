<?php
/**
 * SEKU Voting Portal — Certificate Verification Page
 * Public-facing page. Anyone who scans the QR code lands here.
 * Verifies the token and displays the winner's details.
 */
if (session_status() === PHP_SESSION_NONE) session_start();

require_once 'db.php';
$db = getDB();

function genToken(int $cid, int $eid, ?int $positionId = null): string {
    return generateCertificateAccessToken($cid, $eid, $positionId);
}

$cid      = (int)($_GET['cid'] ?? 0);
$requestedElectionId = (int)($_GET['eid'] ?? 0);
$posParam = (int)($_GET['pos'] ?? 0);
$tok      = trim($_GET['tok'] ?? '');
$valid    = false;
$winner   = null;
$election = null;
$isAdminViewer = isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;

if ($cid && $tok) {
    if ($posParam > 0) {
        $stmt = $db->prepare("
            SELECT c.candidate_id, c.passport_photo, c.vice_chair_name, c.vice_chair_admission,
                   c.applied_at, ballot_candidate.is_winner,
                   (s.first_name || ' ' || s.surname) AS full_name,
                   s.admission_number, s.year_of_study, s.grade, s.gender, s.tribe, s.nationality,
                   ballot_school.school_name, ballot_school.color AS school_color,
                   ballot_department.dept_name,
                   ballot_position.position_name, ballot_position.position_type,
                   ballot_position.election_id, ballot_position.position_id AS certificate_position_id,
                   e.election_name
            FROM candidates c
            JOIN students s ON c.student_id=s.student_id
            JOIN candidate_ballot_positions ballot_candidate
              ON ballot_candidate.candidate_id=c.candidate_id
             AND ballot_candidate.position_id=? AND ballot_candidate.is_winner=1
            JOIN positions ballot_position ON ballot_position.position_id=ballot_candidate.position_id
            JOIN departments ballot_department ON ballot_department.dept_id=ballot_position.dept_id
            JOIN schools ballot_school ON ballot_school.school_id=ballot_department.school_id
            JOIN elections e ON e.election_id=ballot_candidate.election_id
            WHERE c.candidate_id=? AND ballot_position.position_type='Delegate'
            LIMIT 1
        ");
        $stmt->execute([$posParam, $cid]);
    } else {
        $stmt = $db->prepare("
            SELECT c.candidate_id, c.passport_photo, c.vice_chair_name, c.vice_chair_admission,
                   c.applied_at, c.is_winner,
                   (s.first_name || ' ' || s.surname) AS full_name,
                   s.admission_number, s.year_of_study, s.grade, s.gender, s.tribe, s.nationality,
                   sc.school_name, sc.color AS school_color,
                   d.dept_name,
                   p.position_name, p.position_type, p.election_id,
                   p.position_id AS certificate_position_id,
                   e.election_name
            FROM candidates c
            JOIN students s ON c.student_id=s.student_id
            JOIN positions p ON c.position_id=p.position_id
            JOIN schools sc ON s.school_id=sc.school_id
            JOIN departments d ON s.dept_id=d.dept_id
            JOIN elections e ON p.election_id=e.election_id
            WHERE c.candidate_id=? AND p.position_type='Big Six' AND c.is_winner=1
            LIMIT 1
        ");
        $stmt->execute([$cid]);
    }
    $winner = $stmt->fetch();

    if ($winner) {
        $eid   = (int)$winner['election_id'];
        $tokenPositionId = $posParam > 0 ? $posParam : null;
        $valid = ($requestedElectionId === 0 || $requestedElectionId === $eid)
            && hash_equals(genToken($cid, $eid, $tokenPositionId), $tok);
        if ($valid && !$isAdminViewer) {
            $publicationColumn = $winner['position_type'] === 'Delegate'
                ? 'session1_results_published'
                : 'session2_results_published';
            $publicationStmt = $db->prepare("SELECT {$publicationColumn} FROM elections WHERE election_id=?");
            $publicationStmt->execute([$eid]);
            $valid = (int)$publicationStmt->fetchColumn() === 1;
        }
        if (!$valid) $winner = null;
    }
}

// Vote count
$voteCount = 0;
if ($winner) {
    $vsess = ($winner['position_type'] === 'Big Six') ? 'session2' : 'session1';
    if ($winner['position_type'] === 'Delegate') {
        $vStmt = $db->prepare("SELECT COUNT(*) FROM votes
            WHERE candidate_id=? AND position_id=? AND election_id=? AND vote_session=?");
        $vStmt->execute([$cid, (int)$winner['certificate_position_id'], (int)$winner['election_id'], $vsess]);
    } else {
        $vStmt = $db->prepare("SELECT COUNT(*) FROM votes
            WHERE candidate_id=? AND election_id=? AND vote_session=?");
        $vStmt->execute([$cid, (int)$winner['election_id'], $vsess]);
    }
    $voteCount = (int)$vStmt->fetchColumn();
}

$proto   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$baseUrl = $proto . '://' . $_SERVER['HTTP_HOST'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Document Verification — SEKU Electoral Commission</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<script src="https://unpkg.com/lucide@latest"></script>
<style>
*{margin:0;padding:0;box-sizing:border-box;font-family:'Inter',sans-serif}
body{background:#f0f2f5;min-height:100vh;display:flex;flex-direction:column}

.verify-header{background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;padding:20px 24px;text-align:center}
.verify-header h1{font-size:18px;font-weight:700;margin-bottom:4px}
.verify-header p{font-size:12px;opacity:.7}

.verify-wrap{max-width:600px;margin:30px auto;padding:0 16px;flex:1}

/* ── Result banner ─────────────────────────────────────────────────── */
.result-banner{border-radius:14px;padding:22px 24px;margin-bottom:20px;display:flex;align-items:flex-start;gap:16px}
.result-banner.valid{background:linear-gradient(135deg,#d1fae5,#a7f3d0);border:2px solid #10b981}
.result-banner.invalid{background:linear-gradient(135deg,#fee2e2,#fecaca);border:2px solid #ef4444}
.rb-icon{width:52px;height:52px;border-radius:50%;display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:24px}
.rb-icon.valid{background:#10b981;color:#fff}
.rb-icon.invalid{background:#ef4444;color:#fff}
.rb-text h2{font-size:17px;font-weight:800;margin-bottom:4px}
.rb-text.valid h2{color:#065f46}
.rb-text.invalid h2{color:#991b1b}
.rb-text p{font-size:13px;line-height:1.6}
.rb-text.valid p{color:#065f46}
.rb-text.invalid p{color:#7f1d1d}

/* ── Winner card ───────────────────────────────────────────────────── */
.winner-card{background:#fff;border-radius:14px;overflow:hidden;box-shadow:0 4px 20px rgba(0,0,0,.09);margin-bottom:20px}
.wc-header{background:linear-gradient(135deg,#0b2a4a,#174a7c);padding:20px 24px;display:flex;align-items:center;gap:16px}
.wc-photo{width:70px;height:70px;border-radius:50%;border:3px solid #f4b400;object-fit:cover;flex-shrink:0}
.wc-avatar{width:70px;height:70px;border-radius:50%;background:linear-gradient(135deg,#f4b400,#ffcc33);color:#0b2a4a;font-size:24px;font-weight:800;display:flex;align-items:center;justify-content:center;flex-shrink:0}
.wc-hdr-info{color:#fff}
.wc-hdr-name{font-size:18px;font-weight:800;margin-bottom:4px}
.wc-hdr-adm{font-size:12px;opacity:.75;margin-bottom:8px}
.wc-pos-badge{display:inline-flex;align-items:center;gap:5px;background:rgba(244,180,0,.2);border:1px solid rgba(244,180,0,.4);color:#f4b400;padding:4px 12px;border-radius:20px;font-size:12px;font-weight:700}
.wc-body{padding:20px 24px}
.info-row{display:flex;padding:9px 0;border-bottom:1px solid #f3f4f6}
.info-row:last-child{border-bottom:none}
.info-row .lbl{font-size:12px;font-weight:600;color:#6b7280;width:180px;flex-shrink:0}
.info-row .val{font-size:12px;color:#0b2a4a;font-weight:500;flex:1}
.verified-stamp{display:flex;align-items:center;gap:8px;background:#d1fae5;border:1px solid #10b981;border-radius:8px;padding:10px 14px;margin-top:14px}
.verified-stamp i{width:18px;height:18px;color:#059669;flex-shrink:0}
.verified-stamp p{font-size:12px;color:#065f46;font-weight:600}

/* ── Actions ────────────────────────────────────────────────────────── */
.actions{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:20px}
.btn{display:inline-flex;align-items:center;gap:6px;padding:10px 18px;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;border:none;text-decoration:none}
.btn i{width:14px;height:14px}
.btn-primary{background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff}
.btn-primary:hover{transform:translateY(-1px);box-shadow:0 4px 12px rgba(11,42,74,.3)}
.btn-outline{background:#fff;border:1.5px solid #d1d5db;color:#374151}

/* ── Invalid state ──────────────────────────────────────────────────── */
.invalid-card{background:#fff;border-radius:14px;padding:40px 30px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.09)}
.invalid-icon{font-size:56px;margin-bottom:16px}
.invalid-card h2{font-size:20px;color:#0b2a4a;margin-bottom:8px}
.invalid-card p{font-size:13px;color:#6b7280;line-height:1.7;margin-bottom:20px}

/* ── Footer ─────────────────────────────────────────────────────────── */
.verify-footer{background:#0b2a4a;color:rgba(255,255,255,.6);text-align:center;padding:14px;font-size:11px;margin-top:auto}
.verify-footer strong{color:#f4b400}

/* ── Small screens (phones) ─────────────────────────────────────────── */
@media(max-width:520px){
    .verify-header{padding:16px 14px}
    .verify-header h1{font-size:15px}
    .verify-header p{font-size:11px}
    .verify-wrap{margin:18px auto;padding:0 10px}
    .result-banner{padding:15px;gap:11px}
    .rb-icon{width:38px;height:38px;font-size:18px}
    .rb-text h2{font-size:14px}
    .rb-text p{font-size:11.5px;line-height:1.55}
    .winner-card{margin-bottom:14px}
    .wc-header{padding:15px;gap:12px}
    .wc-photo,.wc-avatar{width:54px;height:54px;font-size:19px}
    .wc-hdr-name{font-size:15px}
    .wc-hdr-adm{font-size:11px;margin-bottom:6px}
    .wc-pos-badge{font-size:10px;padding:3px 9px;line-height:1.4}
    .wc-body{padding:12px 15px}
    .info-row{flex-direction:column;gap:2px;padding:8px 0}
    .info-row .lbl{width:auto;font-size:10px;text-transform:uppercase;letter-spacing:.6px}
    .info-row .val{font-size:12.5px;line-height:1.5}
    .verified-stamp{padding:9px 11px;gap:7px}
    .verified-stamp p{font-size:11px;line-height:1.5}
    .actions{gap:8px}
    .btn{flex:1 1 100%;justify-content:center;padding:10px 12px;font-size:12px}
    .invalid-card{padding:26px 16px}
    .invalid-card h2{font-size:17px}
    .invalid-card p{font-size:12px}
    .verify-footer{font-size:10px;line-height:1.7;padding:12px}
}
</style>
</head>
<body>

<div class="verify-header">
    <h1>🛡️ Document Verification Portal</h1>
    <p>South Eastern Kenya University — Electoral Commission</p>
</div>

<div class="verify-wrap">

<?php if ($valid && $winner):
    $ini = strtoupper(substr(explode(' ',$winner['full_name'])[0],0,1).substr(explode(' ',$winner['full_name'],2)[1]??'',0,1));
    $isBigSix = ($winner['position_type'] === 'Big Six');
    $certificatePositionId = (int)($winner['certificate_position_id'] ?? 0);
    $positionQuery = !$isBigSix && $certificatePositionId > 0 ? '&pos=' . $certificatePositionId : '';
    $certNum = 'SEKU/' . date('Y') . '/' . str_pad($cid, 4, '0', STR_PAD_LEFT)
        . (!$isBigSix && $certificatePositionId > 0 ? '-D' . $certificatePositionId : '');
    $certUrl  = $baseUrl . '/winner-certificate.php?cid=' . $cid . '&eid=' . (int)$winner['election_id']
        . $positionQuery . '&tok=' . $tok;
?>
    <!-- Valid banner -->
    <div class="result-banner valid">
        <div class="rb-icon valid">✓</div>
        <div class="rb-text valid">
            <h2>✅ Document Verified — Authentic</h2>
            <p>This certificate has been verified as an <strong>official SEKU Electoral Commission document</strong>. The information below is accurate and was recorded by the SEKU Voting Portal.</p>
        </div>
    </div>

    <!-- Winner card -->
    <div class="winner-card">
        <div class="wc-header">
            <?php if ($winner['passport_photo'] && file_exists($winner['passport_photo'])): ?>
            <img src="<?= htmlspecialchars($winner['passport_photo']) ?>" class="wc-photo" alt="">
            <?php else: ?>
            <div class="wc-avatar"><?= $ini ?></div>
            <?php endif; ?>
            <div class="wc-hdr-info">
                <div class="wc-hdr-name"><?= htmlspecialchars($winner['full_name']) ?></div>
                <div class="wc-hdr-adm"><?= htmlspecialchars($winner['admission_number']) ?></div>
                <div class="wc-pos-badge">🏆 <?= htmlspecialchars($winner['position_name']) ?></div>
            </div>
        </div>
        <div class="wc-body">
            <div class="info-row"><span class="lbl">Election</span><span class="val"><?= htmlspecialchars($winner['election_name']) ?></span></div>
            <div class="info-row"><span class="lbl">Position Won</span><span class="val"><?= htmlspecialchars($winner['position_name']) ?> (<?= htmlspecialchars($winner['position_type']) ?>)</span></div>
            <div class="info-row"><span class="lbl">School</span><span class="val"><?= htmlspecialchars($winner['school_name']) ?></span></div>
            <div class="info-row"><span class="lbl">Department</span><span class="val"><?= htmlspecialchars($winner['dept_name']) ?></span></div>
            <div class="info-row"><span class="lbl">Year of Study</span><span class="val">Year <?= $winner['year_of_study'] ?></span></div>
            <div class="info-row"><span class="lbl">Gender</span><span class="val"><?= htmlspecialchars($winner['gender']) ?></span></div>
            <div class="info-row"><span class="lbl">Nationality</span><span class="val"><?= htmlspecialchars($winner['nationality'] ?? 'N/A') ?></span></div>
            <div class="info-row"><span class="lbl">Votes Received</span><span class="val">🗳️ <?= $voteCount ?> vote(s)</span></div>
            <?php if (!empty($winner['vice_chair_name'])): ?>
            <div class="info-row"><span class="lbl">Vice Chairperson</span><span class="val"><?= htmlspecialchars($winner['vice_chair_name']) ?> (<?= htmlspecialchars($winner['vice_chair_admission']) ?>)</span></div>
            <?php endif; ?>
            <div class="info-row"><span class="lbl">Certificate No.</span><span class="val"><?= $certNum ?></span></div>
            <div class="info-row"><span class="lbl">Verification Time</span><span class="val"><?= date('j F Y, g:i A') ?></span></div>

            <div class="verified-stamp">
                <i data-lucide="shield-check"></i>
                <p>Verified by SEKU Electoral Commission — This document is genuine and was issued by the official SEKU Voting Portal.</p>
            </div>
        </div>
    </div>

    <div class="actions">
        <a href="<?= htmlspecialchars($certUrl) ?>" class="btn btn-primary"><i data-lucide="file-text"></i> View Full Certificate</a>
        <a href="login.php" class="btn btn-outline"><i data-lucide="home"></i> SEKU Voting Portal</a>
    </div>

<?php else: ?>

    <!-- Invalid banner -->
    <div class="result-banner invalid">
        <div class="rb-icon invalid">✗</div>
        <div class="rb-text invalid">
            <h2>❌ Verification Failed</h2>
            <p>This QR code is <strong>invalid, expired, or does not match any official record</strong> in the SEKU Electoral Commission database. This document may be fraudulent.</p>
        </div>
    </div>

    <div class="invalid-card">
        <div class="invalid-icon">🚫</div>
        <h2>Document Could Not Be Verified</h2>
        <p>The QR code you scanned does not correspond to a valid winner certificate in our system. Possible reasons:<br><br>
        • The document was altered or forged<br>
        • The QR code was generated outside the official portal<br>
        • The certificate belongs to a different election cycle<br><br>
        Please contact the SEKU ICT Helpdesk or Electoral Commission to report this.</p>
        <a href="login.php" style="display:inline-block;padding:10px 24px;background:#0b2a4a;color:#fff;border-radius:8px;text-decoration:none;font-size:13px;font-weight:600">Go to SEKU Portal</a>
    </div>

<?php endif; ?>

</div>

<div class="verify-footer">
    <strong>SEKU Electoral Commission</strong> · South Eastern Kenya University · Kitui, Kenya<br>
    This is an automated verification service. For queries: ict@seku.ac.ke
</div>

<script>lucide.createIcons();</script>
</body>
</html>
