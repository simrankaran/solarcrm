<?php
$month = (string)($_GET['m'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');
$first = strtotime($month . '-01');
$from = date('Y-m-01', $first);
$to = date('Y-m-t', $first);
$mineOnly = !empty($_GET['mine']);
$me = (int)uid();

$events = [];
$add = static function (string $date, string $label, string $href, string $tone) use (&$events) {
    $events[$date][] = [$label, $href, $tone];
};
if (can('leads')) {
    foreach (rows("SELECT id, name, next_follow_up d FROM leads WHERE " . scope_sql('leads') . " AND next_follow_up BETWEEN ? AND ? AND status NOT IN ('Won','Lost')" . ($mineOnly ? " AND assigned_to = $me" : ''), [$from, $to]) as $r) {
        $add($r['d'], 'Follow-up: ' . $r['name'], url('leads', ['a' => 'view', 'id' => $r['id']]), 'blue');
    }
}
if (can('tasks')) foreach (rows("SELECT id, title, due_date d FROM tasks WHERE " . scope_sql('tasks') . " AND due_date BETWEEN ? AND ? AND status <> 'Completed'" . ($mineOnly ? " AND assigned_to = $me" : ''), [$from, $to]) as $r) {
    $add($r['d'], 'Task: ' . $r['title'], url('tasks', ['a' => 'view', 'id' => $r['id']]), 'gray');
}
if (can('surveys')) {
    foreach (rows("SELECT s.id, s.survey_date d, COALESCE(l.name, c.name, s.survey_no) n FROM site_surveys s LEFT JOIN leads l ON l.id = s.lead_id LEFT JOIN customers c ON c.id = s.customer_id
                   WHERE " . scope_sql('surveys', 's') . " AND s.survey_date BETWEEN ? AND ? AND s.status <> 'Cancelled'" . ($mineOnly ? " AND s.surveyor_id = $me" : ''), [$from, $to]) as $r) {
        $add($r['d'], 'Survey: ' . $r['n'], url('surveys', ['a' => 'view', 'id' => $r['id']]), 'violet');
    }
}
if (can('projects')) {
    $mineSql = ($mineOnly ? " AND (manager_id = $me OR installer_id = $me)" : '') . ' AND ' . scope_sql('projects');
    foreach (rows("SELECT id, name, start_date d FROM projects WHERE start_date BETWEEN ? AND ? AND status <> 'Cancelled'$mineSql", [$from, $to]) as $r) {
        $add($r['d'], 'Start: ' . $r['name'], url('projects', ['a' => 'view', 'id' => $r['id']]), 'amber');
    }
    foreach (rows("SELECT id, name, target_date d FROM projects WHERE target_date BETWEEN ? AND ? AND status NOT IN ('Cancelled','Completed')$mineSql", [$from, $to]) as $r) {
        $add($r['d'], 'Deadline: ' . $r['name'], url('projects', ['a' => 'view', 'id' => $r['id']]), 'red');
    }
    foreach (rows("SELECT m.name, m.due_date d, p.id, p.name AS project FROM project_milestones m JOIN projects p ON p.id = m.project_id
                   WHERE " . scope_sql('projects', 'p') . " AND m.due_date BETWEEN ? AND ? AND m.status <> 'Done'" . ($mineOnly ? " AND (p.manager_id = $me OR p.installer_id = $me)" : ''), [$from, $to]) as $r) {
        $add($r['d'], $r['name'] . ' · ' . $r['project'], url('projects', ['a' => 'view', 'id' => $r['id']]) . '#milestones', 'amber');
    }
}
if (can('tickets')) {
    foreach (rows("SELECT id, subject, visit_date d FROM tickets WHERE " . scope_sql('tickets') . " AND visit_date BETWEEN ? AND ? AND status NOT IN ('Resolved','Closed')" . ($mineOnly ? " AND assigned_to = $me" : ''), [$from, $to]) as $r) {
        $add($r['d'], 'Service: ' . $r['subject'], url('tickets', ['a' => 'view', 'id' => $r['id']]), 'green');
    }
}
if (can('amc') && !$mineOnly) {
    foreach (rows("SELECT a.id, a.next_visit_date d, c.name FROM amc_contracts a LEFT JOIN customers c ON c.id = a.customer_id WHERE a.next_visit_date BETWEEN ? AND ? AND a.status = 'Active'", [$from, $to]) as $r) {
        $add($r['d'], 'AMC visit: ' . $r['name'], url('amc', ['a' => 'view', 'id' => $r['id']]), 'green');
    }
}
if (can('invoices') && !$mineOnly) {
    foreach (rows("SELECT i.id, i.invoice_no, i.due_date d FROM invoices i WHERE " . scope_sql('invoices', 'i') . " AND i.due_date BETWEEN ? AND ? AND i.status IN ('Sent','Partially Paid')", [$from, $to]) as $r) {
        $add($r['d'], 'Payment due: ' . $r['invoice_no'], url('invoices', ['a' => 'view', 'id' => $r['id']]), 'red');
    }
}

$prev = date('Y-m', strtotime('-1 month', $first));
$next = date('Y-m', strtotime('+1 month', $first));
$startDow = (int)date('N', $first); // 1 = Monday
$days = (int)date('t', $first);
$extra = $mineOnly ? ['mine' => 1] : [];
layout_header('Calendar', 'calendar');
?>
<div class="page-head">
    <div>
        <h1><?= date('F Y', $first) ?></h1>
        <p class="muted">Follow-ups, surveys, installations, service visits and payment due dates.</p>
    </div>
    <div class="actions">
        <a class="btn <?= $mineOnly ? 'btn-primary' : '' ?>" href="<?= e(url('calendar', ['m' => $month] + ($mineOnly ? [] : ['mine' => 1]))) ?>"><?= $mineOnly ? 'Showing: mine' : 'Only mine' ?></a>
        <a class="btn" href="<?= e(url('calendar', ['m' => $prev] + $extra)) ?>">← <?= date('M', strtotime($prev . '-01')) ?></a>
        <a class="btn" href="<?= e(url('calendar', $extra)) ?>">Today</a>
        <a class="btn" href="<?= e(url('calendar', ['m' => $next] + $extra)) ?>"><?= date('M', strtotime($next . '-01')) ?> →</a>
    </div>
</div>
<div class="card calendar">
    <div class="cal-head"><?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $d): ?><span><?= $d ?></span><?php endforeach; ?></div>
    <div class="cal-grid">
        <?php for ($i = 1; $i < $startDow; $i++): ?><div class="cal-day off"></div><?php endfor; ?>
        <?php for ($d = 1; $d <= $days; $d++):
            $date = sprintf('%s-%02d', $month, $d);
            $list = $events[$date] ?? []; ?>
            <div class="cal-day<?= $date === date('Y-m-d') ? ' today' : '' ?>">
                <span class="cal-num"><?= $d ?></span>
                <?php foreach (array_slice($list, 0, 4) as $ev): ?>
                    <a class="cal-ev ev-<?= $ev[2] ?>" href="<?= e($ev[1]) ?>" title="<?= e($ev[0]) ?>"><?= e($ev[0]) ?></a>
                <?php endforeach; ?>
                <?php if (count($list) > 4): ?><small class="muted">+<?= count($list) - 4 ?> more</small><?php endif; ?>
            </div>
        <?php endfor; ?>
        <?php for ($i = ($startDow - 1 + $days) % 7; $i > 0 && $i < 7; $i++): ?><div class="cal-day off"></div><?php endfor; ?>
    </div>
</div>
<?php layout_footer(); ?>
