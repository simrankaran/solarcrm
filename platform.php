<?php
/**
 * Platform console (multi-tenant administration): workspaces, plans and limits, suspension, backups,
 * upgrades, platform administrators, platform audit log and system status.
 * Platform administrators are separate from workspace users.
 */
require __DIR__ . '/includes/bootstrap.php';
send_security_headers();
platform_ready();

$s = (string)($_GET['s'] ?? 'workspaces');
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost) verify_csrf();
$purl = static fn(string $sec = 'workspaces', array $p = []) => 'platform.php?' . http_build_query(['s' => $sec] + $p);

/* ---------- Sign in / out ---------- */
if ($s === 'logout' && $isPost) {
    platform_audit('Platform admin signed out');
    unset($_SESSION['pa_uid']);
    session_regenerate_id(true);
    redirect('platform.php');
}
if (!platform_admin()) {
    $error = '';
    if ($isPost && ($_POST['do'] ?? '') === 'login') {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $bucket = 'platform-login:' . client_ip();
        if (rate_peek($bucket, 900) >= (int)LOGIN_MAX_ATTEMPTS) {
            $error = 'Too many failed attempts. Wait 15 minutes.';
        } else {
            $a = prow('SELECT * FROM platform_admins WHERE email = ? AND is_active = 1', [$email]);
            if ($a && password_verify((string)($_POST['password'] ?? ''), $a['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['pa_uid'] = (int)$a['id'];
                memo_forget('platform_admin');
                pq('UPDATE platform_admins SET last_login = NOW() WHERE id = ?', [$a['id']]);
                if (platform_setting('app_url') === '') platform_setting_set('app_url', base_url());
                platform_audit('Platform admin signed in', null, null, $email);
                redirect('platform.php');
            }
            rate_hit($bucket, 900);
            platform_audit('Failed platform sign-in', null, null, $email);
            $error = 'Email or password is incorrect.';
        }
    }
    ?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Platform console · <?= e(APP_NAME) ?></title><link rel="stylesheet" href="assets/style.css?v=<?= APP_VERSION ?>"></head>
<body class="auth"><div class="auth-wrap single">
    <form class="auth-card" method="post" action="platform.php">
        <?= csrf_field() ?><input type="hidden" name="do" value="login">
        <div class="brand"><span class="brand-mark"><?= icon('building') ?></span><span><b>Platform console</b><small><?= e(APP_NAME) ?></small></span></div>
        <p class="muted">For the operator who manages all company workspaces. Company users sign in on the <a href="login.php">normal sign-in page</a>.</p>
        <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
        <div class="field"><label for="pe">Email</label><input id="pe" type="email" name="email" required autofocus></div>
        <div class="field"><label for="pp">Password</label><input id="pp" type="password" name="password" required></div>
        <button class="btn btn-primary btn-block" type="submit">Sign in</button>
    </form>
</div></body></html>
    <?php
    exit;
}
$admin = platform_admin();

/* ---------- Actions ---------- */
if ($isPost) {
    $do = (string)($_POST['do'] ?? '');
    $t = !empty($_POST['tid']) ? tenant_by_id((int)$_POST['tid']) : null;
    try {
        switch ($do) {
            case 'create':
                [$new, $errs] = create_tenant((string)($_POST['name'] ?? ''), (string)($_POST['slug'] ?? ''), (string)($_POST['admin_name'] ?? ''),
                    (string)($_POST['admin_email'] ?? ''), (string)($_POST['admin_password'] ?? ''), [
                        'plan' => mb_substr(trim((string)($_POST['plan'] ?? 'standard')), 0, 40),
                        'max_users' => (int)($_POST['max_users'] ?? 0) ?: null,
                        'max_storage_mb' => (int)($_POST['max_storage_mb'] ?? 0) ?: null,
                    ]);
                if (!$new) {
                    $_SESSION['pf_errors'] = $errs;
                    $_SESSION['pf_old'] = array_diff_key($_POST, ['admin_password' => 1, 'csrf' => 1]);
                    redirect($purl('new'));
                }
                flash('Workspace "' . $new['name'] . '" created with its own database (' . $new['db_name'] . ') and encryption key.');
                redirect($purl('workspace', ['id' => $new['id']]));
                break;
            case 'update':
                if (!$t) break;
                $slug = strtolower(trim((string)($_POST['slug'] ?? $t['slug'])));
                if ($slug !== $t['slug'] && (!valid_slug($slug) || tenant_by_slug($slug))) throw new RuntimeException('That workspace address is invalid or already taken.');
                $new = [
                    'name' => mb_substr(trim((string)($_POST['name'] ?? '')), 0, 150) ?: $t['name'], 'slug' => $slug,
                    'plan' => mb_substr(trim((string)($_POST['plan'] ?? '')), 0, 40) ?: null,
                    'max_users' => (int)($_POST['max_users'] ?? 0) ?: null, 'max_storage_mb' => (int)($_POST['max_storage_mb'] ?? 0) ?: null,
                    'notes' => mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 2000) ?: null,
                ];
                $changes = [];
                foreach ($new as $k => $v) if ((string)$t[$k] !== (string)$v) $changes[$k] = [(string)$t[$k], (string)$v];
                pq('UPDATE tenants SET name = ?, slug = ?, plan = ?, max_users = ?, max_storage_mb = ?, notes = ? WHERE id = ?', array_merge(array_values($new), [$t['id']]));
                if ($changes) platform_audit('Workspace updated', 'Workspace', (int)$t['id'], $t['slug'], $changes);
                flash('Workspace updated.');
                break;
            case 'suspend':
            case 'activate':
                if (!$t) break;
                pq('UPDATE tenants SET status = ? WHERE id = ?', [$do === 'suspend' ? 'suspended' : 'active', $t['id']]);
                platform_audit($do === 'suspend' ? 'Workspace suspended' : 'Workspace reactivated', 'Workspace', (int)$t['id'], $t['slug']);
                with_tenant($t, static fn() => audit($do === 'suspend' ? 'Workspace suspended by platform' : 'Workspace reactivated by platform', null, null, $admin['email'], null, 'system'));
                flash($do === 'suspend' ? 'Workspace suspended. Its users are signed out and its API keys stop working.' : 'Workspace reactivated.');
                break;
            case 'backup':
                if (!$t) break;
                $name = with_tenant($t, static function () { ensure_schema(); return backup_create('manual'); });
                platform_audit('Workspace backed up', 'Workspace', (int)$t['id'], $name);
                flash('Backup created: ' . $name);
                break;
            case 'migrate_all':
                $n = 0;
                foreach (prows('SELECT * FROM tenants') as $wt) { with_tenant($wt, static fn() => ensure_schema()); $n++; }
                platform_audit('Upgraded all workspace databases', null, null, $n . ' workspaces');
                flash($n . ' workspace databases are up to date.');
                break;
            case 'reset_admin':
                if (!$t) break;
                $email = strtolower(trim((string)($_POST['email'] ?? '')));
                $pass = (string)($_POST['password'] ?? '');
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 8) throw new RuntimeException('Enter a valid email and a password of at least 8 characters.');
                with_tenant($t, static function () use ($email, $pass) {
                    $role = (int)val('SELECT id FROM roles WHERE is_system = 1 ORDER BY id LIMIT 1');
                    $existing = row('SELECT id FROM users WHERE email = ?', [$email]);
                    if ($existing) {
                        q('UPDATE users SET password_hash = ?, role_id = ?, is_active = 1 WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $role, $existing['id']]);
                    } else {
                        q('INSERT INTO users (name, email, password_hash, role_id, is_active) VALUES (?, ?, ?, ?, 1)', ['Administrator', $email, password_hash($pass, PASSWORD_DEFAULT), $role]);
                    }
                    audit('Administrator access restored by platform', 'User', null, $email, null, 'security');
                });
                platform_audit('Workspace administrator access restored', 'Workspace', (int)$t['id'], $email);
                flash('Administrator access set for ' . $email . '.');
                break;
            case 'delete':
                if (!$t) break;
                if (($_POST['confirm'] ?? '') !== $t['slug']) throw new RuntimeException('Type the workspace address to confirm deletion.');
                $final = with_tenant($t, static function () { ensure_schema(); return backup_create('before deletion', false); });
                $finalPath = data_dir('tenants/' . $t['id'] . '/backups') . '/' . $final;
                $archive = data_dir('deleted') . '/' . $final;
                rename($finalPath, $archive);
                @rename($finalPath . '.sha256', $archive . '.sha256');
                pdo_connect($t['db_host'] ?: null)->exec('DROP DATABASE IF EXISTS `' . str_replace('`', '', $t['db_name']) . '`');
                rm_tree(data_dir('tenants/' . $t['id']));
                pq('UPDATE api_keys SET revoked_at = NOW() WHERE tenant_id = ? AND revoked_at IS NULL', [$t['id']]);
                pq('DELETE FROM tenants WHERE id = ?', [$t['id']]);
                platform_audit('Workspace deleted', 'Workspace', (int)$t['id'], $t['slug'] . ' · final backup kept at deleted/' . $final);
                flash('Workspace deleted. A final encrypted backup was kept in the "deleted" folder of the data directory.');
                redirect($purl());
                break;
            case 'platform_backup':
                flash('Platform database backed up: ' . platform_backup_create());
                break;
            case 'settings':
                $u = rtrim(trim((string)($_POST['app_url'] ?? '')), '/');
                if ($u !== '' && !preg_match('#^https?://#', $u)) throw new RuntimeException('The address must start with http:// or https://');
                $old = platform_setting('app_url');
                platform_setting_set('app_url', $u);
                if (!empty($_POST['rotate_cron'])) {
                    platform_setting_set('cron_token', bin2hex(random_bytes(24)));
                    platform_audit('Rotated scheduler / health token');
                }
                if ($old !== $u) platform_audit('Platform settings updated', null, null, null, ['App address' => [$old, $u]]);
                flash('Settings saved.');
                break;
            case 'admin_add':
                $email = strtolower(trim((string)($_POST['email'] ?? '')));
                $name = trim((string)($_POST['name'] ?? ''));
                $pass = (string)($_POST['password'] ?? '');
                if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 8) throw new RuntimeException('Enter a name, a valid email and a password of at least 8 characters.');
                if (pval('SELECT COUNT(*) FROM platform_admins WHERE email = ?', [$email])) throw new RuntimeException('That email is already a platform administrator.');
                pq('INSERT INTO platform_admins (name, email, password_hash) VALUES (?, ?, ?)', [$name, $email, password_hash($pass, PASSWORD_DEFAULT)]);
                platform_audit('Platform administrator added', null, null, $email);
                flash('Platform administrator added.');
                break;
            case 'admin_toggle':
                $pa = prow('SELECT * FROM platform_admins WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
                if ($pa && (int)$pa['id'] !== (int)$admin['id']) {
                    pq('UPDATE platform_admins SET is_active = 1 - is_active WHERE id = ?', [$pa['id']]);
                    platform_audit(((int)$pa['is_active'] ? 'Deactivated' : 'Reactivated') . ' platform administrator', null, null, $pa['email']);
                }
                break;
            case 'password':
                $cur = prow('SELECT password_hash FROM platform_admins WHERE id = ?', [$admin['id']]);
                $new = (string)($_POST['new'] ?? '');
                if (!password_verify((string)($_POST['current'] ?? ''), $cur['password_hash'])) throw new RuntimeException('Current password is incorrect.');
                if (strlen($new) < 8 || $new !== (string)($_POST['new2'] ?? '')) throw new RuntimeException('New passwords must match and have at least 8 characters.');
                pq('UPDATE platform_admins SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $admin['id']]);
                session_regenerate_id(true);
                platform_audit('Changed own platform password');
                flash('Password changed.');
                break;
            case 'verify_audit':
                $res = audit_verify(platform_db(), 'platform_audit');
                platform_audit('Verified platform audit log', null, null, $res['message']);
                flash(($res['ok'] ? 'Intact. ' : 'Tampering detected. ') . $res['message'], $res['ok'] ? 'success' : 'error');
                break;
        }
    } catch (Throwable $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect($_SERVER['REQUEST_URI'] ?? $purl());
}

if ($s === 'download' && ($t = tenant_by_id((int)($_GET['id'] ?? 0)))) {
    $path = with_tenant($t, static fn() => backup_path((string)($_GET['f'] ?? '')));
    if (!$path) { http_response_code(404); exit('Not found'); }
    platform_audit('Downloaded workspace backup', 'Workspace', (int)$t['id'], basename($path));
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . basename($path) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

/* ---------- Page ---------- */
$flashes = $_SESSION['flash'] ?? [];
unset($_SESSION['flash']);
$nav = ['workspaces' => ['Workspaces', 'building'], 'new' => ['New workspace', 'plus'], 'system' => ['System & backups', 'database'], 'admins' => ['Platform admins', 'users'], 'audit' => ['Platform audit log', 'log']];
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf" content="<?= csrf_token() ?>">
<title>Platform console · <?= e(APP_NAME) ?></title><link rel="stylesheet" href="assets/style.css?v=<?= APP_VERSION ?>"></head>
<body>
<div class="app">
    <aside class="sidebar platform" id="sidebar">
        <a class="brand" href="platform.php"><span class="brand-mark"><?= icon('building') ?></span><span><b>Platform</b><small><?= e(APP_NAME) ?> console</small></span></a>
        <nav>
            <div class="nav-group">Platform</div>
            <?php foreach ($nav as $k => [$label, $ic]): ?><a class="<?= $s === $k || ($s === 'workspace' && $k === 'workspaces') ? 'active' : '' ?>" href="<?= e($purl($k)) ?>"><?= icon($ic) ?><span><?= e($label) ?></span></a><?php endforeach; ?>
            <div class="nav-group">Apps</div>
            <a href="login.php"><?= icon('logout') ?><span>Workspace sign-in</span></a>
        </nav>
    </aside>
    <div class="main">
        <header class="topbar">
            <button class="menu-btn" type="button" id="menu-btn" aria-label="Menu"><?= icon('log') ?></button>
            <div class="top-actions">
                <span class="user-chip"><span class="avatar"><?= e(strtoupper(mb_substr($admin['name'], 0, 1))) ?></span><span><b><?= e($admin['name']) ?></b><small>Platform administrator</small></span></span>
                <form method="post" action="<?= e($purl('logout')) ?>"><?= csrf_field() ?><button class="icon-btn" type="submit" title="Sign out"><?= icon('logout') ?></button></form>
            </div>
        </header>
        <main class="content">
            <?php foreach ($flashes as $fl): ?><div class="alert alert-<?= e($fl['type']) ?>"><?= e($fl['message']) ?></div><?php endforeach; ?>

<?php if ($s === 'new'):
    $errs = $_SESSION['pf_errors'] ?? [];
    $old = $_SESSION['pf_old'] ?? [];
    unset($_SESSION['pf_errors'], $_SESSION['pf_old']); ?>
    <div class="page-head"><div><h1>New workspace</h1><p class="muted">Creates a separate database, a separate encryption key and the first administrator for a solar company.</p></div></div>
    <?php if ($errs): ?><div class="alert alert-error"><ul><?php foreach ($errs as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <form class="card form-card" method="post" action="<?= e($purl('new')) ?>" autocomplete="off">
        <?= csrf_field() ?><input type="hidden" name="do" value="create">
        <div class="form-grid">
            <div class="field"><label>Company name *</label><input name="name" required value="<?= e($old['name'] ?? '') ?>"></div>
            <div class="field"><label>Workspace address *</label><input name="slug" required value="<?= e($old['slug'] ?? '') ?>" placeholder="bright-solar"><small>Used at sign-in. Lowercase letters, numbers, dashes.</small></div>
            <div class="field"><label>Administrator name *</label><input name="admin_name" required value="<?= e($old['admin_name'] ?? '') ?>"></div>
            <div class="field"><label>Administrator email *</label><input type="email" name="admin_email" required value="<?= e($old['admin_email'] ?? '') ?>"></div>
            <div class="field"><label>Administrator password *</label><input type="password" name="admin_password" minlength="8" required><small>Share it securely; they should change it after signing in.</small></div>
            <div class="field"><label>Plan</label><input name="plan" value="<?= e($old['plan'] ?? 'standard') ?>"></div>
            <div class="field"><label>Max active users</label><input type="number" min="0" name="max_users" value="<?= e($old['max_users'] ?? '') ?>" placeholder="unlimited"></div>
            <div class="field"><label>File storage limit (MB)</label><input type="number" min="0" name="max_storage_mb" value="<?= e($old['max_storage_mb'] ?? '') ?>" placeholder="unlimited"></div>
        </div>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Create workspace</button></div>
    </form>

<?php elseif ($s === 'workspace' && ($t = tenant_by_id((int)($_GET['id'] ?? 0)))):
    $st = tenant_stats($t);
    $backups = with_tenant($t, static fn() => backup_list()); ?>
    <div class="page-head">
        <div><a class="crumb" href="<?= e($purl()) ?>">← Workspaces</a><h1><?= e($t['name']) ?> <?= badge(ucfirst($t['status'])) ?></h1>
            <p class="muted">Address <b><?= e($t['slug']) ?></b> · database <code><?= e($t['db_name']) ?></code> · created <?= e(fdate($t['created_at'])) ?></p></div>
        <div class="actions">
            <form method="post" action=""><?= csrf_field() ?><input type="hidden" name="tid" value="<?= (int)$t['id'] ?>"><input type="hidden" name="do" value="backup"><button class="btn" type="submit">Back up now</button></form>
            <?php if ($t['status'] === 'active'): ?>
                <form method="post" action="" data-confirm="Suspend this workspace? Its users are signed out immediately."><?= csrf_field() ?><input type="hidden" name="tid" value="<?= (int)$t['id'] ?>"><input type="hidden" name="do" value="suspend"><button class="btn btn-danger" type="submit">Suspend</button></form>
            <?php else: ?>
                <form method="post" action=""><?= csrf_field() ?><input type="hidden" name="tid" value="<?= (int)$t['id'] ?>"><input type="hidden" name="do" value="activate"><button class="btn btn-success" type="submit">Reactivate</button></form>
            <?php endif; ?>
        </div>
    </div>
    <?php stat_row([
        'Active users' => ($st['users'] ?? '–') . ($t['max_users'] ? ' <small class="muted">/ ' . (int)$t['max_users'] . '</small>' : ''),
        'Leads' => number_format((int)$st['leads']), 'Customers' => number_format((int)$st['customers']),
        'Database' => e($st['db_mb']) . ' MB', 'Files' => e($st['files_mb']) . ' MB' . ($t['max_storage_mb'] ? ' <small class="muted">/ ' . (int)$t['max_storage_mb'] . '</small>' : ''),
        'Schema' => 'v' . e($st['schema']), 'Last activity' => $t['last_activity_at'] ? e(fdatetime($t['last_activity_at'])) : '–',
    ]); ?>
    <?php if ($st['error']): ?><div class="alert alert-error"><?= e($st['error']) ?></div><?php endif; ?>
    <div class="grid-2">
        <form class="card form-card" method="post" action="">
            <?= csrf_field() ?><input type="hidden" name="tid" value="<?= (int)$t['id'] ?>"><input type="hidden" name="do" value="update">
            <h3 class="card-title">Details and limits</h3>
            <div class="form-grid">
                <div class="field"><label>Company name</label><input name="name" value="<?= e($t['name']) ?>"></div>
                <div class="field"><label>Workspace address</label><input name="slug" value="<?= e($t['slug']) ?>"></div>
                <div class="field"><label>Plan</label><input name="plan" value="<?= e($t['plan']) ?>"></div>
                <div class="field"><label>Max active users</label><input type="number" min="0" name="max_users" value="<?= e($t['max_users']) ?>" placeholder="unlimited"></div>
                <div class="field"><label>File storage limit (MB)</label><input type="number" min="0" name="max_storage_mb" value="<?= e($t['max_storage_mb']) ?>" placeholder="unlimited"></div>
                <div class="field full"><label>Internal notes</label><textarea name="notes" rows="3"><?= e($t['notes']) ?></textarea></div>
            </div>
            <button class="btn btn-primary" type="submit">Save</button>
        </form>
        <div>
            <form class="card form-card" method="post" action="" autocomplete="off">
                <?= csrf_field() ?><input type="hidden" name="tid" value="<?= (int)$t['id'] ?>"><input type="hidden" name="do" value="reset_admin">
                <h3 class="card-title">Restore administrator access</h3>
                <p class="muted small">If the company is locked out: sets the password and the Administrator role for this email (creating the user if needed). Recorded in both audit logs.</p>
                <div class="form-grid"><div class="field"><input type="email" name="email" placeholder="admin email" required></div><div class="field"><input type="password" name="password" placeholder="new password" minlength="8" required></div></div>
                <button class="btn" type="submit">Set access</button>
            </form>
            <form class="card form-card" method="post" action="" data-confirm="Delete this workspace permanently? Its database and files are removed. A final encrypted backup is kept.">
                <?= csrf_field() ?><input type="hidden" name="tid" value="<?= (int)$t['id'] ?>"><input type="hidden" name="do" value="delete">
                <h3 class="card-title text-red">Delete workspace</h3>
                <div class="field"><label>Type <b><?= e($t['slug']) ?></b> to confirm</label><input name="confirm" autocomplete="off" required></div>
                <button class="btn btn-danger" type="submit">Delete permanently</button>
            </form>
        </div>
    </div>
    <div class="card">
        <h3 class="card-title">Backups <span class="count"><?= count($backups) ?></span></h3>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>File</th><th>Created</th><th>Type</th><th class="num">Records</th><th class="num">Size</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($backups as $b): $h = $b['header'] ?? []; ?>
                <tr><td><small><code><?= e($b['name']) ?></code></small></td><td><?= e(fdatetime($h['created_at'] ?? '')) ?></td><td><?= e(ucfirst((string)($h['reason'] ?? ''))) ?></td>
                    <td class="num"><?= number_format((int)($h['rows'] ?? 0)) ?></td><td class="num"><?= e(number_format($b['size'] / 1048576, 2)) ?> MB</td>
                    <td class="row-actions"><a href="<?= e($purl('download', ['id' => $t['id'], 'f' => $b['name']])) ?>">Download</a></td></tr>
            <?php endforeach; ?>
            <?php if (!$backups): ?><tr><td colspan="6" class="muted">No backups yet.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
        <p class="muted small">To restore, sign in to the workspace as an administrator and use Backup &amp; Restore, or ask its administrator to.</p>
    </div>

<?php elseif ($s === 'system'):
    $cronLast = (int)platform_setting('cron_last', '0');
    $pb = glob(data_dir('platform/backups') . '/*.scbk') ?: [];
    rsort($pb);
    $keyFile = (string)MASTER_KEY !== '' ? 'environment variable SOLAR_MASTER_KEY' : str_replace('\\', '/', DATA_DIR) . '/keys/master.key';
    $insideWebRoot = str_starts_with(str_replace('\\', '/', realpath(DATA_DIR) ?: DATA_DIR), str_replace('\\', '/', __DIR__)); ?>
    <div class="page-head"><div><h1>System &amp; backups</h1><p class="muted">Scheduler, encryption keys, platform backups and monitoring.</p></div>
        <div class="actions">
            <form method="post" action=""><?= csrf_field() ?><input type="hidden" name="do" value="migrate_all"><button class="btn" type="submit">Upgrade all workspace databases</button></form>
            <form method="post" action=""><?= csrf_field() ?><input type="hidden" name="do" value="platform_backup"><button class="btn btn-primary" type="submit">Back up platform database</button></form>
        </div>
    </div>
    <?php stat_row([
        'Version' => e(APP_VERSION), 'PHP' => e(PHP_VERSION),
        'Background jobs last ran' => $cronLast ? e(fdatetime(date('Y-m-d H:i:s', $cronLast))) . ($cronLast < time() - 900 ? ' <span class="text-red">late</span>' : '') : '<span class="text-red">never</span>',
        'Free disk space' => e(round(disk_free_space(DATA_DIR) / 1073741824, 1)) . ' GB',
        'Workspaces' => (int)pval('SELECT COUNT(*) FROM tenants'),
    ]); ?>
    <div class="grid-2">
        <div class="card">
            <h3 class="card-title">Encryption</h3>
            <p>Master key: <code><?= e($keyFile) ?></code></p>
            <div class="alert alert-error">Keep a copy of the master key somewhere safe and separate from your backups (for example a password manager). Without it, encrypted fields, files and every backup are unreadable.</div>
            <?php if ($insideWebRoot): ?><p class="text-red small">The private data folder (<?= e(DATA_DIR) ?>) is inside the web root. It is protected by .htaccess on Apache, but for production set DATA_DIR in config.local.php to a folder outside the web root.</p><?php endif; ?>
            <p class="muted small">Each workspace has its own data key, stored wrapped (encrypted) by the master key. Encrypted: tax numbers, electricity consumer numbers, payment references, bank details, SMTP passwords, webhook secrets and all uploaded documents. Passwords are hashed with bcrypt; API keys are stored as SHA-256 fingerprints.</p>
        </div>
        <form class="card form-card" method="post" action="">
            <?= csrf_field() ?><input type="hidden" name="do" value="settings">
            <h3 class="card-title">Scheduler and monitoring</h3>
            <div class="field"><label>Public address of this app</label><input name="app_url" value="<?= e(platform_setting('app_url')) ?>" placeholder="https://crm.example.com"><small>Used in email links, webhooks and website form code.</small></div>
            <p class="small">Scheduler URL (every 5 minutes): <code><?= e(base_url() . '/cron.php?token=' . platform_setting('cron_token')) ?></code></p>
            <p class="small">Or command line: <code>php <?= e(str_replace('\\', '/', __DIR__)) ?>/cron.php</code></p>
            <p class="small">Health check: <code><?= e(base_url()) ?>/health.php</code> (details: <code>?token=…</code> same token)</p>
            <label class="check"><input type="checkbox" name="rotate_cron" value="1"> Generate a new scheduler / health token</label>
            <button class="btn" type="submit">Save</button>
        </form>
    </div>
    <div class="card">
        <h3 class="card-title">Platform database backups</h3>
        <p class="muted small">Contains the workspace list, wrapped data keys, API key fingerprints and platform admins. Taken automatically every day; the newest 14 are kept in <code><?= e(str_replace('\\', '/', DATA_DIR)) ?>/platform/backups</code>.</p>
        <ul class="list"><?php foreach (array_slice($pb, 0, 10) as $f): ?><li><code><?= e(basename($f)) ?></code><small class="muted"><?= e(number_format(filesize($f) / 1024)) ?> KB · <?= e(fdatetime(date('Y-m-d H:i:s', filemtime($f)))) ?></small></li><?php endforeach; ?>
        <?php if (!$pb): ?><li class="muted">None yet.</li><?php endif; ?></ul>
    </div>

<?php elseif ($s === 'admins'):
    $admins = prows('SELECT * FROM platform_admins ORDER BY id'); ?>
    <div class="page-head"><div><h1>Platform administrators</h1><p class="muted">People who can create, suspend and delete workspaces.</p></div></div>
    <div class="grid-2">
        <div class="card"><div class="table-wrap"><table class="table">
            <thead><tr><th>Name</th><th>Email</th><th>Last sign-in</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($admins as $pa): ?>
                <tr><td><?= e($pa['name']) ?></td><td><?= e($pa['email']) ?></td><td><?= e(fdatetime($pa['last_login'])) ?></td><td><?= badge((int)$pa['is_active'] ? 'Active' : 'Off') ?></td>
                    <td class="row-actions"><?php if ((int)$pa['id'] !== (int)$admin['id']): ?><form method="post" action=""><?= csrf_field() ?><input type="hidden" name="do" value="admin_toggle"><input type="hidden" name="id" value="<?= (int)$pa['id'] ?>"><button class="link" type="submit"><?= (int)$pa['is_active'] ? 'Deactivate' : 'Reactivate' ?></button></form><?php else: ?><span class="muted">you</span><?php endif; ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div></div>
        <div>
            <form class="card form-card" method="post" action="" autocomplete="off">
                <?= csrf_field() ?><input type="hidden" name="do" value="admin_add">
                <h3 class="card-title">Add an administrator</h3>
                <div class="field"><input name="name" placeholder="Name" required></div>
                <div class="field"><input type="email" name="email" placeholder="Email" required></div>
                <div class="field"><input type="password" name="password" placeholder="Password (min. 8)" minlength="8" required></div>
                <button class="btn" type="submit">Add</button>
            </form>
            <form class="card form-card" method="post" action="" autocomplete="off">
                <?= csrf_field() ?><input type="hidden" name="do" value="password">
                <h3 class="card-title">Change my password</h3>
                <div class="field"><input type="password" name="current" placeholder="Current password" required></div>
                <div class="field"><input type="password" name="new" placeholder="New password" minlength="8" required></div>
                <div class="field"><input type="password" name="new2" placeholder="Repeat new password" minlength="8" required></div>
                <button class="btn" type="submit">Change password</button>
            </form>
        </div>
    </div>

<?php elseif ($s === 'audit'):
    $logs = prows('SELECT * FROM platform_audit ORDER BY id DESC LIMIT 300'); ?>
    <div class="page-head"><div><h1>Platform audit log</h1><p class="muted">Everything done in this console. Hash-chained like workspace audit logs.</p></div>
        <div class="actions"><form method="post" action=""><?= csrf_field() ?><input type="hidden" name="do" value="verify_audit"><button class="btn" type="submit"><?= icon('shield') ?> Verify integrity</button></form></div></div>
    <div class="card"><div class="table-wrap"><table class="table audit-table">
        <thead><tr><th>When</th><th>Admin</th><th>Action</th><th>Details</th><th>IP</th></tr></thead>
        <tbody>
        <?php foreach ($logs as $l): $ch = json_decode((string)$l['changes'], true) ?: []; ?>
            <tr><td class="nowrap"><?= e(fdatetime($l['created_at'])) ?></td><td><?= e($l['user_name']) ?></td><td><?= e($l['action']) ?></td>
                <td class="wrap"><?= e($l['summary']) ?><?php if ($ch): ?><details><summary><?= count($ch) ?> change(s)</summary><table class="diff"><?php foreach ($ch as $k => $pair): [$b, $a] = array_pad((array)$pair, 2, ''); ?><tr><td><?= e($k) ?></td><td class="old"><?= e($b) ?></td><td>→</td><td class="new"><?= e($a) ?></td></tr><?php endforeach; ?></table></details><?php endif; ?></td>
                <td><small><?= e($l['ip']) ?></small></td></tr>
        <?php endforeach; ?>
        <?php if (!$logs): ?><tr><td colspan="5" class="muted">Nothing yet.</td></tr><?php endif; ?>
        </tbody>
    </table></div></div>

<?php else:
    $tenants = prows('SELECT * FROM tenants ORDER BY id');
    $stats = [];
    foreach ($tenants as $t) $stats[$t['id']] = tenant_stats($t); ?>
    <div class="page-head"><div><h1>Workspaces</h1><p class="muted">Each solar company has its own database and encryption key.</p></div>
        <div class="actions"><a class="btn btn-primary" href="<?= e($purl('new')) ?>"><?= icon('plus') ?> New workspace</a></div></div>
    <?php stat_row([
        'Workspaces' => count($tenants),
        'Active' => count(array_filter($tenants, static fn($t) => $t['status'] === 'active')),
        'Active users' => array_sum(array_map(static fn($s) => (int)$s['users'], $stats)),
        'Leads' => number_format(array_sum(array_map(static fn($s) => (int)$s['leads'], $stats))),
        'Storage' => e(number_format(array_sum(array_map(static fn($s) => (float)$s['db_mb'] + (float)$s['files_mb'], $stats)), 1)) . ' MB',
    ]); ?>
    <div class="card"><div class="table-wrap"><table class="table">
        <thead><tr><th>Workspace</th><th>Address</th><th>Plan</th><th class="num">Users</th><th class="num">Leads</th><th class="num">Data</th><th>Last activity</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($tenants as $t): $st = $stats[$t['id']]; ?>
            <tr><td><a class="strong" href="<?= e($purl('workspace', ['id' => $t['id']])) ?>"><?= e($t['name']) ?></a><small class="muted block"><?= e($t['db_name']) ?></small></td>
                <td><code><?= e($t['slug']) ?></code></td><td><?= e($t['plan']) ?></td>
                <td class="num"><?= $st['users'] ?? '–' ?><?= $t['max_users'] ? '<small class="muted">/' . (int)$t['max_users'] . '</small>' : '' ?></td>
                <td class="num"><?= number_format((int)$st['leads']) ?></td>
                <td class="num"><?= e(number_format((float)$st['db_mb'] + (float)$st['files_mb'], 1)) ?> MB</td>
                <td><?= $t['last_activity_at'] ? e(fdatetime($t['last_activity_at'])) : '<span class="muted">–</span>' ?></td>
                <td><?= badge(ucfirst($t['status'])) ?><?= $st['error'] ? ' <span class="text-red" title="' . e($st['error']) . '">!</span>' : '' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div></div>
<?php endif; ?>
        </main>
    </div>
</div>
<script src="assets/app.js?v=<?= APP_VERSION ?>"></script>
</body>
</html>
