<?php
function layout_header(string $title, string $active): void
{
    $u = user();
    $mods = modules();
    $pages = pages();
    $nav = [
        'Workspace' => ['dashboard', 'calendar', 'tasks'],
        'Sales' => ['leads', 'pipeline', 'customers', 'surveys', 'quotes', 'calculator'],
        'Operations' => ['projects', 'applications'],
        'Inventory' => ['products', 'stock', 'suppliers'],
        'Finance' => ['invoices', 'payments', 'expenses'],
        'Service' => ['tickets', 'amc'],
        'Insights' => ['ai', 'ai_insights', 'reports'],
        'Admin' => ['users', 'roles', 'automations', 'integrations', 'backups', 'activity', 'settings'],
    ];
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    $initials = strtoupper(mb_substr($u['name'], 0, 1));
    $unread = (int)val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$u['id']]);
    if (!headers_sent() && !ini_get('zlib.output_compression')) ob_start('ob_gzhandler');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf" content="<?= csrf_token() ?>">
    <title><?= e($title) ?> · <?= e(setting('company_name', APP_NAME)) ?></title>
    <link rel="stylesheet" href="assets/style.css?v=<?= APP_VERSION ?>">
</head>
<body>
<div class="app">
    <aside class="sidebar" id="sidebar">
        <a class="brand" href="index.php">
            <span class="brand-mark"><?= icon('sun') ?></span>
            <span><b><?= e(APP_NAME) ?></b><small title="Workspace: <?= e(tenant()['slug']) ?>"><?= e(setting('company_name', tenant()['name'])) ?></small></span>
        </a>
        <nav>
            <?php foreach ($nav as $group => $keys):
                $links = '';
                foreach ($keys as $k) {
                    if (!can($k)) continue;
                    if (in_array($k, ['ai', 'ai_insights'], true) && setting('ai_enabled', '1') !== '1') continue;
                    $label = isset($mods[$k]) ? $mods[$k]['title'] : $pages[$k][0];
                    $ic = isset($mods[$k]) ? $mods[$k]['icon'] : $pages[$k][1];
                    $links .= '<a class="' . ($active === $k ? 'active' : '') . '" href="' . e(url($k)) . '">' . icon($ic) . '<span>' . e($label) . '</span></a>';
                }
                if ($links === '') continue; ?>
                <div class="nav-group"><?= e($group) ?></div>
                <?= $links ?>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-foot">
            <a class="help-card" href="<?= e(url('help')) ?>">
                <b><?= icon('book') ?> Help &amp; guide</b>
                <small>Getting started, how-tos for every module and the AI assistant.</small>
            </a>
            <div class="sidebar-ver"><?= e(APP_NAME) ?> <?= e(APP_VERSION) ?></div>
        </div>
    </aside>
    <div class="main">
        <header class="topbar">
            <button class="menu-btn" type="button" id="menu-btn" aria-label="Menu"><?= icon('log') ?></button>
            <form class="search" method="get" action="index.php">
                <input type="hidden" name="p" value="search">
                <input type="search" name="q" id="global-search" placeholder="Search leads, customers, projects, invoices..." value="<?= $active === 'search' ? e($_GET['q'] ?? '') : '' ?>">
                <span class="search-kbd" title="Press / to search">/</span>
            </form>
            <div class="top-actions">
                <?php if (ai_on()): ?><a class="btn btn-sm btn-ai<?= $active === 'ai' ? ' active' : '' ?>" href="<?= e(url('ai')) ?>" title="Ask the AI assistant (read-only)"><?= icon('sparkle') ?> Ask AI</a><?php endif; ?>
                <?php if (can('leads', 'create')): ?><a class="btn btn-primary btn-sm" href="<?= e(url('leads', ['a' => 'new'])) ?>"><?= icon('plus') ?> Lead</a><?php endif; ?>
                <a class="icon-btn help-btn<?= $active === 'help' ? ' active' : '' ?>" href="<?= e(url('help')) ?>#<?= e(help_topic_for($active)) ?>" title="Help for this page"><?= icon('help') ?></a>
                <a class="icon-btn bell<?= $active === 'notifications' ? ' active' : '' ?>" href="<?= e(url('notifications')) ?>" title="Notifications"><?= icon('bell') ?><?php if ($unread): ?><span class="bell-count"><?= $unread > 99 ? '99+' : $unread ?></span><?php endif; ?></a>
                <a class="user-chip" href="<?= e(url('profile')) ?>" title="My profile">
                    <span class="avatar"><?= e($initials) ?></span>
                    <span><b><?= e($u['name']) ?></b><small><?= e($u['role_name'] ?? 'No role') ?></small></span>
                </a>
                <form method="post" action="login.php?logout=1"><?= csrf_field() ?>
                    <button class="icon-btn" type="submit" title="Sign out"><?= icon('logout') ?></button>
                </form>
            </div>
        </header>
        <main class="content">
            <?php foreach ($flashes as $fl): ?>
                <div class="alert alert-<?= e($fl['type']) ?>"><?= e($fl['message']) ?></div>
            <?php endforeach; ?>
    <?php
}

function layout_footer(): void
{
    ?>
        </main>
    </div>
</div>
<script src="assets/app.js?v=<?= APP_VERSION ?>"></script>
</body>
</html>
    <?php
}

/** The help topic that explains a page or module (used by the "?" button in the top bar). */
function help_topic_for(string $page): string
{
    $map = [
        'leads' => 'leads', 'pipeline' => 'leads', 'customers' => 'leads', 'surveys' => 'quotes', 'quotes' => 'quotes', 'calculator' => 'quotes',
        'projects' => 'projects', 'applications' => 'projects', 'stock' => 'inventory', 'products' => 'inventory', 'suppliers' => 'inventory',
        'invoices' => 'finance', 'payments' => 'finance', 'expenses' => 'finance', 'tickets' => 'service', 'amc' => 'service',
        'tasks' => 'tasks', 'calendar' => 'tasks', 'notifications' => 'basics', 'dashboard' => 'basics', 'search' => 'basics', 'profile' => 'basics',
        'ai' => 'ai', 'ai_insights' => 'insights', 'reports' => 'reports', 'automations' => 'automations', 'integrations' => 'automations',
        'users' => 'admin', 'roles' => 'admin', 'settings' => 'admin', 'activity' => 'security', 'backups' => 'security',
    ];
    return $map[$page] ?? 'start';
}

function deny(): void
{
    http_response_code(403);
    layout_header('Access denied', '');
    echo '<div class="card empty"><h2>Access denied</h2><p>Your role (' . e(user()['role_name'] ?? 'none') . ') does not allow this. Ask an administrator if you need it.</p><a class="btn" href="index.php">Back to dashboard</a></div>';
    layout_footer();
    exit;
}

/** Horizontal bar chart: [label => value]. */
function bar_chart(array $data, bool $money = false, string $tone = 'blue'): void
{
    $max = $data ? max(array_map('floatval', $data)) : 0;
    if (!$data || $max <= 0) {
        echo '<p class="muted pad">No data yet.</p>';
        return;
    }
    echo '<div class="bars">';
    foreach ($data as $label => $v) {
        $pct = max(1, round((float)$v / $max * 100));
        echo '<div class="bar-row"><span class="bar-label">' . e($label) . '</span><span class="bar-track"><span class="bar-fill tone-' . e($tone) . '" style="width:' . $pct . '%"></span></span><span class="bar-value">' . e($money ? money($v) : num($v)) . '</span></div>';
    }
    echo '</div>';
}

/** Vertical column chart: [label => value]. */
function column_chart(array $data, array $data2 = [], array $legend = []): void
{
    $all = array_merge(array_values($data), array_values($data2));
    $max = $all ? max(array_map('floatval', $all)) : 0;
    if ($max <= 0) {
        echo '<p class="muted pad">No data yet.</p>';
        return;
    }
    if ($legend) {
        echo '<div class="legend"><span><i class="tone-green"></i>' . e($legend[0]) . '</span>' . (isset($legend[1]) ? '<span><i class="tone-amber"></i>' . e($legend[1]) . '</span>' : '') . '</div>';
    }
    echo '<div class="columns">';
    foreach ($data as $label => $v) {
        echo '<div class="col"><div class="col-bars">'
            . '<span class="col-bar tone-green" style="height:' . max(1, round((float)$v / $max * 100)) . '%" title="' . e(money($v)) . '"></span>';
        if ($data2) {
            echo '<span class="col-bar tone-amber" style="height:' . max(1, round((float)($data2[$label] ?? 0) / $max * 100)) . '%" title="' . e(money($data2[$label] ?? 0)) . '"></span>';
        }
        echo '</div><span class="col-label">' . e($label) . '</span></div>';
    }
    echo '</div>';
}
