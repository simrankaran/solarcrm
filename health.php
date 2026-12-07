<?php
/**
 * Health check for uptime monitors and load balancers.
 *   GET /health.php                → {"status":"ok"} (200) or {"status":"error"} (503)
 *   GET /health.php?token=<cron token, Platform console> → full details
 */
define('NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: no-store');

$checks = [];
$healthy = true;
$start = microtime(true);
try {
    platform_db()->query('SELECT 1')->fetchColumn();
    platform_ready();
    $checks['database'] = ['ok' => true, 'ms' => round((microtime(true) - $start) * 1000, 1)];
} catch (Throwable $ex) {
    $checks['database'] = ['ok' => false, 'error' => 'unreachable'];
    $healthy = false;
}
$dataOk = is_dir(DATA_DIR) && is_writable(DATA_DIR);
$checks['storage'] = ['ok' => $dataOk, 'free_gb' => $dataOk ? round(disk_free_space(DATA_DIR) / 1073741824, 2) : null];
if (!$dataOk || ($checks['storage']['free_gb'] !== null && $checks['storage']['free_gb'] < 1)) $healthy = false;

$detailed = $healthy && hash_equals(platform_setting('cron_token'), (string)($_GET['token'] ?? ''));
if (!$detailed) {
    json_out(['status' => $healthy ? 'ok' : 'error', 'version' => APP_VERSION], $healthy ? 200 : 503);
}

$cronLast = (int)platform_setting('cron_last', '0');
$checks['scheduler'] = ['ok' => $cronLast > time() - 900, 'last_run' => $cronLast ? date('c', $cronLast) : null, 'duration_ms' => (int)platform_setting('cron_duration_ms', '0')];
$workspaces = [];
foreach (prows("SELECT * FROM tenants WHERE status = 'active' ORDER BY id") as $t) {
    $w = ['slug' => $t['slug']];
    try {
        with_tenant($t, static function () use (&$w) {
            $w['schema'] = (int)setting('schema_version');
            $w['jobs_pending'] = (int)val("SELECT COUNT(*) FROM jobs WHERE status = 'pending'");
            $w['jobs_failed'] = (int)val("SELECT COUNT(*) FROM jobs WHERE status = 'failed'");
            $newest = 0;
            foreach (glob(backup_dir() . '/*.scbk') ?: [] as $f) $newest = max($newest, filemtime($f));
            $w['last_backup'] = $newest ? date('c', $newest) : null;
            $w['backup_ok'] = $newest > time() - 2 * 86400;
        });
    } catch (Throwable $ex) {
        $w['error'] = $ex->getMessage();
    }
    $workspaces[] = $w;
}
json_out([
    'status' => $healthy ? 'ok' : 'error', 'version' => APP_VERSION, 'php' => PHP_VERSION, 'time' => date('c'),
    'checks' => $checks, 'workspaces' => $workspaces,
], $healthy ? 200 : 503);
