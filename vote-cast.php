<?php
if (session_status() === PHP_SESSION_NONE) session_start();

$isAdminView = !empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
$isStudentView = !empty($_SESSION['logged_in']) && $_SESSION['logged_in'] === true;
if (!$isAdminView && !$isStudentView) {
    header('Location: login.php'); exit;
}

require_once 'db.php';
$db = getDB();

$userId         = $isAdminView ? 0 : (int)($_SESSION['user_id'] ?? 0);
$firstName      = $isAdminView ? (string)($_SESSION['admin_username'] ?? 'Chief') : (string)($_SESSION['first_name'] ?? '');
$lastName       = $isAdminView ? '' : (string)($_SESSION['last_name'] ?? '');
$userDeptId     = $isAdminView ? 0 : (int)($_SESSION['dept_id'] ?? 0);
$userSchoolCode = $_SESSION['school_code'] ?? '';
$userDeptCode   = $_SESSION['department_code'] ?? '';
$userDeptName   = $_SESSION['department_name'] ?? '';
$userSchoolName = $_SESSION['school_name'] ?? '';
$admissionNum   = $isAdminView ? '' : (string)($_SESSION['admission_number'] ?? '');

$schoolColors = getSchoolColorMap();
$initials     = strtoupper(substr($firstName,0,1) . substr($lastName,0,1));
$userColor    = $schoolColors[$userSchoolCode] ?? '#0b2a4a';
$bigSixRules  = getBigSixSeatRules();

// ── Active election ────────────────────────────────────────────────────────────
$vInfo      = getVoteSession($db);
$election   = $vInfo['election'] ?? null;
$electionId = (int)($vInfo['election_id'] ?? 0);
$electionYear = getElectionAcademicYear($db, $election);

// ── Load approved Big Six candidates ──────────────────────────────────────────
$bigSixCandidates = [];
$totalBigSix = 0;
if ($electionId) {
    $bsRows = $db->prepare("
        SELECT p.position_id, p.position_name, p.max_winners,
               c.candidate_id, c.campaign_statement, c.passport_photo,
               c.vice_chair_name, c.vice_chair_admission, c.is_winner,
               (s.first_name || ' ' || s.surname) AS full_name,
               s.year_of_study, s.grade, s.gender, s.tribe, s.admission_number
        FROM positions p
        LEFT JOIN candidates c   ON c.position_id = p.position_id AND c.application_status = 'Approved'
        LEFT JOIN students s     ON c.student_id = s.student_id
        WHERE p.election_id = ? AND p.position_type = 'Big Six'
        ORDER BY p.position_id, s.first_name
    ");
    $bsRows->execute([$electionId]);
    foreach ($bsRows->fetchAll() as $r) {
        // Students see applicants only — winner status appears on the results board.
        if (!$isAdminView) $r['is_winner'] = 0;
        $pid = $r['position_id'];
        if (!isset($bigSixCandidates[$pid])) {
            $bigSixCandidates[$pid] = [
                'position_name' => $r['position_name'],
                'max_winners'   => $r['max_winners'],
                'candidates'    => [],
            ];
        }
        if ($r['candidate_id']) {
            $bigSixCandidates[$pid]['candidates'][] = $r;
            $totalBigSix++;
        }
    }
}

// ── Load approved delegate candidates grouped by school → dept ────────────────
$rowsStmt = $db->prepare("
    SELECT sc.school_id, sc.school_name, sc.school_code, sc.short_name, sc.color,
           d.dept_id, d.dept_name, d.admission_prefix, d.winners_count,
           c.candidate_id, c.campaign_statement, c.passport_photo,
           ballot_candidate.is_winner,
           candidate_department.dept_name AS candidate_department,
           (s.first_name || ' ' || s.surname) AS full_name,
           s.year_of_study, s.grade, s.gender
    FROM schools sc
    LEFT JOIN departments d ON d.school_id = sc.school_id
    LEFT JOIN positions p ON p.dept_id = d.dept_id AND p.position_type = 'Delegate' AND p.election_id = ?
    LEFT JOIN candidate_ballot_positions ballot_candidate ON ballot_candidate.position_id = p.position_id
    LEFT JOIN candidates c ON c.candidate_id = ballot_candidate.candidate_id AND c.application_status = 'Approved'
    LEFT JOIN students s ON c.student_id = s.student_id
    LEFT JOIN positions application_position ON application_position.position_id = c.position_id
    LEFT JOIN departments candidate_department ON candidate_department.dept_id = application_position.dept_id
    WHERE sc.is_active=1 AND (d.dept_id IS NULL OR d.is_active=1)
      " . ($isAdminView ? '' : 'AND d.dept_id = ?') . "
    ORDER BY sc.sort_order, d.sort_order, s.first_name
");
$rowsStmt->execute($isAdminView ? [$electionId] : [$electionId, $userDeptId]);
$rows = $rowsStmt->fetchAll();

$schools = [];
$totalDelegateCandidates = 0;
foreach ($rows as $r) {
    // Students see applicants only — winner status appears on the results board.
    if (!$isAdminView) $r['is_winner'] = 0;
    $sid = $r['school_id'];
    $did = $r['dept_id'];
    if (!isset($schools[$sid])) {
        $schools[$sid] = [
            'school_name' => $r['school_name'],
            'school_code' => $r['school_code'],
            'short_name'  => $r['short_name'] ?: $r['school_name'],
            'color'       => $r['color'] ?: ($schoolColors[$r['school_code']] ?? '#0b2a4a'),
            'is_user'     => ($r['school_code'] === $userSchoolCode),
            'departments' => [],
        ];
    }
    if ($did && !isset($schools[$sid]['departments'][$did])) {
        $dmax = max(1, (int)($r['winners_count'] ?? 3));
        $schools[$sid]['departments'][$did] = [
            'dept_name'   => $r['dept_name'],
            'prefix'      => $r['admission_prefix'],
            'max_winners' => $dmax,
            'is_user'     => ($did === $userDeptId),
            'candidates'  => [],
        ];
    }
    if ($did && $r['candidate_id']) {
        $schools[$sid]['departments'][$did]['candidates'][] = [
            'id'        => $r['candidate_id'],
            'full_name' => $r['full_name'],
            'year'      => $r['year_of_study'],
            'grade'     => $r['grade'],
            'gender'    => $r['gender'],
            'home_department' => $r['candidate_department'],
            'statement' => $r['campaign_statement'],
            'photo'     => $r['passport_photo'],
            'is_winner' => $r['is_winner'],
        ];
        $totalDelegateCandidates++;
    }
}

$iconMap = ['crown'=>'👑','pen-tool'=>'✒️','coins'=>'💰','book-open'=>'📖','heart-handshake'=>'🤝','map-pin'=>'📍'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Candidates — SEKU Voting Portal</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<script src="https://unpkg.com/lucide@latest"></script>
<style>
*{margin:0;padding:0;box-sizing:border-box;font-family:'Inter',sans-serif}
body{display:flex;background:#f4f6f9;min-height:100vh}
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
.main{margin-left:198px;width:calc(100% - 198px);padding:24px}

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
.page-header{margin-bottom:20px;display:flex;align-items:center;justify-content:space-between}
.page-header h1{font-size:22px;font-weight:700;color:#0b2a4a}
.page-header p{font-size:13px;color:#6c7a89;margin-top:4px}
.stats-bar{display:flex;gap:12px;margin-bottom:20px;flex-wrap:wrap}
.stat{background:#fff;border-radius:10px;padding:12px 18px;box-shadow:0 2px 6px rgba(0,0,0,.06);text-align:center;flex:1;min-width:100px}
.stat .n{font-size:22px;font-weight:800;color:#0b2a4a}
.stat .l{font-size:11px;color:#6c7a89;margin-top:2px}

/* Tabs */
.tabs{display:flex;gap:6px;margin-bottom:20px;background:#fff;border-radius:10px;padding:6px;box-shadow:0 2px 6px rgba(0,0,0,.06);width:fit-content}
.tab-btn{padding:8px 20px;border:none;border-radius:7px;cursor:pointer;font-size:13px;font-weight:500;transition:.2s;background:transparent;color:#6c7a89;display:flex;align-items:center;gap:6px}
.tab-btn.active{background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;font-weight:600}
.tab-btn i{width:14px;height:14px}
.tab-panel{display:none}
.tab-panel.active{display:block}

/* BIG SIX section */
.bigsix-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:18px;margin-bottom:24px}
.bigsix-pos-card{background:#fff;border-radius:14px;overflow:hidden;box-shadow:0 2px 10px rgba(0,0,0,.07);border:2px solid #e5e7eb}
.bigsix-pos-hdr{padding:14px 16px;display:flex;align-items:center;gap:10px;border-bottom:1px solid #f3f4f6}
.bigsix-pos-hdr .pos-icon{width:40px;height:40px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0}
.bigsix-pos-hdr h3{font-size:13px;font-weight:700;color:#0b2a4a;margin-bottom:2px}
.bigsix-pos-hdr p{font-size:10px;color:#6c7a89}
.bigsix-cands{padding:12px}
.bigsix-cand{display:flex;align-items:flex-start;gap:10px;padding:10px;border:1px solid #f3f4f6;border-radius:8px;margin-bottom:6px;background:#fafafa}
.bigsix-cand:last-child{margin-bottom:0}
.bigsix-photo{width:44px;height:44px;border-radius:50%;background:#e5e7eb;display:flex;align-items:center;justify-content:center;font-size:14px;font-weight:700;color:#6b7280;overflow:hidden;flex-shrink:0}
.bigsix-photo img{width:100%;height:100%;object-fit:cover;border-radius:50%}
.bigsix-info .cname{font-size:12px;font-weight:700;color:#0b2a4a;margin-bottom:2px}
.bigsix-info .cmeta{font-size:10px;color:#6c7a89;margin-bottom:3px}
.bigsix-info .cstmt{font-size:10px;color:#374151;font-style:italic;line-height:1.4}
.bigsix-info .cvc{font-size:10px;color:#1e40af;background:#eff6ff;padding:2px 7px;border-radius:4px;margin-top:4px;display:inline-block}
.winner-badge{display:inline-flex;align-items:center;gap:3px;background:#7c3aed;color:#fff;padding:1px 7px;border-radius:10px;font-size:9px;font-weight:700;margin-left:4px}
.empty-pos{padding:14px;text-align:center;color:#9ca3af;font-size:12px;font-style:italic}

/* Delegate section */
.school-section{margin-bottom:24px}
.school-hdr{display:flex;align-items:center;gap:12px;padding:12px 16px;border-radius:10px 10px 0 0;color:#fff;cursor:pointer;user-select:none}
.school-hdr.user-school{outline:2px solid rgba(255,255,255,.5)}
.school-hdr-info h2{font-size:14px;font-weight:600}
.school-hdr-info p{font-size:11px;opacity:.8;margin-top:1px}
.school-icon{width:32px;height:32px;border-radius:8px;background:rgba(255,255,255,.2);display:flex;align-items:center;justify-content:center;flex-shrink:0}
.school-icon i{width:18px;height:18px}
.toggle-icon{margin-left:auto;width:18px;height:18px;transition:.2s}
.school-body{background:#fff;border-radius:0 0 10px 10px;border:1px solid #e5e7eb;border-top:none}
.school-body.collapsed{display:none}
.dept-section{padding:16px;border-bottom:1px solid #f3f4f6}
.dept-section:last-child{border-bottom:none}
.dept-hdr{display:flex;align-items:center;gap:10px;margin-bottom:12px;flex-wrap:wrap}
.dept-badge{padding:3px 10px;border-radius:20px;font-size:11px;font-weight:600;color:#fff}
.dept-name{font-size:13px;font-weight:600;color:#0b2a4a}
.dept-meta{font-size:11px;color:#6c7a89;margin-left:auto}
.user-dept-tag{font-size:10px;background:#eff6ff;border:1px solid #93c5fd;color:#1e40af;padding:2px 8px;border-radius:12px;font-weight:600}
.cands-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:10px}
.cand-card{border:1px solid #e5e7eb;border-radius:8px;padding:12px 10px;text-align:center;background:#fafafa;position:relative}
.cand-card.is-winner{border-color:#7c3aed;background:linear-gradient(to bottom,#fdf4ff,#fafafa)}
.cand-photo{width:48px;height:48px;border-radius:50%;background:#e5e7eb;display:flex;align-items:center;justify-content:center;margin:0 auto 8px;font-size:14px;font-weight:700;color:#6b7280;overflow:hidden}
.cand-photo img{width:100%;height:100%;object-fit:cover;border-radius:50%}
.cand-name{font-size:11px;font-weight:600;color:#0b2a4a;margin-bottom:3px;line-height:1.3}
.cand-detail{font-size:10px;color:#6c7a89}
.cand-statement{font-size:10px;color:#374151;font-style:italic;margin-top:5px;line-height:1.4}
.no-cands{padding:16px;text-align:center;color:#9ca3af;font-size:12px;font-style:italic}
.search-bar{display:flex;align-items:center;gap:10px;margin-bottom:16px}
.search-input{flex:1;padding:10px 14px;border:1.5px solid #d1d5db;border-radius:8px;font-size:13px;outline:none}
.search-input:focus{border-color:#0b2a4a}
</style>
</head>
<body>
<div class="sidebar">
    <div class="logo">
        <div class="logo-box"><i data-lucide="check-square"></i></div>
        <div class="logo-text">SEKU <span>Voting Portal</span></div>
    </div>
    <p class="nav-section">Navigation</p>
    <nav class="nav">
        <a href="vote-cast.php"><i data-lucide="vote"></i> Session 1 — Delegates</a>
        <a href="big-six-vote.php"><i data-lucide="star"></i> Session 2 — Big Six</a>
        <a href="candidate.php"><i data-lucide="user-check"></i> Apply as Candidate</a>
        <a href="candidate.php#constitutions"><i data-lucide="book-open"></i> SEKU Constitutions</a>
        <a href="report-to-school.php"><i data-lucide="clipboard-check"></i> Report to School</a>
        <a href="candidates-list.php" class="active"><i data-lucide="users"></i> View Candidates</a>
        <a href="results.php"><i data-lucide="bar-chart-2"></i> Results</a>
        <a href="admin-dashboard.php" style="margin-top:6px;border-top:1px solid rgba(255,255,255,.1);padding-top:10px;opacity:.75"><i data-lucide="shield-check"></i> Admin Portal</a>
    </nav>
    <div class="user-section">
        <div class="user-card">
            <div class="user-avatar" style="background:<?= htmlspecialchars($userColor) ?>"><?= htmlspecialchars($initials) ?></div>
            <div>
                <div class="user-name"><?= htmlspecialchars($firstName . ' ' . $lastName) ?></div>
                <?php if ($isAdminView): ?>
                <div class="user-sub">Election Administrator</div>
                <?php else: ?>
                <div class="user-sub"><?= htmlspecialchars($userSchoolName) ?></div>
                <div class="user-sub"><?= htmlspecialchars($userDeptName) ?></div>
                <?php endif; ?>
            </div>
        </div>
        <?php if (!$isAdminView): ?>
        <div class="user-admission"><?= htmlspecialchars($admissionNum) ?></div><br>
        <button class="logout-btn" onclick="fetch('auth.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=logout'}).then(()=>location.href='login.php')">
            <i data-lucide="log-out"></i> Sign Out
        </button>
        <?php else: ?>
        <a class="logout-btn" href="admin_logout.php" style="text-decoration:none">
            <i data-lucide="log-out"></i> Sign Out
        </a>
        <?php endif; ?>
    </div>
</div>

<div class="main">
    <div class="page-header">
        <div>
            <h1>Approved Candidates</h1>
            <?php if ($isAdminView): ?>
            <p>All candidates approved for the SEKU Students Council Elections <?= htmlspecialchars($electionYear, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
            <?php else: ?>
            <p>Applicants for the SEKU Students Council Elections <?= htmlspecialchars($electionYear, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>. You see the applicants of your own department only. This page does not show results.</p>
            <?php endif; ?>
        </div>
    </div>

    <div class="stats-bar">
        <div class="stat"><div class="n"><?= $totalBigSix ?></div><div class="l">Big Six Candidates</div></div>
        <div class="stat"><div class="n"><?= $totalDelegateCandidates ?></div><div class="l">Delegate Candidates</div></div>
        <div class="stat"><div class="n"><?= $totalBigSix + $totalDelegateCandidates ?></div><div class="l">Total Approved</div></div>
        <div class="stat"><div class="n"><?= count($schools) ?></div><div class="l">Schools</div></div>
    </div>

    <!-- Tabs -->
    <div class="tabs">
        <button class="tab-btn active" onclick="switchTab('bigsix',this)"><i data-lucide="star"></i> Big Six (<?= $totalBigSix ?>)</button>
        <button class="tab-btn" onclick="switchTab('delegates',this)"><i data-lucide="users"></i> Delegates (<?= $totalDelegateCandidates ?>)</button>
    </div>

    <!-- ── BIG SIX TAB ──────────────────────────────────────────────────────── -->
    <div id="tab-bigsix" class="tab-panel active">
        <?php if (empty($bigSixCandidates) || $totalBigSix === 0): ?>
        <div style="text-align:center;padding:40px;background:#fff;border-radius:12px;box-shadow:0 2px 6px rgba(0,0,0,.05)">
            <i data-lucide="star" style="width:40px;height:40px;color:#d1d5db;margin-bottom:10px"></i>
            <p style="font-size:14px;color:#6b7280;margin-bottom:4px">No Big Six candidates approved yet.</p>
            <p style="font-size:12px;color:#9ca3af">Applications that meet all constitutional requirements are auto-approved.</p>
        </div>
        <?php else: ?>
        <div class="bigsix-grid">
        <?php foreach ($bigSixCandidates as $posId => $posData):
            $rule     = $bigSixRules[$posData['position_name']] ?? [];
            $posColor = $rule['color'] ?? '#0b2a4a';
            $posIcon  = $iconMap[$rule['icon'] ?? ''] ?? '⭐';
        ?>
        <div class="bigsix-pos-card" style="border-color:<?= $posColor ?>30">
            <div class="bigsix-pos-hdr">
                <div class="pos-icon" style="background:<?= $posColor ?>20"><?= $posIcon ?></div>
                <div>
                    <h3><?= htmlspecialchars($posData['position_name']) ?></h3>
                    <p><?= htmlspecialchars($rule['description'] ?? '') ?></p>
                </div>
            </div>
            <div class="bigsix-cands">
                <?php if (empty($posData['candidates'])): ?>
                <div class="empty-pos">No approved candidates yet.</div>
                <?php else: ?>
                <?php foreach ($posData['candidates'] as $c):
                    $ci = strtoupper(substr(explode(' ',$c['full_name'])[0],0,1) . substr(explode(' ',$c['full_name'],2)[1]??'',0,1));
                ?>
                <div class="bigsix-cand">
                    <div class="bigsix-photo">
                        <?php if ($c['passport_photo'] && file_exists($c['passport_photo'])): ?>
                            <img src="<?= htmlspecialchars($c['passport_photo']) ?>" alt="">
                        <?php else: ?><?= htmlspecialchars($ci) ?><?php endif; ?>
                    </div>
                    <div class="bigsix-info" style="flex:1">
                        <div class="cname">
                            <?= htmlspecialchars($c['full_name']) ?>
                            <?php if ($c['is_winner']): ?>
                            <span class="winner-badge">WINNER</span>
                            <?php endif; ?>
                        </div>
                        <?php if ($c['vice_chair_name']): ?>
                        <div class="cvc">VC: <?= htmlspecialchars($c['vice_chair_name']) ?> (<?= htmlspecialchars($c['vice_chair_admission']) ?>)</div>
                        <?php endif; ?>
                        <?php if ($c['campaign_statement']): ?>
                        <div class="cstmt">"<?= htmlspecialchars(mb_strimwidth($c['campaign_statement'],0,120,'…')) ?>"</div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- ── DELEGATES TAB ────────────────────────────────────────────────────── -->
    <div id="tab-delegates" class="tab-panel">
        <div class="search-bar">
            <input type="text" class="search-input" id="searchInput" placeholder="Search delegate candidates by name…" oninput="filterCandidates(this.value)">
        </div>

        <?php foreach ($schools as $sid => $school): ?>
        <?php $isUserSchool = $school['is_user']; ?>
        <div class="school-section" id="school-<?= $sid ?>">
            <div class="school-hdr <?= $isUserSchool ? 'user-school' : '' ?>"
                 style="background:<?= htmlspecialchars($school['color']) ?>"
                 onclick="toggleSchool(<?= $sid ?>)">
                <div class="school-icon"><i data-lucide="building-2"></i></div>
                <div class="school-hdr-info">
                    <h2><?= htmlspecialchars($school['short_name']) ?></h2>
                    <p><?= htmlspecialchars($school['school_code']) ?><?= $isUserSchool ? ' — Your School' : '' ?></p>
                </div>
                <i data-lucide="chevron-down" class="toggle-icon" id="toggle-<?= $sid ?>"></i>
            </div>
            <div class="school-body" id="body-<?= $sid ?>" <?= $isUserSchool ? '' : 'class="collapsed"' ?>>
                <?php foreach ($school['departments'] as $did => $dept): ?>
                <div class="dept-section">
                    <div class="dept-hdr">
                        <span class="dept-badge" style="background:<?= htmlspecialchars($school['color']) ?>">
                            <?= htmlspecialchars($dept['prefix']) ?>
                        </span>
                        <span class="dept-name"><?= htmlspecialchars($dept['dept_name']) ?></span>
                        <?php if ($dept['is_user']): ?>
                        <span class="user-dept-tag">Your Department</span>
                        <?php endif; ?>
                        <span class="dept-meta">Selects <?= $dept['max_winners'] ?> delegate(s)</span>
                    </div>
                    <?php if (empty($dept['candidates'])): ?>
                    <div class="no-cands">No approved candidates from this school yet.</div>
                    <?php else: ?>
                    <div class="cands-grid">
                        <?php foreach ($dept['candidates'] as $c):
                            $ci = strtoupper(substr(explode(' ',$c['full_name'])[0],0,1) . substr(explode(' ',$c['full_name'],2)[1]??'',0,1));
                        ?>
                        <div class="cand-card <?= $c['is_winner'] ? 'is-winner' : '' ?>">
                            <?php if ($c['is_winner']): ?>
                            <div style="position:absolute;top:6px;right:6px"><span class="winner-badge">WINNER</span></div>
                            <?php endif; ?>
                            <div class="cand-photo">
                                <?php if ($c['photo'] && file_exists($c['photo'])): ?>
                                    <img src="<?= htmlspecialchars($c['photo']) ?>" alt="">
                                <?php else: ?>
                                    <?= htmlspecialchars($ci ?: '?') ?>
                                <?php endif; ?>
                            </div>
                            <div class="cand-name"><?= htmlspecialchars($c['full_name']) ?></div>
                            <?php if ($isAdminView): ?>
                            <div class="cand-detail">Home department: <?= htmlspecialchars($c['home_department'] ?? '') ?></div>
                            <?php endif; ?>
                            <?php if ($c['statement']): ?>
                            <div class="cand-statement">"<?= htmlspecialchars(mb_strimwidth($c['statement'],0,100,'…')) ?>"</div>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>

<script>
lucide.createIcons();

function switchTab(name, btn) {
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.getElementById('tab-' + name).classList.add('active');
    btn.classList.add('active');
    lucide.createIcons();
}
function toggleSchool(id) {
    const body = document.getElementById('body-' + id);
    const icon = document.getElementById('toggle-' + id);
    body.classList.toggle('collapsed');
    icon.style.transform = body.classList.contains('collapsed') ? 'rotate(-90deg)' : '';
}
function filterCandidates(q) {
    q = q.toLowerCase();
    document.querySelectorAll('.cand-card').forEach(c => {
        const name = c.querySelector('.cand-name').textContent.toLowerCase();
        c.style.display = name.includes(q) ? '' : 'none';
    });
}
</script>
</body>
</html>
