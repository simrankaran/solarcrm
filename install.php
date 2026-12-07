<?php
/**
 * First-time setup: creates the platform database, the first company workspace (with its own database and
 * encryption key) and the first administrator, who is also the platform owner.
 * Upgrading from version 1? Nothing to do here: the old database is adopted automatically as workspace "main".
 * The installer refuses to run once any workspace exists.
 */
require __DIR__ . '/includes/bootstrap.php';
send_security_headers();
platform_ready();
if ((int)pval('SELECT COUNT(*) FROM tenants') > 0) redirect('login.php');

$errors = [];
$in = ['company' => '', 'slug' => '', 'name' => '', 'email' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    foreach ($in as $k => $_) $in[$k] = trim((string)($_POST[$k] ?? ''));
    $in['slug'] = strtolower($in['slug'] ?: slugify($in['company']));
    $password = (string)($_POST['password'] ?? '');
    if ($password !== (string)($_POST['password2'] ?? '')) $errors[] = 'The two passwords do not match.';
    if (!$errors) {
        [$tenant, $errors] = create_tenant($in['company'], $in['slug'], $in['name'], $in['email'], $password);
        if ($tenant) {
            if (!(int)pval('SELECT COUNT(*) FROM platform_admins')) {
                pq('INSERT INTO platform_admins (name, email, password_hash) VALUES (?, ?, ?)', [$in['name'], strtolower($in['email']), password_hash($password, PASSWORD_DEFAULT)]);
            }
            platform_setting_set('app_url', base_url());
            set_tenant($tenant);
            $uid = (int)val('SELECT MIN(id) FROM users');
            session_regenerate_id(true);
            $_SESSION['uid'] = $uid;
            $_SESSION['tid'] = (int)$tenant['id'];
            $_SESSION['last_seen'] = time();
            $GLOBALS['AUTH_UID'] = $uid;
            audit('Signed in', 'User', $uid, $in['email'] . ' (setup)', null, 'auth');
            redirect('index.php');
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Set up <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="assets/style.css?v=<?= APP_VERSION ?>">
</head>
<body class="auth">
<div class="auth-wrap single">
    <form class="auth-card" method="post" action="install.php" autocomplete="off">
        <?= csrf_field() ?>
        <h2>Set up <?= e(APP_NAME) ?></h2>
        <p class="muted">This creates your company workspace and your administrator account. You become the platform owner too, so you can add more companies later.</p>
        <?php foreach ($errors as $er): ?><div class="alert alert-error"><?= e($er) ?></div><?php endforeach; ?>
        <div class="field"><label for="company">Company name</label><input id="company" name="company" value="<?= e($in['company']) ?>" required></div>
        <div class="field"><label for="slug">Workspace address</label><input id="slug" name="slug" value="<?= e($in['slug']) ?>" placeholder="e.g. bright-solar" pattern="[a-z0-9][a-z0-9-]*[a-z0-9]"><small>Lowercase letters, numbers and dashes. Used to sign in.</small></div>
        <div class="field"><label for="name">Your name</label><input id="name" name="name" value="<?= e($in['name']) ?>" required></div>
        <div class="field"><label for="email">Your email</label><input id="email" type="email" name="email" value="<?= e($in['email']) ?>" required></div>
        <div class="field"><label for="password">Password</label><input id="password" type="password" name="password" minlength="8" required></div>
        <div class="field"><label for="password2">Repeat password</label><input id="password2" type="password" name="password2" minlength="8" required></div>
        <button class="btn btn-primary btn-block" type="submit">Create workspace</button>
        <p class="muted small">MySQL: <?= e(DB_USER) ?>@<?= e(DB_HOST) ?>:<?= e(DB_PORT) ?>. Private data folder: <?= e(DATA_DIR) ?></p>
    </form>
</div>
</body>
</html>
