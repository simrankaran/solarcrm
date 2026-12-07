<?php
/* Core: request setup, connections (platform + current workspace), per-request cache, output helpers, security, sign-in state. */

if (PHP_SAPI !== 'cli' && !defined('NO_SESSION') && session_status() !== PHP_SESSION_ACTIVE) {
    session_name('solarcrm');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'secure' => is_https(), 'samesite' => 'Lax']);
    session_start();
}

/* ---------------- Per-request cache (cleared when the workspace changes) ---------------- */
function memo(string $key, callable $make)
{
    $GLOBALS['MEMO'] ??= [];
    if (!array_key_exists($key, $GLOBALS['MEMO'])) {
        $GLOBALS['MEMO'][$key] = $make();
    }
    return $GLOBALS['MEMO'][$key];
}
function memo_forget(?string $prefix = null): void
{
    if ($prefix === null) {
        $GLOBALS['MEMO'] = [];
        return;
    }
    foreach (array_keys($GLOBALS['MEMO'] ?? []) as $k) {
        if (strncmp($k, $prefix, strlen($prefix)) === 0) unset($GLOBALS['MEMO'][$k]);
    }
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}

/* ---------------- Errors ---------------- */
function fatal(string $title, string $message, int $code = 500): void
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "$title: $message\n");
        exit(1);
    }
    if (!headers_sent()) http_response_code($code);
    if (defined('API_REQUEST')) {
        header('Content-Type: application/json');
        exit(json_encode(['error' => ['code' => 'server_error', 'message' => $title . ': ' . $message]]));
    }
    exit('<!DOCTYPE html><meta charset="utf-8"><title>' . e($title) . '</title><div style="font-family:system-ui;max-width:640px;margin:60px auto;padding:24px;border:1px solid #e5e7eb;border-radius:12px">'
        . '<h2>' . e($title) . '</h2><p>' . e($message) . '</p></div>');
}

/* ---------------- Connections ---------------- */
function pdo_connect(?string $host, string $dbname = ''): PDO
{
    $host = $host ?: DB_HOST . ':' . DB_PORT;
    [$h, $port] = array_pad(explode(':', $host, 2), 2, DB_PORT);
    return new PDO(
        'mysql:host=' . $h . ';port=' . $port . ($dbname !== '' ? ';dbname=' . $dbname : '') . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
}

/** The platform database: workspace registry, platform admins, API keys, rate limits. Created on first use. */
function platform_db(): PDO
{
    if (empty($GLOBALS['PLATFORM_PDO'])) {
        try {
            $GLOBALS['PLATFORM_PDO'] = pdo_connect(null, PLATFORM_DB);
        } catch (PDOException $ex) {
            if ((int)($ex->errorInfo[1] ?? 0) !== 1049) {
                fatal('Database connection failed', $ex->getMessage() . ' Check the MySQL settings in config.php / config.local.php and that MySQL is running.', 503);
            }
            try {
                pdo_connect(null)->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', PLATFORM_DB) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                $GLOBALS['PLATFORM_PDO'] = pdo_connect(null, PLATFORM_DB);
            } catch (PDOException $ex2) {
                fatal('Cannot create the platform database', $ex2->getMessage() . ' Create a database named ' . PLATFORM_DB . ' in phpMyAdmin, then reload.', 503);
            }
        }
    }
    return $GLOBALS['PLATFORM_PDO'];
}

/** The current workspace's own database. While the AI is reading data, this is the read-only connection. */
function db(): PDO
{
    if (!empty($GLOBALS['AI_READONLY'])) return readonly_db();
    if (empty($GLOBALS['TENANT_PDO'])) {
        $t = tenant();
        if (!$t) throw new RuntimeException('No workspace is selected.');
        try {
            $GLOBALS['TENANT_PDO'] = pdo_connect($t['db_host'] ?: null, $t['db_name']);
        } catch (PDOException $ex) {
            fatal('Workspace database unavailable', $ex->getMessage(), 503);
        }
    }
    return $GLOBALS['TENANT_PDO'];
}

/**
 * A second connection to the current workspace that cannot change anything. The AI's tools run on it.
 *  - Uses AI_DB_USER (a SELECT-only MySQL account) when configured.
 *  - The session is put in READ ONLY transaction mode, so the database itself refuses every write.
 */
function readonly_db(): PDO
{
    $t = tenant();
    if (!$t) throw new RuntimeException('No workspace is selected.');
    $key = (int)$t['id'];
    if (empty($GLOBALS['READONLY_PDO'][$key])) {
        $host = $t['db_host'] ?: DB_HOST . ':' . DB_PORT;
        [$h, $port] = array_pad(explode(':', $host, 2), 2, DB_PORT);
        $pdo = new PDO('mysql:host=' . $h . ';port=' . $port . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
            AI_DB_USER !== '' ? AI_DB_USER : DB_USER, AI_DB_USER !== '' ? AI_DB_PASS : DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        $pdo->exec('START TRANSACTION READ ONLY');
        $GLOBALS['READONLY_PDO'][$key] = $pdo;
    }
    return $GLOBALS['READONLY_PDO'][$key];
}

/** Run $fn with every database query of this request going through the read-only connection. */
function read_only(callable $fn)
{
    $prev = $GLOBALS['AI_READONLY'] ?? false;
    $GLOBALS['AI_READONLY'] = true;
    try {
        return $fn();
    } finally {
        $GLOBALS['AI_READONLY'] = $prev;
    }
}

function tenant(): ?array
{
    return $GLOBALS['TENANT'] ?? null;
}
function tid(): int
{
    return (int)(tenant()['id'] ?? 0);
}
/** Switch the request to another workspace. Clears every cached value from the previous one. */
function set_tenant(?array $t): void
{
    $GLOBALS['TENANT'] = $t;
    $GLOBALS['TENANT_PDO'] = null;
    $GLOBALS['AI_READONLY'] = false;
    memo_forget();
}
/** Run $fn inside another workspace, then switch back. */
function with_tenant(array $t, callable $fn)
{
    $prev = tenant();
    $prevUid = $GLOBALS['AUTH_UID'] ?? null;
    $prevSys = $GLOBALS['SYSTEM_MODE'] ?? false;
    set_tenant($t);
    try {
        return $fn($t);
    } finally {
        set_tenant($prev);
        $GLOBALS['AUTH_UID'] = $prevUid;
        $GLOBALS['SYSTEM_MODE'] = $prevSys;
    }
}

function q(string $sql, array $params = []): PDOStatement
{
    if (!empty($GLOBALS['AI_READONLY']) && !preg_match('/^\s*\(?\s*(SELECT|WITH|SHOW|DESCRIBE|EXPLAIN)\b/i', $sql)) {
        throw new RuntimeException('Blocked: the AI layer is read-only and cannot change data.');
    }
    $slow = (int)SLOW_QUERY_MS;
    $t = $slow > 0 ? microtime(true) : 0;
    $stmt = db()->prepare($sql);
    $stmt->execute(array_values($params));
    if ($slow > 0 && ($ms = (microtime(true) - $t) * 1000) >= $slow) {
        error_log(sprintf('SolarCRM slow query (%d ms) in %s: %s', $ms, tenant()['slug'] ?? '?', preg_replace('/\s+/', ' ', mb_substr($sql, 0, 500))));
    }
    return $stmt;
}
function rows(string $sql, array $params = []): array { return q($sql, $params)->fetchAll(); }
function row(string $sql, array $params = []): ?array { $r = q($sql, $params)->fetch(); return $r ?: null; }
function val(string $sql, array $params = []) { return q($sql, $params)->fetchColumn(); }

function pq(string $sql, array $params = []): PDOStatement
{
    $stmt = platform_db()->prepare($sql);
    $stmt->execute(array_values($params));
    return $stmt;
}
function prows(string $sql, array $params = []): array { return pq($sql, $params)->fetchAll(); }
function prow(string $sql, array $params = []): ?array { $r = pq($sql, $params)->fetch(); return $r ?: null; }
function pval(string $sql, array $params = []) { return pq($sql, $params)->fetchColumn(); }

/* ---------------- Output helpers ---------------- */
function e($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function url(string $p = 'dashboard', array $params = []): string
{
    return 'index.php?' . http_build_query(['p' => $p] + $params);
}
function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}
function flash(string $message, string $type = 'success'): void
{
    if (session_status() === PHP_SESSION_ACTIVE) $_SESSION['flash'][] = ['message' => $message, 'type' => $type];
}
function json_out($data, int $status = 200, array $headers = []): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    foreach ($headers as $k => $v) header($k . ': ' . $v);
    if ($status !== 204) echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function settings_all(): array
{
    return memo('settings', static fn() => array_column(rows('SELECT skey, svalue FROM settings'), 'svalue', 'skey'));
}
/** A workspace setting. Encrypted values (SMTP password, bank details) are decrypted transparently. */
function setting(string $key, string $default = ''): string
{
    $v = (string)(settings_all()[$key] ?? '');
    if ($v !== '' && is_enc($v)) $v = (string)dec($v);
    return $v !== '' ? $v : $default;
}
function setting_set(string $key, ?string $value, bool $encrypt = false): void
{
    if ($encrypt && $value !== null && $value !== '') $value = enc($value);
    q('INSERT INTO settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)', [$key, $value]);
    memo_forget('settings');
}
function money($value, int $decimals = 0): string
{
    return setting('currency', '₹') . number_format((float)$value, $decimals);
}
function num($value): string
{
    if ($value === null || $value === '') return '';
    $f = (float)$value;
    return rtrim(rtrim(number_format($f, 2, '.', ','), '0'), '.');
}
function fdate($value): string
{
    if (!$value) return '';
    $t = strtotime((string)$value);
    return $t ? date('d M Y', $t) : '';
}
function fdatetime($value): string
{
    if (!$value) return '';
    $t = strtotime((string)$value);
    return $t ? date('d M Y, h:i A', $t) : '';
}
function badge($text): string
{
    $text = (string)$text;
    if ($text === '') return '';
    static $tones = [
        'green' => ['Won', 'Paid', 'Completed', 'Done', 'Approved', 'Accepted', 'Active', 'Resolved', 'Closed', 'Yes', 'Commissioned', 'In', 'Received', 'Disbursed', 'OK', 'Delivered', 'On'],
        'red' => ['Lost', 'Overdue', 'Declined', 'Rejected', 'Cancelled', 'Urgent', 'Expired', 'No', 'Out', 'Hot', 'Failed', 'Suspended', 'Broken', 'Revoked', 'Off'],
        'amber' => ['Proposal Sent', 'Negotiation', 'Sent', 'Partially Paid', 'In Progress', 'On Hold', 'High', 'Pending', 'Submitted', 'Under Review', 'Permitting', 'Scheduled', 'Warm', 'Query Raised', 'Retrying'],
        'blue' => ['New', 'Open', 'Contacted', 'Qualified', 'Site Survey', 'Planning', 'Design', 'Procurement', 'Installation', 'Net Metering', 'Inspection', 'Normal', 'Medium', 'To Apply', 'Adjustment', 'Built-in'],
    ];
    $tone = 'gray';
    foreach ($tones as $name => $list) {
        if (in_array($text, $list, true)) { $tone = $name; break; }
    }
    return '<span class="badge badge-' . $tone . '">' . e($text) . '</span>';
}
function icon(string $name): string
{
    static $paths = [
        'home' => '<path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/>',
        'users' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-3.6 3.2-5.5 6.5-5.5s5.9 1.9 6.5 5.5"/><path d="M16 4.8a3.5 3.5 0 010 6.4M18.5 14.8c1.7.8 2.7 2.5 3 5.2"/>',
        'target' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.2"/>',
        'columns' => '<rect x="3" y="4" width="5" height="16" rx="1"/><rect x="10" y="4" width="5" height="11" rx="1"/><rect x="17" y="4" width="4" height="7" rx="1"/>',
        'clipboard' => '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4h6v3H9zM9 12h6M9 16h4"/>',
        'file' => '<path d="M6 3h8l4 4v14H6z"/><path d="M14 3v4h4M9 13h6M9 17h6"/>',
        'sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9L7 7M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"/>',
        'stamp' => '<path d="M9 3h6l-1 8h4v4H6v-4h4z"/><path d="M5 20h14"/>',
        'box' => '<path d="M3 7.5L12 3l9 4.5v9L12 21l-9-4.5z"/><path d="M3 7.5l9 4.5 9-4.5M12 12v9"/>',
        'truck' => '<rect x="2" y="6" width="12" height="10"/><path d="M14 10h4l3 3v3h-7z"/><circle cx="6.5" cy="18" r="1.8"/><circle cx="17.5" cy="18" r="1.8"/>',
        'swap' => '<path d="M4 8h14l-3-3M20 16H6l3 3"/>',
        'receipt' => '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
        'cash' => '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="3"/>',
        'wallet' => '<path d="M3 7h16a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><path d="M3 7l12-3v3M16 13.5h2"/>',
        'wrench' => '<path d="M14.5 5.5a4.5 4.5 0 005.8 5.8L11 20.6a2.3 2.3 0 01-3.3-3.3l9.3-9.3"/><path d="M14.5 5.5L17 8l2.5-2.5"/>',
        'shield' => '<path d="M12 3l8 3v6c0 4.5-3.2 8-8 9-4.8-1-8-4.5-8-9V6z"/><path d="M9 12l2 2 4-4"/>',
        'check' => '<circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.7 2.7L16 9.5"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'chart' => '<path d="M4 20V4M4 20h16"/><rect x="7" y="11" width="3" height="6"/><rect x="12" y="7" width="3" height="10"/><rect x="17" y="13" width="3" height="4"/>',
        'calc' => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M8 7h8M8 12h2M12 12h0M16 12h0M8 16h2M12 16h0M16 16h0"/>',
        'gear' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9L7 7M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21c.8-4.2 4-6.5 8-6.5s7.2 2.3 8 6.5"/>',
        'log' => '<path d="M4 6h16M4 12h16M4 18h10"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'lock' => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 018 0v4"/>',
        'logout' => '<path d="M10 4H5v16h5M14 8l4 4-4 4M18 12H9"/>',
        'bell' => '<path d="M6 16V11a6 6 0 0112 0v5l1.5 2h-15z"/><path d="M10 20a2 2 0 004 0"/>',
        'bolt' => '<path d="M13 2L4 14h7l-1 8 9-12h-7z"/>',
        'plug' => '<path d="M9 2v6M15 2v6M7 8h10v4a5 5 0 01-10 0zM12 17v5"/>',
        'database' => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>',
        'building' => '<rect x="4" y="3" width="16" height="18" rx="1"/><path d="M8 7h2M14 7h2M8 11h2M14 11h2M8 15h2M14 15h2M10 21v-3h4v3"/>',
        'key' => '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M17 6l3 3M15 8l2 2"/>',
        'sparkle' => '<path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/>',
        'radar' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><path d="M12 12l6-6"/><circle cx="12" cy="12" r="1.2"/>',
        'alert' => '<path d="M12 3l10 18H2z"/><path d="M12 10v5M12 18h0"/>',
        'help' => '<circle cx="12" cy="12" r="9"/><path d="M9.6 9.3a2.5 2.5 0 014.8.9c0 1.7-2.4 2.2-2.4 3.6M12 17h0"/>',
        'book' => '<path d="M4 5.5A2.5 2.5 0 016.5 3H20v15H6.5A2.5 2.5 0 004 20.5z"/><path d="M4 20.5A2.5 2.5 0 016.5 23H20M8 7h8M8 11h6"/>',
        'rocket' => '<path d="M5 15c-1.5 1.5-2 5-2 5s3.5-.5 5-2"/><path d="M9 15l-3-3c1.5-4.5 5.5-9 13-9 0 7.5-4.5 11.5-9 13z"/><circle cx="14.5" cy="9.5" r="1.8"/>',
    ];
    $d = $paths[$name] ?? $paths['file'];
    return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
}

/* ---------------- Security ---------------- */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}
function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}
function verify_csrf(): void
{
    $token = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        http_response_code(419);
        exit('Your session expired. Go back, refresh the page and try again.');
    }
}
function client_ip(): string
{
    return PHP_SAPI === 'cli' ? 'cli' : substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}
function client_agent(): string
{
    return PHP_SAPI === 'cli' ? 'command line' : mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250);
}
function send_security_headers(): void
{
    if (headers_sent()) return;
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'");
    if (is_https()) header('Strict-Transport-Security: max-age=31536000');
}

/* ---------------- Signed-in user ---------------- */
/** The signed-in user of the current workspace (web session, API key or automation acting user). */
function user(): ?array
{
    return memo('user', static function () {
        $id = $GLOBALS['AUTH_UID'] ?? ($_SESSION['uid'] ?? null);
        if (!$id || !tenant()) return null;
        $u = row('SELECT u.id, u.name, u.email, u.phone, u.role_id, u.reports_to, u.is_active, r.name AS role_name, COALESCE(r.is_system, 0) AS is_system
                  FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [$id]);
        if (!$u || !(int)$u['is_active']) {
            if (isset($_SESSION['uid'])) unset($_SESSION['uid']);
            return null;
        }
        return $u;
    });
}
function uid(): ?int
{
    $u = user();
    return $u ? (int)$u['id'] : null;
}
function require_login(): void
{
    if (!user()) redirect('login.php');
}
/** Run trusted internal work (automations, web forms) without the signed-in user's permission limits. */
function as_system(callable $fn, ?int $actingUid = null)
{
    $prevSys = $GLOBALS['SYSTEM_MODE'] ?? false;
    $prevUid = $GLOBALS['AUTH_UID'] ?? null;
    $GLOBALS['SYSTEM_MODE'] = true;
    if ($actingUid !== null) {
        $GLOBALS['AUTH_UID'] = $actingUid;
        memo_forget('user');
    }
    try {
        return $fn();
    } finally {
        $GLOBALS['SYSTEM_MODE'] = $prevSys;
        if ($actingUid !== null) {
            $GLOBALS['AUTH_UID'] = $prevUid;
            memo_forget('user');
        }
    }
}
function is_system_mode(): bool
{
    return !empty($GLOBALS['SYSTEM_MODE']);
}

/* ---------------- Short-lived cache for expensive figures (per workspace, encrypted on disk) ---------------- */
/**
 * Returns the cached value of $make() for $ttl seconds. Pass ?refresh=1 on a page to rebuild.
 * The stored file is encrypted with the workspace key, like every other piece of workspace data.
 */
function cache_remember(string $key, int $ttl, callable $make)
{
    if ($ttl <= 0) return $make();
    $file = tenant_dir('cache') . '/' . hash('sha256', $key) . '.bin';
    $fresh = empty($_GET['refresh']) && is_file($file) && filemtime($file) > time() - $ttl;
    if ($fresh) {
        $raw = open_file((string)file_get_contents($file));
        $data = $raw === null ? false : @unserialize($raw, ['allowed_classes' => false]);
        if (is_array($data) && array_key_exists('v', $data)) {
            $GLOBALS['CACHE_AT'] = filemtime($file);
            return $data['v'];
        }
    }
    $v = $make();
    $tmp = $file . '.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, seal_file(serialize(['v' => $v])), LOCK_EX) !== false) @rename($tmp, $file);
    $GLOBALS['CACHE_AT'] = time();
    return $v;
}
/** "Figures as of 10:42 · Refresh" for pages that use cache_remember(). */
function cache_note(string $refreshUrl): string
{
    $at = $GLOBALS['CACHE_AT'] ?? time();
    return '<span class="as-of">Figures as of ' . e(date('H:i', $at)) . ' · <a href="' . e($refreshUrl) . '">Refresh</a></span>';
}
function cache_clear(): void
{
    foreach (glob(tenant_dir('cache') . '/*') ?: [] as $f) @unlink($f);
}

/* ---------------- Private data folders ---------------- */
function data_dir(string $sub = ''): string
{
    $root = rtrim(str_replace('\\', '/', DATA_DIR), '/');
    if (!is_dir($root)) {
        if (!@mkdir($root, 0770, true)) fatal('Storage folder problem', 'Cannot create ' . $root . '. Check DATA_DIR and folder permissions.');
    }
    if (!is_file($root . '/.htaccess')) {
        // If DATA_DIR is inside the web root, make sure nothing in it can be downloaded directly.
        @file_put_contents($root . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        @file_put_contents($root . '/index.html', '');
    }
    $dir = $sub !== '' ? $root . '/' . trim($sub, '/') : $root;
    if (!is_dir($dir) && !@mkdir($dir, 0770, true)) fatal('Storage folder problem', 'Cannot create ' . $dir . '.');
    return $dir;
}
function tenant_dir(string $sub = ''): string
{
    return data_dir('tenants/' . tid() . ($sub !== '' ? '/' . $sub : ''));
}

/** Public base URL of the app, used in emails and webhooks. */
function base_url(): string
{
    $saved = platform_setting('app_url');
    if ($saved !== '') return rtrim($saved, '/');
    if (PHP_SAPI !== 'cli' && !empty($_SERVER['HTTP_HOST'])) {
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        return (is_https() ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $dir;
    }
    return '';
}

/* ---------------- Web request start-up ---------------- */
function logout_session(string $message = ''): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
    if ($message !== '') $_SESSION['login_notice'] = $message;
    redirect('login.php');
}

/** Called by index.php: selects the signed-in workspace, enforces idle timeout, upgrades the schema and requires sign-in. */
function boot_web(): void
{
    send_security_headers();
    platform_ready();
    $tid = (int)($_SESSION['tid'] ?? 0);
    if (!$tid) redirect('login.php');
    $t = tenant_by_id($tid);
    if (!$t || $t['status'] !== 'active') logout_session('Your workspace is not available. Contact the platform administrator.');
    set_tenant($t);
    $idle = (int)SESSION_IDLE_MINUTES * 60;
    if ($idle > 0 && !empty($_SESSION['last_seen']) && time() - (int)$_SESSION['last_seen'] > $idle) {
        audit('Signed out (idle timeout)', 'User', (int)($_SESSION['uid'] ?? 0) ?: null, null, null, 'auth');
        logout_session('You were signed out after a period of inactivity.');
    }
    $_SESSION['last_seen'] = time();
    ensure_schema();
    require_login();
    if (empty($_SESSION['activity_touch']) || time() - $_SESSION['activity_touch'] > 300) {
        $_SESSION['activity_touch'] = time();
        pq('UPDATE tenants SET last_activity_at = NOW() WHERE id = ?', [$t['id']]);
    }
    register_shutdown_function('maybe_spawn_cron');
}

/**
 * Background work (email, webhooks, scheduled automations, nightly backups) runs from cron.php.
 * If no system scheduler calls it, a page view starts it in the background at most every 5 minutes.
 */
function maybe_spawn_cron(): void
{
    try {
        if ((int)platform_setting('cron_last', '0') > time() - 300) return;
        if ((int)platform_setting('cron_spawned', '0') > time() - 120) return;
        platform_setting_set('cron_spawned', (string)time());
        $base = parse_url(base_url());
        if (empty($base['host'])) return;
        $ssl = ($base['scheme'] ?? 'http') === 'https';
        $port = $base['port'] ?? ($ssl ? 443 : 80);
        $path = rtrim($base['path'] ?? '', '/') . '/cron.php?token=' . urlencode(platform_setting('cron_token'));
        $fp = @fsockopen(($ssl ? 'ssl://' : '') . $base['host'], (int)$port, $errno, $errstr, 1);
        if ($fp) {
            fwrite($fp, "GET $path HTTP/1.1\r\nHost: {$base['host']}\r\nConnection: Close\r\nUser-Agent: SolarCRM-cron\r\n\r\n");
            fclose($fp);
        }
    } catch (Throwable $ex) {
        // Never let background scheduling break a page.
    }
}
