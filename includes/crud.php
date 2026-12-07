<?php
/*
 * Generic list / form / save / delete / export engine driven by includes/modules.php.
 * record_save() and record_delete() are the single path for every change (web pages, API, automations,
 * web forms), so validation, permissions, encryption, audit and events always apply.
 */

/** id => label for a linked record. $scoped limits the list to records the user's role may see. */
function fk_options(array $fk, bool $scoped = false): array
{
    $where = $scoped && isset($fk[2]) && isset(modules()[$fk[2]]) ? scope_sql($fk[2]) : '1=1';
    return memo('fk:' . $fk[0] . '|' . md5($fk[1]) . '|' . $where, static function () use ($fk, $where) {
        $out = [];
        foreach (rows("SELECT id, {$fk[1]} AS label FROM `{$fk[0]}` WHERE $where ORDER BY label") as $r) {
            $out[(int)$r['id']] = (string)$r['label'];
        }
        return $out;
    });
}

/** Above this many rows, linked-record fields use type-to-search instead of a drop-down. */
const FK_SELECT_MAX = 300;

function fk_is_large(array $fk): bool
{
    // "Is there a row beyond the limit?" is instant even on millions of rows, unlike COUNT(*).
    return memo('fklarge:' . $fk[0], static fn() => (bool)val("SELECT 1 FROM `{$fk[0]}` LIMIT 1 OFFSET " . FK_SELECT_MAX));
}

/** Labels for just the given ids: one query for all ids not seen yet in this request. */
function fk_labels(array $fk, array $ids): array
{
    $key = 'fkl:' . $fk[0] . '|' . md5($fk[1]);
    $GLOBALS['MEMO'][$key] ??= [];
    $known = &$GLOBALS['MEMO'][$key];
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $missing = array_values(array_filter($ids, static fn($i) => !array_key_exists($i, $known)));
    foreach (array_chunk($missing, 500) as $chunk) {
        foreach ($chunk as $i) $known[$i] = null;
        foreach (rows("SELECT id, {$fk[1]} AS label FROM `{$fk[0]}` WHERE id IN (" . implode(',', $chunk) . ')') as $r) {
            $known[(int)$r['id']] = (string)$r['label'];
        }
    }
    $out = [];
    foreach ($ids as $i) if ($known[$i] !== null) $out[$i] = $known[$i];
    return $out;
}
function fk_label(array $fk, $id): ?string
{
    $id = (int)$id;
    return $id ? (fk_labels($fk, [$id])[$id] ?? null) : null;
}
/** Does the linked record exist (and, if $scoped, may the user see it)? */
function fk_exists(array $fk, int $id, bool $scoped): bool
{
    $where = $scoped && isset($fk[2]) && isset(modules()[$fk[2]]) ? scope_sql($fk[2]) : '1=1';
    return $id > 0 && (bool)val("SELECT COUNT(*) FROM `{$fk[0]}` WHERE id = ? AND $where", [$id]);
}
/** Load the labels for every linked field shown in a set of rows (avoids one query per cell). */
function prefetch_labels(array $mod, array $records, array $cols): void
{
    foreach ($cols as $c) {
        $f = $mod['fields'][$c] ?? null;
        if ($f && $f['type'] === 'fk' && $records) fk_labels($f['fk'], array_column($records, $c));
    }
}
/** Type-to-search box for a linked record (used when the linked table is large). */
function fk_search_input(string $name, array $fk, $value, string $id = '', bool $required = false, bool $autosubmit = false): string
{
    $label = (string)$value !== '' ? (fk_label($fk, $value) ?? '#' . (int)$value) : '';
    return '<span class="fk-search' . ($autosubmit ? ' fk-autosubmit' : '') . '" data-module="' . e($fk[2]) . '">'
        . '<input type="hidden" name="' . e($name) . '" value="' . e($value) . '">'
        . '<input type="search" class="fk-input"' . ($id !== '' ? ' id="' . e($id) . '"' : '') . ' value="' . e($label) . '" placeholder="Type to search…" autocomplete="off"' . ($required ? ' required' : '') . '>'
        . '<span class="fk-results" hidden></span></span>';
}

function default_value($def)
{
    if ($def === null) return '';
    if ($def === 'today') return date('Y-m-d');
    if ($def === 'me') return (string)uid();
    if (is_string($def) && $def !== '' && $def[0] === '+') return date('Y-m-d', strtotime($def));
    if (is_string($def) && strpos($def, 'setting:') === 0) return setting(substr($def, 8));
    return (string)$def;
}

/** Plain-text value (CSV export, audit, emails). */
function plain(array $field, $v): string
{
    if ($v === null || $v === '') return '';
    if (!empty($field['encrypt'])) return (string)dec($v);
    if ($field['type'] === 'fk') return fk_label($field['fk'], $v) ?? ('#' . (int)$v);
    if (isset($field['optlabels'][$v])) return $field['optlabels'][$v];
    return (string)$v;
}

/** Fields the user may see, in definition order. */
function visible_fields(array $mod): array
{
    return array_filter($mod['fields'], static fn($f) => $f['type'] !== 'password' && can_field($f));
}

/** Formatted HTML for one value in a list or detail page. */
function cell(string $mkey, string $key, array $field, array $r): string
{
    $v = $r[$key] ?? null;
    if (!can_field($field)) return '<span class="muted">hidden</span>';
    if ($key === 'related_type' && $v) {
        $mk = module_by_singular((string)$v);
        if ($mk && !empty($r['related_id']) && can($mk)) {
            return '<a href="' . e(url($mk, ['a' => 'view', 'id' => $r['related_id']])) . '">' . e($v) . ' #' . (int)$r['related_id'] . '</a>';
        }
        return e($v);
    }
    if ($v === null || $v === '') return '<span class="muted">—</span>';
    if (!empty($field['encrypt'])) {
        $plainText = (string)dec($v);
        return e($plainText) . ' <span class="lock" title="Stored encrypted">' . icon('lock') . '</span>';
    }
    if ($mkey === 'invoices' && $key === 'status' && in_array($v, ['Sent', 'Partially Paid'], true)
        && !empty($r['due_date']) && $r['due_date'] < date('Y-m-d')) {
        return badge($v) . ' ' . badge('Overdue');
    }
    if ($mkey === 'products' && $key === 'stock_qty') {
        $low = (float)($r['reorder_level'] ?? 0) > 0 && (float)$v <= (float)$r['reorder_level'];
        return $low ? '<span class="text-red"><b>' . num($v) . '</b> low</span>' : (num($v) === '' ? '0' : num($v));
    }
    if ($key === 'last_login' || $key === 'closed_at') return e(fdatetime($v));
    switch ($field['type']) {
        case 'fk':
            $label = fk_label($field['fk'], $v) ?? ('#' . (int)$v);
            $target = $field['fk'][2];
            if (isset(modules()[$target]) && can($target)) {
                return '<a href="' . e(url($target, ['a' => 'view', 'id' => (int)$v])) . '">' . e($label) . '</a>';
            }
            return e($label);
        case 'money': return e(money($v));
        case 'number': return e(num($v));
        case 'date': return e(fdate($v));
        case 'email': return '<a href="mailto:' . e($v) . '">' . e($v) . '</a>';
        case 'tel': return '<a href="tel:' . e($v) . '">' . e($v) . '</a>';
        case 'textarea': return nl2br(e($v));
        case 'select':
            $label = $field['optlabels'][$v] ?? $v;
            return in_array($key, ['status', 'priority', 'movement_type', 'is_active'], true) ? badge($label) : e($label);
        default: return e($v);
    }
}

/** A record as plain data for the API and webhooks: decrypted, without secrets, respecting field permissions. */
function api_record(string $mkey, array $r, bool $allFields = false): array
{
    $mod = modules()[$mkey];
    $out = ['id' => (int)$r['id']];
    foreach ($mod['fields'] as $k => $f) {
        if ($f['type'] === 'password' || (!$allFields && !can_field($f))) continue;
        $v = $r[$k] ?? null;
        if (!empty($f['encrypt'])) $v = dec($v);
        if ($v !== null && in_array($f['type'], ['money', 'number'], true) && is_numeric($v)) $v = $v + 0;
        if ($v !== null && $f['type'] === 'fk') $v = (int)$v;
        $out[$k] = $v;
    }
    foreach (['created_at', 'updated_at'] as $ts) {
        if (isset($r[$ts])) $out[$ts] = date('c', strtotime((string)$r[$ts]));
    }
    return $out;
}

/** Saved "views" shown as tabs above a list. */
function quick_views(string $mkey): array
{
    $me = (int)uid();
    $all = [
        'leads' => [
            'open' => ['Open leads', "status NOT IN ('Won','Lost')"],
            'mine' => ['My leads', "assigned_to = $me AND status NOT IN ('Won','Lost')"],
            'followup' => ['Follow-ups due', "next_follow_up <= CURDATE() AND status NOT IN ('Won','Lost')"],
            'closing' => ['Closing this month', "expected_close BETWEEN DATE_FORMAT(CURDATE(), '%Y-%m-01') AND LAST_DAY(CURDATE()) AND status NOT IN ('Won','Lost')"],
            'won' => ['Won', "status = 'Won'"],
            'lost' => ['Lost', "status = 'Lost'"],
        ],
        'tasks' => [
            'mine' => ['My open tasks', "assigned_to = $me AND status <> 'Completed'"],
            'open' => ['All open', "status <> 'Completed'"],
            'overdue' => ['Overdue', "due_date < CURDATE() AND status <> 'Completed'"],
            'done' => ['Completed', "status = 'Completed'"],
        ],
        'invoices' => [
            'unpaid' => ['Unpaid', "status IN ('Sent','Partially Paid')"],
            'overdue' => ['Overdue', "status IN ('Sent','Partially Paid') AND due_date < CURDATE()"],
            'paid' => ['Paid', "status = 'Paid'"],
        ],
        'quotes' => [
            'open' => ['Awaiting decision', "status IN ('Draft','Sent')"],
            'accepted' => ['Accepted', "status = 'Accepted'"],
        ],
        'projects' => [
            'active' => ['Active', "status NOT IN ('Completed','Cancelled','On Hold')"],
            'delayed' => ['Behind schedule', "target_date < CURDATE() AND status NOT IN ('Completed','Commissioned','Cancelled')"],
            'done' => ['Completed', "status IN ('Completed','Commissioned')"],
        ],
        'products' => [
            'low' => ['Low stock', "reorder_level > 0 AND stock_qty <= reorder_level AND is_active = 'Yes'"],
        ],
        'tickets' => [
            'open' => ['Open', "status NOT IN ('Resolved','Closed')"],
            'mine' => ['Assigned to me', "assigned_to = $me AND status NOT IN ('Resolved','Closed')"],
        ],
        'amc' => [
            'expiring' => ['Expiring in 30 days', "status = 'Active' AND end_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)"],
            'visits' => ['Visits due', "status = 'Active' AND next_visit_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)"],
        ],
        'applications' => [
            'pending' => ['In progress', "status NOT IN ('Approved','Rejected','Disbursed')"],
        ],
        'surveys' => [
            'scheduled' => ['Scheduled', "status = 'Scheduled'"],
        ],
    ];
    return $all[$mkey] ?? [];
}

/** WHERE clause for a list: data access scope + search + filters + quick view. $in defaults to the query string. */
function list_filter(string $mkey, array $mod, ?array $in = null): array
{
    $in ??= $_GET;
    $where = [];
    $params = [];
    $scope = scope_sql($mkey);
    if ($scope !== '1=1') $where[] = $scope;
    $qs = trim((string)(is_string($in['q'] ?? null) ? $in['q'] : ''));
    if ($qs !== '' && !empty($mod['search'])) {
        $parts = [];
        foreach ($mod['search'] as $c) {
            $parts[] = "`$c` LIKE ?";
            $params[] = '%' . $qs . '%';
        }
        $where[] = '(' . implode(' OR ', $parts) . ')';
    }
    $filters = is_array($in['filter'] ?? null) ? $in['filter'] : [];
    foreach ($mod['fields'] as $fkey => $f) {
        $gv = $filters[$fkey] ?? ($in['f_' . $fkey] ?? '');
        if (is_string($gv) && $gv !== '' && $f['type'] !== 'password' && empty($f['encrypt']) && can_field($f)) {
            $where[] = "`$fkey` = ?";
            $params[] = $gv;
        }
    }
    $views = quick_views($mkey);
    $view = (string)(is_string($in['view'] ?? null) ? $in['view'] : '');
    if (isset($views[$view])) {
        $where[] = '(' . $views[$view][1] . ')';
    }
    return [$where ? ' WHERE ' . implode(' AND ', $where) : '', $params];
}

function crud_export(string $mkey, array $mod): void
{
    [$where, $params] = list_filter($mkey, $mod);
    $fields = visible_fields($mod);
    $count = (int)val("SELECT COUNT(*) FROM `{$mod['table']}`$where", $params);
    $search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    audit('Exported ' . strtolower($mod['title']) . ' to CSV', $mod['singular'], null, $count . ' rows' . ($search !== '' ? ', search "' . $search . '"' : ''), null, 'data');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $mkey . '-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_merge(['ID'], array_column($fields, 'label'), ['Created']), ',', '"', '\\');
    // Stream in chunks of 1,000 (newest first) so large exports use little memory.
    $last = PHP_INT_MAX;
    $chunkWhere = ($where ? $where . ' AND' : ' WHERE') . ' id < ?';
    do {
        $chunk = rows("SELECT * FROM `{$mod['table']}`$chunkWhere ORDER BY id DESC LIMIT 1000", array_merge($params, [$last]));
        prefetch_labels($mod, $chunk, array_keys($fields));
        foreach ($chunk as $r) {
            $line = [$r['id']];
            foreach ($fields as $fkey => $f) {
                $v = plain($f, $r[$fkey] ?? '');
                // Stop spreadsheet programs from treating text as a formula.
                if ($v !== '' && strpbrk($v[0], '=+-@') !== false && !is_numeric($v)) $v = "'" . $v;
                $line[] = $v;
            }
            $line[] = $r['created_at'] ?? '';
            fputcsv($out, $line, ',', '"', '\\');
            $last = (int)$r['id'];
        }
        flush();
    } while (count($chunk) === 1000);
    fclose($out);
    exit;
}

function crud_list(string $mkey, array $mod): void
{
    [$where, $params] = list_filter($mkey, $mod);
    $total = (int)val("SELECT COUNT(*) FROM `{$mod['table']}`$where", $params);
    $per = (int)PER_PAGE;
    $page = max(1, (int)($_GET['pg'] ?? 1));
    $pages = max(1, (int)ceil($total / $per));
    $page = min($page, $pages);
    $sort = (string)($_GET['s'] ?? '');
    $sort = isset($mod['fields'][$sort]) && empty($mod['fields'][$sort]['encrypt']) ? $sort : 'id';
    $dir = ($_GET['d'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
    $offset = ($page - 1) * $per;
    $records = rows("SELECT * FROM `{$mod['table']}`$where ORDER BY `$sort` $dir, id DESC LIMIT $per OFFSET $offset", $params);
    $cols = array_values(array_filter($mod['list'], static fn($c) => can_field($mod['fields'][$c])));
    prefetch_labels($mod, $records, $cols);

    $keep = $_GET;
    unset($keep['pg'], $keep['a']);
    $link = static fn(array $over) => e('index.php?' . http_build_query(array_merge($keep, $over)));
    $views = quick_views($mkey);
    $view = (string)($_GET['view'] ?? '');
    ?>
    <div class="page-head">
        <div>
            <h1><?= e($mod['title']) ?></h1>
            <p class="muted"><?= number_format($total) ?> record<?= $total === 1 ? '' : 's' ?></p>
        </div>
        <div class="actions">
            <?php if (scope_of($mkey) !== 'all'): ?><span class="badge badge-gray" title="Your role's data access for this module"><?= e(SCOPES[scope_of($mkey)]) ?></span><?php endif; ?>
            <?php if (can($mkey, 'export')): ?><a class="btn" href="<?= $link(['a' => 'export']) ?>">Export CSV</a><?php endif; ?>
            <?php if ($mkey === 'leads'): ?><a class="btn" href="<?= e(url('pipeline')) ?>">Pipeline board</a><?php endif; ?>
            <?php if ($mkey === 'users' && can('roles')): ?><a class="btn" href="<?= e(url('roles')) ?>">Roles &amp; permissions</a><?php endif; ?>
            <?php if (can($mkey, 'create')): ?><a class="btn btn-primary" href="<?= e(url($mkey, ['a' => 'new'])) ?>"><?= icon('plus') ?> New <?= e($mod['singular']) ?></a><?php endif; ?>
        </div>
    </div>
    <?php if ($views): ?>
        <div class="tabs">
            <a class="<?= $view === '' ? 'active' : '' ?>" href="<?= e(url($mkey)) ?>">All</a>
            <?php foreach ($views as $vk => $v): ?>
                <a class="<?= $view === $vk ? 'active' : '' ?>" href="<?= e(url($mkey, ['view' => $vk])) ?>"><?= e($v[0]) ?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <div class="card">
        <form class="filters" method="get" action="index.php">
            <input type="hidden" name="p" value="<?= e($mkey) ?>">
            <?php if ($view !== ''): ?><input type="hidden" name="view" value="<?= e($view) ?>"><?php endif; ?>
            <input type="search" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="Search <?= e(strtolower($mod['title'])) ?>...">
            <?php foreach ($mod['filters'] ?? [] as $fkey):
                $f = $mod['fields'][$fkey];
                $cur = (string)($_GET['f_' . $fkey] ?? '');
                if ($f['type'] === 'fk' && fk_is_large($f['fk'])) {
                    echo '<label class="filter-fk">' . e($f['label']) . ': ' . fk_search_input('f_' . $fkey, $f['fk'], ctype_digit($cur) ? $cur : '', '', false, true) . '</label>';
                    continue;
                }
                $opts = $f['type'] === 'fk' ? fk_options($f['fk'], true) : array_combine($f['opts'], $f['opts']); ?>
                <select name="f_<?= e($fkey) ?>" class="autosubmit">
                    <option value=""><?= e($f['label']) ?>: All</option>
                    <?php foreach ($opts as $ov => $ol): ?>
                        <option value="<?= e($ov) ?>" <?= $cur === (string)$ov ? 'selected' : '' ?>><?= e($f['optlabels'][$ov] ?? $ol) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endforeach; ?>
            <button class="btn" type="submit">Filter</button>
            <?php if (count($keep) > 1): ?><a class="btn btn-ghost" href="<?= e(url($mkey)) ?>">Reset</a><?php endif; ?>
        </form>
        <?php if (!$records): ?>
            <div class="empty">
                <p>No <?= e(strtolower($mod['title'])) ?> found.</p>
                <?php if (can($mkey, 'create')): ?><a class="btn btn-primary" href="<?= e(url($mkey, ['a' => 'new'])) ?>">Add the first <?= e(strtolower($mod['singular'])) ?></a><?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr>
                        <?php foreach ($cols as $col):
                            $f = $mod['fields'][$col];
                            $nd = ($sort === $col && $dir === 'ASC') ? 'desc' : 'asc'; ?>
                            <th class="<?= in_array($f['type'], ['money', 'number'], true) ? 'num' : '' ?>">
                                <?php if (empty($f['encrypt'])): ?><a href="<?= $link(['s' => $col, 'd' => $nd]) ?>"><?= e($f['label']) ?><?= $sort === $col ? ($dir === 'ASC' ? ' ↑' : ' ↓') : '' ?></a><?php else: ?><?= e($f['label']) ?><?php endif; ?>
                            </th>
                        <?php endforeach; ?>
                        <th></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($records as $r): ?>
                        <tr>
                            <?php foreach ($cols as $i => $col): $f = $mod['fields'][$col]; ?>
                                <td class="<?= in_array($f['type'], ['money', 'number'], true) ? 'num' : '' ?>">
                                    <?php if ($i === 0): ?>
                                        <a class="strong" href="<?= e(url($mkey, ['a' => 'view', 'id' => $r['id']])) ?>"><?= ($r[$col] ?? '') === '' || $r[$col] === null ? '#' . (int)$r['id'] : e(plain($f, $r[$col])) ?></a>
                                    <?php else: ?>
                                        <?= cell($mkey, $col, $f, $r) ?>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                            <td class="row-actions">
                                <?php if ($mkey === 'tasks' && $r['status'] !== 'Completed' && can('tasks', 'edit')): ?>
                                    <form method="post" action="<?= e(url('do', ['a' => 'task_done'])) ?>"><?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                        <button class="link" type="submit">Done</button>
                                    </form>
                                <?php endif; ?>
                                <a href="<?= e(url($mkey, ['a' => 'view', 'id' => $r['id']])) ?>">View</a>
                                <?php if (empty($mod['noedit']) && can($mkey, 'edit')): ?><a href="<?= e(url($mkey, ['a' => 'edit', 'id' => $r['id']])) ?>">Edit</a><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($pages > 1): ?>
                <div class="pager">
                    <span class="muted">Page <?= $page ?> of <?= $pages ?></span>
                    <?php if ($page > 1): ?><a class="btn" href="<?= $link(['pg' => $page - 1]) ?>">← Previous</a><?php endif; ?>
                    <?php if ($page < $pages): ?><a class="btn" href="<?= $link(['pg' => $page + 1]) ?>">Next →</a><?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php
}

function render_input(string $key, array $f, $value): string
{
    $req = !empty($f['req']) ? ' required' : '';
    $name = e($key);
    $val = e($value);
    switch ($f['type']) {
        case 'select':
            $h = "<select name=\"$name\" id=\"f_$name\"$req><option value=\"\">— Select —</option>";
            foreach ($f['opts'] as $o) {
                $h .= '<option value="' . e($o) . '"' . ((string)$value === (string)$o ? ' selected' : '') . '>' . e($f['optlabels'][$o] ?? $o) . '</option>';
            }
            return $h . '</select>';
        case 'fk':
            if (fk_is_large($f['fk'])) return fk_search_input($key, $f['fk'], $value, 'f_' . $key, !empty($f['req']));
            $opts = fk_options($f['fk'], true);
            if ((string)$value !== '' && !isset($opts[(int)$value])) {
                // Keep a saved link the user can't otherwise see, so editing doesn't silently drop it.
                $all = fk_options($f['fk']);
                if (isset($all[(int)$value])) $opts = [(int)$value => $all[(int)$value]] + $opts;
            }
            $h = "<select name=\"$name\" id=\"f_$name\"$req><option value=\"\">— Select —</option>";
            foreach ($opts as $oid => $ol) {
                $h .= '<option value="' . $oid . '"' . ((string)$value === (string)$oid ? ' selected' : '') . '>' . e($ol) . '</option>';
            }
            return $h . '</select>';
        case 'textarea':
            return "<textarea name=\"$name\" id=\"f_$name\" rows=\"4\"$req>$val</textarea>";
        case 'money':
        case 'number':
            $min = empty($f['signed']) ? ' min="0"' : '';
            return "<input type=\"number\" step=\"any\"$min name=\"$name\" id=\"f_$name\" value=\"$val\"$req>";
        case 'password':
            return "<input type=\"password\" name=\"$name\" id=\"f_$name\" value=\"\" autocomplete=\"new-password\">";
        case 'date':
        case 'email':
        case 'tel':
            return "<input type=\"{$f['type']}\" name=\"$name\" id=\"f_$name\" value=\"$val\"$req>";
        default:
            return "<input type=\"text\" name=\"$name\" id=\"f_$name\" value=\"$val\" maxlength=\"250\"$req>";
    }
}

function crud_form(string $mkey, array $mod, int $id, ?array $values = null, array $errors = [], ?array $postedItems = null): void
{
    $record = null;
    if ($id) {
        $record = row("SELECT * FROM `{$mod['table']}` WHERE id = ? AND " . scope_sql($mkey), [$id]);
        if (!$record) {
            echo '<div class="card empty"><p>Record not found.</p></div>';
            return;
        }
    }
    $back = $id ? url($mkey, ['a' => 'view', 'id' => $id]) : url($mkey);
    ?>
    <div class="page-head">
        <div>
            <a class="crumb" href="<?= e(url($mkey)) ?>">← <?= e($mod['title']) ?></a>
            <h1><?= $id ? 'Edit ' : 'New ' ?><?= e($mod['singular']) ?></h1>
        </div>
    </div>
    <?php if ($errors): ?>
        <div class="alert alert-error"><b>Please fix the following:</b><ul><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <form method="post" action="<?= e(url($mkey, ['a' => 'save'] + ($id ? ['id' => $id] : []))) ?>" class="card form-card" autocomplete="off">
        <?= csrf_field() ?>
        <div class="form-grid">
            <?php foreach ($mod['fields'] as $key => $f):
                if (!empty($f['hide']) || !can_field($f)) continue;
                if ($values !== null) {
                    $v = $values[$key] ?? '';
                } elseif ($record) {
                    $v = !empty($f['encrypt']) ? (string)dec($record[$key] ?? '') : ($record[$key] ?? '');
                } else {
                    $v = isset($_GET[$key]) && is_string($_GET[$key]) ? $_GET[$key] : default_value($f['def'] ?? null);
                }
                $wide = !empty($f['full']) || $f['type'] === 'textarea'; ?>
                <div class="field<?= $wide ? ' full' : '' ?>">
                    <label for="f_<?= e($key) ?>"><?= e($f['label']) ?><?= !empty($f['req']) ? ' <span class="req">*</span>' : '' ?><?= !empty($f['encrypt']) ? ' <span class="lock" title="Stored encrypted">' . icon('lock') . '</span>' : '' ?></label>
                    <?= render_input($key, $f, $v) ?>
                    <?php if (!empty($f['help'])): ?><small><?= e($f['help']) ?></small><?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <?php if (!empty($mod['items'])) {
            $items = $postedItems ?? ($id ? rows("SELECT * FROM `{$mod['items']}` WHERE parent_id = ? ORDER BY id", [$id]) : []);
            $discount = $values['discount'] ?? ($record['discount'] ?? 0);
            items_editor($items, (float)$discount);
        } ?>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit">Save <?= e($mod['singular']) ?></button>
            <a class="btn btn-ghost" href="<?= e($back) ?>">Cancel</a>
        </div>
    </form>
    <?php
}

function items_editor(array $items, float $discount): void
{
    $products = rows("SELECT id, name, sku, unit, sale_price, tax_rate FROM products WHERE is_active = 'Yes' ORDER BY category, name");
    if (!$items) {
        $items = [['product_id' => '', 'description' => '', 'qty' => 1, 'unit' => 'Nos', 'unit_price' => '', 'tax_rate' => setting('default_tax_rate', '0')]];
    }
    $rowHtml = static function (array $it) use ($products): string {
        $h = '<tr class="item-row"><td><select name="item_product[]" class="item-product"><option value="">— Custom item —</option>';
        foreach ($products as $p) {
            $h .= '<option value="' . (int)$p['id'] . '" data-name="' . e($p['name']) . '" data-unit="' . e($p['unit']) . '" data-price="' . e($p['sale_price']) . '" data-tax="' . e($p['tax_rate']) . '"'
                . ((string)($it['product_id'] ?? '') === (string)$p['id'] ? ' selected' : '') . '>' . e($p['name']) . '</option>';
        }
        $h .= '</select><input type="text" name="item_desc[]" class="item-desc" placeholder="Description" maxlength="250" value="' . e($it['description'] ?? '') . '"></td>'
            . '<td><input type="number" step="any" min="0" name="item_qty[]" class="item-qty" value="' . e(num($it['qty'] ?? 1) === '' ? '' : (float)$it['qty']) . '"></td>'
            . '<td><input type="text" name="item_unit[]" class="item-unit" maxlength="20" value="' . e($it['unit'] ?? '') . '"></td>'
            . '<td><input type="number" step="any" min="0" name="item_price[]" class="item-price" value="' . e($it['unit_price'] ?? '') . '"></td>'
            . '<td><input type="number" step="any" min="0" max="100" name="item_tax[]" class="item-tax" value="' . e($it['tax_rate'] ?? 0) . '"></td>'
            . '<td class="num item-total">0</td>'
            . '<td><button type="button" class="link item-remove" title="Remove line">✕</button></td></tr>';
        return $h;
    };
    ?>
    <h3 class="section-title">Line items</h3>
    <div class="table-wrap">
        <table class="table items-table" id="items-table" data-currency="<?= e(setting('currency', '₹')) ?>">
            <thead><tr><th style="width:38%">Product / description</th><th>Qty</th><th>Unit</th><th>Rate</th><th>Tax %</th><th class="num">Amount</th><th></th></tr></thead>
            <tbody><?php foreach ($items as $it) echo $rowHtml($it); ?></tbody>
        </table>
    </div>
    <template id="item-template"><?= $rowHtml(['qty' => 1, 'unit' => 'Nos', 'tax_rate' => setting('default_tax_rate', '0')]) ?></template>
    <div class="items-foot">
        <button type="button" class="btn" id="item-add"><?= icon('plus') ?> Add line</button>
        <table class="totals">
            <tr><td>Subtotal</td><td class="num" id="t-subtotal">0</td></tr>
            <tr><td>Discount</td><td class="num"><input type="number" step="any" min="0" name="discount" id="t-discount" value="<?= e($discount ?: '') ?>" placeholder="0"></td></tr>
            <tr><td>Tax</td><td class="num" id="t-tax">0</td></tr>
            <tr class="grand"><td>Grand total</td><td class="num" id="t-total">0</td></tr>
        </table>
    </div>
    <?php
}

/** Recalculate an invoice's paid amount and status from its payments. Fires an update event if the status changes. */
function recalc_invoice(?int $invoiceId): void
{
    if (!$invoiceId) return;
    $inv = row('SELECT * FROM invoices WHERE id = ?', [$invoiceId]);
    if (!$inv) return;
    $paid = (float)val('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE invoice_id = ?', [$invoiceId]);
    $status = $inv['status'];
    if ($status !== 'Cancelled') {
        if ($paid > 0 && (float)$inv['total'] > 0 && $paid + 0.005 >= (float)$inv['total']) {
            $status = 'Paid';
        } elseif ($paid > 0) {
            $status = 'Partially Paid';
        } elseif (in_array($status, ['Paid', 'Partially Paid'], true)) {
            $status = 'Sent';
        }
    }
    if (abs($paid - (float)$inv['amount_paid']) < 0.005 && $status === $inv['status']) return;
    q('UPDATE invoices SET amount_paid = ?, status = ? WHERE id = ?', [$paid, $status, $invoiceId]);
    if ($status !== $inv['status']) {
        defer_event('invoices', 'updated', row('SELECT * FROM invoices WHERE id = ?', [$invoiceId]), $inv);
        audit('Invoice status changed to ' . $status, 'Invoice', $invoiceId, $inv['invoice_no'], ['Status' => [$inv['status'], $status], 'Amount paid' => [money($inv['amount_paid'], 2), money($paid, 2)]]);
    }
}

function create_milestones(int $projectId): void
{
    foreach (DEFAULT_MILESTONES as $i => $name) {
        q('INSERT INTO project_milestones (project_id, name, sort_order) VALUES (?, ?, ?)', [$projectId, $name, $i + 1]);
    }
}

function stock_delta(string $type, float $qty): float
{
    return $type === 'Out' ? -abs($qty) : ($type === 'In' ? abs($qty) : $qty);
}

/**
 * Normalise and price line items. $rows: [['product_id', 'description', 'qty', 'unit', 'unit_price', 'tax_rate'], ...].
 * Returns [items, subtotal, discount, tax, total, errors]. Tax is charged after the discount, pro rata.
 */
function compute_items(array $rows, $discount): array
{
    $items = [];
    $errors = [];
    $sub = 0.0;
    $productFk = ['products', 'name', 'products'];
    $products = fk_labels($productFk, array_map(static fn($r) => is_array($r) ? (int)($r['product_id'] ?? 0) : 0, $rows));
    foreach ($rows as $i => $r) {
        if (!is_array($r)) continue;
        $desc = trim((string)($r['description'] ?? ''));
        $pid = (int)($r['product_id'] ?? 0);
        if ($pid && !isset($products[$pid])) {
            $errors[] = 'Line ' . ($i + 1) . ': unknown product.';
            continue;
        }
        if ($desc === '' && !$pid) continue;
        if ($desc === '') $desc = $products[$pid];
        foreach (['qty', 'unit_price', 'tax_rate'] as $n) {
            if (isset($r[$n]) && $r[$n] !== '' && !is_numeric($r[$n])) $errors[] = 'Line ' . ($i + 1) . ': ' . str_replace('_', ' ', $n) . ' must be a number.';
        }
        $qty = max(0, (float)($r['qty'] ?? 1));
        $price = max(0, (float)($r['unit_price'] ?? 0));
        $line = round($qty * $price, 2);
        $items[] = [
            'product_id' => $pid ?: null,
            'description' => mb_substr($desc, 0, 250),
            'qty' => $qty,
            'unit' => mb_substr(trim((string)($r['unit'] ?? '')), 0, 20),
            'unit_price' => $price,
            'tax_rate' => min(100, max(0, (float)($r['tax_rate'] ?? 0))),
            'line_total' => $line,
        ];
        $sub += $line;
    }
    $discount = min($sub, max(0, (float)$discount));
    $ratio = $sub > 0 ? ($sub - $discount) / $sub : 0;
    $tax = 0.0;
    foreach ($items as $it) {
        $tax += $it['line_total'] * $it['tax_rate'] / 100 * $ratio;
    }
    $tax = round($tax, 2);
    return [$items, round($sub, 2), round($discount, 2), $tax, round($sub - $discount + $tax, 2), $errors];
}

/** Line items from the web form. */
function read_items_post(): array
{
    $rows = [];
    foreach ((array)($_POST['item_desc'] ?? []) as $i => $desc) {
        $rows[] = [
            'description' => is_string($desc) ? $desc : '',
            'product_id' => $_POST['item_product'][$i] ?? '',
            'qty' => $_POST['item_qty'][$i] ?? '',
            'unit' => $_POST['item_unit'][$i] ?? '',
            'unit_price' => $_POST['item_price'][$i] ?? '',
            'tax_rate' => $_POST['item_tax'][$i] ?? '',
        ];
    }
    return ['rows' => $rows, 'discount' => $_POST['discount'] ?? 0];
}

/**
 * Validate and save one record.
 *  $input   field => value (strings or numbers). Unknown keys are ignored.
 *  $items   ['rows' => [...], 'discount' => n] for quotations / invoices, or null to keep existing lines.
 *  $partial true = only the fields present in $input are changed (API PATCH, automations).
 * Returns ['id' => int|null, 'errors' => [], 'values' => form values, 'items' => lines, 'record' => saved row, 'created' => bool, 'notfound' => bool].
 */
function record_save(string $mkey, int $id, array $input, ?array $items = null, bool $partial = false): array
{
    if (!empty($GLOBALS['AI_READONLY'])) throw new RuntimeException('Blocked: the AI layer is read-only and cannot change records.');
    $mod = modules()[$mkey];
    $result = ['id' => null, 'errors' => [], 'values' => [], 'items' => null, 'record' => null, 'created' => !$id, 'notfound' => false];
    $old = $id ? row("SELECT * FROM `{$mod['table']}` WHERE id = ? AND " . scope_sql($mkey), [$id]) : null;
    if ($id && (!$old || !empty($mod['noedit']))) {
        $result['notfound'] = true;
        $result['errors'][] = 'That record cannot be edited.';
        return $result;
    }
    $data = [];
    $values = [];
    $errors = [];
    foreach ($mod['fields'] as $key => $f) {
        if (!empty($f['hide']) || !can_field($f)) continue;
        if ($partial && !array_key_exists($key, $input)) continue;
        $raw = $input[$key] ?? '';
        if (is_int($raw) || is_float($raw)) $raw = (string)$raw;
        if (is_bool($raw)) $raw = $raw ? '1' : '0';
        $v = is_string($raw) ? trim($raw) : '';
        $values[$key] = $v;
        if ($f['type'] === 'password') {
            if ($v === '' && !$id) $errors[] = 'A password is required for a new user.';
            elseif ($v !== '' && strlen($v) < 8) $errors[] = 'Password must be at least 8 characters.';
            elseif ($v !== '') $data[$key] = password_hash($v, PASSWORD_DEFAULT);
            $values[$key] = '';
            continue;
        }
        if ($v === '') {
            if (!empty($f['req'])) $errors[] = $f['label'] . ' is required.';
            $data[$key] = null;
            continue;
        }
        switch ($f['type']) {
            case 'number':
            case 'money':
                if (!is_numeric($v)) $errors[] = $f['label'] . ' must be a number.';
                elseif ((float)$v < 0 && empty($f['signed'])) $errors[] = $f['label'] . ' cannot be negative.';
                break;
            case 'email':
                if (!filter_var($v, FILTER_VALIDATE_EMAIL)) $errors[] = $f['label'] . ' is not a valid email address.';
                break;
            case 'date':
                $d = DateTime::createFromFormat('Y-m-d', $v);
                if (!$d || $d->format('Y-m-d') !== $v) $errors[] = $f['label'] . ' is not a valid date (use YYYY-MM-DD).';
                break;
            case 'select':
                if (!in_array($v, array_map('strval', $f['opts']), true)) $errors[] = $f['label'] . ' must be one of: ' . implode(', ', $f['opts']) . '.';
                break;
            case 'fk':
                // Must be a record the user can see, or the value already saved on this record.
                if (!ctype_digit($v) || (!fk_exists($f['fk'], (int)$v, true) && !($old && (string)$old[$key] === $v))) {
                    $errors[] = $f['label'] . ' has an invalid choice.';
                }
                break;
            case 'textarea':
                $v = mb_substr($v, 0, 20000);
                break;
            default:
                $v = mb_substr($v, 0, 250);
        }
        $data[$key] = $v;
    }
    $merged = array_merge($old ?? [], $data);

    /* Module-specific rules */
    if ($mkey === 'users' && !$errors) {
        if (val('SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?', [$merged['email'], $id])) {
            $errors[] = 'Another user already uses this email address.';
        }
        if ($id && $id === uid() && ((int)$merged['role_id'] !== (int)$old['role_id'] || (string)$merged['is_active'] !== '1')) {
            $errors[] = 'You cannot change your own role or deactivate your own account.';
        }
        if (!is_admin() && (role_is_system((int)$merged['role_id']) || ($old && role_is_system((int)$old['role_id'])))) {
            $errors[] = 'Only an administrator can create or change administrator accounts.';
        }
        if (!empty($merged['reports_to']) && $id) {
            $seen = [];
            for ($cur = (int)$merged['reports_to']; $cur && !isset($seen[$cur]); $cur = (int)val('SELECT reports_to FROM users WHERE id = ?', [$cur])) {
                if ($cur === $id) {
                    $errors[] = 'Reports to: this would create a loop (someone ends up reporting to themselves).';
                    break;
                }
                $seen[$cur] = true;
            }
        }
        $limit = (int)(tenant()['max_users'] ?? 0);
        $activating = (string)$merged['is_active'] === '1' && (!$old || (string)$old['is_active'] !== '1');
        if ($limit > 0 && $activating && (int)val('SELECT COUNT(*) FROM users WHERE is_active = 1') >= $limit) {
            $errors[] = 'Your plan allows ' . $limit . ' active users. Deactivate someone or ask the platform administrator for more.';
        }
    }
    if ($mkey === 'stock' && !$errors) {
        if ($merged['movement_type'] !== 'Adjustment' && (float)$merged['qty'] <= 0) $errors[] = 'Quantity must be greater than zero.';
        if ((float)$merged['qty'] == 0.0) $errors[] = 'Quantity cannot be zero.';
    }
    if ($mkey === 'payments' && !$errors) {
        if ((float)$merged['amount'] <= 0) $errors[] = 'Amount must be greater than zero.';
        if (empty($merged['invoice_id']) && empty($merged['customer_id'])) $errors[] = 'Choose an invoice or a customer.';
        if (!empty($merged['invoice_id']) && empty($merged['customer_id'])) {
            $data['customer_id'] = val('SELECT customer_id FROM invoices WHERE id = ?', [$merged['invoice_id']]) ?: null;
        }
    }
    $itemData = null;
    if (!empty($mod['items'])) {
        if ($items !== null) {
            $itemData = compute_items(is_array($items['rows'] ?? null) ? $items['rows'] : [], $items['discount'] ?? 0);
            $errors = array_merge($errors, $itemData[5]);
            if (!$itemData[0]) $errors[] = 'Add at least one line item.';
            $values['discount'] = (string)($items['discount'] ?? '');
            $result['items'] = $itemData[0];
        } elseif (!$id) {
            $errors[] = 'Add at least one line item.';
        }
    }
    if ($errors) {
        $result['errors'] = array_values(array_unique($errors));
        $result['values'] = $values;
        return $result;
    }

    foreach ($mod['fields'] as $key => $f) {
        if (!empty($f['encrypt']) && array_key_exists($key, $data) && $data[$key] !== null) $data[$key] = enc((string)$data[$key]);
    }
    if ($itemData) {
        [$data['subtotal'], $data['discount'], $data['tax_total'], $data['total']] = [$itemData[1], $itemData[2], $itemData[3], $itemData[4]];
    }
    $status = $merged['status'] ?? null;
    if ($mkey === 'tickets' && in_array($status, ['Resolved', 'Closed'], true) && empty($merged['resolved_date'])) {
        $data['resolved_date'] = date('Y-m-d');
    }
    if ($mkey === 'projects' && in_array($status, ['Commissioned', 'Completed'], true) && empty($merged['completion_date'])) {
        $data['completion_date'] = date('Y-m-d');
    }
    if ($mkey === 'leads' && array_key_exists('status', $data)) {
        $wasClosed = $old && in_array($old['status'], ['Won', 'Lost'], true);
        $isClosed = in_array($status, ['Won', 'Lost'], true);
        if ($isClosed && (!$wasClosed || $old['status'] !== $status)) $data['closed_at'] = date('Y-m-d H:i:s');
        if (!$isClosed) $data['closed_at'] = null;
    }

    $pdo = db();
    $isNew = !$id;
    $pdo->beginTransaction();
    try {
        if ($isNew) {
            if (!empty($mod['stamp']) && !isset($data[$mod['stamp']])) $data[$mod['stamp']] = uid();
            $cols = array_keys($data);
            q("INSERT INTO `{$mod['table']}` (`" . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')', $data);
            $id = (int)$pdo->lastInsertId();
            if (!empty($mod['auto'])) {
                q("UPDATE `{$mod['table']}` SET `{$mod['auto'][0]}` = ? WHERE id = ?", [$mod['auto'][1] . '-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT), $id]);
            }
        } elseif ($data) {
            $sets = implode(', ', array_map(static fn($c) => "`$c` = ?", array_keys($data)));
            q("UPDATE `{$mod['table']}` SET $sets WHERE id = ?", array_merge(array_values($data), [$id]));
        }
        $itemsChanged = false;
        if ($itemData) {
            $before = $isNew ? [] : rows("SELECT product_id, description, qty, unit, unit_price, tax_rate FROM `{$mod['items']}` WHERE parent_id = ? ORDER BY id", [$id]);
            q("DELETE FROM `{$mod['items']}` WHERE parent_id = ?", [$id]);
            foreach ($itemData[0] as $it) {
                q("INSERT INTO `{$mod['items']}` (parent_id, product_id, description, qty, unit, unit_price, tax_rate, line_total) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                    [$id, $it['product_id'], $it['description'], $it['qty'], $it['unit'], $it['unit_price'], $it['tax_rate'], $it['line_total']]);
            }
            $itemsChanged = count($before) !== count($itemData[0]);
            foreach ($before as $i => $b) {
                $n = $itemData[0][$i] ?? null;
                if (!$n || $b['description'] !== $n['description'] || (float)$b['qty'] !== (float)$n['qty'] || (float)$b['unit_price'] !== (float)$n['unit_price'] || (float)$b['tax_rate'] !== (float)$n['tax_rate']) {
                    $itemsChanged = true;
                }
            }
        }
        /* Side effects */
        if ($mkey === 'projects' && $isNew) create_milestones($id);
        if ($mkey === 'stock' && $isNew) {
            q('UPDATE products SET stock_qty = stock_qty + ? WHERE id = ?', [stock_delta($merged['movement_type'], (float)$merged['qty']), $merged['product_id']]);
        }
        if ($mkey === 'payments') {
            recalc_invoice((int)($merged['invoice_id'] ?? 0));
            if ($old && (int)$old['invoice_id'] !== (int)($merged['invoice_id'] ?? 0)) recalc_invoice((int)$old['invoice_id']);
        }
        if ($mkey === 'invoices') recalc_invoice($id);
        if ($mkey === 'leads' && $old && isset($data['status']) && $old['status'] !== $data['status']) {
            q("INSERT INTO interactions (entity_type, entity_id, itype, body, user_id) VALUES ('Lead', ?, 'Note', ?, ?)",
                [$id, 'Stage changed from ' . $old['status'] . ' to ' . $data['status'], uid()]);
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        $GLOBALS['PENDING_EVENTS'] = [];
        $result['errors'] = ['Could not save: ' . $ex->getMessage()];
        $result['values'] = $values;
        return $result;
    }

    $new = row("SELECT * FROM `{$mod['table']}` WHERE id = ?", [$id]);
    $changes = record_changes($mod, $old, $new);
    if (!empty($itemsChanged)) $changes['Line items'] = ['', count($itemData[0]) . ' line(s), total ' . money($itemData[4], 2)];
    if ($isNew || $changes) {
        audit(($isNew ? 'Created ' : 'Updated ') . strtolower($mod['singular']), $mod['singular'], $id, record_title($mkey, $new), $changes,
            $mkey === 'users' ? 'security' : 'record');
    }
    if ($isNew || $changes) fire_event($mkey, $isNew ? 'created' : 'updated', $new, $old);
    flush_events();
    $result['id'] = $id;
    $result['record'] = $new;
    return $result;
}

/** Web form save: wraps record_save with flash messages and redirects. Returns [values, errors, items] on failure. */
function crud_save(string $mkey, array $mod, int $id): array
{
    $res = record_save($mkey, $id, $_POST, !empty($mod['items']) ? read_items_post() : null);
    if ($res['notfound']) {
        flash('That record cannot be edited.', 'error');
        redirect(url($mkey));
    }
    if ($res['errors']) {
        return [$res['values'], $res['errors'], $res['items']];
    }
    if (!record_visible($mkey, (int)$res['id'])) {
        flash($mod['singular'] . ' saved. It is assigned to someone outside your access, so it no longer appears in your list.');
        redirect(url($mkey));
    }
    flash($mod['singular'] . ' saved.');
    redirect(url($mkey, ['a' => 'view', 'id' => $res['id']]));
    return [];
}

/** Delete one record with its notes, files and tasks. Returns null on success, or the reason it was refused. */
function record_delete(string $mkey, int $id): ?string
{
    if (!empty($GLOBALS['AI_READONLY'])) throw new RuntimeException('Blocked: the AI layer is read-only and cannot delete records.');
    $mod = modules()[$mkey];
    if (!can($mkey, 'delete')) return 'Your role is not allowed to delete ' . strtolower($mod['title']) . '.';
    $r = row("SELECT * FROM `{$mod['table']}` WHERE id = ? AND " . scope_sql($mkey), [$id]);
    if (!$r) return 'Record not found.';
    if ($mkey === 'customers') {
        if (val('SELECT COUNT(*) FROM projects WHERE customer_id = ?', [$id]) || val('SELECT COUNT(*) FROM invoices WHERE customer_id = ?', [$id])) {
            return 'This customer has projects or invoices. Delete those first.';
        }
    } elseif ($mkey === 'users' && $id === uid()) {
        return 'You cannot delete your own account.';
    } elseif ($mkey === 'users' && !is_admin() && role_is_system((int)$r['role_id'])) {
        return 'Only an administrator can delete an administrator account.';
    } elseif ($mkey === 'invoices' && val('SELECT COUNT(*) FROM payments WHERE invoice_id = ?', [$id])) {
        return 'This invoice has payments recorded. Delete the payments first, or mark the invoice as Cancelled.';
    } elseif ($mkey === 'products' && val('SELECT COUNT(*) FROM stock_movements WHERE product_id = ?', [$id])) {
        return 'This product has stock movements. Mark it inactive instead.';
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($mkey === 'stock') {
            q('UPDATE products SET stock_qty = stock_qty - ? WHERE id = ?', [stock_delta($r['movement_type'], (float)$r['qty']), $r['product_id']]);
        }
        if (!empty($mod['items'])) q("DELETE FROM `{$mod['items']}` WHERE parent_id = ?", [$id]);
        if ($mkey === 'projects') q('DELETE FROM project_milestones WHERE project_id = ?', [$id]);
        if ($mkey === 'users') {
            q('UPDATE users SET reports_to = NULL WHERE reports_to = ?', [$id]);
            pq('UPDATE api_keys SET revoked_at = NOW() WHERE tenant_id = ? AND user_id = ? AND revoked_at IS NULL', [tid(), $id]);
        }
        $files = rows('SELECT stored_name FROM documents WHERE entity_type = ? AND entity_id = ?', [$mod['singular'], $id]);
        q('DELETE FROM documents WHERE entity_type = ? AND entity_id = ?', [$mod['singular'], $id]);
        q('DELETE FROM interactions WHERE entity_type = ? AND entity_id = ?', [$mod['singular'], $id]);
        q('DELETE FROM tasks WHERE related_type = ? AND related_id = ?', [$mod['singular'], $id]);
        q("DELETE FROM `{$mod['table']}` WHERE id = ?", [$id]);
        if ($mkey === 'payments') recalc_invoice((int)$r['invoice_id']);
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        $GLOBALS['PENDING_EVENTS'] = [];
        return 'Could not delete: ' . $ex->getMessage();
    }
    foreach ($files as $doc) @unlink(tenant_dir('uploads') . '/' . basename($doc['stored_name']));
    audit('Deleted ' . strtolower($mod['singular']), $mod['singular'], $id, record_title($mkey, $r), record_changes($mod, $r, null),
        $mkey === 'users' ? 'security' : 'record');
    fire_event($mkey, 'deleted', $r);
    flush_events();
    return null;
}

function crud_delete(string $mkey, array $mod, int $id): void
{
    $error = record_delete($mkey, $id);
    if ($error !== null) {
        flash($error, 'error');
        redirect($error === 'Record not found.' ? url($mkey) : url($mkey, ['a' => 'view', 'id' => $id]));
    }
    flash($mod['singular'] . ' deleted.');
    redirect(url($mkey));
}
