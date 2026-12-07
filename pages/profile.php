<?php
$u = user();
$errors = [];
if ($isPost) {
    $name = trim((string)($_POST['name'] ?? ''));
    $phone = trim((string)($_POST['phone'] ?? ''));
    $current = (string)($_POST['current_password'] ?? '');
    $new = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    if ($name === '') $errors[] = 'Name is required.';
    if ($new !== '') {
        $hash = (string)val('SELECT password_hash FROM users WHERE id = ?', [$u['id']]);
        if (!password_verify($current, $hash)) $errors[] = 'Your current password is incorrect.';
        if (strlen($new) < 8) $errors[] = 'The new password must be at least 8 characters.';
        if ($new !== $confirm) $errors[] = 'The new passwords do not match.';
    }
    if (!$errors) {
        q('UPDATE users SET name = ?, phone = ? WHERE id = ?', [mb_substr($name, 0, 120), mb_substr($phone, 0, 30), $u['id']]);
        if ($new !== '') {
            q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
            session_regenerate_id(true);
        }
        flash($new !== '' ? 'Profile and password updated.' : 'Profile updated.');
        redirect(url('profile'));
    }
}
layout_header('My profile', 'profile');
?>
<div class="page-head"><div><h1>My profile</h1><p class="muted"><?= e($u['email']) ?> · <?= e($u['role_name'] ?? 'No role') ?></p></div></div>
<?php if ($errors): ?><div class="alert alert-error"><ul><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post" action="<?= e(url('profile')) ?>" class="card form-card narrow" autocomplete="off">
    <?= csrf_field() ?>
    <div class="form-grid">
        <div class="field"><label for="name">Full name</label><input id="name" type="text" name="name" value="<?= e($_POST['name'] ?? $u['name']) ?>" required maxlength="120"></div>
        <div class="field"><label for="phone">Phone</label><input id="phone" type="tel" name="phone" value="<?= e($_POST['phone'] ?? $u['phone']) ?>" maxlength="30"></div>
    </div>
    <h3 class="section-title">Change password</h3>
    <div class="form-grid">
        <div class="field full"><label for="cp">Current password</label><input id="cp" type="password" name="current_password" autocomplete="current-password"></div>
        <div class="field"><label for="np">New password</label><input id="np" type="password" name="new_password" autocomplete="new-password"><small>Minimum 8 characters. Leave empty to keep your password.</small></div>
        <div class="field"><label for="np2">Confirm new password</label><input id="np2" type="password" name="confirm_password" autocomplete="new-password"></div>
    </div>
    <div class="form-actions"><button class="btn btn-primary" type="submit">Save</button></div>
</form>
<div class="card">
    <h3 class="card-title">Your access · <?= e($u['role_name'] ?? 'No role') ?></h3>
    <?php if (!$u['role_id']): ?>
        <p class="muted">You have no role yet, so you can only see the dashboard and calendar. Ask an administrator to assign one.</p>
    <?php else: perm_matrix(load_role_perms((int)$u['role_id']), false, is_admin()); endif; ?>
</div>
<?php layout_footer(); ?>
