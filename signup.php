<?php
/* Self-service workspace sign-up. Off unless ALLOW_SIGNUP is 1 (config.local.php or SOLAR_ALLOW_SIGNUP). */
require __DIR__ . '/includes/bootstrap.php';
send_security_headers();
platform_ready();
if ((string)ALLOW_SIGNUP !== '1') redirect('login.php');

$errors = [];
$in = ['company' => '', 'slug' => '', 'name' => '', 'email' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (rate_hit('signup:' . client_ip(), 3600) > 3) {
        $errors[] = 'Too many sign-ups from your network. Please try again later.';
    } else {
        foreach ($in as $k => $_) $in[$k] = trim((string)($_POST[$k] ?? ''));
        $in['slug'] = strtolower($in['slug'] ?: slugify($in['company']));
        [$tenant, $errors] = create_tenant($in['company'], $in['slug'], $in['name'], $in['email'], (string)($_POST['password'] ?? ''), ['plan' => 'trial']);
        if ($tenant) {
            set_tenant($tenant);
            $uid = (int)val('SELECT MIN(id) FROM users');
            session_regenerate_id(true);
            $_SESSION['uid'] = $uid;
            $_SESSION['tid'] = (int)$tenant['id'];
            $_SESSION['last_seen'] = time();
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
    <title>Create a workspace · <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="assets/style.css?v=<?= APP_VERSION ?>">
</head>
<body class="auth">
<div class="auth-wrap single">
    <form class="auth-card" method="post" action="signup.php" autocomplete="off">
        <?= csrf_field() ?>
        <h2>Create your workspace</h2>
        <p class="muted">Your company gets its own private, encrypted database.</p>
        <?php foreach ($errors as $er): ?><div class="alert alert-error"><?= e($er) ?></div><?php endforeach; ?>
        <div class="field"><label for="company">Company name</label><input id="company" name="company" value="<?= e($in['company']) ?>" required></div>
        <div class="field"><label for="slug">Workspace address</label><input id="slug" name="slug" value="<?= e($in['slug']) ?>" placeholder="your-company"></div>
        <div class="field"><label for="name">Your name</label><input id="name" name="name" value="<?= e($in['name']) ?>" required></div>
        <div class="field"><label for="email">Email</label><input id="email" type="email" name="email" value="<?= e($in['email']) ?>" required></div>
        <div class="field"><label for="password">Password</label><input id="password" type="password" name="password" minlength="8" required></div>
        <button class="btn btn-primary btn-block" type="submit">Create workspace</button>
        <p class="muted center small"><a href="login.php">I already have an account</a></p>
    </form>
</div>
</body>
</html>
