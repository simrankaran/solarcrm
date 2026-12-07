<?php
require __DIR__ . '/includes/bootstrap.php';
send_security_headers();
platform_ready();

if (isset($_GET['logout'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        if (!empty($_SESSION['tid']) && ($t = tenant_by_id((int)$_SESSION['tid']))) {
            set_tenant($t);
            audit('Signed out', 'User', (int)($_SESSION['uid'] ?? 0) ?: null, null, null, 'auth');
        }
        $_SESSION = [];
        session_regenerate_id(true);
    }
    redirect('login.php');
}

$activeTenants = prows("SELECT slug, name FROM tenants WHERE status = 'active' ORDER BY id");
$tenantCount = (int)pval('SELECT COUNT(*) FROM tenants');
if (!$tenantCount) redirect('install.php');
// Hide the workspace field only on a single-company installation.
$single = $tenantCount === 1 && count($activeTenants) === 1;
if (!empty($_SESSION['uid']) && !empty($_SESSION['tid'])) redirect('index.php');

$notice = $_SESSION['login_notice'] ?? '';
unset($_SESSION['login_notice']);
$error = '';
$email = '';
$workspace = $single ? $activeTenants[0]['slug'] : (string)($_GET['w'] ?? ($_COOKIE['sc_ws'] ?? ''));
$window = 900;
$max = (int)LOGIN_MAX_ATTEMPTS;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    $workspace = $single ? $activeTenants[0]['slug'] : strtolower(trim((string)($_POST['workspace'] ?? '')));
    $ipBucket = 'login-ip:' . client_ip();
    $acctBucket = 'login:' . $workspace . ':' . $email;
    $t = tenant_by_slug($workspace);
    if (rate_peek($ipBucket, $window) >= $max * 3 || rate_peek($acctBucket, $window) >= $max) {
        $error = 'Too many failed attempts. Please wait 15 minutes and try again.';
        if ($t && $t['status'] === 'active') {
            set_tenant($t);
            audit('Sign-in blocked (too many attempts)', 'User', null, $email, null, 'auth');
        }
    } elseif (!$t || $t['status'] !== 'active') {
        rate_hit($ipBucket, $window);
        $error = $t ? 'This workspace is suspended. Contact the platform administrator.' : 'Workspace, email or password is incorrect.';
    } else {
        set_tenant($t);
        ensure_schema();
        $u = row('SELECT * FROM users WHERE email = ? LIMIT 1', [$email]);
        if ($u && (int)$u['is_active'] && password_verify($password, $u['password_hash'])) {
            session_regenerate_id(true);
            rate_clear($acctBucket);
            $_SESSION['uid'] = (int)$u['id'];
            $_SESSION['tid'] = (int)$t['id'];
            $_SESSION['last_seen'] = time();
            $GLOBALS['AUTH_UID'] = (int)$u['id'];
            memo_forget('user');
            if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $u['id']]);
            }
            q('UPDATE users SET last_login = NOW() WHERE id = ?', [$u['id']]);
            audit('Signed in', 'User', (int)$u['id'], $u['email'], null, 'auth');
            setcookie('sc_ws', $t['slug'], ['expires' => time() + 31536000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => is_https()]);
            redirect('index.php');
        }
        rate_hit($ipBucket, $window);
        rate_hit($acctBucket, $window);
        audit('Failed sign-in', 'User', $u ? (int)$u['id'] : null, $email . ($u && !(int)$u['is_active'] ? ' (account disabled)' : ''), null, 'auth');
        $error = 'Workspace, email or password is incorrect.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="assets/style.css?v=<?= APP_VERSION ?>">
</head>
<body class="auth">
<div class="auth-wrap">
    <div class="auth-side">
        <div class="brand"><span class="brand-mark"><?= icon('sun') ?></span><span><b><?= e(APP_NAME) ?></b><small>Solar business suite</small></span></div>
        <h1>Run your whole solar business from one place.</h1>
        <ul>
            <li>Leads, follow-ups and a drag-and-drop sales pipeline with automation</li>
            <li>Site surveys, quotations, forecasts and a savings calculator</li>
            <li>Projects, milestones, net metering and subsidy tracking</li>
            <li>Inventory, invoices, payments, service tickets and AMC</li>
            <li>Encrypted data, full audit trail, backups and a REST API</li>
        </ul>
    </div>
    <form class="auth-card" method="post" action="login.php">
        <?= csrf_field() ?>
        <h2>Sign in</h2>
        <p class="muted"><?= $single ? e($activeTenants[0]['name']) : 'Enter your company workspace' ?></p>
        <?php if ($notice): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
        <?php if (!$single): ?>
            <div class="field"><label for="workspace">Workspace</label><input type="text" id="workspace" name="workspace" value="<?= e($workspace) ?>" required autocapitalize="none" spellcheck="false" placeholder="your-company"></div>
        <?php endif; ?>
        <div class="field"><label for="email">Email</label><input type="email" id="email" name="email" value="<?= e($email) ?>" required <?= $single || $workspace !== '' ? 'autofocus' : '' ?>></div>
        <div class="field"><label for="password">Password</label><input type="password" id="password" name="password" required></div>
        <button class="btn btn-primary btn-block" type="submit">Sign in</button>
        <p class="muted center small">
            <?php if ((string)ALLOW_SIGNUP === '1'): ?><a href="signup.php">Create a workspace</a> · <?php endif; ?>
            <a href="platform.php">Platform admin</a>
        </p>
    </form>
</div>
</body>
</html>
