<?php
/**
 * SEKU Voting Portal — Vote Submission API (SQLite)
 */
if (session_status() === PHP_SESSION_NONE) session_start();

header('Content-Type: application/json');
header('Access-Control-Allow-Methods: POST');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'POST is required.']);
    exit;
}

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized. Please log in.']);
    exit;
}

require_once 'db.php';
$db = getDB();

$userId    = (int) $_SESSION['user_id'];
$admission = $_SESSION['admission_number'] ?? '';
$input     = json_decode(file_get_contents('php://input'), true);
if (!is_array($input) || $input === []) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'A valid JSON object is required.']);
    exit;
}
$action = is_string($input['action'] ?? null) ? $input['action'] : '';
if (in_array($action, ['submit_vote', 'submit_big_six_votes'], true)) {
    $submittedCsrf = is_string($input['csrf_token'] ?? null) ? $input['csrf_token'] : '';
    $expectedCsrf = is_string($_SESSION['vote_csrf_token'] ?? null) ? $_SESSION['vote_csrf_token'] : '';
    if ($expectedCsrf === '' || !hash_equals($expectedCsrf, $submittedCsrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Your voting session expired. Refresh the page and try again.']);
        exit;
    }
}

switch ($action) {

    // ── Session 1: Submit delegate vote ────────────────────────────────────────
    case 'submit_vote':
        $voterEligibility = checkVoterEligibility($db, $userId);
        if (!$voterEligibility['eligible']) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'You are not currently eligible to vote: ' . implode(' ', $voterEligibility['fail']),
            ]);
            exit;
        }

        $rawIds     = $input['candidate_ids'] ?? [];
        $positionId = (int) ($input['position_id'] ?? 0);
        $electionId = (int) ($input['election_id'] ?? 0);

        if (!$positionId || !$electionId) {
            echo json_encode(['success' => false, 'message' => 'Invalid vote data submitted.']); exit;
        }
        // Allow empty array (blank vote — will be recorded as spoilt)
        if (!is_array($rawIds) || !array_is_list($rawIds) || count($rawIds) > 50) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Candidate selections must be a list of candidate IDs.']);
            exit;
        }
        $candIds = [];
        foreach ($rawIds as $rawId) {
            if ((!is_int($rawId) && !(is_string($rawId) && ctype_digit($rawId))) || (int)$rawId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'A candidate selection is invalid.']);
                exit;
            }
            $candidateId = (int)$rawId;
            if (in_array($candidateId, $candIds, true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'A candidate cannot be selected more than once.']);
                exit;
            }
            $candIds[] = $candidateId;
        }
        $selectedCount = count($candIds);

        // Check vote session is open for session 1
        $vInfo = getVoteSession($db);
        if ($vInfo['session'] !== 'session1') {
            echo json_encode(['success' => false, 'message' => 'Vote Session 1 is not currently open.']); exit;
        }
        if (!$vInfo['election'] || (int)($vInfo['election_id'] ?? 0) !== $electionId) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'The election changed. Refresh the page before voting.']);
            exit;
        }

        $posStmt = $db->prepare("SELECT position_id, max_winners, dept_id FROM positions
            WHERE position_id = ? AND election_id = ? AND position_type = 'Delegate'");
        $posStmt->execute([$positionId, $electionId]);
        $position = $posStmt->fetch();
        if (!$position) {
            echo json_encode(['success' => false, 'message' => 'Position not found in active election.']); exit;
        }

        $required = (int) $position['max_winners'];

        // Determine valid vs spoilt based on exact count required
        $isSpoilt = ($selectedCount !== $required);
        $voteType = $isSpoilt ? 'spoilt' : 'valid';

        // Check already voted (via vote_submissions table — handles blank votes too)
        $dupChk = $db->prepare("SELECT COUNT(*) as c FROM vote_submissions WHERE voter_id = ? AND position_id = ? AND election_id = ?");
        $dupChk->execute([$userId, $positionId, $electionId]);
        if ((int)$dupChk->fetch()['c'] > 0) {
            echo json_encode(['success' => false, 'message' => 'You have already voted for this position.']); exit;
        }
        // Also check old votes table for backward compatibility
        $dupChkOld = $db->prepare("SELECT COUNT(*) as c FROM votes WHERE voter_id = ? AND position_id = ? AND election_id = ?");
        $dupChkOld->execute([$userId, $positionId, $electionId]);
        if ((int)$dupChkOld->fetch()['c'] > 0) {
            echo json_encode(['success' => false, 'message' => 'You have already voted for this position.']); exit;
        }

        // Department check
        if ($position['dept_id']) {
            $deptChk = $db->prepare("SELECT dept_id FROM students WHERE student_id = ?");
            $deptChk->execute([$userId]);
            $stDept = (int) $deptChk->fetch()['dept_id'];
            if ($stDept !== (int)$position['dept_id']) {
                echo json_encode(['success' => false, 'message' => 'You can only vote for your own department.']); exit;
            }
        }

        // For non-blank Session 1 votes, candidates must be linked to this
        // department ballot (home department only) and approved.
        $validCandIds = [];
        if (!empty($candIds)) {
            $placeholders = implode(',', array_fill(0, $selectedCount, '?'));
            $candChk = $db->prepare("
                SELECT c.candidate_id
                FROM candidate_ballot_positions ballot_candidate
                JOIN candidates c ON c.candidate_id=ballot_candidate.candidate_id
                JOIN positions ballot_position ON ballot_position.position_id=ballot_candidate.position_id
                WHERE c.candidate_id IN ($placeholders)
                  AND ballot_candidate.position_id = ?
                  AND ballot_candidate.election_id = ?
                  AND ballot_position.position_type = 'Delegate'
                  AND c.application_status = 'Approved'
            ");
            $candChk->execute(array_merge($candIds, [$positionId, $electionId]));
            $validCandIds = array_column($candChk->fetchAll(), 'candidate_id');
            if (count($validCandIds) !== $selectedCount) {
                echo json_encode(['success' => false, 'message' => 'One or more selected candidates are invalid for this position.']); exit;
            }
        }

        try {
            $db->exec('BEGIN');

            // Record in vote_submissions (handles blank votes and prevents re-voting)
            $subInsert = $db->prepare("
                INSERT INTO vote_submissions (voter_id, position_id, election_id, vote_session, vote_type, selected_count)
                VALUES (?, ?, ?, 'session1', ?, ?)
            ");
            $subInsert->execute([$userId, $positionId, $electionId, $voteType, $selectedCount]);

            // Insert individual candidate votes ONLY for valid (non-spoilt) votes.
            // Spoilt votes are recorded only in vote_submissions — they never enter the votes table
            // and therefore do not count toward any candidate's total.
            if (!empty($validCandIds) && !$isSpoilt) {
                $insertVote = $db->prepare("
                    INSERT INTO votes (voter_id, candidate_id, position_id, election_id, vote_hash, vote_session, is_spoilt)
                    VALUES (?, ?, ?, ?, ?, 'session1', 0)
                ");
                $salt = 'SEKU_VOTE_SALT_2025';
                foreach ($validCandIds as $cid) {
                    $hash = hash('sha256', "$userId|$admission|$positionId|$cid|" . time() . "|$salt");
                    $insertVote->execute([$userId, $cid, $positionId, $electionId, $hash]);
                }
            }

            // Mark student as having voted in session 1
            $db->prepare("UPDATE students SET voted = 1 WHERE student_id = ?")->execute([$userId]);
            $db->exec('COMMIT');

            $_SESSION['has_voted'] = true;

            if ($isSpoilt) {
                if ($selectedCount === 0) {
                    $msg = 'Your blank vote has been recorded as a spoilt vote. It does not count toward any candidate. Thank you for participating!';
                } elseif ($selectedCount < $required) {
                    $msg = "Your vote has been recorded as SPOILT. You selected $selectedCount candidate(s) but a valid vote requires exactly $required. Your ballot does not count toward any candidate.";
                } else {
                    $msg = "Your vote has been recorded as SPOILT. You selected $selectedCount candidate(s) but a valid vote requires exactly $required. Your ballot does not count toward any candidate.";
                }
            } else {
                $msg = "Your valid vote has been recorded for exactly $required candidate(s). Thank you for participating in Session 1!";
            }

            echo json_encode(['success' => true, 'message' => $msg, 'vote_type' => $voteType]);
        } catch (PDOException $e) {
            $db->exec('ROLLBACK');
            error_log('Vote insert error: ' . $e->getMessage());
            if (str_contains($e->getMessage(), 'UNIQUE constraint')) {
                echo json_encode(['success' => false, 'message' => 'Duplicate vote detected. You have already voted.']);
            } else {
                echo json_encode(['success' => false, 'message' => 'A database error occurred. Please try again.']);
            }
        }
        break;

    // ── Session 2: Submit Big Six votes ────────────────────────────────────────
    case 'submit_big_six_votes':
        $voterEligibility = checkVoterEligibility($db, $userId);
        if (!$voterEligibility['eligible']) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'You are not currently eligible to vote: ' . implode(' ', $voterEligibility['fail']),
            ]);
            exit;
        }

        $votes      = $input['votes']       ?? [];
        $electionId = (int)($input['election_id'] ?? 0);

        if (!is_array($votes) || !array_is_list($votes) || empty($votes) || count($votes) > 12 || !$electionId) {
            echo json_encode(['success' => false, 'message' => 'Invalid vote data.']); exit;
        }

        // Check vote session is open for session 2
        $vInfo = getVoteSession($db);
        if ($vInfo['session'] !== 'session2') {
            echo json_encode(['success' => false, 'message' => 'Vote Session 2 is not currently open.']); exit;
        }
        if (!$vInfo['election'] || (int)($vInfo['election_id'] ?? 0) !== $electionId) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'The election changed. Refresh the page before voting.']);
            exit;
        }
        if (!$vInfo['election'] || (int)($vInfo['election']['session1_results_published'] ?? 0) !== 1) {
            echo json_encode(['success' => false, 'message' => 'Session 2 voting is unavailable until Session 1 results are announced publicly.']); exit;
        }

        // Check voter eligibility: must be winning delegate OR approved big six candidate
        if (!canVoteBigSix($db, $userId, $electionId)) {
            echo json_encode(['success' => false, 'message' => 'You are not eligible to vote in Session 2. Only winning delegates and approved Big Six candidates may vote.']); exit;
        }

        // Check already voted in session 2
        $s2Check = $db->prepare("SELECT big_six_voted FROM students WHERE student_id = ?");
        $s2Check->execute([$userId]);
        if ((int)$s2Check->fetchColumn()) {
            echo json_encode(['success' => false, 'message' => 'You have already voted in Session 2.']); exit;
        }

        $isSatellite = in_array($_SESSION['department_code'] ?? '', getSatellitePrefixes());
        $isBigSixCand = isApprovedBigSixCandidate($db, $userId, $electionId);

        try {
            $db->exec('BEGIN');
            $insertVote = $db->prepare("
                INSERT INTO votes (voter_id, candidate_id, position_id, election_id, vote_hash, vote_session)
                VALUES (?, ?, ?, ?, ?, 'session2')
            ");
            $salt = 'SEKU_BIG6_SALT_2025';

            $submittedPositions = [];
            foreach ($votes as $voteEntry) {
                if (!is_array($voteEntry)) {
                    $db->exec('ROLLBACK');
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'One of the submitted votes is invalid.']);
                    exit;
                }
                $rawPositionId = $voteEntry['position_id'] ?? null;
                $rawCandidateId = $voteEntry['candidate_id'] ?? null;
                if (
                    (!is_int($rawPositionId) && !(is_string($rawPositionId) && ctype_digit($rawPositionId))) ||
                    (!is_int($rawCandidateId) && !(is_string($rawCandidateId) && ctype_digit($rawCandidateId)))
                ) {
                    $db->exec('ROLLBACK');
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'One of the submitted votes is invalid.']);
                    exit;
                }
                $posId = (int)$rawPositionId;
                $candId = (int)$rawCandidateId;
                if ($posId <= 0 || $candId <= 0 || isset($submittedPositions[$posId])) {
                    $db->exec('ROLLBACK');
                    http_response_code(400);
                    echo json_encode(['success' => false, 'message' => 'Each position must have one valid candidate selection.']);
                    exit;
                }
                $submittedPositions[$posId] = true;

                // Verify position is a Big Six position in this election
                $posChk = $db->prepare("SELECT position_id, position_name, max_winners FROM positions WHERE position_id=? AND election_id=? AND position_type='Big Six'");
                $posChk->execute([$posId, $electionId]);
                $pos = $posChk->fetch();
                if (!$pos) {
                    $db->exec('ROLLBACK');
                    echo json_encode(['success' => false, 'message' => "Invalid position ID: $posId"]); exit;
                }

                // Satellite rep: only satellite delegates or big six candidates can vote
                if ($pos['position_name'] === 'Satellite Representative' && !$isSatellite && !$isBigSixCand) {
                    $db->exec('ROLLBACK');
                    echo json_encode(['success' => false, 'message' => 'Only satellite campus delegates can vote for the Satellite Representative.']); exit;
                }

                // Verify candidate is approved and belongs to this position
                $candChk = $db->prepare("SELECT candidate_id FROM candidates WHERE candidate_id=? AND position_id=? AND application_status='Approved'");
                $candChk->execute([$candId, $posId]);
                if (!$candChk->fetch()) {
                    $db->exec('ROLLBACK');
                    echo json_encode(['success' => false, 'message' => "Invalid candidate selection."]); exit;
                }

                // Check already voted for this position in session 2
                $dupChk = $db->prepare("SELECT COUNT(*) as c FROM votes WHERE voter_id=? AND position_id=? AND election_id=? AND vote_session='session2'");
                $dupChk->execute([$userId, $posId, $electionId]);
                if ((int)$dupChk->fetch()['c'] > 0) {
                    $db->exec('ROLLBACK');
                    echo json_encode(['success' => false, 'message' => 'Duplicate vote detected for position: ' . $pos['position_name']]); exit;
                }

                $hash = hash('sha256', "$userId|$admission|$posId|$candId|" . time() . "|$salt");
                $insertVote->execute([$userId, $candId, $posId, $electionId, $hash]);
            }

            $expectedPositionStmt = $db->prepare("SELECT p.position_id, p.position_name
                FROM positions p
                WHERE p.election_id=? AND p.position_type='Big Six'
                  AND EXISTS (
                    SELECT 1 FROM candidates c
                    WHERE c.position_id=p.position_id AND c.application_status='Approved'
                  )");
            $expectedPositionStmt->execute([$electionId]);
            $expectedPositions = [];
            foreach ($expectedPositionStmt->fetchAll() as $expectedPosition) {
                if ($expectedPosition['position_name'] === 'Satellite Representative' && !$isSatellite && !$isBigSixCand) {
                    continue;
                }
                $expectedPositions[(int)$expectedPosition['position_id']] = true;
            }
            $expectedPositionIds = array_keys($expectedPositions);
            $submittedPositionIds = array_keys($submittedPositions);
            sort($expectedPositionIds, SORT_NUMERIC);
            sort($submittedPositionIds, SORT_NUMERIC);
            if ($expectedPositionIds !== $submittedPositionIds) {
                $db->exec('ROLLBACK');
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Submit one selection for every available position.']);
                exit;
            }

            // Mark student as having voted in session 2
            $db->prepare("UPDATE students SET big_six_voted = 1 WHERE student_id = ?")->execute([$userId]);
            $db->exec('COMMIT');

            $_SESSION['big_six_voted'] = true;
            echo json_encode([
                'success' => true,
                'message' => 'Your Big Six votes have been recorded. Thank you for participating in the SEKU Students Council Elections!'
            ]);
        } catch (PDOException $e) {
            $db->exec('ROLLBACK');
            error_log('Big Six vote insert error: ' . $e->getMessage());
            if (str_contains($e->getMessage(), 'UNIQUE constraint')) {
                echo json_encode(['success' => false, 'message' => 'Duplicate vote detected. You may have already voted for one of these positions.']);
            } else {
                echo json_encode(['success' => false, 'message' => 'A database error occurred. Please try again.']);
            }
        }
        break;

    // ── Get candidates for a position ──────────────────────────────────────────
    case 'get_candidates':
        $positionId = (int) ($input['position_id'] ?? 0);
        if (!$positionId) {
            echo json_encode(['success' => false, 'message' => 'Position ID required.']); exit;
        }
        $vInfo = getVoteSession($db);
        $currentElectionId = (int)($vInfo['election_id'] ?? 0);
        if (!$currentElectionId) {
            echo json_encode(['success' => true, 'data' => []]);
            break;
        }
        $stmt = $db->prepare("
            SELECT c.candidate_id,
                   (s.first_name || ' ' || s.surname) AS full_name,
                   s.year_of_study, s.grade, s.gender,
                   c.campaign_statement, c.passport_photo
            FROM candidate_ballot_positions ballot_candidate
            JOIN positions p ON p.position_id = ballot_candidate.position_id
            JOIN candidates c ON c.candidate_id = ballot_candidate.candidate_id
            JOIN students s ON c.student_id = s.student_id
            WHERE ballot_candidate.position_id = ?
              AND ballot_candidate.election_id = ?
              AND p.election_id = ballot_candidate.election_id
              AND p.position_type = 'Delegate'
              AND p.dept_id = (SELECT dept_id FROM students WHERE student_id = ?)
              AND c.application_status = 'Approved'
            ORDER BY s.first_name
        ");
        $stmt->execute([$positionId, $currentElectionId, $userId]);
        echo json_encode(['success' => true, 'data' => $stmt->fetchAll()]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Unknown action.']);
}
