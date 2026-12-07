<?php
/**
 * Role-based access control.
 *  - Roles live in the `roles` table; each has rows in `role_permissions` (one per module / page).
 *  - Actions: view, create, edit, delete, export.
 *  - Data scope per module: all records, own + team (people who report to you), or own only.
 *  - The Administrator role (is_system = 1) always has full access and cannot be changed.
 */

const PERM_ACTIONS = ['view' => 'View', 'create' => 'Create', 'edit' => 'Edit', 'delete' => 'Delete', 'export' => 'Export'];
const SCOPES = ['all' => 'All records', 'team' => 'Own + team', 'own' => 'Own only'];
const PERM_GROUPS = ['Workspace', 'Sales', 'Operations', 'Inventory', 'Finance', 'Service', 'Insights', 'Admin', 'Sensitive data'];
/** Field-level permissions: fields marked 'perm' => key in includes/modules.php are hidden without it. */
const SPECIAL_PERMS = ['costs' => 'Costs & margins'];

/** Everything a role can be granted: key => [label, group, actions[], has data scope] */
function perm_catalog(): array
{
    static $cat = null;
    if ($cat !== null) return $cat;
    $cat = [];
    foreach (modules() as $key => $m) {
        $actions = empty($m['noedit']) ? array_keys(PERM_ACTIONS) : ['view', 'create', 'delete', 'export'];
        $cat[$key] = [$m['title'], $m['group'], $actions, !empty($m['owner'])];
    }
    foreach (pages() as $key => $pg) {
        if ($pg[3] === $key) $cat[$key] = [$pg[0], $pg[2], ['view'], false];
    }
    foreach (SPECIAL_PERMS as $key => $label) {
        $cat[$key] = [$label, 'Sensitive data', ['view'], false];
    }
    return $cat;
}

/** May the user see this field? (Field-level permission.) */
function can_field(array $f): bool
{
    return empty($f['perm']) || can($f['perm']);
}

/** Warnings shown next to permissions that grant power over other people's access. */
function perm_hints(): array
{
    return [
        'users' => 'Can add users and give them any role except Administrator.',
        'roles' => 'Can change what every role is allowed to do.',
        'settings' => 'Company details, tax and document templates.',
        'activity' => 'The full audit trail of everything everyone has done.',
        'reports' => 'Company-wide figures and the report builder.',
        'automations' => 'Create rules that assign leads, create tasks and send email.',
        'integrations' => 'Create API keys, webhooks and website forms.',
        'backups' => 'Create, download and restore full backups of the workspace.',
        'costs' => 'Purchase prices, unit costs, stock value and project margins.',
        'ai' => 'Ask the AI assistant, see lead scores, risks and AI suggestions. The AI sees only what this role can see and can never change anything.',
        'ai_insights' => 'Team / company AI insights: risks, data quality, forecasts and management summaries (still limited to what this role can see).',
    ];
}

/** Built-in roles. perm => [actions, scope]. Used for new installs and the upgrade from fixed roles. */
function default_roles(): array
{
    $all = array_keys(PERM_ACTIONS);
    $vce = ['view', 'create', 'edit'];
    $vcex = ['view', 'create', 'edit', 'export'];
    $v = ['view'];
    return [
        'Administrator' => ['Full access to everything. This role cannot be changed.', 1, []],
        'Manager' => ['Runs sales and operations. Sees every record and can delete.', 0, [
            'leads' => [$all], 'customers' => [$all], 'surveys' => [$all], 'quotes' => [$all], 'projects' => [$all],
            'applications' => [$all], 'tasks' => [$all], 'products' => [$all], 'stock' => [['view', 'create', 'delete', 'export']],
            'suppliers' => [$all], 'invoices' => [$all], 'payments' => [$all], 'expenses' => [$all], 'tickets' => [$all], 'amc' => [$all],
            'calculator' => [$v], 'reports' => [$v], 'activity' => [$v], 'automations' => [$v], 'costs' => [$v],
            'ai' => [$v], 'ai_insights' => [$v],
        ]],
        'Sales' => ['Works their own leads, surveys and quotations.', 0, [
            'leads' => [$vcex, 'own'], 'customers' => [$vce], 'surveys' => [$vce, 'own'], 'quotes' => [$vcex, 'own'],
            'projects' => [$v], 'applications' => [$vce], 'tasks' => [$vce, 'own'], 'products' => [$v],
            'tickets' => [$vce], 'amc' => [$v], 'calculator' => [$v], 'ai' => [$v],
        ]],
        'Technician' => ['Surveys, installations and service work assigned to them.', 0, [
            'customers' => [$v], 'surveys' => [$vce, 'own'], 'projects' => [['view', 'edit'], 'own'], 'applications' => [$vce],
            'tasks' => [$vce, 'own'], 'products' => [$v], 'stock' => [['view', 'create']], 'tickets' => [$vce, 'own'],
            'amc' => [['view', 'edit']], 'calculator' => [$v], 'ai' => [$v],
        ]],
        'Accounts' => ['Invoices, payments, expenses and inventory.', 0, [
            'customers' => [$vcex], 'quotes' => [$v], 'projects' => [$v], 'tasks' => [$vce, 'own'],
            'invoices' => [$vcex], 'payments' => [$vcex], 'expenses' => [$vcex],
            'products' => [$vcex], 'stock' => [['view', 'create', 'export']], 'suppliers' => [$vcex],
            'amc' => [$v], 'calculator' => [$v], 'reports' => [$v], 'costs' => [$v], 'ai' => [$v],
        ]],
    ];
}

/** $perms: key => [actions[], scope]. Granting any action also grants view. */
function save_role_perms(int $roleId, array $perms): void
{
    q('DELETE FROM role_permissions WHERE role_id = ?', [$roleId]);
    foreach ($perms as $key => $p) {
        $actions = array_values(array_intersect(array_keys(PERM_ACTIONS), (array)$p[0]));
        if (!$actions) continue;
        $scope = (string)($p[1] ?? 'all');
        q('INSERT INTO role_permissions (role_id, perm, can_view, can_create, can_edit, can_delete, can_export, scope) VALUES (?, ?, 1, ?, ?, ?, ?, ?)', [
            $roleId, $key,
            (int)in_array('create', $actions, true), (int)in_array('edit', $actions, true),
            (int)in_array('delete', $actions, true), (int)in_array('export', $actions, true),
            isset(SCOPES[$scope]) ? $scope : 'all',
        ]);
    }
}

/** key => [actions[], scope] for a role. */
function load_role_perms(int $roleId): array
{
    $out = [];
    foreach (rows('SELECT * FROM role_permissions WHERE role_id = ?', [$roleId]) as $r) {
        $acts = [];
        foreach (array_keys(PERM_ACTIONS) as $act) {
            if (!empty($r['can_' . $act])) $acts[] = $act;
        }
        $out[$r['perm']] = [$acts, $r['scope']];
    }
    return $out;
}

function role_is_system(int $roleId): bool
{
    return $roleId > 0 && (int)val('SELECT is_system FROM roles WHERE id = ?', [$roleId]) === 1;
}

function is_admin(): bool
{
    if (is_system_mode()) return true;
    $u = user();
    return $u !== null && (int)$u['is_system'] === 1;
}

/** The signed-in user's permission rows, keyed by permission. */
function my_perms(): array
{
    $u = user();
    if (!$u || !$u['role_id']) return [];
    return memo('perms:' . $u['role_id'], static function () use ($u) {
        $perms = [];
        foreach (rows('SELECT * FROM role_permissions WHERE role_id = ?', [$u['role_id']]) as $r) {
            $perms[$r['perm']] = $r;
        }
        return $perms;
    });
}

/** May the signed-in user do $action on a module or open a page? */
function can(string $key, string $action = 'view'): bool
{
    if (is_system_mode()) return true;
    if (!user()) return false;
    if (in_array($key, ['profile', 'search'], true)) return true;
    $pages = pages();
    if (isset($pages[$key])) {
        if ($pages[$key][3] === null) return true;
        $key = $pages[$key][3];
        $action = 'view';
    }
    if (is_admin()) return true;
    $p = my_perms()[$key] ?? null;
    return $p !== null && !empty($p['can_' . $action]);
}

function scope_of(string $mkey): string
{
    if (is_admin() || empty(modules()[$mkey]['owner'])) return 'all';
    $s = (string)(my_perms()[$mkey]['scope'] ?? 'all');
    return isset(SCOPES[$s]) ? $s : 'all';
}

/** The signed-in user plus everyone who reports to them, directly or indirectly. */
function team_ids(): array
{
    return memo('team:' . (int)uid(), static function () {
        $ids = [(int)uid()];
        $frontier = $ids;
        for ($depth = 0; $frontier && $depth < 10; $depth++) {
            $in = implode(',', array_map('intval', $frontier));
            $next = array_map('intval', array_column(rows("SELECT id FROM users WHERE reports_to IN ($in)"), 'id'));
            $frontier = array_values(array_diff($next, $ids));
            $ids = array_merge($ids, $frontier);
        }
        return $ids;
    });
}

/** SQL condition limiting a module's rows to those the user may see. Only integer IDs are embedded. */
function scope_sql(string $mkey, string $alias = ''): string
{
    $scope = scope_of($mkey);
    if ($scope === 'all') return '1=1';
    $in = implode(',', $scope === 'own' ? [(int)uid()] : team_ids());
    $prefix = $alias !== '' ? $alias . '.' : '';
    $parts = array_map(static fn($c) => "$prefix`$c` IN ($in)", modules()[$mkey]['owner']);
    return '(' . implode(' OR ', $parts) . ')';
}

function record_visible(string $mkey, int $id): bool
{
    $table = modules()[$mkey]['table'];
    return $id > 0 && (bool)val("SELECT COUNT(*) FROM `$table` WHERE id = ? AND " . scope_sql($mkey), [$id]);
}

/** Permission grid. Editable on the role form, read-only on user and profile pages. */
function perm_matrix(array $perms, bool $editable, bool $full = false): void
{
    $cat = perm_catalog();
    $hints = perm_hints();
    $byGroup = [];
    foreach ($cat as $key => $def) $byGroup[$def[1]][$key] = $def;
    ?>
    <div class="table-wrap">
        <table class="table perm-matrix">
            <thead><tr>
                <th>Module / page</th>
                <?php foreach (PERM_ACTIONS as $label): ?><th class="center"><?= e($label) ?></th><?php endforeach; ?>
                <th>Data access</th>
                <?php if ($editable): ?><th class="center">All</th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php foreach (PERM_GROUPS as $group):
                if (empty($byGroup[$group])) continue; ?>
                <tr class="group-row"><td colspan="<?= $editable ? 8 : 7 ?>"><?= e($group) ?></td></tr>
                <?php foreach ($byGroup[$group] as $key => [$label, , $actions, $scoped]):
                    $granted = $full ? $actions : ($perms[$key][0] ?? []);
                    $scope = $full ? 'all' : ($perms[$key][1] ?? 'all');
                    if (!$editable && !$granted) continue; ?>
                    <tr>
                        <td><b><?= e($label) ?></b><?php if (isset($hints[$key])): ?><small class="muted block"><?= e($hints[$key]) ?></small><?php endif; ?></td>
                        <?php foreach (array_keys(PERM_ACTIONS) as $act): ?>
                            <td class="center">
                                <?php if (!in_array($act, $actions, true)): ?><span class="muted">–</span>
                                <?php elseif ($editable): ?>
                                    <input type="checkbox" class="perm-cb" data-act="<?= $act ?>" name="perm[<?= e($key) ?>][<?= $act ?>]" value="1" <?= in_array($act, $granted, true) ? 'checked' : '' ?> aria-label="<?= e($label . ' ' . $act) ?>">
                                <?php else: ?><?= in_array($act, $granted, true) ? '<span class="text-green">✔</span>' : '<span class="muted">✕</span>' ?>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                        <td>
                            <?php if (!$scoped): ?><span class="muted">All records</span>
                            <?php elseif ($editable): ?>
                                <select name="scope[<?= e($key) ?>]">
                                    <?php foreach (SCOPES as $sk => $sl): ?><option value="<?= $sk ?>" <?= $scope === $sk ? 'selected' : '' ?>><?= e($sl) ?></option><?php endforeach; ?>
                                </select>
                            <?php else: ?><?= e(SCOPES[$scope] ?? 'All records') ?>
                            <?php endif; ?>
                        </td>
                        <?php if ($editable): ?><td class="center"><input type="checkbox" class="row-all" aria-label="All for <?= e($label) ?>" <?= count($granted) === count($actions) ? 'checked' : '' ?>></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}
