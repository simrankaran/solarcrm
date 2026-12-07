<?php
/**
 * Background work for every workspace: send queued emails and webhooks, run time-based automations (hourly),
 * take the daily automatic backup, and back up the platform database (daily).
 *
 * Run it every 5 minutes from your scheduler:
 *   Linux cron:        *&#47;5 * * * *  php /path/to/cron.php
 *   Windows:           schtasks /Create /SC MINUTE /MO 5 /TN SolarCRM /TR "C:\xampp\php\php.exe C:\xampp\htdocs\solarcrm\cron.php"
 * Without a scheduler, page views start it in the background at most every 5 minutes.
 *
 * Other commands (command line only):
 *   php cron.php backup <workspace|all>     create a backup now
 *   php cron.php migrate                    upgrade every workspace database
 *   php cron.php verify-audit <workspace>   check the audit log's hash chain
 */
define('NO_SESSION', true);
define('CRON_REQUEST', true);
require __DIR__ . '/includes/bootstrap.php';

$cli = PHP_SAPI === 'cli';
if (!$cli) {
    platform_ready();
    if (!hash_equals(platform_setting('cron_token'), (string)($_GET['token'] ?? ''))) {
        http_response_code(403);
        exit('Forbidden');
    }
    ignore_user_abort(true);
    header('Content-Type: text/plain');
    header('Connection: close');
}
set_time_limit(900);
$out = static function (string $line) use ($cli): void {
    if ($cli) echo $line, PHP_EOL;
};
platform_ready();
$cmd = $cli ? ($argv[1] ?? 'run') : 'run';
$arg = $cli ? ($argv[2] ?? '') : '';
$tenantsFor = static function (string $slug): array {
    if ($slug === '' || $slug === 'all') return prows("SELECT * FROM tenants WHERE status = 'active' ORDER BY id");
    $t = tenant_by_slug($slug);
    if (!$t) {
        fwrite(STDERR, "Unknown workspace: $slug\n");
        exit(1);
    }
    return [$t];
};

if ($cmd === 'backup') {
    foreach ($tenantsFor($arg) as $t) {
        with_tenant($t, static function () use ($out, $t) {
            ensure_schema();
            $out($t['slug'] . ': ' . backup_create('manual'));
        });
    }
    exit(0);
}
if ($cmd === 'migrate') {
    foreach ($tenantsFor('all') as $t) {
        with_tenant($t, static function () use ($out, $t) {
            ensure_schema();
            $out($t['slug'] . ': schema version ' . setting('schema_version'));
        });
    }
    exit(0);
}
if ($cmd === 'verify-audit') {
    $ok = true;
    foreach ($tenantsFor($arg) as $t) {
        $res = with_tenant($t, static fn() => audit_verify(db(), 'audit_log'));
        $out($t['slug'] . ': ' . ($res['ok'] ? 'OK' : 'BROKEN') . ' - ' . $res['message']);
        $ok = $ok && $res['ok'];
    }
    $p = audit_verify(platform_db(), 'platform_audit');
    $out('platform: ' . ($p['ok'] ? 'OK' : 'BROKEN') . ' - ' . $p['message']);
    exit($ok && $p['ok'] ? 0 : 2);
}
if ($cmd !== 'run') {
    fwrite(STDERR, "Unknown command: $cmd\n");
    exit(1);
}

/* ---------- Regular run ---------- */
if (!(int)platform_db()->query("SELECT GET_LOCK('solarcrm_cron', 0)")->fetchColumn()) {
    $out('Another run is in progress.');
    exit(0);
}
$started = microtime(true);
platform_setting_set('cron_last', (string)time());
foreach (prows("SELECT * FROM tenants WHERE status = 'active' ORDER BY id") as $t) {
    try {
        with_tenant($t, static function () use ($out, $t) {
            ensure_schema();
            $jobs = jobs_run();
            $line = $t['slug'] . ': jobs ' . $jobs['done'] . ' sent, ' . $jobs['retry'] . ' retrying, ' . $jobs['failed'] . ' failed';
            if ((int)setting('automations_last', '0') < time() - 3300) {
                setting_set('automations_last', (string)time());
                $line .= '; automations ' . automations_scheduled() . ' matched';
                jobs_run(); // send anything the automations just queued
            }
            if (setting('backup_auto', '1') === '1' && (int)setting('backup_last_auto', '0') < time() - 86000) {
                setting_set('backup_last_auto', (string)time());
                $line .= '; backup ' . backup_create('scheduled');
            }
            $out($line);
        });
    } catch (Throwable $ex) {
        $out($t['slug'] . ': ERROR ' . $ex->getMessage());
        error_log('SolarCRM cron error in workspace ' . $t['slug'] . ': ' . $ex->getMessage());
    }
}
if ((int)platform_setting('platform_backup_last', '0') < time() - 86000) {
    try {
        platform_setting_set('platform_backup_last', (string)time());
        $out('platform: backup ' . platform_backup_create());
        $keep = 14;
        $files = glob(data_dir('platform/backups') . '/*.scbk') ?: [];
        rsort($files);
        foreach (array_slice($files, $keep) as $f) { @unlink($f); @unlink($f . '.sha256'); }
    } catch (Throwable $ex) {
        $out('platform backup ERROR ' . $ex->getMessage());
    }
}
// Clean temporary files older than a day.
foreach (glob(data_dir('tmp') . '/*') ?: [] as $d) {
    if (is_dir($d) && filemtime($d) < time() - 86400) rm_tree($d);
}
platform_setting_set('cron_last', (string)time());
platform_setting_set('cron_duration_ms', (string)(int)((microtime(true) - $started) * 1000));
platform_db()->query("SELECT RELEASE_LOCK('solarcrm_cron')")->fetchColumn();
$out('Done in ' . round(microtime(true) - $started, 2) . 's');
if (!$cli) echo "ok\n";
