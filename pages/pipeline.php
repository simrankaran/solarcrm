<?php
$owner = (string)($_GET['owner'] ?? '');
$where = ' WHERE ' . scope_sql('leads', 'l');
$params = [];
if (ctype_digit($owner)) {
    $where .= ' AND l.assigned_to = ?';
    $params[] = (int)$owner;
}
$canMove = can('leads', 'edit');
// Won / Lost columns only show the last 60 days so the board stays readable.
$leads = rows("SELECT l.*, u.name AS owner FROM leads l LEFT JOIN users u ON u.id = l.assigned_to$where
               AND (l.status NOT IN ('Won','Lost') OR l.updated_at >= DATE_SUB(NOW(), INTERVAL 60 DAY))
               ORDER BY l.next_follow_up IS NULL, l.next_follow_up, l.id DESC LIMIT 600", $params);
$cols = array_fill_keys(LEAD_STATUSES, []);
foreach ($leads as $l) {
    if (isset($cols[$l['status']])) $cols[$l['status']][] = $l;
}
$users = fk_options(['users', 'name']);
layout_header('Sales Pipeline', 'pipeline');
?>
<div class="page-head">
    <div>
        <h1>Sales pipeline</h1>
        <p class="muted"><?= $canMove ? 'Drag a card to another column to change its stage.' : 'View only: your role cannot change lead stages.' ?><?= scope_of('leads') !== 'all' ? ' Showing: ' . e(strtolower(SCOPES[scope_of('leads')])) . '.' : '' ?></p>
    </div>
    <div class="actions">
        <form method="get" action="index.php">
            <input type="hidden" name="p" value="pipeline">
            <select name="owner" class="autosubmit">
                <option value="">All salespeople</option>
                <?php foreach ($users as $uidOpt => $name): ?><option value="<?= $uidOpt ?>" <?= $owner === (string)$uidOpt ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
            </select>
        </form>
        <a class="btn" href="<?= e(url('leads')) ?>">List view</a>
        <?php if (can('leads', 'create')): ?><a class="btn btn-primary" href="<?= e(url('leads', ['a' => 'new'])) ?>"><?= icon('plus') ?> New lead</a><?php endif; ?>
    </div>
</div>
<div class="kanban" id="kanban">
    <?php foreach ($cols as $status => $items):
        $sum = array_sum(array_map(static fn($l) => (float)$l['estimated_value'], $items)); ?>
        <section class="kb-col" data-status="<?= e($status) ?>">
            <header>
                <span><?= badge($status) ?> <span class="count kb-count"><?= count($items) ?></span></span>
                <small class="muted"><?= e(money($sum)) ?></small>
            </header>
            <div class="kb-cards">
                <?php foreach ($items as $l): $late = $l['next_follow_up'] && $l['next_follow_up'] < date('Y-m-d') && !in_array($status, ['Won', 'Lost'], true); ?>
                    <article class="kb-card" draggable="<?= $canMove ? 'true' : 'false' ?>" data-id="<?= (int)$l['id'] ?>">
                        <a href="<?= e(url('leads', ['a' => 'view', 'id' => $l['id']])) ?>"><b><?= e($l['name']) ?></b></a>
                        <small class="muted"><?= e(trim(($l['city'] ?? '') . ($l['system_size_kw'] ? ' · ' . num($l['system_size_kw']) . ' kW' : ''), ' ·')) ?></small>
                        <div class="kb-meta">
                            <span><?= $l['estimated_value'] ? e(money($l['estimated_value'])) : '' ?></span>
                            <?php if ($l['next_follow_up']): ?><span class="<?= $late ? 'text-red' : 'muted' ?>"><?= e(date('d M', strtotime($l['next_follow_up']))) ?></span><?php endif; ?>
                        </div>
                        <?php if ($l['owner']): ?><small class="muted"><?= e($l['owner']) ?></small><?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
</div>
<?php layout_footer(); ?>
