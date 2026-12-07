<?php
/*
 * Report builder: pick a module, filters, columns or a grouping with count / sum / average, and a chart.
 * Respects the user's role: modules they can't open, fields they can't see and records outside their data access
 * are never included. Reports can be saved privately or shared. Included from reports.php.
 */
$available = array_values(array_filter(array_keys(modules()), static fn($mk) => $mk !== 'users' && can($mk)));
$in = $_GET;

/* Saved reports */
if ($isPost) {
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'save_report') {
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 150);
        parse_str((string)($_POST['config'] ?? ''), $cfg);
        $cfgModule = (string)($cfg['m'] ?? '');
        if ($name === '' || !in_array($cfgModule, $available, true)) {
            flash('Give the report a name.', 'error');
        } else {
            unset($cfg['p'], $cfg['tab'], $cfg['rid'], $cfg['a']);
            q('INSERT INTO saved_reports (name, module, config, is_shared, created_by) VALUES (?, ?, ?, ?, ?)',
                [$name, $cfgModule, json_encode($cfg), !empty($_POST['shared']) ? 1 : 0, uid()]);
            $rid = (int)db()->lastInsertId();
            audit('Saved report', 'Report', $rid, $name, null, 'data');
            flash('Report saved.');
            redirect(url('reports', ['tab' => 'builder', 'rid' => $rid]));
        }
    } elseif ($do === 'delete_report') {
        $r = row('SELECT * FROM saved_reports WHERE id = ?', [(int)($_POST['rid'] ?? 0)]);
        if ($r && ((int)$r['created_by'] === uid() || is_admin())) {
            q('DELETE FROM saved_reports WHERE id = ?', [$r['id']]);
            audit('Deleted report', 'Report', (int)$r['id'], $r['name'], null, 'data');
            flash('Report deleted.');
        }
    }
    redirect(url('reports', ['tab' => 'builder']));
}
$saved = rows('SELECT s.*, u.name AS owner FROM saved_reports s LEFT JOIN users u ON u.id = s.created_by WHERE s.created_by = ? OR s.is_shared = 1 ORDER BY s.name', [uid()]);
$current = null;
if (!empty($in['rid'])) {
    $current = row('SELECT * FROM saved_reports WHERE id = ? AND (created_by = ? OR is_shared = 1)', [(int)$in['rid'], uid()]);
    if ($current) $in = array_merge(json_decode((string)$current['config'], true) ?: [], ['rid' => $current['id'], 'export' => $_GET['export'] ?? '']);
}

$mkey = in_array($in['m'] ?? '', $available, true) ? $in['m'] : ($available[0] ?? '');
if ($mkey === '') {
    layout_header('Reports', 'reports');
    echo '<div class="card empty">You do not have access to any modules to report on.</div>';
    layout_footer();
    return;
}
$mod = modules()[$mkey];
$fields = [];
foreach ($mod['fields'] as $k => $f) {
    if ($f['type'] === 'password' || !can_field($f)) continue;
    $fields[$k] = $f;
}
$fields['created_at'] = F('Created at', 'date');
$numeric = array_keys(array_filter($fields, static fn($f) => in_array($f['type'], ['money', 'number'], true)));
$groupable = array_keys(array_filter($fields, static fn($f) => empty($f['encrypt']) && in_array($f['type'], ['select', 'fk', 'date', 'text', 'tel', 'email'], true)));

/* Read the report definition */
$cols = array_values(array_intersect((array)($in['cols'] ?? []), array_keys($fields)));
if (!$cols) $cols = array_slice($mod['list'], 0, 6);
$cols = array_values(array_filter($cols, static fn($c) => isset($fields[$c])));
$conditions = [];
foreach ((array)($in['cf'] ?? []) as $i => $cf) {
    // Only fields this role may see can be filtered on (otherwise filters could reveal hidden values).
    if (is_string($cf) && isset($fields[$cf]) && empty($fields[$cf]['encrypt']) && isset(AUTOMATION_OPS[$in['co'][$i] ?? ''])) {
        $conditions[] = ['field' => $cf, 'op' => $in['co'][$i], 'value' => (string)($in['cv'][$i] ?? '')];
    }
}
$group = in_array($in['g'] ?? '', $groupable, true) ? $in['g'] : '';
$dateGroup = in_array($in['dg'] ?? '', ['day', 'month', 'quarter', 'year'], true) ? $in['dg'] : 'month';
$agg = in_array($in['agg'] ?? '', ['count', 'sum', 'avg'], true) ? $in['agg'] : 'count';
$aggField = in_array($in['af'] ?? '', $numeric, true) ? $in['af'] : ($numeric[0] ?? '');
if ($agg !== 'count' && $aggField === '') $agg = 'count';
$chart = in_array($in['chart'] ?? '', ['bar', 'column', 'none'], true) ? $in['chart'] : 'bar';
$run = !empty($in['run']) || $current;

/* Build the query: data access scope + conditions. Field names are whitelisted. */
[$condSql, $params] = conditions_sql($conditions, $mkey);
$where = ' WHERE ' . scope_sql($mkey) . ' AND ' . $condSql;
$table = $mod['table'];
$results = [];
$total = 0;
$error = null;
if ($run) {
    try {
        $total = (int)val("SELECT COUNT(*) FROM `$table`$where", $params);
        if ($group !== '') {
            $gf = $fields[$group];
            if ($gf['type'] === 'date') {
                $expr = ['day' => "DATE(`$group`)", 'month' => "DATE_FORMAT(`$group`, '%Y-%m')", 'quarter' => "CONCAT(YEAR(`$group`), '-Q', QUARTER(`$group`))", 'year' => "YEAR(`$group`)"][$dateGroup];
            } else {
                $expr = "`$group`";
            }
            $metric = $agg === 'count' ? 'COUNT(*)' : strtoupper($agg) . "(`$aggField`)";
            $order = $gf['type'] === 'date' ? 'g' : 'metric DESC';
            $results = rows("SELECT $expr AS g, $metric AS metric, COUNT(*) AS n FROM `$table`$where GROUP BY g ORDER BY $order LIMIT 500", $params);
            foreach ($results as &$r) {
                $r['label'] = $r['g'] === null || $r['g'] === '' ? '(empty)' : ($gf['type'] === 'date' ? (string)$r['g'] : plain($gf, $r['g']));
            }
            unset($r);
        } else {
            $results = rows("SELECT * FROM `$table`$where ORDER BY id DESC LIMIT 1000", $params);
        }
    } catch (Throwable $ex) {
        $error = $ex->getMessage();
    }
}
$metricLabel = $agg === 'count' ? 'Count' : ($agg === 'sum' ? 'Total ' : 'Average ') . strtolower($fields[$aggField]['label'] ?? '');
$isMoney = $agg !== 'count' && ($fields[$aggField]['type'] ?? '') === 'money';

if ($run && ($in['export'] ?? '') === 'csv' && !$error) {
    if (!can($mkey, 'export')) deny();
    audit('Exported report to CSV', $mod['singular'], null, ($current['name'] ?? 'Unsaved report') . ' · ' . $total . ' records', null, 'data');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="report-' . $mkey . '-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $safe = static fn($v) => is_string($v) && $v !== '' && strpbrk($v[0], '=+-@') !== false && !is_numeric($v) ? "'" . $v : $v;
    if ($group !== '') {
        fputcsv($out, [$fields[$group]['label'], $metricLabel, 'Records'], ',', '"', '\\');
        foreach ($results as $r) fputcsv($out, [$safe($r['label']), round((float)$r['metric'], 2), $r['n']], ',', '"', '\\');
    } else {
        fputcsv($out, array_map(static fn($c) => $fields[$c]['label'], $cols), ',', '"', '\\');
        foreach ($results as $r) fputcsv($out, array_map(static fn($c) => $safe($c === 'created_at' ? (string)$r[$c] : plain($fields[$c], $r[$c] ?? '')), $cols), ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$query = $in;
unset($query['export']);
$config = http_build_query(array_diff_key($query, ['rid' => 1]));
layout_header('Reports', 'reports');
?>
<div class="page-head">
    <div><h1>Report builder</h1><p class="muted"><?= $current ? 'Saved report: <b>' . e($current['name']) . '</b>' : 'Build a report on any module you can access.' ?></p></div>
    <div class="actions">
        <?php if ($run && !$error && can($mkey, 'export')): ?><a class="btn" href="<?= e('index.php?' . http_build_query($query + ['export' => 'csv'])) ?>">Export CSV</a><?php endif; ?>
        <button class="btn" type="button" data-print>Print</button>
    </div>
</div>
<?php report_tabs('builder'); ?>
<div class="builder">
    <div>
        <form class="card form-card" method="get" action="index.php" id="builder-form">
            <input type="hidden" name="p" value="reports"><input type="hidden" name="tab" value="builder"><input type="hidden" name="run" value="1">
            <div class="field"><label for="b_m">Report on</label>
                <select id="b_m" name="m" class="autosubmit">
                    <?php foreach ($available as $mk): ?><option value="<?= $mk ?>" <?= $mk === $mkey ? 'selected' : '' ?>><?= e(modules()[$mk]['title']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <h3 class="section-title">Filters</h3>
            <?php $rowsC = $conditions ?: []; while (count($rowsC) < 3) $rowsC[] = []; foreach ($rowsC as $c): ?>
                <div class="rule-row compact">
                    <select name="cf[]"><option value="">— field —</option><?php foreach ($fields as $fk => $f): if (!empty($f['encrypt'])) continue; ?><option value="<?= e($fk) ?>" <?= ($c['field'] ?? '') === $fk ? 'selected' : '' ?>><?= e($f['label']) ?></option><?php endforeach; ?></select>
                    <select name="co[]"><?php foreach (AUTOMATION_OPS as $ok => $ol): ?><option value="<?= $ok ?>" <?= ($c['op'] ?? 'eq') === $ok ? 'selected' : '' ?>><?= e($ol) ?></option><?php endforeach; ?></select>
                    <input name="cv[]" value="<?= e($c['value'] ?? '') ?>" placeholder="value">
                </div>
            <?php endforeach; ?>
            <h3 class="section-title">Summarise</h3>
            <div class="field"><label for="b_g">Group by</label>
                <select id="b_g" name="g"><option value="">No grouping (list records)</option><?php foreach ($groupable as $gk): ?><option value="<?= e($gk) ?>" <?= $group === $gk ? 'selected' : '' ?>><?= e($fields[$gk]['label']) ?></option><?php endforeach; ?></select>
            </div>
            <div class="form-grid">
                <div class="field"><label for="b_dg">Dates by</label><select id="b_dg" name="dg"><?php foreach (['day' => 'Day', 'month' => 'Month', 'quarter' => 'Quarter', 'year' => 'Year'] as $dk => $dl): ?><option value="<?= $dk ?>" <?= $dateGroup === $dk ? 'selected' : '' ?>><?= $dl ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="b_chart">Chart</label><select id="b_chart" name="chart"><?php foreach (['bar' => 'Bars', 'column' => 'Columns', 'none' => 'Table only'] as $ck => $cl): ?><option value="<?= $ck ?>" <?= $chart === $ck ? 'selected' : '' ?>><?= $cl ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="b_agg">Measure</label><select id="b_agg" name="agg"><option value="count" <?= $agg === 'count' ? 'selected' : '' ?>>Count</option><option value="sum" <?= $agg === 'sum' ? 'selected' : '' ?>>Sum of</option><option value="avg" <?= $agg === 'avg' ? 'selected' : '' ?>>Average of</option></select></div>
                <div class="field"><label for="b_af">Field</label><select id="b_af" name="af"><?php foreach ($numeric as $nk): ?><option value="<?= e($nk) ?>" <?= $aggField === $nk ? 'selected' : '' ?>><?= e($fields[$nk]['label']) ?></option><?php endforeach; ?></select></div>
            </div>
            <h3 class="section-title">Columns (when listing)</h3>
            <div class="col-picks">
                <?php foreach ($fields as $fk => $f): ?><label class="check"><input type="checkbox" name="cols[]" value="<?= e($fk) ?>" <?= in_array($fk, $cols, true) ? 'checked' : '' ?>> <?= e($f['label']) ?></label><?php endforeach; ?>
            </div>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Run report</button><a class="btn btn-ghost" href="<?= e(url('reports', ['tab' => 'builder'])) ?>">Reset</a></div>
        </form>
        <?php if ($run && !$error): ?>
            <form class="card form-card" method="post" action="<?= e(url('reports', ['tab' => 'builder'])) ?>">
                <?= csrf_field() ?><input type="hidden" name="do" value="save_report"><input type="hidden" name="config" value="<?= e($config) ?>">
                <h3 class="card-title">Save this report</h3>
                <div class="field"><input name="name" placeholder="Report name" maxlength="150" required value="<?= e($current['name'] ?? '') ?>"></div>
                <label class="check"><input type="checkbox" name="shared" value="1"> Share with everyone who can open <?= e(strtolower($mod['title'])) ?></label>
                <button class="btn" type="submit">Save</button>
            </form>
        <?php endif; ?>
        <div class="card">
            <h3 class="card-title">Saved reports</h3>
            <ul class="list">
                <?php foreach ($saved as $s): if (!in_array($s['module'], $available, true)) continue; ?>
                    <li><a href="<?= e(url('reports', ['tab' => 'builder', 'rid' => $s['id']])) ?>"><b><?= e($s['name']) ?></b><small><?= e(modules()[$s['module']]['title']) ?> · <?= (int)$s['is_shared'] ? 'shared by ' . e($s['owner'] ?? '?') : 'private' ?></small></a>
                        <?php if ((int)$s['created_by'] === uid() || is_admin()): ?><?= post_button(url('reports', ['tab' => 'builder']), '✕', 'link', 'Delete this saved report?', ['do' => 'delete_report', 'rid' => $s['id']]) ?><?php endif; ?></li>
                <?php endforeach; ?>
                <?php if (!$saved): ?><li class="muted">No saved reports yet.</li><?php endif; ?>
            </ul>
        </div>
    </div>
    <div>
        <?php if ($error): ?><div class="alert alert-error">The report could not run: <?= e($error) ?></div><?php endif; ?>
        <?php if (!$run): ?>
            <div class="card empty"><p>Choose filters and a grouping on the left, then <b>Run report</b>.</p><p class="muted">Examples: leads grouped by source, quotations summed by month, tickets counted by category, invoices overdue by customer.</p></div>
        <?php elseif (!$error): ?>
            <div class="card">
                <div class="card-head"><h3 class="card-title"><?= e($mod['title']) ?><?= $group ? ' by ' . e(strtolower($fields[$group]['label'])) : '' ?> <span class="count"><?= number_format($total) ?> records</span></h3>
                    <?php if (scope_of($mkey) !== 'all'): ?><span class="badge badge-gray"><?= e(SCOPES[scope_of($mkey)]) ?></span><?php endif; ?></div>
                <?php if ($group !== ''):
                    $chartData = [];
                    foreach ($results as $r) $chartData[$r['label']] = round((float)$r['metric'], 2);
                    if ($chart === 'bar') bar_chart(array_slice($chartData, 0, 25, true), $isMoney, 'blue');
                    elseif ($chart === 'column') column_chart(array_slice($chartData, 0, 24, true)); ?>
                    <div class="table-wrap"><table class="table">
                        <thead><tr><th><?= e($fields[$group]['label']) ?></th><th class="num"><?= e($metricLabel) ?></th><th class="num">Records</th></tr></thead>
                        <tbody>
                        <?php foreach ($results as $r): ?><tr><td><?= e($r['label']) ?></td><td class="num"><?= e($isMoney ? money($r['metric'], 2) : num(round((float)$r['metric'], 2))) ?></td><td class="num"><?= (int)$r['n'] ?></td></tr><?php endforeach; ?>
                        <?php if (!$results): ?><tr><td colspan="3" class="muted">No records match.</td></tr><?php endif; ?>
                        </tbody>
                    </table></div>
                <?php else: ?>
                    <div class="table-wrap"><table class="table">
                        <thead><tr><?php foreach ($cols as $c): ?><th class="<?= in_array($fields[$c]['type'], ['money', 'number'], true) ? 'num' : '' ?>"><?= e($fields[$c]['label']) ?></th><?php endforeach; ?></tr></thead>
                        <tbody>
                        <?php foreach ($results as $r): ?>
                            <tr><?php foreach ($cols as $i => $c): ?><td class="<?= in_array($fields[$c]['type'], ['money', 'number'], true) ? 'num' : '' ?>"><?= $c === 'created_at' ? e(fdatetime($r[$c])) : ($i === 0 ? '<a href="' . e(url($mkey, ['a' => 'view', 'id' => $r['id']])) . '">' . (e(plain($fields[$c], $r[$c] ?? '')) ?: '#' . (int)$r['id']) . '</a>' : cell($mkey, $c, $fields[$c], $r)) ?></td><?php endforeach; ?></tr>
                        <?php endforeach; ?>
                        <?php if (!$results): ?><tr><td colspan="<?= count($cols) ?>" class="muted">No records match.</td></tr><?php endif; ?>
                        </tbody>
                    </table></div>
                    <?php if ($total > 1000): ?><p class="muted small">Showing the newest 1,000 of <?= number_format($total) ?>. Export CSV for the rest.</p><?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php layout_footer(); ?>
