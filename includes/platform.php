<?php
/**
 * Platform layer (multi-tenancy).
 * The platform database holds the workspace registry, platform administrators, API keys and rate limits.
 * Every workspace (solar company) has its own MySQL database, so one company's data can never appear in another's.
 */

const PLATFORM_SCHEMA = 1;
const RESERVED_SLUGS = ['www', 'api', 'app', 'admin', 'platform', 'mail', 'static', 'assets', 'support', 'help', 'status'];

function platform_ready(): void
{
    if (!empty($GLOBALS['PLATFORM_READY'])) return;
    try {
        $v = (int)pval("SELECT svalue FROM platform_settings WHERE skey = 'schema_version'");
    } catch (PDOException $ex) {
        $v = 0;
    }
    if ($v < PLATFORM_SCHEMA) platform_migrate();
    $GLOBALS['PLATFORM_READY'] = true;
}

function platform_migrate(): void
{
    $p = platform_db();
    $p->query("SELECT GET_LOCK('solarcrm_platform_migrate', 60)")->fetchColumn();
    try {
        $p->exec("CREATE TABLE IF NOT EXISTS platform_settings (skey VARCHAR(60) PRIMARY KEY, svalue TEXT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $p->exec("CREATE TABLE IF NOT EXISTS tenants (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            slug VARCHAR(40) NOT NULL UNIQUE,
            name VARCHAR(150) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            db_host VARCHAR(120) NULL,
            db_name VARCHAR(64) NOT NULL UNIQUE,
            data_key TEXT NULL,
            plan VARCHAR(40) NULL,
            max_users INT NULL,
            max_storage_mb INT NULL,
            notes TEXT NULL,
            last_activity_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $p->exec("CREATE TABLE IF NOT EXISTS platform_admins (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL,
            email VARCHAR(160) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            last_login DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $p->exec("CREATE TABLE IF NOT EXISTS api_keys (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            name VARCHAR(120) NOT NULL,
            prefix VARCHAR(16) NOT NULL,
            key_hash CHAR(64) NOT NULL UNIQUE,
            scope VARCHAR(10) NOT NULL DEFAULT 'read',
            created_by INT UNSIGNED NULL,
            last_used_at DATETIME NULL,
            last_ip VARCHAR(45) NULL,
            revoked_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_key_tenant (tenant_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $p->exec("CREATE TABLE IF NOT EXISTS rate_limits (
            bucket VARCHAR(160) NOT NULL,
            window_start INT UNSIGNED NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (bucket, window_start)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $p->exec(audit_table_sql('platform_audit'));
        if (!pval("SELECT svalue FROM platform_settings WHERE skey = 'cron_token'")) {
            platform_setting_set('cron_token', bin2hex(random_bytes(24)));
        }
        if ((int)pval('SELECT COUNT(*) FROM tenants') === 0) {
            adopt_legacy_database();
        }
        platform_setting_set('schema_version', (string)PLATFORM_SCHEMA);
    } finally {
        $p->query("SELECT RELEASE_LOCK('solarcrm_platform_migrate')")->fetchColumn();
    }
}

/** Version 1 kept one company in DB_NAME. That database becomes workspace "main", untouched. */
function adopt_legacy_database(): void
{
    try {
        $legacy = pdo_connect(null, DB_NAME);
        if (!$legacy->query("SHOW TABLES LIKE 'users'")->fetchColumn()) return;
    } catch (PDOException $ex) {
        return;
    }
    $name = (string)($legacy->query("SELECT svalue FROM settings WHERE skey = 'company_name'")->fetchColumn() ?: 'Main workspace');
    pq('INSERT INTO tenants (slug, name, status, db_name, data_key, plan) VALUES (?, ?, ?, ?, ?, ?)',
        ['main', $name, 'active', DB_NAME, wrap_key(random_bytes(32)), 'standard']);
    $admin = $legacy->query('SELECT name, email, password_hash FROM users ORDER BY id LIMIT 1')->fetch();
    if ($admin && !(int)pval('SELECT COUNT(*) FROM platform_admins')) {
        pq('INSERT INTO platform_admins (name, email, password_hash) VALUES (?, ?, ?)', [$admin['name'], $admin['email'], $admin['password_hash']]);
    }
    platform_audit('Existing database adopted as workspace "main"', 'Workspace', (int)platform_db()->lastInsertId(), DB_NAME);
}

function platform_setting(string $key, string $default = ''): string
{
    $all = memo('platform_settings', static function () {
        try {
            return array_column(prows('SELECT skey, svalue FROM platform_settings'), 'svalue', 'skey');
        } catch (PDOException $ex) {
            return [];
        }
    });
    $v = (string)($all[$key] ?? '');
    return $v !== '' ? $v : $default;
}
function platform_setting_set(string $key, string $value): void
{
    pq('INSERT INTO platform_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)', [$key, $value]);
    memo_forget('platform_settings');
}

function tenant_by_id(int $id): ?array
{
    return $id > 0 ? prow('SELECT * FROM tenants WHERE id = ?', [$id]) : null;
}
function tenant_by_slug(string $slug): ?array
{
    return $slug !== '' ? prow('SELECT * FROM tenants WHERE slug = ?', [strtolower(trim($slug))]) : null;
}
function valid_slug(string $slug): bool
{
    return (bool)preg_match('/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/', $slug) && !in_array($slug, RESERVED_SLUGS, true);
}
function slugify(string $text): string
{
    $s = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $text), '-'));
    return substr($s, 0, 40) ?: 'workspace';
}

/** Execute a .sql file statement by statement (statements end with ";" and a line break). */
function run_sql_file(PDO $pdo, string $file): void
{
    $sql = preg_replace('/^--.*$/m', '', (string)file_get_contents($file));
    foreach (preg_split('/;\s*[\r\n]+/', $sql) as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $pdo->exec($statement);
    }
}

/**
 * Create a workspace: its own database, its own encryption key, the schema, and its first administrator.
 * Returns [tenant row or null, errors].
 */
function create_tenant(string $name, string $slug, string $adminName, string $adminEmail, string $adminPassword, array $opts = []): array
{
    $slug = strtolower(trim($slug));
    $errors = [];
    if (trim($name) === '') $errors[] = 'Company name is required.';
    if (!valid_slug($slug)) $errors[] = 'Workspace address must be 2–40 lowercase letters, numbers or dashes, and not a reserved word.';
    elseif (tenant_by_slug($slug)) $errors[] = 'That workspace address is already taken.';
    if (trim($adminName) === '') $errors[] = 'Administrator name is required.';
    if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) $errors[] = 'Administrator email is not valid.';
    if (strlen($adminPassword) < 8) $errors[] = 'Password must be at least 8 characters.';
    $dbName = TENANT_DB_PREFIX . str_replace('-', '_', $slug);
    if (!$errors && pdo_connect(null)->query("SHOW DATABASES LIKE " . platform_db()->quote($dbName))->fetchColumn()) {
        $errors[] = 'A database named ' . $dbName . ' already exists on the server.';
    }
    if ($errors) return [null, $errors];

    $server = pdo_connect(null);
    $tenantId = 0;
    try {
        $server->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        run_sql_file(pdo_connect(null, $dbName), dirname(__DIR__) . '/database.sql');
        pq('INSERT INTO tenants (slug, name, status, db_name, data_key, plan, max_users, max_storage_mb) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
            $slug, mb_substr(trim($name), 0, 150), 'active', $dbName, wrap_key(random_bytes(32)),
            $opts['plan'] ?? 'standard', $opts['max_users'] ?? null, $opts['max_storage_mb'] ?? null,
        ]);
        $tenantId = (int)platform_db()->lastInsertId();
        $tenant = tenant_by_id($tenantId);
        with_tenant($tenant, static function () use ($name, $adminName, $adminEmail, $adminPassword) {
            ensure_schema();
            // database.sql seeds a placeholder administrator; replace it with the real one.
            q('UPDATE users SET name = ?, email = ?, password_hash = ? WHERE id = (SELECT id FROM (SELECT MIN(id) AS id FROM users) x)',
                [mb_substr(trim($adminName), 0, 120), strtolower(trim($adminEmail)), password_hash($adminPassword, PASSWORD_DEFAULT)]);
            setting_set('company_name', trim($name));
            setting_set('company_email', strtolower(trim($adminEmail)));
            audit('Workspace created', null, null, trim($name), null, 'system');
        });
    } catch (Throwable $ex) {
        if ($tenantId) pq('DELETE FROM tenants WHERE id = ?', [$tenantId]);
        try { $server->exec("DROP DATABASE IF EXISTS `$dbName`"); } catch (Throwable $ignored) {}
        return [null, ['The workspace could not be created: ' . $ex->getMessage()]];
    }
    platform_audit('Workspace created', 'Workspace', $tenantId, $slug . ' · ' . trim($name));
    return [tenant_by_id($tenantId), []];
}

/** Size and usage figures for the platform console. */
function tenant_stats(array $t): array
{
    $stats = ['users' => null, 'leads' => null, 'customers' => null, 'db_mb' => null, 'files_mb' => null, 'schema' => null, 'error' => null];
    try {
        $pdo = pdo_connect($t['db_host'] ?: null, $t['db_name']);
        $stats['users'] = (int)$pdo->query('SELECT COUNT(*) FROM users WHERE is_active = 1')->fetchColumn();
        $stats['leads'] = (int)$pdo->query('SELECT COUNT(*) FROM leads')->fetchColumn();
        $stats['customers'] = (int)$pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn();
        $stats['schema'] = (string)$pdo->query("SELECT svalue FROM settings WHERE skey = 'schema_version'")->fetchColumn();
        $stats['db_mb'] = round((float)$pdo->query('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn() / 1048576, 2);
    } catch (Throwable $ex) {
        $stats['error'] = $ex->getMessage();
    }
    $dir = rtrim(str_replace('\\', '/', DATA_DIR), '/') . '/tenants/' . (int)$t['id'] . '/uploads';
    $bytes = 0;
    if (is_dir($dir)) {
        foreach (new DirectoryIterator($dir) as $f) if ($f->isFile()) $bytes += $f->getSize();
    }
    $stats['files_mb'] = round($bytes / 1048576, 2);
    return $stats;
}

/* ---------------- Platform administrators ---------------- */
function platform_admin(): ?array
{
    return memo('platform_admin', static function () {
        $id = (int)($_SESSION['pa_uid'] ?? 0);
        $a = $id ? prow('SELECT id, name, email, is_active FROM platform_admins WHERE id = ?', [$id]) : null;
        return $a && (int)$a['is_active'] ? $a : null;
    });
}
function platform_audit(string $action, ?string $entityType = null, ?int $entityId = null, ?string $summary = null, ?array $changes = null): void
{
    $a = PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE ? platform_admin() : null;
    audit_write(platform_db(), 'platform_audit', [
        'user_id' => $a['id'] ?? null,
        'user_name' => $a['name'] ?? (PHP_SAPI === 'cli' ? 'Command line' : 'System'),
        'category' => 'platform',
        'action' => $action,
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'summary' => $summary,
        'changes' => $changes,
    ]);
}

/* ---------------- Rate limiting (fixed windows, shared by all web servers via the database) ---------------- */
function rate_hit(string $bucket, int $window = 60): int
{
    $start = intdiv(time(), $window) * $window;
    pq('INSERT INTO rate_limits (bucket, window_start, hits) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1', [$bucket, $start]);
    if (random_int(1, 200) === 1) pq('DELETE FROM rate_limits WHERE window_start < ?', [time() - 86400]);
    return (int)pval('SELECT hits FROM rate_limits WHERE bucket = ? AND window_start = ?', [$bucket, $start]);
}
function rate_peek(string $bucket, int $window = 60): int
{
    $start = intdiv(time(), $window) * $window;
    return (int)pval('SELECT hits FROM rate_limits WHERE bucket = ? AND window_start = ?', [$bucket, $start]);
}
function rate_clear(string $bucket): void
{
    pq('DELETE FROM rate_limits WHERE bucket = ?', [$bucket]);
}

/* ---------------- API keys (looked up here so a key alone identifies its workspace) ---------------- */
/** Returns the full key. Only its SHA-256 hash is stored, so it can only be shown once. */
function api_key_create(int $userId, string $name, string $scope): string
{
    $prefix = bin2hex(random_bytes(4));
    $key = 'sc_' . $prefix . '_' . bin2hex(random_bytes(24));
    pq('INSERT INTO api_keys (tenant_id, user_id, name, prefix, key_hash, scope, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [tid(), $userId, mb_substr($name, 0, 120), $prefix, hash('sha256', $key), $scope === 'write' ? 'write' : 'read', uid()]);
    return $key;
}
function api_key_lookup(string $key): ?array
{
    if (!preg_match('/^sc_[a-f0-9]{8}_[a-f0-9]{48}$/', $key)) return null;
    return prow('SELECT * FROM api_keys WHERE key_hash = ? AND revoked_at IS NULL', [hash('sha256', $key)]);
}
