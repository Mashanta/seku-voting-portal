<?php
if (session_status() === PHP_SESSION_NONE) session_start();

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: login.php'); exit;
}

require_once 'db.php';
$db = getDB();

$userId    = (int) $_SESSION['user_id'];
$admission = $_SESSION['admission_number'];
if (empty($_SESSION['candidate_csrf'])) {
    $_SESSION['candidate_csrf'] = bin2hex(random_bytes(32));
}
$candidateCsrfToken = $_SESSION['candidate_csrf'];

// ── Load full student record ──────────────────────────────────────────────────
$stmt = $db->prepare("
    SELECT s.*,
           sc.school_name, sc.school_code, sc.color AS school_color, sc.duration_years,
           d.dept_name, d.admission_prefix, d.winners_count
    FROM students s
    JOIN schools  sc ON s.school_id = sc.school_id
    JOIN departments d ON s.dept_id  = d.dept_id
    WHERE s.student_id = ? LIMIT 1
");
$stmt->execute([$userId]);
$student = $stmt->fetch();

if (!$student) { session_destroy(); header('Location: login.php'); exit; }

$academicAverage = getStudentAcademicAverage($db, (int)$student['student_id']);
$transcriptStmt = $db->prepare("
    SELECT r.term_id, t.academic_year, t.semester_number,
           cu.study_year, cu.unit_code, cu.unit_title, cu.credit_hours,
           r.letter_grade, r.mark_percent, r.mark_source,
           COALESCE(r.mark_percent, gs.midpoint_mark) AS calculated_mark
    FROM student_unit_results r
    JOIN academic_terms t ON t.term_id = r.term_id
    JOIN course_units cu ON cu.course_unit_id = r.course_unit_id
    LEFT JOIN grade_scale gs ON gs.grade_letter = r.letter_grade
    WHERE r.student_id = ? AND r.result_status = 'Published'
    ORDER BY t.starts_on, t.semester_number, cu.unit_code
");
$transcriptStmt->execute([(int)$student['student_id']]);
$transcriptRows = $transcriptStmt->fetchAll();
$transcriptByTerm = [];
foreach ($transcriptRows as $transcriptRow) {
    $termKey = (int)$transcriptRow['term_id'];
    if (!isset($transcriptByTerm[$termKey])) {
        $transcriptByTerm[$termKey] = [
            'academic_year' => $transcriptRow['academic_year'],
            'semester_number' => (int)$transcriptRow['semester_number'],
            'units' => [],
        ];
    }
    $transcriptByTerm[$termKey]['units'][] = $transcriptRow;
}
$schoolColors = getSchoolColorMap();
$bigSixRules  = getBigSixSeatRules();
$userColor    = $schoolColors[$student['school_code']] ?? '#0b2a4a';
$fullName     = $student['first_name'] . ' ' . $student['surname'];
$initials     = strtoupper(substr($student['first_name'],0,1).substr($student['surname'],0,1));
$isEngOrLaw   = in_array($student['school_code'], ['ENG','LAW']);
$finalYear    = $isEngOrLaw ? 5 : 4;

// ── Eligibility checks ────────────────────────────────────────────────────────
function addCumulativeAverageRule(array $academicAverage, array &$pass, array &$fail): void {
    $averageFailure = getAcademicAverageEligibilityMessage($academicAverage);
    if ($averageFailure !== null) {
        $fail[] = $averageFailure;
        return;
    }

    $pass[] = sprintf(
        'Credit-weighted cumulative average is %.2f%% (%s), meeting the minimum C (50%%).',
        $academicAverage['average_percent'],
        $academicAverage['average_grade']
    );
    if ($academicAverage['uses_letter_midpoints']) {
        $pass[] = 'This average includes estimated marks for letter-only results.';
    }
    if ($academicAverage['uses_synthetic_demo']) {
        $pass[] = 'This average includes synthetic demonstration marks; replace them with official results before a real election.';
    }
}

function checkDelegate(array $s, PDO $db, array $academicAverage): array {
    $pass = []; $fail = [];
    if ($s['year_of_study'] > 1)             { $pass[] = 'Year '.$s['year_of_study'].' student (not first year).'; }
    else                                      { $fail[] = 'First-year students cannot apply as delegates.'; }
    addCumulativeAverageRule($academicAverage, $pass, $fail);
    if ($s['fee_status'] === 'Cleared')       { $pass[] = 'Fees fully cleared.'; }
    else                                      { $fail[] = 'Fees must be fully cleared. Current: '.$s['fee_status'].'.'; }
    $sus = $db->prepare("SELECT id FROM student_suspensions WHERE admission_number=? AND lifted_at IS NULL LIMIT 1");
    $sus->execute([$s['admission_number']]);
    if (!$sus->fetch()) { $pass[] = 'No active disciplinary suspension.'; }
    else                { $fail[] = 'You are under an active disciplinary suspension.'; }
    return ['eligible' => empty($fail), 'pass' => $pass, 'fail' => $fail];
}

function checkBigSix(array $s, PDO $db, array $academicAverage): array {
    $pass = []; $fail = [];
    $isEngOrLaw = in_array($s['school_code'] ?? '', ['ENG','LAW']);
    $finalYear  = $isEngOrLaw ? 5 : 4;
    if ($s['year_of_study'] > 1)              { $pass[] = 'Year '.$s['year_of_study'].' student (not first year).'; }
    else                                       { $fail[] = 'First-year students cannot apply for Big Six positions.'; }
    if ($s['year_of_study'] < $finalYear)      { $pass[] = 'Not in final year — eligible.'; }
    else { $fail[] = 'Final-year students cannot apply for Big Six positions.'; }
    addCumulativeAverageRule($academicAverage, $pass, $fail);
    if ($s['fee_status'] === 'Cleared')        { $pass[] = 'Fees fully cleared.'; }
    else                                        { $fail[] = 'Fees must be fully cleared. Current: '.$s['fee_status'].'.'; }
    $sus = $db->prepare("SELECT id FROM student_suspensions WHERE admission_number=? AND lifted_at IS NULL LIMIT 1");
    $sus->execute([$s['admission_number']]);
    if (!$sus->fetch()) { $pass[] = 'No active disciplinary suspension.'; }
    else                { $fail[] = 'You are under an active disciplinary suspension.'; }
    return ['eligible' => empty($fail), 'pass' => $pass, 'fail' => $fail];
}

// ── Per-seat Big Six eligibility ──────────────────────────────────────────────
function checkSeatEligibility(array $student, string $positionName, array $bigSixRules): array {
    $rule   = $bigSixRules[$positionName] ?? [];
    $errors = [];
    if (!empty($rule['nationality'])) {
        $nationality = mb_strtolower(trim((string)($student['nationality'] ?? '')));
        $requiredNationality = mb_strtolower(trim((string)$rule['nationality']));
        $isRequiredNationality = $requiredNationality === 'kenyan'
            ? in_array($nationality, ['kenyan', 'kenya', 'kenyan citizen'], true)
            : $nationality === $requiredNationality;
        if (!$isRequiredNationality) {
            $errors[] = 'Must be a '.$rule['nationality'].' citizen. Your nationality: '.$student['nationality'].'.';
        }
    }
    if (!empty($rule['gender_required'])) {
        if (strtolower($student['gender']) !== strtolower($rule['gender_required'])) {
            $errors[] = 'This position is reserved for '.$rule['gender_required'].' students only.';
        }
    }
    if (!empty($rule['disability_req'])) {
        if (!(int)$student['disability']) {
            $errors[] = 'This position requires the applicant to have a registered disability.';
        }
    }
    return $errors;
}

// ── Offensive / inappropriate content filter ──────────────────────────────────
function checkOffensiveContent(string $text): array {
    $patterns = [
        // Profanity (English)
        'fuck','shit','bitch','bastard','asshole','cunt','dick','pussy','cock',
        'whore','slut','nigger','nigga','faggot','retard','kike','spic','chink',
        // Threats / incitement
        'kill you','i will kill','we will burn','destroy you','you will die',
        'you must die','i\'ll kill','gonna kill',
        // Kenyan tribalism / hate speech
        'kabila adui','wakikuyu ni wezi','wajaluo ni','waluhya ni','wakamba ni wabaya',
        'wahindi ni','wasomali ni',
        // Swahili threats / incitement
        'natakuua','tutachoma','tutawamaliza','tutawadhibiti','hatutawacha',
        // General abuse
        'stupid idiot','go to hell','go die','you are trash','you are garbage',
    ];
    $lower = mb_strtolower($text);
    $found = [];
    foreach ($patterns as $w) {
        if (str_contains($lower, mb_strtolower($w))) {
            $found[] = $w;
        }
    }
    return $found;
}

function storeCandidatePhoto(array $upload): string {
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        if (($upload['error'] ?? null) === UPLOAD_ERR_INI_SIZE || ($upload['error'] ?? null) === UPLOAD_ERR_FORM_SIZE) {
            throw new Exception('Passport photo must be under 2 MB after cropping.');
        }
        throw new Exception('The photo could not be uploaded. Please choose it again and retry.');
    }
    if (empty($upload['tmp_name']) || !is_uploaded_file($upload['tmp_name'])) {
        throw new Exception('The uploaded photo is invalid. Please choose another image.');
    }
    if ((int)($upload['size'] ?? 0) > 2 * 1024 * 1024) {
        throw new Exception('Passport photo must be under 2 MB after cropping.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($upload['tmp_name']);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime]) || !@getimagesize($upload['tmp_name'])) {
        throw new Exception('Only valid JPG, PNG or WebP images are allowed for the passport photo.');
    }

    $directory = __DIR__ . '/uploads/candidates';
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new Exception('Photo storage is unavailable. Please try again later.');
    }
    if (!is_writable($directory)) {
        throw new Exception('Photo storage is unavailable. Please contact the Electoral Commission.');
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($upload['tmp_name'], $directory . '/' . $filename)) {
        throw new Exception('The photo could not be saved. Please try again.');
    }
    return 'uploads/candidates/' . $filename;
}

function deleteCandidatePhoto(?string $relativePath): void {
    if (!$relativePath) return;
    $directory = realpath(__DIR__ . '/uploads/candidates');
    $file = realpath(__DIR__ . '/' . ltrim($relativePath, '/'));
    if ($directory && $file && str_starts_with($file, $directory . DIRECTORY_SEPARATOR) && is_file($file)) {
        @unlink($file);
    }
}

function validateCandidateCsrf(): void {
    if (
        empty($_SESSION['candidate_csrf']) ||
        !hash_equals($_SESSION['candidate_csrf'], (string)($_POST['csrf_token'] ?? ''))
    ) {
        throw new Exception('Your session could not be verified. Refresh the page and try again.');
    }
}

// ── Vice Chair validation ─────────────────────────────────────────────────────
function validateViceChair(
    string $vcAdmission,
    string $chairGender,
    PDO $db,
    string $chairTribe = '',
    int $chairDepartmentId = 0
): array {
    $vcAdmission = strtoupper(trim($vcAdmission));
    if (empty($vcAdmission)) {
        return ['eligible'=>false,'errors'=>['Vice Chairperson admission number is required for the Chairperson position.'],'vc_name'=>'','vc_gender'=>'','vc_tribe'=>''];
    }
    $stmt = $db->prepare("
        SELECT s.*, sc.school_code, d.admission_prefix
        FROM students s
        JOIN schools sc ON s.school_id = sc.school_id
        JOIN departments d ON s.dept_id = d.dept_id
        WHERE s.admission_number = ? LIMIT 1
    ");
    $stmt->execute([$vcAdmission]);
    $vc = $stmt->fetch();
    if (!$vc) {
        return ['eligible'=>false,'errors'=>["Vice Chairperson admission '$vcAdmission' not found in the student database."],'vc_name'=>'','vc_gender'=>'','vc_tribe'=>''];
    }
    $errors = [];
    $activeElection = getActiveElection($db);
    $activeElectionId = $activeElection ? (int)$activeElection['election_id'] : 0;
    if ($activeElectionId > 0) {
        $existingCandidacyStmt = $db->prepare("
            SELECT p.position_name
            FROM candidates c
            JOIN positions p ON p.position_id=c.position_id
            WHERE c.student_id=? AND p.election_id=?
            LIMIT 1
        ");
        $existingCandidacyStmt->execute([(int)$vc['student_id'], $activeElectionId]);
        $existingCandidacy = $existingCandidacyStmt->fetchColumn();
        if ($existingCandidacy) {
            $errors[] = 'This student has already applied for '.$existingCandidacy.' and cannot also be listed as a Vice Chairperson.';
        }

        $existingViceChairStmt = $db->prepare("
            SELECT p.position_name
            FROM candidates c
            JOIN positions p ON p.position_id=c.position_id
            WHERE UPPER(TRIM(c.vice_chair_admission))=UPPER(TRIM(?))
              AND p.election_id=?
            LIMIT 1
        ");
        $existingViceChairStmt->execute([$vcAdmission, $activeElectionId]);
        $existingViceChair = $existingViceChairStmt->fetchColumn();
        if ($existingViceChair) {
            $errors[] = 'This student is already listed as Vice Chairperson for another '.$existingViceChair.' application.';
        }
    }

    $vcIsEngOrLaw = in_array($vc['school_code'], ['ENG','LAW']);
    $vcFinalYear  = $vcIsEngOrLaw ? 5 : 4;

    if ((int)$vc['year_of_study'] < 2)              { $errors[] = 'Vice Chair must not be a first-year student.'; }
    if ((int)$vc['year_of_study'] >= $vcFinalYear)   { $errors[] = 'Vice Chair must not be a final-year student.'; }
    $vcAverage = getStudentAcademicAverage($db, (int)$vc['student_id']);
    $averageFailure = getAcademicAverageEligibilityMessage($vcAverage, 'Vice Chair cumulative average');
    if ($averageFailure !== null)                    { $errors[] = $averageFailure; }
    if ($vc['fee_status'] !== 'Cleared')              { $errors[] = 'Vice Chair fees must be fully cleared. Current: '.$vc['fee_status'].'.'; }

    $sus = $db->prepare("SELECT id FROM student_suspensions WHERE admission_number=? AND lifted_at IS NULL LIMIT 1");
    $sus->execute([$vcAdmission]);
    if ($sus->fetch()) { $errors[] = 'Vice Chair is under an active disciplinary suspension.'; }

    $requiredVCGender = (strtolower($chairGender) === 'male') ? 'Female' : 'Male';
    if (strtolower($vc['gender']) !== strtolower($requiredVCGender)) {
        $errors[] = 'Vice Chairperson must be '.$requiredVCGender.' (opposite gender to the Chairperson who is '.$chairGender.').';
    }
    if ($chairDepartmentId > 0 && (int)$vc['dept_id'] === $chairDepartmentId) {
        $errors[] = 'The Vice Chairperson and Chairperson must study in different academic programs (departments).';
    }

    // ── ETHNICITY RULE: Chair and Vice Chair must be from different ethnic groups ─
    $vcTribe    = strtolower(trim($vc['tribe'] ?? ''));
    $chairTribe = strtolower(trim($chairTribe));
    if (!empty($vcTribe) && !empty($chairTribe) && $vcTribe === $chairTribe) {
        $errors[] = 'The Vice Chairperson and Chairperson must be from different ethnic groups (tribes). '
                  . 'Both you and your nominee are listed as "'.ucfirst($vcTribe).'". '
                  . 'Please nominate someone from a different ethnic community.';
    }

    $vcName = $vc['first_name'] . ' ' . $vc['surname'];
    return ['eligible'=>empty($errors),'errors'=>$errors,'vc_name'=>$vcName,'vc_gender'=>$vc['gender'],'vc_tribe'=>$vc['tribe'] ?? ''];
}

$delegateEligibility = checkDelegate($student, $db, $academicAverage);
$bigSixEligibility   = checkBigSix($student, $db, $academicAverage);

// ── Active election & positions ───────────────────────────────────────────────
$election   = getActiveElection($db);
$electionId = $election ? (int)$election['election_id'] : 0;
$currentElectionYear = getElectionAcademicYear($db, $election);
$constitutionReady = hasCurrentElectionConstitution($db, $election);
$semesterSchedule = $electionId ? getElectionSemesterSchedule($db, $electionId) : null;
$appOpen    = $election && $constitutionReady && isWithinFirstSemesterElectionWindow($semesterSchedule)
    ? (int)($election['applications_open'] ?? 1)
    : 0;
$votingStarted = $election && ($election['vote_session'] ?? 'none') !== 'none';
$semesterReminder = getWeekElevenElectionReminder($db, $election);
$electionTimeline = getConstitutionElectionTimeline($db, $election);
$studentTimelineReminder = null;
foreach (($electionTimeline['events'] ?? []) as $calendarEvent) {
    if ($calendarEvent['is_near'] && !$calendarEvent['extra_reminder']) {
        $studentTimelineReminder = $calendarEvent;
        break;
    }
}
$showConstitutionReminder = $studentTimelineReminder
    && ($election['vote_session'] ?? 'none') === 'none';
$showSemesterReminder = $semesterReminder
    && $semesterReminder['week_eleven_reached']
    && ($election['vote_session'] ?? 'none') === 'none';
$studentConstitutions = getConstitutionVersions($db);

$delegatePosition = null;
$bigSixPositions  = [];
if ($electionId) {
    $dpStmt = $db->prepare("SELECT position_id, position_name FROM positions WHERE election_id=? AND position_type='Delegate' AND dept_id=? LIMIT 1");
    $dpStmt->execute([$electionId, $student['dept_id']]);
    $delegatePosition = $dpStmt->fetch();

    $bsStmt = $db->prepare("SELECT position_id, position_name FROM positions WHERE election_id=? AND position_type='Big Six' ORDER BY position_id");
    $bsStmt->execute([$electionId]);
    $bigSixPositions = $bsStmt->fetchAll();
}

// ── My applications ───────────────────────────────────────────────────────────
$appStmt = $db->prepare("
    SELECT c.candidate_id, c.position_id, c.application_status, c.applied_at,
           c.campaign_statement, c.passport_photo, c.rejection_reason, c.vice_chair_admission, c.vice_chair_name,
           p.position_name, p.position_type, p.election_id
    FROM candidates c
    JOIN positions p ON c.position_id = p.position_id
    WHERE c.student_id = ?
    ORDER BY c.applied_at DESC
");
$appStmt->execute([$userId]);
$myApps = $appStmt->fetchAll();
$activeElectionApps = array_values(array_filter(
    $myApps,
    static fn(array $app): bool => $electionId > 0 && (int)$app['election_id'] === $electionId
));
$appliedPositionIds = array_map('intval', array_column($activeElectionApps, 'position_id'));
$hasActiveApplication = !empty($activeElectionApps);
$activeViceChairNomination = null;
if ($electionId > 0) {
    $viceChairNominationStmt = $db->prepare("
        SELECT p.position_name
        FROM candidates c
        JOIN positions p ON p.position_id=c.position_id
        WHERE UPPER(TRIM(c.vice_chair_admission))=UPPER(TRIM(?))
          AND p.election_id=?
        ORDER BY c.applied_at ASC, c.candidate_id ASC
        LIMIT 1
    ");
    $viceChairNominationStmt->execute([$student['admission_number'], $electionId]);
    $activeViceChairNomination = $viceChairNominationStmt->fetch();
}
$hasActiveCandidacy = $hasActiveApplication || (bool)$activeViceChairNomination;
$activeApplicationNames = array_values(array_unique(array_map(
    static fn(array $app): string => (string)$app['position_name'],
    $activeElectionApps
)));

// ── POST handling ─────────────────────────────────────────────────────────────
$flashSuccess  = '';
$flashError    = '';
$vcCheckResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply'])) {
    $posId            = (int)($_POST['position_id'] ?? 0);
    $statement        = trim($_POST['campaign_statement'] ?? '');
    $vcAdmissionInput = strtoupper(trim($_POST['vice_chair_admission'] ?? ''));
    $pendingPhotoPath = null;

    try {
        validateCandidateCsrf();
        if (!$constitutionReady) {
            throw new Exception("The SEKU constitution for {$currentElectionYear} has not been uploaded yet. Applications are unavailable until the Electoral Commission publishes it.");
        }
        if (!$appOpen) {
            throw new Exception('Candidate applications are currently CLOSED. The Electoral Commission has closed the application window. No new applications can be submitted at this time. Please check the portal later or contact the Electoral Commission.');
        }
        if (!$posId) throw new Exception('No position selected.');
        if (mb_strlen($statement) > 500) throw new Exception('Campaign statement must be 500 characters or less.');

        // ── Offensive content moderation ──────────────────────────────────────
        if (!empty($statement)) {
            $offensive = checkOffensiveContent($statement);
            if (!empty($offensive)) {
                throw new Exception('Your campaign statement was rejected because it contains inappropriate or offensive language. The SEKU Electoral Commission requires all candidates to use respectful and constructive language. Please revise your statement and resubmit.');
            }
        }

        $pChk = $db->prepare("SELECT position_type, position_name FROM positions WHERE position_id=? AND election_id=?");
        $pChk->execute([$posId, $electionId]);
        $pos = $pChk->fetch();
        if (!$pos) throw new Exception('Invalid position selected.');

        // Enforce one candidacy across every position in the active election.
        // Query fresh on POST instead of relying on the page's earlier snapshot.
        $existingApplicationStmt = $db->prepare("
            SELECT p.position_name
            FROM candidates c
            JOIN positions p ON p.position_id = c.position_id
            WHERE c.student_id = ? AND p.election_id = ?
            ORDER BY c.applied_at ASC, c.candidate_id ASC
            LIMIT 1
        ");
        $existingApplicationStmt->execute([$userId, $electionId]);
        $existingApplication = $existingApplicationStmt->fetch();
        if ($existingApplication) {
            if (strcasecmp((string)$existingApplication['position_name'], (string)$pos['position_name']) === 0) {
                throw new Exception('You have already applied for this position. A student may submit only one application for this election.');
            }
            throw new Exception(
                'You have already applied for ' . $existingApplication['position_name']
                . '. A student may submit only one application for this election.'
            );
        }

        $existingViceChairStmt = $db->prepare("
            SELECT p.position_name
            FROM candidates c
            JOIN positions p ON p.position_id=c.position_id
            WHERE UPPER(TRIM(c.vice_chair_admission))=UPPER(TRIM(?))
              AND p.election_id=?
            ORDER BY c.applied_at ASC, c.candidate_id ASC
            LIMIT 1
        ");
        $existingViceChairStmt->execute([$student['admission_number'], $electionId]);
        $existingViceChair = $existingViceChairStmt->fetchColumn();
        if ($existingViceChair) {
            throw new Exception(
                'You are already listed as Vice Chairperson for a '.$existingViceChair
                .' application. A student may be linked to only one candidacy for this election.'
            );
        }

        if ($pos['position_type'] === 'Delegate') {
            if (!$delegateEligibility['eligible'])
                throw new Exception('Delegate eligibility requirements not met: '.implode(' ', $delegateEligibility['fail']));
            if (!$delegatePosition || (int)$delegatePosition['position_id'] !== $posId)
                throw new Exception('You can only apply for your own department delegate position.');
        }

        if ($pos['position_type'] === 'Big Six') {
            if (!$bigSixEligibility['eligible'])
                throw new Exception('Big Six eligibility requirements not met: '.implode(' ', $bigSixEligibility['fail']));
            $seatErrors = checkSeatEligibility($student, $pos['position_name'], $bigSixRules);
            if (!empty($seatErrors))
                throw new Exception('Not eligible for this seat: '.implode(' ', $seatErrors));
            if ($pos['position_name'] === 'Chairperson') {
                $vcCheckResult = validateViceChair(
                    $vcAdmissionInput,
                    $student['gender'],
                    $db,
                    $student['tribe'] ?? '',
                    (int)$student['dept_id']
                );
                if (!$vcCheckResult['eligible'])
                    throw new Exception('Vice Chairperson issue: '.implode(' ', $vcCheckResult['errors']));
            }
        }

        // ── Photo handling ────────────────────────────────────────────────────
        $photoPath = null;
        $isBigSix  = ($pos['position_type'] === 'Big Six');
        $photoUpload = $_FILES['passport_photo'] ?? null;
        if ($photoUpload && ($photoUpload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $photoPath = storeCandidatePhoto($photoUpload);
            $pendingPhotoPath = $photoPath;
        } elseif ($isBigSix) {
            // Big Six candidates MUST upload a passport photo
            throw new Exception('A passport photo is required for all Big Six applications. Please upload your photo.');
        }

        $vcAdm  = ($pos['position_name'] === 'Chairperson') ? $vcAdmissionInput : null;
        $vcName = ($pos['position_name'] === 'Chairperson' && $vcCheckResult) ? $vcCheckResult['vc_name'] : null;

        // ── Auto-approval: system approves if all rules pass ──────────────────
        // Since we only reach here when all eligibility checks pass, auto-approve.
        $autoStatus = 'Approved';

        $ins = $db->prepare("INSERT INTO candidates
            (student_id,position_id,campaign_statement,passport_photo,vice_chair_admission,vice_chair_name,application_status,approved_at,applied_at)
            VALUES (?,?,?,?,?,?,?,CASE WHEN ? = 'Approved' THEN datetime('now') ELSE NULL END,datetime('now'))");
        $ins->execute([$userId, $posId, $statement ?: null, $photoPath, $vcAdm, $vcName, $autoStatus, $autoStatus]);
        if ($pos['position_type'] === 'Delegate') {
            syncCandidateBallotPositions($db, (int)$db->lastInsertId());
        }
        $pendingPhotoPath = null;

        $flashSuccess = $pos['position_type'] === 'Delegate'
            ? 'Application submitted and automatically approved. You are now visible in Session 1 ballots across all departments in your school.'
            : 'Application submitted and automatically approved by the system! You are now visible on the candidate list.';

        $appStmt->execute([$userId]);
        $myApps = $appStmt->fetchAll();
        $activeElectionApps = array_values(array_filter(
            $myApps,
            static fn(array $app): bool => $electionId > 0 && (int)$app['election_id'] === $electionId
        ));
        $appliedPositionIds = array_map('intval', array_column($activeElectionApps, 'position_id'));
        $hasActiveApplication = !empty($activeElectionApps);
        $hasActiveCandidacy = $hasActiveApplication || (bool)$activeViceChairNomination;
        $activeApplicationNames = array_values(array_unique(array_map(
            static fn(array $app): string => (string)$app['position_name'],
            $activeElectionApps
        )));

    } catch (Exception $e) {
        if ($pendingPhotoPath) deleteCandidatePhoto($pendingPhotoPath);
        $databaseError = strtolower($e->getMessage());
        $flashError = str_contains($databaseError, 'one application per active election')
            || str_contains($databaseError, 'one candidacy per active election')
            || str_contains($databaseError, 'unique constraint failed: candidates.student_id')
            ? 'You already have an application for this election. Each student may apply for one position only.'
            : $e->getMessage();
    }
}

// ── Optional updates to an existing application ──────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_candidate_application'])) {
    $pendingPhotoPath = null;
    try {
        validateCandidateCsrf();
        if ($votingStarted) {
            throw new Exception('Voting has started. You can no longer update your memorandum or photo.');
        }

        $candidateId = (int)($_POST['candidate_id'] ?? 0);
        $updateStatement = isset($_POST['update_statement']);
        $updatePhoto = isset($_POST['update_photo']);
        if (!$candidateId || (!$updateStatement && !$updatePhoto)) {
            throw new Exception('Choose at least one item to update.');
        }

        $ownedAppStmt = $db->prepare("
            SELECT c.candidate_id, c.campaign_statement, c.passport_photo, c.application_status,
                   p.position_name, p.position_type
            FROM candidates c
            JOIN positions p ON p.position_id = c.position_id
            WHERE c.candidate_id = ? AND c.student_id = ? AND p.election_id = ?
            LIMIT 1
        ");
        $ownedAppStmt->execute([$candidateId, $userId, $electionId]);
        $ownedApp = $ownedAppStmt->fetch();
        if (!$ownedApp || !in_array($ownedApp['application_status'], ['Pending', 'Approved'], true)) {
            throw new Exception('This application cannot be edited.');
        }

        $fields = [];
        $values = [];
        if ($updateStatement) {
            $statement = trim((string)($_POST['campaign_statement'] ?? ''));
            if (mb_strlen($statement) > 500) {
                throw new Exception('Campaign statement must be 500 characters or less.');
            }
            if ($statement !== '' && checkOffensiveContent($statement)) {
                throw new Exception('Please revise the memorandum to remove inappropriate or offensive language.');
            }
            $fields[] = 'campaign_statement = ?';
            $values[] = $statement !== '' ? $statement : null;
        }

        $newPhotoPath = null;
        if ($updatePhoto) {
            $photoUpload = $_FILES['passport_photo'] ?? null;
            if (!$photoUpload || ($photoUpload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                throw new Exception('Choose a replacement photo and save its crop before submitting the update.');
            }
            $newPhotoPath = storeCandidatePhoto($photoUpload);
            $pendingPhotoPath = $newPhotoPath;
            $fields[] = 'passport_photo = ?';
            $values[] = $newPhotoPath;
        }

        $values[] = $candidateId;
        $values[] = $userId;
        $db->prepare('UPDATE candidates SET ' . implode(', ', $fields) . ' WHERE candidate_id = ? AND student_id = ?')
            ->execute($values);
        $pendingPhotoPath = null;
        if ($newPhotoPath) deleteCandidatePhoto($ownedApp['passport_photo']);

        $flashSuccess = 'Your application materials were updated. Your application status has not changed.';
        $appStmt->execute([$userId]);
        $myApps = $appStmt->fetchAll();
        $activeElectionApps = array_values(array_filter(
            $myApps,
            static fn(array $app): bool => $electionId > 0 && (int)$app['election_id'] === $electionId
        ));
        $appliedPositionIds = array_map('intval', array_column($activeElectionApps, 'position_id'));
        $hasActiveApplication = !empty($activeElectionApps);
        $hasActiveCandidacy = $hasActiveApplication || (bool)$activeViceChairNomination;
        $activeApplicationNames = array_values(array_unique(array_map(
            static fn(array $app): string => (string)$app['position_name'],
            $activeElectionApps
        )));
    } catch (Exception $e) {
        if ($pendingPhotoPath) deleteCandidatePhoto($pendingPhotoPath);
        $flashError = $e->getMessage();
    }
}

// ── Build per-seat eligibility map for display ────────────────────────────────
$seatEligMap = [];
foreach ($bigSixPositions as $bs) {
    $generalOk  = $bigSixEligibility['eligible'];
    $seatErrors = $generalOk ? checkSeatEligibility($student, $bs['position_name'], $bigSixRules) : $bigSixEligibility['fail'];
    $seatEligMap[$bs['position_id']] = [
        'eligible' => $generalOk && empty($seatErrors),
        'errors'   => $seatErrors,
        'applied'  => in_array((int)$bs['position_id'], array_map('intval', $appliedPositionIds)),
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Apply as Candidate – SEKU Voting Portal</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<script src="https://unpkg.com/lucide@latest"></script>
<style>
*{margin:0;padding:0;box-sizing:border-box;font-family:'Inter',sans-serif}
body{display:flex;background:#f4f6f9;min-height:100vh}

/* ─ Sidebar ─ */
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

/* ─ Main ─ */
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

/* ─ Cards ─ */
.card{background:#fff;border-radius:12px;padding:22px;box-shadow:0 2px 8px rgba(0,0,0,.06);margin-bottom:20px}
.card-hdr{display:flex;align-items:center;gap:10px;margin-bottom:16px;padding-bottom:12px;border-bottom:1px solid #e5e7eb}
.card-hdr i{width:18px;height:18px;color:#0b2a4a}
.card-hdr h2{font-size:14px;font-weight:600;color:#0b2a4a}

/* ─ Two-col ─ */
.two-col{display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:20px}
@media(max-width:900px){.two-col{grid-template-columns:1fr}}

/* ─ Info rows ─ */
.info-row{display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #f3f4f6;font-size:12px}
.info-row:last-child{border-bottom:none}
.info-label{color:#6b7280;font-weight:500}
.info-value{color:#111827;font-weight:600;text-align:right}

/* ─ Badges ─ */
.badge{display:inline-block;padding:2px 8px;border-radius:20px;font-size:11px;font-weight:600}
.badge-cleared{background:#d1fae5;color:#065f46}
.badge-partial{background:#fef3c7;color:#92400e}
.badge-notcleared{background:#fee2e2;color:#991b1b}
.badge-year{background:#dbeafe;color:#1e40af}
.badge-grade-ok{background:#d1fae5;color:#065f46}
.badge-grade-bad{background:#fee2e2;color:#991b1b}
.badge-kenyan{background:#dcfce7;color:#166534}
.badge-nonkenyan{background:#fef9c3;color:#854d0e}
.badge-disability{background:#ede9fe;color:#5b21b6}

/* ─ Eligibility cards ─ */
.elig-card{border-radius:12px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.06);margin-bottom:14px}
.elig-hdr{padding:14px 18px;display:flex;align-items:center;gap:10px}
.elig-hdr.pass{background:#d1fae5}
.elig-hdr.fail{background:#fee2e2}
.elig-hdr h3{font-size:13px;font-weight:600}
.elig-hdr.pass h3{color:#065f46}
.elig-hdr.fail h3{color:#991b1b}
.elig-hdr i{width:18px;height:18px}
.elig-hdr.pass i{color:#059669}
.elig-hdr.fail i{color:#dc2626}
.elig-body{background:#fff;padding:14px 18px}
.elig-item{display:flex;align-items:flex-start;gap:8px;padding:5px 0;font-size:12px}
.elig-item.ok{color:#065f46}
.elig-item.bad{color:#991b1b}
.elig-item i{width:14px;height:14px;flex-shrink:0;margin-top:1px}

/* ─ Alerts ─ */
.alert{padding:12px 16px;border-radius:8px;margin-bottom:16px;font-size:13px;display:flex;align-items:flex-start;gap:10px}
.alert i{width:16px;height:16px;flex-shrink:0;margin-top:1px}
.alert-success{background:#d1fae5;border:1px solid #10b981;color:#065f46}
.alert-error{background:#fee2e2;border:1px solid #ef4444;color:#991b1b}
.alert-info{background:#eff6ff;border:1px solid #93c5fd;color:#1e40af}
.alert-warning{background:#fefce8;border:1px solid #fbbf24;color:#78350f}

/* ─ Tabs ─ */
.tabs{display:flex;gap:6px;margin-bottom:18px;background:#fff;border-radius:10px;padding:6px;box-shadow:0 2px 6px rgba(0,0,0,.06);width:fit-content}
.tab-btn{padding:8px 20px;border:none;border-radius:7px;cursor:pointer;font-size:13px;font-weight:500;transition:.2s;background:transparent;color:#6c7a89;display:flex;align-items:center;gap:6px}
.tab-btn.active{background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;font-weight:600}
.tab-btn i{width:14px;height:14px}

/* ─ Dept auto-assign box ─ */
.dept-auto-box{border:2px solid #0b2a4a;border-radius:10px;padding:16px;background:#f0f7ff;display:flex;align-items:center;gap:14px;margin-bottom:18px}
.dept-auto-icon{width:44px;height:44px;border-radius:10px;display:flex;align-items:center;justify-content:center;flex-shrink:0}
.dept-auto-icon i{width:22px;height:22px;color:#fff}
.dept-auto-info h3{font-size:14px;font-weight:700;color:#0b2a4a;margin-bottom:2px}
.dept-auto-info p{font-size:12px;color:#4b5563}
.dept-auto-note{font-size:11px;color:#1e40af;margin-top:4px;font-style:italic}

/* ─ Big Six seat grid ─ */
.seat-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:20px}
@media(max-width:1200px){.seat-grid{grid-template-columns:repeat(2,1fr)}}
@media(max-width:700px){.seat-grid{grid-template-columns:1fr}}

.seat-card{border:2px solid #e5e7eb;border-radius:12px;padding:16px;cursor:pointer;transition:.2s;position:relative;background:#fff}
.seat-card:hover:not(.seat-disabled):not(.seat-applied){border-color:#0b2a4a;background:#f8fafc;transform:translateY(-2px);box-shadow:0 6px 16px rgba(0,0,0,.1)}
.seat-card.seat-selected{border-color:#0b2a4a;background:#f0f7ff;box-shadow:0 0 0 3px rgba(11,42,74,.12)}
.seat-card.seat-disabled{opacity:.55;cursor:not-allowed;background:#f9fafb}
.seat-card.seat-applied{border-color:#10b981;background:#f0fdf4;cursor:default}

.seat-icon{width:38px;height:38px;border-radius:10px;display:flex;align-items:center;justify-content:center;margin-bottom:10px}
.seat-icon i{width:18px;height:18px;color:#fff}
.seat-name{font-size:12px;font-weight:700;color:#0b2a4a;margin-bottom:4px;line-height:1.3}
.seat-desc{font-size:11px;color:#6b7280;line-height:1.5;margin-bottom:10px}

.seat-tags{display:flex;flex-wrap:wrap;gap:4px;margin-bottom:8px}
.stag{display:inline-flex;align-items:center;gap:3px;font-size:10px;font-weight:600;padding:2px 7px;border-radius:10px}
.stag i{width:10px;height:10px}
.stag-female{background:#fce7f3;color:#be185d}
.stag-kenyan{background:#dcfce7;color:#166534}
.stag-disability{background:#ede9fe;color:#5b21b6}
.stag-vicechair{background:#dbeafe;color:#1e40af}
.stag-ok{background:#d1fae5;color:#065f46}
.stag-fail{background:#fee2e2;color:#991b1b}
.stag-applied{background:#d1fae5;color:#065f46}
.stag-info{background:#e0f2fe;color:#0369a1}

.seat-rules-list{margin-top:8px;padding-top:8px;border-top:1px solid #f3f4f6}
.seat-rule-item{display:flex;align-items:flex-start;gap:5px;font-size:10px;color:#6b7280;margin-bottom:3px}
.seat-rule-item i{width:11px;height:11px;flex-shrink:0;margin-top:1px;color:#0b2a4a}

.seat-status-badge{position:absolute;top:10px;right:10px}

/* ─ Form elements ─ */
.form-group{margin-bottom:16px}
.form-group label{display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:6px}
.form-group label .req{color:#ef4444}
.form-control{width:100%;padding:10px 12px;border:1.5px solid #d1d5db;border-radius:8px;font-size:13px;transition:.2s;background:#fafafa}
.form-control:focus{outline:none;border-color:#0b2a4a;background:#fff;box-shadow:0 0 0 3px rgba(11,42,74,.08)}
.form-control[readonly]{background:#f3f4f6;color:#6b7280;cursor:not-allowed}
textarea.form-control{min-height:90px;resize:vertical}
.char-count{font-size:11px;color:#9ca3af;text-align:right;margin-top:3px}
.field-note{font-size:11px;color:#6b7280;margin-top:4px}
.field-note-blue{font-size:11px;color:#1e40af;margin-top:4px}

/* ─ Vice Chair validation box ─ */
.vc-result{border-radius:8px;padding:12px 14px;margin-top:8px;font-size:12px}
.vc-result.vc-ok{background:#d1fae5;border:1px solid #10b981;color:#065f46}
.vc-result.vc-fail{background:#fee2e2;border:1px solid #f87171;color:#991b1b}
.vc-result.vc-info{background:#eff6ff;border:1px solid #93c5fd;color:#1e40af}
.vc-result-row{display:flex;align-items:center;gap:6px;margin-bottom:3px;font-size:12px}
.vc-result-row:last-child{margin-bottom:0}
.vc-result-row i{width:14px;height:14px;flex-shrink:0}

/* ─ Photo upload ─ */
.photo-upload{border:2px dashed #d1d5db;border-radius:8px;padding:18px;text-align:center;cursor:pointer;position:relative;transition:.2s}
.photo-upload:hover{border-color:#0b2a4a;background:#f8fafc}
.photo-upload input{position:absolute;inset:0;opacity:0;cursor:pointer;width:100%;height:100%}
.photo-upload.is-disabled{opacity:.55;pointer-events:none}
.photo-upload p{font-size:12px;color:#6b7280;margin-top:6px}
.photo-upload strong{font-size:12px;color:#0b2a4a}
.photo-preview{width:60px;height:60px;border-radius:50%;object-fit:cover;display:none;margin:0 auto 8px}

/* ─ Buttons ─ */
.submit-btn{width:100%;padding:12px;background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;border:none;border-radius:8px;font-size:14px;font-weight:600;cursor:pointer;transition:.2s;display:flex;align-items:center;justify-content:center;gap:8px}
.submit-btn:hover{transform:translateY(-1px);box-shadow:0 4px 12px rgba(11,42,74,.25)}
.submit-btn i{width:16px;height:16px}

/* ─ App list ─ */
.app-item{border:1px solid #e5e7eb;border-radius:10px;padding:14px 16px;margin-bottom:10px;display:flex;align-items:flex-start;gap:14px}
.app-photo{width:44px;height:44px;border-radius:50%;background:#e5e7eb;display:flex;align-items:center;justify-content:center;font-weight:700;color:#6b7280;flex-shrink:0;font-size:13px}
.app-photo img{width:100%;height:100%;border-radius:50%;object-fit:cover}
.application-edit{border:1px solid #e5e7eb;border-radius:9px;margin:-2px 0 12px;padding:10px 13px}
.application-edit summary{cursor:pointer;color:#0b2a4a;font-size:12px;font-weight:700}
.application-edit-form{padding-top:12px}
.edit-toggle{display:flex;align-items:center;gap:8px;color:#374151;font-size:12px;font-weight:600;margin:10px 0}
.edit-toggle input{accent-color:#0b2a4a}
.application-edit-form textarea:disabled{background:#f9fafb;color:#6b7280}
.application-edit-submit{border:0;border-radius:7px;background:#0b2a4a;color:#fff;padding:10px 14px;font-weight:700;font-size:12px;cursor:pointer;margin-top:12px}
.application-edit-submit:hover{background:#174a7c}
.crop-dialog{width:min(94vw,560px);border:0;border-radius:14px;padding:0;box-shadow:0 24px 80px rgba(0,0,0,.3)}
.crop-dialog::backdrop{background:rgba(5,18,32,.72)}
.crop-dialog-inner{padding:20px}
.crop-dialog h2{font-size:17px;color:#0b2a4a;margin-bottom:6px}
.crop-dialog p{font-size:12px;line-height:1.6;color:#64748b;margin-bottom:14px}
.crop-canvas-wrap{display:flex;justify-content:center;background:#101827;border-radius:10px;padding:10px}
#photoCropCanvas{width:min(100%,420px);height:auto;aspect-ratio:1;touch-action:none;cursor:grab}
#photoCropCanvas:active{cursor:grabbing}
.crop-controls{margin:14px 0}
.crop-controls label{display:block;font-size:12px;font-weight:600;color:#334155;margin-bottom:6px}
.crop-controls input{width:100%;accent-color:#0b2a4a}
.crop-actions{display:flex;justify-content:flex-end;gap:8px;flex-wrap:wrap}
.crop-actions button{border:1px solid #cbd5e1;border-radius:7px;padding:9px 13px;background:#fff;color:#334155;font-weight:600;cursor:pointer}
.crop-actions .crop-apply{border-color:#0b2a4a;background:#0b2a4a;color:#fff}
.crop-error{min-height:18px;color:#b91c1c;font-size:12px;margin:0 0 8px}
.app-detail{flex:1;min-width:0}
.app-name{font-size:13px;font-weight:600;color:#0b2a4a}
.app-meta{font-size:11px;color:#6b7280;margin-top:2px}
.app-vc{font-size:11px;color:#1e40af;margin-top:2px;display:flex;align-items:center;gap:4px}
.app-vc i{width:12px;height:12px}
.app-status{padding:3px 10px;border-radius:20px;font-size:11px;font-weight:600;white-space:nowrap;flex-shrink:0}
.status-Pending{background:#fef3c7;color:#92400e}
.status-Approved{background:#d1fae5;color:#065f46}
.status-Rejected{background:#fee2e2;color:#991b1b}

.empty-state{text-align:center;padding:30px 20px;color:#6c7a89}
.empty-state i{width:40px;height:40px;color:#d1d5db;margin-bottom:10px}
.empty-state h3{font-size:14px;color:#374151}

/* ─ Application form panel ─ */
.app-form-panel{border:2px solid #0b2a4a;border-radius:12px;padding:20px;background:#f8fafc;margin-top:16px}
.app-form-panel-hdr{display:flex;align-items:center;gap:8px;margin-bottom:16px;padding-bottom:12px;border-bottom:1px solid #e5e7eb}
.app-form-panel-hdr h3{font-size:14px;font-weight:700;color:#0b2a4a}
.app-form-panel-hdr i{width:18px;height:18px;color:#0b2a4a}

/* ─ Requirement callout ─ */
.req-callout{border-radius:8px;padding:10px 14px;font-size:12px;margin-bottom:14px;display:flex;align-items:flex-start;gap:8px}
.req-callout i{width:14px;height:14px;flex-shrink:0;margin-top:1px}
.req-female{background:#fce7f3;border:1px solid #f9a8d4;color:#be185d}
.req-kenyan{background:#dcfce7;border:1px solid #86efac;color:#166534}
.req-disability{background:#ede9fe;border:1px solid #c4b5fd;color:#5b21b6}
.req-vicechair{background:#dbeafe;border:1px solid #93c5fd;color:#1e40af}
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
        <a href="vote-cast.php"><i data-lucide="vote"></i> Vote Session</a>
        <a href="candidate.php" class="active"><i data-lucide="user-check"></i> Apply as Candidate</a>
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
                <div class="user-name"><?= htmlspecialchars($fullName) ?></div>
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
        <h1>Apply as a Candidate</h1>
        <p>Your eligibility is automatically verified from the official SEKU student database. Each student may apply for one position only in the active election.</p>
    </div>

    <?php if ($showConstitutionReminder): ?>
    <div class="alert alert-info" role="status" style="margin-bottom:18px">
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
    <div class="alert alert-info" role="status" style="margin-bottom:18px">
        <i data-lucide="calendar-clock"></i>
        <div>
            <strong>Additional Week 11 election check-in.</strong>
            <?= htmlspecialchars($semesterReminder['academic_year'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> reached the requested reminder date
            <?= htmlspecialchars(date('j M Y', strtotime($semesterReminder['week_eleven_start_date'])), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.
            The Constitution’s main representative-election milestone is scheduled for Week 8.
        </div>
    </div>
    <?php endif; ?>

    <section id="constitutions" class="card" style="margin-bottom:18px">
        <div class="card-hdr"><i data-lucide="book-open"></i><h2>SEKU Constitution Library</h2></div>
        <p style="font-size:13px;color:#64748b;margin:0 0 12px">
            Read or download constitution versions published by the Electoral Commission. The <?= htmlspecialchars($currentElectionYear, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> constitution is required before applications and the first voting session can proceed.
        </p>
        <?php if (!$studentConstitutions): ?>
        <div class="field-note">No constitutions have been uploaded yet. Please check back after the Electoral Commission publishes one.</div>
        <?php else: ?>
        <div style="display:grid;gap:10px">
            <?php foreach ($studentConstitutions as $constitution): ?>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:12px;border:1px solid #e2e8f0;border-radius:9px;background:#f8fafc">
                <div>
                    <strong><?= htmlspecialchars($constitution['academic_year'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> Constitution</strong>
                    <div style="font-size:12px;color:#64748b;margin-top:3px">
                        Version <?= (int)$constitution['version_number'] ?>
                        <?= (int)$constitution['is_current'] ? ' · Current version' : ' · Previous version' ?>
                        · Published <?= htmlspecialchars($constitution['uploaded_at'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                    </div>
                </div>
                <div style="display:flex;gap:8px">
                    <a class="btn btn-outline btn-sm" target="_blank" rel="noopener" href="constitution-file.php?id=<?= (int)$constitution['constitution_id'] ?>">
                        <i data-lucide="eye"></i> View
                    </a>
                    <a class="btn btn-blue btn-sm" href="constitution-file.php?id=<?= (int)$constitution['constitution_id'] ?>&amp;download=1">
                        <i data-lucide="download"></i> Download
                    </a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>

    <?php if ($election && !$constitutionReady): ?>
    <div class="alert alert-warning" style="margin-bottom:18px">
        <i data-lucide="alert-triangle"></i>
        The <?= htmlspecialchars($currentElectionYear, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> constitution has not been published. Student applications are blocked until the Electoral Commission uploads it.
    </div>
    <?php endif; ?>

    <?php if (!$appOpen): ?>
    <div style="background:#fff1f2;border:2px solid #fca5a5;border-radius:12px;padding:16px 20px;margin-bottom:20px;display:flex;align-items:flex-start;gap:14px">
        <i data-lucide="lock" style="width:24px;height:24px;color:#dc2626;flex-shrink:0;margin-top:2px"></i>
        <div>
            <div style="font-size:15px;font-weight:700;color:#dc2626;margin-bottom:4px">Applications Are Currently Closed</div>
            <div style="font-size:13px;color:#991b1b;line-height:1.6">The Electoral Commission has closed the candidate application window. No new applications can be submitted at this time. Please check back when applications re-open, or contact the Electoral Commission for more information.</div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($flashSuccess): ?>
    <div class="alert alert-success"><i data-lucide="check-circle"></i><?= htmlspecialchars($flashSuccess) ?></div>
    <?php endif; ?>
    <?php if ($flashError): ?>
    <div class="alert alert-error"><i data-lucide="alert-circle"></i><?= htmlspecialchars($flashError) ?></div>
    <?php endif; ?>

    <!-- Profile + Eligibility summary -->
    <div class="two-col">
        <div class="card">
            <div class="card-hdr"><i data-lucide="id-card"></i><h2>Your Academic Record</h2></div>
            <div class="info-row"><span class="info-label">Full Name</span><span class="info-value"><?= htmlspecialchars($fullName) ?></span></div>
            <div class="info-row"><span class="info-label">Admission No.</span><span class="info-value" style="font-family:monospace"><?= htmlspecialchars($student['admission_number']) ?></span></div>
            <div class="info-row"><span class="info-label">School</span><span class="info-value"><?= htmlspecialchars($student['school_name']) ?></span></div>
            <div class="info-row"><span class="info-label">Department</span><span class="info-value"><?= htmlspecialchars($student['dept_name']) ?></span></div>
            <div class="info-row">
                <span class="info-label">Year of Study</span>
                <span class="info-value"><span class="badge badge-year">Year <?= $student['year_of_study'] ?></span></span>
            </div>
            <div class="info-row">
                <span class="info-label">Cumulative Average</span>
                <span class="info-value">
                    <span class="badge <?= ($academicAverage['average_percent'] !== null && $academicAverage['average_percent'] >= 50)?'badge-grade-ok':'badge-grade-bad' ?>">
                        <?php if ($academicAverage['average_percent'] !== null): ?>
                            <?= number_format($academicAverage['average_percent'], 2) ?>% (<?= htmlspecialchars($academicAverage['average_grade']) ?>)
                        <?php else: ?>
                            Not available
                        <?php endif; ?>
                    </span>
                    <?php if ($academicAverage['uses_letter_midpoints']): ?>
                    <small style="display:block;color:#6b7280;margin-top:4px">Includes estimates for letter-only results</small>
                    <?php endif; ?>
                    <?php if ($academicAverage['uses_synthetic_demo']): ?>
                    <small style="display:block;color:#b45309;margin-top:4px">Includes synthetic demo marks — not suitable for a real election</small>
                    <?php endif; ?>
                </span>
            </div>
            <div class="info-row">
                <span class="info-label">Unit Transcript</span>
                <div class="info-value">
                    <?= number_format(count($transcriptRows)) ?> published units · <?= number_format(count($transcriptByTerm)) ?> semesters · <?= number_format($academicAverage['total_credits'], 1) ?> credits
                    <details style="margin-top:8px">
                        <summary style="cursor:pointer;color:#1d4ed8;font-weight:600">View unit scores by semester</summary>
                        <?php foreach ($transcriptByTerm as $transcriptTerm): ?>
                        <div style="margin-top:12px;overflow-x:auto">
                            <strong><?= htmlspecialchars($transcriptTerm['academic_year']) ?> · Semester <?= $transcriptTerm['semester_number'] ?> · Year <?= (int)$transcriptTerm['units'][0]['study_year'] ?></strong>
                            <table style="width:100%;border-collapse:collapse;margin-top:6px;font-size:12px">
                                <thead><tr style="text-align:left;border-bottom:1px solid #e5e7eb">
                                    <th style="padding:6px">Unit</th><th style="padding:6px">Credits</th><th style="padding:6px">Score</th><th style="padding:6px">Grade</th>
                                </tr></thead>
                                <tbody>
                                <?php foreach ($transcriptTerm['units'] as $unit): ?>
                                <tr style="border-bottom:1px solid #f1f5f9">
                                    <td style="padding:6px"><?= htmlspecialchars($unit['unit_code']) ?> · <?= htmlspecialchars($unit['unit_title']) ?></td>
                                    <td style="padding:6px"><?= number_format((float)$unit['credit_hours'], 1) ?></td>
                                    <td style="padding:6px">
                                        <?= $unit['calculated_mark'] === null ? 'Unavailable' : number_format((float)$unit['calculated_mark'], 2).'%' ?>
                                        <?= $unit['mark_percent'] === null ? '<small>(estimated midpoint)</small>' : '' ?>
                                    </td>
                                    <td style="padding:6px"><?= htmlspecialchars($unit['letter_grade']) ?></td>
                                </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endforeach; ?>
                    </details>
                    <?php if ($academicAverage['uses_synthetic_demo']): ?>
                    <small style="display:block;color:#b45309;margin-top:4px">Scores are generated demo marks, not official transcript results.</small>
                    <?php endif; ?>
                </div>
            </div>
            <div class="info-row">
                <span class="info-label">Fee Status</span>
                <span class="info-value">
                    <?php $fbc=$student['fee_status']==='Cleared'?'badge-cleared':($student['fee_status']==='Partial'?'badge-partial':'badge-notcleared'); ?>
                    <span class="badge <?= $fbc ?>"><?= htmlspecialchars($student['fee_status']) ?></span>
                </span>
            </div>
            <div class="info-row">
                <span class="info-label">Gender</span>
                <span class="info-value"><?= htmlspecialchars($student['gender']) ?></span>
            </div>
            <div class="info-row">
                <span class="info-label">Nationality</span>
                <span class="info-value">
                    <span class="badge <?= strtolower($student['nationality'])==='kenyan'?'badge-kenyan':'badge-nonkenyan' ?>">
                        <?= htmlspecialchars($student['nationality']) ?>
                    </span>
                </span>
            </div>
            <?php if ($student['disability']): ?>
            <div class="info-row">
                <span class="info-label">Disability</span>
                <span class="info-value"><span class="badge badge-disability"><?= htmlspecialchars($student['disability_type'] ?: 'Registered') ?></span></span>
            </div>
            <?php endif; ?>
        </div>

        <div>
            <div class="elig-card" style="margin-bottom:14px">
                <div class="elig-hdr <?= $delegateEligibility['eligible']?'pass':'fail' ?>">
                    <i data-lucide="<?= $delegateEligibility['eligible']?'check-circle':'x-circle' ?>"></i>
                    <h3>Delegate Eligibility — <?= $delegateEligibility['eligible']?'ELIGIBLE':'NOT ELIGIBLE' ?></h3>
                </div>
                <div class="elig-body">
                    <?php foreach ($delegateEligibility['pass'] as $p): ?>
                    <div class="elig-item ok"><i data-lucide="check"></i><?= htmlspecialchars($p) ?></div>
                    <?php endforeach; ?>
                    <?php foreach ($delegateEligibility['fail'] as $f): ?>
                    <div class="elig-item bad"><i data-lucide="x"></i><?= htmlspecialchars($f) ?></div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="elig-card">
                <div class="elig-hdr <?= $bigSixEligibility['eligible']?'pass':'fail' ?>">
                    <i data-lucide="<?= $bigSixEligibility['eligible']?'check-circle':'x-circle' ?>"></i>
                    <h3>Big Six Eligibility — <?= $bigSixEligibility['eligible']?'ELIGIBLE':'NOT ELIGIBLE' ?></h3>
                </div>
                <div class="elig-body">
                    <?php foreach ($bigSixEligibility['pass'] as $p): ?>
                    <div class="elig-item ok"><i data-lucide="check"></i><?= htmlspecialchars($p) ?></div>
                    <?php endforeach; ?>
                    <?php foreach ($bigSixEligibility['fail'] as $f): ?>
                    <div class="elig-item bad"><i data-lucide="x"></i><?= htmlspecialchars($f) ?></div>
                    <?php endforeach; ?>
                    <div class="elig-item ok" style="margin-top:6px;font-style:italic;font-size:11px">
                        <i data-lucide="info"></i>Big Six positions are elected by winning delegates only.
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php if (!$electionId): ?>
    <div class="alert alert-info"><i data-lucide="info"></i>No active election is currently open for applications.</div>
    <?php else: ?>

    <div class="alert alert-info" style="margin-bottom:18px">
        <i data-lucide="info"></i>
        One candidacy is allowed per student for this election, across both Delegate and Big Six positions. A student listed as a Vice Chairperson cannot apply for a separate seat.
    </div>

    <!-- TAB BUTTONS -->
    <div class="tabs">
        <button class="tab-btn active" id="tab-delegate" onclick="switchTab('delegate')">
            <i data-lucide="users"></i> Delegate Application
        </button>
        <button class="tab-btn" id="tab-bigsix" onclick="switchTab('bigsix')">
            <i data-lucide="star"></i> Big Six Application
        </button>
    </div>

    <!-- ═══ DELEGATE TAB ═══ -->
    <div id="panel-delegate">
    <div class="two-col">

        <div class="card">
            <div class="card-hdr"><i data-lucide="users"></i><h2>Apply as School Delegate</h2></div>

            <?php if ($hasActiveApplication): ?>
            <div class="alert alert-warning">
                <i data-lucide="alert-triangle"></i>
                <strong>Application already on file.</strong>
                Our records show an application for <?= htmlspecialchars(implode(', ', $activeApplicationNames), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.
                Each student may apply for one position only in this election.
            </div>
            <?php elseif ($activeViceChairNomination): ?>
            <div class="alert alert-warning">
                <i data-lucide="alert-triangle"></i>
                <strong>Vice Chairperson nomination already on file.</strong>
                You are listed as Vice Chairperson for a <?= htmlspecialchars($activeViceChairNomination['position_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> application and cannot apply for another position in this election.
            </div>
            <?php elseif (!$delegateEligibility['eligible']): ?>
            <div class="alert alert-error"><i data-lucide="x-circle"></i>You do not currently meet the delegate eligibility requirements. See the checklist above.</div>
            <?php elseif (!$delegatePosition): ?>
            <div class="alert alert-warning"><i data-lucide="alert-triangle"></i>No delegate position found for your department.</div>
            <?php else: ?>

            <div class="dept-auto-box">
                <div class="dept-auto-icon" style="background:<?= htmlspecialchars($userColor) ?>">
                    <i data-lucide="building-2"></i>
                </div>
                <div class="dept-auto-info">
                    <h3><?= htmlspecialchars($student['dept_name']) ?></h3>
                    <p>Your department is automatically matched from your admission number <strong><?= htmlspecialchars($student['admission_number']) ?></strong>.</p>
                    <div class="dept-auto-note">Apply through your registered department. If approved, you will appear on the Session 1 ballot for every department in <?= htmlspecialchars($student['school_name']) ?>. Each department elects its own three representatives.</div>
                </div>
            </div>

            <form method="POST" enctype="multipart/form-data" id="delegateForm"
                  data-position-name="<?= htmlspecialchars($delegatePosition['position_name'], ENT_QUOTES) ?>"
                  onsubmit="return confirmCandidateSubmission(this, 'stmtD')">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($candidateCsrfToken, ENT_QUOTES) ?>">
                <input type="hidden" name="position_id" value="<?= (int)$delegatePosition['position_id'] ?>">

                <div class="form-group">
                    <label>Position</label>
                    <input type="text" class="form-control" value="<?= htmlspecialchars($delegatePosition['position_name']) ?>" readonly>
                    <div class="field-note">Auto-assigned based on your admission number prefix</div>
                </div>

                <div class="form-group">
                    <label>Campaign Statement <span style="color:#6b7280">(optional, max 500 chars)</span></label>
                    <textarea name="campaign_statement" class="form-control" id="stmtD"
                        placeholder="Briefly describe your goals and why you're running for delegate…"
                        oninput="updateCount(this,'cntD')"></textarea>
                    <div class="char-count"><span id="cntD">0</span>/500</div>
                </div>

                <div class="form-group">
                    <label>Passport Photo <span style="color:#6b7280">(optional)</span></label>
                    <div class="photo-upload">
                        <input type="file" name="passport_photo" class="candidate-photo-input"
                               data-preview-id="prevD" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp">
                        <img id="prevD" class="photo-preview" src="">
                        <i data-lucide="camera" style="width:28px;height:28px;color:#9ca3af;margin-bottom:6px"></i>
                        <strong>Click to upload photo</strong>
                        <p>JPG, PNG or WebP · Max 2 MB</p>
                    </div>
                    <div class="field-note">You can drag and zoom the photo to choose a square crop before submitting.</div>
                </div>

                <button type="submit" name="apply" class="submit-btn">
                    <i data-lucide="send"></i> Submit Delegate Application
                </button>
            </form>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-hdr"><i data-lucide="clipboard-list"></i><h2>My Delegate Applications</h2></div>
            <?php $myDApps = array_filter($myApps, fn($a) => $a['position_type']==='Delegate' && (int)$a['election_id'] === $electionId); ?>
            <?php if (empty($myDApps)): ?>
            <div class="empty-state"><i data-lucide="inbox"></i><h3>No applications yet</h3><p style="font-size:12px;margin-top:4px">Submit an application on the left.</p></div>
            <?php else: ?>
            <?php foreach ($myDApps as $app): ?>
            <div class="app-item">
                <div class="app-photo">
                    <?php if (!empty($app['passport_photo'])): ?>
                    <img src="<?= htmlspecialchars($app['passport_photo'], ENT_QUOTES) ?>" alt="Application photo">
                    <?php else: ?><?= htmlspecialchars($initials) ?><?php endif; ?>
                </div>
                <div class="app-detail">
                    <div class="app-name"><?= htmlspecialchars($app['position_name']) ?></div>
                    <div class="app-meta">Delegate · Applied <?= date('M j, Y', strtotime($app['applied_at'])) ?></div>
                    <?php if ($app['rejection_reason']): ?>
                    <div class="app-meta" style="color:#dc2626;margin-top:2px">Reason: <?= htmlspecialchars($app['rejection_reason']) ?></div>
                    <?php endif; ?>
                </div>
                <span class="app-status status-<?= $app['application_status'] ?>"><?= $app['application_status'] ?></span>
            </div>
            <?php if (!$votingStarted && (int)$app['election_id'] === $electionId && in_array($app['application_status'], ['Pending','Approved'], true)): ?>
            <details class="application-edit">
                <summary>Update memorandum or photo (optional)</summary>
                <form method="POST" enctype="multipart/form-data" class="application-edit-form"
                      onsubmit="return confirmCandidateUpdate(this)">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($candidateCsrfToken, ENT_QUOTES) ?>">
                    <input type="hidden" name="candidate_id" value="<?= (int)$app['candidate_id'] ?>">
                    <input type="hidden" name="update_candidate_application" value="1">
                    <label class="edit-toggle">
                        <input type="checkbox" name="update_statement" value="1" data-enable-field="campaign_statement">
                        Update campaign memorandum
                    </label>
                    <textarea name="campaign_statement" class="form-control" maxlength="500" disabled
                              oninput="updateCount(this,'editCntD<?= (int)$app['candidate_id'] ?>')"><?= htmlspecialchars($app['campaign_statement'] ?? '') ?></textarea>
                    <div class="char-count"><span id="editCntD<?= (int)$app['candidate_id'] ?>"><?= mb_strlen($app['campaign_statement'] ?? '') ?></span>/500</div>
                    <label class="edit-toggle">
                        <input type="checkbox" name="update_photo" value="1" data-enable-field="passport_photo">
                        Replace application photo
                    </label>
                    <div class="photo-upload is-disabled">
                        <input type="file" name="passport_photo" class="candidate-photo-input" data-preview-id="editPhotoD<?= (int)$app['candidate_id'] ?>"
                               accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" disabled>
                        <img id="editPhotoD<?= (int)$app['candidate_id'] ?>" class="photo-preview"
                             <?= !empty($app['passport_photo']) ? 'src="' . htmlspecialchars($app['passport_photo'], ENT_QUOTES) . '" style="display:block"' : '' ?>
                             alt="Current application photo">
                        <i data-lucide="camera" style="width:24px;height:24px;color:#9ca3af;margin-bottom:6px"></i>
                        <strong>Choose and crop a replacement photo</strong>
                        <p>Leave unchecked to keep your current photo.</p>
                    </div>
                    <button type="submit" class="application-edit-submit">Save application updates</button>
                </form>
            </details>
            <?php elseif ($votingStarted && (int)$app['election_id'] === $electionId && in_array($app['application_status'], ['Pending','Approved'], true)): ?>
            <div class="field-note" style="margin:-2px 0 12px">Memorandum and photo updates close when voting starts.</div>
            <?php endif; ?>
            <?php endforeach; ?>
            <?php endif; ?>
        </div>

    </div>
    </div>

    <!-- ═══ BIG SIX TAB ═══ -->
    <div id="panel-bigsix" style="display:none">

        <?php if ($hasActiveApplication): ?>
        <div class="alert alert-warning" style="margin-bottom:18px">
            <i data-lucide="alert-triangle"></i>
            <strong>Application already on file.</strong>
            Our records show an application for <?= htmlspecialchars(implode(', ', $activeApplicationNames), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.
            Each student may apply for one position only, so other seats are disabled.
        </div>
        <?php elseif ($activeViceChairNomination): ?>
        <div class="alert alert-warning" style="margin-bottom:18px">
            <i data-lucide="alert-triangle"></i>
            <strong>Vice Chairperson nomination already on file.</strong>
            You are listed as Vice Chairperson for a <?= htmlspecialchars($activeViceChairNomination['position_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> application, so Big Six seats are disabled for you.
        </div>
        <?php else: ?>
        <div class="alert alert-info" style="margin-bottom:18px">
            <i data-lucide="info"></i>
            Select one Big Six seat to apply for. Each seat has specific eligibility rules beyond the general Big Six requirements. Seats you are not eligible for are greyed out.
        </div>
        <?php endif; ?>

        <!-- Seat selection grid -->
        <div class="seat-grid">
        <?php foreach ($bigSixPositions as $bs):
            $sname     = $bs['position_name'];
            $sRule     = $bigSixRules[$sname] ?? [];
            $sElig     = $seatEligMap[$bs['position_id']];
            $isDisabled= !$sElig['eligible'] || $hasActiveCandidacy;
            $isApplied = $sElig['applied'];
            $clss      = $isApplied ? 'seat-applied' : ($isDisabled ? 'seat-disabled' : '');
            $iconColor = $sRule['color'] ?? '#0b2a4a';
            $icon      = $sRule['icon'] ?? 'star';
        ?>
        <div class="seat-card <?= $clss ?>"
             id="seatcard-<?= $bs['position_id'] ?>"
             data-posid="<?= (int)$bs['position_id'] ?>"
             data-posname="<?= htmlspecialchars($sname, ENT_QUOTES) ?>"
             <?= (!$isDisabled && !$isApplied) ? 'onclick="handleSeatClick(this)"' : '' ?>>

            <div class="seat-icon" style="background:<?= htmlspecialchars($iconColor) ?>">
                <i data-lucide="<?= htmlspecialchars($icon) ?>"></i>
            </div>

            <div class="seat-name"><?= htmlspecialchars($sname) ?></div>
            <div class="seat-desc"><?= htmlspecialchars($sRule['description'] ?? '') ?></div>

            <div class="seat-tags">
                <?php if (!empty($sRule['nationality'])): ?>
                <span class="stag stag-kenyan"><i data-lucide="flag"></i><?= $sRule['nationality'] ?> Only</span>
                <?php endif; ?>
                <?php if (!empty($sRule['gender_required'])): ?>
                <span class="stag stag-female"><i data-lucide="user"></i><?= $sRule['gender_required'] ?> Only</span>
                <?php endif; ?>
                <?php if (!empty($sRule['disability_req'])): ?>
                <span class="stag stag-disability"><i data-lucide="accessibility"></i>Disability</span>
                <?php endif; ?>
                <?php if (!empty($sRule['needs_vice_chair'])): ?>
                <span class="stag stag-vicechair"><i data-lucide="users"></i>+ Vice Chair</span>
                <?php endif; ?>
                <?php if ($isApplied): ?>
                <span class="stag stag-applied"><i data-lucide="check"></i>Applied</span>
                <?php elseif (!$isDisabled): ?>
                <span class="stag stag-ok"><i data-lucide="check-circle"></i>Eligible</span>
                <?php else: ?>
                <span class="stag stag-fail"><i data-lucide="x-circle"></i>Not Eligible</span>
                <?php endif; ?>
            </div>

            <?php if (!empty($sRule['rules'])): ?>
            <div class="seat-rules-list">
                <?php foreach ($sRule['rules'] as $rule): ?>
                <div class="seat-rule-item"><i data-lucide="chevron-right"></i><?= htmlspecialchars($rule) ?></div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if ($isDisabled && !empty($sElig['errors'])): ?>
            <div style="margin-top:8px;padding-top:8px;border-top:1px solid #fca5a5">
                <?php foreach ($sElig['errors'] as $err): ?>
                <div class="seat-rule-item" style="color:#991b1b"><i data-lucide="x" style="color:#dc2626"></i><?= htmlspecialchars($err) ?></div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        </div>

        <!-- Big Six application form (shown when a seat is selected) -->
        <div id="bigsix-form-area" style="display:none">
        <div class="two-col">

            <div class="card" style="border:2px solid #0b2a4a">
                <div class="card-hdr">
                    <i data-lucide="star"></i>
                    <h2 id="bs-form-title">Big Six Application</h2>
                </div>

                <!-- Seat-specific requirement callouts shown dynamically -->
                <div id="req-kenyan" class="req-callout req-kenyan" style="display:none">
                    <i data-lucide="flag"></i>
                    <div><strong>Kenyan Citizen Required.</strong> The Chairperson must be a Kenyan national. Your nationality on record: <strong><?= htmlspecialchars($student['nationality']) ?></strong>.</div>
                </div>
                <div id="req-female" class="req-callout req-female" style="display:none">
                    <i data-lucide="user"></i>
                    <div><strong>Female Applicants Only.</strong> This position is reserved for female students under the SEKU Student Constitution.</div>
                </div>
                <div id="req-disability" class="req-callout req-disability" style="display:none">
                    <i data-lucide="accessibility"></i>
                    <div><strong>Disability Required.</strong> This position is reserved for female students with a registered disability.</div>
                </div>
                <div id="req-vicechair" class="req-callout req-vicechair" style="display:none">
                    <i data-lucide="users"></i>
                    <div>
                        <strong>Vice Chairperson Required.</strong>
                        As Chairperson, you must appoint a Vice Chairperson who meets <strong>two</strong> requirements:<br>
                        1. Must be of <strong>opposite gender</strong> to you
                        <?php if (strtolower($student['gender'])==='male'): ?>
                        (you are <strong>Male</strong>, so Vice Chair must be <strong>Female</strong>).
                        <?php else: ?>
                        (you are <strong>Female</strong>, so Vice Chair must be <strong>Male</strong>).
                        <?php endif; ?>
                        <br>
                        2. Must be from a <strong>different ethnic community (tribe)</strong> from you.
                        Your registered tribe: <strong><?= htmlspecialchars($student['tribe'] ?? 'Not set') ?></strong>.
                        The Vice Chair must be from a different tribe, e.g. if you are Kikuyu, they could be Luhya, Kamba, Kisii, etc.<br>
                        The Vice Chair must also meet all general Big Six eligibility requirements.
                    </div>
                </div>

                <form method="POST" enctype="multipart/form-data" id="bsForm"
                      onsubmit="return confirmCandidateSubmission(this, 'stmtBS')">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($candidateCsrfToken, ENT_QUOTES) ?>">
                    <input type="hidden" name="position_id" id="bs_position_id" value="">

                    <div class="form-group">
                        <label>Selected Position</label>
                        <input type="text" class="form-control" id="bs_position_display" value="" readonly>
                    </div>

                    <!-- Vice Chairperson field (Chairperson only) -->
                    <div id="vc-field-group" class="form-group" style="display:none">
                        <label>Vice Chairperson Admission Number <span class="req">*</span></label>
                        <div style="display:flex;gap:8px">
                            <input type="text" name="vice_chair_admission" id="vc_admission_input"
                                   class="form-control" placeholder="e.g. G126/0399/2024"
                                   oninput="this.value=this.value.toUpperCase();clearVCResult()"
                                   style="flex:1">
                            <button type="button" onclick="checkViceChair()" style="padding:10px 16px;background:#0b2a4a;color:#fff;border:none;border-radius:8px;cursor:pointer;font-size:12px;font-weight:600;white-space:nowrap">Check</button>
                        </div>
                        <div class="field-note-blue">
                            Enter the admission number of your Vice Chairperson. They must be a continuing student who meets all Big Six eligibility requirements and must be of opposite gender to you.
                        </div>
                        <div id="vc-result-box" style="margin-top:8px"></div>
                    </div>

                    <div class="form-group">
                        <label>Campaign Statement <span style="color:#6b7280">(optional, max 500 chars)</span></label>
                        <textarea name="campaign_statement" class="form-control" id="stmtBS"
                            placeholder="Describe your vision and goals for this position…"
                            oninput="updateCount(this,'cntBS')"></textarea>
                        <div class="char-count"><span id="cntBS">0</span>/500</div>
                    </div>

                    <div class="form-group">
                        <label>Passport Photo <span style="color:#dc2626;font-weight:700">* REQUIRED for Big Six</span></label>
                        <div class="photo-upload" style="border-color:#dc2626">
                            <input type="file" name="passport_photo" class="candidate-photo-input"
                                   data-preview-id="prevBS" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" required>
                            <img id="prevBS" class="photo-preview" src="">
                            <i data-lucide="camera" style="width:28px;height:28px;color:#dc2626;margin-bottom:6px"></i>
                            <strong>Click to upload your passport photo</strong>
                            <p style="color:#dc2626">Required · JPG, PNG or WebP · Max 2 MB</p>
                        </div>
                        <div class="field-note">After choosing a photo, drag and zoom to select the square crop used on your application.</div>
                        <div style="font-size:11px;color:#dc2626;margin-top:4px;font-weight:600"><i data-lucide="alert-circle" style="width:12px;height:12px"></i> A photo is mandatory for all Big Six applications per SEKU electoral rules.</div>
                    </div>

                    <button type="submit" name="apply" class="submit-btn" id="bsSubmitBtn">
                        <i data-lucide="send"></i> Submit Big Six Application
                    </button>
                </form>
            </div>
        </div>
        </div><!-- /bigsix-form-area -->

        <!-- My Big Six applications: always visible, like the delegate list -->
        <div class="card" style="margin-top:20px">
                <div class="card-hdr"><i data-lucide="clipboard-list"></i><h2>My Big Six Applications</h2></div>
                <?php $myBSApps = array_filter($myApps, fn($a) => $a['position_type']==='Big Six' && (int)$a['election_id'] === $electionId); ?>
                <?php if (empty($myBSApps)): ?>
                <div class="empty-state"><i data-lucide="inbox"></i><h3>No Big Six applications yet</h3><p style="font-size:12px;margin-top:4px">Select a seat above to apply.</p></div>
                <?php else: ?>
                <?php foreach ($myBSApps as $app): ?>
                <div class="app-item">
                    <div class="app-photo">
                        <?php if (!empty($app['passport_photo'])): ?>
                        <img src="<?= htmlspecialchars($app['passport_photo'], ENT_QUOTES) ?>" alt="Application photo">
                        <?php else: ?><?= htmlspecialchars($initials) ?><?php endif; ?>
                    </div>
                    <div class="app-detail">
                        <div class="app-name"><?= htmlspecialchars($app['position_name']) ?></div>
                        <div class="app-meta">Big Six · Applied <?= date('M j, Y', strtotime($app['applied_at'])) ?></div>
                        <?php if (!empty($app['vice_chair_name'])): ?>
                        <div class="app-vc"><i data-lucide="users"></i>Vice Chair: <?= htmlspecialchars($app['vice_chair_name']) ?> (<?= htmlspecialchars($app['vice_chair_admission'] ?? '') ?>)</div>
                        <?php endif; ?>
                        <?php if ($app['rejection_reason']): ?>
                        <div class="app-meta" style="color:#dc2626;margin-top:2px">Reason: <?= htmlspecialchars($app['rejection_reason']) ?></div>
                        <?php endif; ?>
                    </div>
                    <span class="app-status status-<?= $app['application_status'] ?>"><?= $app['application_status'] ?></span>
                </div>
                <?php if (!$votingStarted && (int)$app['election_id'] === $electionId && in_array($app['application_status'], ['Pending','Approved'], true)): ?>
                <details class="application-edit">
                    <summary>Update memorandum or photo (optional)</summary>
                    <form method="POST" enctype="multipart/form-data" class="application-edit-form"
                          onsubmit="return confirmCandidateUpdate(this)">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($candidateCsrfToken, ENT_QUOTES) ?>">
                        <input type="hidden" name="candidate_id" value="<?= (int)$app['candidate_id'] ?>">
                        <input type="hidden" name="update_candidate_application" value="1">
                        <label class="edit-toggle">
                            <input type="checkbox" name="update_statement" value="1" data-enable-field="campaign_statement">
                            Update campaign memorandum
                        </label>
                        <textarea name="campaign_statement" class="form-control" maxlength="500" disabled
                                  oninput="updateCount(this,'editCntBS<?= (int)$app['candidate_id'] ?>')"><?= htmlspecialchars($app['campaign_statement'] ?? '') ?></textarea>
                        <div class="char-count"><span id="editCntBS<?= (int)$app['candidate_id'] ?>"><?= mb_strlen($app['campaign_statement'] ?? '') ?></span>/500</div>
                        <label class="edit-toggle">
                            <input type="checkbox" name="update_photo" value="1" data-enable-field="passport_photo">
                            Replace application photo
                        </label>
                        <div class="photo-upload is-disabled">
                            <input type="file" name="passport_photo" class="candidate-photo-input" data-preview-id="editPhotoBS<?= (int)$app['candidate_id'] ?>"
                                   accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" disabled>
                            <img id="editPhotoBS<?= (int)$app['candidate_id'] ?>" class="photo-preview"
                                 <?= !empty($app['passport_photo']) ? 'src="' . htmlspecialchars($app['passport_photo'], ENT_QUOTES) . '" style="display:block"' : '' ?>
                                 alt="Current application photo">
                            <i data-lucide="camera" style="width:24px;height:24px;color:#9ca3af;margin-bottom:6px"></i>
                            <strong>Choose and crop a replacement photo</strong>
                            <p>Leave unchecked to keep your current photo.</p>
                        </div>
                        <button type="submit" class="application-edit-submit">Save application updates</button>
                    </form>
                </details>
                <?php elseif ($votingStarted && (int)$app['election_id'] === $electionId && in_array($app['application_status'], ['Pending','Approved'], true)): ?>
                <div class="field-note" style="margin:-2px 0 12px">Memorandum and photo updates close when voting starts.</div>
                <?php endif; ?>
                <?php endforeach; ?>
                <?php endif; ?>
        </div>

    </div><!-- /panel-bigsix -->

    <?php endif; ?>

</div><!-- /main -->

<dialog id="photoCropDialog" class="crop-dialog" aria-labelledby="photoCropTitle">
    <div class="crop-dialog-inner">
        <h2 id="photoCropTitle">Adjust your photo</h2>
        <p>Drag the image to position it and use the zoom control. The square frame is the photo that will be saved.</p>
        <div class="crop-canvas-wrap">
            <canvas id="photoCropCanvas" width="480" height="480" aria-label="Photo crop area"></canvas>
        </div>
        <div class="crop-controls">
            <label for="photoCropZoom">Zoom</label>
            <input id="photoCropZoom" type="range" min="1" max="3" step="0.01" value="1">
        </div>
        <div id="photoCropError" class="crop-error" role="status" aria-live="polite"></div>
        <div class="crop-actions">
            <button type="button" id="photoCropCancel">Cancel</button>
            <button type="button" id="photoCropApply" class="crop-apply">Use this crop</button>
        </div>
    </div>
</dialog>

<script>
lucide.createIcons();

function doLogout() {
    fetch('auth.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=logout'})
        .then(()=>{ window.location.href='login.php'; });
}

// Tab switching
function switchTab(tab) {
    document.getElementById('panel-delegate').style.display = tab==='delegate'?'':'none';
    document.getElementById('panel-bigsix').style.display   = tab==='bigsix'?'':'none';
    document.getElementById('tab-delegate').classList.toggle('active', tab==='delegate');
    document.getElementById('tab-bigsix').classList.toggle('active',   tab==='bigsix');
    lucide.createIcons();
}

// Big Six seat rules for JS (for dynamic UI)
const SEAT_RULES = <?= json_encode(array_combine(
    array_column($bigSixPositions, 'position_id'),
    array_map(function($bs) use ($bigSixRules) {
        $name = $bs['position_name'];
        $rule = $bigSixRules[$name] ?? [];
        return [
            'name'          => $name,
            'needs_vice_chair' => !empty($rule['needs_vice_chair']),
            'nationality'   => $rule['nationality'] ?? null,
            'gender_required'=> $rule['gender_required'] ?? null,
            'disability_req'=> !empty($rule['disability_req']),
        ];
    }, $bigSixPositions)
), JSON_UNESCAPED_UNICODE) ?>;

// ── Offensive word list (client-side mirror of server list) ──────────────────
const OFFENSIVE_WORDS = [
    'fuck','shit','bitch','bastard','asshole','cunt','dick','pussy','cock',
    'whore','slut','nigger','nigga','faggot','retard','kike','spic','chink',
    'kill you','i will kill','we will burn','destroy you','you will die',
    "you must die","i'll kill","gonna kill",
    'kabila adui','natakuua','tutachoma','tutawamaliza','tutawadhibiti','hatutawacha',
    'go to hell','go die','you are trash','you are garbage','stupid idiot',
];

function checkOffensiveClientSide(text) {
    const lower = text.toLowerCase();
    return OFFENSIVE_WORDS.filter(w => lower.includes(w.toLowerCase()));
}

function checkContentBeforeSubmit(textareaId) {
    const ta = document.getElementById(textareaId);
    if (!ta || !ta.value.trim()) return true;
    const found = checkOffensiveClientSide(ta.value);
    if (found.length > 0) {
        alert('⚠️ Submission Rejected\n\nYour campaign statement contains inappropriate or offensive language.\n\nThe SEKU Electoral Commission requires all candidates to use respectful, constructive language. Please revise your statement and resubmit.');
        ta.focus();
        ta.style.borderColor = '#dc2626';
        return false;
    }
    return true;
}

function confirmCandidateSubmission(form, textareaId) {
    if (!checkContentBeforeSubmit(textareaId)) return false;
    const photo = form.querySelector('.candidate-photo-input');
    if (photo?.files.length && photo.dataset.cropReady !== 'true') {
        alert('Finish cropping the selected photo before submitting.');
        return false;
    }
    const position = form.dataset.positionName || document.getElementById('bs_position_display')?.value || 'this position';
    return confirm(`Are you sure you are ready to run for ${position} and, if elected, take on its responsibilities? Your application will be submitted now.`);
}

function confirmCandidateUpdate(form) {
    const statementChoice = form.querySelector('[name="update_statement"]');
    const photoChoice = form.querySelector('[name="update_photo"]');
    const statement = form.querySelector('[name="campaign_statement"]');
    const photo = form.querySelector('[name="passport_photo"]');
    if (!statementChoice?.checked && !photoChoice?.checked) {
        alert('Choose the memorandum or photo you want to update.');
        return false;
    }
    if (statementChoice?.checked) {
        if (statement.value.length > 500) {
            alert('Campaign memorandum must be 500 characters or less.');
            statement.focus();
            return false;
        }
        if (checkOffensiveClientSide(statement.value).length) {
            alert('Please revise the memorandum to remove inappropriate or offensive language.');
            statement.focus();
            return false;
        }
    }
    if (photoChoice?.checked && !photo.files.length) {
        alert('Choose and crop the replacement photo before saving.');
        photo.focus();
        return false;
    }
    if (photoChoice?.checked && photo.dataset.cropReady !== 'true') {
        alert('Finish cropping the replacement photo before saving.');
        return false;
    }
    return confirm('Save these changes to your application? Your application status will not change.');
}

document.addEventListener('change', event => {
    const checkbox = event.target.closest('[data-enable-field]');
    if (!checkbox) return;
    const fieldName = checkbox.dataset.enableField;
    const form = checkbox.closest('form');
    const field = form?.querySelector(`[name="${fieldName}"]`);
    if (!field) return;
    field.disabled = !checkbox.checked;
    if (fieldName === 'passport_photo') {
        field.required = checkbox.checked;
        field.closest('.photo-upload')?.classList.toggle('is-disabled', !checkbox.checked);
    }
});

// ── Seat click handler (data-attribute approach to avoid HTML quoting bugs) ──
let selectedSeatId = null;

function handleSeatClick(el) {
    const posId   = parseInt(el.dataset.posid, 10);
    const posName = el.dataset.posname;
    selectSeat(posId, posName);
}

function selectSeat(posId, posName) {
    // Deselect previous
    if (selectedSeatId) {
        const prev = document.getElementById('seatcard-'+selectedSeatId);
        if (prev) prev.classList.remove('seat-selected');
    }
    selectedSeatId = posId;
    const card = document.getElementById('seatcard-'+posId);
    if (card) card.classList.add('seat-selected');

    // Show form area
    const formArea = document.getElementById('bigsix-form-area');
    formArea.style.display = '';
    formArea.scrollIntoView({behavior:'smooth', block:'start'});

    // Set form values
    document.getElementById('bs_position_id').value    = posId;
    document.getElementById('bs_position_display').value = posName;
    document.getElementById('bs-form-title').textContent = 'Apply: ' + posName;

    const rule = SEAT_RULES[posId] || {};

    // Show/hide requirement callouts
    document.getElementById('req-kenyan').style.display     = rule.nationality    ? '' : 'none';
    document.getElementById('req-female').style.display     = rule.gender_required? '' : 'none';
    document.getElementById('req-disability').style.display  = rule.disability_req ? '' : 'none';
    document.getElementById('req-vicechair').style.display   = rule.needs_vice_chair? '' : 'none';

    // Show/hide vice chair field
    document.getElementById('vc-field-group').style.display = rule.needs_vice_chair? '' : 'none';
    if (!rule.needs_vice_chair) {
        document.getElementById('vc_admission_input').value = '';
        document.getElementById('vc-result-box').innerHTML = '';
    }

    lucide.createIcons();
}

function clearVCResult() {
    document.getElementById('vc-result-box').innerHTML = '';
}

function checkViceChair() {
    const vcAdm = document.getElementById('vc_admission_input').value.trim().toUpperCase();
    const box   = document.getElementById('vc-result-box');
    if (!vcAdm) { box.innerHTML = '<div class="vc-result vc-fail"><div class="vc-result-row"><i data-lucide="alert-circle"></i>Please enter an admission number first.</div></div>'; lucide.createIcons(); return; }

    box.innerHTML = '<div class="vc-result vc-info"><div class="vc-result-row"><i data-lucide="loader"></i>Checking eligibility…</div></div>';
    lucide.createIcons();

    fetch('candidate-vc-check.php?adm='+encodeURIComponent(vcAdm)+'&chair_gender='+encodeURIComponent(<?= json_encode($student['gender']) ?>))
        .then(r=>r.json())
        .then(data=>{
            if (data.eligible) {
                box.innerHTML = '<div class="vc-result vc-ok">'
                    + '<div class="vc-result-row"><i data-lucide="check-circle"></i><strong>'+data.vc_name+'</strong> is eligible as Vice Chairperson.</div>'
                    + '<div class="vc-result-row"><i data-lucide="user"></i>Gender: '+data.vc_gender+' — Opposite gender requirement met.</div>'
                    + '<div class="vc-result-row"><i data-lucide="bar-chart-3"></i>Cumulative average: '+Number(data.vc_average_percent).toFixed(2)+'% ('+data.vc_average_grade+')</div>'
                    + (data.vc_average_uses_midpoints ? '<div class="vc-result-row"><i data-lucide="info"></i>Includes estimated marks for letter-only results.</div>' : '')
                    + (data.vc_average_uses_synthetic_demo ? '<div class="vc-result-row"><i data-lucide="triangle-alert"></i>Includes synthetic demonstration marks; do not use for a real election.</div>' : '')
                    + '</div>';
            } else {
                let rows = data.errors.map(e=>'<div class="vc-result-row"><i data-lucide="x-circle"></i>'+e+'</div>').join('');
                box.innerHTML = '<div class="vc-result vc-fail">'+rows+'</div>';
            }
            lucide.createIcons();
        })
        .catch(()=>{
            box.innerHTML = '<div class="vc-result vc-fail"><div class="vc-result-row"><i data-lucide="alert-circle"></i>Unable to check. Please try again.</div></div>';
            lucide.createIcons();
        });
}

function updateCount(el, cntId) {
    const len = el.value.length;
    document.getElementById(cntId).textContent = len;
    if (len > 500) el.value = el.value.substring(0, 500);

    // Live offensive content warning
    const warnId = cntId + '_offwarn';
    let warnEl = document.getElementById(warnId);
    const found = checkOffensiveClientSide(el.value);
    if (found.length > 0) {
        el.style.borderColor = '#dc2626';
        if (!warnEl) {
            warnEl = document.createElement('div');
            warnEl.id = warnId;
            warnEl.style.cssText = 'color:#dc2626;font-size:11px;margin-top:5px;font-weight:600;display:flex;align-items:center;gap:5px';
            el.closest('.form-group').appendChild(warnEl);
        }
        warnEl.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Offensive content detected — your statement will be rejected on submission.';
    } else {
        el.style.borderColor = '';
        if (warnEl) warnEl.remove();
    }
}

</script>
<script src="candidate-photo-cropper.js"></script>
</body>
</html>
