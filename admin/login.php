<?php
require __DIR__ . '/../config.php';
require_once __DIR__ . '/functions/logs.php';

// Record login activity in the same terminal_log table used by terminal-auth.php.
function abm_login_audit(PDO $pdo, string $event, ?int $adminId, string $detail): void
{
  try {
    admin_logs_ensure($pdo);
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $ipHash = hash('sha256', ($ip ?: '0') . '|abh-term');
    $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $stmt = $pdo->prepare('INSERT INTO terminal_log (event, admin_id, detail, ip_hash, ip, user_agent) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([$event, $adminId, substr($detail, 0, 255), $ipHash, $ip, $ua]);
  } catch (Throwable $e) {
    error_log('Admin login audit error: ' . $e->getMessage());
  }
}

require_once __DIR__ . '/functions/security.php';
require_once __DIR__ . '/functions/forget_password.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['recovery'])) {
  recovery_handle($abhPdo, abm_security_ip());
  exit;
}
$loginMode = ($_POST['login_mode'] ?? '') === 'email' ? 'email' : 'username';

$msg = '';
$ip = abm_security_ip();
$remaining = abm_security_remaining($abhPdo, $ip);
if ($remaining > 0) {
  http_response_code(429);
  $msg = 'Too many failed attempts. Try again in ' . ceil($remaining / 60) . ' minutes.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $remaining === 0) {
  if (!abh_csrf_ok()) {
    $msg = 'Session expired. Refresh the page and try again.';
  } else {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $column = $loginMode === 'email' ? 'email' : 'username';
    $s = $abhPdo->prepare("SELECT id, password_hash FROM admins WHERE $column = ? LIMIT 1");
    $s->execute([$username]);
    $a = $s->fetch(PDO::FETCH_ASSOC);
    $valid = $a && password_verify($password, (string)$a['password_hash']);
    // Check again after verification so an already blocked IP cannot reset its counter.
    $remaining = abm_security_remaining($abhPdo, $ip);
    if ($remaining > 0) {
      http_response_code(429);
      $msg = 'Too many failed attempts. Try again later.';
    } elseif ($valid) {
      abm_security_success($abhPdo, $ip);
      session_regenerate_id(true);
      $_SESSION['admin'] = (int)$a['id'];
      $_SESSION['tries'] = 0;
      abm_login_audit($abhPdo, 'login_ok', (int)$a['id'], 'admin login ' . $loginMode . '=' . $username);
      header('Location: index.php');
      exit;
    } else {
      $remaining = abm_security_fail($abhPdo, $ip);
      abm_login_audit($abhPdo, 'login_fail', $a ? (int)$a['id'] : null, 'admin login ' . $loginMode . '=' . $username);
      if ($remaining > 0) {
        http_response_code(429);
        abm_login_audit($abhPdo, 'login_block', $a ? (int)$a['id'] : null, 'admin login IP blocked');
        $msg = 'Too many failed attempts. This IP is blocked for 3 hours.';
      } else {
        $msg = 'Invalid login details or password.';
      }
    }
  }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow, noarchive">
  <meta name="googlebot" content="noindex, nofollow, noarchive">
  <title>Admin Login</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
  <style>
    :root {
      --bg: #ffffff;
      --bg-subtle: #f8fafc;
      --fg: #0f172a;
      --muted: #64748b;
      --accent: #0066ff;
      --accent-light: #e6f0ff;
      --border: #e2e8f0;
      --error: #ef4444;
      --success: #10b981;
    }

    * {
      margin: 0;
      padding: 0;
      box-sizing: border-box;
    }

    body {
      font-family: 'Plus Jakarta Sans', sans-serif;
      background: var(--bg);
      min-height: 100vh;
      overflow-x: hidden;
      overflow-y: auto;
      /* overflow: hidden; */
    }

    /* Floating shapes */
    .floating-shape {
      position: absolute;
      border-radius: 50%;
      opacity: 0.6;
      pointer-events: none;
    }

    .shape-1 {
      width: 300px;
      height: 300px;
      background: linear-gradient(135deg, rgba(0, 102, 255, 0.1), rgba(0, 102, 255, 0.05));
      top: -100px;
      right: -50px;
      animation: float1 20s ease-in-out infinite;
    }

    .shape-2 {
      width: 200px;
      height: 200px;
      background: linear-gradient(135deg, rgba(0, 102, 255, 0.08), rgba(0, 102, 255, 0.02));
      bottom: -50px;
      left: -50px;
      animation: float2 15s ease-in-out infinite;
    }

    .shape-3 {
      width: 150px;
      height: 150px;
      background: linear-gradient(135deg, rgba(0, 102, 255, 0.06), transparent);
      top: 50%;
      left: 10%;
      animation: float3 18s ease-in-out infinite;
    }

    @keyframes float1 {

      0%,
      100% {
        transform: translate(0, 0) rotate(0deg);
      }

      50% {
        transform: translate(-30px, 30px) rotate(10deg);
      }
    }

    @keyframes float2 {

      0%,
      100% {
        transform: translate(0, 0) rotate(0deg);
      }

      50% {
        transform: translate(20px, -20px) rotate(-10deg);
      }
    }

    @keyframes float3 {

      0%,
      100% {
        transform: translate(0, 0) scale(1);
      }

      50% {
        transform: translate(10px, 20px) scale(1.1);
      }
    }

    /* Grid pattern */
    .grid-pattern {
      position: absolute;
      inset: 0;
      background-image:
        linear-gradient(rgba(0, 102, 255, 0.03) 1px, transparent 1px),
        linear-gradient(90deg, rgba(0, 102, 255, 0.03) 1px, transparent 1px);
      background-size: 60px 60px;
      animation: gridMove 30s linear infinite;
    }

    @keyframes gridMove {
      0% {
        transform: translate(0, 0);
      }

      100% {
        transform: translate(60px, 60px);
      }
    }

    /* Login card */
    .login-card {
      background: rgba(255, 255, 255, 0.95);
      backdrop-filter: blur(20px);
      border: 1px solid var(--border);
      box-shadow:
        0 4px 6px -1px rgba(0, 0, 0, 0.05),
        0 20px 50px -12px rgba(0, 102, 255, 0.15);
      transition: transform 0.3s ease, box-shadow 0.3s ease;
    }

    .login-card:hover {
      box-shadow:
        0 4px 6px -1px rgba(0, 0, 0, 0.05),
        0 25px 60px -15px rgba(0, 102, 255, 0.2);
    }

    /* Form elements */
    .input-group {
      position: relative;
    }

    .input-field {
      width: 100%;
      padding: 16px 16px 16px 48px;
      border: 2px solid var(--border);
      border-radius: 12px;
      font-size: 16px;
      font-family: inherit;
      background: var(--bg);
      color: var(--fg);
      transition: all 0.3s ease;
      outline: none;
    }

    .input-field:focus {
      border-color: var(--accent);
      background: var(--bg);
      box-shadow: 0 0 0 4px var(--accent-light);
    }

    .input-field::placeholder {
      color: var(--muted);
      opacity: 0.7;
    }

    .input-icon {
      position: absolute;
      left: 16px;
      top: 50%;
      transform: translateY(-50%);
      color: var(--muted);
      transition: color 0.3s ease;
      pointer-events: none;
    }

    .input-field:focus+.input-icon {
      color: var(--accent);
    }

    /* Button */
    .btn-primary {
      position: relative;
      width: 100%;
      padding: 16px 32px;
      background: var(--accent);
      color: white;
      border: none;
      border-radius: 12px;
      font-size: 16px;
      font-weight: 600;
      font-family: inherit;
      cursor: pointer;
      overflow: hidden;
      transition: all 0.3s ease;
    }

    .btn-primary::before {
      content: '';
      position: absolute;
      inset: 0;
      background: linear-gradient(135deg, rgba(255, 255, 255, 0.2), transparent);
      opacity: 0;
      transition: opacity 0.3s ease;
    }

    .btn-primary:hover {
      background: #0052cc;
      transform: translateY(-2px);
      box-shadow: 0 10px 30px -10px rgba(0, 102, 255, 0.5);
    }

    .btn-primary:hover::before {
      opacity: 1;
    }

    .btn-primary:active {
      transform: translateY(0);
    }

    .btn-primary:focus-visible {
      outline: 3px solid var(--accent-light);
      outline-offset: 2px;
    }

    /* Loader */
    .btn-loader {
      display: none;
      width: 20px;
      height: 20px;
      border: 2px solid rgba(255, 255, 255, 0.3);
      border-top-color: white;
      border-radius: 50%;
      animation: spin 0.8s linear infinite;
    }

    .btn-primary.loading .btn-text {
      opacity: 0;
    }

    .btn-primary.loading .btn-loader {
      display: block;
      position: absolute;
      left: 50%;
      top: 50%;
      transform: translate(-50%, -50%);
    }

    @keyframes spin {
      to {
        transform: translate(-50%, -50%) rotate(360deg);
      }
    }

    /* Password toggle */
    .password-toggle {
      position: absolute;
      right: 16px;
      top: 50%;
      transform: translateY(-50%);
      background: none;
      border: none;
      color: var(--muted);
      cursor: pointer;
      padding: 4px;
      transition: color 0.3s ease;
    }

    .password-toggle:hover {
      color: var(--accent);
    }

    /* Checkbox */
    .checkbox-wrapper {
      display: flex;
      align-items: center;
      gap: 10px;
      cursor: pointer;
    }

    .checkbox-custom {
      width: 20px;
      height: 20px;
      border: 2px solid var(--border);
      border-radius: 6px;
      display: flex;
      align-items: center;
      justify-content: center;
      transition: all 0.3s ease;
    }

    .checkbox-wrapper input:checked+.checkbox-custom {
      background: var(--accent);
      border-color: var(--accent);
    }

    .checkbox-custom svg {
      opacity: 0;
      transform: scale(0.5);
      transition: all 0.2s ease;
    }

    .checkbox-wrapper input:checked+.checkbox-custom svg {
      opacity: 1;
      transform: scale(1);
    }

    /* Links */
    .link {
      color: var(--accent);
      text-decoration: none;
      font-weight: 500;
      transition: all 0.3s ease;
      position: relative;
    }

    .link::after {
      content: '';
      position: absolute;
      bottom: -2px;
      left: 0;
      width: 0;
      height: 2px;
      background: var(--accent);
      transition: width 0.3s ease;
    }

    .link:hover::after {
      width: 100%;
    }

    /* Divider */
    .divider {
      display: flex;
      align-items: center;
      gap: 16px;
      color: var(--muted);
    }

    .divider::before,
    .divider::after {
      content: '';
      flex: 1;
      height: 1px;
      background: var(--border);
    }

    /* Social buttons */
    .btn-social {
      flex: 1;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      padding: 14px 20px;
      border: 2px solid var(--border);
      border-radius: 12px;
      background: var(--bg);
      color: var(--fg);
      font-size: 14px;
      font-weight: 500;
      font-family: inherit;
      cursor: pointer;
      transition: all 0.3s ease;
    }

    .btn-social:hover {
      border-color: var(--accent);
      background: var(--accent-light);
    }

    /* Animations */
    .fade-in-up {
      opacity: 0;
      transform: translateY(20px);
      animation: fadeInUp 0.6s ease forwards;
    }

    @keyframes fadeInUp {
      to {
        opacity: 1;
        transform: translateY(0);
      }
    }

    .delay-1 {
      animation-delay: 0.1s;
    }

    .delay-2 {
      animation-delay: 0.2s;
    }

    .delay-3 {
      animation-delay: 0.3s;
    }

    .delay-4 {
      animation-delay: 0.4s;
    }

    .delay-5 {
      animation-delay: 0.5s;
    }

    .delay-6 {
      animation-delay: 0.6s;
    }

    /* Success state */
    .success-overlay {
      position: absolute;
      inset: 0;
      background: var(--bg);
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      opacity: 0;
      pointer-events: none;
      transition: opacity 0.5s ease;
      border-radius: inherit;
    }

    .success-overlay.show {
      opacity: 1;
      pointer-events: auto;
    }

    .success-checkmark {
      width: 80px;
      height: 80px;
      border-radius: 50%;
      background: var(--success);
      display: flex;
      align-items: center;
      justify-content: center;
      animation: scaleIn 0.5s ease forwards;
    }

    @keyframes scaleIn {
      from {
        transform: scale(0);
      }

      to {
        transform: scale(1);
      }
    }

    /* Focus visible for accessibility */
    *:focus-visible {
      outline: 3px solid var(--accent);
      outline-offset: 2px;
    }

    /* Reduced motion */
    @media (prefers-reduced-motion: reduce) {

      *,
      *::before,
      *::after {
        animation-duration: 0.01ms !important;
        animation-iteration-count: 1 !important;
        transition-duration: 0.01ms !important;
      }
    }

    /* Responsive */
    @media (max-width: 480px) {
      .login-card {
        margin: 16px;
        padding: 32px 24px;
      }
    }
      #fpSection .fp-info { display: flex; align-items: flex-start; gap: 10px; padding: 14px; border-radius: 12px; }
    #fpSection .fp-shield-icon { color: var(--accent); flex-shrink: 0; width: 18px; height: 18px; margin-top: 2px; }
    #fpSection #fpHint { flex: 1; min-width: 0; overflow-wrap: anywhere; }
</style>
  <style>
    /* ==========================
      FORGOT PASSWORD DESIGN
    ========================== */

    #fpSection[hidden],
    #fpSection [hidden],
    #loginForm[hidden],
    #fpLoginHeading[hidden] {
      display: none !important;
    }

    #fpSection {
      width: 100%;
      animation: fpSlideIn 0.4s ease both;
    }

    @keyframes fpSlideIn {
      from {
        opacity: 0;
        transform: translateY(15px);
      }

      to {
        opacity: 1;
        transform: translateY(0);
      }
    }

    .fp-methods {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 5px;
      padding: 5px;
      background: #f1f5f9;
      border-radius: 12px;
    }

    .fp-method {
      padding: 13px 5px;
      border: 1px solid transparent;
      border-radius: 9px;
      color: #64748b;
      font-size: 13px;
      font-weight: 600;
      transition: all 0.3s ease;
    }

    .fp-method.fp-active {
      background: #fff;
      color: #0066ff;
      border-color: #dbeafe;
      box-shadow: 0 3px 10px rgba(0, 0, 0, 0.05);
    }

    #fpSection .fp-input {
      padding: 15px 16px;
    }

    #fpSection .fp-otp {
      padding: 18px 10px;
      text-align: center;
      font-size: 26px;
      letter-spacing: 8px;
      font-weight: 700;
    }

    .fp-info {
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 10px;
      padding: 12px;
      font-size: 12px;
      color: #64748b;
      line-height: 1.7;
    }

    .fp-login-options { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; }
    #fpSaveHelp[hidden] { display:none !important; }
    .fp-footer { display:flex; align-items:center; justify-content:center; gap:7px; }
    .fp-footer svg { flex-shrink:0; }
    .fp-footer {
      margin-top: 25px;
      padding-top: 17px;
      border-top: 1px solid #e2e8f0;
      text-align: center;
      color: #94a3b8;
      font-size: 11px;
    }

    #fpMessage {
      padding: 12px;
      border-radius: 10px;
      font-size: 13px;
      margin-bottom: 18px;
      overflow-wrap: anywhere;
    }

    #fpMessage.fp-error {
      background: #fef2f2;
      color: #b91c1c;
      border: 1px solid #fecaca;
    }

    #fpMessage.fp-success {
      background: #ecfdf5;
      color: #047857;
      border: 1px solid #a7f3d0;
    }

    #fpSection button:disabled {
      opacity: 0.6;
      cursor: not-allowed;
    }

    /* Mobile */
    @media (max-width: 480px) {

      .login-card {
        width: 100%;
        margin: 0;
        padding: 26px 20px;
      }

      .fp-method {
        font-size: 12px;
      }

      #fpSection .fp-otp {
        font-size: 23px;
        letter-spacing: 6px;
      }
    }

    /* Small Mobile */
    @media (max-width: 350px) {

      .login-card {
        padding: 22px 14px;
      }

      .fp-methods {
        grid-template-columns: 1fr;
      }
    }

    /* Landscape / Short Screens */
    @media (max-height: 650px) {

      body {
        align-items: flex-start !important;
      }

      .login-card {
        margin-top: 20px;
        margin-bottom: 20px;
      }
    }
  
    .login-card { width: 100%; max-width: 448px; flex-shrink: 0; margin: auto; z-index: 10; }
    #fpSection { max-width: 100%; min-width: 0; }
    .input-field:focus { outline: none; }
    .grid-pattern, .floating-shape { position: fixed; pointer-events: none; }
    @media (max-width: 480px) { .login-card { padding: 26px 20px; margin: auto; } }
    @media (max-width: 350px) { .login-card { padding: 22px 14px; } }
</style>
</head>

<body class="flex items-center justify-center min-h-screen p-4">
  <div class="grid-pattern"></div>
  <div class="floating-shape shape-1"></div>
  <div class="floating-shape shape-2"></div>
  <div class="floating-shape shape-3"></div>

  <main class="login-card w-full max-w-md rounded-2xl p-10 relative">
    <div id="fpLoginHeading" class="text-center mb-8 fade-in-up">
      <div class="w-14 h-14 rounded-xl bg-gradient-to-br from-blue-500 to-blue-600 flex items-center justify-center mx-auto mb-5 shadow-lg shadow-blue-500/20">
        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4" />
          <polyline points="10 17 15 12 10 7" />
          <line x1="15" y1="12" x2="3" y2="12" />
        </svg>
      </div>
      <h1 class="text-2xl font-bold text-gray-900 mb-2">Welcome back</h1>
      <p class="text-gray-500">Sign in to your admin account to continue</p>
    </div>

    <?php if ($msg): ?>
      <p class="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700" role="alert"><?= abh_e($msg) ?></p>
    <?php endif; ?>

    <form id="loginForm" method="post" class="space-y-5">
      <input type="hidden" name="csrf" value="<?= abh_e(abh_csrf()) ?>">
      <input type="hidden" name="login_mode" id="adminLoginMode" value="<?= abh_e($loginMode) ?>">
      <div class="fp-methods" id="adminLoginMethods">
        <button type="button" class="fp-method" data-login-mode="username">Use Username</button>
        <button type="button" class="fp-method" data-login-mode="email">Use Email</button>
      </div>

      <div class="input-group fade-in-up delay-1">
        <input type="text" id="username" name="username" class="input-field" placeholder="Username" required autocomplete="username" aria-label="Username">
        <svg class="input-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2" />
          <circle cx="12" cy="7" r="4" />
        </svg>
      </div>

      <div class="input-group fade-in-up delay-2">
        <input type="password" id="password" name="password" class="input-field pr-12" placeholder="Password" required autocomplete="current-password" aria-label="Password">
        <svg class="input-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <rect x="3" y="11" width="18" height="11" rx="2" ry="2" />
          <path d="M7 11V7a5 5 0 0 1 10 0v4" />
        </svg>
        <button type="button" class="password-toggle" id="togglePassword" aria-label="Show password">
          <svg id="eyeIcon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z" />
            <circle cx="12" cy="12" r="3" />
          </svg>
        </button>
      </div>

      <div class="fp-login-options fade-in-up delay-3">
        <button type="button" id="fpSavePassword" class="link text-sm" aria-expanded="false" aria-controls="fpSaveHelp">Save Password</button>
        <button
          type="button"
          id="fpOpen"
          class="link text-sm">
          Forgot Password?
        </button>
      </div>
      <p id="fpSaveHelp" class="fp-info" hidden role="status">Log in successfully and choose Save when your browser asks to save your password. If no prompt appears, enable password saving in your browser's password manager. Only save on a trusted personal device.</p>
      <button type="submit" class="btn-primary fade-in-up delay-4" id="submitBtn">
        <span class="btn-text">Log in</span>
        <span class="btn-loader" aria-hidden="true"></span>
      </button>
    </form>


  <!-- Forgot Password Section -->


  <section id="fpSection" hidden>

    <div class="text-center mb-6">

      <div class="w-14 h-14 rounded-xl bg-blue-600 flex items-center justify-center mx-auto mb-5 shadow-lg shadow-blue-500/20">
        <svg width="28" height="28" viewBox="0 0 24 24"
          fill="none" stroke="white" stroke-width="2"
          stroke-linecap="round" stroke-linejoin="round">
          <circle cx="8" cy="8" r="5" />
          <path d="m12 12 9 9m-5-5 3-3m-1 5 3-3" />
        </svg>
      </div>

      <h2 class="text-2xl font-bold text-gray-900 mb-2">
        Forgot Password?
      </h2>

      <p class="text-sm text-gray-500">
        Choose a recovery method to regain access
        to your admin account.
      </p>

    </div>

    <div id="fpMessage" hidden role="status"></div>

    <!-- Step 1: Recovery Method -->
    <form id="fpRequestForm" class="space-y-5">

      <p class="text-sm font-semibold text-gray-700">
        Choose recovery method
      </p>

      <div class="fp-methods">

        <button type="button"
          class="fp-method fp-active"
          data-method="email">
          Use Email
        </button>

        <button type="button"
          class="fp-method"
          data-method="username">
          Use Username
        </button>

      </div>

      <label id="fpLabel" for="fpIdentity"
        class="text-sm font-semibold text-gray-700">
        Email Address
      </label>

      <input type="email"
        id="fpIdentity"
        class="input-field fp-input"
        placeholder="Enter registered email"
        required>

      <div class="fp-info">
        <svg class="fp-shield-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11"/>
          <path d="m9 12 2 2 4-4"/>
        </svg>
        <span id="fpHint">A secure 6-digit OTP will be sent to your registered email address.</span>
      </div>

      <button type="submit" class="btn-primary">
        Send OTP &rarr;
      </button>

    </form>

    <!-- Step 2: Verify OTP -->
    <form id="fpVerifyForm" class="space-y-5" hidden>

      <h3 class="text-lg font-bold text-center">
        Verify your OTP
      </h3>

      <p class="text-sm text-gray-500 text-center">
        Enter the 6-digit code sent to your registered email.
      </p>

      <input type="text"
        id="fpOtp"
        class="input-field fp-otp"
        maxlength="6"
        minlength="6"
        inputmode="numeric"
        autocomplete="one-time-code"
        pattern="[0-9]{6}"
        placeholder="000000"
        aria-label="Six digit OTP"
        required>

      <button type="submit" class="btn-primary">
        Verify OTP
      </button>

      <div class="text-center">
        <button type="button" id="fpResend"
          class="link text-sm">
          Resend OTP
        </button>
      </div>

    </form>

    <!-- Step 3: New Password -->
    <form id="fpResetForm" class="space-y-5" hidden>

      <h3 class="text-lg font-bold text-center">
        Create New Password
      </h3>

      <input type="password"
        id="fpNewPassword"
        class="input-field fp-input"
        placeholder="New Password"
        aria-label="New Password"
        autocomplete="new-password"
        minlength="12"
        required>

      <input type="password"
        id="fpConfirmPassword"
        class="input-field fp-input"
        placeholder="Confirm Password"
        aria-label="Confirm Password"
        autocomplete="new-password"
        minlength="12"
        required>

      <div class="fp-info">
        Use at least 12 characters for your new password.
      </div>

      <button type="submit" class="btn-primary">
        Reset Password
      </button>

    </form>

    <div class="text-center mt-6">
      <button type="button" id="fpBack"
        class="link text-sm">
        &larr; Back to Login
      </button>
    </div>

    <div class="fp-footer">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11"/><path d="m9 12 2 2 4-4"/></svg>
      <span>Secure Admin Authentication</span>
    </div>

  </section>
  </main>

  <script>
    (function() {

      const fpSection = document.getElementById('fpSection');
      const loginForm = document.getElementById('loginForm');
      const loginHeading = document.getElementById('fpLoginHeading');

      const fpOpen = document.getElementById('fpOpen');
      const fpBack = document.getElementById('fpBack');

      const fpIdentity = document.getElementById('fpIdentity');
      const fpLabel = document.getElementById('fpLabel');
      const fpHint = document.getElementById('fpHint');
      const fpMessage = document.getElementById('fpMessage');

      const fpRequestForm = document.getElementById('fpRequestForm');
      const fpVerifyForm = document.getElementById('fpVerifyForm');
      const fpResetForm = document.getElementById('fpResetForm');

      const fpOtp = document.getElementById('fpOtp');
      const fpResend = document.getElementById('fpResend');

      let fpMethod = 'email';

      /* Open Forgot Password */

      fpOpen.addEventListener('click', function() {

        loginForm.hidden = true;
        loginHeading.hidden = true;

        fpSection.hidden = false;

        fpShowStep(1);
        fpMessage.hidden = true;

        fpIdentity.focus();

      });

      /* Back to Login */

      fpBack.addEventListener('click', function() {

        fpSection.hidden = true;

        loginForm.hidden = false;
        loginHeading.hidden = false;

        fpMessage.hidden = true;

        fpRequestForm.reset();
        fpVerifyForm.reset();
        fpResetForm.reset();

        fpShowStep(1);

      });

      /* Email / Username Selection */

      document.querySelectorAll('#fpSection .fp-method')
        .forEach(function(button) {

          button.addEventListener('click', function() {

            document.querySelectorAll('#fpSection .fp-method')
              .forEach(function(item) {
                item.classList.remove('fp-active');
              });

            button.classList.add('fp-active');

            fpMethod = button.dataset.method;

            fpIdentity.value = '';
            fpMessage.hidden = true;

            if (fpMethod === 'email') {

              fpLabel.textContent = 'Email Address';

              fpIdentity.type = 'email';

              fpIdentity.placeholder =
                'Enter registered email';

              fpHint.textContent =
                'A secure 6-digit OTP will be sent to your registered email address.';

            } else {

              fpLabel.textContent = 'Username';

              fpIdentity.type = 'text';

              fpIdentity.placeholder =
                'Enter your username';

              fpHint.textContent =
                'An OTP will be sent to the email linked to your username.';

            }

            fpIdentity.focus();

          });

        });

      /* OTP - Only Numbers */

      fpOtp.addEventListener('input', function() {

        this.value = this.value
          .replace(/[^0-9]/g, '')
          .slice(0, 6);

      });

      /* Switch Recovery Steps */

      function fpShowStep(step) {

        fpRequestForm.hidden = step !== 1;
        fpVerifyForm.hidden = step !== 2;
        fpResetForm.hidden = step !== 3;

      }

      /* Show Messages */

      function fpShowMessage(message, success = false) {

        fpMessage.hidden = false;

        fpMessage.textContent = message;

        fpMessage.className = success ?
          'fp-success' :
          'fp-error';

      }

      let busy = false, timer, until = 0;
      async function request(action, values = {}) {
        if (busy) return;
        busy = true;
        const buttons = [...fpSection.querySelectorAll('button')];
        buttons.forEach(b => b.disabled = true);
        fpMessage.hidden = true;
        try {
          const csrf = loginForm.querySelector('[name="csrf"]').value;
          const response = await fetch(location.href, {method:'POST', credentials:'same-origin', body:new URLSearchParams({recovery:action, csrf, ...values})});
          const result = await response.json();
          fpShowMessage(result.message || 'Request failed.', !!result.ok);
          return result;
        } catch(e) { fpShowMessage('Server error. Check PHP error log.'); }
        finally { busy = false; buttons.forEach(b => b.disabled = false); fpResend.disabled = Date.now() < until; }
      }
      function countdown() {
        clearInterval(timer); until = Date.now()+60000;
        function tick() {
          const left = Math.max(0, Math.ceil((until-Date.now())/1000));
          fpResend.disabled = busy || left>0;
          fpResend.textContent = left ? `Resend OTP (${left}s)` : 'Resend OTP';
          if (!left) clearInterval(timer);
        }
        timer=setInterval(tick,1000); tick();
      }
      async function send() {
        const r=await request('send',{mode:fpMethod,identity:fpIdentity.value.trim()});
        if(r?.ok){fpShowStep(2);fpOtp.value='';countdown();fpOtp.focus();}
      }
      fpRequestForm.addEventListener('submit',e=>{e.preventDefault();send();});
      fpResend.addEventListener('click',()=>{if(!busy && Date.now()>=until)send();});
      fpVerifyForm.addEventListener('submit',async e=>{e.preventDefault();const r=await request('verify',{otp:fpOtp.value});if(r?.ok){fpShowStep(3);document.getElementById('fpNewPassword').focus();}});
      fpResetForm.addEventListener('submit',async e=>{e.preventDefault();const r=await request('reset',{password:document.getElementById('fpNewPassword').value,confirm:document.getElementById('fpConfirmPassword').value});if(r?.ok){fpResetForm.reset();fpShowStep(0);clearInterval(timer);}});
    })();
  </script>

  <script>
    (() => {
      const mode = document.getElementById('adminLoginMode');
      const field = document.getElementById('username');
      const tabs = document.querySelectorAll('#adminLoginMethods button');
      function select(value, focus=false) {
        mode.value=value;
        tabs.forEach(b=>{const active=b.dataset.loginMode===value;b.classList.toggle('fp-active',active);b.setAttribute('aria-pressed',String(active));});
        field.type=value==='email'?'email':'text';
        field.placeholder=value==='email'?'Email Address':'Username';
        field.setAttribute('aria-label',field.placeholder);
        if(focus){field.value='';field.focus();}
      }
      tabs.forEach(b=>b.addEventListener('click',()=>select(b.dataset.loginMode,true)));
      select(mode.value);
    })();
    const passwordInput = document.getElementById('password');
    const togglePassword = document.getElementById('togglePassword');
    const eyeIcon = document.getElementById('eyeIcon');
    const loginForm = document.getElementById('loginForm');
    const submitBtn = document.getElementById('submitBtn');
    const savePassword = document.getElementById('fpSavePassword');
    const saveHelp = document.getElementById('fpSaveHelp');
    savePassword.addEventListener('click', () => {
      saveHelp.hidden = !saveHelp.hidden;
      savePassword.setAttribute('aria-expanded', String(!saveHelp.hidden));
    });

    togglePassword.addEventListener('click', () => {
      const showing = passwordInput.type === 'password';
      passwordInput.type = showing ? 'text' : 'password';
      togglePassword.setAttribute('aria-label', showing ? 'Hide password' : 'Show password');
      eyeIcon.innerHTML = showing ?
        '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/>' :
        '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>';
    });

    loginForm.addEventListener('submit', () => {
      submitBtn.classList.add('loading');
      submitBtn.disabled = true;
    });

    document.querySelectorAll('.input-field').forEach(input => {
      input.addEventListener('focus', () => input.parentElement.classList.add('focused'));
      input.addEventListener('blur', () => input.parentElement.classList.remove('focused'));
    });

    document.addEventListener('mousemove', (e) => {
      const shapes = document.querySelectorAll('.floating-shape');
      const x = e.clientX / window.innerWidth;
      const y = e.clientY / window.innerHeight;
      shapes.forEach((shape, index) => {
        const speed = (index + 1) * 10;
        shape.style.transform = `translate(${(x - 0.5) * speed}px, ${(y - 0.5) * speed}px)`;
      });
    });
  </script>
</body>

</html>