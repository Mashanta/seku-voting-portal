<?php
session_start();

// Keep authenticated roles on their own portal.
if (!empty($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    header('Location: vote-cast.php'); exit;
}
if (!empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true) {
    header('Location: admin-dashboard.php'); exit;
}

// Chief Registrar sign-in.
// The account works without extra setup. ADMIN_USERNAME and ADMIN_PASSWORD in
// the hosting environment override it. The built-in password is kept only as a
// bcrypt hash, so the plain value is not stored in this file.
const BUILTIN_ADMIN_USERNAME      = 'seku_registrar@seku.ac.ke';
const BUILTIN_ADMIN_PASSWORD_HASH = '$2y$12$QkyYhFqdhbJf.auex4LBm.vWcbXBlj/lhymxYLUeNUCv3sda.PgHm';

// Trim the environment values: spaces copied into a hosting secret are a common
// reason a correct password is rejected.
$envUsername    = trim((string)(getenv('ADMIN_USERNAME') ?: ''));
$envPassword    = trim((string)(getenv('ADMIN_PASSWORD') ?: ''));
$admin_username = $envUsername !== '' ? $envUsername : BUILTIN_ADMIN_USERNAME;
$envPasswordSet = $envPassword !== '';

$loginCsrf = $_SESSION['admin_login_csrf'] ?? '';
if ($loginCsrf === '') {
    $loginCsrf = bin2hex(random_bytes(32));
    $_SESSION['admin_login_csrf'] = $loginCsrf;
}

// Official SEKU banner (crest, university name and motto).
$bannerFile = 'assets/seku-banner.jpg';
foreach (['assets/seku-banner.jpg', 'assets/seku-banner.JPG', 'assets/seku-banner.png',
          'seku-banner.jpg', 'seku-banner.JPG', 'seku-banner.png'] as $bannerCandidate) {
    if (file_exists(__DIR__ . '/' . $bannerCandidate)) { $bannerFile = $bannerCandidate; break; }
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $uname = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
    $upass = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    if (!hash_equals($loginCsrf, (string)($_POST['csrf_token'] ?? ''))) {
        $error = 'Your sign-in session expired. Refresh the page and try again.';
    } elseif (
        strcasecmp($admin_username, $uname) === 0
        && ($envPasswordSet
            ? hash_equals($envPassword, trim($upass))
            : password_verify($upass, BUILTIN_ADMIN_PASSWORD_HASH))
    ) {
        session_regenerate_id(true);
        $_SESSION = [];
        $_SESSION['admin_logged_in']  = true;
        $_SESSION['admin_login_time'] = time();
        $_SESSION['admin_username']   = $admin_username;
        header('Location: admin-dashboard.php'); exit;
    } else {
        $error = 'Invalid username or password. The username is not case sensitive; the password is.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Chief Registrar Sign In — SEKU Voting Portal</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
        *{margin:0;padding:0;box-sizing:border-box;font-family:'Inter',sans-serif}
        body{min-height:100vh;background:radial-gradient(ellipse at 12% 12%,#244c70 0,transparent 38%),linear-gradient(135deg,#071827,#0b2a4a 62%,#102f4e);display:flex;align-items:center;justify-content:center;padding:28px}
        .login-layout{width:min(100%,920px);min-height:590px;display:grid;grid-template-columns:.92fr 1.08fr;background:#fff;border-radius:22px;overflow:hidden;box-shadow:0 32px 100px rgba(0,0,0,.38);border:1px solid rgba(255,255,255,.2)}
        .brand-panel{position:relative;isolation:isolate;overflow:hidden;padding:48px 42px;background:linear-gradient(155deg,#0b2a4a 0%,#103d65 55%,#08223b 100%);color:#fff;display:flex;flex-direction:column;justify-content:space-between}
        .brand-panel:before,.brand-panel:after{content:'';position:absolute;z-index:-1;border:1px solid rgba(244,180,0,.17);border-radius:50%;pointer-events:none}
        .brand-panel:before{width:390px;height:390px;right:-220px;top:80px;box-shadow:0 0 0 28px rgba(244,180,0,.035),0 0 0 58px rgba(244,180,0,.025)}
        .brand-panel:after{width:250px;height:250px;left:-155px;bottom:-125px;background:rgba(255,255,255,.025)}
        .brand-banner{display:inline-block;align-self:flex-start;max-width:100%;background:#fff;border-radius:13px;padding:10px 13px;box-shadow:0 12px 30px rgba(0,0,0,.3)}
        .brand-banner img{display:block;width:100%;max-width:300px;height:auto}
        .brand-copy{margin-top:58px}
        .brand-eyebrow{font-size:10px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#f4c64d;margin-bottom:15px}
        .brand-title{font-family:Georgia,serif;font-size:35px;font-weight:500;line-height:1.16;letter-spacing:-.5px;margin-bottom:14px}
        .brand-title em{color:#f4c64d;font-style:normal}
        .brand-description{max-width:310px;color:#c3d0dc;font-size:13px;line-height:1.8}
        .brand-footer{display:flex;align-items:center;gap:9px;padding-top:18px;border-top:1px solid rgba(255,255,255,.13);font-size:10px;font-weight:600;color:#b5c4d2;letter-spacing:.5px;text-transform:uppercase}
        .brand-footer i{width:15px;height:15px;color:#f4b400}
        .card{padding:54px 52px 38px;display:flex;flex-direction:column;justify-content:center;position:relative}
        .logo-wrap{margin-bottom:27px}
        .logo-box{width:43px;height:43px;background:linear-gradient(145deg,#0b2a4a,#1a4e8a);border-radius:13px;display:flex;align-items:center;justify-content:center;margin-bottom:22px;box-shadow:0 7px 18px rgba(11,42,74,.2)}
        .logo-box i{color:#f4c64d;width:21px;height:21px}
        .logo-title{font-family:Georgia,serif;font-size:29px;font-weight:600;color:#102c48;letter-spacing:-.4px;margin-bottom:5px}
        .logo-sub{font-size:12px;color:#6c7a89}
        .admin-badge{display:inline-flex;align-items:center;gap:6px;background:#f7f1df;color:#7d5a06;padding:6px 10px;border-radius:6px;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:1px;margin-top:15px}
        .security-notice{background:#f5f8fb;border:1px solid #e2eaf1;border-radius:9px;padding:11px 13px;margin-bottom:24px;display:flex;align-items:flex-start;gap:9px;font-size:11px;line-height:1.6;color:#526579}
        .security-notice i{color:#c18c12;width:14px;height:14px;flex-shrink:0;margin-top:1px}
        .error-box{background:#fff1f0;border:1px solid #ffd1cc;border-radius:8px;padding:11px 13px;margin-bottom:18px;font-size:12px;color:#a42820;display:flex;align-items:center;gap:8px}
        .error-box i{width:14px;height:14px;flex-shrink:0}
        .form-group{margin-bottom:17px}
        .form-group label{display:block;font-size:11px;font-weight:700;color:#374151;margin-bottom:7px;letter-spacing:.2px}
        .input-wrap{position:relative}
        .input-icon{position:absolute;left:13px;top:50%;transform:translateY(-50%);width:15px;height:15px;color:#8c9bab;pointer-events:none}
        .form-control{width:100%;padding:12px 42px 12px 39px;border:1px solid #d6dee6;border-radius:8px;font-size:13px;background:#fbfcfd;transition:.2s;color:#14283c}
        .form-control:focus{outline:none;border-color:#1a4e8a;background:#fff;box-shadow:0 0 0 3px rgba(26,78,138,.1)}
        .form-control::placeholder{color:#a3adb8}
        .toggle-pass{position:absolute;right:11px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:#8c9bab;padding:5px;display:flex;align-items:center;transition:.2s}
        .toggle-pass:hover{color:#0b2a4a}
        .toggle-pass i{width:15px;height:15px}
        .submit-btn{width:100%;padding:13px;background:linear-gradient(135deg,#0b2a4a,#164875);color:#f8d36a;border:none;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;transition:.2s;display:flex;align-items:center;justify-content:center;gap:8px;letter-spacing:.35px;margin-top:5px}
        .submit-btn:hover{transform:translateY(-1px);box-shadow:0 7px 18px rgba(11,42,74,.24)}
        .submit-btn:focus-visible,.student-link a:focus-visible,.toggle-pass:focus-visible{outline:3px solid #e9bd46;outline-offset:3px}
        .submit-btn i{width:16px;height:16px}
        .student-link{margin-top:21px;padding-top:16px;border-top:1px solid #e8edf1;text-align:center}
        .student-link a{display:inline-flex;align-items:center;justify-content:center;gap:7px;color:#526579;text-decoration:none;font-size:11px;font-weight:600}
        .student-link a:hover{color:#0b2a4a}
        .student-link i{width:14px;height:14px}
        @media(max-width:720px){body{padding:14px}.login-layout{grid-template-columns:1fr;max-width:480px;min-height:0;border-radius:17px}.brand-panel{padding:24px 27px 22px;min-height:188px}.brand-copy{margin-top:20px}.brand-title{font-size:25px;margin-bottom:7px}.brand-description{font-size:11px;line-height:1.55}.brand-banner{padding:9px 11px}.brand-banner img{max-width:235px}.brand-footer{display:none}.card{padding:31px 27px 26px}.logo-wrap{margin-bottom:21px}.logo-box{display:none}.logo-title{font-size:25px}.admin-badge{margin-top:11px}}
        @media(max-width:380px){.brand-panel{padding:20px}.card{padding:27px 20px 22px}}
    </style>
</head>
<body>
    <main class="login-layout">
      <aside class="brand-panel" aria-label="SEKU Electoral Commission">
        <div class="brand-banner">
            <img src="<?= htmlspecialchars($bannerFile) ?>" alt="South Eastern Kenya University — Arid to Green, Transforming Lives">
        </div>
        <div class="brand-copy">
            <div class="brand-eyebrow">SEKU · Electoral Commission</div>
            <h1 class="brand-title">Stewarding a fair<br><em>student election.</em></h1>
            <p class="brand-description">A secure workspace for administering candidate applications, voting sessions, and official results.</p>
        </div>
        <div class="brand-footer"><i data-lucide="shield-check"></i> Secure Chief Registrar access</div>
      </aside>
      <section class="card" aria-labelledby="adminTitle">
        <div class="logo-wrap">
            <div class="logo-box">
                <i data-lucide="shield-check"></i>
            </div>
            <h2 class="logo-title" id="adminTitle">Chief Registrar sign in</h2>
            <div class="logo-sub">SEKU Voting System Administration</div>
            <div class="admin-badge"><i data-lucide="lock" style="width:10px;height:10px"></i> Restricted Access</div>
        </div>

        <div class="security-notice">
            <i data-lucide="shield-alert"></i>
            This portal is for the Chief Registrar. Once signed in, your session stays within the election administration portal.
        </div>

        <?php if ($error): ?>
        <div class="error-box">
            <i data-lucide="alert-circle"></i>
            <?= htmlspecialchars($error) ?>
        </div>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($loginCsrf, ENT_QUOTES) ?>">
            <div class="form-group">
                <label for="username">Admin Username</label>
                <div class="input-wrap">
                    <i data-lucide="user-cog" class="input-icon"></i>
                    <input type="text" id="username" name="username" class="form-control"
                           placeholder="Enter admin username" required autofocus autocomplete="off"
                            value="<?= htmlspecialchars($_POST['username'] ?? '', ENT_QUOTES) ?>">
                </div>
            </div>
            <div class="form-group">
                <label for="password">Admin Password</label>
                <div class="input-wrap">
                    <i data-lucide="key-round" class="input-icon"></i>
                    <input type="password" id="password" name="password" class="form-control"
                            placeholder="Enter admin password" required autocomplete="current-password">
                    <button type="button" class="toggle-pass" onclick="togglePass()">
                        <i data-lucide="eye" id="eyeIcon"></i>
                    </button>
                </div>
            </div>
            <button type="submit" class="submit-btn">
                <i data-lucide="shield-check"></i> Sign in as Chief Registrar
            </button>
        </form>
        <div class="student-link"><a href="login.php"><i data-lucide="graduation-cap"></i> Student sign-in</a></div>
      </section>
    </main>

    <script>
        lucide.createIcons();
        function togglePass() {
            const input = document.getElementById('password');
            const icon  = document.getElementById('eyeIcon');
            if (input.type === 'password') {
                input.type = 'text';
                icon.setAttribute('data-lucide', 'eye-off');
            } else {
                input.type = 'password';
                icon.setAttribute('data-lucide', 'eye');
            }
            lucide.createIcons();
        }
    </script>
</body>
</html>
