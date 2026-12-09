<?php
/**
 * SEKU Voting Portal — Public Results API (no auth required)
 * Returns winner data, live vote counts, and election status.
 */
if (session_status() === PHP_SESSION_NONE) session_start();

$acceptHeader = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
$isExplicitDataRequest = (string)($_GET['data'] ?? '') === '1';
if (str_contains($acceptHeader, 'text/html') && !$isExplicitDataRequest) {
    require __DIR__ . '/public-results-api.php';
    exit;
}

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Access-Control-Allow-Origin: *');

require_once 'db.php';
$db = getDB();

$vInfo       = getVoteSession($db);
$election    = $vInfo['election'];
$electionId  = $vInfo['election_id'];
$voteSession = $vInfo['session'];
$session1ResultsPublished = $election && (int)($election['session1_results_published'] ?? 0) === 1;
$session2ResultsPublished = $election && (int)($election['session2_results_published'] ?? 0) === 1;

if (!$electionId) {
    echo json_encode([
        'success' => true,
        'session' => 'none',
        'session1_results_published' => false,
        'session2_results_published' => false,
        'big_six_winners' => [],
        'bs_positions' => [],
        'delegate_schools' => [],
        'stats' => [],
    ]);
    exit;
}

$proto   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$baseUrl = $proto . '://' . $_SERVER['HTTP_HOST'];

function pubCertToken(int $cid, int $eid, ?int $positionId = null): string {
    return generateCertificateAccessToken($cid, $eid, $positionId);
}

// ── Stats ─────────────────────────────────────────────────────────────────────
$s1Voters      = (int)$db->prepare("SELECT COUNT(DISTINCT voter_id) FROM votes WHERE election_id=? AND vote_session='session1'")->execute([$electionId]) ? (int)$db->query("SELECT COUNT(DISTINCT voter_id) FROM votes WHERE election_id=$electionId AND vote_session='session1'")->fetchColumn() : 0;
$s2Voters      = (int)$db->query("SELECT COUNT(DISTINCT voter_id) FROM votes WHERE election_id=$electionId AND vote_session='session2'")->fetchColumn();
$totalStudents = (int)$db->query("SELECT COUNT(*) FROM students")->fetchColumn();
$delWinnersStmt = $db->prepare("SELECT COUNT(*) FROM candidate_ballot_positions ballot_candidate
    JOIN positions p ON p.position_id=ballot_candidate.position_id
    WHERE p.election_id=? AND p.position_type='Delegate' AND ballot_candidate.is_winner=1");
$delWinnersStmt->execute([$electionId]);
$delWinners = (int)$delWinnersStmt->fetchColumn();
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
$bigSixWinnersStmt = $db->prepare("SELECT COUNT(*) FROM candidates c JOIN positions p ON c.position_id=p.position_id
    WHERE p.election_id=? AND p.position_type='Big Six' AND c.is_winner=1");
$bigSixWinnersStmt->execute([$electionId]);
$bigSixWinnerCount = (int)$bigSixWinnersStmt->fetchColumn();
$winnersCount = $delWinners + $bigSixWinnerCount;

// ── Big Six winners ────────────────────────────────────────────────────────────
$bsStmt = $db->prepare("
    SELECT c.candidate_id, c.passport_photo, c.vice_chair_name, c.vice_chair_admission,
           (s.first_name || ' ' || s.surname) AS full_name,
           s.admission_number, s.year_of_study, s.grade, s.gender, s.nationality,
           sc.school_name, d.dept_name,
           p.position_name, p.position_id, p.position_type,
           COUNT(v.vote_id) AS vote_count
    FROM candidates c
    JOIN students    s  ON c.student_id  = s.student_id
    JOIN positions   p  ON c.position_id = p.position_id
    JOIN schools     sc ON s.school_id   = sc.school_id
    JOIN departments d  ON s.dept_id     = d.dept_id
    LEFT JOIN votes  v  ON v.candidate_id = c.candidate_id AND v.election_id = p.election_id AND v.vote_session = 'session2' AND (v.is_spoilt IS NULL OR v.is_spoilt = 0)
    WHERE p.election_id = ? AND p.position_type = 'Big Six' AND c.is_winner = 1
    GROUP BY c.candidate_id ORDER BY p.position_id
");
$bsStmt->execute([$electionId]);
$bigSix = [];
foreach ($bsStmt->fetchAll() as $r) {
    $cid   = (int)$r['candidate_id'];
    $tok   = pubCertToken($cid, $electionId);
    $certN = 'SEKU/' . date('Y') . '/' . str_pad($cid, 4, '0', STR_PAD_LEFT);
    $bigSix[] = [
        'candidate_id'    => $cid,
        'full_name'       => $r['full_name'],
        'admission'       => $r['admission_number'],
        'school'          => $r['school_name'],
        'dept'            => $r['dept_name'],
        'position'        => $r['position_name'],
        'year'            => $r['year_of_study'],
        'gender'          => $r['gender'],
        'nationality'     => $r['nationality'] ?? 'N/A',
        'grade'           => $r['grade'],
        'photo'           => $r['passport_photo'],
        'vc_name'         => $r['vice_chair_name'],
        'vc_adm'          => $r['vice_chair_admission'],
        'votes'           => (int)$r['vote_count'],
        'cert_url'        => $baseUrl . '/winner-certificate.php?cid=' . $cid . '&eid=' . $electionId . '&tok=' . $tok,
        'verify_url'      => $baseUrl . '/verify-winner.php?cid=' . $cid . '&eid=' . $electionId . '&tok=' . $tok,
        'cert_number'     => $certN,
    ];
}

// ── All candidate Big Six positions (for live tallies, pre-winner) ─────────────
$bsAllStmt = $db->prepare("
    SELECT p.position_id, p.position_name, p.max_winners,
           c.candidate_id, c.passport_photo, c.is_winner, c.vice_chair_name, c.vice_chair_admission,
           (s.first_name || ' ' || s.surname) AS full_name,
           s.year_of_study, s.grade, s.gender,
           COUNT(v.vote_id) AS vote_count
    FROM positions p
    LEFT JOIN candidates c ON c.position_id = p.position_id AND c.application_status = 'Approved'
    LEFT JOIN students   s ON c.student_id = s.student_id
    LEFT JOIN votes      v ON v.candidate_id = c.candidate_id AND v.vote_session = 'session2'
    WHERE p.election_id = ? AND p.position_type = 'Big Six'
    GROUP BY p.position_id, c.candidate_id
    ORDER BY p.position_id, vote_count DESC
");
$bsAllStmt->execute([$electionId]);
$bsPositions = [];
foreach ($bsAllStmt->fetchAll() as $r) {
    $pid = $r['position_id'];
    if (!isset($bsPositions[$pid])) {
        $bsPositions[$pid] = ['position_id' => $pid, 'position_name' => $r['position_name'], 'max_winners' => (int)$r['max_winners'], 'total_votes' => 0, 'candidates' => []];
    }
    if ($r['candidate_id']) {
        $v = (int)$r['vote_count'];
        $bsPositions[$pid]['candidates'][] = ['id' => (int)$r['candidate_id'], 'full_name' => $r['full_name'], 'photo' => $r['passport_photo'], 'votes' => $v, 'is_winner' => (bool)$r['is_winner'], 'vc_name' => $r['vice_chair_name']];
        $bsPositions[$pid]['total_votes'] += $v;
    }
}

// ── Delegate winners by ballot department (candidate pool is schoolwide) ───────
$delStmt = $db->prepare("
    SELECT c.candidate_id, ballot_candidate.position_id AS ballot_position_id,
           c.passport_photo,
           (s.first_name || ' ' || s.surname) AS full_name,
           s.admission_number, s.year_of_study, s.gender, s.nationality,
           sc.school_name, sc.color AS school_color, sc.school_code,
           d.dept_name, home_department.dept_name AS home_department,
           p.position_name,
           COUNT(v.vote_id) AS vote_count
    FROM candidate_ballot_positions ballot_candidate
    JOIN candidates c ON c.candidate_id=ballot_candidate.candidate_id
    JOIN students s ON c.student_id=s.student_id
    JOIN positions p ON p.position_id=ballot_candidate.position_id
    JOIN departments d ON d.dept_id=p.dept_id
    JOIN schools sc ON sc.school_id=d.school_id
    JOIN positions application_position ON application_position.position_id=c.position_id
    JOIN departments home_department ON home_department.dept_id=application_position.dept_id
    LEFT JOIN votes v ON v.candidate_id=c.candidate_id AND v.position_id=p.position_id
        AND v.election_id=p.election_id AND v.vote_session='session1'
        AND (v.is_spoilt IS NULL OR v.is_spoilt=0)
    WHERE ballot_candidate.election_id = ? AND p.position_type = 'Delegate'
      AND ballot_candidate.is_winner = 1
    GROUP BY c.candidate_id, p.position_id
    ORDER BY sc.school_name, d.dept_name, full_name
");
$delStmt->execute([$electionId]);
$delegatesBySchool = [];
foreach ($delStmt->fetchAll() as $r) {
    $cid = (int)$r['candidate_id'];
    $positionId = (int)$r['ballot_position_id'];
    $tok = pubCertToken($cid, $electionId, $positionId);
    $sch = $r['school_name'];
    if (!isset($delegatesBySchool[$sch])) {
        $delegatesBySchool[$sch] = ['school_name' => $sch, 'school_color' => $r['school_color'] ?: '#0b2a4a', 'school_code' => $r['school_code'], 'delegates' => []];
    }
    $delegatesBySchool[$sch]['delegates'][] = [
        'candidate_id' => $cid,
        'full_name'    => $r['full_name'],
        'admission'    => $r['admission_number'],
        'dept'         => $r['dept_name'],
        'home_department' => $r['home_department'],
        'position'     => $r['position_name'],
        'year'         => $r['year_of_study'],
        'gender'       => $r['gender'],
        'nationality'  => $r['nationality'] ?? 'N/A',
        'photo'        => $r['passport_photo'],
        'votes'        => (int)$r['vote_count'],
        'cert_url'     => $baseUrl . '/winner-certificate.php?cid=' . $cid . '&eid=' . $electionId . '&pos=' . $positionId . '&tok=' . $tok,
        'verify_url'   => $baseUrl . '/verify-winner.php?cid=' . $cid . '&eid=' . $electionId . '&pos=' . $positionId . '&tok=' . $tok,
    ];
}

echo json_encode([
    'success'        => true,
    'session'        => $voteSession,
    'session1_results_published' => $session1ResultsPublished,
    'session2_results_published' => $session2ResultsPublished,
    'election_name'  => $election['election_name'] ?? '',
    'timestamp'      => date('H:i:s'),
    'date'           => date('j F Y'),
    'stats'          => [
        'total_students' => $totalStudents,
        's1_voters'      => $session1ResultsPublished ? $s1Voters : null,
        's2_voters'      => $session2ResultsPublished ? $s2Voters : null,
        'all_winners'    => ($session1ResultsPublished ? $delWinners : 0) + ($session2ResultsPublished ? $bigSixWinnerCount : 0),
        'del_winners'    => $session1ResultsPublished ? $delWinners : null,
        's1_turnout'     => $session1ResultsPublished && $totalStudents > 0 ? round($s1Voters / $totalStudents * 100, 1) : null,
        's2_turnout'     => $session2ResultsPublished && $eligibleSessionTwoVoters > 0 ? round($s2Voters / $eligibleSessionTwoVoters * 100, 1) : null,
    ],
    'big_six_winners'  => $session2ResultsPublished ? $bigSix : [],
    'bs_positions'     => $session2ResultsPublished ? array_values($bsPositions) : [],
    'delegate_schools' => $session1ResultsPublished ? array_values($delegatesBySchool) : [],
]);
