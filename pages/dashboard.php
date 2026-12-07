<?php
$u = user();
$me = (int)$u['id'];
$seeSales = can('leads');
$seeFinance = can('invoices');
$seeProjects = can('projects');
$seeService = can('tickets');
$monthStart = date('Y-m-01');
// Every figure respects the role's data access (all / own + team / own).
$sL = scope_sql('leads');
$sLl = scope_sql('leads', 'l');
$sP = scope_sql('projects');
$sPp = scope_sql('projects', 'p');
$sPay = scope_sql('payments');
$sE = scope_sql('expenses');
$sT = scope_sql('tickets');

/*
 * The totals and charts are cached per user. The key includes the newest audit-log id, so any change
 * anywhere in the workspace refreshes them immediately; repeated views between changes are instant.
 */
$version = (int)val('SELECT COALESCE(MAX(id), 0) FROM audit_log');
extract(cache_remember("dashboard:$me:" . (int)$u['role_id'] . ":$version:" . date('Y-m-d'), 900,
    static function () use ($seeSales, $seeFinance, $seeProjects, $seeService, $monthStart, $sL, $sP, $sPay, $sE, $sT) {
$kpis = [];
$funnel = $sources = $months = $exp = $ordered = [];
if ($seeSales) {
    // One pass over the leads for all the sales figures.
    $l = row("SELECT SUM(status NOT IN ('Won','Lost')) open_n, COALESCE(SUM(CASE WHEN status NOT IN ('Won','Lost') THEN estimated_value END),0) open_v,
                     SUM(created_at >= ?) new_month, SUM(status = 'Won') won, SUM(status IN ('Won','Lost')) closed
              FROM leads WHERE $sL", [$monthStart]);
    $kpis[] = ['Open leads', number_format((int)$l['open_n']), (int)$l['new_month'] . ' new this month', 'target', 'blue', url('leads', ['view' => 'open'])];
    $kpis[] = ['Pipeline value', money($l['open_v']), 'Win rate ' . ((int)$l['closed'] ? round($l['won'] / $l['closed'] * 100) : 0) . '%', 'columns', 'violet', url('pipeline')];
    $counts = [];
    foreach (rows("SELECT status, COUNT(*) c FROM leads WHERE $sL GROUP BY status") as $r) $counts[$r['status']] = (int)$r['c'];
    foreach (LEAD_STATUSES as $s) $funnel[$s] = $counts[$s] ?? 0;
    foreach (rows("SELECT COALESCE(NULLIF(source,''),'Unknown') s, COUNT(*) c FROM leads WHERE $sL GROUP BY s ORDER BY c DESC LIMIT 8") as $r) $sources[$r['s']] = (int)$r['c'];
}
if ($seeFinance) {
    for ($i = 5; $i >= 0; $i--) {
        $k = date('M', strtotime('first day of -' . $i . ' month'));
        $months[$k] = 0;
        $exp[$k] = 0;
    }
    $from = date('Y-m-01', strtotime('first day of -5 month'));
    foreach (rows("SELECT DATE_FORMAT(payment_date, '%Y-%m') m, SUM(amount) v FROM payments WHERE $sPay AND payment_date >= ? GROUP BY m", [$from]) as $r) {
        $months[date('M', strtotime($r['m'] . '-01'))] = (float)$r['v'];
    }
    foreach (rows("SELECT DATE_FORMAT(expense_date, '%Y-%m') m, SUM(amount) v FROM expenses WHERE $sE AND expense_date >= ? GROUP BY m", [$from]) as $r) {
        $exp[date('M', strtotime($r['m'] . '-01'))] = (float)$r['v'];
    }
}
if ($seeProjects) {
    $stages = [];
    foreach (rows("SELECT status, COUNT(*) c FROM projects WHERE $sP AND status NOT IN ('Completed','Cancelled') GROUP BY status") as $r) $stages[$r['status']] = (int)$r['c'];
    foreach (PROJECT_STATUSES as $s) if (isset($stages[$s])) $ordered[$s] = $stages[$s];
}
if ($seeProjects) {
    $active = (int)val("SELECT COUNT(*) FROM projects WHERE $sP AND status NOT IN ('Completed','Cancelled','On Hold')");
    $kw = val("SELECT COALESCE(SUM(system_size_kw),0) FROM projects WHERE $sP AND status IN ('Commissioned','Completed')");
    $kpis[] = ['Active projects', number_format($active), 'Installations in progress', 'sun', 'amber', url('projects', ['view' => 'active'])];
    $kpis[] = ['Capacity installed', (num($kw) ?: '0') . ' kW', 'Commissioned systems', 'chart', 'green', url('projects', ['view' => 'done'])];
}
if ($seeFinance) {
    $collected = val("SELECT COALESCE(SUM(amount),0) FROM payments WHERE $sPay AND payment_date >= ?", [$monthStart]);
    $due = row("SELECT COALESCE(SUM(total - amount_paid),0) v, COUNT(*) c FROM invoices WHERE " . scope_sql('invoices') . " AND status IN ('Sent','Partially Paid')");
    $kpis[] = ['Collected this month', money($collected), date('F Y'), 'cash', 'green', url('payments')];
    $kpis[] = ['Receivables', money($due['v']), $due['c'] . ' unpaid invoice' . ((int)$due['c'] === 1 ? '' : 's'), 'receipt', 'red', url('invoices', ['view' => 'unpaid'])];
}
if ($seeService) {
    $openT = (int)val("SELECT COUNT(*) FROM tickets WHERE $sT AND status NOT IN ('Resolved','Closed')");
    $kpis[] = ['Open service tickets', number_format($openT), 'Awaiting resolution', 'wrench', 'amber', url('tickets', ['view' => 'open'])];
}
return compact('kpis', 'funnel', 'sources', 'months', 'exp', 'ordered');
}));
$myTasks = (int)val("SELECT COUNT(*) FROM tasks WHERE assigned_to = ? AND status <> 'Completed'", [$me]);
if (can('tasks')) $kpis[] = ['My open tasks', number_format($myTasks), 'Assigned to you', 'check', 'blue', url('tasks', ['view' => 'mine'])];

layout_header('Dashboard', 'dashboard');
$hour = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
// Today at a glance (the signed-in user's own work).
$fuDue = $seeSales ? (int)val("SELECT COUNT(*) FROM leads WHERE status NOT IN ('Won','Lost') AND next_follow_up <= CURDATE() AND $sL") : null;
$tasksLate = can('tasks') ? (int)val("SELECT COUNT(*) FROM tasks WHERE assigned_to = ? AND status <> 'Completed' AND due_date < CURDATE()", [$me]) : null;
$unread = (int)val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$me]);
?>
<div class="hero">
    <div>
        <div class="eyebrow"><?= icon('sun') ?> <?= e(date('l, d F Y')) ?></div>
        <h1><?= $greet ?>, <?= e(explode(' ', $u['name'])[0]) ?></h1>
        <p><?= e(setting('company_name', tenant()['name'] ?? '')) ?> · here is what needs you today.</p>
        <div class="hero-chips">
            <?php if ($fuDue !== null): ?><a class="hero-chip<?= $fuDue ? ' warn' : '' ?>" href="<?= e(url('leads', ['view' => 'followup'])) ?>"><b><?= $fuDue ?></b> follow-up<?= $fuDue === 1 ? '' : 's' ?> due</a><?php endif; ?>
            <?php if ($tasksLate !== null): ?><a class="hero-chip<?= $tasksLate ? ' warn' : '' ?>" href="<?= e(url('tasks', ['view' => 'mine'])) ?>"><b><?= $myTasks ?></b> open task<?= $myTasks === 1 ? '' : 's' ?><?= $tasksLate ? ' · <b>' . $tasksLate . '</b> overdue' : '' ?></a><?php endif; ?>
            <a class="hero-chip<?= $unread ? ' warn' : '' ?>" href="<?= e(url('notifications')) ?>"><b><?= $unread ?></b> unread notification<?= $unread === 1 ? '' : 's' ?></a>
        </div>
    </div>
    <div class="actions">
        <?php if (can('calculator')): ?><a class="btn" href="<?= e(url('calculator')) ?>"><?= icon('calc') ?> Solar calculator</a><?php endif; ?>
        <?php if (can('quotes', 'create')): ?><a class="btn" href="<?= e(url('quotes', ['a' => 'new'])) ?>"><?= icon('file') ?> New quotation</a><?php endif; ?>
        <?php if (can('leads', 'create')): ?><a class="btn btn-primary" href="<?= e(url('leads', ['a' => 'new'])) ?>"><?= icon('plus') ?> New lead</a><?php endif; ?>
    </div>
</div>

<div class="kpis">
    <?php foreach ($kpis as $k): ?>
        <a class="kpi" href="<?= e($k[5]) ?>">
            <span class="kpi-icon tone-<?= $k[4] ?>"><?= icon($k[3]) ?></span>
            <span class="kpi-label"><?= e($k[0]) ?></span>
            <b><?= e($k[1]) ?></b>
            <small><?= e($k[2]) ?></small>
        </a>
    <?php endforeach; ?>
</div>

<?php if (ai_on()):
    $aiRecs = ai_cached('recs:dash', static fn() => ai_recommendations(5)); ?>
    <div class="card ai-briefing">
        <div class="card-head">
            <h3 class="card-title"><?= icon('sparkle') ?> AI briefing · your next best actions</h3>
            <span><?php if (can('ai_insights')): ?><a href="<?= e(url('ai_insights')) ?>">AI Insights →</a> <?php endif; ?><a href="<?= e(url('ai')) ?>">Ask AI →</a></span>
        </div>
        <?php if ($aiRecs): ?>
            <ul class="ai-list">
                <?php foreach ($aiRecs as $r): ?>
                    <li><span><a href="<?= e(url($r['module'], ['a' => 'view', 'id' => $r['id']])) ?>"><b><?= e($r['label']) ?></b></a> — <?= e($r['action']) ?></span><small class="muted"><?= e($r['reason']) ?></small></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="muted">Nothing urgent in your records right now.</p>
        <?php endif; ?>
        <p class="muted tiny">AI suggestions from your own records. Nothing is changed automatically.</p>
    </div>
<?php endif; ?>

<div class="grid-2">
    <?php if ($seeSales): ?>
        <div class="card">
            <div class="card-head"><h3 class="card-title">Sales funnel</h3><a href="<?= e(url('pipeline')) ?>">Open pipeline →</a></div>
            <?php bar_chart($funnel, false, 'blue'); ?>
        </div>
    <?php endif; ?>

    <?php if ($seeFinance): ?>
        <div class="card">
            <div class="card-head"><h3 class="card-title">Collections vs expenses · last 6 months</h3><?php if (can('reports')): ?><a href="<?= e(url('reports')) ?>">Reports →</a><?php endif; ?></div>
            <?php column_chart($months, $exp, ['Collected', 'Expenses']); ?>
        </div>
    <?php endif; ?>

    <?php if ($seeSales):
        $fu = rows("SELECT l.id, l.name, l.phone, l.status, l.next_follow_up, u.name AS owner FROM leads l LEFT JOIN users u ON u.id = l.assigned_to
                    WHERE $sLl AND l.next_follow_up <= CURDATE() AND l.status NOT IN ('Won','Lost') ORDER BY l.next_follow_up LIMIT 8"); ?>
        <div class="card">
            <div class="card-head"><h3 class="card-title">Follow-ups due <span class="count"><?= count($fu) ?></span></h3><a href="<?= e(url('leads', ['view' => 'followup'])) ?>">View all →</a></div>
            <ul class="list">
                <?php foreach ($fu as $l): ?>
                    <li><a href="<?= e(url('leads', ['a' => 'view', 'id' => $l['id']])) ?>"><b><?= e($l['name']) ?></b><small><?= e($l['phone']) ?><?= $l['owner'] ? ' · ' . e($l['owner']) : '' ?></small></a>
                        <span><?= badge($l['status']) ?><small class="<?= $l['next_follow_up'] < date('Y-m-d') ? 'text-red' : 'muted' ?>"><?= $l['next_follow_up'] === date('Y-m-d') ? 'Today' : e(fdate($l['next_follow_up'])) ?></small></span></li>
                <?php endforeach; ?>
                <?php if (!$fu): ?><li class="muted">You're all caught up. No follow-ups pending.</li><?php endif; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if (can('tasks')):
        $tasks = rows("SELECT * FROM tasks WHERE assigned_to = ? AND status <> 'Completed' ORDER BY due_date IS NULL, due_date LIMIT 8", [$me]); ?>
    <div class="card">
        <div class="card-head"><h3 class="card-title">My tasks <span class="count"><?= $myTasks ?></span></h3><?php if (can('tasks', 'create')): ?><a href="<?= e(url('tasks', ['a' => 'new'])) ?>">+ Add task</a><?php endif; ?></div>
        <ul class="task-list">
            <?php foreach ($tasks as $t): $late = $t['due_date'] && $t['due_date'] < date('Y-m-d'); ?>
                <li><?= can('tasks', 'edit') ? post_button(url('do', ['a' => 'task_done']), '○', 'link task-check', '', ['id' => $t['id']]) : '<span class="task-check">○</span>' ?>
                    <div><a href="<?= e(url('tasks', ['a' => 'view', 'id' => $t['id']])) ?>"><?= e($t['title']) ?></a>
                        <small class="<?= $late ? 'text-red' : 'muted' ?>"><?= e($t['due_date'] ? fdate($t['due_date']) : 'No due date') ?> · <?= e($t['priority']) ?></small></div></li>
            <?php endforeach; ?>
            <?php if (!$tasks): ?><li class="muted">No open tasks assigned to you.</li><?php endif; ?>
        </ul>
    </div>
    <?php endif; ?>

    <?php if ($seeProjects):
        $upcoming = rows("SELECT p.id, p.name, p.status, p.target_date, c.name AS customer FROM projects p LEFT JOIN customers c ON c.id = p.customer_id
                          WHERE $sPp AND p.status NOT IN ('Completed','Commissioned','Cancelled') AND p.target_date IS NOT NULL ORDER BY p.target_date LIMIT 6"); ?>
        <div class="card">
            <div class="card-head"><h3 class="card-title">Projects by stage</h3><a href="<?= e(url('projects')) ?>">All projects →</a></div>
            <?php bar_chart($ordered, false, 'amber'); ?>
        </div>
        <div class="card">
            <div class="card-head"><h3 class="card-title">Upcoming project deadlines</h3></div>
            <ul class="list">
                <?php foreach ($upcoming as $pr): ?>
                    <li><a href="<?= e(url('projects', ['a' => 'view', 'id' => $pr['id']])) ?>"><b><?= e($pr['name']) ?></b><small><?= e($pr['customer']) ?></small></a>
                        <span><?= badge($pr['status']) ?><small class="<?= $pr['target_date'] < date('Y-m-d') ? 'text-red' : 'muted' ?>"><?= e(fdate($pr['target_date'])) ?></small></span></li>
                <?php endforeach; ?>
                <?php if (!$upcoming): ?><li class="muted">No project deadlines set.</li><?php endif; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($seeSales): ?>
        <div class="card">
            <div class="card-head"><h3 class="card-title">Lead sources</h3></div>
            <?php bar_chart($sources, false, 'violet'); ?>
        </div>
    <?php endif; ?>

    <?php if (can('products')):
        $low = rows("SELECT id, name, stock_qty, reorder_level, unit FROM products WHERE is_active = 'Yes' AND reorder_level > 0 AND stock_qty <= reorder_level ORDER BY stock_qty LIMIT 6"); ?>
        <div class="card">
            <div class="card-head"><h3 class="card-title">Low stock alerts <span class="count"><?= count($low) ?></span></h3><a href="<?= e(url('products', ['view' => 'low'])) ?>">View all →</a></div>
            <ul class="list">
                <?php foreach ($low as $pr): ?>
                    <li><a href="<?= e(url('products', ['a' => 'view', 'id' => $pr['id']])) ?>"><b><?= e($pr['name']) ?></b><small>Reorder at <?= e(num($pr['reorder_level'])) ?> <?= e($pr['unit']) ?></small></a>
                        <span class="text-red"><b><?= e(num($pr['stock_qty']) ?: '0') ?></b> left</span></li>
                <?php endforeach; ?>
                <?php if (!$low): ?><li class="muted">Stock levels are healthy.</li><?php endif; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if (can('activity')):
        $logs = rows("SELECT action, user_name, summary AS details, created_at FROM audit_log WHERE category IN ('record','automation') ORDER BY id DESC LIMIT 8"); ?>
        <div class="card">
            <div class="card-head"><h3 class="card-title">Recent activity</h3><a href="<?= e(url('activity')) ?>">Audit log →</a></div>
            <ul class="list">
                <?php foreach ($logs as $l): ?>
                    <li><span><b><?= e($l['user_name'] ?? 'System') ?></b> <?= e(lcfirst($l['action'])) ?><?= $l['details'] ? ' — ' . e($l['details']) : '' ?></span><small class="muted"><?= e(fdatetime($l['created_at'])) ?></small></li>
                <?php endforeach; ?>
                <?php if (!$logs): ?><li class="muted">Nothing yet.</li><?php endif; ?>
            </ul>
        </div>
    <?php endif; ?>
</div>
<?php layout_footer(); ?>
