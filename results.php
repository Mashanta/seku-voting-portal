<?php
if (session_status() === PHP_SESSION_NONE) session_start();

$isAdminView   = isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
$isStudentView = isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true;

if (!$isAdminView && !$isStudentView) {
    header('Location: public-results.php'); exit;
}

require_once 'db.php';
$db = getDB();

// Populate user info — use admin placeholder if no student session
$userId         = $isStudentView ? (int)$_SESSION['user_id'] : 0;
$firstName      = $isAdminView  ? 'Admin'                    : ($_SESSION['first_name'] ?? '');
$lastName       = $isAdminView  ? ($_SESSION['admin_username'] ?? '') : ($_SESSION['last_name'] ?? '');
$userSchoolCode = $isStudentView ? ($_SESSION['school_code'] ?? '')        : '';
$userDeptId     = $isStudentView ? (int)($_SESSION['dept_id'] ?? 0)        : 0;
$userDeptName   = $isStudentView ? ($_SESSION['department_name'] ?? '')    : 'Electoral Commission';
$userSchoolName = $isStudentView ? ($_SESSION['school_name'] ?? '')        : 'SEKU Administration';
$admissionNum   = $isStudentView ? ($_SESSION['admission_number'] ?? '')   : '';

$schoolColors = getSchoolColorMap();
$bigSixRules  = getBigSixSeatRules();
$initials     = strtoupper(substr($firstName,0,1).substr($lastName,0,1));
$userColor    = $schoolColors[$userSchoolCode] ?? '#0b2a4a';

// ── Initial server-side data load (for first render) ──────────────────────────
$vInfo       = getVoteSession($db);
$election    = $vInfo['election'];
$electionId  = $vInfo['election_id'];
$voteSession = $vInfo['session'];
$session1ResultsPublished = $election && (int)($election['session1_results_published'] ?? 0) === 1;
$session2ResultsPublished = $election && (int)($election['session2_results_published'] ?? 0) === 1;
$electionYear = getElectionAcademicYear($db, $election);

$totalStudents = (int)$db->query("SELECT COUNT(*) FROM students")->fetchColumn();
$totalCandidates = $electionId ? (int)$db->prepare("SELECT COUNT(*) FROM candidates c JOIN positions p ON c.position_id=p.position_id WHERE p.election_id=? AND c.application_status='Approved'")->execute([$electionId]) ? 0 : 0 : 0;
$tcStmt = $db->prepare("SELECT COUNT(*) as c FROM candidates c JOIN positions p ON c.position_id=p.position_id WHERE p.election_id=? AND c.application_status='Approved'");
if ($electionId) { $tcStmt->execute([$electionId]); $totalCandidates = (int)$tcStmt->fetch()['c']; }

$iconMap  = ['crown'=>'👑','pen-tool'=>'✒️','coins'=>'💰','book-open'=>'📖','heart-handshake'=>'🤝','map-pin'=>'📍'];
$emojiWin = ['🥇','🥈','🥉','4️⃣','5️⃣','6️⃣'];

$sessionLabels = [
    'none'            => ['text'=>'Applications Phase','color'=>'#6b7280','dot'=>'#d1d5db'],
    'session1'        => ['text'=>'Session 1 LIVE — Delegate Voting','color'=>'#16a34a','dot'=>'#22c55e'],
    'session1_closed' => ['text'=>'Session 1 Closed — Computing Delegates','color'=>'#d97706','dot'=>'#f59e0b'],
    'session2'        => ['text'=>'Session 2 LIVE — Big Six Voting','color'=>'#2563eb','dot'=>'#3b82f6'],
    'session2_closed' => ['text'=>'Elections Complete — Results Awaiting Announcement','color'=>'#7c3aed','dot'=>'#a855f7'],
];
$sLabel = $sessionLabels[$voteSession] ?? $sessionLabels['none'];
$isLive = in_array($voteSession, ['session1','session2']);
$isFinal = ($voteSession === 'session2_closed');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Live Results — SEKU Voting Portal</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
<script src="https://unpkg.com/lucide@latest"></script>
<style>
*{margin:0;padding:0;box-sizing:border-box;font-family:'Inter',sans-serif}
body{display:flex;background:#f0f2f5;min-height:100vh}

/* ── Sidebar ───────────────────────────────────────────────────────────────── */
.sidebar{width:198px;min-height:100vh;background:linear-gradient(180deg,#0b2a4a,#081f36);color:#fff;padding:16px 12px;position:fixed;top:0;left:0;display:flex;flex-direction:column;z-index:100;box-shadow:4px 0 20px rgba(0,0,0,.15)}
.logo{display:flex;align-items:center;gap:10px;margin-bottom:24px}
.logo-box{width:34px;height:34px;background:linear-gradient(135deg,#f4b400,#ffcc33);border-radius:9px;display:flex;align-items:center;justify-content:center}
.logo-box i{color:#0b2a4a;width:18px;height:18px}
.logo-text{font-size:14px;font-weight:700}
.logo-text span{display:block;font-size:9px;font-weight:400;color:#9fb3c8;text-transform:uppercase;letter-spacing:1px}
.nav-section{margin-bottom:8px;font-size:9px;color:#9fb3c8;text-transform:uppercase;letter-spacing:1px;padding:0 6px}
.nav a{display:flex;align-items:center;gap:9px;padding:9px 10px;color:#cfd8e3;text-decoration:none;border-radius:8px;margin-bottom:2px;transition:.2s;font-size:12px;font-weight:500}
.nav a:hover,.nav a.active{background:rgba(255,255,255,.12);color:#fff}
.nav a i{width:16px;height:16px;flex-shrink:0}
.user-section{margin-top:auto;border-top:1px solid rgba(255,255,255,.1);padding-top:14px}
.user-card{display:flex;align-items:center;gap:10px;margin-bottom:10px}
.user-avatar{width:36px;height:36px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700;color:#0b2a4a;font-size:12px;flex-shrink:0}
.user-name{font-size:12px;font-weight:600;color:#fff}
.user-sub{font-size:10px;color:#9fb3c8}
.user-admission{font-size:10px;color:#f4b400;font-weight:600;font-family:monospace;margin-top:3px;background:rgba(244,180,0,.1);padding:2px 6px;border-radius:4px;display:inline-block}
.logout-btn{width:100%;display:flex;align-items:center;gap:7px;background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.15);color:#fff;padding:8px 12px;border-radius:7px;cursor:pointer;font-size:12px;transition:.2s}
.logout-btn:hover{background:rgba(220,38,38,.7);border-color:transparent}
.logout-btn i{width:14px;height:14px}

/* ── Main ──────────────────────────────────────────────────────────────────── */
.main{margin-left:198px;width:calc(100% - 198px);padding:24px;min-height:100vh}

/* ── Phones and small tablets: sidebar becomes a compact top bar ────────────── */
@media(max-width:900px){
    body{display:block}
    .sidebar{position:sticky;width:100%;min-height:0;height:auto;padding:10px 12px;flex-direction:row;flex-wrap:wrap;align-items:center;gap:8px;box-shadow:0 2px 10px rgba(0,0,0,.18)}
    .logo{margin-bottom:0;min-width:0;flex:1 1 auto}
    .logo-box{width:28px;height:28px;border-radius:7px}
    .logo-box i{width:15px;height:15px}
    .logo-text{font-size:12px;line-height:1.2}
    .nav-section{display:none}
    .nav{order:4;width:100%;display:flex;gap:6px;overflow-x:auto;padding:2px 0 8px;-webkit-overflow-scrolling:touch;scrollbar-width:thin;scrollbar-color:rgba(255,255,255,.28) transparent}
    .nav::-webkit-scrollbar{height:4px}
    .nav::-webkit-scrollbar-thumb{background:rgba(255,255,255,.28);border-radius:99px}
    .nav::-webkit-scrollbar-track{background:transparent}
    .nav a{margin-bottom:0;flex:0 0 auto;white-space:nowrap;padding:7px 10px;font-size:11.5px;background:rgba(255,255,255,.07)}
    .user-section{margin:0;border:0;padding:0;display:flex;align-items:center;gap:8px;flex:0 0 auto}
    .user-card{margin-bottom:0;gap:8px}
    .user-avatar{width:28px;height:28px;font-size:11px}
    .user-name{font-size:11px;line-height:1.3}
    .user-sub,.user-role,.user-admission{display:none}
    .logout-btn{width:auto;padding:6px 9px;font-size:11px;gap:5px;white-space:nowrap}
    .main{margin-left:0;width:100%;padding:16px 12px}
    .page-header h1{font-size:19px}
}
@media(max-width:560px){
    .user-card>div:not(.user-avatar){display:none}
    .nav a{font-size:11px;padding:6px 9px}
    .main{padding:14px 10px}
}

/* ── Live status bar ───────────────────────────────────────────────────────── */
.live-bar{display:flex;align-items:center;gap:12px;background:#fff;border-radius:12px;padding:12px 18px;margin-bottom:20px;box-shadow:0 2px 8px rgba(0,0,0,.06)}
.pulse-dot{width:10px;height:10px;border-radius:50%;flex-shrink:0;position:relative}
.pulse-dot::after{content:'';position:absolute;inset:-3px;border-radius:50%;animation:pulse 1.5s ease-out infinite;opacity:.6}
@keyframes pulse{0%{transform:scale(1);opacity:.6}70%{transform:scale(2);opacity:0}100%{opacity:0}}
.live-label{font-size:13px;font-weight:700;flex:1}
.live-time{font-size:11px;color:#9ca3af;font-family:monospace}
.live-badge{display:inline-flex;align-items:center;gap:5px;background:#dc2626;color:#fff;padding:3px 10px;border-radius:20px;font-size:10px;font-weight:800;letter-spacing:.5px;text-transform:uppercase}
.live-badge.finished{background:#7c3aed}
.refresh-info{font-size:11px;color:#9ca3af;display:flex;align-items:center;gap:4px}
.refresh-info i{width:12px;height:12px}

/* ── Stats grid ────────────────────────────────────────────────────────────── */
.stats-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:12px;margin-bottom:22px}
.stat-card{background:#fff;border-radius:12px;padding:16px 18px;box-shadow:0 2px 6px rgba(0,0,0,.05);border-left:4px solid transparent;transition:.3s}
.stat-card .sn{font-size:28px;font-weight:900;color:#0b2a4a;line-height:1;transition:.4s}
.stat-card .sl{font-size:11px;color:#6c7a89;margin-top:4px}
.stat-card .sp{font-size:10px;margin-top:3px;font-weight:600}
.sc-blue{border-color:#3b82f6} .sc-blue .sp{color:#3b82f6}
.sc-green{border-color:#10b981} .sc-green .sp{color:#10b981}
.sc-purple{border-color:#7c3aed} .sc-purple .sp{color:#7c3aed}
.sc-gold{border-color:#f59e0b} .sc-gold .sp{color:#f59e0b}
.sc-red{border-color:#ef4444} .sc-red .sp{color:#ef4444}

/* ── Tabs ──────────────────────────────────────────────────────────────────── */
.tabs{display:flex;gap:6px;margin-bottom:20px;background:#fff;border-radius:10px;padding:6px;box-shadow:0 2px 6px rgba(0,0,0,.06);width:fit-content}
.tab-btn{padding:8px 22px;border:none;border-radius:7px;cursor:pointer;font-size:13px;font-weight:500;transition:.2s;background:transparent;color:#6c7a89;display:flex;align-items:center;gap:6px}
.tab-btn.active{background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;font-weight:700}
.tab-btn i{width:14px;height:14px}
.tab-panel{display:none}
.tab-panel.active{display:block}

/* ══ BIG SIX RESULTS BOARD ════════════════════════════════════════════════════ */
/* Winner declared header */
.elected-banner{background:linear-gradient(135deg,#0b2a4a,#1e3f6b);border-radius:16px;padding:24px;margin-bottom:20px;text-align:center;position:relative;overflow:hidden}
.elected-banner::before{content:'';position:absolute;inset:0;background:url("data:image/svg+xml,%3Csvg width='60' height='60' viewBox='0 0 60 60' xmlns='http://www.w3.org/2000/svg'%3E%3Cg fill='none' fill-rule='evenodd'%3E%3Cg fill='%23ffffff' fill-opacity='0.03'%3E%3Cpath d='M36 34v-4h-2v4h-4v2h4v4h2v-4h4v-2h-4zm0-30V0h-2v4h-4v2h4v4h2V6h4V4h-4zM6 34v-4H4v4H0v2h4v4h2v-4h4v-2H6zM6 4V0H4v4H0v2h4v4h2V6h4V4H6z'/%3E%3C/g%3E%3C/g%3E%3C/svg%3E")}
.elected-banner h2{color:#f4b400;font-size:13px;font-weight:700;text-transform:uppercase;letter-spacing:2px;margin-bottom:6px;display:flex;align-items:center;justify-content:center;gap:8px}
.elected-banner p{color:rgba(255,255,255,.7);font-size:13px}

/* Position card */
.bs-pos-card{background:#fff;border-radius:14px;margin-bottom:20px;box-shadow:0 2px 10px rgba(0,0,0,.07);overflow:hidden;border:2px solid transparent;transition:.3s}
.bs-pos-card.is-final{border-color:#10b981}
.bs-pos-hdr{padding:16px 20px;display:flex;align-items:center;gap:12px;color:#fff}
.bs-pos-icon{width:44px;height:44px;border-radius:12px;background:rgba(255,255,255,.2);display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0}
.bs-pos-info h2{font-size:14px;font-weight:700}
.bs-pos-info p{font-size:11px;opacity:.8;margin-top:1px}
.bs-pos-badge{margin-left:auto;display:flex;flex-direction:column;align-items:flex-end;gap:3px}
.bs-total-votes{font-size:11px;font-weight:700;opacity:.9}
.live-vote-badge{background:rgba(255,255,255,.2);padding:2px 8px;border-radius:12px;font-size:10px;font-weight:700;display:flex;align-items:center;gap:4px}

/* Candidate board */
.bs-pos-body{padding:16px 20px}
.bs-cand-row{display:flex;align-items:center;gap:12px;padding:12px;border-radius:10px;margin-bottom:8px;background:#f8fafc;border:1.5px solid transparent;transition:.35s;position:relative;overflow:hidden}
.bs-cand-row:last-child{margin-bottom:0}
.bs-cand-row.is-leader{background:linear-gradient(90deg,#f0fdf4,#f8fafc);border-color:#10b981}
.bs-cand-row.is-elected{background:linear-gradient(90deg,#ecfdf5,#f0fdf4);border-color:#059669;box-shadow:0 2px 12px rgba(5,150,105,.1)}

/* Rank medal */
.bs-rank{width:30px;height:30px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:15px;flex-shrink:0}

/* Photo */
.bs-photo{width:48px;height:48px;border-radius:50%;background:#e5e7eb;display:flex;align-items:center;justify-content:center;font-size:14px;font-weight:700;color:#6b7280;overflow:hidden;flex-shrink:0;border:2px solid transparent;transition:.3s}
.bs-photo.leader-photo{border-color:#10b981}
.bs-photo img{width:100%;height:100%;object-fit:cover;border-radius:50%}

/* Info */
.bs-info{flex:1;min-width:0}
.bs-name{font-size:13px;font-weight:700;color:#0b2a4a;display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.bs-meta{font-size:10px;color:#6b7280;margin-top:1px}
.bs-vc{font-size:10px;color:#1e40af;display:flex;align-items:center;gap:3px;margin-top:2px}
.bs-vc i{width:10px;height:10px}

/* Vote count + bar */
.bs-vote-section{display:flex;flex-direction:column;align-items:flex-end;gap:4px;min-width:140px}
.bs-vote-number{font-size:26px;font-weight:900;color:#0b2a4a;line-height:1;transition:.4s}
.bs-vote-label{font-size:9px;color:#9ca3af;text-transform:uppercase;letter-spacing:.5px}
.bs-vote-pct{font-size:11px;font-weight:700;color:#6b7280;margin-top:1px;transition:.4s}
.bs-bar-wrap{width:100%;height:8px;background:#f3f4f6;border-radius:4px;overflow:hidden;margin-top:2px}
.bs-bar{height:100%;border-radius:4px;transition:width .6s cubic-bezier(.4,0,.2,1)}

/* Status tags */
.status-tag{font-size:10px;font-weight:800;padding:3px 10px;border-radius:20px;text-transform:uppercase;letter-spacing:.3px;flex-shrink:0;white-space:nowrap}
.tag-elected{background:linear-gradient(135deg,#059669,#10b981);color:#fff;box-shadow:0 2px 8px rgba(16,185,129,.3)}
.tag-leading{background:#fef3c7;color:#92400e;border:1px solid #fde68a}
.tag-trailing{background:#f3f4f6;color:#9ca3af}
.tag-tied{background:#ede9fe;color:#5b21b6}
.tag-no-votes{background:#f3f4f6;color:#d1d5db}

/* Elected badge strip */
.elected-strip{display:flex;align-items:center;gap:6px;background:linear-gradient(90deg,#059669,#10b981);padding:5px 12px;border-radius:0 0 8px 8px;font-size:11px;font-weight:700;color:#fff;margin:-12px -12px 8px -12px;position:relative;z-index:1}
.elected-strip i{width:13px;height:13px}

/* No votes state */
.no-votes-state{text-align:center;padding:20px;color:#9ca3af;font-size:12px}

/* ── Winners proclamation (final) ─────────────────────────────────────────── */
.proclamation{background:linear-gradient(135deg,#0b2a4a,#1a3a5c);border-radius:14px;padding:28px;margin-bottom:20px;text-align:center;box-shadow:0 4px 20px rgba(11,42,74,.2)}
.proclamation h2{color:#f4b400;font-size:20px;font-weight:900;margin-bottom:4px}
.proclamation p{color:rgba(255,255,255,.7);font-size:13px;margin-bottom:20px}
.winners-row{display:flex;flex-wrap:wrap;gap:12px;justify-content:center}
.winner-card{background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.15);border-radius:12px;padding:16px 20px;text-align:center;min-width:140px;max-width:180px;flex:1;transition:.2s}
.winner-card:hover{background:rgba(255,255,255,.12);transform:translateY(-2px)}
.winner-emoji{font-size:28px;margin-bottom:8px}
.winner-pos-name{font-size:10px;color:#f4b400;text-transform:uppercase;letter-spacing:1px;font-weight:700;margin-bottom:4px}
.winner-name{font-size:13px;color:#fff;font-weight:700;line-height:1.3;margin-bottom:2px}
.winner-sub{font-size:10px;color:rgba(255,255,255,.5)}
.winner-photo-circle{width:56px;height:56px;border-radius:50%;background:#e5e7eb;margin:0 auto 8px;display:flex;align-items:center;justify-content:center;font-size:16px;font-weight:700;color:#0b2a4a;overflow:hidden;border:2px solid #f4b400}
.winner-photo-circle img{width:100%;height:100%;object-fit:cover;border-radius:50%}

/* ── Delegate results (compact) ────────────────────────────────────────────── */
.del-section{margin-bottom:16px}
.del-school-hdr{display:flex;align-items:center;gap:10px;padding:10px 14px;border-radius:10px 10px 0 0;color:#fff;cursor:pointer;user-select:none}
.del-school-body{background:#fff;border-radius:0 0 10px 10px;border:1px solid #e5e7eb;border-top:none;padding:10px}
.del-school-body.collapsed{display:none}
.del-pos-row{display:flex;align-items:center;gap:8px;padding:7px 10px;border-radius:7px;margin-bottom:4px;background:#f8fafc;border:1px solid transparent}
.del-pos-row:last-child{margin-bottom:0}
.del-pos-row.del-winner{border-color:#10b981;background:#f0fdf4}
.del-rank{width:20px;text-align:center;font-size:11px;font-weight:700;flex-shrink:0;color:#9ca3af}
.del-rank.gold{color:#d97706}
.del-photo-sm{width:28px;height:28px;border-radius:50%;background:#e5e7eb;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:#6b7280;flex-shrink:0;overflow:hidden}
.del-photo-sm img{width:100%;height:100%;object-fit:cover;border-radius:50%}
.del-name{flex:1;font-size:11px;font-weight:600;color:#1f2937}
.del-votes{font-size:12px;font-weight:800;color:#0b2a4a;min-width:28px;text-align:right}
.del-bar-mini{flex:1;max-width:80px;height:4px;background:#f3f4f6;border-radius:2px;overflow:hidden}
.del-bar-fill{height:100%;border-radius:2px;transition:width .5s}
.del-dept-label{font-size:10px;color:#9ca3af;flex-shrink:0;display:flex;align-items:center;gap:3px}
.del-dept-label.user-dept{color:#3b82f6;font-weight:600}
.del-winner-tag{font-size:9px;background:#d1fae5;color:#065f46;padding:1px 6px;border-radius:8px;font-weight:700;flex-shrink:0}
.del-dept-hdr{font-size:11px;font-weight:700;color:#374151;padding:6px 2px 4px;display:flex;align-items:center;gap:6px;border-bottom:1px solid #f3f4f6;margin-bottom:6px}
.del-dept-badge{padding:1px 8px;border-radius:12px;font-size:9px;font-weight:700;color:#fff}

/* ── Alert banner ──────────────────────────────────────────────────────────── */
.alert-banner{border-radius:10px;padding:12px 16px;margin-bottom:18px;font-size:12px;display:flex;align-items:flex-start;gap:10px}
.alert-banner i{width:16px;height:16px;flex-shrink:0;margin-top:1px}
.alert-info{background:#eff6ff;border:1px solid #93c5fd;color:#1e40af}
.alert-success{background:#d1fae5;border:1px solid #6ee7b7;color:#065f46}
.alert-warning{background:#fefce8;border:1px solid #fbbf24;color:#78350f}

/* ── Number animations ─────────────────────────────────────────────────────── */
@keyframes countUp{from{opacity:0;transform:translateY(4px)}to{opacity:1;transform:translateY(0)}}
.animated{animation:countUp .3s ease-out}

/* ── Confetti stars (for final results) ────────────────────────────────────── */
.confetti-star{position:fixed;pointer-events:none;font-size:18px;z-index:9999;animation:fallStar 3s ease-out forwards}
@keyframes fallStar{0%{opacity:1;transform:translateY(-20px) rotate(0deg)}100%{opacity:0;transform:translateY(90vh) rotate(360deg)}}
</style>
</head>
<body>

<!-- ── SIDEBAR ──────────────────────────────────────────────────────────────── -->
<div class="sidebar">
    <div class="logo">
        <div class="logo-box"><i data-lucide="check-square"></i></div>
        <div class="logo-text">SEKU <span>Voting Portal</span></div>
    </div>
    <p class="nav-section">Navigation</p>
    <nav class="nav">
        <?php if ($isAdminView): ?>
        <a href="admin-dashboard.php"><i data-lucide="layout-dashboard"></i> Admin Dashboard</a>
        <a href="election-report.php" target="_blank"><i data-lucide="file-text"></i> Results Report PDF</a>
        <a href="candidates-list.php"><i data-lucide="users"></i> View Candidates</a>
        <a href="results.php" class="active"><i data-lucide="bar-chart-2"></i> Live Results</a>
        <a href="public-results.php" target="_blank"><i data-lucide="tv-2"></i> Public Results Board</a>
        <?php else: ?>
        <a href="vote-cast.php"><i data-lucide="vote"></i> Session 1 — Delegates</a>
        <a href="big-six-vote.php"><i data-lucide="star"></i> Session 2 — Big Six</a>
        <a href="candidate.php"><i data-lucide="user-check"></i> Apply as Candidate</a>
        <a href="candidate.php#constitutions"><i data-lucide="book-open"></i> SEKU Constitutions</a>
        <a href="report-to-school.php"><i data-lucide="clipboard-check"></i> Report to School</a>
        <a href="candidates-list.php"><i data-lucide="users"></i> View Candidates</a>
        <a href="results.php" class="active"><i data-lucide="bar-chart-2"></i> Results</a>
        <a href="public-results.php" target="_blank"><i data-lucide="tv-2"></i> Public Results Board</a>
        <a href="admin-dashboard.php" style="margin-top:6px;border-top:1px solid rgba(255,255,255,.1);padding-top:10px;opacity:.75"><i data-lucide="shield-check"></i> Admin Portal</a>
        <?php endif; ?>
    </nav>
    <div class="user-section">
        <div class="user-card">
            <?php if ($isAdminView): ?>
            <div class="user-avatar" style="background:linear-gradient(135deg,#f4b400,#d97706);color:#0b2a4a">AD</div>
            <div>
                <div class="user-name">Chief Registrar</div>
                <div class="user-sub"><?= htmlspecialchars($_SESSION['admin_username'] ?? 'Election Administrator') ?></div>
                <div class="user-sub" style="color:#f4b400;font-size:10px">Electoral Commission</div>
            </div>
            <?php else: ?>
            <div class="user-avatar" style="background:<?= htmlspecialchars($userColor) ?>"><?= htmlspecialchars($initials) ?></div>
            <div>
                <div class="user-name"><?= htmlspecialchars($firstName.' '.$lastName) ?></div>
                <div class="user-sub"><?= htmlspecialchars($userSchoolName) ?></div>
                <div class="user-sub"><?= htmlspecialchars($userDeptName) ?></div>
            </div>
            <?php endif; ?>
        </div>
        <?php if (!$isAdminView): ?>
        <div class="user-admission"><?= htmlspecialchars($admissionNum) ?></div><br>
        <?php endif; ?>
        <?php if ($isAdminView): ?>
        <form method="post" action="admin_logout.php" style="margin-top:10px">
            <button type="submit" class="logout-btn"><i data-lucide="log-out"></i> Sign Out</button>
        </form>
        <?php else: ?>
        <button class="logout-btn" onclick="fetch('auth.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=logout'}).then(()=>location.href='login.php')">
            <i data-lucide="log-out"></i> Sign Out
        </button>
        <?php endif; ?>
    </div>
</div>

<!-- ── MAIN ─────────────────────────────────────────────────────────────────── -->
<div class="main">

    <div style="margin-bottom:18px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px">
        <div>
            <h1 style="font-size:22px;font-weight:800;color:#0b2a4a;margin-bottom:3px">Election Results</h1>
            <p style="font-size:13px;color:#6c7a89" id="electionName"><?= htmlspecialchars($election['election_name'] ?? 'SEKU Students Council Elections') ?></p>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
        <?php if ($isLive): ?>
        <span class="live-badge"><i data-lucide="radio" style="width:11px;height:11px"></i> LIVE</span>
        <?php elseif ($isFinal): ?>
        <span class="live-badge finished"><i data-lucide="award" style="width:11px;height:11px"></i> ELECTION CLOSED</span>
        <?php endif; ?>
        <?php if (isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true): ?>
        <a href="election-report.php" target="_blank" style="display:inline-flex;align-items:center;gap:5px;padding:6px 13px;background:linear-gradient(135deg,#16a34a,#15803d);color:#fff;border-radius:7px;font-size:12px;font-weight:600;text-decoration:none">📄 Results Report PDF</a>
        <?php endif; ?>
        </div>
    </div>

    <!-- Live status bar -->
    <div class="live-bar">
        <div class="pulse-dot" id="pulseDot" style="background:<?= $sLabel['dot'] ?>;<?= $isLive ? '' : 'animation:none' ?>">
            <div style="position:absolute;inset:-3px;border-radius:50%;background:<?= $sLabel['dot'] ?>;<?= $isLive ? '' : 'animation:none' ?>"></div>
        </div>
        <span class="live-label" id="sessionLabel" style="color:<?= $sLabel['color'] ?>"><?= $sLabel['text'] ?></span>
        <span class="live-time" id="lastUpdated">Loading…</span>
        <?php if ($isLive && ($isAdminView || $session2ResultsPublished)): ?>
        <span class="refresh-info"><i data-lucide="refresh-cw"></i> Auto-updates every 5s</span>
        <?php endif; ?>
    </div>

    <div id="publicationLock" class="alert-banner alert-warning" style="display:none">
        <i data-lucide="lock"></i>
        <div id="publicationLockText">Election results are private until the Chief Registrar announces them.</div>
    </div>
    <div id="publicationNotice" class="alert-banner alert-info" style="display:none"></div>

    <!-- Stats -->
    <div class="stats-grid" id="statsGrid">
        <div class="stat-card sc-blue" id="statCardStudents">
            <div class="sn" id="stat-students"><?= $isAdminView || $session1ResultsPublished || $session2ResultsPublished ? $totalStudents : '—' ?></div>
            <div class="sl">Registered Students</div>
        </div>
        <div class="stat-card sc-green" id="statCardS1">
            <div class="sn" id="stat-s1voters">—</div>
            <div class="sl">Session 1 Voters</div>
            <div class="sp" id="stat-s1turnout"></div>
        </div>
        <div class="stat-card sc-purple" id="statCardWinners">
            <div class="sn" id="stat-winners">—</div>
            <div class="sl"><?= $isAdminView ? 'Winning Delegates' : 'Winning Delegates (Your Department)' ?></div>
        </div>
        <div class="stat-card sc-gold" id="statCardS2">
            <div class="sn" id="stat-s2voters">—</div>
            <div class="sl">Session 2 Voters</div>
            <div class="sp" id="stat-s2turnout"></div>
        </div>
        <div class="stat-card sc-red" id="statCardCandidates">
            <div class="sn"><?= $isAdminView || $session1ResultsPublished || $session2ResultsPublished ? $totalCandidates : '—' ?></div>
            <div class="sl">Approved Candidates</div>
        </div>
        <div class="stat-card" id="statCardS1Spoilt" style="border-left:4px solid #dc2626">
            <div class="sn" id="stat-s1spoilt" style="color:#dc2626">—</div>
            <div class="sl">Spoilt Votes (Sess. 1)</div>
            <div class="sp" style="color:#dc2626">Blank/invalid ballots</div>
        </div>
        <div class="stat-card" id="statCardS2Spoilt" style="border-left:4px solid #b91c1c">
            <div class="sn" id="stat-s2spoilt" style="color:#b91c1c">—</div>
            <div class="sl">Spoilt Votes (Sess. 2)</div>
            <div class="sp" style="color:#b91c1c">Blank/invalid ballots</div>
        </div>
    </div>

    <!-- Tabs -->
    <div class="tabs" id="resultsTabs">
        <?php if ($isAdminView): ?>
        <button class="tab-btn active" onclick="switchTab('bigsix',this)" id="btnBigSix">
            <i data-lucide="star"></i> Big Six Results
        </button>
        <?php endif; ?>
        <button class="tab-btn <?= $isAdminView ? '' : 'active' ?>" onclick="switchTab('delegates',this)" id="btnDelegates">
            <i data-lucide="users"></i> Delegate Results
        </button>
    </div>

    <!-- ═══ BIG SIX RESULTS PANEL ══════════════════════════════════════════════ -->
    <div id="tab-bigsix" class="tab-panel <?= $isAdminView ? 'active' : '' ?>"<?= $isAdminView ? '' : ' style="display:none"' ?>>

        <!-- Winner proclamation (shown when session2_closed) -->
        <div id="proclamationBox" style="display:<?= $isFinal && ($isAdminView || $session2ResultsPublished) ? '' : 'none' ?>">
            <div class="proclamation">
                <h2>🏆 SEKU Students Council — Elected Leaders</h2>
                <p>The following candidates have been elected to serve as the SEKU Students Council for the <?= htmlspecialchars($electionYear, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> academic year.</p>
                <div class="winners-row" id="winnersRow"></div>
            </div>
        </div>

        <!-- Live info banner during session 2 -->
        <div id="liveInfoBanner" style="display:<?= $voteSession === 'session2' && ($isAdminView || $session2ResultsPublished) ? '' : 'none' ?>">
            <div class="alert-banner alert-info">
                <i data-lucide="radio"></i>
                <div><strong>Live vote counting is active.</strong> Results update every 5 seconds as winning delegates cast their votes. This is a preliminary count — official results are declared when Session 2 closes.</div>
            </div>
        </div>

        <!-- Not started banner -->
        <div id="notStartedBanner" style="display:<?= in_array($voteSession,['none','session1']) ? '' : 'none' ?>">
            <div class="alert-banner alert-warning">
                <i data-lucide="clock"></i>
                <div><strong>Big Six voting has not started yet.</strong> Session 1 (delegate elections) must complete first, then the admin will open Session 2 for Big Six voting by winning delegates.</div>
            </div>
        </div>

        <!-- Position cards rendered by JS -->
        <div id="bigSixBoard"></div>
    </div>

    <!-- ═══ DELEGATES PANEL ════════════════════════════════════════════════════ -->
    <div id="tab-delegates" class="tab-panel <?= $isAdminView ? '' : 'active' ?>">
        <div class="alert-banner alert-info">
            <i data-lucide="info"></i>
            <div>Department delegates are elected in Session 1 by all registered students. Each student votes only within their own department.<?php if (!$isAdminView): ?> This board shows the results of your department only (<?= htmlspecialchars($userDeptName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>). All departments are shown on the public results board.<?php endif; ?></div>
        </div>
        <div id="delegateBoard"></div>
    </div>
</div>

<!-- ── JS DATA FROM SERVER ───────────────────────────────────────────────────── -->
<script>
lucide.createIcons();

const ELECTION_ID    = <?= $electionId ?>;
const USER_DEPT_ID   = <?= $userDeptId ?>;
const INITIAL_SESSION = <?= json_encode($voteSession) ?>;
const IS_LIVE        = <?= json_encode($isLive) ?>;
const IS_FINAL       = <?= json_encode($isFinal) ?>;
const IS_ADMIN_VIEW  = <?= json_encode($isAdminView) ?>;
const IS_STUDENT_VIEW = <?= json_encode($isStudentView && !$isAdminView) ?>;

// Big Six seat metadata (for colours & icons)
const SEAT_META = <?= json_encode(array_map(function($name, $rule) {
    return [
        'name'  => $name,
        'color' => $rule['color'] ?? '#0b2a4a',
        'icon'  => $rule['icon'] ?? 'star',
        'desc'  => $rule['description'] ?? '',
    ];
}, array_keys(getBigSixSeatRules()), getBigSixSeatRules()), JSON_UNESCAPED_UNICODE) ?>;
const SEAT_MAP = {};
SEAT_META.forEach(s => SEAT_MAP[s.name] = s);

const ICON_MAP = {
    'crown':'👑','pen-tool':'✒️','coins':'💰','book-open':'📖','heart-handshake':'🤝','map-pin':'📍'
};

let prevBigSixData  = null;
let prevDelegateData = null;
let confettiFired   = false;
let pollInterval    = null;
let prevSession1Published = null;
let prevSession2Published = null;

// ── Tab switching ─────────────────────────────────────────────────────────────
function switchTab(name, btn) {
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.getElementById('tab-' + name).classList.add('active');
    btn.classList.add('active');
    lucide.createIcons();
}

// ── Helpers ───────────────────────────────────────────────────────────────────
function initials(name) {
    const parts = name.trim().split(' ');
    return ((parts[0]?.[0] ?? '') + (parts[1]?.[0] ?? '')).toUpperCase();
}
function photoOrInitials(photo, name, cls='') {
    if (photo) return `<img src="${photo}" alt="">`;
    return `<span>${initials(name)}</span>`;
}
function animNum(el, newVal) {
    if (!el) return;
    const old = el.textContent;
    if (String(old) === String(newVal)) return;
    el.textContent = newVal;
    el.classList.remove('animated');
    void el.offsetWidth;
    el.classList.add('animated');
}

// ── Status tag helper ─────────────────────────────────────────────────────────
function statusTag(rank, maxWin, totalVotes, session) {
    if (session === 'session2_closed') {
        return rank < maxWin
            ? '<span class="status-tag tag-elected">✓ Elected</span>'
            : '<span class="status-tag tag-trailing">Not Elected</span>';
    }
    if (totalVotes === 0) return '<span class="status-tag tag-no-votes">No Votes</span>';
    if (rank === 0) return '<span class="status-tag tag-leading">Leading</span>';
    return '<span class="status-tag tag-trailing">Trailing</span>';
}

// ── Render Big Six board ──────────────────────────────────────────────────────
function renderBigSix(positions, session) {
    const board = document.getElementById('bigSixBoard');
    const isFin = session === 'session2_closed';

    // Proclamation box
    const pBox = document.getElementById('proclamationBox');
    pBox.style.display = isFin ? '' : 'none';

    if (isFin && !confettiFired && positions.some(p => p.total_votes > 0)) {
        confettiFired = true;
        fireConfetti();
        buildProclamation(positions);
    }

    if (!positions || positions.length === 0) {
        board.innerHTML = '<div class="no-votes-state"><i data-lucide="inbox" style="width:40px;height:40px;margin-bottom:10px"></i><br>No Big Six candidate data available yet.</div>';
        lucide.createIcons();
        return;
    }

    let html = '';
    positions.forEach((pos, pi) => {
        const meta  = SEAT_MAP[pos.position_name] || {};
        const color = meta.color || '#0b2a4a';
        const icon  = ICON_MAP[meta.icon] || '⭐';
        const hasVotes = pos.total_votes > 0;
        const maxV  = pos.max_votes || 1;

        html += `
        <div class="bs-pos-card ${isFin ? 'is-final' : ''}" id="bscard-${pos.position_id}">
            <div class="bs-pos-hdr" style="background:linear-gradient(135deg,${color},${color}dd)">
                <div class="bs-pos-icon">${icon}</div>
                <div class="bs-pos-info">
                    <h2>${pos.position_name}</h2>
                    <p>${meta.desc || 'Big Six — University-wide'}</p>
                </div>
                <div class="bs-pos-badge">
                    <div class="bs-total-votes">${pos.total_votes} vote${pos.total_votes !== 1 ? 's' : ''} cast</div>
                    ${isFin
                        ? '<div class="live-vote-badge">✓ Final</div>'
                        : '<div class="live-vote-badge"><span style="width:6px;height:6px;background:#4ade80;border-radius:50%;display:inline-block"></span> Live</div>'}
                </div>
            </div>
            <div class="bs-pos-body">`;

        if (!pos.candidates || pos.candidates.length === 0) {
            html += `<div class="no-votes-state">No approved candidates for this position.</div>`;
        } else {
            pos.candidates.forEach((c, rank) => {
                const isWinner = isFin && rank < pos.max_winners;
                const isLeader = !isFin && rank === 0 && c.votes > 0;
                const pct = hasVotes ? Math.round(c.votes / maxV * 100) : 0;
                const ci  = initials(c.full_name);
                const rowClass = isWinner ? 'is-elected' : (isLeader ? 'is-leader' : '');
                const photoColor = isWinner ? 'leader-photo' : (isLeader ? 'leader-photo' : '');

                html += `
                <div class="bs-cand-row ${rowClass}" id="bscand-${c.id}">
                    <div class="bs-rank">${rank === 0 ? '🥇' : rank === 1 ? '🥈' : rank === 2 ? '🥉' : `<span style="font-size:12px;color:#9ca3af;font-weight:700">${rank+1}</span>`}</div>
                    <div class="bs-photo ${photoColor}">${c.photo ? `<img src="${c.photo}" alt="">` : ci}</div>
                    <div class="bs-info">
                        <div class="bs-name">
                            ${c.full_name}
                            ${isWinner ? '<span style="background:#059669;color:#fff;font-size:9px;padding:1px 6px;border-radius:10px;font-weight:700">ELECTED</span>' : ''}
                        </div>
                        <div class="bs-meta">Year ${c.year} · Grade ${c.grade} · ${c.gender}</div>
                        ${c.vc_name ? `<div class="bs-vc"><i data-lucide="users"></i>Vice Chair: <strong>${c.vc_name}</strong> (${c.vc_adm})</div>` : ''}
                    </div>
                    <div class="bs-vote-section">
                        <div class="bs-vote-number" id="vn-${c.id}">${c.votes}</div>
                        <div class="bs-vote-label">votes</div>
                        <div class="bs-vote-pct" id="vp-${c.id}">${pct}%</div>
                        <div class="bs-bar-wrap"><div class="bs-bar" id="vb-${c.id}" style="width:${pct}%;background:${isWinner ? '#059669' : isLeader ? color : '#9ca3af'}"></div></div>
                    </div>
                    ${statusTag(rank, pos.max_winners, pos.total_votes, session)}
                </div>`;
            });
        }

        html += `</div></div>`;
    });

    board.innerHTML = html;
    lucide.createIcons();
}

// ── Update Big Six numbers (smooth animation, no full re-render) ──────────────
function updateBigSixNumbers(positions, session) {
    if (!prevBigSixData) { renderBigSix(positions, session); prevBigSixData = positions; return; }

    const isFin = session === 'session2_closed';
    let needsRender = false;

    positions.forEach((pos, pi) => {
        const prev = prevBigSixData[pi];
        if (!prev || prev.position_id !== pos.position_id) { needsRender = true; return; }

        const maxV = pos.max_votes || 1;
        const hasVotes = pos.total_votes > 0;

        // Update header vote count
        const hdr = document.querySelector(`#bscard-${pos.position_id} .bs-total-votes`);
        if (hdr) hdr.textContent = `${pos.total_votes} vote${pos.total_votes !== 1 ? 's' : ''} cast`;

        if (pos.candidates) {
            pos.candidates.forEach((c, rank) => {
                const vnEl = document.getElementById(`vn-${c.id}`);
                const vpEl = document.getElementById(`vp-${c.id}`);
                const vbEl = document.getElementById(`vb-${c.id}`);
                const pct  = hasVotes ? Math.round(c.votes / maxV * 100) : 0;
                const isWinner = isFin && rank < pos.max_winners;
                const isLeader = !isFin && rank === 0 && c.votes > 0;

                if (vnEl) animNum(vnEl, c.votes);
                if (vpEl) animNum(vpEl, pct + '%');
                if (vbEl) {
                    vbEl.style.width = pct + '%';
                    vbEl.style.background = isWinner ? '#059669' : isLeader ? (SEAT_MAP[pos.position_name]?.color || '#0b2a4a') : '#9ca3af';
                }
            });
        }
    });

    if (needsRender) renderBigSix(positions, session);
    else if (isFin && !confettiFired && positions.some(p => p.total_votes > 0)) {
        confettiFired = true;
        fireConfetti();
        buildProclamation(positions);
        document.getElementById('proclamationBox').style.display = '';
    }

    prevBigSixData = positions;
}

// ── Build winner proclamation cards ──────────────────────────────────────────
function buildProclamation(positions) {
    const row = document.getElementById('winnersRow');
    if (!row) return;
    const emojis = ['🥇','⭐','💰','📖','🤝','📍'];
    let html = '';
    positions.forEach((pos, pi) => {
        const winners = (pos.candidates || []).slice(0, pos.max_winners).filter(c => pos.total_votes > 0 || true);
        winners.forEach(c => {
            const ci = initials(c.full_name);
            html += `
            <div class="winner-card">
                <div class="winner-emoji">${emojis[pi] || '🏆'}</div>
                <div class="winner-photo-circle">${c.photo ? `<img src="${c.photo}" alt="">` : ci}</div>
                <div class="winner-pos-name">${pos.position_name}</div>
                <div class="winner-name">${c.full_name}</div>
                <div class="winner-sub">${c.votes} vote${c.votes !== 1 ? 's' : ''}</div>
                ${c.vc_name ? `<div style="font-size:10px;color:rgba(255,255,255,.5);margin-top:3px">VC: ${c.vc_name}</div>` : ''}
            </div>`;
        });
    });
    row.innerHTML = html || '<p style="color:rgba(255,255,255,.5);font-size:13px">Winners will be displayed here.</p>';
}

// ── Render Delegate board ─────────────────────────────────────────────────────
function renderDelegates(positions) {
    const board = document.getElementById('delegateBoard');
    if (!positions || positions.length === 0) {
        board.innerHTML = '<div class="no-votes-state">No delegate results available yet.</div>';
        return;
    }

    // Group by school
    const schools = {};
    positions.forEach(pos => {
        const key = pos.school_code || 'UNK';
        if (!schools[key]) schools[key] = {name: pos.school_name, code: pos.school_code, color: pos.color, positions: []};
        schools[key].positions.push(pos);
    });

    let html = '';
    Object.values(schools).forEach(school => {
        const sid = school.code;
        html += `
        <div class="del-section">
            <div class="del-school-hdr" style="background:${school.color}" onclick="toggleDelSchool('${sid}')">
                <i data-lucide="building-2" style="width:16px;height:16px"></i>
                <span style="font-size:13px;font-weight:600;flex:1">${school.name}</span>
                <i data-lucide="chevron-down" style="width:14px;height:14px" id="del-toggle-${sid}"></i>
            </div>
            <div class="del-school-body" id="del-body-${sid}">`;

        school.positions.forEach(pos => {
            const maxV = pos.max_votes || 1;
            const isUserDept = (pos.dept_id === USER_DEPT_ID);
            html += `<div style="margin-bottom:10px">
                <div class="del-dept-hdr">
                    <span class="del-dept-badge" style="background:${school.color}">${pos.position_name.replace(' Delegates','').replace(' Delegate','')}</span>
                    <span style="flex:1">${pos.dept_name || ''}</span>
                    ${isUserDept ? '<span style="font-size:10px;background:#dbeafe;color:#1e40af;padding:1px 7px;border-radius:10px;font-weight:700">Your Dept</span>' : ''}
                    <span style="font-size:10px;color:#9ca3af">${pos.total_votes} votes · Top ${pos.max_winners} win</span>
                </div>`;

            if (!pos.candidates || pos.candidates.length === 0) {
                html += `<div style="font-size:11px;color:#9ca3af;padding:6px 2px;font-style:italic">No approved candidates yet.</div>`;
            } else {
                pos.candidates.forEach((c, rank) => {
                    const pct = pos.total_votes > 0 ? Math.round(c.votes / maxV * 100) : 0;
                    const isW = rank < pos.max_winners && c.votes > 0;
                    const ci = initials(c.full_name);
                    html += `
                    <div class="del-pos-row ${isW ? 'del-winner' : ''}">
                        <span class="del-rank ${rank === 0 ? 'gold' : ''}">${rank+1}</span>
                        <div class="del-photo-sm">${c.photo ? `<img src="${c.photo}" alt="">` : ci}</div>
                        <span class="del-name">${c.full_name}</span>
                        <div class="del-bar-mini"><div class="del-bar-fill" style="width:${pct}%;background:${school.color}"></div></div>
                        <span class="del-votes">${c.votes}</span>
                        ${isW ? '<span class="del-winner-tag">Winner</span>' : ''}
                    </div>`;
                });
            }
            html += `</div>`;
        });

        html += `</div></div>`;
    });

    board.innerHTML = html;
    lucide.createIcons();
}

function toggleDelSchool(sid) {
    const body = document.getElementById('del-body-' + sid);
    const icon = document.getElementById('del-toggle-' + sid);
    body.classList.toggle('collapsed');
    if (icon) icon.style.transform = body.classList.contains('collapsed') ? 'rotate(-90deg)' : '';
}

// ── Confetti ──────────────────────────────────────────────────────────────────
function fireConfetti() {
    const symbols = ['⭐','🌟','🏆','👑','🎉','✨','🎊'];
    for (let i = 0; i < 28; i++) {
        setTimeout(() => {
            const el = document.createElement('div');
            el.className = 'confetti-star';
            el.textContent = symbols[Math.floor(Math.random() * symbols.length)];
            el.style.left = Math.random() * 100 + 'vw';
            el.style.top = '-20px';
            el.style.animationDuration = (2 + Math.random() * 2) + 's';
            document.body.appendChild(el);
            setTimeout(() => el.remove(), 4200);
        }, i * 110);
    }
}

// ── Session UI update ─────────────────────────────────────────────────────────
const SESSION_STYLES = {
    'none':            {text:'Applications Phase',                    color:'#6b7280', dot:'#d1d5db'},
    'session1':        {text:'Session 1 LIVE — Delegate Voting',      color:'#16a34a', dot:'#22c55e'},
    'session1_closed': {text:'Session 1 Closed — Computing Delegates',color:'#d97706', dot:'#f59e0b'},
    'session2':        {text:'Session 2 LIVE — Big Six Voting',       color:'#2563eb', dot:'#3b82f6'},
    'session2_closed': {text:'Elections Complete — Results Awaiting Announcement', color:'#7c3aed', dot:'#a855f7'},
};
function updateSessionUI(session, session2Published) {
    const s = SESSION_STYLES[session] || SESSION_STYLES['none'];
    const lbl = document.getElementById('sessionLabel');
    const dot = document.getElementById('pulseDot');
    if (lbl) { lbl.textContent = s.text; lbl.style.color = s.color; }
    if (dot)  { dot.style.background = s.dot; }

    const liveInfo = document.getElementById('liveInfoBanner');
    if (liveInfo) liveInfo.style.display = session === 'session2' && IS_ADMIN_VIEW ? '' : 'none';
    const notStarted = document.getElementById('notStartedBanner');
    if (notStarted) notStarted.style.display = ['none','session1'].includes(session) && IS_ADMIN_VIEW ? '' : 'none';
    const proclamation = document.getElementById('proclamationBox');
    if (proclamation) proclamation.style.display =
        session === 'session2_closed' && IS_ADMIN_VIEW ? '' : 'none';
}

function updatePublicationUI(data) {
    // Admin sees both boards. A student sees only their own department's
    // delegate results. Big Six results belong to the public results board.
    const showSession1 = IS_ADMIN_VIEW || !!data.session1_results_published;
    const showSession2 = IS_ADMIN_VIEW;
    const anyPublic = showSession1 || showSession2;
    const lock = document.getElementById('publicationLock');
    const notice = document.getElementById('publicationNotice');
    const stats = document.getElementById('statsGrid');
    const tabs = document.getElementById('resultsTabs');
    const bigSixButton = document.getElementById('btnBigSix');
    const delegateButton = document.getElementById('btnDelegates');
    const bigSixPanel = document.getElementById('tab-bigsix');
    const delegatePanel = document.getElementById('tab-delegates');

    lock.style.display = anyPublic ? 'none' : '';
    document.getElementById('publicationLockText').textContent =
        'Election results are private until the Chief Registrar announces them.';
    notice.style.display = !IS_ADMIN_VIEW && showSession1 && !showSession2 ? '' : 'none';
    notice.textContent = 'Session 1 results have been announced. Session 2 results will appear after voting closes and the Chief Registrar announces them.';
    stats.style.display = anyPublic ? '' : 'none';
    tabs.style.display = anyPublic ? '' : 'none';
    if (bigSixButton) bigSixButton.style.display = showSession2 ? '' : 'none';
    if (delegateButton) delegateButton.style.display = showSession1 ? '' : 'none';
    if (bigSixPanel) bigSixPanel.style.display = showSession2 ? '' : 'none';
    if (delegatePanel) delegatePanel.style.display = showSession1 ? '' : 'none';

    ['statCardStudents', 'statCardCandidates', 'statCardWinners', 'statCardS1', 'statCardS1Spoilt']
        .forEach(id => { const el = document.getElementById(id); if (el) el.style.display = (IS_ADMIN_VIEW || showSession1) ? '' : 'none'; });
    ['statCardS2', 'statCardS2Spoilt']
        .forEach(id => { const el = document.getElementById(id); if (el) el.style.display = showSession2 ? '' : 'none'; });
    if (!IS_ADMIN_VIEW) {
        ['statCardStudents', 'statCardCandidates', 'statCardS2', 'statCardS2Spoilt']
            .forEach(id => { const el = document.getElementById(id); if (el) el.style.display = 'none'; });
        const liveInfo = document.getElementById('liveInfoBanner');
        if (liveInfo) liveInfo.style.display = 'none';
    }

    const newlyPublishedSession1 = !!data.session1_results_published && prevSession1Published === false;
    const newlyPublishedSession2 = !!data.session2_results_published && prevSession2Published === false;
    if (!IS_ADMIN_VIEW && showSession1 && delegateButton) {
        if (newlyPublishedSession1 || !delegatePanel?.classList.contains('active')) {
            switchTab('delegates', delegateButton);
        }
    } else if (IS_ADMIN_VIEW && newlyPublishedSession2 && bigSixButton) {
        switchTab('bigsix', bigSixButton);
    }
    prevSession1Published = !!data.session1_results_published;
    prevSession2Published = !!data.session2_results_published;
}

// ── Main poll / fetch function ────────────────────────────────────────────────
async function fetchResults() {
    try {
        const res  = await fetch('results-api.php?_=' + Date.now());
        const data = await res.json();
        if (!data.success) return;

        const session = data.session;

        // Update time
        const timeEl = document.getElementById('lastUpdated');
        if (timeEl) timeEl.textContent = 'Updated ' + data.timestamp;

        updatePublicationUI(data);

        // Update stats
        animNum(document.getElementById('stat-s1voters'),  data.stats.s1_voters);
        animNum(document.getElementById('stat-s2voters'),  data.stats.s2_voters);
        animNum(document.getElementById('stat-winners'),   data.stats.winners_count);
        const s1t = document.getElementById('stat-s1turnout');
        if (s1t) s1t.textContent = data.stats.s1_turnout + '% turnout';
        const s2t = document.getElementById('stat-s2turnout');
        if (s2t) s2t.textContent = data.stats.s2_turnout + '% of delegates voted';
        // Spoilt votes
        const sp1 = document.getElementById('stat-s1spoilt');
        if (sp1) animNum(sp1, data.stats.s1_spoilt ?? 0);
        const sp2 = document.getElementById('stat-s2spoilt');
        if (sp2) animNum(sp2, data.stats.s2_spoilt ?? 0);

        // Update session UI
        updateSessionUI(session, data.session2_results_published);

        // Update Big Six only for the admin. Students use the public board.
        if (IS_ADMIN_VIEW && data.big_six) {
            if (data.session2_results_published && prevBigSixData && prevBigSixData.length === 0 && data.big_six.length > 0) {
                renderBigSix(data.big_six, session);
                prevBigSixData = data.big_six;
            } else if (prevBigSixData && JSON.stringify(data.big_six.map(p=>p.total_votes)) !== JSON.stringify(prevBigSixData.map(p=>p.total_votes))) {
                updateBigSixNumbers(data.big_six, session);
            } else if (!prevBigSixData) {
                renderBigSix(data.big_six, session);
                prevBigSixData = data.big_six;
            } else {
                // Check for session change (e.g. session2 just closed)
                const prevSession = prevBigSixData._session;
                if (prevSession !== session) renderBigSix(data.big_six, session);
            }
            prevBigSixData = data.big_six;
            prevBigSixData._session = session;
        }

        // Update delegates
        if (!prevDelegateData || JSON.stringify(data.delegates.map(p=>p.total_votes)) !== JSON.stringify(prevDelegateData?.map(p=>p.total_votes))) {
            renderDelegates(data.delegates);
            prevDelegateData = data.delegates;
        }

        // Stop polling when final
        if (session === 'session2_closed' && (IS_ADMIN_VIEW || data.session2_results_published) && pollInterval) {
            clearInterval(pollInterval);
            pollInterval = null;
        }

    } catch (e) {
        console.warn('Results poll error:', e);
    }
}

// ── Kickoff ───────────────────────────────────────────────────────────────────
fetchResults();
if (IS_LIVE || !IS_FINAL || (!IS_ADMIN_VIEW && !<?= json_encode($session2ResultsPublished) ?>)) {
    pollInterval = setInterval(fetchResults, 5000);
}
</script>
</body>
</html>
