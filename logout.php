<?php
session_start();

// Clear all session variables
$_SESSION = array();

// Delete session cookie with proper parameters
if (isset($_COOKIE[session_name()])) {
    setcookie(session_name(), '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => false,  // Set to true in production with HTTPS
        'httponly' => true,
        'samesite' => 'Strict'
    ]);
}

// Destroy session
session_destroy();

// Redirect to login
header('Location: login.php');
exit;
?>