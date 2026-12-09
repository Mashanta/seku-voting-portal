<?php
// SEKU Voting Portal - Configuration
// Created: 2026-04-04

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Database Configuration (env vars override defaults so the same code runs
// on XAMPP/WAMP locally and on Replit without any source changes)
define('DB_HOST', getenv('SEKU_DB_HOST') ?: 'localhost');
define('DB_USER', getenv('SEKU_DB_USER') ?: 'root');
define('DB_PASS', getenv('SEKU_DB_PASS') !== false ? getenv('SEKU_DB_PASS') : '');
define('DB_NAME', getenv('SEKU_DB_NAME') ?: 'seku_voting');
define('DB_PORT', (int)(getenv('SEKU_DB_PORT') ?: 3306));
define('DB_SOCKET', getenv('SEKU_DB_SOCKET') ?: '');

// Email Configuration (PHPMailer). Credentials belong in Replit Secrets.
define('SMTP_HOST', getenv('SMTP_HOST') ?: 'smtp.gmail.com');
define('SMTP_PORT', (int)(getenv('SMTP_PORT') ?: 587));
define('SMTP_USER', getenv('SMTP_USER') ?: '');
define('SMTP_PASS', getenv('SMTP_PASS') ?: '');
define('SMTP_FROM', getenv('SMTP_FROM') ?: SMTP_USER);
define('SMTP_FROM_NAME', getenv('SMTP_FROM_NAME') ?: 'SEKU Voting Portal');

// Application Settings
define('APP_NAME', 'SEKU Voting Portal');
define('APP_URL', rtrim(getenv('APP_URL') ?: 'http://localhost/seku-voting', '/'));
define('VERIFICATION_EXPIRY_HOURS', 24);
define('SESSION_LIFETIME_HOURS', 2);
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOGIN_LOCKOUT_MINUTES', 15);

// Security
define('PASSWORD_MIN_LENGTH', 6);
define('HASH_COST', 12);

// Create database connection
function getDBConnection() {
    static $pdo = null;

    if ($pdo === null) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log("Database connection failed: " . $e->getMessage());
            throw new Exception("Database connection failed. Please try again later.");
        }
    }

    return $pdo;
}

// Helper function to send JSON response
function jsonResponse($success, $message, $data = null) {
    header('Content-Type: application/json');
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ]);
    exit;
}

// Helper function to sanitize input
function sanitize($input) {
    return htmlspecialchars(strip_tags(trim($input)), ENT_QUOTES, 'UTF-8');
}

// Validate admission number format
define('ADMISSION_PATTERN', '/^[A-Za-z]\d{3}\/\d{4}\/\d{4}$/');
function validateAdmissionNumber($admission) {
    return preg_match(ADMISSION_PATTERN, $admission);
}

// Validate SEKU email
function validateSEKUEmail($email) {
    return preg_match('/^[a-zA-Z0-9._%+-]+@students\.seku\.ac\.ke$/', $email);
}

// Check if names match email
function validateNamesMatchEmail($firstName, $lastName, $email) {
    $localPart = strtolower(explode('@', $email)[0]);
    $first = strtolower($firstName);
    $last = strtolower($lastName);

    return (strpos($localPart, $first) !== false && strpos($localPart, $last) !== false);
}

// Generate secure token
function generateToken($length = 32) {
    return bin2hex(random_bytes($length / 2));
}

// Log activity
function logActivity($userId, $action, $description = '') {
    try {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare("
            INSERT INTO activity_logs (user_id, action, description, ip_address, user_agent)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $userId,
            $action,
            $description,
            $_SERVER['REMOTE_ADDR'] ?? null,
            $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
    } catch (Exception $e) {
        error_log("Failed to log activity: " . $e->getMessage());
    }
}