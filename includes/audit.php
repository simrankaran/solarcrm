<?php
/**
 * Audit log: append-only, one row per event, chained with SHA-256.
 * Every row stores the hash of the row before it, so editing or deleting any row breaks the chain,
 * and "Verify integrity" on the Audit Log page finds where.
 */

const AUDIT_CATEGORIES = [
    'record' => 'Records', 'auth' => 'Sign-in', 'security' => 'Security & access', 'data' => 'Exports & files',
    'automation' => 'Automation', 'integration' => 'API & webhooks', 'ai' => 'AI assistant', 'system' => 'System', 'platform' => 'Platform',
];

function audit_table_sql(string $table): string
{
    return "CREATE TABLE IF NOT EXISTS `$table` (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        created_at DATETIME NOT NULL,
        user_id INT UNSIGNED NULL,
        user_name VARCHAR(120) NULL,
        category VARCHAR(20) NOT NULL DEFAULT 'record',
        action VARCHAR(120) NOT NULL,
        entity_type VARCHAR(40) NULL,
        entity_id INT UNSIGNED NULL,
        summary VARCHAR(255) NULL,
        changes MEDIUMTEXT NULL,
        ip VARCHAR(45) NULL,
        user_agent VARCHAR(255) NULL,
        via VARCHAR(20) NULL,
        prev_hash CHAR(64) NOT NULL,
        hash CHAR(64) NOT NULL,
        KEY idx_audit_created (created_at),
        KEY idx_audit_entity (entity_type, entity_id),
        KEY idx_audit_user (user_id),
        KEY idx_audit_category (category)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
}

const AUDIT_FIELDS = ['created_at', 'user_id', 'user_name', 'category', 'action', 'entity_type', 'entity_id', 'summary', 'changes', 'ip', 'user_agent', 'via', 'prev_hash'];

function audit_canonical(array $row): string
{
    $parts = [];
    foreach (AUDIT_FIELDS as $f) {
        $v = $row[$f] ?? null;
        $parts[] = $v === null ? "\0" : (string)$v;
    }
    return implode("\x1f", $parts);
}

function audit_via(): string
{
    if (defined('API_REQUEST')) return 'api';
    if (defined('CRON_REQUEST') || PHP_SAPI === 'cli') return 'cron';
    if (defined('WEBFORM_REQUEST')) return 'webform';
    if (is_system_mode()) return 'automation';
    return 'web';
}

/** Append one row to an audit table, continuing its hash chain. */
function audit_write(PDO $pdo, string $table, array $row): void
{
    $row += ['ip' => client_ip(), 'user_agent' => defined('API_KEY_NAME') ? 'API key: ' . API_KEY_NAME : client_agent(), 'via' => audit_via()];
    $row['created_at'] = date('Y-m-d H:i:s');
    if (is_array($row['changes'] ?? null)) {
        $row['changes'] = $row['changes'] ? json_encode($row['changes'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    }
    foreach (['user_name' => 120, 'action' => 120, 'summary' => 250, 'entity_type' => 40, 'user_agent' => 250] as $k => $max) {
        if (isset($row[$k])) $row[$k] = mb_substr((string)$row[$k], 0, $max);
    }
    $lock = 'solarcrm_audit_' . $table . '_' . md5((string)$pdo->query('SELECT DATABASE()')->fetchColumn());
    $pdo->query('SELECT GET_LOCK(' . $pdo->quote($lock) . ', 10)')->fetchColumn();
    try {
        $row['prev_hash'] = (string)($pdo->query("SELECT hash FROM `$table` ORDER BY id DESC LIMIT 1")->fetchColumn() ?: str_repeat('0', 64));
        $row['hash'] = hash('sha256', audit_canonical($row));
        $cols = array_merge(AUDIT_FIELDS, ['hash']);
        $stmt = $pdo->prepare("INSERT INTO `$table` (`" . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
        $stmt->execute(array_map(static fn($c) => $row[$c] ?? null, $cols));
    } finally {
        $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($lock) . ')')->fetchColumn();
    }
}

/** Record an event in the current workspace's audit log. Never breaks the action being audited. */
function audit(string $action, ?string $entityType = null, ?int $entityId = null, ?string $summary = null, ?array $changes = null, string $category = 'record'): void
{
    try {
        $u = user();
        audit_write(db(), 'audit_log', [
            'user_id' => $u['id'] ?? null,
            'user_name' => $u['name'] ?? (is_system_mode() ? 'Automation' : (PHP_SAPI === 'cli' ? 'System' : null)),
            'category' => isset(AUDIT_CATEGORIES[$category]) ? $category : 'record',
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'summary' => $summary,
            'changes' => $changes,
        ]);
    } catch (Throwable $ex) {
        error_log('SolarCRM audit write failed: ' . $ex->getMessage());
    }
}

/** Short form kept for existing call sites. */
function log_activity(string $action, ?string $entity = null, ?int $id = null, ?string $details = null): void
{
    audit($action, $entity, $id, $details, null, in_array($entity, ['Role', 'User'], true) ? 'security' : 'record');
}

/** Walk the chain. Returns ['ok' => bool, 'checked' => n, 'broken_at' => id|null, 'message' => text]. */
function audit_verify(PDO $pdo, string $table): array
{
    $prev = str_repeat('0', 64);
    $checked = 0;
    $lastId = 0;
    while (true) {
        $stmt = $pdo->prepare("SELECT * FROM `$table` WHERE id > ? ORDER BY id LIMIT 2000");
        $stmt->execute([$lastId]);
        $batch = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$batch) break;
        foreach ($batch as $r) {
            $checked++;
            if ($r['prev_hash'] !== $prev) {
                return ['ok' => false, 'checked' => $checked, 'broken_at' => (int)$r['id'], 'message' => 'Entry #' . $r['id'] . ' does not follow the entry before it: an entry was removed or inserted.'];
            }
            if (!hash_equals(hash('sha256', audit_canonical($r)), (string)$r['hash'])) {
                return ['ok' => false, 'checked' => $checked, 'broken_at' => (int)$r['id'], 'message' => 'Entry #' . $r['id'] . ' was changed after it was written.'];
            }
            $prev = $r['hash'];
            $lastId = (int)$r['id'];
        }
    }
    return ['ok' => true, 'checked' => $checked, 'broken_at' => null, 'message' => $checked . ' entries checked. The log is intact.'];
}

/** Field-by-field differences between two versions of a record, in readable form. */
function record_changes(array $mod, ?array $old, ?array $new): array
{
    $changes = [];
    foreach ($mod['fields'] as $key => $f) {
        $before = $old[$key] ?? null;
        $after = $new[$key] ?? null;
        if ($old !== null && $new !== null && (string)$before === (string)$after) continue;
        if ($old === null && ($after === null || $after === '')) continue;
        if ($new === null && ($before === null || $before === '')) continue;
        if ($f['type'] === 'password') {
            $changes[$f['label']] = ['', '(changed)'];
            continue;
        }
        if (!empty($f['encrypt'])) {
            $changes[$f['label']] = [$before === null || $before === '' ? '' : '(encrypted)', $after === null || $after === '' ? '' : '(encrypted)'];
            continue;
        }
        $fmt = static function ($v) use ($f) {
            if ($v === null || $v === '') return '';
            $p = plain($f, $v);
            return mb_strlen($p) > 300 ? mb_substr($p, 0, 300) . '…' : $p;
        };
        if ($old !== null && $new !== null && $fmt($before) === $fmt($after)) continue;
        $changes[$f['label']] = [$fmt($before), $fmt($after)];
    }
    return $changes;
}
