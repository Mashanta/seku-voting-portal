<?php
/**
 * SEKU Voting Portal — Live Results API
 * Returns current vote counts for all positions in JSON.
 * Used for real-time polling on the results page.
 */
if (session_status() === PHP_SESSION_NONE) session_start();

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate');

$isAdmin   = isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
$isStudent = isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true;

if (!$isAdmin && !$isStudent) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

require_once 'db.php';
$db = getDB();

$vInfo       = getVoteSession($db);
$election    = $vInfo['election'];
$electionId  = $vInfo['election_id'];
$voteSession = $vInfo['session'];
$session1ResultsPublished = $election && (int)($election['session1_results_published'] ?? 0) === 1;
$session2ResultsPublished = $election && (int)($election['session2_results_published'] ?? 0) === 1;
$canViewSession1Results = $isAdmin || $session1ResultsPublished;
$canViewSession2Results = $isAdmin || $session2ResultsPublished;

if (!$electionId) {
    echo json_encode([
        'success' => true,
        'session' => 'none',
        'session1_results_published' => false,
        'session2_results_published' => false,
        'positions' => [],
        'stats' => [],
    ]);
    exit;
}

// ── Per-session voter counts ───────────────────────────────────────────────────
$s1q = $db->prepare("SELECT COUNT(DISTINCT voter_id) as c FROM votes WHERE election_id=? AND vote_session='session1'");
$s1q->execute([$electionId]);
$s1Voters = (int)$s1q->fetch()['c'];

$s2q = $db->prepare("SELECT COUNT(DISTINCT voter_id) as c FROM votes WHERE election_id=? AND vote_session='session2'");
$s2q->execute([$electionId]);
$s2Voters = (int)$s2q->fetch()['c'];

$totalStudents = (int)$db->query("SELECT COUNT(*) FROM students")->fetchColumn();

$winnersCount = 0;
$wstmt = $db->prepare("SELECT COUNT(*) as c FROM candidate_ballot_positions ballot_candidate
    JOIN positions p ON p.position_id=ballot_candidate.position_id
    WHERE p.election_id=? AND p.position_type='Delegate' AND ballot_candidate.is_winner=1");
$wstmt->execute([$electionId]);
$winnersCount = (int)$wstmt->fetch()['c'];
$eligibleSessionTwoVotersStmt = $db->prepare("SELECT COUNT(*) FROM (
    SELECT c.student_id FROM candidates c
    JOIN positions p ON p.position_id=c.position_id
    WHERE p.election_id=? AND p.position_type='Big Six' AND c.application_status='Approved'
    UNION
    SELECT c.student_id FROM candidate_ballot_positions ballot_candidate
    JOIN candidates c ON c.candidate_id=ballot_candidate.candidate_id
    WHERE ballot_candidate.election_id=? AND ballot_candidate.is_winner=1
)");
$eligibleSessionTwoVotersStmt->execute([$electionId, $electionId]);
$eligibleSessionTwoVoters = (int)$eligibleSessionTwoVotersStmt->fetchColumn();

// ── Spoilt vote counts ─────────────────────────────────────────────────────────
$s1SpoiltQ = $db->prepare("SELECT COUNT(*) as c FROM vote_submissions WHERE election_id=? AND vote_session='session1' AND vote_type='spoilt'");
$s1SpoiltQ->execute([$electionId]);
$s1Spoilt = (int)$s1SpoiltQ->fetch()['c'];

$s2SpoiltQ = $db->prepare("SELECT COUNT(*) as c FROM vote_submissions WHERE election_id=? AND vote_session='session2' AND vote_type='spoilt'");
$s2SpoiltQ->execute([$electionId]);
$s2Spoilt = (int)$s2SpoiltQ->fetch()['c'];

// ── Big Six results ────────────────────────────────────────────────────────────
$bigSixRows = $db->prepare("
    SELECT p.position_id, p.position_name, p.max_winners,
           c.candidate_id, c.passport_photo, c.vice_chair_name, c.vice_chair_admission, c.is_winner,
           (s.first_name || ' ' || s.surname) AS full_name,
           s.year_of_study, s.grade, s.gender, s.tribe,
           COUNT(v.vote_id) AS vote_count
    FROM positions p
    LEFT JOIN candidates c   ON c.position_id = p.position_id AND c.application_status = 'Approved'
    LEFT JOIN students s     ON c.student_id = s.student_id
    LEFT JOIN votes v        ON v.candidate_id = c.candidate_id AND v.election_id = p.election_id AND v.vote_session = 'session2' AND (v.is_spoilt IS NULL OR v.is_spoilt = 0)
    WHERE p.election_id = ? AND p.position_type = 'Big Six'
    GROUP BY p.position_id, c.candidate_id
    ORDER BY p.position_id, vote_count DESC
");
$bigSixRows->execute([$electionId]);
$rawRows = $bigSixRows->fetchAll();

$bigSixPositions = [];
foreach ($rawRows as $r) {
    $pid = $r['position_id'];
    if (!isset($bigSixPositions[$pid])) {
        $bigSixPositions[$pid] = [
            'position_id'   => $pid,
            'position_name' => $r['position_name'],
            'max_winners'   => (int)$r['max_winners'],
            'total_votes'   => 0,
            'max_votes'     => 0,
            'candidates'    => [],
        ];
    }
    if ($r['candidate_id']) {
        $votes = (int)$r['vote_count'];
        $bigSixPositions[$pid]['candidates'][] = [
            'id'         => (int)$r['candidate_id'],
            'full_name'  => $r['full_name'],
            'year'       => $r['year_of_study'],
            'grade'      => $r['grade'],
            'gender'     => $r['gender'],
            'photo'      => $r['passport_photo'],
            'vc_name'    => $r['vice_chair_name'],
            'vc_adm'     => $r['vice_chair_admission'],
            'votes'      => $votes,
            'is_winner'  => (bool)$r['is_winner'],
        ];
        $bigSixPositions[$pid]['total_votes'] += $votes;
        if ($votes > $bigSixPositions[$pid]['max_votes']) {
            $bigSixPositions[$pid]['max_votes'] = $votes;
        }
    }
}

// ── Delegate results ───────────────────────────────────────────────────────────
$delegateRows = $db->prepare("
    SELECT p.position_id, p.position_name, p.max_winners,
           sc.school_name, sc.school_code, sc.color,
           d.dept_name, d.dept_id,
           c.candidate_id, c.passport_photo, ballot_candidate.is_winner,
           (s.first_name || ' ' || s.surname) AS full_name,
           s.year_of_study, s.grade, s.gender,
           COUNT(v.vote_id) AS vote_count
    FROM positions p
    LEFT JOIN departments d  ON p.dept_id = d.dept_id
    LEFT JOIN schools sc     ON d.school_id = sc.school_id
    LEFT JOIN candidate_ballot_positions ballot_candidate
       ON ballot_candidate.position_id = p.position_id AND ballot_candidate.election_id = p.election_id
    LEFT JOIN candidates c   ON c.candidate_id = ballot_candidate.candidate_id AND c.application_status = 'Approved'
    LEFT JOIN students s     ON c.student_id = s.student_id
    LEFT JOIN votes v        ON v.candidate_id = c.candidate_id AND v.position_id = p.position_id
       AND v.election_id = p.election_id AND v.vote_session = 'session1' AND (v.is_spoilt IS NULL OR v.is_spoilt = 0)
    WHERE p.election_id = ? AND p.position_type = 'Delegate'
    GROUP BY p.position_id, c.candidate_id
    ORDER BY p.position_id, vote_count DESC
");
$delegateRows->execute([$electionId]);
$delegateRaw = $delegateRows->fetchAll();

$delegatePositions = [];
$schoolColors = getSchoolColorMap();
foreach ($delegateRaw as $r) {
    $pid = $r['position_id'];
    if (!isset($delegatePositions[$pid])) {
        $delegatePositions[$pid] = [
            'position_id'   => $pid,
            'position_name' => $r['position_name'],
            'max_winners'   => (int)$r['max_winners'],
            'school_name'   => $r['school_name'],
            'school_code'   => $r['school_code'],
            'dept_name'     => $r['dept_name'],
            'dept_id'       => (int)$r['dept_id'],
            'color'         => $r['color'] ?: ($schoolColors[$r['school_code']] ?? '#0b2a4a'),
            'total_votes'   => 0,
            'max_votes'     => 0,
            'candidates'    => [],
        ];
    }
    if ($r['candidate_id']) {
        $votes = (int)$r['vote_count'];
        $delegatePositions[$pid]['candidates'][] = [
            'id'        => (int)$r['candidate_id'],
            'full_name' => $r['full_name'],
            'year'      => $r['year_of_study'],
            'grade'     => $r['grade'],
            'gender'    => $r['gender'],
            'photo'     => $r['passport_photo'],
            'votes'     => $votes,
            'is_winner' => (bool)$r['is_winner'],
        ];
        $delegatePositions[$pid]['total_votes'] += $votes;
        if ($votes > $delegatePositions[$pid]['max_votes']) {
            $delegatePositions[$pid]['max_votes'] = $votes;
        }
    }
}

// ── Students only see their own department's delegate results ────────────────
if (!$isAdmin && $isStudent) {
    $studentDeptId = (int)($_SESSION['dept_id'] ?? 0);
    $delegatePositions = array_filter(
        $delegatePositions,
        static fn($p) => $studentDeptId > 0 && (int)($p['dept_id'] ?? 0) === $studentDeptId
    );
    $ownDeptWinners = 0;
    foreach ($delegatePositions as $p) {
        foreach ($p['candidates'] as $c) {
            if (!empty($c['is_winner'])) $ownDeptWinners++;
        }
    }
    $winnersCount = $ownDeptWinners;
}

echo json_encode([
    'success'           => true,
    'session'           => $voteSession,
    'session1_results_published' => $session1ResultsPublished,
    'session2_results_published' => $session2ResultsPublished,
    'election_name'     => $election['election_name'] ?? '',
    'timestamp'         => date('H:i:s'),
    'stats'             => [
        'total_students'  => $totalStudents,
        's1_voters'       => $canViewSession1Results ? $s1Voters : null,
        's2_voters'       => $canViewSession2Results ? $s2Voters : null,
        'winners_count'   => $canViewSession1Results ? $winnersCount : null,
        's1_turnout'      => $canViewSession1Results && $totalStudents > 0 ? round($s1Voters / $totalStudents * 100, 1) : null,
        's2_turnout'      => $canViewSession2Results && $eligibleSessionTwoVoters > 0 ? round($s2Voters / $eligibleSessionTwoVoters * 100, 1) : null,
        's1_spoilt'       => $canViewSession1Results ? $s1Spoilt : null,
        's2_spoilt'       => $canViewSession2Results ? $s2Spoilt : null,
    ],
    // Students see only their own department's delegate results here. The
    // public results board shows all departments and the SGC (Big Six).
    'big_six'           => ($isAdmin && $canViewSession2Results) ? array_values($bigSixPositions) : [],
    'delegates'         => $canViewSession1Results ? array_values($delegatePositions) : [],
]);
