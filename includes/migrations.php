<?php
/**
 * Workspace database upgrades. Each workspace stores its schema version in settings and is
 * upgraded automatically, under a lock, the first time it is used after an update.
 */

function tenant_migrations(): array
{
    return [2 => 'migrate_v2_rbac', 3 => 'migrate_v3_platform', 4 => 'migrate_v4_search', 5 => 'migrate_v5_ai'];
}

/* ---------- v5: AI intelligence layer (requests log, chats, document types, AI-assisted notes, permissions) ---------- */
function migrate_v5_ai(PDO $pdo): void
{
    $engine = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    // Every AI request: who asked, what it read, what it cost. Prompt and answer are stored encrypted.
    $pdo->exec("CREATE TABLE IF NOT EXISTS ai_requests (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NULL, feature VARCHAR(30) NOT NULL,
        entity_type VARCHAR(40) NULL, entity_id INT UNSIGNED NULL, chat_id INT UNSIGNED NULL,
        model VARCHAR(60) NULL, status VARCHAR(12) NOT NULL DEFAULT 'ok',
        input_tokens INT UNSIGNED NOT NULL DEFAULT 0, output_tokens INT UNSIGNED NOT NULL DEFAULT 0,
        cache_read_tokens INT UNSIGNED NOT NULL DEFAULT 0, cache_write_tokens INT UNSIGNED NOT NULL DEFAULT 0,
        tool_calls INT UNSIGNED NOT NULL DEFAULT 0, records_read INT UNSIGNED NOT NULL DEFAULT 0, records_json MEDIUMTEXT NULL,
        prompt MEDIUMTEXT NULL, response MEDIUMTEXT NULL, error VARCHAR(500) NULL, duration_ms INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_air_user (user_id, created_at), KEY idx_air_created (created_at), KEY idx_air_entity (entity_type, entity_id)) $engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ai_chats (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, title VARCHAR(600) NULL, mode VARCHAR(12) NOT NULL DEFAULT 'chat',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_aic_user (user_id, updated_at)) $engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ai_chat_messages (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, chat_id INT UNSIGNED NOT NULL, role VARCHAR(10) NOT NULL,
        content MEDIUMTEXT NOT NULL, request_id BIGINT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_aim_chat (chat_id, id)) $engine");

    add_column('documents', 'doc_type', 'VARCHAR(40) NULL AFTER title');
    add_column('interactions', 'ai_assisted', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER body');
    add_index('documents', 'idx_doc_type', 'doc_type');
    add_index('project_milestones', 'idx_ms_due', 'status, due_date');
    add_index('applications', 'idx_app_status', 'status');
    add_index('leads', 'idx_lead_email', 'email');           // duplicate checks (the column's collation is case-insensitive)
    add_index('customers', 'idx_cust_email', 'email');

    $defaults = ['ai_enabled' => '1', 'ai_model' => 'claude-opus-5-5', 'ai_daily_limit' => '100', 'ai_monthly_tokens' => '0', 'ai_documents' => '1'];
    foreach ($defaults as $k => $v) q('INSERT IGNORE INTO settings (skey, svalue) VALUES (?, ?)', [$k, $v]);

    // AI for every employee, limited to what their role can see; management insights for managers.
    foreach (rows('SELECT id, name FROM roles WHERE is_system = 0') as $role) {
        q('INSERT IGNORE INTO role_permissions (role_id, perm, can_view, scope) VALUES (?, ?, 1, ?)', [$role['id'], 'ai', 'all']);
        if ($role['name'] === 'Manager') {
            q('INSERT IGNORE INTO role_permissions (role_id, perm, can_view, scope) VALUES (?, ?, 1, ?)', [$role['id'], 'ai_insights', 'all']);
        }
    }
}

/* ---------- v4: full-text search over the audit log (stays fast with millions of entries) ---------- */
function migrate_v4_search(PDO $pdo): void
{
    if (!(int)val("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_log' AND INDEX_NAME = 'ft_audit'")) {
        $pdo->exec('ALTER TABLE audit_log ADD FULLTEXT INDEX ft_audit (action, summary, user_name, changes)');
    }
}

function ensure_schema(): void
{
    $target = max(array_keys(tenant_migrations()));
    if ((int)setting('schema_version', '1') >= $target) return;
    $lock = 'solarcrm_migrate_' . tenant()['db_name'];
    val('SELECT GET_LOCK(?, 120)', [$lock]);
    try {
        memo_forget('settings');
        $current = (int)setting('schema_version', '1');
        foreach (tenant_migrations() as $version => $fn) {
            if ($version <= $current) continue;
            $fn(db());
            q("INSERT INTO settings (skey, svalue) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)", [(string)$version]);
            memo_forget('settings');
        }
    } finally {
        val('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

function table_exists(string $table): bool
{
    return (bool)val('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
}
function column_exists(string $table, string $column): bool
{
    return (bool)val('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column]);
}
function add_column(string $table, string $column, string $definition): void
{
    if (!column_exists($table, $column)) db()->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
}
function add_index(string $table, string $name, string $columns): void
{
    if (!(int)val('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$table, $name])) {
        db()->exec("ALTER TABLE `$table` ADD INDEX `$name` ($columns)");
    }
}

/* ---------- v2: roles and permissions (replaces the five fixed roles) ---------- */
function migrate_v2_rbac(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS roles (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(60) NOT NULL UNIQUE,
        description VARCHAR(255) NULL,
        is_system TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS role_permissions (
        role_id INT UNSIGNED NOT NULL,
        perm VARCHAR(40) NOT NULL,
        can_view TINYINT(1) NOT NULL DEFAULT 0,
        can_create TINYINT(1) NOT NULL DEFAULT 0,
        can_edit TINYINT(1) NOT NULL DEFAULT 0,
        can_delete TINYINT(1) NOT NULL DEFAULT 0,
        can_export TINYINT(1) NOT NULL DEFAULT 0,
        scope VARCHAR(10) NOT NULL DEFAULT 'all',
        PRIMARY KEY (role_id, perm)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    add_column('users', 'role_id', 'INT UNSIGNED NULL AFTER password_hash');
    add_column('users', 'reports_to', 'INT UNSIGNED NULL AFTER role_id');
    $hasLegacyRole = column_exists('users', 'role');
    $legacy = ['Administrator' => 'admin', 'Manager' => 'manager', 'Sales' => 'sales', 'Technician' => 'technician', 'Accounts' => 'accounts'];
    foreach (default_roles() as $name => [$desc, $system, $perms]) {
        $rid = (int)val('SELECT id FROM roles WHERE name = ?', [$name]);
        if (!$rid) {
            q('INSERT INTO roles (name, description, is_system) VALUES (?, ?, ?)', [$name, $desc, $system]);
            $rid = (int)db()->lastInsertId();
        }
        if (!$system && !val('SELECT COUNT(*) FROM role_permissions WHERE role_id = ?', [$rid])) {
            save_role_perms($rid, $perms);
        }
        if ($hasLegacyRole) {
            q('UPDATE users SET role_id = ? WHERE role_id IS NULL AND role = ?', [$rid, $legacy[$name]]);
        }
    }
    if ((int)val('SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id WHERE r.is_system = 1') === 0) {
        q('UPDATE users SET role_id = (SELECT id FROM roles WHERE is_system = 1 ORDER BY id LIMIT 1) WHERE id = (SELECT id FROM (SELECT MIN(id) AS id FROM users) x)');
    }
}

/* ---------- v3: audit trail, encryption, automation, API, reports, performance indexes ---------- */
function migrate_v3_platform(PDO $pdo): void
{
    /* Audit log (hash-chained), seeded from the old activity log */
    $pdo->exec(audit_table_sql('audit_log'));
    if (table_exists('activity_logs') && !(int)val('SELECT COUNT(*) FROM audit_log')) {
        foreach (rows('SELECT a.*, u.name AS user_name FROM activity_logs a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id') as $a) {
            audit_write($pdo, 'audit_log', [
                'user_id' => $a['user_id'], 'user_name' => $a['user_name'], 'category' => 'record', 'action' => $a['action'],
                'entity_type' => $a['entity_type'], 'entity_id' => $a['entity_id'], 'summary' => $a['details'],
                'changes' => null, 'ip' => null, 'user_agent' => null, 'via' => 'import',
            ]);
        }
    }

    $engine = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, title VARCHAR(200) NOT NULL, body VARCHAR(500) NULL,
        link VARCHAR(255) NULL, is_read TINYINT(1) NOT NULL DEFAULT 0, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_notif_user (user_id, is_read)) $engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS jobs (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, type VARCHAR(30) NOT NULL, payload MEDIUMTEXT NOT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'pending', attempts INT NOT NULL DEFAULT 0, last_error VARCHAR(500) NULL,
        run_at DATETIME NOT NULL, done_at DATETIME NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_jobs_due (status, run_at)) $engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS automations (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL, module VARCHAR(30) NOT NULL,
        trigger_event VARCHAR(30) NOT NULL, conditions TEXT NULL, actions TEXT NOT NULL, repeat_mode VARCHAR(10) NOT NULL DEFAULT 'once',
        is_active TINYINT(1) NOT NULL DEFAULT 1, run_count INT NOT NULL DEFAULT 0, last_run_at DATETIME NULL, last_error VARCHAR(500) NULL,
        created_by INT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_auto_module (module, trigger_event, is_active)) $engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS automation_runs (
        automation_id INT UNSIGNED NOT NULL, record_id INT UNSIGNED NOT NULL, run_date DATE NOT NULL,
        PRIMARY KEY (automation_id, record_id, run_date)) $engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS webhooks (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, url VARCHAR(500) NOT NULL, events TEXT NOT NULL,
        secret VARCHAR(512) NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1, created_by INT UNSIGNED NULL,
        last_status INT NULL, last_delivery_at DATETIME NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) $engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS webhook_deliveries (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, webhook_id INT UNSIGNED NOT NULL, event VARCHAR(60) NOT NULL,
        status_code INT NULL, success TINYINT(1) NOT NULL DEFAULT 0, duration_ms INT NULL, response VARCHAR(500) NULL,
        attempt INT NOT NULL DEFAULT 1, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_wd_hook (webhook_id, id)) $engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS saved_reports (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL, module VARCHAR(30) NOT NULL, config TEXT NOT NULL,
        is_shared TINYINT(1) NOT NULL DEFAULT 0, created_by INT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) $engine");
    $pdo->exec("CREATE TABLE IF NOT EXISTS web_forms (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, form_key CHAR(32) NOT NULL UNIQUE,
        source VARCHAR(40) NULL, assign_to INT UNSIGNED NULL, redirect_url VARCHAR(500) NULL, is_active TINYINT(1) NOT NULL DEFAULT 1,
        submissions INT NOT NULL DEFAULT 0, last_submission_at DATETIME NULL, created_by INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) $engine");

    /* New lead fields for forecasting */
    add_column('leads', 'expected_close', 'DATE NULL AFTER estimated_value');
    add_column('leads', 'closed_at', 'DATETIME NULL AFTER expected_close');
    q("UPDATE leads SET closed_at = updated_at WHERE closed_at IS NULL AND status IN ('Won','Lost')");

    /* Encrypted columns need room for ciphertext */
    foreach (encrypted_columns() as [$table, $column]) {
        $pdo->exec("ALTER TABLE `$table` MODIFY `$column` VARCHAR(512) NULL");
    }

    /* Performance indexes for the filters and reports used most */
    $indexes = [
        ['leads', 'idx_lead_created', 'created_at'], ['leads', 'idx_lead_source', 'source'], ['leads', 'idx_lead_close', 'expected_close'],
        ['customers', 'idx_cust_name', 'name'], ['customers', 'idx_cust_phone', 'phone'], ['customers', 'idx_cust_type', 'customer_type'],
        ['quotes', 'idx_quote_status', 'status'], ['quotes', 'idx_quote_date', 'quote_date'],
        ['projects', 'idx_proj_target', 'target_date'], ['projects', 'idx_proj_manager', 'manager_id'],
        ['invoices', 'idx_inv_status_due', 'status, due_date'], ['invoices', 'idx_inv_date', 'invoice_date'],
        ['payments', 'idx_pay_date', 'payment_date'], ['expenses', 'idx_exp_date', 'expense_date'],
        ['tasks', 'idx_task_status_due', 'status, due_date'], ['tickets', 'idx_tk_opened', 'opened_date'],
        ['site_surveys', 'idx_survey_date', 'survey_date'], ['interactions', 'idx_int_created', 'created_at'],
        ['stock_movements', 'idx_sm_date', 'movement_date'], ['amc_contracts', 'idx_amc_end', 'end_date'],
    ];
    foreach ($indexes as [$t, $n, $c]) add_index($t, $n, $c);

    /* Default settings */
    $defaults = [
        'stage_probabilities' => json_encode(['New' => 10, 'Contacted' => 20, 'Qualified' => 40, 'Site Survey' => 50, 'Proposal Sent' => 60, 'Negotiation' => 80, 'Won' => 100, 'Lost' => 0]),
        'backup_auto' => '1', 'backup_keep' => '14',
        'smtp_port' => '587', 'smtp_secure' => 'tls',
    ];
    foreach ($defaults as $k => $v) q('INSERT IGNORE INTO settings (skey, svalue) VALUES (?, ?)', [$k, $v]);

    /* New permissions for the built-in roles */
    $grants = ['Manager' => ['automations', 'costs'], 'Accounts' => ['costs']];
    foreach ($grants as $roleName => $perms) {
        $rid = (int)val('SELECT id FROM roles WHERE name = ?', [$roleName]);
        foreach ($rid ? $perms : [] as $perm) {
            q('INSERT IGNORE INTO role_permissions (role_id, perm, can_view, scope) VALUES (?, ?, 1, ?)', [$rid, $perm, 'all']);
        }
    }

    seed_automations();

    /* Encrypt values that were stored in plain text before */
    foreach (encrypted_columns() as [$table, $column]) {
        foreach (rows("SELECT id, `$column` AS v FROM `$table` WHERE `$column` IS NOT NULL AND `$column` <> '' AND `$column` NOT LIKE 'enc:v1:%'") as $r) {
            q("UPDATE `$table` SET `$column` = ? WHERE id = ?", [enc((string)$r['v']), $r['id']]);
        }
    }
    $bank = (string)val("SELECT svalue FROM settings WHERE skey = 'bank_details'");
    if ($bank !== '' && !is_enc($bank)) q("UPDATE settings SET svalue = ? WHERE skey = 'bank_details'", [enc($bank)]);

    /* Move uploads from the old public folder into the private, encrypted workspace folder */
    $legacyDir = dirname(__DIR__) . '/uploads';
    foreach (rows('SELECT stored_name FROM documents') as $d) {
        $name = basename($d['stored_name']);
        $old = $legacyDir . '/' . $name;
        $new = tenant_dir('uploads') . '/' . $name;
        if (is_file($old) && !is_file($new)) {
            $data = file_get_contents($old);
            if ($data !== false && file_put_contents($new, seal_file($data), LOCK_EX) !== false) @unlink($old);
        }
    }
}

/** [table, column] pairs stored encrypted (from 'encrypt' => 1 in includes/modules.php). */
function encrypted_columns(): array
{
    $out = [];
    foreach (modules() as $m) {
        foreach ($m['fields'] as $key => $f) {
            if (!empty($f['encrypt'])) $out[] = [$m['table'], $key];
        }
    }
    return $out;
}

/** Ready-made automations. The ones that change data or email customers start switched off. */
function seed_automations(): void
{
    if ((int)val('SELECT COUNT(*) FROM automations')) return;
    $salesRole = (int)val("SELECT id FROM roles WHERE name = 'Sales'");
    $managerRole = (int)val("SELECT id FROM roles WHERE name = 'Manager'");
    $seed = [
        ['Call every new lead within a day', 'leads', 'created', [], [
            ['type' => 'create_task', 'title' => 'Call new lead {name} ({phone})', 'due_days' => 1, 'priority' => 'High', 'assign' => 'owner'],
        ], 1, 'once'],
        ['Share unassigned leads round-robin with Sales', 'leads', 'created', [['field' => 'assigned_to', 'op' => 'empty', 'value' => '']], [
            ['type' => 'assign', 'mode' => 'round_robin', 'role_id' => $salesRole],
        ], 0, 'once'],
        ['Follow up 3 days after a proposal is sent', 'leads', 'status_changed', [['field' => 'status', 'op' => 'eq', 'value' => 'Proposal Sent']], [
            ['type' => 'create_task', 'title' => 'Follow up on the proposal with {name}', 'due_days' => 3, 'priority' => 'Medium', 'assign' => 'owner'],
        ], 1, 'once'],
        ['Remind the owner about overdue follow-ups', 'leads', 'scheduled', [
            ['field' => 'next_follow_up', 'op' => 'before_today', 'value' => ''], ['field' => 'status', 'op' => 'not_in', 'value' => 'Won,Lost'],
        ], [
            ['type' => 'notify', 'to' => 'owner', 'message' => 'Follow-up overdue: {name} (was due {next_follow_up})'],
        ], 1, 'daily'],
        ['Flag new leads left untouched for 3 days', 'leads', 'scheduled', [
            ['field' => 'status', 'op' => 'eq', 'value' => 'New'], ['field' => 'created_at', 'op' => 'older_than_days', 'value' => '3'],
        ], [
            ['type' => 'notify', 'to' => 'owner', 'message' => 'Lead {name} is still New after 3 days'],
        ], 1, 'once'],
        ['Notify managers about urgent service tickets', 'tickets', 'created', [['field' => 'priority', 'op' => 'eq', 'value' => 'Urgent']], [
            ['type' => 'notify', 'to' => 'role:' . $managerRole, 'message' => 'Urgent ticket {ticket_no}: {subject}'],
        ], 1, 'once'],
        ['Mark quotations expired after their validity date', 'quotes', 'scheduled', [
            ['field' => 'status', 'op' => 'in', 'value' => 'Draft,Sent'], ['field' => 'valid_until', 'op' => 'before_today', 'value' => ''],
        ], [
            ['type' => 'set_field', 'field' => 'status', 'value' => 'Expired'],
        ], 0, 'once'],
        ['Email customers about overdue invoices', 'invoices', 'scheduled', [
            ['field' => 'status', 'op' => 'in', 'value' => 'Sent,Partially Paid'], ['field' => 'due_date', 'op' => 'before_today', 'value' => ''],
        ], [
            ['type' => 'email', 'to' => 'customer', 'subject' => 'Payment reminder: invoice {invoice_no}', 'body' => "Dear customer,\n\nThis is a reminder that invoice {invoice_no} for {total} was due on {due_date}.\n\nThank you,\n{company}"],
            ['type' => 'notify', 'to' => 'creator', 'message' => 'Invoice {invoice_no} is overdue'],
        ], 0, 'once'],
    ];
    foreach ($seed as [$name, $module, $trigger, $conds, $actions, $active, $repeat]) {
        q('INSERT INTO automations (name, module, trigger_event, conditions, actions, repeat_mode, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$name, $module, $trigger, json_encode($conds), json_encode($actions), $repeat, $active]);
    }
}
