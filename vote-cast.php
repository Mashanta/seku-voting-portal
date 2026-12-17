<?php
if (session_status() === PHP_SESSION_NONE) session_start();
if (!is_string($_SESSION['vote_csrf_token'] ?? null) || $_SESSION['vote_csrf_token'] === '') {
    $_SESSION['vote_csrf_token'] = bin2hex(random_bytes(32));
}
$voteCsrfToken = (string)$_SESSION['vote_csrf_token'];

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: login.php'); exit;
}

require_once 'db.php';
$db = getDB();

$userId    = (int) $_SESSION['user_id'];
$admission = $_SESSION['admission_number'];

// ── Load full student record from DB ─────────────────────────────────────────
$stmt = $db->prepare("
    SELECT s.student_id, s.admission_number, s.first_name, s.surname, s.reported_to_school,
           s.year_of_study, s.semester, s.grade, s.fee_status, s.voted,
           s.gender, s.nationality, s.disability,
           s.school_id, s.dept_id,
           sc.school_name, sc.school_code, sc.color AS school_color,
           d.dept_name, d.admission_prefix, d.winners_count
    FROM students s
    JOIN schools sc ON s.school_id = sc.school_id
    JOIN departments d ON s.dept_id = d.dept_id
    WHERE s.student_id = ? LIMIT 1
");
$stmt->execute([$userId]);
$student = $stmt->fetch();

if (!$student) {
    session_destroy(); header('Location: login.php?error=notfound'); exit;
}

$voterEligibility = checkVoterEligibility($db, $userId);

$schoolColors = getSchoolColorMap();
$maxWinners   = max(1, (int)($student['winners_count'] ?? 3));
$userColor    = $schoolColors[$student['school_code']] ?? '#0b2a4a';
$fullName     = $student['first_name'] . ' ' . $student['surname'];
$initials     = strtoupper(substr($student['first_name'],0,1) . substr($student['surname'],0,1));

// ── Load schools + depts grid ─────────────────────────────────────────────────
$deptRows = $db->prepare("
    SELECT sc.school_id, sc.school_name, sc.school_code, sc.color, sc.short_name,
           d.dept_id, d.dept_name, d.admission_prefix, d.winners_count
    FROM schools sc
    JOIN departments d ON d.school_id = sc.school_id
    WHERE sc.is_active=1 AND d.is_active=1 AND d.dept_id=?
    ORDER BY sc.sort_order, d.sort_order, d.dept_name
");
$deptRows->execute([(int)$student['dept_id']]);
$allRows = $deptRows->fetchAll();

$schools = [];
foreach ($allRows as $row) {
    $sid = $row['school_id'];
    if (!isset($schools[$sid])) {
        $schools[$sid] = [
            'school_id'   => $sid,
            'school_name' => $row['school_name'],
            'school_code' => $row['school_code'],
            'short_name'  => $row['short_name'] ?: $row['school_name'],
            'color'       => $row['color'] ?: ($schoolColors[$row['school_code']] ?? '#0b2a4a'),
            'is_user'     => ($sid == $student['school_id']),
            'departments' => [],
        ];
    }
    if ($row['dept_id']) {
        $isUser  = ($row['dept_id'] == $student['dept_id']);
        $deptMax = max(1, (int)($row['winners_count'] ?? 3));
        $schools[$sid]['departments'][] = [
            'dept_id'          => $row['dept_id'],
            'dept_name'        => $row['dept_name'],
            'admission_prefix' => $row['admission_prefix'],
            'max_winners'      => $deptMax,
            'is_user'          => $isUser,
        ];
    }
}

// ── Active election & vote session ────────────────────────────────────────────
$vInfo      = getVoteSession($db);
$election   = $vInfo['election'];
$electionId = $vInfo['election_id'];
$voteSession = $vInfo['session'];
$session1ResultsPublished = $election && (int)($election['session1_results_published'] ?? 0) === 1;
$session2ResultsPublished = $election && (int)($election['session2_results_published'] ?? 0) === 1;
$semesterReminder = getWeekElevenElectionReminder($db, $election);
$electionTimeline = getConstitutionElectionTimeline($db, $election);
$studentTimelineReminder = null;
foreach (($electionTimeline['events'] ?? []) as $calendarEvent) {
    if ($calendarEvent['is_near'] && !$calendarEvent['extra_reminder']) {
        $studentTimelineReminder = $calendarEvent;
        break;
    }
}
$showConstitutionReminder = $studentTimelineReminder && $voteSession === 'none';
$showSemesterReminder = $semesterReminder
    && $semesterReminder['week_eleven_reached']
    && $voteSession === 'none';

// ── Check if user is eligible for Big Six vote (winning delegate or candidate) ─
$canVoteS2   = $electionId ? (canVoteBigSix($db, $userId, $electionId) && $voterEligibility['eligible']) : false;
$winningDelegatePositions = [];
if ($electionId) {
    $winnerPositionsStmt = $db->prepare("
        SELECT p.position_id, p.position_name
        FROM candidates c
        JOIN candidate_ballot_positions ballot_candidate ON ballot_candidate.candidate_id=c.candidate_id
        JOIN positions p ON p.position_id=ballot_candidate.position_id
        WHERE c.student_id=? AND ballot_candidate.election_id=?
          AND p.position_type='Delegate' AND ballot_candidate.is_winner=1
          AND p.dept_id = ?
        ORDER BY p.position_name
    ");
    // A delegate only ever gets the certificate of the department they come
    // from, never the other departments of the same school.
    $winnerPositionsStmt->execute([$userId, $electionId, (int)$student['dept_id']]);
    $winningDelegatePositions = $winnerPositionsStmt->fetchAll();
}
$isWinnerDel = !empty($winningDelegatePositions);

// Check if this student won a Big Six position
$isWinnerBigSix = false;
if ($electionId) {
    $bsw = $db->prepare("SELECT 1 FROM candidates c JOIN positions p ON c.position_id=p.position_id WHERE c.student_id=? AND p.election_id=? AND p.position_type='Big Six' AND c.is_winner=1 LIMIT 1");
    $bsw->execute([$userId, $electionId]);
    $isWinnerBigSix = (bool)$bsw->fetchColumn();
}

// ── Has this student voted in Session 1? ──────────────────────────────────────
// Check vote_submissions first (handles blank/spoilt votes too), then fall back to votes table
$hasVoted = false;
if ($electionId) {
    $vChk = $db->prepare("SELECT COUNT(*) as c FROM vote_submissions WHERE voter_id = ? AND election_id = ? AND vote_session='session1'");
    $vChk->execute([$userId, $electionId]);
    $hasVoted = (int)$vChk->fetch()['c'] > 0;
    if (!$hasVoted) {
        $vChkOld = $db->prepare("SELECT COUNT(*) as c FROM votes WHERE voter_id = ? AND election_id = ? AND vote_session='session1'");
        $vChkOld->execute([$userId, $electionId]);
        $hasVoted = (int)$vChkOld->fetch()['c'] > 0;
    }
    $_SESSION['has_voted'] = $hasVoted;
}

// ── Session 1 candidates on this student's own department ballot ─────────────
$position   = null;
$candidates = [];
if ($electionId) {
    $ps = $db->prepare("SELECT position_id, position_name, max_winners FROM positions
        WHERE dept_id = ? AND election_id = ? AND position_type = 'Delegate' LIMIT 1");
    $ps->execute([$student['dept_id'], $electionId]);
    $position = $ps->fetch();

    if ($position) {
        $maxWinners = max(1, (int)($position['max_winners'] ?? $maxWinners));
        $cs = $db->prepare("
            SELECT c.candidate_id,
                   (s.first_name || ' ' || s.surname) AS full_name,
                   s.year_of_study, s.grade, s.gender,
                   c.campaign_statement, c.passport_photo
            FROM candidate_ballot_positions ballot_candidate
            JOIN candidates c ON c.candidate_id = ballot_candidate.candidate_id
            JOIN students s ON c.student_id = s.student_id
            WHERE ballot_candidate.position_id = ?
              AND ballot_candidate.election_id = ?
              AND c.application_status = 'Approved'
            ORDER BY s.first_name
        ");
        $cs->execute([$position['position_id'], $electionId]);
        $candidates = $cs->fetchAll();
    }
}

$positionId = $position ? $position['position_id'] : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Vote Session – SEKU Voting Portal</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<script src="https://unpkg.com/lucide@latest"></script>
<style>
*{margin:0;padding:0;box-sizing:border-box;font-family:'Inter',sans-serif}
body{display:flex;background:#f4f6f9;min-height:100vh}

/* SIDEBAR */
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
.nav a.active{background:rgba(255,255,255,.15)}

/* User info at bottom of sidebar */
.user-section{margin-top:auto;border-top:1px solid rgba(255,255,255,.1);padding-top:14px}
.user-card{display:flex;align-items:center;gap:10px;margin-bottom:10px}
.user-avatar{width:36px;height:36px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700;color:#0b2a4a;font-size:12px;flex-shrink:0}
.user-name{font-size:12px;font-weight:600;color:#fff;line-height:1.3}
.user-sub{font-size:10px;color:#9fb3c8;margin-top:1px}
.user-admission{font-size:10px;color:#f4b400;font-weight:600;font-family:monospace;margin-top:3px;background:rgba(244,180,0,.1);padding:2px 6px;border-radius:4px;display:inline-block}
.logout-btn{width:100%;display:flex;align-items:center;gap:7px;background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.15);color:#fff;padding:8px 12px;border-radius:7px;cursor:pointer;font-size:12px;transition:.2s}
.logout-btn:hover{background:rgba(220,38,38,.7);border-color:transparent}
.logout-btn i{width:14px;height:14px}

/* MAIN */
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
.page-header{margin-bottom:18px}
.page-header h1{font-size:22px;font-weight:700;color:#0b2a4a;margin-bottom:4px}
.page-header p{font-size:13px;color:#6c7a89}
.admission-badge{font-family:monospace;font-weight:700;color:#0b2a4a;background:#fef3c7;padding:2px 8px;border-radius:4px;border:1px solid #fcd34d}

/* Status banner */
.status-banner{display:flex;align-items:center;gap:10px;padding:12px 16px;border-radius:10px;margin-bottom:20px;font-size:13px;font-weight:500}
.status-banner i{width:18px;height:18px}
.status-voted{background:#d1fae5;border:1px solid #10b981;color:#065f46}
.status-not-voted{background:#dbeafe;border:1px solid #3b82f6;color:#1e40af}

/* School cards grid */
.grid{display:grid;grid-template-columns:repeat(3,1fr);gap:14px}
@media(max-width:1200px){.grid{grid-template-columns:repeat(2,1fr)}}
@media(max-width:768px){.grid{grid-template-columns:1fr}}

.school-card{background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.06);transition:.25s;border:2px solid transparent}
.school-card:hover{box-shadow:0 6px 20px rgba(0,0,0,.1)}
.school-card.user-school{border-color:var(--sc);box-shadow:0 4px 16px rgba(0,0,0,.1)}

.school-header{padding:12px 14px;display:flex;align-items:center;gap:10px;color:#fff}
.school-icon{width:30px;height:30px;border-radius:8px;background:rgba(255,255,255,.2);display:flex;align-items:center;justify-content:center;flex-shrink:0}
.school-icon i{width:16px;height:16px}
.school-title h3{font-size:12px;font-weight:600;line-height:1.3}
.school-title span{font-size:10px;opacity:.8}

.dept-list{padding:8px}
.dept-item{display:flex;align-items:center;justify-content:space-between;padding:8px 10px;border-radius:7px;margin-bottom:3px;background:#f8f9fa;border:1px solid transparent;transition:.2s;cursor:not-allowed;opacity:.6}
.dept-item:last-child{margin-bottom:0}
.dept-item.user-dept{background:#fff;border-color:var(--sc);cursor:pointer;opacity:1;box-shadow:0 1px 4px rgba(0,0,0,.08)}
.dept-item.user-dept:hover{background:#f0f7ff;transform:translateX(2px)}
.dept-item.voted-dept{background:#d1fae5;border-color:#10b981;cursor:default;opacity:1}

.dept-info{flex:1}
.dept-name{font-size:11px;font-weight:600;color:#1f2937;margin-bottom:2px;line-height:1.3}
.dept-meta{display:flex;align-items:center;gap:6px;font-size:10px;color:#6c7a89}
.prefix-badge{font-family:monospace;background:#e5e7eb;padding:1px 5px;border-radius:3px;font-size:9px}
.select-badge{font-size:9px;padding:1px 5px;border-radius:3px;font-weight:600}
.select-badge.my-dept{background:rgba(0,0,0,.1);color:#fff}
.dept-lock{font-size:12px}

/* ── Ballot modal overlay ────────────────────────────────────────────────── */
.modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:200;display:none;align-items:center;justify-content:center;padding:20px}
.modal-overlay.active{display:flex}
.modal{background:#fff;border-radius:16px;width:100%;max-width:820px;max-height:90vh;overflow:hidden;display:flex;flex-direction:column;box-shadow:0 25px 60px rgba(0,0,0,.2)}
.modal-header{padding:20px 24px;border-bottom:1px solid #e5e7eb;display:flex;align-items:center;justify-content:space-between;flex-shrink:0}
.modal-header-info h2{font-size:16px;font-weight:700;color:#0b2a4a}
.modal-header-info p{font-size:12px;color:#6c7a89;margin-top:2px}
.modal-close{background:none;border:none;cursor:pointer;color:#6c7a89;padding:4px;border-radius:6px;transition:.2s}
.modal-close:hover{background:#f3f4f6;color:#111}
.modal-close i{width:20px;height:20px}
.modal-body{padding:20px 24px;overflow-y:auto;flex:1}
.modal-footer{padding:16px 24px;border-top:1px solid #e5e7eb;display:flex;align-items:center;justify-content:space-between;flex-shrink:0;background:#f9fafb}

/* Selection counter */
.selection-counter{font-size:13px;color:#374151}
.selection-counter strong{color:#0b2a4a;font-size:15px}
.counter-ok{color:#059669}
.counter-over{color:#dc2626}

/* Candidate cards */
.candidates-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:12px;margin-bottom:16px}
.cand-card{border:2px solid #e5e7eb;border-radius:10px;padding:14px;cursor:pointer;transition:.2s;position:relative;background:#fff}
.cand-card:hover{border-color:#93c5fd;background:#f0f7ff}
.cand-card.selected{border-color:#0b2a4a;background:#eff6ff}
.cand-card.disabled{opacity:.4;cursor:not-allowed}
.cand-photo{width:56px;height:56px;border-radius:50%;background:#e5e7eb;display:flex;align-items:center;justify-content:center;margin:0 auto 10px;font-size:18px;font-weight:700;color:#6b7280;overflow:hidden}
.cand-photo img{width:100%;height:100%;object-fit:cover;border-radius:50%}
.cand-name{font-size:12px;font-weight:600;color:#0b2a4a;text-align:center;margin-bottom:4px}
.cand-detail{font-size:10px;color:#6c7a89;text-align:center;margin-bottom:3px}
.cand-statement{font-size:10px;color:#374151;text-align:center;line-height:1.4;margin-top:6px;font-style:italic}
.cand-check{position:absolute;top:8px;right:8px;width:18px;height:18px;border-radius:50%;background:#0b2a4a;display:none;align-items:center;justify-content:center}
.cand-check i{color:#fff;width:12px;height:12px}
.cand-card.selected .cand-check{display:flex}

/* Empty state */
.empty-ballot{text-align:center;padding:40px 20px}
.empty-ballot h3{font-size:15px;color:#374151;margin-bottom:6px}
.empty-ballot p{font-size:13px;color:#6c7a89}

/* Vote button */
.vote-btn{padding:11px 28px;background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;border:none;border-radius:8px;font-size:14px;font-weight:600;cursor:pointer;transition:.2s;display:flex;align-items:center;justify-content:center;gap:8px}
.vote-btn:hover{transform:translateY(-1px);box-shadow:0 4px 14px rgba(11,42,74,.3)}
.vote-btn:disabled{opacity:.5;cursor:not-allowed;transform:none;box-shadow:none}
.vote-btn i{width:16px;height:16px}
.modal-actions{display:flex;gap:8px;flex-shrink:0}

/* Phones: stack the ballot buttons so Submit Vote stays fully visible */
@media(max-width:640px){
    .modal-overlay{padding:10px;align-items:flex-end}
    .modal{max-height:92vh;border-radius:14px}
    .modal-header{padding:14px}
    .modal-header-info h2{font-size:14px}
    .modal-header-info p{font-size:11px}
    .modal-body{padding:14px}
    .candidates-grid{grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:10px}
    .modal-footer{padding:12px 14px;flex-direction:column;align-items:stretch;gap:10px}
    .selection-counter{font-size:12px;text-align:center}
    .selection-counter span{display:block;margin-left:0!important;margin-top:2px}
    .modal-actions{flex-direction:column-reverse;width:100%}
    .modal-actions .vote-btn{width:100%;padding:12px 16px;font-size:14px}
}

/* Alert inside modal */
.modal-alert{padding:10px 14px;border-radius:8px;font-size:12px;margin-bottom:12px;display:none;align-items:center;gap:8px}
.modal-alert.show{display:flex}
.modal-alert.error{background:#fee2e2;border:1px solid #fca5a5;color:#b91c1c}
.modal-alert.success{background:#d1fae5;border:1px solid #6ee7b7;color:#065f46}
.modal-alert i{width:16px;height:16px;flex-shrink:0}

/* Already voted overlay inside card */
.voted-overlay{text-align:center;padding:24px;background:#f0fdf4;border-radius:10px;border:1px solid #6ee7b7}
.voted-overlay h3{color:#065f46;font-size:15px;margin-bottom:6px}
.voted-overlay p{color:#047857;font-size:13px}

/* Toast */
.toast{position:fixed;top:20px;right:20px;background:#fff;padding:14px 18px;border-radius:10px;box-shadow:0 8px 30px rgba(0,0,0,.15);display:none;align-items:center;gap:10px;z-index:300;max-width:360px;font-size:13px;font-weight:500}
.toast.show{display:flex}
.toast.success{border-left:4px solid #10b981;color:#065f46}
.toast.error{border-left:4px solid #ef4444;color:#b91c1c}
.toast i{width:18px;height:18px}
</style>
</head>
<body>

<!-- SIDEBAR -->
<div class="sidebar">
    <div class="logo">
        <div class="logo-box"><i data-lucide="check-square"></i></div>
        <div class="logo-text">SEKU <span>Voting Portal</span></div>
    </div>

    <p class="nav-section">Navigation</p>
    <nav class="nav">
        <a href="vote-cast.php" class="active"><i data-lucide="vote"></i> Session 1 — Delegates</a>
        <?php if ($canVoteS2): ?>
        <a href="big-six-vote.php" style="background:rgba(244,180,0,.15);border:1px solid rgba(244,180,0,.3)"><i data-lucide="star"></i> Session 2 — Big Six</a>
        <?php else: ?>
        <a href="big-six-vote.php" style="opacity:.5;cursor:not-allowed" onclick="return false"><i data-lucide="star"></i> Session 2 — Big Six</a>
        <?php endif; ?>
        <a href="candidate.php"><i data-lucide="user-check"></i> Apply as Candidate</a>
        <a href="candidate.php#constitutions"><i data-lucide="book-open"></i> SEKU Constitutions</a>
        <a href="report-to-school.php"><i data-lucide="clipboard-check"></i> Report to School</a>
        <a href="candidates-list.php"><i data-lucide="users"></i> View Candidates</a>
        <a href="results.php"><i data-lucide="bar-chart-2"></i> Results</a>
        <a href="admin-dashboard.php" style="margin-top:6px;border-top:1px solid rgba(255,255,255,.1);padding-top:10px;opacity:.75"><i data-lucide="shield-check"></i> Admin Portal</a>
    </nav>

    <div class="user-section">
        <div class="user-card">
            <div class="user-avatar" style="background:<?= htmlspecialchars($userColor) ?>">
                <?= htmlspecialchars($initials) ?>
            </div>
            <div>
                <div class="user-name"><?= htmlspecialchars($student['first_name']) ?> <?= htmlspecialchars($student['surname']) ?></div>
                <div class="user-sub"><?= htmlspecialchars($student['school_name']) ?></div>
                <div class="user-sub"><?= htmlspecialchars($student['dept_name']) ?></div>
            </div>
        </div>
        <div class="user-admission"><?= htmlspecialchars($student['admission_number']) ?></div>
        <br>
        <button class="logout-btn" onclick="doLogout()"><i data-lucide="log-out"></i> Sign Out</button>
    </div>
</div>

<!-- MAIN CONTENT -->
<div class="main">
    <div class="page-header">
        <h1>Vote for Your Department Delegates</h1>
        <p>
            Logged in as <strong><?= htmlspecialchars($fullName) ?></strong> &nbsp;|&nbsp;
            <span class="admission-badge"><?= htmlspecialchars($student['admission_number']) ?></span> &nbsp;|&nbsp;
            <?= htmlspecialchars($student['dept_name']) ?>, <?= htmlspecialchars($student['school_name']) ?>
        </p>
    </div>

    <?php if ($showConstitutionReminder): ?>
    <div class="status-banner" style="background:#eff6ff;border:1px solid #93c5fd;color:#1e40af">
        <i data-lucide="calendar-clock"></i>
        <div>
            <strong>Constitution election calendar: <?= htmlspecialchars($studentTimelineReminder['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.</strong>
            Due <?= htmlspecialchars($studentTimelineReminder['display_date'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.
            <?= htmlspecialchars($studentTimelineReminder['description'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
            (<?= htmlspecialchars($studentTimelineReminder['article'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>)
        </div>
    </div>
    <?php endif; ?>
    <?php if ($showSemesterReminder): ?>
    <div class="status-banner" style="background:#eff6ff;border:1px solid #93c5fd;color:#1e40af">
        <i data-lucide="calendar-clock"></i>
        <div>
            <strong>Additional Week 11 election check-in.</strong>
            <?= htmlspecialchars($semesterReminder['academic_year'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> reached the requested reminder date
            <?= htmlspecialchars(date('j M Y', strtotime($semesterReminder['week_eleven_start_date'])), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.
            The Constitution’s main representative-election milestone is scheduled for Week 8.
        </div>
    </div>
    <?php endif; ?>

    <?php if (!$voterEligibility['eligible']): ?>
    <div class="status-banner" style="background:#fef2f2;border:1px solid #fecaca;color:#991b1b">
        <i data-lucide="shield-alert"></i>
        <div>
            <strong>Voting is unavailable.</strong> <?= htmlspecialchars(implode(' ', $voterEligibility['fail'])) ?>
            <?php if (!(int)$student['reported_to_school']): ?>
            <a href="report-to-school.php" style="color:#0b2a4a;font-weight:700;margin-left:6px">Report to School</a>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Vote Session Status -->
    <?php if ($voteSession === 'none'): ?>
    <div class="status-banner" style="background:#fef3c7;border:1px solid #fbbf24;color:#78350f">
        <i data-lucide="clock"></i>
        <div><strong>Vote Session 1 has not opened yet.</strong> The Chief Registrar will open voting soon. Applications are still being accepted.</div>
    </div>
    <?php elseif ($voteSession === 'session1_closed'): ?>
    <div class="status-banner" style="background:#ede9fe;border:1px solid #c4b5fd;color:#5b21b6">
        <i data-lucide="check-circle"></i>
        <div><strong>Vote Session 1 is now closed.</strong>
        <?php if ($session1ResultsPublished): ?>
            Session 1 results have been announced publicly.
            <?php if ($isWinnerDel && $voterEligibility['eligible']): ?> <strong>Congratulations! You are a winning delegate.</strong> You may now vote in Session 2 — <a href="big-six-vote.php" style="color:#5b21b6;font-weight:700">Click here to vote for the Big Six</a>.<?php endif; ?>
        <?php else: ?>
            Results are private while the Chief Registrar reviews them. Session 2 will open after the Session 1 announcement.
        <?php endif; ?>
        </div>
    </div>
    <?php elseif ($voteSession === 'session2'): ?>
    <div class="status-banner" style="background:#dbeafe;border:1px solid #93c5fd;color:#1e40af">
        <i data-lucide="star"></i>
        <div>
        <?php if (!$session1ResultsPublished): ?>
            <strong>Session 2 is waiting.</strong> It will become available after the Chief Registrar announces Session 1 results.
        <?php else: ?>
            <strong>Vote Session 2 — Big Six Elections is now OPEN!</strong>
            <?php if ($canVoteS2): ?> You can vote in Session 2. <a href="big-six-vote.php" style="color:#1e40af;font-weight:700">Vote for the Big Six now →</a><?php else: ?> Only eligible winning delegates and approved Big Six candidates may vote in Session 2.<?php endif; ?>
        <?php endif; ?>
        <?php if ($session1ResultsPublished): foreach ($winningDelegatePositions as $winnerPosition): ?>
        <a href="winner-certificate.php?pos=<?= (int)$winnerPosition['position_id'] ?>" style="display:inline-flex;align-items:center;gap:5px;margin:5px 0 0 8px;background:#0b2a4a;color:#fff;padding:5px 13px;border-radius:7px;font-size:12px;font-weight:700;text-decoration:none">🏆 <?= htmlspecialchars($winnerPosition['position_name']) ?> Certificate</a>
        <?php endforeach; endif; ?>
        <?php if ($session2ResultsPublished && $isWinnerBigSix): ?>
        <a href="winner-certificate.php" style="display:inline-flex;align-items:center;gap:5px;margin-left:8px;background:#0b2a4a;color:#fff;padding:5px 13px;border-radius:7px;font-size:12px;font-weight:700;text-decoration:none">🏆 Big Six Certificate</a>
        <?php endif; ?>
        </div>
    </div>
    <?php elseif ($voteSession === 'session2_closed'): ?>
    <div class="status-banner" style="background:#d1fae5;border:1px solid #6ee7b7;color:#065f46">
        <i data-lucide="award"></i>
        <div>
            <strong>Elections are complete!</strong> All voting sessions have closed.
            <?php if ($session2ResultsPublished): ?>
                <a href="results.php" style="color:#065f46;font-weight:700;margin-left:4px">View announced final results →</a>
            <?php else: ?>
                Session 2 results are private until the Chief Registrar announces them.
                <?php if ($session1ResultsPublished): ?><a href="results.php" style="color:#065f46;font-weight:700;margin-left:4px">View announced Session 1 results →</a><?php endif; ?>
            <?php endif; ?>
            <?php if ($session1ResultsPublished): foreach ($winningDelegatePositions as $winnerPosition): ?>
            <a href="winner-certificate.php?pos=<?= (int)$winnerPosition['position_id'] ?>" style="display:inline-flex;align-items:center;gap:5px;margin:5px 0 0 8px;background:#0b2a4a;color:#fff;padding:5px 13px;border-radius:7px;font-size:12px;font-weight:700;text-decoration:none">🏆 <?= htmlspecialchars($winnerPosition['position_name']) ?> Certificate</a>
            <?php endforeach; endif; ?>
            <?php if ($session2ResultsPublished && isset($isWinnerBigSix) && $isWinnerBigSix): ?>
            <a href="winner-certificate.php" style="display:inline-flex;align-items:center;gap:5px;margin-left:8px;background:#0b2a4a;color:#fff;padding:5px 13px;border-radius:7px;font-size:12px;font-weight:700;text-decoration:none">🏆 Big Six Certificate</a>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Status banner -->
    <?php if ($hasVoted): ?>
    <div class="status-banner status-voted">
        <i data-lucide="check-circle"></i>
        Your Session 1 vote has been recorded. Thank you for participating!
        <?php if ($canVoteS2 && $voteSession === 'session2'): ?> <a href="big-six-vote.php" style="color:#065f46;font-weight:700;margin-left:8px">Now vote for the Big Six →</a><?php endif; ?>
    </div>
    <?php elseif ($voteSession === 'session1' && $voterEligibility['eligible']): ?>
    <div class="status-banner status-not-voted">
        <i data-lucide="info"></i>
        <div>Click on your department card below to open your ballot and cast your vote.
        Select <strong><?= $maxWinners ?></strong> candidate(s) for a <strong>valid vote</strong>.
        Selecting fewer, more, or submitting a blank ballot will be recorded as a <strong>spoilt vote</strong> (it will not count toward any candidate's total).</div>
    </div>
    <?php endif; ?>

    <!-- School grid -->
    <div class="grid">
    <?php foreach ($schools as $school): ?>
        <?php
        $sc    = $school['color'];
        $isUs  = $school['is_user'];
        ?>
        <div class="school-card <?= $isUs ? 'user-school' : '' ?>" style="--sc:<?= htmlspecialchars($sc) ?>">
            <div class="school-header" style="background:<?= htmlspecialchars($sc) ?>">
                <div class="school-icon"><i data-lucide="building-2"></i></div>
                <div class="school-title">
                    <h3><?= htmlspecialchars($school['short_name']) ?></h3>
                    <span><?= htmlspecialchars($school['school_code']) ?></span>
                </div>
            </div>
            <div class="dept-list">
            <?php foreach ($school['departments'] as $dept): ?>
                <?php
                $isMyDept = $dept['is_user'];
                $cls      = $isMyDept ? 'user-dept' : '';
                if ($hasVoted && $isMyDept) $cls = 'voted-dept';
                elseif ($isMyDept && !$voterEligibility['eligible']) $cls = 'voted-dept';
                $onclick  = ($isMyDept && $voterEligibility['eligible']) ? 'openBallot()' : '';
                ?>
                <div class="dept-item <?= $cls ?>"
                     style="<?= $isMyDept ? '--sc:'.htmlspecialchars($sc) : '' ?>"
                     <?= $onclick ? "onclick=\"$onclick\"" : '' ?>>
                    <div class="dept-info">
                        <div class="dept-name"><?= htmlspecialchars($dept['dept_name']) ?></div>
                        <div class="dept-meta">
                            <span class="prefix-badge"><?= htmlspecialchars($dept['admission_prefix']) ?></span>
                            <?php if ($isMyDept): ?>
                            <span class="select-badge" style="background:<?= htmlspecialchars($sc) ?>;color:#fff">
                                Select <?= $dept['max_winners'] ?>
                            </span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if ($isMyDept && $hasVoted): ?>
                        <span style="font-size:12px;color:#059669">✓ Voted</span>
                    <?php elseif ($isMyDept && !$voterEligibility['eligible']): ?>
                        <span style="font-size:12px;color:#dc2626">Not eligible</span>
                    <?php elseif ($isMyDept): ?>
                        <i data-lucide="chevron-right" style="width:14px;height:14px;color:<?= htmlspecialchars($sc) ?>"></i>
                    <?php else: ?>
                        <span class="dept-lock">🔒</span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>
    </div>
</div>

<!-- BALLOT MODAL -->
<div class="modal-overlay" id="ballotModal">
  <div class="modal">
    <div class="modal-header" style="border-left:4px solid <?= htmlspecialchars($userColor) ?>">
      <div class="modal-header-info">
        <h2><?= htmlspecialchars($student['dept_name']) ?> — Delegate Ballot</h2>
        <p><?= htmlspecialchars($student['school_name']) ?> &nbsp;|&nbsp; Select exactly <?= $maxWinners ?> candidate(s) for a <strong>valid vote</strong>. Any other count (including zero) is recorded as a <strong>spoilt vote</strong>.</p>
      </div>
      <button class="modal-close" onclick="closeModal()" title="Close ballot and go back" style="width:36px;height:36px;background:#fee2e2;border:1.5px solid #fca5a5;border-radius:8px;display:flex;align-items:center;justify-content:center;cursor:pointer;transition:.2s;color:#dc2626;flex-shrink:0" onmouseenter="this.style.background='#fca5a5'" onmouseleave="this.style.background='#fee2e2'"><i data-lucide="x" style="width:18px;height:18px"></i></button>
    </div>

    <div class="modal-body">
      <div class="modal-alert error" id="modalAlert"><i data-lucide="alert-circle"></i><span id="modalAlertMsg"></span></div>

      <?php if ($hasVoted): ?>
        <div class="voted-overlay">
          <i data-lucide="check-circle" style="width:40px;height:40px;color:#059669;margin-bottom:10px"></i>
          <h3>You have already voted</h3>
          <p>Your vote for this department has been recorded. You cannot vote again.</p>
        </div>
      <?php elseif (empty($candidates)): ?>
        <div class="empty-ballot">
          <i data-lucide="users" style="width:40px;height:40px;color:#d1d5db;margin-bottom:12px"></i>
          <h3>No Approved Candidates Yet</h3>
          <p>No approved candidates are available for your department ballot yet. Please check back later.</p>
        </div>
      <?php else: ?>
        <div class="candidates-grid" id="candidatesGrid">
          <?php foreach ($candidates as $c): ?>
          <?php
          $cInitials = strtoupper(substr(explode(' ',$c['full_name'])[0],0,1) .
                       substr(explode(' ',$c['full_name'],2)[1] ?? '',0,1));
          ?>
          <div class="cand-card" id="cand-<?= $c['candidate_id'] ?>"
               onclick="toggleCandidate(<?= $c['candidate_id'] ?>)">
            <div class="cand-check"><i data-lucide="check"></i></div>
            <div class="cand-photo">
              <?php if ($c['passport_photo'] && file_exists($c['passport_photo'])): ?>
                <img src="<?= htmlspecialchars($c['passport_photo']) ?>" alt="photo">
              <?php else: ?>
                <?= htmlspecialchars($cInitials ?: '?') ?>
              <?php endif; ?>
            </div>
            <div class="cand-name"><?= htmlspecialchars($c['full_name']) ?></div>
            <?php if ($c['campaign_statement']): ?>
            <div class="cand-statement">"<?= htmlspecialchars(mb_strimwidth($c['campaign_statement'],0,80,'…')) ?>"</div>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <?php if (!$hasVoted && !empty($candidates) && $voterEligibility['eligible']): ?>
    <div class="modal-footer">
      <div class="selection-counter">
        Selected: <strong id="selCount">0</strong> / <?= $maxWinners ?>
        <span id="selHint" style="margin-left:8px;font-size:11px;color:#6c7a89">
          (Select exactly <?= $maxWinners ?> for a valid vote)
        </span>
      </div>
      <div class="modal-actions">
        <button class="vote-btn" id="blankBtn" style="background:linear-gradient(135deg,#6b7280,#4b5563)" onclick="submitBlankVote()">
          <i data-lucide="minus-circle"></i> Submit Blank Vote
        </button>
        <button class="vote-btn" id="voteBtn" onclick="submitVote()">
          <i data-lucide="send"></i> Submit Vote
        </button>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>

<!-- TOAST -->
<div class="toast" id="toast"><i data-lucide="check-circle" id="toastIcon"></i><span id="toastMsg"></span></div>

<script>
lucide.createIcons();

const MAX_WINNERS  = <?= $maxWinners ?>;
const ELECTION_ID  = <?= $electionId ?>;
const voteCsrfToken = <?= json_encode($voteCsrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const POSITION_ID  = <?= $positionId ?>;
const VOTER_ELIGIBLE = <?= $voterEligibility['eligible'] ? 'true' : 'false' ?>;
let selected = new Set();

// ── Open / close ballot modal ─────────────────────────────────────────────────
function openBallot() {
    if (!VOTER_ELIGIBLE) return;
    document.getElementById('ballotModal').classList.add('active');
    lucide.createIcons();
}
function closeModal() {
    document.getElementById('ballotModal').classList.remove('active');
}
document.getElementById('ballotModal').addEventListener('click', function(e) {
    if (e.target === this) closeModal();
});

// ── Candidate toggle ──────────────────────────────────────────────────────────
function toggleCandidate(id) {
    const card = document.getElementById('cand-' + id);
    if (!card || card.classList.contains('disabled')) return;

    if (selected.has(id)) {
        selected.delete(id);
        card.classList.remove('selected');
    } else {
        selected.add(id);
        card.classList.add('selected');
    }
    updateCounter();
    hideModalAlert();
}

function updateCounter() {
    const cnt  = selected.size;
    const hint = document.getElementById('selHint');
    document.getElementById('selCount').textContent = cnt;

    if (cnt === 0) {
        hint.textContent = 'No candidate selected — submitting counts as a blank (spoilt) vote';
        hint.style.color = '#6b7280';
    } else if (cnt < MAX_WINNERS) {
        hint.textContent = 'Need ' + (MAX_WINNERS - cnt) + ' more for a valid vote — submitting now will be spoilt';
        hint.style.color = '#d97706';
    } else if (cnt === MAX_WINNERS) {
        hint.textContent = '✓ Valid vote — ready to submit';
        hint.style.color = '#059669';
    } else {
        hint.textContent = 'Too many selected (' + cnt + '/' + MAX_WINNERS + ') — submitting will be spoilt';
        hint.style.color = '#dc2626';
    }
}

// ── Cast ballot with given IDs (shared logic) ─────────────────────────────────
async function castBallot(candidateIds, btnEl, btnLabel) {
    btnEl.disabled = true;
    const blankBtn = document.getElementById('blankBtn');
    if (blankBtn) blankBtn.disabled = true;
    btnEl.innerHTML = '<i data-lucide="loader-2"></i> Submitting…';
    lucide.createIcons();

    try {
        const res  = await fetch('vote-api.php', {
            method: 'POST',
            headers: {'Content-Type':'application/json'},
            body: JSON.stringify({
                action:        'submit_vote',
                csrf_token:    voteCsrfToken,
                candidate_ids: candidateIds,
                position_id:   POSITION_ID,
                election_id:   ELECTION_ID,
            })
        });
        const data = await res.json();

        if (data.success) {
            closeModal();
            showToast('success', data.message || 'Your vote has been submitted. Thank you!');
            setTimeout(() => location.reload(), 1800);
        } else {
            showModalAlert(data.message || 'Vote submission failed.');
            btnEl.disabled = false;
            if (blankBtn) blankBtn.disabled = false;
            btnEl.innerHTML = '<i data-lucide="send"></i> ' + btnLabel;
            lucide.createIcons();
        }
    } catch (err) {
        showModalAlert('Connection error. Please try again.');
        btnEl.disabled = false;
        if (blankBtn) blankBtn.disabled = false;
        btnEl.innerHTML = '<i data-lucide="send"></i> ' + btnLabel;
        lucide.createIcons();
    }
}

// ── Submit vote (with selected candidates) ────────────────────────────────────
async function submitVote() {
    const cnt = selected.size;
    if (cnt > 0 && cnt !== MAX_WINNERS) {
        const confirm = window.confirm(
            'You have selected ' + cnt + ' candidate(s) but a valid vote requires exactly ' + MAX_WINNERS + '.\n\n' +
            'Your vote will be recorded as SPOILT and will not count toward any candidate\'s total.\n\n' +
            'Click OK to submit as spoilt, or Cancel to adjust your selection.'
        );
        if (!confirm) return;
    }
    const btn = document.getElementById('voteBtn');
    await castBallot(Array.from(selected), btn, 'Submit Vote');
}

// ── Submit blank vote (zero candidates) ───────────────────────────────────────
async function submitBlankVote() {
    if (selected.size > 0) {
        const confirm = window.confirm(
            'You have ' + selected.size + ' candidate(s) selected, but you clicked "Submit Blank Vote".\n\n' +
            'A blank vote submits with NO candidates selected and will be recorded as SPOILT.\n\n' +
            'Click OK to submit a blank vote, or Cancel to go back.'
        );
        if (!confirm) return;
    } else {
        const confirm = window.confirm(
            'You are about to submit a BLANK VOTE with no candidates selected.\n\n' +
            'This will be recorded as a spoilt vote and will not count toward any candidate.\n\n' +
            'Click OK to confirm, or Cancel to go back and make a selection.'
        );
        if (!confirm) return;
    }
    const btn = document.getElementById('blankBtn');
    await castBallot([], btn, 'Submit Blank Vote');
}

// ── Logout ────────────────────────────────────────────────────────────────────
async function doLogout() {
    await fetch('auth.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:'action=logout'});
    window.location.href = 'login.php';
}

// ── Helpers ───────────────────────────────────────────────────────────────────
function showModalAlert(msg) {
    const el = document.getElementById('modalAlert');
    document.getElementById('modalAlertMsg').textContent = msg;
    el.classList.add('show');
}
function hideModalAlert() {
    document.getElementById('modalAlert').classList.remove('show');
}
function showToast(type, msg) {
    const t = document.getElementById('toast');
    document.getElementById('toastMsg').textContent = msg;
    t.className = 'toast show ' + type;
    setTimeout(() => t.classList.remove('show'), 4000);
}
</script>
</body>
</html>
