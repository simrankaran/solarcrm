<?php
/* Audit log: every change, sign-in, export, download, permission change and automation, with integrity verification. */
$valid = static function ($v): ?string {
    $d = is_string($v) ? DateTime::createFromFormat('Y-m-d', $v) : null;
    return $d && $d->format('Y-m-d') === $v ? $v : null;
};
$f = [
    'user' => ctype_digit((string)($_GET['user'] ?? '')) ? (int)$_GET['user'] : null,
    'cat' => isset(AUDIT_CATEGORIES[$_GET['cat'] ?? '']) ? (string)$_GET['cat'] : '',
    'entity' => is_string($_GET['entity'] ?? null) ? mb_substr(trim($_GET['entity']), 0, 40) : '',
    'eid' => ctype_digit((string)($_GET['eid'] ?? '')) ? (int)$_GET['eid'] : null,
    'q' => is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '',
    'from' => $valid($_GET['from'] ?? null),
    'to' => $valid($_GET['to'] ?? null),
    'via' => in_array($_GET['via'] ?? '', ['web', 'api', 'automation', 'cron', 'webform', 'import'], true) ? $_GET['via'] : '',
];
$where = [];
$params = [];
if ($f['user'] !== null) { $where[] = 'user_id = ?'; $params[] = $f['user']; }
if ($f['cat'] !== '') { $where[] = 'category = ?'; $params[] = $f['cat']; }
if ($f['entity'] !== '') { $where[] = 'entity_type = ?'; $params[] = $f['entity']; }
if ($f['eid'] !== null) { $where[] = 'entity_id = ?'; $params[] = $f['eid']; }
if ($f['via'] !== '') { $where[] = 'via = ?'; $params[] = $f['via']; }
if ($f['from']) { $where[] = 'created_at >= ?'; $params[] = $f['from'] . ' 00:00:00'; }
if ($f['to']) { $where[] = 'created_at <= ?'; $params[] = $f['to'] . ' 23:59:59'; }
if ($f['q'] !== '') {
    if (filter_var($f['q'], FILTER_VALIDATE_IP) || preg_match('/^[0-9a-f.:]+$/i', $f['q'])) {
        $where[] = 'ip LIKE ?';
        $params[] = $f['q'] . '%';
    } else {
        // Full-text index: every word must appear (prefix match), e.g. "ravi stage" or "export".
        $words = array_filter(preg_split('/[^\p{L}\p{N}@._-]+/u', $f['q']), static fn($w) => mb_strlen($w) >= 2);
        $boolean = implode(' ', array_map(static fn($w) => '+' . str_replace(['"', '+', '-', '*', '<', '>', '(', ')', '~', '@'], ' ', $w) . '*', $words));
        if (trim(str_replace(['+', '*'], '', $boolean)) === '') {
            $where[] = '(action LIKE ? OR summary LIKE ?)';
            array_push($params, '%' . $f['q'] . '%', '%' . $f['q'] . '%');
        } else {
            $where[] = 'MATCH(action, summary, user_name, changes) AGAINST (? IN BOOLEAN MODE)';
            $params[] = $boolean;
        }
    }
}
$sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';

if (($_GET['a'] ?? '') === 'export') {
    audit('Exported audit log to CSV', null, null, null, null, 'data');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit-log-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['ID', 'Time', 'User', 'Category', 'Action', 'Record type', 'Record ID', 'Summary', 'Changes', 'IP', 'Device', 'Via', 'Hash'], ',', '"', '\\');
    $stmt = q("SELECT * FROM audit_log$sqlWhere ORDER BY id DESC", $params);
    while ($r = $stmt->fetch()) {
        $line = [$r['id'], $r['created_at'], $r['user_name'], $r['category'], $r['action'], $r['entity_type'], $r['entity_id'], $r['summary'], $r['changes'], $r['ip'], $r['user_agent'], $r['via'], $r['hash']];
        foreach ($line as &$v) if (is_string($v) && $v !== '' && strpbrk($v[0], '=+-@') !== false) $v = "'" . $v;
        unset($v);
        fputcsv($out, $line, ',', '"', '\\');
    }
    fclose($out);
    exit;
}
$verify = null;
if ($isPost && ($_POST['do'] ?? '') === 'verify') {
    $verify = audit_verify(db(), 'audit_log');
    audit('Verified audit log integrity', null, null, $verify['message'], null, 'security');
}

$page = max(1, (int)($_GET['pg'] ?? 1));
$per = 50;
$total = (int)val("SELECT COUNT(*) FROM audit_log$sqlWhere", $params);
$pages = max(1, (int)ceil($total / $per));
$page = min($page, $pages);
$logs = rows("SELECT * FROM audit_log$sqlWhere ORDER BY id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $params);
$entities = array_column(rows('SELECT DISTINCT entity_type FROM audit_log WHERE entity_type IS NOT NULL ORDER BY entity_type'), 'entity_type');
$keep = array_filter(['p' => 'activity'] + $f, static fn($v) => $v !== null && $v !== '');
layout_header('Audit Log', 'activity');
?>
<div class="page-head">
    <div><h1>Audit log</h1><p class="muted"><?= number_format($total) ?> entries. Append-only and hash-chained: any edit or deletion is detectable.</p></div>
    <div class="actions">
        <form method="post" action="<?= e(url('activity', array_diff_key($keep, ['p' => 1]))) ?>"><?= csrf_field() ?><input type="hidden" name="do" value="verify"><button class="btn" type="submit"><?= icon('shield') ?> Verify integrity</button></form>
        <a class="btn" href="<?= e('index.php?' . http_build_query($keep + ['a' => 'export'])) ?>">Export CSV</a>
    </div>
</div>
<?php if ($verify): ?>
    <div class="alert alert-<?= $verify['ok'] ? 'success' : 'error' ?>"><b><?= $verify['ok'] ? 'Intact.' : 'Tampering detected.' ?></b> <?= e($verify['message']) ?></div>
<?php endif; ?>
<div class="card">
    <form class="filters" method="get" action="index.php">
        <input type="hidden" name="p" value="activity">
        <input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Search action, summary, user, IP, changes...">
        <select name="user" class="autosubmit">
            <option value="">All users</option>
            <?php foreach (fk_options(['users', 'name']) as $uidOpt => $name): ?><option value="<?= $uidOpt ?>" <?= $f['user'] === $uidOpt ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
        </select>
        <select name="cat" class="autosubmit">
            <option value="">All categories</option>
            <?php foreach (AUDIT_CATEGORIES as $ck => $cl): if ($ck === 'platform') continue; ?><option value="<?= $ck ?>" <?= $f['cat'] === $ck ? 'selected' : '' ?>><?= e($cl) ?></option><?php endforeach; ?>
        </select>
        <select name="entity" class="autosubmit">
            <option value="">All record types</option>
            <?php foreach ($entities as $en): ?><option <?= $f['entity'] === $en ? 'selected' : '' ?>><?= e($en) ?></option><?php endforeach; ?>
        </select>
        <select name="via" class="autosubmit">
            <option value="">Any source</option>
            <?php foreach (['web' => 'Web app', 'api' => 'API', 'automation' => 'Automation', 'cron' => 'Scheduler', 'webform' => 'Web form'] as $vk => $vl): ?><option value="<?= $vk ?>" <?= $f['via'] === $vk ? 'selected' : '' ?>><?= e($vl) ?></option><?php endforeach; ?>
        </select>
        <input type="date" name="from" value="<?= e($f['from']) ?>" title="From">
        <input type="date" name="to" value="<?= e($f['to']) ?>" title="To">
        <?php if ($f['eid'] !== null): ?><input type="hidden" name="eid" value="<?= (int)$f['eid'] ?>"><?php endif; ?>
        <button class="btn" type="submit">Filter</button>
        <?php if (count($keep) > 1): ?><a class="btn btn-ghost" href="<?= e(url('activity')) ?>">Reset</a><?php endif; ?>
    </form>
    <div class="table-wrap"><table class="table audit-table">
        <thead><tr><th>When</th><th>User</th><th>Action</th><th>Record</th><th>Details</th><th>Source</th></tr></thead>
        <tbody>
        <?php foreach ($logs as $l):
            $mk = $l['entity_type'] ? module_by_singular($l['entity_type']) : null;
            $changes = json_decode((string)$l['changes'], true) ?: []; ?>
            <tr>
                <td class="nowrap"><?= e(fdatetime($l['created_at'])) ?><small class="muted block">#<?= (int)$l['id'] ?></small></td>
                <td><?= e($l['user_name'] ?? 'System') ?></td>
                <td><?= e($l['action']) ?><small class="muted block"><?= e(AUDIT_CATEGORIES[$l['category']] ?? $l['category']) ?></small></td>
                <td><?php if ($mk && $l['entity_id'] && strpos($l['action'], 'Deleted') !== 0 && can($mk)): ?><a href="<?= e(url($mk, ['a' => 'view', 'id' => $l['entity_id']])) ?>"><?= e($l['entity_type']) ?> #<?= (int)$l['entity_id'] ?></a><?php else: ?><?= e($l['entity_type']) ?><?= $l['entity_id'] ? ' #' . (int)$l['entity_id'] : '' ?><?php endif; ?></td>
                <td class="wrap">
                    <?= e($l['summary']) ?>
                    <?php if ($changes): ?>
                        <details><summary><?= count($changes) ?> field<?= count($changes) === 1 ? '' : 's' ?></summary>
                            <table class="diff">
                                <?php foreach ($changes as $field => $pair): [$before, $after] = array_pad((array)$pair, 2, ''); ?>
                                    <tr><td><?= e($field) ?></td><td class="old"><?= e($before) ?></td><td>→</td><td class="new"><?= e($after) ?></td></tr>
                                <?php endforeach; ?>
                            </table>
                        </details>
                    <?php endif; ?>
                </td>
                <td><small><?= e($l['via']) ?><span class="muted block" title="<?= e($l['user_agent']) ?>"><?= e($l['ip']) ?></span></small></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$logs): ?><tr><td colspan="6" class="muted">No entries match.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
    <?php if ($pages > 1): ?>
        <div class="pager">
            <span class="muted">Page <?= $page ?> of <?= $pages ?></span>
            <?php if ($page > 1): ?><a class="btn" href="<?= e('index.php?' . http_build_query($keep + ['pg' => $page - 1])) ?>">← Previous</a><?php endif; ?>
            <?php if ($page < $pages): ?><a class="btn" href="<?= e('index.php?' . http_build_query($keep + ['pg' => $page + 1])) ?>">Next →</a><?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<?php layout_footer(); ?>
