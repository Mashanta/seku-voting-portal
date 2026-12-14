<?php
/**
 * SEKU Voting Portal — Public Election Results Board
 * No login required. Suitable for sharing, displaying on screens, or projecting.
 */
$acceptHeader = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
$isExplicitDataRequest = (string)($_GET['data'] ?? '') === '1';
if ($isExplicitDataRequest || !str_contains($acceptHeader, 'text/html')) {
    require __DIR__ . '/public-results.php';
    exit;
}

if (session_status() === PHP_SESSION_NONE) session_start();

require_once 'db.php';
$db = getDB();

$vInfo       = getVoteSession($db);
$election    = $vInfo['election'];
$electionId  = $vInfo['election_id'];
$voteSession = $vInfo['session'];
$session1ResultsPublished = $election && (int)($election['session1_results_published'] ?? 0) === 1;
$session2ResultsPublished = $election && (int)($election['session2_results_published'] ?? 0) === 1;

$isLive  = in_array($voteSession, ['session1','session2']);
$isFinal = ($voteSession === 'session2_closed');
$elName  = htmlspecialchars($election['election_name'] ?? 'SEKU Students Council Elections');

$proto   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$baseUrl = $proto . '://' . $_SERVER['HTTP_HOST'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<meta property="og:title" content="<?= $elName ?> — Official Results">
<meta property="og:description" content="Live election results for <?= $elName ?> at South Eastern Kenya University.">
<title><?= $elName ?> — Official Results Board</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&family=Playfair+Display:wght@700;800&display=swap" rel="stylesheet">
<script src="https://unpkg.com/lucide@latest"></script>
<style>
:root {
    --bg:       #0d1117;
    --surface:  #161b22;
    --surface2: #21262d;
    --border:   rgba(255,255,255,.1);
    --text:     #e6edf3;
    --muted:    #8b949e;
    --gold:     #f4b400;
    --navy:     #0b2a4a;
    --green:    #3fb950;
    --blue:     #388bfd;
    --purple:   #bc8cff;
    --red:      #f85149;
}
[data-theme="light"] {
    --bg:       #f0f2f5;
    --surface:  #ffffff;
    --surface2: #f8fafc;
    --border:   rgba(0,0,0,.08);
    --text:     #0b2a4a;
    --muted:    #6b7280;
}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:'Inter',sans-serif;background:var(--bg);color:var(--text);min-height:100vh;transition:background .3s,color .3s}

/* ── Top Navbar ─────────────────────────────────────────────────────────────── */
.navbar{background:linear-gradient(135deg,#0b2a4a,#174a7c);padding:0 24px;height:60px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:200;box-shadow:0 2px 20px rgba(0,0,0,.4)}
.nav-brand{display:flex;align-items:center;gap:12px;flex:1;min-width:0}
.nav-logo{width:36px;height:36px;background:linear-gradient(135deg,#f4b400,#ffcc33);border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0}
.nav-title{font-size:14px;font-weight:800;color:#fff;line-height:1.2;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.nav-title span{display:block;font-size:10px;font-weight:400;color:rgba(255,255,255,.6);text-transform:uppercase;letter-spacing:1.5px}
.nav-right{display:flex;align-items:center;gap:10px}
.btn-icon{background:rgba(255,255,255,.1);border:1px solid rgba(255,255,255,.2);color:#fff;padding:7px 14px;border-radius:8px;font-size:12px;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:5px;transition:.2s;text-decoration:none}
.btn-icon:hover{background:rgba(255,255,255,.2)}
.btn-icon i{width:14px;height:14px}

/* ── Status bar ─────────────────────────────────────────────────────────────── */
.status-bar{background:var(--surface);border-bottom:1px solid var(--border);padding:10px 24px;display:flex;align-items:center;gap:16px;flex-wrap:wrap}
.pulse-wrap{display:flex;align-items:center;gap:8px}
.pulse-dot{width:10px;height:10px;border-radius:50%;flex-shrink:0;position:relative}
.pulse-dot.live::after{content:'';position:absolute;inset:-4px;border-radius:50%;animation:pulse 1.5s ease-out infinite;opacity:.5}
@keyframes pulse{0%{transform:scale(1);opacity:.5}70%{transform:scale(2.2);opacity:0}100%{opacity:0}}
.status-label{font-size:13px;font-weight:700}
.status-time{font-size:11px;color:var(--muted);margin-left:auto;display:flex;align-items:center;gap:5px}
.status-time i{width:12px;height:12px}
.live-chip{background:#dc2626;color:#fff;font-size:10px;font-weight:800;padding:2px 9px;border-radius:20px;letter-spacing:.5px;display:flex;align-items:center;gap:4px}
.live-chip.final{background:#7c3aed}

/* ── Main layout ────────────────────────────────────────────────────────────── */
.container{max-width:1280px;margin:0 auto;padding:28px 20px}

/* ── Section header ─────────────────────────────────────────────────────────── */
.section-title{display:flex;align-items:center;gap:12px;margin-bottom:20px}
.section-title h2{font-size:18px;font-weight:800;color:var(--text)}
.section-title p{font-size:12px;color:var(--muted);margin-top:2px}
.section-icon{width:40px;height:40px;border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0}

/* ── Stats row ──────────────────────────────────────────────────────────────── */
.stats-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:12px;margin-bottom:32px}
.stat-box{background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:16px 18px;transition:.3s}
.stat-box .sn{font-size:28px;font-weight:900;line-height:1}
.stat-box .sl{font-size:11px;color:var(--muted);margin-top:4px}
.stat-box .sp{font-size:11px;font-weight:700;margin-top:2px}
.sb-blue .sn{color:var(--blue)}  .sb-blue .sp{color:var(--blue)}
.sb-green .sn{color:var(--green)} .sb-green .sp{color:var(--green)}
.sb-gold .sn{color:var(--gold)}   .sb-gold .sp{color:var(--gold)}
.sb-purple .sn{color:var(--purple)} .sb-purple .sp{color:var(--purple)}

/* ── Winner proclamation banner ─────────────────────────────────────────────── */
.proclamation{background:linear-gradient(135deg,#0b2a4a 0%,#1e3f6b 50%,#0b2a4a 100%);border:1px solid rgba(244,180,0,.3);border-radius:18px;padding:30px;text-align:center;margin-bottom:32px;position:relative;overflow:hidden}
.proclamation::before{content:'';position:absolute;inset:0;background:radial-gradient(ellipse at 50% 0%,rgba(244,180,0,.08) 0%,transparent 70%);pointer-events:none}
.procl-label{font-size:11px;font-weight:700;color:rgba(255,255,255,.5);text-transform:uppercase;letter-spacing:3px;margin-bottom:8px}
.procl-title{font-family:'Playfair Display',serif;font-size:26px;font-weight:800;color:#f4b400;margin-bottom:6px}
.procl-sub{font-size:13px;color:rgba(255,255,255,.65)}

/* ── Big Six cards ──────────────────────────────────────────────────────────── */
.bigsix-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:18px;margin-bottom:40px}
.bs-card{background:var(--surface);border:1.5px solid var(--border);border-radius:16px;overflow:hidden;transition:.3s;position:relative}
.bs-card.winner-card{border-color:rgba(244,180,0,.4);box-shadow:0 4px 24px rgba(244,180,0,.12)}
.bs-card-pos-hdr{padding:12px 18px;display:flex;align-items:center;gap:10px;color:#fff}
.bs-pos-icon{width:36px;height:36px;border-radius:10px;background:rgba(255,255,255,.15);display:flex;align-items:center;justify-content:center;font-size:17px;flex-shrink:0}
.bs-pos-name{font-size:13px;font-weight:700}
.bs-winner-label{margin-left:auto;background:rgba(244,180,0,.25);color:#f4b400;font-size:10px;font-weight:800;padding:3px 10px;border-radius:20px;letter-spacing:.3px}
.bs-card-body{padding:20px 18px}
.bs-photo-wrap{text-align:center;margin-bottom:14px;position:relative;display:inline-block;width:100%;justify-self:center}
.bs-photo-img{width:90px;height:90px;border-radius:50%;object-fit:cover;border:3px solid var(--gold);margin:0 auto;display:block}
.bs-photo-avatar{width:90px;height:90px;border-radius:50%;background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;font-size:26px;font-weight:800;display:flex;align-items:center;justify-content:center;margin:0 auto;border:3px solid var(--gold)}
.bs-crown{position:absolute;top:-6px;left:50%;transform:translateX(-50%);font-size:22px;filter:drop-shadow(0 2px 4px rgba(0,0,0,.4))}
.bs-full-name{font-size:17px;font-weight:800;color:var(--text);text-align:center;margin-bottom:3px;overflow-wrap:anywhere}
.bs-admission{font-size:11px;color:var(--muted);text-align:center;margin-bottom:10px;font-family:monospace}
.bs-info-pills{display:flex;flex-wrap:wrap;gap:5px;justify-content:center;margin-bottom:14px}
.bs-pill{background:var(--surface2);border:1px solid var(--border);color:var(--muted);font-size:10px;padding:3px 9px;border-radius:20px;font-weight:600;max-width:100%;overflow-wrap:anywhere}
.bs-vote-display{background:var(--surface2);border:1px solid var(--border);border-radius:10px;padding:12px;text-align:center;margin-bottom:12px}
.bs-vote-num{font-size:32px;font-weight:900;color:var(--green);line-height:1}
.bs-vote-lbl{font-size:10px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-top:2px}
.bs-vc-note{font-size:11px;color:var(--blue);text-align:center;padding:7px 12px;background:rgba(56,139,253,.08);border:1px solid rgba(56,139,253,.2);border-radius:8px;margin-bottom:12px}
.bs-cert-btn{display:flex;align-items:center;justify-content:center;gap:6px;padding:10px;background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;border-radius:9px;font-size:12px;font-weight:700;text-decoration:none;transition:.2s}
.bs-cert-btn:hover{transform:translateY(-1px);box-shadow:0 4px 14px rgba(11,42,74,.4)}
.bs-no-winner{padding:32px 18px;text-align:center}
.bs-no-winner p{font-size:12px;color:var(--muted)}

/* ── Separator ──────────────────────────────────────────────────────────────── */
.section-sep{border:none;border-top:1px solid var(--border);margin:12px 0 28px}

/* ── Delegate grid ──────────────────────────────────────────────────────────── */
.school-block{margin-bottom:24px}
.school-hdr{display:flex;align-items:center;gap:10px;padding:11px 16px;border-radius:12px 12px 0 0;color:#fff;cursor:pointer;user-select:none}
.school-hdr-name{font-size:13px;font-weight:700;flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.school-hdr-count{font-size:11px;opacity:.75;background:rgba(255,255,255,.15);padding:2px 8px;border-radius:12px;flex-shrink:0;white-space:nowrap}
.school-body{background:var(--surface);border:1px solid var(--border);border-top:none;border-radius:0 0 12px 12px;padding:12px}
.del-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:10px}
.del-card{background:var(--surface2);border:1px solid var(--border);border-radius:10px;padding:12px;display:flex;align-items:center;gap:10px;transition:.2s}
.del-card:hover{border-color:rgba(244,180,0,.3);transform:translateY(-1px)}
.del-photo{width:44px;height:44px;border-radius:50%;background:linear-gradient(135deg,#0b2a4a,#174a7c);display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:700;color:#fff;flex-shrink:0;overflow:hidden;border:2px solid var(--border)}
.del-photo img{width:100%;height:100%;object-fit:cover;border-radius:50%}
.del-info{flex:1;min-width:0}
.del-name{font-size:12px;font-weight:700;color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.del-dept{font-size:10px;color:var(--muted);margin-top:1px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.del-meta{font-size:10px;color:var(--muted);margin-top:2px}
.del-votes{font-size:13px;font-weight:900;color:var(--green);text-align:right;flex-shrink:0}
.del-cert-link{font-size:9px;color:var(--blue);text-decoration:none;display:flex;align-items:center;gap:2px;margin-top:2px;font-weight:600}

/* ── Empty state ────────────────────────────────────────────────────────────── */
.empty-state{text-align:center;padding:60px 24px;color:var(--muted)}
.empty-state .es-icon{font-size:48px;margin-bottom:16px;opacity:.4}
.empty-state h3{font-size:18px;font-weight:700;margin-bottom:6px;color:var(--text);opacity:.6}
.empty-state p{font-size:13px;line-height:1.7}
.release-lock{background:var(--surface);border:1px solid var(--border);border-left:4px solid var(--gold);border-radius:12px;padding:22px;margin-bottom:22px;color:var(--text);line-height:1.7}

/* ── Loading spinner ────────────────────────────────────────────────────────── */
.loading{display:flex;flex-direction:column;align-items:center;justify-content:center;padding:80px 24px;gap:16px;color:var(--muted)}
.spinner{width:40px;height:40px;border:3px solid var(--border);border-top-color:var(--gold);border-radius:50%;animation:spin 1s linear infinite}
@keyframes spin{to{transform:rotate(360deg)}}

/* ── Tabs ───────────────────────────────────────────────────────────────────── */
.tabs{display:flex;gap:6px;margin-bottom:24px;background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:5px;width:fit-content}
.tab-btn{padding:8px 22px;border:none;border-radius:8px;cursor:pointer;font-size:13px;font-weight:600;transition:.2s;background:transparent;color:var(--muted);display:flex;align-items:center;gap:6px}
.tab-btn.active{background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;box-shadow:0 2px 8px rgba(11,42,74,.3)}
.tab-btn i{width:14px;height:14px}
.tab-panel{display:none}
.tab-panel.active{display:block}

/* ── Position emoji map ─────────────────────────────────────────────────────── */
.pos-bg-chairperson{background:linear-gradient(135deg,#0b2a4a,#1a3a5c)}
.pos-bg-secretary{background:linear-gradient(135deg,#1d4ed8,#2563eb)}
.pos-bg-treasurer{background:linear-gradient(135deg,#c2410c,#ea580c)}
.pos-bg-academic{background:linear-gradient(135deg,#047857,#059669)}
.pos-bg-social{background:linear-gradient(135deg,#7c3aed,#8b5cf6)}
.pos-bg-satellite{background:linear-gradient(135deg,#0e7490,#0891b2)}

/* ── Responsive ─────────────────────────────────────────────────────────────── */
@media(max-width:640px){
    .navbar{padding:8px 10px;height:auto;min-height:56px;gap:8px}
    .nav-brand{gap:8px}
    .nav-logo{width:30px;height:30px;font-size:15px;border-radius:8px}
    .nav-title{font-size:12px}
    .nav-title span{font-size:8.5px;letter-spacing:.8px}
    .nav-right{gap:6px;flex-shrink:0}
    .btn-icon{padding:7px 9px}
    .btn-icon .btn-label{display:none}
    .container{padding:16px 12px}
    .status-bar{padding:9px 12px;gap:8px}
    .status-label{font-size:12px}
    .status-time{margin-left:0;width:100%;font-size:10px}
    .bigsix-grid{grid-template-columns:1fr;gap:14px}
    .stats-row{grid-template-columns:1fr 1fr;gap:9px}
    .stat-box{padding:12px}
    .stat-box .sn{font-size:24px}
    .proclamation{padding:18px 14px;border-radius:14px}
    .procl-label{font-size:9px;letter-spacing:1.5px}
    .procl-title{font-size:18px;overflow-wrap:anywhere}
    .tabs{width:100%;margin-bottom:18px}
    .tab-btn{flex:1;justify-content:center;padding:9px 8px;font-size:12px}
    .bs-card-body{padding:16px 14px}
    .section-title h2{font-size:16px}
    .del-grid{grid-template-columns:1fr}
    .del-card{padding:10px}
    .del-name,.del-dept{white-space:normal;overflow:visible;text-overflow:clip;overflow-wrap:anywhere}
    .school-hdr{padding:10px 12px;gap:7px}
    .school-body{padding:8px}
    .empty-state{padding:40px 16px}
}
@media(max-width:380px){
    .nav-title{font-size:11px}
    .nav-title span{display:none}
    .nav-logo{width:26px;height:26px;font-size:13px}
    .btn-icon{padding:6px 7px}
    .stat-box{padding:10px}
    .stat-box .sn{font-size:22px}
    .procl-title{font-size:16px}
}

/* ── Print ──────────────────────────────────────────────────────────────────── */
@media print{
    .navbar,.status-bar,.tabs,.btn-icon,.bs-cert-btn{display:none!important}
    body{background:#fff;color:#000}
    .bs-card,.del-card{break-inside:avoid}
    .proclamation{-webkit-print-color-adjust:exact;print-color-adjust:exact}
}
</style>
</head>
<body data-theme="dark">

<!-- ── NAVBAR ────────────────────────────────────────────────────────────────── -->
<div class="navbar">
    <div class="nav-brand">
        <div class="nav-logo">🏛️</div>
        <div class="nav-title">
            SEKU Electoral Commission
            <span>Official Results Board</span>
        </div>
    </div>
    <div class="nav-right">
        <button class="btn-icon" onclick="toggleTheme()" aria-label="Switch colour theme"><i data-lucide="sun" id="themeIcon"></i> <span class="btn-label" id="themeLabel">Light</span></button>
        <button class="btn-icon" onclick="toggleFullscreen()" aria-label="Toggle full screen"><i data-lucide="maximize-2"></i></button>
        <a href="login.php" class="btn-icon" aria-label="Portal login"><i data-lucide="log-in"></i> <span class="btn-label">Portal Login</span></a>
    </div>
</div>

<!-- ── STATUS BAR ────────────────────────────────────────────────────────────── -->
<div class="status-bar">
    <div class="pulse-wrap">
        <div class="pulse-dot <?= $isLive ? 'live' : '' ?>" id="pulseDot"
             style="background:<?= $isFinal ? '#7c3aed' : ($isLive ? '#22c55e' : '#6b7280') ?>">
            <div style="position:absolute;inset:-4px;border-radius:50%;background:<?= $isFinal ? '#7c3aed' : ($isLive ? '#22c55e' : '#6b7280') ?>;<?= $isLive ? '' : 'animation:none' ?>"></div>
        </div>
        <?php if ($isLive): ?>
        <span class="live-chip"><i data-lucide="radio" style="width:9px;height:9px"></i> LIVE</span>
        <?php elseif ($isFinal): ?>
        <span class="live-chip final"><i data-lucide="award" style="width:9px;height:9px"></i> <span id="finalChipText"><?= $session2ResultsPublished ? 'FINAL RESULTS' : 'RESULTS PENDING' ?></span></span>
        <?php endif; ?>
        <span class="status-label" id="statusLabel" style="color:<?= $isFinal ? '#a78bfa' : ($isLive ? '#4ade80' : '#9ca3af') ?>">
            <?php
            $labels = ['none'=>'Applications Phase','session1'=>'Session 1 — Delegate Voting LIVE','session1_closed'=>$session1ResultsPublished ? 'Session 1 Results Announced' : 'Session 1 Closed — Results Pending Announcement','session2'=>'Session 2 — Big Six Voting LIVE','session2_closed'=>$session2ResultsPublished ? 'Elections Complete — Official Final Results' : 'Elections Complete — Results Pending Announcement'];
            echo $labels[$voteSession] ?? 'Loading…';
            ?>
        </span>
    </div>
    <div class="status-time">
        <i data-lucide="clock"></i>
        <span id="timeDisplay"><?= date('j F Y, g:i A') ?></span>
        <?php if ($isLive): ?>
        <span style="color:var(--muted)"> · Auto-refreshes every 10s</span>
        <?php endif; ?>
    </div>
</div>

<!-- ── MAIN CONTENT ───────────────────────────────────────────────────────────── -->
<div class="container">

    <!-- Loading state -->
    <div id="loadingState" class="loading">
        <div class="spinner"></div>
        <p>Loading election results…</p>
    </div>

    <!-- Main content (shown after load) -->
    <div id="mainContent" style="display:none">

        <!-- Proclamation banner (final results only) -->
        <div id="proclamationBanner" style="display:none" class="proclamation">
            <div class="procl-label">South Eastern Kenya University · Official</div>
            <div class="procl-title">🏆 Elected Leaders — <?= $elName ?></div>
            <div class="procl-sub" id="proclamationDate"></div>
        </div>

        <div id="releaseLock" class="release-lock" style="display:none">
            <strong>Results are not public yet.</strong>
            The Chief Registrar will publish each session after reviewing and announcing its results.
        </div>
        <div id="releaseNotice" class="release-lock" style="display:none"></div>

        <!-- Stats -->
        <div class="stats-row" id="statsRow">
            <div class="stat-box sb-blue" id="statCardStudents">
                <div class="sn" id="stat-students">—</div>
                <div class="sl">Registered Students</div>
            </div>
            <div class="stat-box sb-green" id="statCardS1">
                <div class="sn" id="stat-s1">—</div>
                <div class="sl">Session 1 Voters</div>
                <div class="sp" id="stat-s1t"></div>
            </div>
            <div class="stat-box sb-gold" id="statCardWinners">
                <div class="sn" id="stat-winners">—</div>
                <div class="sl">Total Winners</div>
            </div>
            <div class="stat-box sb-purple" id="statCardS2">
                <div class="sn" id="stat-s2">—</div>
                <div class="sl">Session 2 Voters</div>
                <div class="sp" id="stat-s2t"></div>
            </div>
        </div>

        <!-- Tabs -->
        <div class="tabs" id="resultsTabs">
            <button class="tab-btn active" onclick="switchTab('bigsix',this)" id="tabBtnBS">
                <i data-lucide="star"></i> Big Six
            </button>
            <button class="tab-btn" onclick="switchTab('delegates',this)" id="tabBtnDel">
                <i data-lucide="users"></i> Delegates
            </button>
        </div>

        <!-- ═══ BIG SIX PANEL ════════════════════════════════════════════════════ -->
        <div id="tab-bigsix" class="tab-panel active">
            <div class="section-title">
                <div class="section-icon" style="background:linear-gradient(135deg,#f4b400,#ffcc33)">🏆</div>
                <div>
                    <h2>Big Six — Student Council</h2>
                    <p>The six elected leaders of the SEKU Students Council</p>
                </div>
            </div>
            <div class="bigsix-grid" id="bigSixGrid">
                <div class="loading"><div class="spinner"></div></div>
            </div>
        </div>

        <!-- ═══ DELEGATES PANEL ═══════════════════════════════════════════════════ -->
        <div id="tab-delegates" class="tab-panel">
            <div class="section-title">
                <div class="section-icon" style="background:linear-gradient(135deg,#059669,#10b981)">🎓</div>
                <div>
                    <h2>Elected Delegates</h2>
                    <p>Department representatives elected in Session 1 — grouped by school</p>
                </div>
            </div>
            <div id="delegatesGrid">
                <div class="loading"><div class="spinner"></div></div>
            </div>
        </div>

    </div><!-- /mainContent -->
</div>

<script>
// ── Theme ─────────────────────────────────────────────────────────────────────
let darkMode = true;
function toggleTheme() {
    darkMode = !darkMode;
    document.body.setAttribute('data-theme', darkMode ? 'dark' : 'light');
    document.getElementById('themeLabel').textContent = darkMode ? 'Light' : 'Dark';
    const icon = document.getElementById('themeIcon');
    icon.setAttribute('data-lucide', darkMode ? 'sun' : 'moon');
    lucide.createIcons();
}

// ── Fullscreen ────────────────────────────────────────────────────────────────
function toggleFullscreen() {
    if (!document.fullscreenElement) {
        document.documentElement.requestFullscreen();
    } else {
        document.exitFullscreen();
    }
}

// ── Tab switching ─────────────────────────────────────────────────────────────
function switchTab(name, btn) {
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.getElementById('tab-' + name).classList.add('active');
    btn.classList.add('active');
    lucide.createIcons();
}

// ── Position appearance mapping ───────────────────────────────────────────────
const posConfig = {
    'Chairperson':                  { emoji:'👑', bg:'linear-gradient(135deg,#0b2a4a,#1a3a5c)' },
    'Secretary General':            { emoji:'✒️',  bg:'linear-gradient(135deg,#1d4ed8,#2563eb)' },
    'Treasurer / Finance Secretary':{ emoji:'💰', bg:'linear-gradient(135deg,#c2410c,#ea580c)' },
    'Academic Secretary':           { emoji:'📖', bg:'linear-gradient(135deg,#047857,#059669)' },
    'Social Welfare Secretary':     { emoji:'🤝', bg:'linear-gradient(135deg,#7c3aed,#8b5cf6)' },
    'Satellite Representative':     { emoji:'📍', bg:'linear-gradient(135deg,#0e7490,#0891b2)' },
};
function posEmoji(name) { return (posConfig[name] || {emoji:'🎓'}).emoji; }
function posBg(name)    { return (posConfig[name] || {bg:'linear-gradient(135deg,#374151,#4b5563)'}).bg; }

// ── Photo/avatar helper ───────────────────────────────────────────────────────
function photoHtml(photo, name, size=90, border='var(--gold)') {
    const initials = name.split(' ').map(w=>w[0]||'').join('').toUpperCase().slice(0,2);
    if (photo) {
        return `<img src="${photo}" style="width:${size}px;height:${size}px;border-radius:50%;object-fit:cover;border:3px solid ${border};display:block;margin:0 auto" onerror="this.outerHTML='<div style=\\'width:${size}px;height:${size}px;border-radius:50%;background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;font-size:${Math.round(size/3)}px;font-weight:800;display:flex;align-items:center;justify-content:center;margin:0 auto;border:3px solid ${border}\\'>${initials}</div>'" alt="">`;
    }
    return `<div style="width:${size}px;height:${size}px;border-radius:50%;background:linear-gradient(135deg,#0b2a4a,#174a7c);color:#fff;font-size:${Math.round(size/3)}px;font-weight:800;display:flex;align-items:center;justify-content:center;margin:0 auto;border:3px solid ${border}">${initials}</div>`;
}

// ── Render Big Six ────────────────────────────────────────────────────────────
function renderBigSix(winners, session) {
    const grid = document.getElementById('bigSixGrid');
    if (!winners.length) {
        if (session === 'session2_closed' || session === 'session2') {
            grid.innerHTML = `<div class="empty-state" style="grid-column:1/-1"><div class="es-icon">🗳️</div><h3>No Big Six winners yet</h3><p>Big Six winners will appear here once Session 2 closes.</p></div>`;
        } else {
            grid.innerHTML = `<div class="empty-state" style="grid-column:1/-1"><div class="es-icon">🔒</div><h3>Big Six voting hasn't started</h3><p>The Big Six are elected in Session 2. Results will appear here once Session 2 opens.</p></div>`;
        }
        return;
    }

    grid.innerHTML = winners.map(w => {
        const bg    = posBg(w.position);
        const emoji = posEmoji(w.position);
        const vcHtml = w.vc_name ? `<div class="bs-vc-note"><i data-lucide="users" style="width:11px;height:11px;vertical-align:middle"></i> Vice: <strong>${escHtml(w.vc_name)}</strong>${w.vc_adm ? ' · ' + escHtml(w.vc_adm) : ''}</div>` : '';
        return `
<div class="bs-card winner-card">
    <div class="bs-card-pos-hdr" style="background:${bg}">
        <div class="bs-pos-icon">${emoji}</div>
        <div class="bs-pos-name">${escHtml(w.position)}</div>
        <div class="bs-winner-label">✓ ELECTED</div>
    </div>
    <div class="bs-card-body">
        <div style="position:relative;margin-bottom:14px">
            <span class="bs-crown">👑</span>
            ${photoHtml(w.photo, w.full_name, 90)}
        </div>
        <div class="bs-full-name">${escHtml(w.full_name)}</div>
        <div class="bs-admission">${escHtml(w.admission)}</div>
        <div class="bs-info-pills">
            <span class="bs-pill">${escHtml(w.school)}</span>
            <span class="bs-pill">Year ${w.year}</span>
            <span class="bs-pill">${escHtml(w.gender)}</span>
            <span class="bs-pill">${escHtml(w.nationality)}</span>
        </div>
        <div class="bs-vote-display">
            <div class="bs-vote-num">${w.votes.toLocaleString()}</div>
            <div class="bs-vote-lbl">votes received</div>
        </div>
        ${vcHtml}
        <a href="${escHtml(w.cert_url)}" target="_blank" class="bs-cert-btn">
            📄 &nbsp; View Official Certificate
        </a>
    </div>
</div>`;
    }).join('');
    lucide.createIcons();
}

// ── Render Delegates ──────────────────────────────────────────────────────────
function renderDelegates(schools) {
    const grid = document.getElementById('delegatesGrid');
    if (!schools.length) {
        grid.innerHTML = `<div class="empty-state"><div class="es-icon">🎓</div><h3>No delegate winners yet</h3><p>Delegate results appear once Session 1 closes and winners are computed.</p></div>`;
        return;
    }

    grid.innerHTML = schools.map(sch => {
        const color = sch.school_color || '#0b2a4a';
        const dCards = sch.delegates.map(d => {
            const initials = d.full_name.split(' ').map(w=>w[0]||'').join('').toUpperCase().slice(0,2);
            const photoEl = d.photo
                ? `<div class="del-photo"><img src="${escHtml(d.photo)}" alt="" onerror="this.closest('.del-photo').innerHTML='${initials}'"></div>`
                : `<div class="del-photo">${initials}</div>`;
            return `
<div class="del-card">
    ${photoEl}
    <div class="del-info">
        <div class="del-name">${escHtml(d.full_name)}</div>
        <div class="del-dept">${escHtml(d.dept)}</div>
        <div class="del-meta">Yr ${d.year} · ${escHtml(d.gender)}</div>
        <a href="${escHtml(d.cert_url)}" target="_blank" class="del-cert-link">📄 Certificate</a>
    </div>
    <div style="text-align:right;flex-shrink:0">
        <div class="del-votes">${d.votes}</div>
        <div style="font-size:9px;color:var(--muted)">votes</div>
    </div>
</div>`;
        }).join('');

        return `
<div class="school-block">
    <div class="school-hdr" style="background:${color}" onclick="toggleSchool(this)">
        <span style="font-size:17px">🏫</span>
        <span class="school-hdr-name">${escHtml(sch.school_name)}</span>
        <span class="school-hdr-count">${sch.delegates.length} delegate${sch.delegates.length!==1?'s':''}</span>
        <i data-lucide="chevron-down" style="width:16px;height:16px;opacity:.7;flex-shrink:0"></i>
    </div>
    <div class="school-body">
        <div class="del-grid">${dCards}</div>
    </div>
</div>`;
    }).join('');
    lucide.createIcons();
}

function toggleSchool(hdr) {
    const body = hdr.nextElementSibling;
    body.style.display = body.style.display === 'none' ? '' : 'none';
}

// ── XSS protection ────────────────────────────────────────────────────────────
function escHtml(s) {
    if (!s) return '';
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

// ── Update stats ──────────────────────────────────────────────────────────────
function updateStats(stats) {
    setText('stat-students', (stats.total_students||0).toLocaleString());
    setText('stat-s1', (stats.s1_voters||0).toLocaleString());
    setText('stat-s1t', stats.s1_turnout + '% turnout');
    setText('stat-winners', (stats.all_winners||0).toLocaleString());
    setText('stat-s2', (stats.s2_voters||0).toLocaleString());
    setText('stat-s2t', stats.s2_turnout + '% turnout');
}
function setText(id, val) {
    const el = document.getElementById(id);
    if (el) el.textContent = val;
}

// ── Live clock ────────────────────────────────────────────────────────────────
function updateClock() {
    const now = new Date();
    const timeEl = document.getElementById('timeDisplay');
    if (timeEl) {
        timeEl.textContent = now.toLocaleDateString('en-GB', {day:'numeric',month:'long',year:'numeric'})
            + ', ' + now.toLocaleTimeString('en-GB', {hour:'2-digit',minute:'2-digit',second:'2-digit'});
    }
}
setInterval(updateClock, 1000);

// ── Fetch & render ────────────────────────────────────────────────────────────
let firstLoad = true;
function loadResults() {
    fetch('public-results-api.php?data=1', { headers: { Accept: 'application/json' } })
        .then(r => r.json())
        .then(data => {
            if (!data.success) return;

            document.getElementById('loadingState').style.display = 'none';
            document.getElementById('mainContent').style.display = '';

            const showSession1 = !!data.session1_results_published;
            const showSession2 = !!data.session2_results_published;
            const anyPublic = showSession1 || showSession2;
            const statusLabel = document.getElementById('statusLabel');
            const statusText = {
                none: 'Applications Phase',
                session1: 'Session 1 — Delegate Voting LIVE',
                session1_closed: showSession1 ? 'Session 1 Results Announced' : 'Session 1 Closed — Results Pending Announcement',
                session2: 'Session 2 — Big Six Voting LIVE',
                session2_closed: showSession2 ? 'Elections Complete — Official Final Results' : 'Elections Complete — Results Pending Announcement'
            };
            if (statusLabel) statusLabel.textContent = statusText[data.session] || 'Election status';
            const finalChipText = document.getElementById('finalChipText');
            if (finalChipText) finalChipText.textContent = showSession2 ? 'FINAL RESULTS' : 'RESULTS PENDING';
            document.getElementById('releaseLock').style.display = anyPublic ? 'none' : '';
            document.getElementById('releaseNotice').style.display = showSession1 && !showSession2 ? '' : 'none';
            document.getElementById('releaseNotice').textContent =
                'Session 1 results have been announced. Session 2 results will appear here after voting closes and the Chief Registrar announces them.';
            document.getElementById('statsRow').style.display = anyPublic ? '' : 'none';
            document.getElementById('resultsTabs').style.display = anyPublic ? '' : 'none';
            document.getElementById('tabBtnBS').style.display = showSession2 ? '' : 'none';
            document.getElementById('tabBtnDel').style.display = showSession1 ? '' : 'none';
            document.getElementById('tab-bigsix').style.display = showSession2 ? '' : 'none';
            document.getElementById('tab-delegates').style.display = showSession1 ? '' : 'none';
            ['statCardStudents', 'statCardS1', 'statCardWinners'].forEach(id => {
                document.getElementById(id).style.display = showSession1 ? '' : 'none';
            });
            document.getElementById('statCardS2').style.display = showSession2 ? '' : 'none';

            updateStats(data.stats || {});
            renderBigSix(data.big_six_winners || [], data.session);
            renderDelegates(data.delegate_schools || []);

            // Show proclamation if final
            const procl = document.getElementById('proclamationBanner');
            if (showSession2 && data.session === 'session2_closed' && (data.big_six_winners||[]).length > 0) {
                procl.style.display = '';
                document.getElementById('proclamationDate').textContent = data.date;
            } else {
                procl.style.display = 'none';
            }
            if (showSession1 && !showSession2) {
                switchTab('delegates', document.getElementById('tabBtnDel'));
            } else if (showSession2 && !showSession1) {
                switchTab('bigsix', document.getElementById('tabBtnBS'));
            }

            // Update tab count badges
            document.getElementById('tabBtnBS').innerHTML =
                `<i data-lucide="star"></i> Big Six <span style="background:rgba(255,255,255,.15);padding:1px 7px;border-radius:12px;font-size:10px">${(data.big_six_winners||[]).length}</span>`;
            const delCount = (data.delegate_schools||[]).reduce((a,s)=>a+(s.delegates||[]).length,0);
            document.getElementById('tabBtnDel').innerHTML =
                `<i data-lucide="users"></i> Delegates <span style="background:rgba(255,255,255,.15);padding:1px 7px;border-radius:12px;font-size:10px">${delCount}</span>`;
            lucide.createIcons();

            if (firstLoad) { firstLoad = false; }
        })
        .catch(err => {
            if (firstLoad) {
                document.getElementById('loadingState').innerHTML =
                    `<div class="empty-state"><div class="es-icon">⚠️</div><h3>Could not load results</h3><p>${err.message}</p></div>`;
            }
        });
}

// Initial load
loadResults();

// Keep checking for the Chief Registrar's next public announcement.
<?php if ($isLive): ?>
setInterval(loadResults, 10000);
<?php else: ?>
setInterval(loadResults, 30000);
<?php endif; ?>
</script>
</body>
</html>
