<?php
$items = rows('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 200', [uid()]);
$unread = count(array_filter($items, static fn($n) => !(int)$n['is_read']));
layout_header('Notifications', 'notifications');
?>
<div class="page-head">
    <div><h1>Notifications</h1><p class="muted"><?= $unread ?> unread</p></div>
    <div class="actions">
        <?php if ($unread): ?><form method="post" action="<?= e(url('do', ['a' => 'notif_read_all'])) ?>"><?= csrf_field() ?><button class="btn" type="submit">Mark all as read</button></form><?php endif; ?>
    </div>
</div>
<div class="card">
    <ul class="list notif-list">
        <?php foreach ($items as $n): ?>
            <li class="<?= (int)$n['is_read'] ? '' : 'unread' ?>">
                <a href="<?= e(url('do', ['a' => 'notif_open', 'id' => $n['id']])) ?>"><b><?= e($n['title']) ?></b><?php if ($n['body']): ?><small><?= e($n['body']) ?></small><?php endif; ?></a>
                <small class="muted"><?= e(fdatetime($n['created_at'])) ?></small>
            </li>
        <?php endforeach; ?>
        <?php if (!$items): ?><li class="muted">No notifications yet. You'll be notified when records are assigned to you and when automations ask for your attention.</li><?php endif; ?>
    </ul>
</div>
<?php layout_footer(); ?>
