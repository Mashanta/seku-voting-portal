<?php
if (session_status() === PHP_SESSION_NONE) session_start();

// After a certificate link asks for login, return to that certificate.
$nextParam = trim((string)($_GET['next'] ?? ''));
$nextUrl = preg_match('#^/?winner-certificate\.php(\?|$)#', $nextParam) ? $nextParam : '';

// Already logged in as admin → go to dashboard
if (!empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true) {
    header('Location: admin-dashboard.php'); exit;
}
// Student sessions never see the administrator login or its credentials.
if (!empty($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    header('Location: ' . ($nextUrl !== '' ? $nextUrl : 'vote-cast.php')); exit;
}

// ── Student login error from auth.php ────────────────────────────────────────
$error = $_GET['error'] ?? '';
$errorMessages = [
    'notfound'        => 'Your admission number was not found. Contact ICT at ict@seku.ac.ke.',
    'not_logged_in'   => 'Please log in to continue.',
    'invalid_session' => 'Your session expired. Please log in again.',
];
$errorText = $errorMessages[$error] ?? ($error ? htmlspecialchars($error) : '');

// Official SEKU banner (crest, university name and motto).
$bannerFile = 'assets/seku-banner.jpg';
foreach (['assets/seku-banner.jpg', 'assets/seku-banner.JPG', 'assets/seku-banner.png',
          'seku-banner.jpg', 'seku-banner.JPG', 'seku-banner.png'] as $bannerCandidate) {
    if (file_exists(__DIR__ . '/' . $bannerCandidate)) { $bannerFile = $bannerCandidate; break; }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<link rel="icon" type="image/svg+xml" href="favicon.svg">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>SEKU Voting Portal — Login</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<script src="https://unpkg.com/lucide@latest"></script>
<style>
*{margin:0;padding:0;box-sizing:border-box;font-family:'Inter',sans-serif}
body{min-height:100vh;display:flex;background:#f0f4f8}

/* ── Left panel ─────────────────────────────────────────────────────────── */
.left{width:42%;background:linear-gradient(160deg,#0b2a4a 0%,#0e3d6e 50%,#0b2a4a 100%);padding:50px 48px;display:flex;flex-direction:column;justify-content:center;position:relative;overflow:hidden}
.left::before{content:'';position:absolute;top:-120px;right:-80px;width:350px;height:350px;border-radius:50%;background:rgba(255,255,255,.04)}
.left::after{content:'';position:absolute;bottom:-100px;left:-60px;width:280px;height:280px;border-radius:50%;background:rgba(255,255,255,.03)}
.uni-banner{background:#fff;border-radius:14px;padding:12px 16px;margin-bottom:38px;max-width:330px;box-shadow:0 10px 30px rgba(0,0,0,.28)}
.uni-banner img{display:block;width:100%;height:auto}
.hero-title{font-size:30px;font-weight:800;color:#fff;line-height:1.2;margin-bottom:14px}
.hero-title em{color:#f4b400;font-style:normal}
.hero-sub{font-size:14px;color:#9fb3c8;line-height:1.7;margin-bottom:40px}
.feature{display:flex;align-items:center;gap:12px;padding:10px 0;color:#cfd8e3;font-size:13px}
.feature-icon-wrap{width:30px;height:30px;border-radius:8px;background:rgba(244,180,0,.15);display:flex;align-items:center;justify-content:center;flex-shrink:0}
.feature-icon-wrap i{color:#f4b400;width:15px;height:15px}

/* ── Right panel ────────────────────────────────────────────────────────── */
.right{flex:1;display:flex;align-items:center;justify-content:center;padding:40px 32px}
.login-card{background:#fff;border-radius:18px;padding:38px 40px;width:100%;max-width:440px;box-shadow:0 20px 60px rgba(11,42,74,.1)}

/* ── Tab switcher ───────────────────────────────────────────────────────── */
.tab-bar{display:flex;background:#f0f4f8;border-radius:10px;padding:4px;margin-bottom:28px;gap:4px}
.tab-btn{flex:1;padding:9px 12px;border:none;border-radius:8px;font-size:13px;font-weight:600;cursor:pointer;background:transparent;color:#6c7a89;display:flex;align-items:center;justify-content:center;gap:6px;transition:.2s}
.tab-btn.active{background:#fff;color:#0b2a4a;box-shadow:0 2px 8px rgba(11,42,74,.12)}
.tab-btn i{width:14px;height:14px}
.tab-panel{display:none}
.tab-panel.active{display:block}

/* ── Admin badge ────────────────────────────────────────────────────────── */
.admin-badge{display:inline-flex;align-items:center;gap:5px;background:#0b2a4a;color:#f4b400;padding:3px 10px;border-radius:20px;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:1px;margin-bottom:4px}
.panel-title{font-size:22px;font-weight:700;color:#0b2a4a;margin-bottom:4px}
.panel-sub{font-size:12px;color:#6c7a89;margin-bottom:20px}

/* ── Info / error banners ───────────────────────────────────────────────── */
.info-banner{display:flex;align-items:flex-start;gap:10px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:9px;padding:11px 14px;margin-bottom:18px;font-size:12px;color:#1e40af}
.info-banner i{width:14px;height:14px;flex-shrink:0;margin-top:1px}
.error-banner{display:flex;align-items:flex-start;gap:10px;background:#fee2e2;border:1px solid #fca5a5;border-radius:9px;padding:11px 14px;margin-bottom:18px;font-size:12px;color:#b91c1c}
.error-banner i{width:14px;height:14px;flex-shrink:0;margin-top:1px}
.warn-banner{display:flex;align-items:flex-start;gap:10px;background:#fffbeb;border:1px solid #fcd34d;border-radius:9px;padding:11px 14px;margin-bottom:18px;font-size:12px;color:#78350f}
.warn-banner i{width:14px;height:14px;flex-shrink:0;margin-top:1px}

/* ── Form controls ──────────────────────────────────────────────────────── */
.form-group{margin-bottom:16px}
.form-group label{display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:6px}
.input-wrap{position:relative}
.input-icon{position:absolute;left:13px;top:50%;transform:translateY(-50%);width:15px;height:15px;color:#9ca3af;pointer-events:none}
.form-control{width:100%;padding:11px 14px 11px 37px;border:1.5px solid #d1d5db;border-radius:9px;font-size:13px;background:#fafafa;transition:.2s;color:#111}
.form-control:focus{outline:none;border-color:#0b2a4a;background:#fff;box-shadow:0 0 0 3px rgba(11,42,74,.08)}
.form-control::placeholder{color:#9ca3af}
.form-hint{font-size:11px;color:#9ca3af;margin-top:4px}

/* Password toggle */
.toggle-pass{position:absolute;right:11px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:#9ca3af;padding:3px;transition:.2s;display:flex;align-items:center}
.toggle-pass:hover{color:#0b2a4a}
.toggle-pass i{width:14px;height:14px}

/* Submit */
.submit-btn{width:100%;padding:12px;border:none;border-radius:9px;font-size:14px;font-weight:600;cursor:pointer;transition:.2s;display:flex;align-items:center;justify-content:center;gap:8px;margin-top:18px}
.submit-btn.student-btn{background:linear-gradient(135deg,#0b2a4a,#1a4e8a);color:#fff}
.submit-btn.admin-btn{background:linear-gradient(135deg,#1e3a5f,#0b2a4a);color:#f4b400;border:1px solid rgba(244,180,0,.3)}
.submit-btn:hover{transform:translateY(-1px);box-shadow:0 5px 16px rgba(11,42,74,.25)}
.submit-btn:disabled{opacity:.6;cursor:not-allowed;transform:none;box-shadow:none}
.submit-btn i{width:15px;height:15px}

/* Spinner */
.spinner{width:15px;height:15px;border:2px solid rgba(255,255,255,.3);border-top-color:#fff;border-radius:50%;animation:spin .7s linear infinite;display:none}
@keyframes spin{to{transform:rotate(360deg)}}

/* Field errors */
.field-error{font-size:11px;color:#dc2626;margin-top:3px;display:none}
.field-error.show{display:block}

.global-error{font-size:12px;padding:9px 12px;background:#fee2e2;border-radius:7px;margin-top:6px;color:#b91c1c;display:none}

.divider{display:flex;align-items:center;gap:10px;text-align:center;color:#9ca3af;font-size:11px;margin:14px 0 10px}
.divider::before,.divider::after{content:'';flex:1;height:1px;background:#e5e7eb}

.help-text{text-align:center;font-size:11px;color:#6c7a89;margin-top:12px}
.help-text a{color:#0b2a4a;font-weight:600;text-decoration:none}
.help-text a:hover{text-decoration:underline}

@media(max-width:768px){
    body{flex-direction:column}
    .left{width:100%;padding:30px 22px;min-height:auto}
    .uni-banner{max-width:300px;margin-bottom:26px}
    .hero-title{font-size:22px}
    .login-card{padding:26px 20px}
    .right{padding:20px 14px}
}
</style>
</head>
<body>

<!-- LEFT -->
<div class="left">
    <div class="uni-banner">
        <img src="<?= htmlspecialchars($bannerFile) ?>" alt="South Eastern Kenya University — Arid to Green, Transforming Lives">
    </div>
    <h2 class="hero-title">Shape the Future of<br><em>SEKU Leadership</em></h2>
    <p class="hero-sub">Log in to participate in elections, apply as a candidate, and view live results.</p>
    <div class="feature"><div class="feature-icon-wrap"><i data-lucide="shield-check"></i></div>Secure, encrypted authentication</div>
    <div class="feature"><div class="feature-icon-wrap"><i data-lucide="building-2"></i></div>Department-specific voting ballot</div>
    <div class="feature"><div class="feature-icon-wrap"><i data-lucide="bar-chart-2"></i></div>Real-time election results</div>
    <div class="feature"><div class="feature-icon-wrap"><i data-lucide="user-check"></i></div>Apply as a delegate or candidate</div>
</div>

<!-- RIGHT -->
<div class="right">
    <div class="login-card">

        <!-- ══ STUDENT PANEL ══ -->
        <div class="tab-panel active" id="panelStudent">
            <div class="panel-title">Welcome Back</div>
            <p class="panel-sub">Sign in using your SEKU student credentials</p>

            <?php if ($errorText): ?>
            <div class="error-banner"><i data-lucide="alert-circle"></i><?= $errorText ?></div>
            <?php else: ?>
            <div class="info-banner">
                <i data-lucide="info"></i>
                Student accounts are provisioned from the SEKU registry. Contact <strong>ict@seku.ac.ke</strong> if you cannot log in.
            </div>
            <?php endif; ?>

            <form id="loginForm" onsubmit="handleStudentLogin(event)">
                <div class="form-group">
                    <label for="admission">Admission Number <span style="color:#ef4444">*</span></label>
                    <div class="input-wrap">
                        <i data-lucide="id-card" class="input-icon"></i>
                        <input type="text" id="admission" name="admission" class="form-control"
                               placeholder="E.g. G126/0399/2024"
                               autocomplete="username" autocapitalize="characters"
                               oninput="this.value=this.value.toUpperCase()" required>
                    </div>
                    <div class="form-hint">Format: PREFIX/NUMBER/YEAR</div>
                    <div class="field-error" id="admissionError"></div>
                </div>

                <div class="form-group">
                    <label for="password">Password <span style="color:#ef4444">*</span></label>
                    <div class="input-wrap">
                        <i data-lucide="lock" class="input-icon"></i>
                        <input type="password" id="password" name="password" class="form-control"
                               placeholder="Your admission number (default)"
                               autocomplete="current-password" required>
                        <button type="button" class="toggle-pass" onclick="togglePassword('password','eyeIcon')">
                            <i data-lucide="eye" id="eyeIcon"></i>
                        </button>
                    </div>
                    <div class="form-hint" style="color:#f59e0b">Default password is your admission number</div>
                    <div class="field-error" id="passwordError"></div>
                </div>

                <div class="global-error" id="studentGlobalError"></div>

                <button type="submit" class="submit-btn student-btn" id="submitBtn">
                    <span id="btnText" style="display:flex;align-items:center;gap:7px"><i data-lucide="log-in"></i> Sign In</span>
                    <div class="spinner" id="spinner"></div>
                </button>
            </form>

            <div class="divider">Need help?</div>
            <p class="help-text">Trouble logging in? Contact ICT: <a href="mailto:ict@seku.ac.ke">ict@seku.ac.ke</a></p>
            <div class="divider">Electoral Commission staff</div>
            <p class="help-text"><a href="admin-login.php">Open the administrator portal</a></p>
        </div>

    </div>
</div>

<script>
lucide.createIcons();

// ── Password visibility toggle ────────────────────────────────────────────────
function togglePassword(inputId, iconId) {
    const input = document.getElementById(inputId);
    const icon  = document.getElementById(iconId);
    if (input.type === 'password') {
        input.type = 'text';
        icon.setAttribute('data-lucide', 'eye-off');
    } else {
        input.type = 'password';
        icon.setAttribute('data-lucide', 'eye');
    }
    lucide.createIcons();
}

// ── Student login (AJAX via auth.php) ─────────────────────────────────────────
const nextUrl = <?= json_encode($nextUrl) ?>;
async function handleStudentLogin(e) {
    e.preventDefault();
    clearStudentErrors();

    const admission = document.getElementById('admission').value.trim().toUpperCase();
    const password  = document.getElementById('password').value;

    if (!admission) { showFieldError('admissionError', 'Please enter your admission number.'); return; }
    if (!/^[A-Z]\d{3,4}\/\d{4,}\/\d{4}$/.test(admission)) {
        showFieldError('admissionError', 'Invalid format. Use e.g. G126/0399/2024'); return;
    }
    if (!password)  { showFieldError('passwordError', 'Please enter your password.'); return; }

    setStudentLoading(true);
    try {
        const res  = await fetch('auth.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ action: 'login', admission, password })
        });
        const data = await res.json();
        if (data.success) {
            document.getElementById('btnText').innerHTML = '<i data-lucide="check"></i> Success! Redirecting…';
            lucide.createIcons();
            setTimeout(() => { window.location.href = nextUrl || 'vote-cast.php'; }, 600);
        } else {
            showStudentGlobalError(data.message || 'Login failed. Please try again.');
            setStudentLoading(false);
        }
    } catch (err) {
        showStudentGlobalError('Connection error. Please refresh and try again.');
        setStudentLoading(false);
    }
}

function setStudentLoading(on) {
    document.getElementById('submitBtn').disabled = on;
    document.getElementById('spinner').style.display  = on ? 'block' : 'none';
    document.getElementById('btnText').style.display  = on ? 'none'  : 'flex';
    if (!on) lucide.createIcons();
}
function showFieldError(id, msg) {
    const el = document.getElementById(id);
    el.textContent = msg; el.classList.add('show'); el.style.display = 'block';
}
function showStudentGlobalError(msg) {
    const el = document.getElementById('studentGlobalError');
    el.textContent = msg; el.style.display = 'block';
}
function clearStudentErrors() {
    ['admissionError','passwordError'].forEach(id => {
        const el = document.getElementById(id);
        el.classList.remove('show'); el.style.display = 'none';
    });
    document.getElementById('studentGlobalError').style.display = 'none';
}
</script>
</body>
</html>
