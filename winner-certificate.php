<?php
/**
 * SEKU Voting Portal — Winner Certificate
 * Accessible by: the winner when logged in
 * Big Six links also require the winner to log in, so other students cannot open them.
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
    $election = getActiveElection($db);
}
$electionId = $election ? (int)$election['election_id'] : 0;

// Use the uploaded SEKU logo if present, else the built-in vector crest.
// The logo may sit in the project root or in assets/ (GitHub web upload
// has no folder button, so the root location is allowed too).
$logoFile = 'assets/seku-logo.svg';
foreach ([
    'seku-logo.png', 'seku-logo.PNG', 'seku-logo.jpg', 'seku-logo.JPG', 'seku-logo.jpeg', 'seku-logo.JPEG',
    'assets/seku-logo.png', 'assets/seku-logo.PNG', 'assets/seku-logo.jpg', 'assets/seku-logo.JPG',
    'assets/seku-logo.jpeg', 'assets/seku-logo.JPEG',
] as $logoCandidate) {
    if (file_exists(__DIR__ . '/' . $logoCandidate)) {
        $logoFile = $logoCandidate;
        break;
    }
}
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

// Big Six certificates are private to the winner. A signed link is not enough.
if ($cidParam && $tokParam && $posParam === 0 && !$loggedIn && !$isAdminViewer) {
    $next = '/winner-certificate.php?eid=' . $electionId;
    header('Location: login.php?next=' . rawurlencode($next)); exit;
}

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
            LEFT JOIN schools sc ON s.school_id=sc.school_id
            LEFT JOIN departments d ON s.dept_id=d.dept_id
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
              AND ballot_position.dept_id = home_department.dept_id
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
            LEFT JOIN schools sc ON s.school_id=sc.school_id
            LEFT JOIN departments d ON s.dept_id=d.dept_id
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
                  AND ballot_position.dept_id = home_department.dept_id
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
    $posColor = $isBigSix ? '#0a5a33' : ($candidate['school_color'] ?: '#0a5a33');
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
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&family=Playfair+Display:ital,wght@0,700;0,800;1,700&family=Cinzel:wght@600;700&display=swap" rel="stylesheet">
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:'Inter',sans-serif;background:#e7e3d6;min-height:100vh}

/* Screen toolbar */
.toolbar{background:linear-gradient(90deg,#053d22,#0a5a33);border-bottom:3px solid #f3b62b;color:#fff;padding:14px 24px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:100}
.toolbar h1{font-size:14px;font-weight:700}
.toolbar p{font-size:11px;opacity:.65;margin-top:2px}
.tb-btns{display:flex;gap:8px}
.btn{display:inline-flex;align-items:center;gap:5px;padding:8px 16px;border-radius:7px;font-size:12px;font-weight:600;cursor:pointer;border:none;text-decoration:none}
.btn-print{background:linear-gradient(135deg,#16a34a,#15803d);color:#fff}
.btn-back{background:rgba(255,255,255,.12);color:#fff;border:1px solid rgba(255,255,255,.25)}
.cert-wrap{max-width:720px;margin:28px auto 60px;padding:0 16px}

/* ── Certificate ─────────────────────────────────────────────────────── */
.cert{
    background:#fffdf6;
    background-image:radial-gradient(circle at 50% 0%,rgba(243,182,43,.10),transparent 62%);
    overflow:hidden;
    box-shadow:0 12px 48px rgba(5,45,25,.28);
    position:relative;
    border:1px solid #d9cfae
}

/* Decorative double border */
.cert::before{
    content:'';position:absolute;inset:10px;
    border:2.5px solid #0a5a33;
    pointer-events:none;z-index:2
}
.cert::after{
    content:'';position:absolute;inset:16px;
    border:1px solid #c9a03a;
    pointer-events:none;z-index:2
}
.corner{position:absolute;width:30px;height:30px;z-index:3;pointer-events:none}
.corner.tl{top:22px;left:22px;border-top:3px solid #f3b62b;border-left:3px solid #f3b62b}
.corner.tr{top:22px;right:22px;border-top:3px solid #f3b62b;border-right:3px solid #f3b62b}
.corner.bl{bottom:22px;left:22px;border-bottom:3px solid #f3b62b;border-left:3px solid #f3b62b}
.corner.br{bottom:22px;right:22px;border-bottom:3px solid #f3b62b;border-right:3px solid #f3b62b}

/* Header */
.cert-header{text-align:center;padding:26px 56px 0;position:relative;z-index:3}
.cert-crest{width:84px;height:auto;display:block;margin:0 auto 10px;filter:drop-shadow(0 3px 5px rgba(5,45,25,.25))}
.cert-uni-name{font-family:'Cinzel',Georgia,serif;font-size:14px;font-weight:700;color:#0a5a33;text-transform:uppercase;letter-spacing:2.6px;margin-bottom:4px}
.cert-motto{font-family:Georgia,serif;font-style:italic;font-size:11.5px;color:#b8891a;letter-spacing:.4px}
.cert-divider{display:flex;align-items:center;gap:9px;max-width:400px;margin:14px auto 12px}
.cert-divider i{flex:1;height:1px}
.cert-divider i.l{background:linear-gradient(90deg,transparent,#c9a03a)}
.cert-divider i.r{background:linear-gradient(90deg,#c9a03a,transparent)}
.cert-divider b{color:#c9a03a;font-size:11px;line-height:1}
.cert-title{font-family:'Playfair Display',Georgia,serif;font-size:33px;font-weight:800;color:#0a3f25;line-height:1.1;margin-bottom:8px;letter-spacing:.3px}
.cert-subtitle{font-size:10px;color:#8a7c58;letter-spacing:2.4px;text-transform:uppercase;font-weight:600}

/* Body */
.cert-body{padding:22px 46px 30px;position:relative;z-index:3}

.cert-presents{text-align:center;font-size:10.5px;color:#8a7c58;margin:6px 0 14px;letter-spacing:3px;text-transform:uppercase}

/* Winner info area */
.winner-box{display:flex;gap:22px;align-items:center;background:linear-gradient(180deg,#fbf7ea,#fffdf6);border:1px solid #e3dcc4;border-left:4px solid #0a5a33;padding:18px 22px;margin-bottom:20px}
.winner-photo{width:92px;height:92px;border-radius:50%;object-fit:cover;border:3px solid #c9a03a;box-shadow:0 0 0 3px #f7f4e6;flex-shrink:0}
.winner-avatar{width:92px;height:92px;border-radius:50%;background:linear-gradient(135deg,#0a5a33,#127846);color:#f7e6b0;font-family:'Playfair Display',serif;font-size:28px;font-weight:700;display:flex;align-items:center;justify-content:center;flex-shrink:0;border:3px solid #c9a03a}
.winner-details{flex:1}
.winner-name{font-family:'Playfair Display',Georgia,serif;font-size:25px;font-weight:800;color:#0a3f25;margin-bottom:3px;line-height:1.15}
.winner-adm{font-size:11.5px;color:#8a7c58;letter-spacing:.5px;margin-bottom:9px}
.winner-pos-badge{display:inline-block;background:<?= $candidate ? htmlspecialchars($posColor) : '#0a5a33' ?>;color:#fdf6df;padding:5px 16px;border:1px solid #c9a03a;font-family:'Cinzel',Georgia,serif;font-size:11px;font-weight:700;letter-spacing:1.4px;text-transform:uppercase;margin-bottom:9px}
.winner-meta{font-size:11.5px;color:#4b4536;line-height:1.85}
.winner-meta strong{color:#0a5a33;font-weight:700}
.winner-meta .ms{display:inline-block;margin:0 7px;color:#b8ab8a}

/* Proclamation */
.proclamation{border-top:1px solid #e6dfc8;border-bottom:1px solid #e6dfc8;padding:15px 6px;text-align:center;margin-bottom:20px}
.proclamation p{font-family:Georgia,serif;font-size:12.5px;color:#3f3a2c;line-height:1.9}
.proclamation strong{color:#0a5a33}

/* Info grid */
.info-grid{display:grid;grid-template-columns:1fr 1fr;border:1px solid #e6dfc8;margin-bottom:22px}
.info-cell{padding:10px 14px;border-right:1px solid #e6dfc8;border-bottom:1px solid #e6dfc8;background:rgba(255,255,255,.6)}
.info-cell .lbl{font-size:8.5px;font-weight:700;color:#9c8f6a;text-transform:uppercase;letter-spacing:1.6px;margin-bottom:3px}
.info-cell .val{font-size:12px;font-weight:600;color:#0a3f25}

/* QR + signatures */
.cert-footer-row{display:flex;gap:24px;align-items:flex-start;padding-top:4px}
.qr-block{text-align:center;flex-shrink:0;width:126px}
.qr-block img.qr-img{width:104px;height:104px;border:1px solid #c9a03a;padding:5px;background:#fff;display:block;margin:0 auto}
.qr-block .qr-lbl{font-size:8.5px;color:#8a7c58;margin-top:6px;line-height:1.55;letter-spacing:.2px}
.cert-seal{width:88px;height:88px;border-radius:50%;margin:14px auto 0;border:2px solid #c9a03a;background:radial-gradient(circle,#fdf3d6,#f7e7b8);display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;box-shadow:inset 0 0 0 3px #fffdf6}
.cert-seal img{width:30px;height:auto}
.cert-seal span{font-family:'Cinzel',Georgia,serif;font-size:5.6px;letter-spacing:.9px;color:#0a5a33;text-align:center;line-height:1.5;font-weight:700}
.cert-sigs{flex:1;display:grid;grid-template-columns:1fr 1fr;gap:22px 20px}
.sig-block{text-align:center}
.sig-line{border-bottom:1px solid #0a5a33;margin-bottom:5px;height:30px}
.sig-name{font-family:'Cinzel',Georgia,serif;font-size:9.5px;font-weight:700;color:#0a3f25;letter-spacing:.7px;text-transform:uppercase}
.sig-title{font-size:8.5px;color:#8a7c58;letter-spacing:.3px}
.cert-num{font-size:9px;color:#9c8f6a;margin-top:16px;text-align:center;letter-spacing:.9px}

/* Bottom band */
.cert-band{background:linear-gradient(90deg,#0a5a33,#127846,#0a5a33);height:12px;border-top:2px solid #f3b62b;border-bottom:2px solid #f3b62b}

/* ── Error state ─────────────────────────────────────────────────────── */
.error-page{text-align:center;padding:60px 30px;font-family:'Inter',sans-serif}
.error-page h2{font-size:22px;color:#0b2a4a;margin-bottom:10px}
.error-page p{color:#6b7280;font-size:14px}

/* ── Small screens (phones) ──────────────────────────────────────────── */
@media(max-width:640px){
    .toolbar{padding:10px 14px;gap:8px;flex-wrap:wrap}
    .toolbar h1{font-size:12px;line-height:1.35}
    .toolbar p{font-size:10px}
    .tb-btns{flex-wrap:wrap;gap:6px}
    .btn{padding:7px 12px;font-size:11px}
    .cert-wrap{max-width:100%;margin:14px auto 34px;padding:0 8px}
    .cert::before{inset:6px;border-width:2px}
    .cert::after{inset:11px}
    .corner{width:16px;height:16px}
    .corner.tl,.corner.tr{top:14px}
    .corner.bl,.corner.br{bottom:14px}
    .corner.tl,.corner.bl{left:14px}
    .corner.tr,.corner.br{right:14px}
    .cert-header{padding:20px 22px 0}
    .cert-crest{width:58px;margin-bottom:8px}
    .cert-uni-name{font-size:9.5px;letter-spacing:1.3px}
    .cert-motto{font-size:9px}
    .cert-divider{margin:10px auto 9px;gap:7px}
    .cert-title{font-size:23px;letter-spacing:0}
    .cert-subtitle{font-size:7.5px;letter-spacing:1.1px;line-height:1.6}
    .cert-body{padding:14px 18px 22px}
    .cert-presents{font-size:8.5px;letter-spacing:2px;margin:2px 0 10px}
    .winner-box{flex-direction:column;text-align:center;gap:10px;padding:14px 12px;margin-bottom:14px;border-left-width:3px}
    .winner-photo,.winner-avatar{width:68px;height:68px;font-size:21px}
    .winner-name{font-size:20px}
    .winner-adm{font-size:10px;margin-bottom:7px}
    .winner-pos-badge{font-size:8.5px;letter-spacing:.8px;padding:4px 10px;margin-bottom:7px}
    .winner-meta{font-size:10px;line-height:1.7}
    .winner-meta .ms{display:none}
    .winner-meta .mi{display:block}
    .proclamation{padding:10px 0;margin-bottom:14px}
    .proclamation p{font-size:10.5px;line-height:1.7}
    .info-grid{grid-template-columns:1fr;margin-bottom:16px}
    .info-cell{padding:8px 11px;border-right:none}
    .info-cell .lbl{font-size:7.5px;letter-spacing:1.2px}
    .info-cell .val{font-size:11px}
    .cert-footer-row{flex-direction:column;align-items:center;gap:14px}
    .qr-block{width:100%}
    .qr-block img.qr-img{width:86px;height:86px;padding:4px}
    .qr-block .qr-lbl{font-size:8px}
    .cert-seal{width:70px;height:70px;margin-top:10px}
    .cert-seal img{width:24px}
    .cert-seal span{font-size:4.8px}
    .cert-sigs{width:100%;grid-template-columns:1fr 1fr;gap:14px 10px}
    .sig-block[style]{margin-top:0!important}
    .sig-line{height:24px}
    .sig-name{font-size:8px;letter-spacing:.2px}
    .sig-title{font-size:7px}
    .cert-num{font-size:8px;margin-top:12px;line-height:1.6;word-break:break-word}
    .cert-band{height:9px}
}

/* ── Print ───────────────────────────────────────────────────────────── */
@media print{
    @page{size:A4;margin:8mm}
    body{background:#fff}
    .toolbar{display:none!important}
    .cert-wrap{max-width:100%;margin:0;padding:0}
    .cert{box-shadow:none;border:1px solid #d9cfae}
    .cert,.cert-header,.cert::before,.cert::after,.corner,.winner-pos-badge,.cert-seal,.cert-band{
        -webkit-print-color-adjust:exact;print-color-adjust:exact
    }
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
    <span class="corner tl"></span><span class="corner tr"></span>
    <span class="corner bl"></span><span class="corner br"></span>

    <!-- Header -->
    <div class="cert-header">
        <img src="<?= htmlspecialchars($logoFile) ?>" class="cert-crest" alt="SEKU logo">
        <div class="cert-uni-name">South Eastern Kenya University</div>
        <div class="cert-motto">Arid to Green … Transforming Lives</div>
        <div class="cert-divider"><i class="l"></i><b>◆</b><i class="r"></i></div>
        <div class="cert-title">Certificate of Election</div>
        <div class="cert-subtitle">Students Council Elections · <?= htmlspecialchars(preg_replace('/^.*?(\d{4}\/\d{4})$/u', '$1', $election['election_name'])) ?></div>
    </div>

    <div class="cert-body">
        <div class="cert-presents">This is to certify that</div>

        <!-- Winner info -->
        <div class="winner-box">
            <?php $winnerPhoto = candidatePhotoDataUri($candidate['passport_photo'] ?? null); ?>
            <?php if ($winnerPhoto): ?>
            <img src="<?= htmlspecialchars($winnerPhoto, ENT_QUOTES) ?>" class="winner-photo" alt="Passport photo">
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
                    <span class="mi"><strong>School:</strong> <?= htmlspecialchars((string)($candidate['school_name'] ?? 'Not recorded')) ?></span><span class="ms">|</span>
                    <span class="mi"><strong>Department:</strong> <?= htmlspecialchars((string)($candidate['dept_name'] ?? 'Not recorded')) ?></span><br>
                    <span class="mi"><strong>Year of Study:</strong> Year <?= $candidate['year_of_study'] ?></span><span class="ms">|</span>
                    <span class="mi"><strong>Gender:</strong> <?= htmlspecialchars($candidate['gender']) ?></span><span class="ms">|</span>
                    <span class="mi"><strong>Nationality:</strong> <?= htmlspecialchars($candidate['nationality'] ?? 'N/A') ?></span>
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
                of the <strong><?= htmlspecialchars((string)($candidate['dept_name'] ?? '')) ?></strong>,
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
                <img class="qr-img" src="<?= htmlspecialchars('https://api.qrserver.com/v1/create-qr-code/?size=110x110&data='.rawurlencode($qrData).'&bgcolor=ffffff&color=0a5a33&qzone=2&margin=0') ?>" alt="Verification QR Code">
                <div class="qr-lbl">Scan to verify · contains winner details<br><?= htmlspecialchars($certNum) ?></div>
                <div class="cert-seal">
                    <img src="<?= htmlspecialchars($logoFile) ?>" alt="">
                    <span>SEKU ELECTORAL<br>COMMISSION<br>OFFICIAL SEAL</span>
                </div>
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
