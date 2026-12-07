<?php
/* Roles & Permissions: list, create, copy, edit and delete roles. Included from index.php. */
$cat = perm_catalog();
$errors = [];
$posted = null;

/** Read the permission grid from the submitted form: key => [actions[], scope]. */
$readMatrix = static function () use ($cat): array {
    $grid = is_array($_POST['perm'] ?? null) ? $_POST['perm'] : [];
    $scopes = is_array($_POST['scope'] ?? null) ? $_POST['scope'] : [];
    $perms = [];
    foreach ($cat as $key => [, , $actions, $scoped]) {
        $row = is_array($grid[$key] ?? null) ? $grid[$key] : [];
        $selected = array_values(array_filter($actions, static fn($act) => !empty($row[$act])));
        if ($selected) {
            $perms[$key] = [$selected, $scoped && is_string($scopes[$key] ?? null) ? $scopes[$key] : 'all'];
        }
    }
    return $perms;
};

if ($isPost) {
    $role = $id ? row('SELECT * FROM roles WHERE id = ?', [$id]) : null;
    if ($id && !$role) redirect(url('roles'));
    if ($role && (int)$role['is_system'] === 1) {
        flash('The Administrator role always has full access and cannot be changed or deleted.', 'error');
        redirect(url('roles'));
    }
    if ($a === 'delete') {
        $n = (int)val('SELECT COUNT(*) FROM users WHERE role_id = ?', [$id]);
        if ($n) {
            flash('Move the ' . $n . ' user' . ($n === 1 ? '' : 's') . ' with this role to another role first.', 'error');
        } else {
            q('DELETE FROM role_permissions WHERE role_id = ?', [$id]);
            q('DELETE FROM roles WHERE id = ?', [$id]);
            audit('Deleted role', 'Role', $id, $role['name'], null, 'security');
            flash('Role deleted.');
        }
        redirect(url('roles'));
    }
    $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 60);
    $desc = mb_substr(trim((string)($_POST['description'] ?? '')), 0, 250);
    $perms = $readMatrix();
    if ($name === '') $errors[] = 'Role name is required.';
    elseif (val('SELECT COUNT(*) FROM roles WHERE name = ? AND id <> ?', [$name, $id])) $errors[] = 'Another role already has this name.';
    if (!$errors) {
        $before = $role ? load_role_perms($id) : [];
        $pdo = db();
        $pdo->beginTransaction();
        try {
            if ($id) {
                q('UPDATE roles SET name = ?, description = ? WHERE id = ?', [$name, $desc ?: null, $id]);
            } else {
                q('INSERT INTO roles (name, description, is_system) VALUES (?, ?, 0)', [$name, $desc ?: null]);
                $id = (int)$pdo->lastInsertId();
            }
            save_role_perms($id, $perms);
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        $users = (int)val('SELECT COUNT(*) FROM users WHERE role_id = ?', [$id]);
        // Record exactly which permissions changed.
        $describe = static function (?array $p) use ($cat) {
            if (!$p || !$p[0]) return 'none';
            return implode(', ', $p[0]) . (($p[1] ?? 'all') !== 'all' ? ' (' . strtolower(SCOPES[$p[1]] ?? $p[1]) . ')' : '');
        };
        $after = load_role_perms($id);
        $changes = [];
        if ($role && $role['name'] !== $name) $changes['Name'] = [$role['name'], $name];
        foreach ($cat as $key => [$label]) {
            $b = $describe($before[$key] ?? null);
            $a = $describe($after[$key] ?? null);
            if ($b !== $a) $changes[$label] = [$b, $a];
        }
        audit($role ? 'Updated role permissions' : 'Created role', 'Role', $id, $name . ($users ? ' (' . $users . ' users)' : ''), $changes, 'security');
        flash('Role saved.' . ($users ? ' The change applies to ' . $users . ' user' . ($users === 1 ? '' : 's') . ' straight away.' : ''));
        redirect(url('roles'));
    }
    $posted = ['name' => $name, 'description' => $desc, 'perms' => $perms];
    $a = $id ? 'edit' : 'new';
}

layout_header('Roles & Permissions', 'roles');

if (in_array($a, ['new', 'edit', 'view'], true)) {
    $role = $id ? row('SELECT * FROM roles WHERE id = ?', [$id]) : null;
    if ($id && !$role) {
        echo '<div class="card empty"><p>Role not found.</p><a class="btn" href="' . e(url('roles')) . '">Back to roles</a></div>';
        layout_footer();
        return;
    }
    $locked = $role && (int)$role['is_system'] === 1;
    $copyFrom = !$role && isset($_GET['copy']) ? row('SELECT * FROM roles WHERE id = ?', [(int)$_GET['copy']]) : null;
    if ($posted) {
        [$name, $desc, $perms] = [$posted['name'], $posted['description'], $posted['perms']];
    } elseif ($role) {
        [$name, $desc, $perms] = [$role['name'], (string)$role['description'], load_role_perms($id)];
    } elseif ($copyFrom) {
        $name = 'Copy of ' . $copyFrom['name'];
        $desc = (string)$copyFrom['description'];
        $perms = (int)$copyFrom['is_system'] === 1
            ? array_map(static fn($d) => [$d[2], 'all'], $cat)
            : load_role_perms((int)$copyFrom['id']);
    } else {
        [$name, $desc, $perms] = ['', '', []];
    }
    $userCount = $role ? (int)val('SELECT COUNT(*) FROM users WHERE role_id = ?', [$id]) : 0;
    ?>
    <div class="page-head">
        <div>
            <a class="crumb" href="<?= e(url('roles')) ?>">← Roles &amp; Permissions</a>
            <h1><?= $role ? e($role['name']) : 'New role' ?><?= $locked ? ' ' . badge('Built-in') : '' ?></h1>
            <?php if ($role): ?><p class="muted"><a href="<?= e(url('users', ['f_role_id' => $id])) ?>"><?= $userCount ?> user<?= $userCount === 1 ? '' : 's' ?></a> with this role</p><?php endif; ?>
        </div>
        <?php if ($role): ?>
            <div class="actions">
                <a class="btn" href="<?= e(url('roles', ['a' => 'new', 'copy' => $id])) ?>">Duplicate</a>
                <?php if (!$locked && !$userCount): ?><?= post_button(url('roles', ['a' => 'delete', 'id' => $id]), 'Delete', 'btn btn-danger', 'Delete the role "' . $role['name'] . '"?') ?><?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($errors): ?>
        <div class="alert alert-error"><b>Please fix the following:</b><ul><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <?php if ($locked): ?>
        <div class="card">
            <p>The <b>Administrator</b> role always has full access to every module and every record, and cannot be edited or deleted. This guarantees someone can always manage users and roles.</p>
            <p class="muted">To build a powerful role with a few limits, click <b>Duplicate</b> and edit the copy.</p>
            <?php perm_matrix([], false, true); ?>
        </div>
    <?php else: ?>
        <form method="post" action="<?= e(url('roles', ['a' => 'save'] + ($role ? ['id' => $id] : []))) ?>" class="card form-card wide" autocomplete="off">
            <?= csrf_field() ?>
            <div class="form-grid">
                <div class="field"><label for="r_name">Role name <span class="req">*</span></label><input id="r_name" type="text" name="name" value="<?= e($name) ?>" maxlength="60" required></div>
                <div class="field"><label for="r_desc">Description</label><input id="r_desc" type="text" name="description" value="<?= e($desc) ?>" maxlength="250" placeholder="What this role is for"></div>
            </div>
            <div class="matrix-head">
                <h3 class="section-title">Permissions</h3>
                <div class="actions">
                    <button type="button" class="btn btn-sm" data-preset="all">Full access</button>
                    <button type="button" class="btn btn-sm" data-preset="view">View only</button>
                    <button type="button" class="btn btn-sm" data-preset="none">Clear all</button>
                </div>
            </div>
            <p class="muted"><b>Data access</b> decides which records the role sees: <b>All records</b>; <b>Own + team</b> (records assigned to or created by the user and anyone who reports to them); or <b>Own only</b>. Granting create, edit, delete or export also grants view.</p>
            <?php perm_matrix($perms, true); ?>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save role</button>
                <a class="btn btn-ghost" href="<?= e(url('roles')) ?>">Cancel</a>
            </div>
        </form>
    <?php endif;
    layout_footer();
    return;
}

$roles = rows('SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id) AS users,
                      (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id AND u.is_active = 1) AS active_users,
                      (SELECT COUNT(*) FROM role_permissions p WHERE p.role_id = r.id) AS grants
               FROM roles r ORDER BY r.is_system DESC, r.name');
$noRole = (int)val('SELECT COUNT(*) FROM users WHERE role_id IS NULL');
?>
<div class="page-head">
    <div>
        <h1>Roles &amp; Permissions</h1>
        <p class="muted">A role decides which modules a user can open, what they can do there, and whose records they see.</p>
    </div>
    <div class="actions">
        <?php if (can('users')): ?><a class="btn" href="<?= e(url('users')) ?>">Manage users</a><?php endif; ?>
        <a class="btn btn-primary" href="<?= e(url('roles', ['a' => 'new'])) ?>"><?= icon('plus') ?> New role</a>
    </div>
</div>
<?php if ($noRole): ?>
    <div class="alert alert-error"><?= $noRole ?> user<?= $noRole === 1 ? ' has' : 's have' ?> no role and can only see the dashboard. <?php if (can('users')): ?><a href="<?= e(url('users')) ?>">Assign roles</a><?php endif; ?></div>
<?php endif; ?>
<div class="card">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Role</th><th>Description</th><th class="num">Users</th><th>Access</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($roles as $r):
                $summary = [];
                if ((int)$r['is_system'] === 1) {
                    $summary[] = 'Everything';
                } else {
                    foreach (load_role_perms((int)$r['id']) as $key => [$acts, $scope]) {
                        if (!isset($cat[$key])) continue;
                        $summary[] = $cat[$key][0] . ($scope !== 'all' && $cat[$key][3] ? ' (' . strtolower(SCOPES[$scope]) . ')' : '');
                    }
                } ?>
                <tr>
                    <td><a class="strong" href="<?= e(url('roles', ['a' => 'edit', 'id' => $r['id']])) ?>"><?= e($r['name']) ?></a> <?= (int)$r['is_system'] === 1 ? badge('Built-in') : '' ?></td>
                    <td class="muted"><?= e($r['description']) ?></td>
                    <td class="num"><a href="<?= e(url('users', ['f_role_id' => $r['id']])) ?>"><?= (int)$r['users'] ?></a><?= (int)$r['users'] !== (int)$r['active_users'] ? ' <small class="muted">(' . (int)$r['active_users'] . ' active)</small>' : '' ?></td>
                    <td class="wrap"><small><?= $summary ? e(implode(', ', $summary)) : '<span class="text-red">No access</span>' ?></small></td>
                    <td class="row-actions">
                        <a href="<?= e(url('roles', ['a' => 'edit', 'id' => $r['id']])) ?>"><?= (int)$r['is_system'] === 1 ? 'View' : 'Edit' ?></a>
                        <a href="<?= e(url('roles', ['a' => 'new', 'copy' => $r['id']])) ?>">Duplicate</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php layout_footer(); ?>
