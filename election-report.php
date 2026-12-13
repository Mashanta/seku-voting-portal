<?php
session_start();
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: admin-login.php'); exit;
}

require_once 'db.php';
$db = getDB();

$election    = $db->query("SELECT * FROM elections WHERE is_active=1 LIMIT 1")->fetch();
$electionId  = $election ? (int)$election['election_id'] : 0;
$voteSession = $election['vote_session'] ?? 'none';
$generatedAt = date('l, j F Y \a\t g:i A');
$reportYear  = date('Y');

if (!$electionId) { die('<p style="font-family:sans-serif;padding:40px">No active election found.</p>'); }

// ── Big Six winners ──────────────────────────────────────────────────────────
$bsStmt = $db->prepare("
    SELECT c.candidate_id, c.passport_photo, c.vice_chair_name, c.vice_chair_admission,
           (s.first_name || ' ' || s.surname) AS full_name,
           s.admission_number, s.year_of_study, s.grade, s.gender, s.tribe, s.nationality,
           sc.school_name, d.dept_name,
           p.position_name, p.position_id,
           COUNT(v.vote_id) AS vote_count
    FROM candidates c
    JOIN students   s  ON c.student_id  = s.student_id
    JOIN positions  p  ON c.position_id = p.position_id
    LEFT JOIN schools    sc ON s.school_id = sc.school_id
    LEFT JOIN departments d ON s.dept_id   = d.dept_id
    LEFT JOIN votes v  ON v.candidate_id = c.candidate_id AND v.election_id = p.election_id
    WHERE p.election_id = ? AND p.position_type = 'Big Six' AND c.is_winner = 1
    GROUP BY c.candidate_id ORDER BY p.position_id
");
$bsStmt->execute([$electionId]);
$bigSixWinners = $bsStmt->fetchAll();

// ── Delegate winners ─────────────────────────────────────────────────────────
$delStmt = $db->prepare("
    SELECT c.candidate_id, ballot_candidate.position_id AS ballot_position_id,
           c.passport_photo,
           (s.first_name || ' ' || s.surname) AS full_name,
           s.admission_number, s.year_of_study, s.grade, s.gender,
           sc.school_name, d.dept_name,
           p.position_name,
           COUNT(v.vote_id) AS vote_count
    FROM candidate_ballot_positions ballot_candidate
    JOIN candidates c ON c.candidate_id=ballot_candidate.candidate_id
    JOIN students s ON c.student_id=s.student_id
    JOIN positions p ON p.position_id=ballot_candidate.position_id
    JOIN departments d ON d.dept_id=p.dept_id
    JOIN schools sc ON sc.school_id=d.school_id
    LEFT JOIN votes v ON v.candidate_id=c.candidate_id AND v.position_id=p.position_id
        AND v.election_id=p.election_id AND v.vote_session='session1'
        AND (v.is_spoilt IS NULL OR v.is_spoilt=0)
    WHERE ballot_candidate.election_id = ? AND p.position_type = 'Delegate'
      AND ballot_candidate.is_winner = 1
    GROUP BY c.candidate_id, p.position_id
    ORDER BY sc.school_name, d.dept_name, full_name
");
$delStmt->execute([$electionId]);
$delegateWinners = $delStmt->fetchAll();

// ── Group delegates by school ────────────────────────────────────────────────
$delegatesBySchool = [];
foreach ($delegateWinners as $d) {
    $delegatesBySchool[$d['school_name']][] = $d;
}

// ── Stats ────────────────────────────────────────────────────────────────────
$totalVoters  = (int)$db->prepare("SELECT COUNT(DISTINCT voter_id) FROM votes WHERE election_id=?")->execute([$electionId]) ? (int)$db->query("SELECT COUNT(DISTINCT voter_id) FROM votes WHERE election_id=$electionId")->fetchColumn() : 0;
$totalStudents = (int)$db->query("SELECT COUNT(*) FROM students")->fetchColumn();

// ── Build base URL for QR codes ──────────────────────────────────────────────
$proto   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$baseUrl = $proto . '://' . $_SERVER['HTTP_HOST'];

function certToken(int $candidateId, int $electionId, ?int $positionId = null): string {
    return generateCertificateAccessToken($candidateId, $electionId, $positionId);
}
function qrUrl(string $data, int $size = 160, string $color = '0b2a4a'): string {
    return 'https://api.qrserver.com/v1/create-qr-code/?size='.$size.'x'.$size
         . '&data=' . rawurlencode($data)
         . '&bgcolor=ffffff&color=' . $color . '&qzone=2&margin=0';
}

$reportQrData = $baseUrl . '/results.php';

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
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Election Results Report — <?= htmlspecialchars($election['election_name']) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<style>
/* ── Screen styles ──────────────────────────────────────────────────────── */
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:'Inter',Arial,sans-serif;background:#f0f2f5;color:#1a1a2e;font-size:13px}
.screen-toolbar{background:#0b2a4a;color:#fff;padding:14px 24px;display:flex;align-items:center;justify-content:space-between;gap:12px;position:sticky;top:0;z-index:100;box-shadow:0 2px 10px rgba(0,0,0,.3)}
.screen-toolbar h1{font-size:15px;font-weight:700}
.screen-toolbar p{font-size:11px;opacity:.7;margin-top:2px}
.tb-btns{display:flex;gap:10px}
.btn{display:inline-flex;align-items:center;gap:6px;padding:9px 18px;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;border:none;text-decoration:none;transition:.2s}
.btn-print{background:linear-gradient(135deg,#16a34a,#15803d);color:#fff}
.btn-print:hover{transform:translateY(-1px);box-shadow:0 4px 12px rgba(22,163,74,.3)}
.btn-back{background:rgba(255,255,255,.12);color:#fff;border:1px solid rgba(255,255,255,.25)}
.btn-back:hover{background:rgba(255,255,255,.2)}
.report-wrap{max-width:860px;margin:24px auto 60px;padding:0 16px}

/* ── Report document ────────────────────────────────────────────────────── */
.report{background:#fff;border-radius:14px;overflow:hidden;box-shadow:0 4px 20px rgba(0,0,0,.1)}

.report-header{background:linear-gradient(135deg,#053d22 0%,#0a5a33 55%,#127846 100%);color:#fff;padding:28px 40px 26px;display:flex;align-items:center;justify-content:space-between;border-bottom:4px solid #f3b62b}
.rh-left{flex:1}
.rh-brand{display:flex;align-items:center;gap:14px;margin-bottom:14px}
.rh-crest{width:58px;height:65px;flex-shrink:0;filter:drop-shadow(0 2px 4px rgba(0,0,0,.35))}
.rh-uni{font-size:13px;font-weight:800;letter-spacing:1.6px;text-transform:uppercase;color:#fff}
.rh-motto{font-family:Georgia,serif;font-style:italic;font-size:11px;color:#ffd75e;margin-top:3px}
.rh-title{font-size:21px;font-weight:800;margin-bottom:4px}
.rh-sub{font-size:12.5px;opacity:.85;margin-bottom:12px}
.rh-tags{display:flex;gap:8px;flex-wrap:wrap}
.rh-tag{background:rgba(255,255,255,.14);border:1px solid rgba(243,182,43,.55);padding:3px 10px;border-radius:20px;font-size:11px}
.rh-qr{text-align:center;padding-left:30px}
.rh-qr img{width:100px;height:100px;border-radius:8px;background:#fff;padding:6px}
.rh-qr p{font-size:10px;opacity:.7;margin-top:6px}

.report-body{padding:32px 40px}

/* ── Section headers ────────────────────────────────────────────────────── */
.sec-hdr{display:flex;align-items:center;gap:10px;margin-bottom:20px;padding-bottom:10px;border-bottom:2px solid #0a5a33}
.sec-hdr-icon{width:34px;height:34px;border-radius:8px;display:flex;align-items:center;justify-content:center;font-size:16px;flex-shrink:0}
.sec-hdr h2{font-size:16px;font-weight:800;color:#0a3f25}
.sec-hdr p{font-size:11px;color:#6b7280;margin-top:2px}

/* ── Big Six winner cards ───────────────────────────────────────────────── */
.bs-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:16px;margin-bottom:36px}
@media(max-width:700px){.bs-grid{grid-template-columns:1fr 1fr}}
.bs-card{border:2px solid #e5e7eb;border-radius:12px;padding:18px 14px;text-align:center;position:relative;background:#fafbfc}
.bs-card.has-winner{border-color:#0a5a33;background:linear-gradient(180deg,#f1f9f3,#fff)}
.bs-card-pos{font-size:10px;font-weight:700;color:#6b7280;text-transform:uppercase;letter-spacing:1px;margin-bottom:10px}
.bs-photo{width:70px;height:70px;border-radius:50%;object-fit:cover;border:3px solid #127846;margin:0 auto 10px;display:block}
.bs-avatar{width:70px;height:70px;border-radius:50%;background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;font-size:22px;font-weight:700;display:flex;align-items:center;justify-content:center;margin:0 auto 10px}
.bs-name{font-size:13px;font-weight:800;color:#0a3f25;margin-bottom:2px}
.bs-adm{font-size:10px;color:#6b7280;margin-bottom:4px}
.bs-votes{font-size:11px;color:#16a34a;font-weight:700;margin-bottom:10px}
.bs-qr{margin:8px auto 0}
.bs-qr img{width:80px;height:80px;border-radius:6px;border:1px solid #e5e7eb}
.bs-qr-label{font-size:9px;color:#9ca3af;margin-top:3px}
.winner-crown{position:absolute;top:-10px;left:50%;transform:translateX(-50%);font-size:18px}
.no-winner{color:#9ca3af;font-size:11px;font-style:italic;padding:20px 0}

/* ── Delegates table ────────────────────────────────────────────────────── */
.school-block{margin-bottom:24px}
.school-label{font-size:12px;font-weight:700;color:#0a3f25;background:#f1f9f3;padding:8px 12px;border-radius:6px;margin-bottom:8px;border-left:3px solid #127846}
.del-table{width:100%;border-collapse:collapse}
.del-table th{background:#f8fafc;font-size:10px;font-weight:700;color:#374151;text-transform:uppercase;letter-spacing:.5px;padding:8px 10px;text-align:left;border-bottom:1px solid #e5e7eb}
.del-table td{padding:8px 10px;border-bottom:1px solid #f3f4f6;font-size:12px;vertical-align:middle}
.del-table tr:last-child td{border-bottom:none}
.del-photo{width:30px;height:30px;border-radius:50%;object-fit:cover;border:1px solid #e5e7eb}
.del-avatar{width:30px;height:30px;border-radius:50%;background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;font-size:10px;font-weight:700;display:inline-flex;align-items:center;justify-content:center}
.del-qr-cell img{width:40px;height:40px;border-radius:4px;border:1px solid #e5e7eb}

/* ── Stats bar ──────────────────────────────────────────────────────────── */
.stats-bar{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;background:#f8fafc;border-radius:10px;padding:16px;margin-bottom:28px;border:1px solid #e5e7eb}
.stat-item{text-align:center}
.stat-item .n{font-size:24px;font-weight:800;color:#0a5a33}
.stat-item .l{font-size:10px;color:#6b7280;text-transform:uppercase;letter-spacing:.5px;margin-top:2px}

/* ── Report footer ──────────────────────────────────────────────────────── */
.report-footer{background:#f7fbf8;border-top:3px solid #127846;padding:18px 40px;display:flex;align-items:center;justify-content:space-between;font-size:11px;color:#6b7280}
.rf-seal{font-size:11px;color:#0a5a33;font-weight:700;letter-spacing:.4px}

/* ── PRINT overrides ────────────────────────────────────────────────────── */
@media print {
    @page{size:A4;margin:12mm}
    body{background:#fff;font-size:11px}
    .screen-toolbar{display:none!important}
    .report-wrap{max-width:100%;margin:0;padding:0}
    .report{border-radius:0;box-shadow:none}
    .bs-grid{grid-template-columns:repeat(3,1fr)}
    .report-header{-webkit-print-color-adjust:exact;print-color-adjust:exact}
    .bs-card.has-winner{-webkit-print-color-adjust:exact;print-color-adjust:exact}
    .school-label{-webkit-print-color-adjust:exact;print-color-adjust:exact}
    .del-table th{-webkit-print-color-adjust:exact;print-color-adjust:exact}
    .stats-bar{-webkit-print-color-adjust:exact;print-color-adjust:exact}
    .page-break{page-break-before:always}
}
</style>
</head>
<body>

<!-- Screen toolbar (hidden when printing) -->
<div class="screen-toolbar">
    <div>
        <h1>📊 Election Results Report</h1>
        <p><?= htmlspecialchars($election['election_name']) ?></p>
    </div>
    <div class="tb-btns">
        <a href="admin-dashboard.php" class="btn btn-back">← Dashboard</a>
        <button class="btn btn-print" onclick="window.print()">🖨️ Print / Download PDF</button>
    </div>
</div>

<div class="report-wrap">
<div class="report">

    <!-- Report header -->
    <div class="report-header">
        <div class="rh-left">
            <div class="rh-brand">
                <img src="<?= htmlspecialchars($logoFile) ?>" class="rh-crest" alt="SEKU logo">
                <div>
                    <div class="rh-uni">South Eastern Kenya University</div>
                    <div class="rh-motto">Arid to Green … Transforming Lives</div>
                </div>
            </div>
            <div class="rh-title"><?= htmlspecialchars($election['election_name']) ?></div>
            <div class="rh-sub">Official Election Results — South Eastern Kenya University</div>
            <div class="rh-tags">
                <span class="rh-tag">📅 Generated: <?= $generatedAt ?></span>
                <span class="rh-tag">📋 Status: <?= ucwords(str_replace('_',' ', $voteSession)) ?></span>
                <span class="rh-tag">🏆 <?= count($bigSixWinners) ?> Big Six Winners</span>
                <span class="rh-tag">👥 <?= count($delegateWinners) ?> Delegate Winners</span>
            </div>
        </div>
        <div class="rh-qr">
            <img src="<?= htmlspecialchars(qrUrl($reportQrData, 100)) ?>" alt="QR Code">
            <p>Scan to view<br>live results</p>
        </div>
    </div>

    <div class="report-body">

        <!-- Stats bar -->
        <div class="stats-bar">
            <div class="stat-item"><div class="n"><?= count($bigSixWinners) ?></div><div class="l">Big Six Winners</div></div>
            <div class="stat-item"><div class="n"><?= count($delegateWinners) ?></div><div class="l">Delegate Winners</div></div>
            <div class="stat-item"><div class="n"><?= $totalStudents ?></div><div class="l">Registered Students</div></div>
            <div class="stat-item"><div class="n"><?= count($delegatesBySchool) ?></div><div class="l">Schools Represented</div></div>
        </div>

        <!-- ── Big Six Winners ──────────────────────────────────────────── -->
        <div class="sec-hdr">
            <div class="sec-hdr-icon" style="background:#0b2a4a;color:#f4b400">🏆</div>
            <div>
                <h2>Big Six Student Council — Elected Officers</h2>
                <p>Elected by winning delegates in Session 2 voting</p>
            </div>
        </div>

        <div class="bs-grid">
        <?php
        $bsPositions = ['Chairperson','Secretary General','Treasurer / Finance Secretary','Academic Secretary','Social Welfare Secretary','Satellite Representative'];
        $bsWinnerMap = [];
        foreach ($bigSixWinners as $w) $bsWinnerMap[$w['position_name']] = $w;

        foreach ($bsPositions as $posName):
            $w = $bsWinnerMap[$posName] ?? null;
            $ini = $w ? strtoupper(substr(explode(' ',$w['full_name'])[0],0,1).substr(explode(' ',$w['full_name'],2)[1]??'',0,1)) : '?';
            $verifyUrl = $w ? ($baseUrl . '/verify-winner.php?cid=' . $w['candidate_id']
                . '&eid=' . $electionId . '&tok=' . certToken($w['candidate_id'], $electionId)) : '';
        ?>
        <div class="bs-card <?= $w ? 'has-winner' : '' ?>">
            <?php if ($w): ?>
            <div class="winner-crown">👑</div>
            <?php endif; ?>
            <div class="bs-card-pos"><?= htmlspecialchars($posName) ?></div>
            <?php if ($w): ?>
                <?php $bsPhoto = candidatePhotoDataUri($w['passport_photo'] ?? null); ?>
                <?php if ($bsPhoto): ?>
                <img src="<?= htmlspecialchars($bsPhoto, ENT_QUOTES) ?>" class="bs-photo" alt="Passport photo">
                <?php else: ?>
                <div class="bs-avatar"><?= $ini ?></div>
                <?php endif; ?>
                <div class="bs-name"><?= htmlspecialchars($w['full_name']) ?></div>
                <div class="bs-adm"><?= htmlspecialchars($w['admission_number']) ?></div>
                <div class="bs-adm"><?= htmlspecialchars((string)($w['school_name'] ?? 'School not recorded')) ?><?= !empty($w['dept_name']) ? ' · ' . htmlspecialchars($w['dept_name']) : '' ?></div>
                <div class="bs-adm">Year <?= (int)$w['year_of_study'] ?> · <?= htmlspecialchars((string)($w['gender'] ?? '')) ?><?= !empty($w['nationality']) ? ' · ' . htmlspecialchars($w['nationality']) : '' ?></div>
                <div class="bs-votes">🗳️ <?= (int)$w['vote_count'] ?> vote(s)</div>
                <?php if (!empty($w['vice_chair_name'])): ?>
                <div style="font-size:10px;color:#1e40af;margin-bottom:6px">VC: <?= htmlspecialchars($w['vice_chair_name']) ?></div>
                <?php endif; ?>
                <div class="bs-qr">
                    <img src="<?= htmlspecialchars(qrUrl($verifyUrl, 80)) ?>" alt="Verify QR">
                    <div class="bs-qr-label">Scan to verify</div>
                </div>
            <?php else: ?>
                <div class="no-winner">No winner yet</div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        </div>

        <!-- ── Delegate Winners ─────────────────────────────────────────── -->
        <?php if (!empty($delegateWinners)): ?>
        <div class="page-break"></div>
        <div class="sec-hdr" style="margin-top:8px">
            <div class="sec-hdr-icon" style="background:#2563eb;color:#fff">👥</div>
            <div>
                <h2>Elected Department Delegates</h2>
                <p>Elected by all registered students in Session 1 voting</p>
            </div>
        </div>

        <?php foreach ($delegatesBySchool as $schoolName => $delegates): ?>
        <div class="school-block">
            <div class="school-label">🎓 <?= htmlspecialchars($schoolName) ?></div>
            <table class="del-table">
                <thead>
                    <tr>
                        <th></th>
                        <th>Name</th>
                        <th>Adm. No.</th>
                        <th>Department</th>
                        <th>Year</th>
                        <th>Votes</th>
                        <th>Certificate</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($delegates as $d):
                    $ini = strtoupper(substr(explode(' ',$d['full_name'])[0],0,1).substr(explode(' ',$d['full_name'],2)[1]??'',0,1));
                    $verifyUrl = $baseUrl . '/verify-winner.php?cid=' . $d['candidate_id']
                        . '&eid=' . $electionId
                        . '&pos=' . (int)$d['ballot_position_id']
                        . '&tok=' . certToken($d['candidate_id'], $electionId, (int)$d['ballot_position_id']);
                ?>
                <tr>
                    <td>
                        <?php $delPhoto = candidatePhotoDataUri($d['passport_photo'] ?? null); ?>
                        <?php if ($delPhoto): ?>
                        <img src="<?= htmlspecialchars($delPhoto, ENT_QUOTES) ?>" class="del-photo" alt="Passport photo">
                        <?php else: ?>
                        <div class="del-avatar"><?= $ini ?></div>
                        <?php endif; ?>
                    </td>
                    <td style="font-weight:600;color:#0b2a4a"><?= htmlspecialchars($d['full_name']) ?></td>
                    <td><?= htmlspecialchars($d['admission_number']) ?></td>
                    <td><?= htmlspecialchars($d['dept_name']) ?></td>
                    <td>Year <?= $d['year_of_study'] ?></td>
                    <td style="font-weight:700;color:#16a34a"><?= (int)$d['vote_count'] ?></td>
                    <td class="del-qr-cell">
                        <img src="<?= htmlspecialchars(qrUrl($verifyUrl, 40)) ?>" alt="QR">
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>

    </div><!-- /report-body -->

    <!-- Report footer -->
    <div class="report-footer">
        <div>
            <div class="rf-seal">SEKU Electoral Commission — Official Document</div>
            <div style="margin-top:3px">South Eastern Kenya University, Kitui · elections@seku.ac.ke</div>
        </div>
        <div style="text-align:right">
            <div>Generated: <?= $generatedAt ?></div>
            <div style="margin-top:2px;color:#0b2a4a;font-weight:600">Verify any QR code at: <?= $baseUrl ?>/verify-winner.php</div>
        </div>
    </div>

</div><!-- /report -->
</div><!-- /report-wrap -->

</body>
</html>
