<?php
if (session_status() === PHP_SESSION_NONE) session_start();

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/db.php';
$db = getDB();
$userId = (int)$_SESSION['user_id'];

$studentStmt = $db->prepare("
    SELECT student_id, first_name, surname, academic_status,
           registered_current_semester, reported_to_school, reported_to_school_at
    FROM students
    WHERE student_id=?
    LIMIT 1
");
$studentStmt->execute([$userId]);
$student = $studentStmt->fetch();
if (!$student) {
    session_destroy();
    header('Location: login.php');
    exit;
}

if (empty($_SESSION['school_report_csrf'])) {
    $_SESSION['school_report_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = (string)$_SESSION['school_report_csrf'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (
        empty($_SESSION['school_report_csrf']) ||
        !hash_equals($_SESSION['school_report_csrf'], (string)($_POST['csrf_token'] ?? ''))
    ) {
        http_response_code(403);
        $error = 'Your session verification expired. Refresh this page and try again.';
    } elseif ((string)($_POST['action'] ?? '') !== 'report_to_school') {
        http_response_code(400);
        $error = 'This reporting action is not valid.';
    } else {
        try {
            $reportStmt = $db->prepare("
                UPDATE students
                SET reported_to_school=1,
                    reported_to_school_at=COALESCE(reported_to_school_at, CURRENT_TIMESTAMP),
                    academic_status='Active',
                    registered_current_semester=1
                WHERE student_id=?
            ");
            $reportStmt->execute([$userId]);
            $_SESSION['school_report_notice'] = 'Your report to school has been recorded. Your student status is now Active and registered for the current semester.';
            header('Location: report-to-school.php');
            exit;
        } catch (Throwable $e) {
            error_log('Student report-to-school update failed: ' . $e->getMessage());
            http_response_code(500);
            $error = 'Your report could not be saved. Please refresh and try again.';
        }
    }
}

$notice = (string)($_SESSION['school_report_notice'] ?? '');
unset($_SESSION['school_report_notice']);
$eligibility = checkVoterEligibility($db, $userId);
$reportedAt = !empty($student['reported_to_school_at'])
    ? date('F j, Y, g:i a', strtotime((string)$student['reported_to_school_at']))
    : '';
$fullName = trim((string)$student['first_name'] . ' ' . (string)$student['surname']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Report to School — SEKU Voting Portal</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        *{box-sizing:border-box}
        body{margin:0;background:#f3f6fa;color:#162338;font-family:Inter,Arial,sans-serif}
        .layout{min-height:100vh;display:flex}
        .sidebar{width:220px;flex-shrink:0;background:#0b2a4a;color:#fff;padding:20px 14px;display:flex;flex-direction:column}
        .brand{font-size:18px;font-weight:800;padding:4px 10px 26px}
        .brand span{display:block;font-size:11px;color:#a7b5c7;font-weight:500;margin-top:4px}
        .nav-label{font-size:10px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:#91a4ba;padding:0 10px 10px}
        .nav{display:grid;gap:5px}
        .nav a{color:#dce6f0;text-decoration:none;padding:11px 10px;border-radius:8px;font-size:13px;display:flex;align-items:center;gap:10px}
        .nav a:hover,.nav a.active{background:#183f65;color:#fff}
        .nav a.active{box-shadow:inset 3px 0 #f4b400}
        .nav svg{width:17px;height:17px}
        .main{flex:1;min-width:0;padding:36px clamp(18px,5vw,64px)}
        .heading{margin-bottom:24px}
        .eyebrow{font-size:11px;text-transform:uppercase;letter-spacing:.1em;font-weight:800;color:#9a6b00}
        h1{font-size:30px;color:#0b2a4a;margin:7px 0}
        .heading p{color:#63738a;font-size:14px;margin:0}
        .card{max-width:760px;background:#fff;border:1px solid #e1e8f0;border-radius:16px;padding:28px;box-shadow:0 8px 28px rgba(16,42,70,.06)}
        .status{display:flex;gap:14px;align-items:flex-start;padding:18px;border-radius:12px;margin-bottom:20px}
        .status.success{background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46}
        .status.pending{background:#fffbeb;border:1px solid #fde68a;color:#854d0e}
        .status.error{background:#fef2f2;border:1px solid #fecaca;color:#991b1b}
        .status svg{width:22px;height:22px;flex:none}
        .status strong{display:block;margin-bottom:4px}
        .copy{font-size:14px;line-height:1.65;color:#526176;margin:0 0 20px}
        .meta{font-size:13px;color:#607087;line-height:1.8;margin-bottom:20px}
        .button{display:inline-flex;align-items:center;gap:9px;border:0;border-radius:9px;background:#0b2a4a;color:#fff;padding:13px 18px;font:700 14px Inter,Arial,sans-serif;cursor:pointer}
        .button:hover{background:#153e66}
        .button svg{width:18px;height:18px}
        .fine{font-size:12px;color:#77869a;line-height:1.6;margin-top:16px}
        .back{display:inline-flex;align-items:center;gap:7px;color:#1d4c77;text-decoration:none;font-size:13px;font-weight:700;margin-top:24px}
        .back svg{width:16px;height:16px}
        @media(max-width:900px){.layout{display:block}.sidebar{width:100%;padding:10px 12px;position:sticky;top:0;z-index:50;box-shadow:0 2px 10px rgba(0,0,0,.18)}.brand{padding:0 4px 8px;font-size:15px}.nav{display:flex;gap:6px;overflow-x:auto;padding-bottom:8px;-webkit-overflow-scrolling:touch;scrollbar-width:thin;scrollbar-color:rgba(255,255,255,.28) transparent}.nav::-webkit-scrollbar{height:4px}.nav::-webkit-scrollbar-thumb{background:rgba(255,255,255,.28);border-radius:99px}.nav::-webkit-scrollbar-track{background:transparent}.nav a{flex:none;white-space:nowrap;font-size:11.5px;padding:7px 10px;background:rgba(255,255,255,.07)}.nav-label{display:none}.main{padding:18px 12px}.card{padding:18px;max-width:100%}h1{font-size:21px}.heading p{font-size:13px}.button{width:100%;justify-content:center}}
        @media(max-width:420px){.brand{font-size:14px}.nav a{font-size:11px;padding:6px 9px}.main{padding:14px 10px}.card{padding:16px}}
    </style>
</head>
<body>
<div class="layout">
    <aside class="sidebar">
        <div class="brand">SEKU <span>Voting Portal</span></div>
        <div class="nav-label">Student menu</div>
        <nav class="nav">
            <a href="vote-cast.php"><i data-lucide="vote"></i> Session 1</a>
            <a href="big-six-vote.php"><i data-lucide="star"></i> Session 2 — SGC</a>
            <a href="candidate.php"><i data-lucide="user-check"></i> Candidate panel</a>
            <a href="candidate.php#constitutions"><i data-lucide="book-open"></i> Constitutions</a>
            <a href="report-to-school.php" class="active" aria-current="page"><i data-lucide="clipboard-check"></i> Report to School</a>
            <a href="candidates-list.php"><i data-lucide="users"></i> Candidates</a>
            <a href="results.php"><i data-lucide="bar-chart-2"></i> Results</a>
        </nav>
    </aside>

    <main class="main">
        <header class="heading">
            <div class="eyebrow">Student registration</div>
            <h1>Report to School</h1>
            <p>Confirm that you have reported for the current semester.</p>
        </header>

        <section class="card" aria-labelledby="reportStatusHeading">
            <h2 id="reportStatusHeading" style="margin:0 0 18px;color:#0b2a4a;font-size:18px">
                <?= htmlspecialchars($fullName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
            </h2>

            <?php if ($notice !== ''): ?>
            <div class="status success" role="status">
                <i data-lucide="circle-check"></i>
                <div><strong>Report recorded</strong><?= htmlspecialchars($notice, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
            </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
            <div class="status error" role="alert">
                <i data-lucide="circle-alert"></i>
                <div><strong>Could not complete the report</strong><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
            </div>
            <?php endif; ?>

            <?php if ((int)$student['reported_to_school'] === 1): ?>
            <div class="status success">
                <i data-lucide="badge-check"></i>
                <div>
                    <strong>You have reported to school</strong>
                    <?php if ($reportedAt !== ''): ?>Recorded <?= htmlspecialchars($reportedAt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.<?php endif; ?>
                    Your academic status is <?= htmlspecialchars((string)$student['academic_status'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> and your current-semester registration is recorded.
                </div>
            </div>

            <?php if ($eligibility['eligible']): ?>
            <div class="status success">
                <i data-lucide="circle-check"></i>
                <div><strong>You are eligible to vote</strong>You can participate when an eligible voting session is open.</div>
            </div>
            <?php else: ?>
            <div class="status pending">
                <i data-lucide="info"></i>
                <div>
                    <strong>Additional voting checks apply</strong>
                    <ul style="margin:7px 0 0;padding-left:18px">
                        <?php foreach ($eligibility['fail'] as $reason): ?>
                        <li><?= htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
            <?php endif; ?>

            <?php else: ?>
            <div class="status pending">
                <i data-lucide="clipboard-check"></i>
                <div>
                    <strong>Report before voting</strong>
                    This confirmation records you as Active and registered for the current semester. Fee status does not affect voter eligibility; active suspensions still do.
                </div>
            </div>
            <p class="copy">Click only after you have reported to school. Your report is saved to your student record, and you will be eligible to vote when a session is open if you meet the remaining voting checks.</p>
            <form method="post" action="report-to-school.php" onsubmit="return confirm('Confirm that you have reported to school for the current semester?')">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                <input type="hidden" name="action" value="report_to_school">
                <button class="button" type="submit"><i data-lucide="clipboard-check"></i> I have reported to school</button>
            </form>
            <?php endif; ?>

            <p class="fine">This self-report updates your academic status to Active and marks you as registered for the current semester. Candidate seat requirements are separate and remain unchanged.</p>
            <a class="back" href="vote-cast.php"><i data-lucide="arrow-left"></i> Return to voting</a>
        </section>
    </main>
</div>
<script>if(window.lucide) lucide.createIcons();</script>
</body>
</html>
