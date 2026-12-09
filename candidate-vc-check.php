<?php
/**
 * AJAX endpoint: validate a potential Vice Chairperson
 * GET params: adm (admission number), chair_gender (Male|Female)
 * Also checks: different tribe/ethnicity from chair
 */
if (session_status() === PHP_SESSION_NONE) session_start();

header('Content-Type: application/json');

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    echo json_encode(['eligible'=>false,'errors'=>['Not authenticated.']]);
    exit;
}

require_once 'db.php';
$db = getDB();

$vcAdm       = strtoupper(trim($_GET['adm'] ?? ''));
$chairGender = trim($_GET['chair_gender'] ?? '');

if (empty($vcAdm) || empty($chairGender)) {
    echo json_encode(['eligible'=>false,'errors'=>['Missing parameters.']]);
    exit;
}

// Prevent applying as your own vice chair
$myAdmission = strtoupper(trim($_SESSION['admission_number'] ?? ''));
if ($vcAdm === $myAdmission) {
    echo json_encode(['eligible'=>false,'errors'=>['You cannot appoint yourself as Vice Chairperson.']]);
    exit;
}

// Load chair's tribe from session user
$chairStmt = $db->prepare("SELECT tribe FROM students WHERE student_id = ? LIMIT 1");
$chairStmt->execute([(int)$_SESSION['user_id']]);
$chairRow  = $chairStmt->fetch();
$chairTribe = strtolower(trim($chairRow['tribe'] ?? ''));

$stmt = $db->prepare("
    SELECT s.*, sc.school_code
    FROM students s
    JOIN schools sc ON s.school_id = sc.school_id
    WHERE s.admission_number = ? LIMIT 1
");
$stmt->execute([$vcAdm]);
$vc = $stmt->fetch();

if (!$vc) {
    echo json_encode(['eligible'=>false,'errors'=>["Admission number '$vcAdm' was not found in the student database."],'vc_name'=>'','vc_gender'=>'','vc_tribe'=>'']);
    exit;
}

$errors = [];
$vcIsEngOrLaw = in_array($vc['school_code'], ['ENG','LAW']);
$vcFinalYear  = $vcIsEngOrLaw ? 5 : 4;

if ((int)$vc['year_of_study'] < 2)             { $errors[] = 'Vice Chair must not be a first-year student (currently Year '.$vc['year_of_study'].').'; }
if ((int)$vc['year_of_study'] >= $vcFinalYear)  { $errors[] = 'Vice Chair must not be a final-year student (currently Year '.$vc['year_of_study'].', final year is Year '.$vcFinalYear.').'; }
$vcAverage = getStudentAcademicAverage($db, (int)$vc['student_id']);
$averageFailure = getAcademicAverageEligibilityMessage($vcAverage, 'Vice Chair cumulative average');
if ($averageFailure !== null)                   { $errors[] = $averageFailure; }
if ($vc['fee_status'] !== 'Cleared')             { $errors[] = 'Vice Chair fees must be fully cleared. Current status: '.$vc['fee_status'].'.'; }

$sus = $db->prepare("SELECT id FROM student_suspensions WHERE admission_number=? AND lifted_at IS NULL LIMIT 1");
$sus->execute([$vcAdm]);
if ($sus->fetch()) { $errors[] = 'Vice Chair is under an active disciplinary suspension.'; }

$requiredVCGender = (strtolower($chairGender) === 'male') ? 'Female' : 'Male';
if (strtolower($vc['gender']) !== strtolower($requiredVCGender)) {
    $errors[] = 'Vice Chairperson must be '.$requiredVCGender.' (opposite gender to the Chairperson). Found: '.$vc['gender'].'.';
}

// ── ETHNICITY RULE: Chair and Vice Chair must be from different ethnic groups ─
$vcTribe = strtolower(trim($vc['tribe'] ?? ''));
if (!empty($vcTribe) && !empty($chairTribe) && $vcTribe === $chairTribe) {
    $errors[] = 'The Vice Chairperson and Chairperson must be from different ethnic groups. '
              . 'Both are listed as "'.ucfirst($vcTribe).'". '
              . 'Please choose someone from a different ethnic community.';
}

$vcName = $vc['first_name'] . ' ' . $vc['surname'];

$resp = [
    'eligible'  => empty($errors),
    'errors'    => $errors,
    'vc_name'   => $vcName,
    'vc_gender' => $vc['gender'],
    'vc_tribe'  => $vc['tribe'] ?? '',
    'vc_year'   => $vc['year_of_study'],
    'vc_grade'  => $vc['grade'],
    'vc_average_percent' => $vcAverage['average_percent'],
    'vc_average_grade' => $vcAverage['average_grade'],
    'vc_average_uses_midpoints' => $vcAverage['uses_letter_midpoints'],
    'vc_average_uses_synthetic_demo' => $vcAverage['uses_synthetic_demo'],
];

// If eligible, add a tribe note
if (empty($errors) && !empty($vcTribe) && !empty($chairTribe)) {
    $resp['tribe_note'] = 'Ethnicity check passed: '.$vcName.' ('.$vc['tribe'].') is from a different community than you.';
}

echo json_encode($resp);
