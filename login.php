<?php
require __DIR__ . '/includes/bootstrap.php';

if (current_user()) {
    redirect('index.php');
}

$error = '';
$resetSuccess = !empty($_SESSION['rms_reset_success']) ? (string)$_SESSION['rms_reset_success'] : '';
unset($_SESSION['rms_reset_success']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    $s = $pdo->prepare("SELECT * FROM users WHERE email=? AND is_active=1");
    $s->execute([$email]);
    $u = $s->fetch();

    if ($u && password_verify($password, $u['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id' => (int) $u['id'],
            'name' => $u['name'],
            'email' => $u['email'],
            'role' => $u['role'],
            'can_final_approve' => (int)($u['can_final_approve'] ?? 0),
            'manager_id' => $u['manager_id']
        ];
        redirect('index.php');
    }

    $error = 'Invalid email or password.';
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#ffffff">
    <title>UNIRE RMS | Secure Login</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/login.css?v=1" rel="stylesheet">
</head>
<body class="login-page">
    <header class="login-topbar">
        <a class="login-brand" href="login.php" aria-label="UNIRE RMS">
            <img src="assets/images/unire-logo.png" alt="UNIRE" onerror="this.style.display='none'">
            <span class="login-brand-divider"></span>
            <span class="login-brand-text">
                <strong>Unire Business Solutions Pvt Ltd</strong>
                <small>Employee Resource Management System</small>
            </span>
        </a>
        <span class="secure-label"><i></i> Secure RMS Portal</span>
    </header>

    <main class="login-stage">
        <section class="login-shell">
            <div class="login-form-panel">
                <div class="mobile-brand">UNIRE <b>RMS</b></div>

                <div class="login-heading">
                    <span class="eyebrow">WELCOME BACK</span>
                    <h1>Sign in to your account</h1>
                    <p>Manage your people, processes and workplace resources.</p>
                </div>

                <?php if ($resetSuccess): ?>
                    <div class="alert alert-success login-error" role="status"><?= e($resetSuccess) ?></div>
                <?php endif; ?>
                <?php if ($error): ?>
                    <div class="alert alert-danger login-error" role="alert"><?= e($error) ?></div>
                <?php endif; ?>

                <form method="post" class="login-form" autocomplete="on">
                    <?= csrf_field() ?>

                    <div class="login-field">
                        <label for="email">Email address</label>
                        <div class="input-wrap">
                            <span class="field-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24"><path d="M4 6.5h16v11H4z"/><path d="m4.5 7 7.5 6 7.5-6"/></svg>
                            </span>
                            <input id="email" class="form-control" type="email" name="email"
                                placeholder="Enter your email address" autocomplete="username"
                                value="<?= e($_POST['email'] ?? '') ?>" required autofocus>
                        </div>
                    </div>

                    <div class="login-field">
                        <label for="password">Password</label>
                        <div class="input-wrap">
                            <span class="field-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24"><rect x="5" y="10" width="14" height="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/><path d="M12 14v2"/></svg>
                            </span>
                            <input id="password" class="form-control" type="password" name="password"
                                placeholder="Enter your password" autocomplete="current-password" required>
                            <button class="password-toggle" type="button" id="togglePassword" aria-label="Show password">Show</button>
                        </div>
                    </div>

                    <button class="login-submit" type="submit">
                        <span>Sign In</span>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h13M13 6l6 6-6 6"/></svg>
                    </button>
                </form>

                <div class="text-center mt-3">
                    <a href="reset_password.php" class="small text-decoration-none">Forgot Super Admin password?</a>
                </div>

                <div class="login-security">
                    <span class="security-check">✓</span>
                    <span>Secure access for authorised Unire team members</span>
                </div>
            </div>

            <div class="login-visual-panel">
                <div class="visual-orb visual-orb-one"></div>
                <div class="visual-orb visual-orb-two"></div>
                <div class="visual-copy">
                    <span class="visual-kicker">UNIRE RESOURCE MANAGEMENT</span>
                    <h2>People first.<br><span>Progress together.</span></h2>
                    <p>A smarter way to organise teams, manage resources and keep every process moving.</p>
                </div>

                <div class="hr-illustration" aria-label="Illustration of a team working together">
                    <svg viewBox="0 0 620 410" role="img">
                        <defs>
                            <linearGradient id="panel" x1="0" x2="1" y1="0" y2="1">
                                <stop offset="0" stop-color="#fff"/>
                                <stop offset="1" stop-color="#f8eaf4"/>
                            </linearGradient>
                            <linearGradient id="accent" x1="0" x2="1">
                                <stop offset="0" stop-color="#B72D91"/>
                                <stop offset="1" stop-color="#d65bb1"/>
                            </linearGradient>
                        </defs>
                        <circle cx="320" cy="210" r="165" fill="#fff" opacity=".55"/>
                        <circle cx="320" cy="210" r="128" fill="#f6e3f1" opacity=".75"/>
                        <rect x="158" y="65" width="315" height="225" rx="18" fill="#fff" stroke="#ead5e5" stroke-width="3"/>
                        <path d="M158 83a18 18 0 0 1 18-18h279a18 18 0 0 1 18 18v23H158z" fill="url(#accent)"/>
                        <circle cx="180" cy="84" r="5" fill="#fff" opacity=".9"/>
                        <circle cx="198" cy="84" r="5" fill="#fff" opacity=".7"/>
                        <circle cx="216" cy="84" r="5" fill="#fff" opacity=".5"/>
                        <rect x="185" y="128" width="115" height="91" rx="10" fill="#f7edf5"/>
                        <rect x="202" y="146" width="80" height="9" rx="4" fill="#d9c4d5"/>
                        <rect x="202" y="164" width="62" height="7" rx="3" fill="#e7d9e4"/>
                        <rect x="202" y="181" width="72" height="7" rx="3" fill="#e7d9e4"/>
                        <rect x="319" y="132" width="118" height="12" rx="6" fill="#e9dce8"/>
                        <rect x="319" y="154" width="93" height="8" rx="4" fill="#eee5ed"/>
                        <rect x="319" y="173" width="105" height="8" rx="4" fill="#eee5ed"/>
                        <rect x="319" y="205" width="118" height="52" rx="9" fill="#f8eef6"/>
                        <path d="m337 230 13 12 26-28" fill="none" stroke="#B72D91" stroke-width="7" stroke-linecap="round" stroke-linejoin="round"/>
                        <rect x="185" y="239" width="115" height="29" rx="8" fill="#f0e1ed"/>
                        <rect x="319" y="222" width="95" height="7" rx="3" fill="#d9c4d5"/>
                        <!-- left team member -->
                        <circle cx="117" cy="195" r="24" fill="#d99b78"/>
                        <path d="M93 193q4-38 37-28 17 7 11 33l-8-10-25 2z" fill="#273047"/>
                        <path d="M91 225q26-20 52 0l16 93H76z" fill="#B72D91"/>
                        <path d="M95 238 62 280l-13-8 34-55M143 238l22 41-10 8-29-34" fill="none" stroke="#d99b78" stroke-width="13" stroke-linecap="round"/>
                        <path d="M86 314h28l-3 46H79zM120 314h26l12 46h-34z" fill="#26334d"/>
                        <!-- center team member -->
                        <circle cx="310" cy="285" r="24" fill="#c98667"/>
                        <path d="M286 283q0-38 31-34 24 4 18 38l-11-14-29 2z" fill="#263047"/>
                        <path d="M278 317q32-27 64 0l17 67h-99z" fill="#34445f"/>
                        <path d="M296 319v65M326 319v65" stroke="#fff" stroke-width="4"/>
                        <path d="M291 384h25l-2 18h-28zM326 384h25l8 18h-29z" fill="#263047"/>
                        <!-- right team member -->
                        <circle cx="494" cy="218" r="23" fill="#d99b78"/>
                        <path d="M470 215q0-38 31-36 27 2 20 43l-11-17-31 4z" fill="#332b3b"/>
                        <path d="M464 247q29-23 58 0l19 74h-95z" fill="#e9dce8"/>
                        <path d="M480 254 452 291M510 254l29 30" stroke="#d99b78" stroke-width="12" stroke-linecap="round"/>
                        <path d="M477 320h25l-5 78h-27zM508 320h24l15 78h-27z" fill="#34445f"/>
                        <rect x="435" y="280" width="93" height="8" rx="4" fill="#B72D91" opacity=".35"/>
                        <!-- small decorative gear -->
                        <circle cx="515" cy="98" r="27" fill="none" stroke="#d9a9cf" stroke-width="8" stroke-dasharray="9 7"/>
                        <circle cx="515" cy="98" r="9" fill="#B72D91" opacity=".65"/>
                        <path d="M90 115c22-23 47-31 75-25" fill="none" stroke="#d4a0c8" stroke-width="3" stroke-dasharray="6 8"/>
                        <path d="m154 78 14 12-17 6" fill="none" stroke="#B72D91" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </div>

                <div class="visual-bottom">
                    <div class="visual-feature"><span>01</span><strong>Manage</strong><small>Your Team</small></div>
                    <div class="visual-feature"><span>02</span><strong>Organise</strong><small>Workflows</small></div>
                    <div class="visual-feature"><span>03</span><strong>Grow</strong><small>Together</small></div>
                </div>
            </div>
        </section>
        <div class="login-copyright">© <?= date('Y') ?> Unire Business Solutions Pvt Ltd</div>
    </main>

    <script>
    document.getElementById('togglePassword').addEventListener('click', function () {
        const field = document.getElementById('password');
        const showing = field.type === 'text';
        field.type = showing ? 'password' : 'text';
        this.textContent = showing ? 'Show' : 'Hide';
        this.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
    });
    </script>
</body>
</html>
