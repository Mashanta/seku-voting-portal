<?php
/**
 * SEKU Voting Portal - Authentication API
 * - Looks up students from the official `students` table
 * - Password = admission number (or bcrypt hash if one has been stored)
 * - No self-registration; accounts come from the student registry
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

@ini_set('session.cookie_httponly', 1);
@ini_set('session.use_strict_mode', 1);

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST');
header('Access-Control-Allow-Headers: Content-Type');

// ── Database: use shared db.php (SQLite, auto-initialises) ───────────────────
require_once __DIR__ . '/db.php';

define('MAX_LOGIN_ATTEMPTS', 5);
define('LOCKOUT_SECONDS',    900);   // 15 minutes
define('SESSION_SECONDS',    7200);  // 2 hours


// ── Session-based rate limiting (no DB table required) ───────────────────────
function checkRateLimit(string $key): bool {
    $rl = $_SESSION['_rl'] ?? [];
    $now = time();

    // Purge expired windows
    $rl = array_filter($rl, fn($t) => $now - $t < LOCKOUT_SECONDS);

    if (count($rl) >= MAX_LOGIN_ATTEMPTS) {
        return false; // locked out
    }
    return true;
}

function recordFailedAttempt(): void {
    $_SESSION['_rl'][] = time();
}

function clearRateLimit(): void {
    unset($_SESSION['_rl']);
}

function getRemainingLockout(): int {
    $rl  = $_SESSION['_rl'] ?? [];
    $now = time();
    if (empty($rl)) return 0;
    $oldest = min($rl);
    $remaining = LOCKOUT_SECONDS - ($now - $oldest);
    return max(0, (int) ceil($remaining / 60));
}

// ── Validate admission number format (e.g. G126/0399/2024) ──────────────────
function validFormat(string $adm): bool {
    return (bool) preg_match('/^[A-Z]\d{3,4}\/\d{4}\/\d{4}$/', $adm);
}

// ── Password check ───────────────────────────────────────────────────────────
// Default password = admission number.
// If a bcrypt hash has been stored in password_hash, verify against that instead.
function checkPassword(string $entered, string $admissionNumber, ?string $storedHash): bool {
    if (!empty($storedHash)) {
        // Has a real bcrypt hash stored – verify against it
        return password_verify($entered, $storedHash);
    }
    // Default: password IS the admission number (case-insensitive)
    return strtoupper(trim($entered)) === strtoupper(trim($admissionNumber));
}

// ── Main login handler ───────────────────────────────────────────────────────
function handleLogin(array $post): array {
    $admission = strtoupper(trim($post['admission'] ?? ''));
    $password  = $post['password'] ?? '';

    // Basic input validation
    if ($admission === '' || $password === '') {
        return ['success' => false, 'message' => 'Please enter your admission number and password.'];
    }

    if (!validFormat($admission)) {
        return ['success' => false, 'message' => 'Invalid admission number format. Use e.g. G126/0399/2024.'];
    }

    // Rate limit check
    if (!checkRateLimit($admission)) {
        $mins = getRemainingLockout();
        return ['success' => false, 'message' => "Too many failed attempts. Please try again in {$mins} minute(s) or contact ICT at ict@seku.ac.ke."];
    }

    try {
        $db = getDB();

        // Look up the student in the official registry
        $stmt = $db->prepare("
            SELECT
                st.student_id,
                st.admission_number,
                st.first_name,
                st.surname        AS last_name,
                st.email,
                st.password_hash,
                st.gender,
                st.nationality,
                st.disability,
                st.disability_type,
                st.school_id,
                st.dept_id,
                st.year_of_study,
                st.semester,
                st.grade,
                st.fee_status,
                st.voted,
                sc.school_name,
                sc.school_code,
                dp.dept_name        AS department_name,
                dp.admission_prefix AS department_code
            FROM  students st
            JOIN  schools     sc ON sc.school_id = st.school_id
            JOIN  departments dp ON dp.dept_id   = st.dept_id
            WHERE st.admission_number = ?
            LIMIT 1
        ");
        $stmt->execute([$admission]);
        $student = $stmt->fetch();

        // ── Student not in DB → tell them to contact ICT ─────────────────────
        if (!$student) {
            error_log("Login attempt for unknown admission: $admission");
            return [
                'success' => false,
                'message' => 'Your admission number is not registered in the SEKU Voting Portal. '
                           . 'Please contact the ICT Helpdesk at ict@seku.ac.ke — '
                           . 'you may not yet be verified as an active SEKU student.',
            ];
        }

        // ── Password check ────────────────────────────────────────────────────
        if (!checkPassword($password, $student['admission_number'], $student['password_hash'])) {
            recordFailedAttempt();
            $remaining = MAX_LOGIN_ATTEMPTS - count($_SESSION['_rl'] ?? []);
            $msg = $remaining > 0
                ? "Incorrect password. Your password is your admission number. ({$remaining} attempt(s) left)"
                : "Too many failed attempts. Please try again later or contact ICT at ict@seku.ac.ke.";
            return ['success' => false, 'message' => $msg];
        }

        // ── Success: build session ────────────────────────────────────────────
        clearRateLimit();
        session_regenerate_id(true);

        $_SESSION['logged_in']        = true;
        $_SESSION['user_id']          = $student['student_id'];
        $_SESSION['admission_number'] = $student['admission_number'];
        $_SESSION['first_name']       = $student['first_name'];
        $_SESSION['last_name']        = $student['last_name'];
        $_SESSION['email']            = $student['email'];
        $_SESSION['gender']           = $student['gender'];
        $_SESSION['nationality']      = $student['nationality'];
        $_SESSION['disability']       = $student['disability'];
        $_SESSION['disability_type']  = $student['disability_type'];
        $_SESSION['school_id']        = $student['school_id'];
        $_SESSION['school_name']      = $student['school_name'];
        $_SESSION['school_code']      = $student['school_code'];
        $_SESSION['dept_id']          = $student['dept_id'];
        $_SESSION['department_name']  = $student['department_name'];
        $_SESSION['department_code']  = $student['department_code'];
        $_SESSION['year_of_study']    = $student['year_of_study'];
        $_SESSION['semester']         = $student['semester'];
        $_SESSION['grade']            = $student['grade'];
        $_SESSION['fee_status']       = $student['fee_status'];
        $_SESSION['has_voted']        = (bool) $student['voted'];
        $_SESSION['expires_at']       = time() + SESSION_SECONDS;

        error_log("Login success: $admission");

        return [
            'success' => true,
            'message' => 'Login successful. Welcome, ' . $student['first_name'] . '!',
            'data'    => [
                'first_name'       => $student['first_name'],
                'admission_number' => $student['admission_number'],
                'school'           => $student['school_name'],
                'department'       => $student['department_name'],
            ],
        ];

    } catch (Exception $e) {
        error_log("Login exception: " . $e->getMessage());
        return ['success' => false, 'message' => 'An unexpected error occurred. Please try again or contact ICT at ict@seku.ac.ke.'];
    }
}

// ── Session check ─────────────────────────────────────────────────────────────
function verifySession(): array {
    if (!empty($_SESSION['logged_in']) && !empty($_SESSION['user_id'])) {
        if (isset($_SESSION['expires_at']) && time() > $_SESSION['expires_at']) {
            session_destroy();
            return ['valid' => false, 'message' => 'Session expired. Please log in again.'];
        }
        return [
            'valid' => true,
            'user'  => [
                'id'               => $_SESSION['user_id'],
                'admission_number' => $_SESSION['admission_number'],
                'first_name'       => $_SESSION['first_name'],
                'last_name'        => $_SESSION['last_name'],
                'email'            => $_SESSION['email'],
                'school'           => $_SESSION['school_name'] ?? '',
                'department'       => $_SESSION['department_name'] ?? '',
            ],
        ];
    }
    return ['valid' => false, 'message' => 'Not logged in.'];
}

// ── Router ────────────────────────────────────────────────────────────────────
$action = $_POST['action'] ?? $_GET['action'] ?? '';

switch ($action) {
    case 'login':
        if (!empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Sign out of the administrator portal before using student sign-in.']);
        } elseif (!empty($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
            echo json_encode(['success' => false, 'message' => 'You are already signed in as a student.']);
        } else {
            echo json_encode(handleLogin($_POST));
        }
        break;

    case 'verify_session':
        echo json_encode(verifySession());
        break;

    case 'logout':
        session_destroy();
        echo json_encode(['success' => true, 'message' => 'Logged out successfully.']);
        break;

    case 'register':
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'Self-registration is disabled. Accounts are provisioned from the SEKU student registry. Contact ict@seku.ac.ke for access.',
        ]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid action.']);
}
