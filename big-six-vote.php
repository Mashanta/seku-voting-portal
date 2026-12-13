<?php
/**
 * SEKU Voting Portal — Vote Session 2: Big Six Elections
 * Only winning delegates and approved Big Six candidates may access this page.
 */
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
$admission = $_SESSION['admission_number'] ?? '';

// Load student + dept info
$stmt = $db->prepare("
    SELECT s.*, sc.school_name, sc.school_code, sc.color AS school_color,
           d.dept_name, d.admission_prefix, d.winners_count
    FROM students s
    JOIN schools sc ON s.school_id = sc.school_id
    JOIN departments d ON s.dept_id = d.dept_id
    WHERE s.student_id = ? LIMIT 1
");
$stmt->execute([$userId]);
$student = $stmt->fetch();
if (!$student) { session_destroy(); header('Location: login.php'); exit; }

$schoolColors = getSchoolColorMap();
$satPrefixes  = getSatellitePrefixes();
$userColor    = $schoolColors[$student['school_code']] ?? '#0b2a4a';
$fullName     = $student['first_name'] . ' ' . $student['surname'];
$initials     = strtoupper(substr($student['first_name'],0,1).substr($student['surname'],0,1));

// Get active election and vote session
$vInfo      = getVoteSession($db);
$election   = $vInfo['election'];
$electionId = $vInfo['election_id'];
$voteSession = $vInfo['session'];
$session1ResultsPublished = $election && (int)($election['session1_results_published'] ?? 0) === 1;

// Check session is open
if ($voteSession !== 'session2' || !$session1ResultsPublished) {
    $msg = $voteSession === 'session2' && !$session1ResultsPublished
        ? 'Session 2 is paused until the Chief Registrar announces the Session 1 results publicly.'
        : match($voteSession) {
            'none'            => 'Vote Session 2 has not started yet. Applications are still open.',
            'session1'        => 'Vote Session 1 is currently active. Please vote for your department delegates first.',
            'session1_closed' => 'Vote Session 1 has ended. Please wait for the Chief Registrar to announce its results before Session 2 opens.',
            'session2_closed' => 'The Big Six election is now closed. Check the results page for announced outcomes.',
            default           => 'Vote Session 2 is not currently available.',
        };
    $redirectPage = 'vote-cast.php';
    ?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Session 2 Not Open</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>*{margin:0;padding:0;box-sizing:border-box;font-family:'Inter',sans-serif}body{display:flex;align-items:center;justify-content:center;min-height:100vh;background:#f4f6f9}
    .box{background:#fff;border-radius:14px;padding:40px;max-width:500px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.1)}
    .icon{width:56px;height:56px;color:#0b2a4a;margin:0 auto 16px}
    h2{font-size:20px;font-weight:700;color:#0b2a4a;margin-bottom:8px}
    p{font-size:13px;color:#6c7a89;margin-bottom:20px;line-height:1.6}
    a{display:inline-flex;align-items:center;gap:6px;background:#0b2a4a;color:#fff;padding:10px 20px;border-radius:8px;text-decoration:none;font-size:13px;font-weight:600}
    </style></head><body>
    <div class="box">
        <i data-lucide="clock" class="icon"></i>
        <h2>Session 2 Not Available</h2>
        <p><?= htmlspecialchars($msg) ?></p>
        <a href="<?= $redirectPage ?>"><i data-lucide="arrow-left"></i> Back to Dashboard</a>
    </div>
    <script>lucide.createIcons();</script>
    </body></html><?php exit;
}

$voterEligibility = checkVoterEligibility($db, $userId);
if (!$voterEligibility['eligible']) {
    http_response_code(403);
    ?>
    <!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Voting Unavailable</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
    <style>*{box-sizing:border-box;font-family:'Inter',sans-serif}body{display:flex;align-items:center;justify-content:center;min-height:100vh;background:#f4f6f9;margin:0}.box{background:#fff;border-radius:14px;padding:36px;max-width:520px;width:calc(100% - 32px);box-shadow:0 4px 20px rgba(0,0,0,.1)}h2{color:#0b2a4a;margin:0 0 12px}p,li{font-size:14px;color:#6c7a89;line-height:1.6}a{display:inline-flex;margin-top:16px;background:#0b2a4a;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600}</style>
    </head><body><div class="box">
    <h2>Voting unavailable</h2>
    <p>Your account does not currently meet the voting requirements:</p>
    <ul><?php foreach ($voterEligibility['fail'] as $reason): ?><li><?= htmlspecialchars($reason) ?></li><?php endforeach; ?></ul>
    <?php if (!(int)$student['reported_to_school']): ?>
    <a href="report-to-school.php">Report to School</a>
    <?php endif; ?>
    <a href="vote-cast.php">Back to voting</a>
    </div></body></html>
    <?php
    exit;
}

// Check eligibility: winning delegate OR approved Big Six candidate
$isWinningDel  = isWinningDelegate($db, $userId, $electionId);
$isBigSixCand  = isApprovedBigSixCandidate($db, $userId, $electionId);
$isSatellite   = in_array($student['admission_prefix'], $satPrefixes);

if (!$isWinningDel && !$isBigSixCand) {
    ?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Not Eligible</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>*{margin:0;padding:0;box-sizing:border-box;font-family:'Inter',sans-serif}body{display:flex;align-items:center;justify-content:center;min-height:100vh;background:#f4f6f9}
    .box{background:#fff;border-radius:14px;padding:40px;max-width:520px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.1)}
    .icon{width:56px;height:56px;color:#dc2626;margin:0 auto 16px}
    h2{font-size:20px;font-weight:700;color:#0b2a4a;margin-bottom:8px}p{font-size:13px;color:#6c7a89;margin-bottom:20px;line-height:1.6}
    a{display:inline-flex;align-items:center;gap:6px;background:#0b2a4a;color:#fff;padding:10px 20px;border-radius:8px;text-decoration:none;font-size:13px;font-weight:600}
    </style></head><body>
    <div class="box">
        <i data-lucide="shield-x" class="icon"></i>
        <h2>Not Eligible for Session 2</h2>
        <p>Only <strong>winning delegates</strong> and <strong>approved Big Six candidates</strong> are eligible to vote in Vote Session 2.<br><br>
        <?php if (!$session1ResultsPublished): ?>
            Session 1 results are still private. The Chief Registrar will announce them before Session 2 access is confirmed.
        <?php else: ?>
            You did not win a delegate seat in Session 1, and you are not an approved Big Six candidate.
        <?php endif; ?></p>
        <a href="vote-cast.php"><i data-lucide="arrow-left"></i> Back</a>
    </div>
    <script>lucide.createIcons();</script>
    </body></html><?php exit;
}

// Check if already voted in session 2
$hasVotedS2 = (bool) $student['big_six_voted'];

// Load Big Six positions with their candidates
$bigSixRows = $db->prepare("
    SELECT p.position_id, p.position_name, p.max_winners,
           c.candidate_id, c.passport_photo, c.vice_chair_admission, c.vice_chair_name,
           c.application_status,
           (s.first_name || ' ' || s.surname) AS full_name,
           s.year_of_study, s.grade, s.gender, s.admission_number,
            a.cumulative_average, a.average_grade, a.uses_letter_midpoints, a.uses_synthetic_demo,
           (SELECT COUNT(*) FROM votes v2 WHERE v2.candidate_id = c.candidate_id AND v2.election_id = p.election_id) AS vote_count
    FROM positions p
    LEFT JOIN candidates c   ON c.position_id = p.position_id AND c.application_status = 'Approved'
     LEFT JOIN students s     ON c.student_id = s.student_id
     LEFT JOIN student_academic_averages a ON a.student_id = s.student_id
    WHERE p.election_id = ? AND p.position_type = 'Big Six'
    ORDER BY p.position_id, s.first_name
");
$bigSixRows->execute([$electionId]);
$rawRows = $bigSixRows->fetchAll();

// Build positions map
$bigSixPositions = [];
foreach ($rawRows as $r) {
    $pid = $r['position_id'];
    if (!isset($bigSixPositions[$pid])) {
        $bigSixPositions[$pid] = [
            'position_id'   => $pid,
            'position_name' => $r['position_name'],
            'max_winners'   => (int)$r['max_winners'],
            'candidates'    => [],
        ];
    }
    if ($r['candidate_id']) {
        // Satellite Rep: only satellite delegates can vote
        if ($r['position_name'] === 'Satellite Representative' && !$isSatellite && !$isBigSixCand) continue;
        $bigSixPositions[$pid]['candidates'][] = [
            'id'           => $r['candidate_id'],
            'full_name'    => $r['full_name'],
            'year'         => $r['year_of_study'],
            'average'      => $r['cumulative_average'],
            'average_grade'=> $r['average_grade'],
            'uses_midpoints' => $r['uses_letter_midpoints'],
            'uses_synthetic_demo' => $r['uses_synthetic_demo'],
            'gender'       => $r['gender'],
            'admission'    => $r['admission_number'],
            'photo'        => $r['passport_photo'],
            'vc_name'      => $r['vice_chair_name'],
            'vc_admission' => $r['vice_chair_admission'],
            'vote_count'   => (int)$r['vote_count'],
        ];
    }
}

// Find which positions this voter already voted for
$alreadyVotedPositions = [];
if ($electionId) {
    $avStmt = $db->prepare("SELECT DISTINCT position_id FROM votes WHERE voter_id=? AND election_id=? AND vote_session='session2'");
    $avStmt->execute([$userId, $electionId]);
    $alreadyVotedPositions = array_column($avStmt->fetchAll(), 'position_id');
}

$bigSixRules = getBigSixSeatRules();
$iconMap = ['crown'=>'👑','pen-tool'=>'✒️','coins'=>'💰','book-open'=>'📖','heart-handshake'=>'🤝','map-pin'=>'📍'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Vote Session 2 — Big Six Elections | SEKU</title>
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
.user-name{font-size:12px;font-weight:600;color:#fff;line-height:1.3}
.user-sub{font-size:10px;color:#9fb3c8;margin-top:1px}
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
.page-header{margin-bottom:20px}
.page-header h1{font-size:22px;font-weight:700;color:#0b2a4a;margin-bottom:4px}
.page-header p{font-size:13px;color:#6c7a89}

.eligibility-badge{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:20px;font-size:12px;font-weight:600;margin-bottom:16px}
.badge-delegate{background:#d1fae5;color:#065f46;border:1px solid #a7f3d0}
.badge-candidate{background:#dbeafe;color:#1e40af;border:1px solid #93c5fd}
.badge-satellite{background:#fef3c7;color:#92400e;border:1px solid #fde68a}

.alert{padding:12px 16px;border-radius:8px;margin-bottom:16px;font-size:13px;display:flex;align-items:flex-start;gap:10px}
.alert i{width:16px;height:16px;flex-shrink:0;margin-top:1px}
.alert-success{background:#d1fae5;border:1px solid #10b981;color:#065f46}
.alert-info{background:#eff6ff;border:1px solid #93c5fd;color:#1e40af}
.alert-warning{background:#fefce8;border:1px solid #fbbf24;color:#78350f}

.voted-banner{background:linear-gradient(135deg,#d1fae5,#a7f3d0);border:2px solid #10b981;border-radius:12px;padding:20px;text-align:center;margin-bottom:20px}
.voted-banner i{width:36px;height:36px;color:#059669;margin-bottom:10px}
.voted-banner h2{font-size:18px;font-weight:700;color:#065f46;margin-bottom:6px}
.voted-banner p{font-size:13px;color:#047857}

/* Position card */
.position-card{background:#fff;border-radius:14px;padding:20px;margin-bottom:20px;box-shadow:0 2px 10px rgba(0,0,0,.06);border:2px solid #e5e7eb;transition:.2s}
.position-card.voted{border-color:#10b981;background:linear-gradient(to bottom right,#fff,#f0fdf4)}
.position-card.locked{opacity:.7;border-color:#e5e7eb}
.pos-hdr{display:flex;align-items:center;gap:12px;margin-bottom:14px;padding-bottom:12px;border-bottom:1px solid #f3f4f6}
.pos-icon{width:44px;height:44px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0}
.pos-info h2{font-size:15px;font-weight:700;color:#0b2a4a;margin-bottom:2px}
.pos-info p{font-size:11px;color:#6c7a89}
.pos-status{margin-left:auto;font-size:11px;font-weight:600;padding:4px 10px;border-radius:20px}
.pos-voted{background:#d1fae5;color:#065f46}
.pos-open{background:#dbeafe;color:#1e40af}
.pos-satellite-locked{background:#fef3c7;color:#92400e}

.satellite-notice{background:#fefce8;border:1px solid #fde68a;border-radius:8px;padding:10px 14px;font-size:12px;color:#78350f;margin-bottom:12px;display:flex;align-items:center;gap:8px}
.satellite-notice i{width:14px;height:14px;flex-shrink:0}

/* Candidate grid */
.cand-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:12px;margin-bottom:16px}
.cand-card{border:2px solid #e5e7eb;border-radius:10px;padding:14px 12px;text-align:center;cursor:pointer;transition:.2s;background:#fafafa;position:relative;user-select:none}
.cand-card:hover:not(.disabled){border-color:#0b2a4a;background:#f0f7ff;transform:translateY(-2px)}
.cand-card.selected{border-color:#0b2a4a;background:#f0f7ff;box-shadow:0 0 0 3px rgba(11,42,74,.15)}
.cand-card.disabled{opacity:.6;cursor:not-allowed}
.cand-photo{width:56px;height:56px;border-radius:50%;background:#e5e7eb;display:flex;align-items:center;justify-content:center;margin:0 auto 8px;font-size:16px;font-weight:700;color:#6b7280;overflow:hidden}
.cand-photo img{width:100%;height:100%;object-fit:cover;border-radius:50%}
.cand-name{font-size:12px;font-weight:700;color:#0b2a4a;margin-bottom:3px;line-height:1.3}
.cand-detail{font-size:10px;color:#6c7a89;margin-bottom:2px}
.cand-vc{font-size:10px;color:#1e40af;background:#eff6ff;padding:2px 6px;border-radius:4px;margin-top:4px}
.check-mark{position:absolute;top:8px;right:8px;width:20px;height:20px;background:#0b2a4a;border-radius:50%;display:none;align-items:center;justify-content:center}
.check-mark i{width:12px;height:12px;color:#fff}
.cand-card.selected .check-mark{display:flex}
.no-cands{text-align:center;padding:20px;color:#9ca3af;font-size:12px;font-style:italic}

.vote-footer{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.selection-info{font-size:12px;color:#6c7a89}
.selection-info strong{color:#0b2a4a}
.submit-btn{display:inline-flex;align-items:center;gap:8px;padding:11px 22px;background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;border:none;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;transition:.2s}
.submit-btn:hover:not(:disabled){transform:translateY(-1px);box-shadow:0 4px 12px rgba(11,42,74,.25)}
.submit-btn:disabled{opacity:.5;cursor:not-allowed}
.submit-btn i{width:15px;height:15px}

/* Summary modal */
.modal-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:1000;align-items:center;justify-content:center}
.modal-overlay.open{display:flex}
.modal{background:#fff;border-radius:14px;padding:28px;width:520px;max-width:95vw;box-shadow:0 20px 60px rgba(0,0,0,.2);max-height:90vh;overflow-y:auto}
.modal h3{font-size:17px;font-weight:700;color:#0b2a4a;margin-bottom:6px}
.modal p{font-size:13px;color:#6c7a89;margin-bottom:16px}
.vote-summary{border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;margin-bottom:16px}
.vote-summary-row{display:flex;justify-content:space-between;align-items:center;padding:8px 12px;border-bottom:1px solid #f3f4f6;font-size:12px}
.vote-summary-row:last-child{border-bottom:none}
.vote-summary-pos{color:#6b7280;font-weight:500}
.vote-summary-name{color:#0b2a4a;font-weight:700;text-align:right}
.modal-btns{display:flex;gap:8px;justify-content:flex-end}
.btn{display:inline-flex;align-items:center;gap:6px;padding:9px 18px;border:none;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;transition:.2s}
.btn i{width:14px;height:14px}
.btn-cancel{background:#f3f4f6;color:#374151}
.btn-cancel:hover{background:#e5e7eb}
.btn-confirm{background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff}
.btn-confirm:hover{transform:translateY(-1px);box-shadow:0 4px 12px rgba(11,42,74,.25)}

#toast{position:fixed;bottom:24px;right:24px;background:#0b2a4a;color:#fff;padding:12px 18px;border-radius:10px;font-size:13px;box-shadow:0 4px 20px rgba(0,0,0,.2);display:none;align-items:center;gap:8px;z-index:2000;max-width:320px}
#toast.show{display:flex}
#toast i{width:16px;height:16px;flex-shrink:0}
#toast.toast-ok{background:#059669}
#toast.toast-err{background:#dc2626}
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
        <a href="big-six-vote.php" class="active"><i data-lucide="star"></i> Session 2 — Big Six</a>
        <a href="candidate.php"><i data-lucide="user-check"></i> Apply as Candidate</a>
        <a href="candidate.php#constitutions"><i data-lucide="book-open"></i> SEKU Constitutions</a>
        <a href="report-to-school.php"><i data-lucide="clipboard-check"></i> Report to School</a>
        <a href="candidates-list.php"><i data-lucide="users"></i> View Candidates</a>
        <a href="results.php"><i data-lucide="bar-chart-2"></i> Results</a>
        <a href="admin-dashboard.php" style="margin-top:6px;border-top:1px solid rgba(255,255,255,.1);padding-top:10px;opacity:.75"><i data-lucide="shield-check"></i> Admin Portal</a>
    </nav>
    <div class="user-section">
        <div class="user-card">
            <div class="user-avatar" style="background:<?= htmlspecialchars($userColor) ?>"><?= htmlspecialchars($initials) ?></div>
            <div>
                <div class="user-name"><?= htmlspecialchars($fullName) ?></div>
                <div class="user-sub"><?= htmlspecialchars($student['school_name']) ?></div>
                <div class="user-sub"><?= htmlspecialchars($student['dept_name']) ?></div>
            </div>
        </div>
        <div class="user-admission"><?= htmlspecialchars($admission) ?></div><br>
        <button class="logout-btn" onclick="fetch('auth.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=logout'}).then(()=>location.href='login.php')">
            <i data-lucide="log-out"></i> Sign Out
        </button>
    </div>
</div>

<div class="main">
    <div class="page-header">
        <h1>Vote Session 2 — Big Six Elections</h1>
        <p>You are voting for the SEKU Students Council leadership positions. Select one candidate per position.</p>
    </div>

    <!-- Eligibility badges -->
    <?php if ($isWinningDel): ?>
    <span class="eligibility-badge badge-delegate"><i data-lucide="award" style="width:14px;height:14px"></i> Winning Delegate — Eligible to Vote</span>
    <?php endif; ?>
    <?php if ($isBigSixCand): ?>
    <span class="eligibility-badge badge-candidate" style="margin-left:6px"><i data-lucide="star" style="width:14px;height:14px"></i> Approved Big Six Candidate — Eligible to Vote</span>
    <?php endif; ?>
    <?php if ($isSatellite): ?>
    <span class="eligibility-badge badge-satellite" style="margin-left:6px"><i data-lucide="map-pin" style="width:14px;height:14px"></i> Satellite Campus Delegate</span>
    <?php endif; ?>

    <?php if ($hasVotedS2): ?>
    <div class="voted-banner" style="margin-top:16px">
        <div><i data-lucide="check-circle-2"></i></div>
        <h2>You have already voted in Session 2</h2>
        <p>Your votes for the Big Six have been recorded. Thank you for participating in the SEKU Students Council Elections.</p>
        <a href="results.php" style="display:inline-flex;align-items:center;gap:6px;margin-top:12px;background:#059669;color:#fff;padding:10px 20px;border-radius:8px;text-decoration:none;font-size:13px;font-weight:600"><i data-lucide="bar-chart-2" style="width:14px;height:14px"></i> View Results</a>
    </div>
    <?php else: ?>
    <div class="alert alert-info" style="margin-top:16px">
        <i data-lucide="info"></i>
        <div><strong>How to vote:</strong> For each Big Six position below, click on your preferred candidate to select them, then click "Submit All Votes" at the bottom. You can only vote once — your choices cannot be changed after submission.</div>
    </div>
    <?php if (!$isSatellite && $isWinningDel): ?>
    <div class="alert alert-warning">
        <i data-lucide="alert-triangle"></i>
        <div><strong>Note:</strong> The <em>Satellite Representative</em> position is only voted on by delegates from Kitui Campus and Wote Campus. This position is not shown in your ballot.</div>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <!-- Big Six Positions -->
    <?php foreach ($bigSixPositions as $pos): ?>
    <?php
        $posId    = $pos['position_id'];
        $posName  = $pos['position_name'];
        $cands    = $pos['candidates'];
        $hasVoted = in_array($posId, $alreadyVotedPositions);
        $rule     = $bigSixRules[$posName] ?? [];
        $color    = $rule['color'] ?? '#0b2a4a';
        // Satellite check: if not satellite and not big six candidate, skip
        $isSatPos = ($posName === 'Satellite Representative');
        if ($isSatPos && !$isSatellite && !$isBigSixCand) continue;
    ?>
    <div class="position-card <?= $hasVotedS2 || $hasVoted ? 'voted' : '' ?>" id="pos-<?= $posId ?>">
        <div class="pos-hdr">
            <div class="pos-icon" style="background:<?= $color ?>20"><?= $iconMap[$rule['icon'] ?? ''] ?? '⭐' ?></div>
            <div class="pos-info">
                <h2><?= htmlspecialchars($posName) ?></h2>
                <p><?= htmlspecialchars($rule['description'] ?? '') ?></p>
            </div>
            <div class="pos-status <?= $hasVotedS2 || $hasVoted ? 'pos-voted' : 'pos-open' ?>">
                <?= $hasVotedS2 || $hasVoted ? '✓ Voted' : 'Select 1' ?>
            </div>
        </div>

        <?php if ($isSatPos && $isSatellite): ?>
        <div class="satellite-notice">
            <i data-lucide="map-pin"></i>
            You are a satellite campus delegate — you are eligible to vote for the Satellite Representative.
        </div>
        <?php endif; ?>

        <?php if (empty($cands)): ?>
        <div class="no-cands">No approved candidates for this position yet.</div>
        <?php else: ?>
        <div class="cand-grid" data-pos="<?= $posId ?>">
            <?php foreach ($cands as $c):
                $ci = strtoupper(substr(explode(' ',$c['full_name'])[0],0,1).substr(explode(' ',$c['full_name'],2)[1]??'',0,1));
            ?>
            <div class="cand-card <?= $hasVotedS2 || $hasVoted ? 'disabled' : '' ?>"
                 data-cand="<?= $c['id'] ?>"
                 data-pos="<?= $posId ?>"
                 data-name="<?= htmlspecialchars($c['full_name'], ENT_QUOTES) ?>"
                 onclick="selectCandidate(this)">
                <div class="check-mark"><i data-lucide="check"></i></div>
                <div class="cand-photo">
                    <?php if ($c['photo'] && file_exists($c['photo'])): ?>
                        <img src="<?= htmlspecialchars($c['photo']) ?>" alt="">
                    <?php else: ?><?= htmlspecialchars($ci) ?><?php endif; ?>
                </div>
                <div class="cand-name"><?= htmlspecialchars($c['full_name']) ?></div>
                <div class="cand-detail">Yr <?= $c['year'] ?> · Average <?= $c['average'] !== null ? number_format((float)$c['average'], 2).'%' : 'N/A' ?><?= $c['average_grade'] ? ' ('.htmlspecialchars($c['average_grade']).')' : '' ?><?= !empty($c['uses_midpoints']) ? ' · estimated midpoint(s)' : '' ?><?= !empty($c['uses_synthetic_demo']) ? ' · demo marks' : '' ?></div>
                <div class="cand-detail"><?= htmlspecialchars($c['gender']) ?></div>
                <?php if ($c['vc_name']): ?>
                <div class="cand-vc">VC: <?= htmlspecialchars($c['vc_name']) ?></div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>

    <?php if (!$hasVotedS2): ?>
    <!-- Submit -->
    <div style="background:#fff;border-radius:12px;padding:20px;box-shadow:0 2px 8px rgba(0,0,0,.06);margin-bottom:20px">
        <div class="vote-footer">
            <div class="selection-info" id="selectionInfo">Select one candidate per position above.</div>
            <button class="submit-btn" id="submitBtn" onclick="showConfirmModal()" disabled>
                <i data-lucide="send"></i> Submit All Votes
            </button>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Confirmation modal -->
<div class="modal-overlay" id="confirmModal">
    <div class="modal">
        <h3>Confirm Your Votes</h3>
        <p>Please review your selections before submitting. <strong>You cannot change your votes after submission.</strong></p>
        <div class="vote-summary" id="voteSummary"></div>
        <div class="modal-btns">
            <button class="btn btn-cancel" onclick="closeModal()"><i data-lucide="x"></i> Review Again</button>
            <button class="btn btn-confirm" id="confirmBtn" onclick="submitVotes()"><i data-lucide="send"></i> Confirm & Submit</button>
        </div>
    </div>
</div>

<div id="toast"><i data-lucide="info" id="toastIcon"></i><span id="toastMsg"></span></div>

<script>
lucide.createIcons();

const electionId = <?= $electionId ?>;
const voteCsrfToken = <?= json_encode($voteCsrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const selections = {}; // posId -> {candId, candName}

function selectCandidate(card) {
    if (card.classList.contains('disabled')) return;
    const posId   = card.dataset.pos;
    const candId  = card.dataset.cand;
    const candName = card.dataset.name;
    const grid = document.querySelector('.cand-grid[data-pos="' + posId + '"]');
    grid.querySelectorAll('.cand-card').forEach(c => c.classList.remove('selected'));
    card.classList.add('selected');
    selections[posId] = {candId, candName};
    updateFooter();
}

function updateFooter() {
    const totalPos = document.querySelectorAll('.cand-grid').length;
    const selected = Object.keys(selections).length;
    document.getElementById('selectionInfo').innerHTML =
        '<strong>' + selected + ' / ' + totalPos + '</strong> positions selected';
    document.getElementById('submitBtn').disabled = (selected < totalPos);
}

function showConfirmModal() {
    const summary = document.getElementById('voteSummary');
    const grids   = document.querySelectorAll('.cand-grid');
    let allSelected = true;
    let html = '';
    grids.forEach(g => {
        const posId = g.dataset.pos;
        const posCard = document.getElementById('pos-' + posId);
        const posName = posCard.querySelector('.pos-info h2').textContent;
        const sel = selections[posId];
        if (!sel) { allSelected = false; return; }
        html += `<div class="vote-summary-row"><span class="vote-summary-pos">${posName}</span><span class="vote-summary-name">${sel.candName}</span></div>`;
    });
    if (!allSelected) { showToast('Please select a candidate for every position.','error'); return; }
    summary.innerHTML = html;
    document.getElementById('confirmModal').classList.add('open');
    lucide.createIcons();
}

function closeModal() {
    document.getElementById('confirmModal').classList.remove('open');
}

async function submitVotes() {
    document.getElementById('confirmBtn').disabled = true;
    document.getElementById('confirmBtn').innerHTML = '<i data-lucide="loader-2"></i> Submitting...';
    lucide.createIcons();

    const votes = Object.entries(selections).map(([posId, {candId}]) => ({
        position_id: parseInt(posId),
        candidate_id: parseInt(candId),
    }));

    try {
        const res  = await fetch('vote-api.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({action: 'submit_big_six_votes', votes, election_id: electionId, csrf_token: voteCsrfToken}),
        });
        const data = await res.json();
        closeModal();
        if (data.success) {
            showToast(data.message || 'Votes submitted successfully!', 'ok');
            setTimeout(() => location.reload(), 2000);
        } else {
            showToast(data.message || 'An error occurred.', 'error');
            document.getElementById('confirmBtn').disabled = false;
            document.getElementById('confirmBtn').innerHTML = '<i data-lucide="send"></i> Confirm & Submit';
            lucide.createIcons();
        }
    } catch (e) {
        showToast('Network error. Please try again.', 'error');
        document.getElementById('confirmBtn').disabled = false;
    }
}

function showToast(msg, type) {
    const t = document.getElementById('toast');
    t.className = 'show toast-' + (type === 'ok' ? 'ok' : 'err');
    document.getElementById('toastMsg').textContent = msg;
    lucide.createIcons();
    setTimeout(() => t.classList.remove('show'), 4000);
}

document.getElementById('confirmModal').addEventListener('click', e => {
    if (e.target === document.getElementById('confirmModal')) closeModal();
});
</script>
</body>
</html>
