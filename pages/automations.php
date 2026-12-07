<?php
/* Automation rules: "When <trigger> on <module>, if <conditions>, then <actions>". */
$modsAllowed = automation_modules();
$users = fk_options(['users', 'name']);
$roles = fk_options(['roles', 'name']);

$readRule = static function () use ($modsAllowed): array {
    $module = (string)($_POST['module'] ?? '');
    $rule = [
        'name' => mb_substr(trim((string)($_POST['name'] ?? '')), 0, 150),
        'module' => in_array($module, $modsAllowed, true) ? $module : '',
        'trigger_event' => isset(AUTOMATION_TRIGGERS[$_POST['trigger_event'] ?? '']) ? $_POST['trigger_event'] : 'created',
        'repeat_mode' => ($_POST['repeat_mode'] ?? '') === 'daily' ? 'daily' : 'once',
        'is_active' => !empty($_POST['is_active']) ? 1 : 0,
        'conditions' => [],
        'actions' => [],
    ];
    $fields = $rule['module'] ? condition_fields($rule['module']) : [];
    foreach ((array)($_POST['c_field'] ?? []) as $i => $field) {
        $op = (string)($_POST['c_op'][$i] ?? '');
        if (!is_string($field) || !isset($fields[$field]) || !isset(AUTOMATION_OPS[$op])) continue;
        $rule['conditions'][] = ['field' => $field, 'op' => $op, 'value' => mb_substr((string)($_POST['c_value'][$i] ?? ''), 0, 250)];
    }
    foreach ((array)($_POST['x_type'] ?? []) as $i => $type) {
        if (!is_string($type) || !isset(AUTOMATION_ACTIONS[$type])) continue;
        $g = static fn(string $k) => mb_substr(trim((string)($_POST[$k][$i] ?? '')), 0, 4000);
        $a = ['type' => $type];
        switch ($type) {
            case 'create_task': $a += ['title' => $g('x_title'), 'due_days' => (int)$g('x_days'), 'priority' => $g('x_priority') ?: 'Medium', 'assign' => $g('x_to') ?: 'owner']; break;
            case 'assign': $a += ['mode' => $g('x_mode') === 'user' ? 'user' : 'round_robin', 'role_id' => (int)$g('x_role'), 'user_id' => (int)$g('x_user')]; break;
            case 'set_field': $a += ['field' => $g('x_field'), 'value' => $g('x_value')]; break;
            case 'add_note': $a += ['text' => $g('x_body')]; break;
            case 'notify': $a += ['to' => $g('x_to') ?: 'owner', 'message' => $g('x_title')]; break;
            case 'email': $a += ['to' => $g('x_to') ?: 'owner', 'subject' => $g('x_title'), 'body' => $g('x_body')]; break;
            case 'webhook': $a += ['url' => $g('x_value')]; break;
        }
        $rule['actions'][] = $a;
    }
    return $rule;
};

$errors = [];
$editing = null;
if ($isPost) {
    $do = (string)($_POST['do'] ?? 'save');
    $rid = (int)($_POST['id'] ?? 0);
    $existing = $rid ? row('SELECT * FROM automations WHERE id = ?', [$rid]) : null;
    if ($do === 'delete' && $existing) {
        q('DELETE FROM automations WHERE id = ?', [$rid]);
        q('DELETE FROM automation_runs WHERE automation_id = ?', [$rid]);
        audit('Deleted automation', 'Automation', $rid, $existing['name'], null, 'automation');
        flash('Automation deleted.');
        redirect(url('automations'));
    }
    if ($do === 'toggle' && $existing) {
        $new = (int)$existing['is_active'] ? 0 : 1;
        q('UPDATE automations SET is_active = ? WHERE id = ?', [$new, $rid]);
        audit(($new ? 'Turned on' : 'Turned off') . ' automation', 'Automation', $rid, $existing['name'], null, 'automation');
        flash('Automation ' . ($new ? 'turned on.' : 'turned off.'));
        redirect(url('automations'));
    }
    if ($do === 'run' && $existing && $existing['trigger_event'] === 'scheduled') {
        $n = automations_scheduled();
        flash('Time-based automations checked: ' . $n . ' record' . ($n === 1 ? '' : 's') . ' matched.');
        redirect(url('automations'));
    }
    $rule = $readRule();
    if ($rule['name'] === '') $errors[] = 'Give the automation a name.';
    if ($rule['module'] === '') $errors[] = 'Choose what the automation works on.';
    if (!$rule['actions']) $errors[] = 'Add at least one action.';
    if ($rule['trigger_event'] === 'scheduled' && !$rule['conditions']) $errors[] = 'Time-based automations need at least one condition, otherwise they would run on every record.';
    foreach ($rule['actions'] as $a) {
        if ($a['type'] === 'webhook' && !url_is_public($a['url'])) $errors[] = 'Webhook URL must be a public http(s) address.';
        if ($a['type'] === 'set_field' && !isset(modules()[$rule['module']]['fields'][$a['field']])) $errors[] = 'Set a field: choose a field.';
        if ($a['type'] === 'assign' && !assign_field($rule['module'])) $errors[] = modules()[$rule['module']]['title'] . ' have no owner field to assign.';
        if ($a['type'] === 'email' && ($a['subject'] === '' || $a['body'] === '')) $errors[] = 'Email actions need a subject and a message.';
    }
    if (!$errors) {
        $vals = [$rule['name'], $rule['module'], $rule['trigger_event'], json_encode($rule['conditions']), json_encode($rule['actions']), $rule['repeat_mode'], $rule['is_active']];
        if ($existing) {
            q('UPDATE automations SET name = ?, module = ?, trigger_event = ?, conditions = ?, actions = ?, repeat_mode = ?, is_active = ?, last_error = NULL WHERE id = ?', array_merge($vals, [$rid]));
        } else {
            q('INSERT INTO automations (name, module, trigger_event, conditions, actions, repeat_mode, is_active, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', array_merge($vals, [uid()]));
            $rid = (int)db()->lastInsertId();
        }
        audit(($existing ? 'Updated' : 'Created') . ' automation', 'Automation', $rid, $rule['name'], [
            'Trigger' => [$existing['trigger_event'] ?? '', $rule['trigger_event']],
            'Conditions' => [$existing['conditions'] ?? '', json_encode($rule['conditions'])],
            'Actions' => [$existing['actions'] ?? '', json_encode($rule['actions'])],
            'Active' => [$existing ? ((int)$existing['is_active'] ? 'Yes' : 'No') : '', $rule['is_active'] ? 'Yes' : 'No'],
        ], 'automation');
        flash('Automation saved.');
        redirect(url('automations'));
    }
    $editing = $rule + ['id' => $rid];
    $a = 'edit';
}

if (in_array($a, ['new', 'edit'], true)) {
    if (!$editing) {
        $r = $id ? row('SELECT * FROM automations WHERE id = ?', [$id]) : null;
        $editing = $r ? array_merge($r, ['conditions' => json_decode((string)$r['conditions'], true) ?: [], 'actions' => json_decode((string)$r['actions'], true) ?: []])
            : ['id' => 0, 'name' => '', 'module' => (string)($_GET['module'] ?? 'leads'), 'trigger_event' => 'created', 'repeat_mode' => 'once', 'is_active' => 1, 'conditions' => [], 'actions' => []];
    }
    $module = in_array($editing['module'], $modsAllowed, true) ? $editing['module'] : 'leads';
    $mod = modules()[$module];
    $fieldOpts = condition_fields($module);
    $conds = $editing['conditions'] ?: [[]];
    while (count($conds) < 3) $conds[] = [];
    $acts = $editing['actions'] ?: [['type' => 'create_task']];
    while (count($acts) < 3) $acts[] = [];
    $toOptions = ['owner' => 'Record owner', 'creator' => 'Record creator'];
    foreach ($users as $uidOpt => $un) $toOptions['user:' . $uidOpt] = 'User: ' . $un;
    foreach ($roles as $rk => $rn) $toOptions['role:' . $rk] = 'Everyone with role: ' . $rn;
    $placeholders = '{' . implode('}, {', array_keys(array_filter($mod['fields'], static fn($f) => $f['type'] !== 'password' && empty($f['encrypt'])))) . '}, {url}, {owner_name}, {company}';
    layout_header('Automations', 'automations');
    ?>
    <div class="page-head">
        <div><a class="crumb" href="<?= e(url('automations')) ?>">← Automations</a><h1><?= $editing['id'] ? 'Edit automation' : 'New automation' ?></h1></div>
    </div>
    <?php if ($errors): ?><div class="alert alert-error"><b>Please fix the following:</b><ul><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <form method="get" action="index.php" class="card form-card wide">
        <input type="hidden" name="p" value="automations"><input type="hidden" name="a" value="<?= e($a) ?>"><?php if ($id): ?><input type="hidden" name="id" value="<?= (int)$id ?>"><?php endif; ?>
        <div class="field"><label for="mod-switch">Works on</label>
            <select id="mod-switch" name="module" class="autosubmit" <?= $editing['id'] ? 'disabled' : '' ?>>
                <?php foreach ($modsAllowed as $mk): ?><option value="<?= $mk ?>" <?= $mk === $module ? 'selected' : '' ?>><?= e(modules()[$mk]['title']) ?></option><?php endforeach; ?>
            </select>
            <small>Choosing a different module reloads the form with that module's fields.</small>
        </div>
    </form>
    <form method="post" action="<?= e(url('automations', ['a' => 'save'])) ?>" class="card form-card wide automation-form" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int)$editing['id'] ?>">
        <input type="hidden" name="module" value="<?= e($module) ?>">
        <div class="form-grid">
            <div class="field full"><label for="a_name">Name <span class="req">*</span></label><input id="a_name" name="name" value="<?= e($editing['name']) ?>" required maxlength="150" placeholder="e.g. Call every new lead within a day"></div>
            <div class="field"><label for="a_trigger">When</label>
                <select id="a_trigger" name="trigger_event">
                    <?php foreach (AUTOMATION_TRIGGERS as $tk => $tl): ?><option value="<?= $tk ?>" <?= $editing['trigger_event'] === $tk ? 'selected' : '' ?>><?= e($tl) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="field"><label for="a_repeat">For time-based rules, act on each record</label>
                <select id="a_repeat" name="repeat_mode">
                    <option value="once" <?= $editing['repeat_mode'] === 'once' ? 'selected' : '' ?>>Once</option>
                    <option value="daily" <?= $editing['repeat_mode'] === 'daily' ? 'selected' : '' ?>>Once a day while it matches</option>
                </select>
            </div>
        </div>

        <h3 class="section-title">Only if (all must match)</h3>
        <?php foreach ($conds as $c): ?>
            <div class="rule-row">
                <select name="c_field[]"><option value="">— field —</option><?php foreach ($fieldOpts as $fk => $fl): ?><option value="<?= e($fk) ?>" <?= ($c['field'] ?? '') === $fk ? 'selected' : '' ?>><?= e($fl) ?></option><?php endforeach; ?></select>
                <select name="c_op[]"><?php foreach (AUTOMATION_OPS as $ok => $ol): ?><option value="<?= $ok ?>" <?= ($c['op'] ?? 'eq') === $ok ? 'selected' : '' ?>><?= e($ol) ?></option><?php endforeach; ?></select>
                <input name="c_value[]" value="<?= e($c['value'] ?? '') ?>" placeholder="value (lists: comma separated, days: a number)">
            </div>
        <?php endforeach; ?>
        <small class="muted">Leave the field empty to skip a row. Choice values must match exactly, e.g. <?= e(implode(', ', array_slice($mod['fields']['status']['opts'] ?? [], 0, 4))) ?>.</small>

        <h3 class="section-title">Then</h3>
        <?php foreach ($acts as $x): $t = $x['type'] ?? ''; ?>
            <div class="action-row">
                <select name="x_type[]" class="action-type">
                    <option value="">— no action —</option>
                    <?php foreach (AUTOMATION_ACTIONS as $ak => $al): ?><option value="<?= $ak ?>" <?= $t === $ak ? 'selected' : '' ?>><?= e($al) ?></option><?php endforeach; ?>
                </select>
                <div class="action-params">
                    <label>Title / message / subject<input name="x_title[]" value="<?= e($x['title'] ?? ($x['message'] ?? ($x['subject'] ?? ''))) ?>" placeholder="e.g. Call {name} on {phone}"></label>
                    <label>Who<select name="x_to[]"><?php foreach (['customer' => 'Customer (email actions)'] + $toOptions as $tk => $tl): ?><option value="<?= e($tk) ?>" <?= ($x['to'] ?? ($x['assign'] ?? 'owner')) === $tk ? 'selected' : '' ?>><?= e($tl) ?></option><?php endforeach; ?></select></label>
                    <label>Due in days<input type="number" min="0" name="x_days[]" value="<?= e($x['due_days'] ?? 1) ?>"></label>
                    <label>Priority<select name="x_priority[]"><?php foreach (PRIORITIES as $pr): ?><option <?= ($x['priority'] ?? 'Medium') === $pr ? 'selected' : '' ?>><?= $pr ?></option><?php endforeach; ?></select></label>
                    <label>Assign by<select name="x_mode[]"><option value="round_robin" <?= ($x['mode'] ?? '') === 'round_robin' ? 'selected' : '' ?>>Round-robin within a role</option><option value="user" <?= ($x['mode'] ?? '') === 'user' ? 'selected' : '' ?>>A specific user</option></select></label>
                    <label>Role<select name="x_role[]"><?php foreach ($roles as $rk => $rn): ?><option value="<?= $rk ?>" <?= (int)($x['role_id'] ?? 0) === $rk ? 'selected' : '' ?>><?= e($rn) ?></option><?php endforeach; ?></select></label>
                    <label>User<select name="x_user[]"><?php foreach ($users as $uk => $un): ?><option value="<?= $uk ?>" <?= (int)($x['user_id'] ?? 0) === $uk ? 'selected' : '' ?>><?= e($un) ?></option><?php endforeach; ?></select></label>
                    <label>Field<select name="x_field[]"><option value="">—</option><?php foreach ($mod['fields'] as $fk => $f): if (!empty($f['hide']) || $f['type'] === 'password') continue; ?><option value="<?= e($fk) ?>" <?= ($x['field'] ?? '') === $fk ? 'selected' : '' ?>><?= e($f['label']) ?></option><?php endforeach; ?></select></label>
                    <label>Value / webhook URL<input name="x_value[]" value="<?= e($x['value'] ?? ($x['url'] ?? '')) ?>"></label>
                    <label class="wide">Email body / note text<textarea name="x_body[]" rows="3"><?= e($x['body'] ?? ($x['text'] ?? '')) ?></textarea></label>
                </div>
            </div>
        <?php endforeach; ?>
        <p class="muted small">Placeholders: <?= e($placeholders) ?></p>
        <label class="check"><input type="checkbox" name="is_active" value="1" <?= (int)$editing['is_active'] ? 'checked' : '' ?>> Active</label>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Save automation</button><a class="btn btn-ghost" href="<?= e(url('automations')) ?>">Cancel</a></div>
    </form>
    <?php
    layout_footer();
    return;
}

$rules = rows('SELECT * FROM automations ORDER BY is_active DESC, module, id');
$describe = static function (array $r): string {
    $mod = modules()[$r['module']] ?? null;
    if (!$mod) return '';
    $fields = condition_fields($r['module']);
    $parts = [];
    foreach (json_decode((string)$r['conditions'], true) ?: [] as $c) {
        $parts[] = ($fields[$c['field']] ?? $c['field']) . ' ' . (AUTOMATION_OPS[$c['op']] ?? $c['op']) . ($c['value'] !== '' ? ' ' . $c['value'] : '');
    }
    $acts = array_map(static fn($x) => AUTOMATION_ACTIONS[$x['type']] ?? $x['type'], json_decode((string)$r['actions'], true) ?: []);
    return ($parts ? 'If ' . implode(' and ', $parts) . ' → ' : '→ ') . implode(', ', $acts);
};
$queue = row("SELECT SUM(status = 'pending') pending, SUM(status = 'failed') failed FROM jobs");
layout_header('Automations', 'automations');
?>
<div class="page-head">
    <div><h1>Automations</h1><p class="muted">Rules that assign leads, create tasks, send reminders and call other systems for you.</p></div>
    <div class="actions"><a class="btn btn-primary" href="<?= e(url('automations', ['a' => 'new'])) ?>"><?= icon('plus') ?> New automation</a></div>
</div>
<?php stat_row([
    'Active rules' => count(array_filter($rules, static fn($r) => (int)$r['is_active'])),
    'Runs so far' => number_format(array_sum(array_column($rules, 'run_count'))),
    'Queued emails / webhooks' => (int)($queue['pending'] ?? 0),
    'Failed after retries' => '<span class="' . ((int)($queue['failed'] ?? 0) ? 'text-red' : '') . '">' . (int)($queue['failed'] ?? 0) . '</span>',
    'Last background run' => ($last = (int)platform_setting('cron_last')) ? e(fdatetime(date('Y-m-d H:i:s', $last))) : '<span class="text-red">never</span>',
]); ?>
<div class="card">
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Automation</th><th>Works on</th><th>When</th><th>Rule</th><th class="num">Runs</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rules as $r): ?>
            <tr>
                <td><a class="strong" href="<?= e(url('automations', ['a' => 'edit', 'id' => $r['id']])) ?>"><?= e($r['name']) ?></a>
                    <?php if ($r['last_error']): ?><small class="text-red block" title="<?= e($r['last_error']) ?>">Last error: <?= e(mb_substr($r['last_error'], 0, 80)) ?></small><?php endif; ?></td>
                <td><?= e(modules()[$r['module']]['title'] ?? $r['module']) ?></td>
                <td><?= e(AUTOMATION_TRIGGERS[$r['trigger_event']] ?? $r['trigger_event']) ?></td>
                <td class="wrap"><small><?= e($describe($r)) ?></small></td>
                <td class="num"><?= (int)$r['run_count'] ?><?php if ($r['last_run_at']): ?><small class="muted block"><?= e(fdate($r['last_run_at'])) ?></small><?php endif; ?></td>
                <td><?= badge((int)$r['is_active'] ? 'On' : 'Off') ?></td>
                <td class="row-actions">
                    <?= post_button(url('automations'), (int)$r['is_active'] ? 'Turn off' : 'Turn on', 'link', '', ['do' => 'toggle', 'id' => $r['id']]) ?>
                    <?php if ($r['trigger_event'] === 'scheduled' && (int)$r['is_active']): ?><?= post_button(url('automations'), 'Run now', 'link', '', ['do' => 'run', 'id' => $r['id']]) ?><?php endif; ?>
                    <a href="<?= e(url('automations', ['a' => 'edit', 'id' => $r['id']])) ?>">Edit</a>
                    <?= post_button(url('automations'), 'Delete', 'link', 'Delete this automation?', ['do' => 'delete', 'id' => $r['id']]) ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rules): ?><tr><td colspan="7" class="muted">No automations yet.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>
<?php layout_footer(); ?>
