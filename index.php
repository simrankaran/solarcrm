<?php
require __DIR__ . '/includes/bootstrap.php';

boot_web();

$p = (string)($_GET['p'] ?? 'dashboard');
$a = (string)($_GET['a'] ?? 'list');
$id = (int)($_GET['id'] ?? 0);
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost) verify_csrf();

$mods = modules();

/* Notes, documents, milestones, task completion, kanban moves, notifications (each checks its own permission) */
if ($p === 'do') {
    generic_action($a);
    exit;
}

/* Table modules */
if (isset($mods[$p])) {
    $mod = $mods[$p];
    $need = ['new' => 'create', 'edit' => 'edit', 'delete' => 'delete', 'export' => 'export', 'save' => $id ? 'edit' : 'create'][$a] ?? 'view';
    if (!can($p, $need)) deny();
    $formState = null;
    switch ($a) {
        case 'save':
            if (!$isPost) redirect(url($p));
            $formState = crud_save($p, $mod, $id);
            break;
        case 'delete':
            if (!$isPost) redirect(url($p));
            crud_delete($p, $mod, $id);
            break;
        case 'export':
            crud_export($p, $mod);
            break;
        case 'print':
            if (!empty($mod['items'])) {
                require __DIR__ . '/pages/print.php';
                exit;
            }
            redirect(url($p));
            break;
        case 'convert':
        case 'to_project':
        case 'to_invoice':
            if (!$isPost) redirect(url($p, ['a' => 'view', 'id' => $id]));
            module_action($p, $a, $id);
            break;
    }
    layout_header($mod['title'], $p);
    if ($formState !== null) {
        crud_form($p, $mod, $id, $formState[0], $formState[1], $formState[2]);
    } elseif ($a === 'new' || ($a === 'edit' && $id && empty($mod['noedit']))) {
        crud_form($p, $mod, $a === 'edit' ? $id : 0);
    } elseif ($a === 'view' && $id) {
        crud_view($p, $mod, $id);
    } else {
        crud_list($p, $mod);
    }
    layout_footer();
    exit;
}

/* Standalone pages */
$pageFiles = ['dashboard', 'calendar', 'pipeline', 'calculator', 'reports', 'activity', 'roles', 'settings', 'profile', 'search',
    'notifications', 'automations', 'integrations', 'backups', 'ai', 'ai_insights', 'help'];
if (!in_array($p, $pageFiles, true)) {
    $p = 'dashboard';
}
if (!can($p)) deny();
require __DIR__ . '/pages/' . $p . '.php';
