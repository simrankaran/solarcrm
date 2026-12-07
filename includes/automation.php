<?php
/**
 * Events, automation rules, notifications and webhooks.
 *
 * Every create / update / delete fires an event. An event:
 *  - runs matching automation rules (Admin → Automations),
 *  - notifies a user who has just been assigned a record,
 *  - queues signed webhook calls to subscribed URLs (Admin → API & Integrations).
 * Time-based rules ("scheduled") are checked by cron.php every hour.
 */

const AUTOMATION_TRIGGERS = [
    'created' => 'When a record is created',
    'updated' => 'When a record is updated',
    'status_changed' => 'When the status / stage changes',
    'assigned' => 'When the owner changes',
    'scheduled' => 'Time-based (checked every hour)',
];
const AUTOMATION_OPS = [
    'eq' => 'is', 'neq' => 'is not', 'in' => 'is one of', 'not_in' => 'is none of', 'contains' => 'contains',
    'empty' => 'is empty', 'not_empty' => 'is not empty', 'gt' => 'is greater than', 'lt' => 'is less than',
    'before_today' => 'is before today', 'today' => 'is today', 'older_than_days' => 'is more than N days ago',
    'within_days' => 'is within the next N days', 'gte' => 'is on or after', 'lte' => 'is on or before',
    'last_days' => 'is in the last N days', 'this_month' => 'is this month', 'this_year' => 'is this year',
];
const AUTOMATION_ACTIONS = [
    'create_task' => 'Create a task', 'assign' => 'Assign an owner', 'set_field' => 'Set a field',
    'add_note' => 'Add a timeline note', 'notify' => 'Send an in-app notification', 'email' => 'Send an email',
    'webhook' => 'Call a webhook URL',
];
const EVENT_MODULES = ['leads', 'customers', 'surveys', 'quotes', 'projects', 'applications', 'tasks', 'products', 'stock', 'suppliers', 'invoices', 'payments', 'expenses', 'tickets', 'amc'];

function automation_modules(): array
{
    return array_values(array_diff(EVENT_MODULES, ['products', 'stock', 'suppliers', 'expenses']));
}

/** The field that names a record's responsible person, if the module has one. */
function assign_field(string $mkey): ?string
{
    foreach (modules()[$mkey]['owner'] ?? [] as $col) {
        if (in_array($col, ['assigned_to', 'surveyor_id', 'manager_id'], true)) return $col;
    }
    return null;
}
function record_owner(string $mkey, array $r): ?int
{
    $f = assign_field($mkey);
    if ($f && !empty($r[$f])) return (int)$r[$f];
    foreach (['created_by', 'received_by', 'user_id'] as $c) if (!empty($r[$c])) return (int)$r[$c];
    return null;
}
function record_creator(array $r): ?int
{
    foreach (['created_by', 'received_by', 'user_id'] as $c) if (!empty($r[$c])) return (int)$r[$c];
    return null;
}
/** Webhook event name, e.g. "lead.created". */
function event_name(string $mkey, string $event): string
{
    $map = ['stock' => 'stock_movement', 'amc' => 'amc_contract', 'surveys' => 'site_survey'];
    return ($map[$mkey] ?? rtrim($mkey, 's')) . '.' . $event;
}
function record_link(string $mkey, int $id): string
{
    return base_url() . '/' . url($mkey, ['a' => 'view', 'id' => $id]);
}

/** Queue an event to run after the current database transaction commits. */
function defer_event(string $mkey, string $event, array $record, ?array $old = null): void
{
    $GLOBALS['PENDING_EVENTS'][] = [$mkey, $event, $record, $old];
}
function flush_events(): void
{
    while (!empty($GLOBALS['PENDING_EVENTS'])) {
        [$mkey, $event, $record, $old] = array_shift($GLOBALS['PENDING_EVENTS']);
        fire_event($mkey, $event, $record, $old);
    }
}

function fire_event(string $mkey, string $event, array $record, ?array $old = null): void
{
    if (!in_array($mkey, EVENT_MODULES, true) || !empty($GLOBALS['EVENTS_OFF'])) return;
    $depth = $GLOBALS['EVENT_DEPTH'] ?? 0;
    if ($depth >= 3) return; // rules that trigger rules stop here
    $GLOBALS['EVENT_DEPTH'] = $depth + 1;
    try {
        $triggers = [$event];
        $af = assign_field($mkey);
        if ($event === 'updated' && $old) {
            if (array_key_exists('status', $record) && (string)$old['status'] !== (string)$record['status']) $triggers[] = 'status_changed';
            if ($af && (string)($old[$af] ?? '') !== (string)($record[$af] ?? '')) $triggers[] = 'assigned';
        }
        // Tell the new owner, unless they assigned it to themselves.
        if ($af && !empty($record[$af]) && (int)$record[$af] !== (int)uid()
            && ($event === 'created' || in_array('assigned', $triggers, true))) {
            $mod = modules()[$mkey];
            notify_user((int)$record[$af], $mod['singular'] . ' assigned to you: ' . record_title($mkey, $record),
                (user()['name'] ?? 'Automation') . ' assigned this to you.', url($mkey, ['a' => 'view', 'id' => $record['id']]));
        }
        if ($event !== 'deleted' && in_array($mkey, automation_modules(), true)) {
            $rules = memo('automations:' . $mkey, static fn() => rows("SELECT * FROM automations WHERE is_active = 1 AND module = ? AND trigger_event <> 'scheduled' ORDER BY id", [$mkey]));
            foreach ($rules as $rule) {
                if (!in_array($rule['trigger_event'], $triggers, true)) continue;
                try {
                    if (automation_matches($rule, $mkey, (int)$record['id'])) automation_execute($rule, $mkey, $record);
                } catch (Throwable $ex) {
                    automation_failed($rule, $ex);
                }
            }
        }
        webhooks_dispatch($mkey, $triggers, $record, $old);
    } finally {
        $GLOBALS['EVENT_DEPTH'] = $depth;
    }
}

function record_title(string $mkey, array $r): string
{
    $mod = modules()[$mkey];
    $t = (string)($r[$mod['name']] ?? '');
    foreach (['title', 'subject', 'plan_name'] as $k) {
        if (!empty($r[$k]) && $k !== $mod['name']) $t = trim($t . ' · ' . $r[$k], ' ·');
    }
    return $t !== '' ? $t : '#' . ($r['id'] ?? '');
}

function notify_user(int $userId, string $title, string $body = '', string $link = ''): void
{
    if ($userId <= 0) return;
    q('INSERT INTO notifications (user_id, title, body, link) VALUES (?, ?, ?, ?)',
        [$userId, mb_substr($title, 0, 200), mb_substr($body, 0, 500), mb_substr($link, 0, 250)]);
}

/* ---------------- Conditions (the same SQL is used for event and time-based rules) ---------------- */
function condition_fields(string $mkey): array
{
    $fields = [];
    foreach (modules()[$mkey]['fields'] as $k => $f) {
        if ($f['type'] === 'password' || !empty($f['encrypt'])) continue;
        $fields[$k] = $f['label'];
    }
    $fields['created_at'] = 'Created at';
    return $fields;
}

/** Translate a rule's conditions into SQL. Field names are whitelisted; values are bound. */
function conditions_sql(array $conditions, string $mkey): array
{
    $allowed = condition_fields($mkey);
    $sql = [];
    $params = [];
    foreach ($conditions as $c) {
        $f = (string)($c['field'] ?? '');
        if (!isset($allowed[$f])) continue;
        $col = "`$f`";
        $v = (string)($c['value'] ?? '');
        $list = array_values(array_filter(array_map('trim', explode(',', $v)), static fn($s) => $s !== ''));
        switch ($c['op'] ?? '') {
            case 'eq': $sql[] = "$col = ?"; $params[] = $v; break;
            case 'neq': $sql[] = "($col <> ? OR $col IS NULL)"; $params[] = $v; break;
            case 'in':
                if (!$list) { $sql[] = '0=1'; break; }
                $sql[] = "$col IN (" . implode(',', array_fill(0, count($list), '?')) . ')';
                array_push($params, ...$list);
                break;
            case 'not_in':
                if (!$list) break;
                $sql[] = "($col NOT IN (" . implode(',', array_fill(0, count($list), '?')) . ") OR $col IS NULL)";
                array_push($params, ...$list);
                break;
            case 'contains': $sql[] = "$col LIKE ?"; $params[] = '%' . $v . '%'; break;
            case 'empty': $sql[] = "($col IS NULL OR $col = '')"; break;
            case 'not_empty': $sql[] = "($col IS NOT NULL AND $col <> '')"; break;
            case 'gt': $sql[] = "$col > ?"; $params[] = (float)$v; break;
            case 'lt': $sql[] = "$col < ?"; $params[] = (float)$v; break;
            case 'before_today': $sql[] = "($col IS NOT NULL AND DATE($col) < CURDATE())"; break;
            case 'today': $sql[] = "DATE($col) = CURDATE()"; break;
            case 'older_than_days': $sql[] = "($col IS NOT NULL AND $col < DATE_SUB(NOW(), INTERVAL ? DAY))"; $params[] = max(0, (int)$v); break;
            case 'within_days': $sql[] = "(DATE($col) BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY))"; $params[] = max(0, (int)$v); break;
            case 'gte': $sql[] = "$col >= ?"; $params[] = $v; break;
            case 'lte': $sql[] = is_numeric($v) ? "$col <= ?" : "DATE($col) <= ?"; $params[] = $v; break;
            case 'last_days': $sql[] = "($col IS NOT NULL AND $col >= DATE_SUB(CURDATE(), INTERVAL ? DAY))"; $params[] = max(0, (int)$v); break;
            case 'this_month': $sql[] = "($col IS NOT NULL AND DATE_FORMAT($col, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m'))"; break;
            case 'this_year': $sql[] = "($col IS NOT NULL AND YEAR($col) = YEAR(CURDATE()))"; break;
        }
    }
    return [$sql ? implode(' AND ', $sql) : '1=1', $params];
}

function automation_matches(array $rule, string $mkey, int $id): bool
{
    [$where, $params] = conditions_sql(json_decode((string)$rule['conditions'], true) ?: [], $mkey);
    $table = modules()[$mkey]['table'];
    return (bool)val("SELECT COUNT(*) FROM `$table` WHERE id = ? AND $where", array_merge([$id], $params));
}

/* ---------------- Actions ---------------- */
function automation_execute(array $rule, string $mkey, array $record): void
{
    $errors = [];
    foreach (json_decode((string)$rule['actions'], true) ?: [] as $action) {
        try {
            automation_action($action, $mkey, $record);
        } catch (Throwable $ex) {
            $errors[] = $ex->getMessage();
        }
    }
    q('UPDATE automations SET run_count = run_count + 1, last_run_at = NOW(), last_error = ? WHERE id = ?',
        [$errors ? mb_substr(implode('; ', $errors), 0, 490) : null, $rule['id']]);
    audit('Automation ran: ' . $rule['name'], modules()[$mkey]['singular'], (int)$record['id'], $errors ? 'Errors: ' . implode('; ', $errors) : record_title($mkey, $record), null, 'automation');
}

function automation_failed(array $rule, Throwable $ex): void
{
    q('UPDATE automations SET last_error = ? WHERE id = ?', [mb_substr($ex->getMessage(), 0, 490), $rule['id']]);
    audit('Automation failed: ' . $rule['name'], null, null, mb_substr($ex->getMessage(), 0, 240), null, 'automation');
}

/** Replace {field} placeholders with the record's readable values. Also {url}, {company}, {owner_name}. */
function render_tpl(string $tpl, string $mkey, array $r): string
{
    $mod = modules()[$mkey];
    $owner = record_owner($mkey, $r);
    $vars = [
        '{url}' => record_link($mkey, (int)$r['id']),
        '{company}' => setting('company_name', APP_NAME),
        '{owner_name}' => $owner ? (string)val('SELECT name FROM users WHERE id = ?', [$owner]) : '',
        '{id}' => (string)$r['id'],
    ];
    foreach ($mod['fields'] as $k => $f) {
        if ($f['type'] === 'password') continue;
        $v = $r[$k] ?? '';
        if (!empty($f['encrypt'])) $v = dec($v);
        $vars['{' . $k . '}'] = $f['type'] === 'money' && $v !== '' && $v !== null ? money($v) : ($f['type'] === 'date' ? fdate($v) : plain($f, $v));
    }
    return strtr($tpl, $vars);
}

/** Resolve "owner" / "creator" / "user:ID" / "role:ID" to user IDs. */
function resolve_recipients(string $to, string $mkey, array $r): array
{
    if ($to === 'owner') return array_filter([record_owner($mkey, $r)]);
    if ($to === 'creator') return array_filter([record_creator($r) ?? record_owner($mkey, $r)]);
    if (preg_match('/^user:(\d+)$/', $to, $m)) return [(int)$m[1]];
    if (preg_match('/^role:(\d+)$/', $to, $m)) {
        return array_map('intval', array_column(rows('SELECT id FROM users WHERE role_id = ? AND is_active = 1', [(int)$m[1]]), 'id'));
    }
    return [];
}

function automation_action(array $a, string $mkey, array $record): void
{
    $mod = modules()[$mkey];
    $id = (int)$record['id'];
    switch ($a['type'] ?? '') {
        case 'create_task':
            $assignee = resolve_recipients((string)($a['assign'] ?? 'owner'), $mkey, $record)[0] ?? null;
            $res = as_system(static fn() => record_save('tasks', 0, [
                'title' => mb_substr(render_tpl((string)($a['title'] ?? 'Follow up'), $mkey, $record), 0, 200),
                'due_date' => date('Y-m-d', strtotime('+' . max(0, (int)($a['due_days'] ?? 1)) . ' days')),
                'priority' => in_array($a['priority'] ?? '', PRIORITIES, true) ? $a['priority'] : 'Medium',
                'status' => 'Open',
                'assigned_to' => $assignee ? (string)$assignee : '',
                'related_type' => $mkey === 'tasks' ? '' : $mod['singular'],
                'related_id' => $mkey === 'tasks' ? '' : (string)$id,
            ]));
            if ($res['errors']) throw new RuntimeException('Task: ' . implode(' ', $res['errors']));
            break;

        case 'assign':
            $field = assign_field($mkey);
            if (!$field) throw new RuntimeException($mod['title'] . ' have no owner field to assign.');
            if (($a['mode'] ?? '') === 'round_robin') {
                $pool = array_map('intval', array_column(rows('SELECT id FROM users WHERE role_id = ? AND is_active = 1 ORDER BY id', [(int)($a['role_id'] ?? 0)]), 'id'));
                if (!$pool) throw new RuntimeException('Round-robin: no active users have the chosen role.');
                $key = 'rr_pointer_' . $mkey . '_' . (int)($a['role_id'] ?? 0);
                $last = (int)setting($key, '0');
                $next = $pool[0];
                foreach ($pool as $candidate) if ($candidate > $last) { $next = $candidate; break; }
                setting_set($key, (string)$next);
                $userId = $next;
            } else {
                $userId = (int)($a['user_id'] ?? 0);
            }
            if ($userId) {
                $res = as_system(static fn() => record_save($mkey, $id, [$field => (string)$userId], null, true));
                if ($res['errors']) throw new RuntimeException('Assign: ' . implode(' ', $res['errors']));
            }
            break;

        case 'set_field':
            $field = (string)($a['field'] ?? '');
            if (!isset($mod['fields'][$field]) || !empty($mod['fields'][$field]['hide'])) throw new RuntimeException('Set field: unknown field ' . $field);
            $res = as_system(static fn() => record_save($mkey, $id, [$field => render_tpl((string)($a['value'] ?? ''), $mkey, $record)], null, true));
            if ($res['errors']) throw new RuntimeException('Set field: ' . implode(' ', $res['errors']));
            break;

        case 'add_note':
            q("INSERT INTO interactions (entity_type, entity_id, itype, body, user_id) VALUES (?, ?, 'Note', ?, NULL)",
                [$mod['singular'], $id, mb_substr('[Automation] ' . render_tpl((string)($a['text'] ?? ''), $mkey, $record), 0, 5000)]);
            break;

        case 'notify':
            $msg = render_tpl((string)($a['message'] ?? record_title($mkey, $record)), $mkey, $record);
            foreach (resolve_recipients((string)($a['to'] ?? 'owner'), $mkey, $record) as $u) {
                notify_user($u, $msg, '', url($mkey, ['a' => 'view', 'id' => $id]));
            }
            break;

        case 'email':
            $to = (string)($a['to'] ?? 'owner');
            $addresses = [];
            if ($to === 'customer' || $to === 'record') {
                $email = (string)($record['email'] ?? '');
                if ($email === '' && !empty($record['customer_id'])) $email = (string)val('SELECT email FROM customers WHERE id = ?', [$record['customer_id']]);
                if ($email === '' && !empty($record['lead_id'])) $email = (string)val('SELECT email FROM leads WHERE id = ?', [$record['lead_id']]);
                if ($email !== '') $addresses[] = $email;
            } elseif (filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $addresses[] = $to;
            } else {
                foreach (resolve_recipients($to, $mkey, $record) as $u) {
                    $addresses[] = (string)val('SELECT email FROM users WHERE id = ?', [$u]);
                }
            }
            $addresses = array_filter($addresses);
            if (!$addresses) throw new RuntimeException('Email: no recipient address found.');
            foreach ($addresses as $addr) {
                job_push('email', [
                    'to' => $addr,
                    'subject' => render_tpl((string)($a['subject'] ?? ''), $mkey, $record),
                    'body' => render_tpl((string)($a['body'] ?? ''), $mkey, $record),
                ]);
            }
            break;

        case 'webhook':
            $url = (string)($a['url'] ?? '');
            if (!url_is_public($url)) throw new RuntimeException('Webhook URL is not allowed.');
            job_push('http', ['url' => $url, 'payload' => [
                'event' => event_name($mkey, 'automation'), 'workspace' => tenant()['slug'], 'occurred_at' => date('c'),
                'data' => api_record($mkey, $record, true),
            ]]);
            break;

        default:
            throw new RuntimeException('Unknown action ' . ($a['type'] ?? ''));
    }
}

/** Run time-based rules for the current workspace (called hourly by cron.php). */
function automations_scheduled(): int
{
    $ran = 0;
    foreach (rows("SELECT * FROM automations WHERE is_active = 1 AND trigger_event = 'scheduled' ORDER BY id") as $rule) {
        $mkey = $rule['module'];
        if (!in_array($mkey, automation_modules(), true)) continue;
        try {
            [$where, $params] = conditions_sql(json_decode((string)$rule['conditions'], true) ?: [], $mkey);
            $table = modules()[$mkey]['table'];
            $runDate = $rule['repeat_mode'] === 'daily' ? date('Y-m-d') : '1970-01-01';
            $records = rows("SELECT t.* FROM `$table` t WHERE $where AND NOT EXISTS (
                    SELECT 1 FROM automation_runs r WHERE r.automation_id = ? AND r.record_id = t.id AND r.run_date = ?
                ) ORDER BY t.id LIMIT 200", array_merge($params, [$rule['id'], $runDate]));
            foreach ($records as $rec) {
                q('INSERT IGNORE INTO automation_runs (automation_id, record_id, run_date) VALUES (?, ?, ?)', [$rule['id'], $rec['id'], $runDate]);
                as_system(static fn() => automation_execute($rule, $mkey, $rec));
                $ran++;
            }
        } catch (Throwable $ex) {
            automation_failed($rule, $ex);
        }
    }
    q('DELETE FROM automation_runs WHERE run_date < DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND run_date > ?', ['1970-01-01']);
    return $ran;
}

/* ---------------- Webhooks ---------------- */
function webhook_events(): array
{
    $events = [];
    foreach (EVENT_MODULES as $mkey) {
        foreach (['created', 'updated', 'deleted'] as $ev) $events[] = event_name($mkey, $ev);
        if (isset(modules()[$mkey]['fields']['status'])) $events[] = event_name($mkey, 'status_changed');
    }
    return $events;
}

function webhooks_dispatch(string $mkey, array $triggers, array $record, ?array $old): void
{
    $hooks = memo('webhooks', static fn() => rows('SELECT * FROM webhooks WHERE is_active = 1'));
    if (!$hooks) return;
    foreach ($hooks as $hook) {
        $subscribed = json_decode((string)$hook['events'], true) ?: [];
        foreach ($triggers as $trigger) {
            if ($trigger === 'assigned') continue;
            $name = event_name($mkey, $trigger);
            if (!in_array('*', $subscribed, true) && !in_array($name, $subscribed, true)) continue;
            $payload = [
                'id' => bin2hex(random_bytes(8)),
                'event' => $name,
                'occurred_at' => date('c'),
                'workspace' => tenant()['slug'],
                'data' => api_record($mkey, $record, true),
            ];
            if ($old && $trigger !== 'deleted') {
                $payload['changes'] = record_changes(modules()[$mkey], $old, $record);
            }
            job_push('webhook', ['webhook_id' => (int)$hook['id'], 'event' => $name, 'payload' => $payload]);
        }
    }
}

/** Deliver one webhook call. Signed with HMAC-SHA256 so the receiver can verify it came from this workspace. */
function webhook_deliver(array $p, int $attempt, ?string &$err): bool
{
    $hook = row('SELECT * FROM webhooks WHERE id = ?', [(int)($p['webhook_id'] ?? 0)]);
    if (!$hook || !(int)$hook['is_active']) return true; // removed or paused: nothing to do
    $body = json_encode($p['payload'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $ts = (string)time();
    $sig = hash_hmac('sha256', $ts . '.' . $body, (string)dec($hook['secret']));
    $start = microtime(true);
    [$ok, $code, $resp] = http_post_json((string)$hook['url'], null, [
        'X-SolarCRM-Event: ' . ($p['event'] ?? ''),
        'X-SolarCRM-Delivery: ' . ($p['payload']['id'] ?? ''),
        'X-SolarCRM-Signature: t=' . $ts . ',v1=' . $sig,
    ], $err, $body);
    q('INSERT INTO webhook_deliveries (webhook_id, event, status_code, success, duration_ms, response, attempt) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$hook['id'], mb_substr((string)($p['event'] ?? ''), 0, 60), $code ?: null, $ok ? 1 : 0, (int)((microtime(true) - $start) * 1000),
            mb_substr($ok ? $resp : ($err ?? $resp), 0, 490), $attempt]);
    q('UPDATE webhooks SET last_status = ?, last_delivery_at = NOW() WHERE id = ?', [$code ?: 0, $hook['id']]);
    q('DELETE FROM webhook_deliveries WHERE webhook_id = ? AND id < (SELECT id FROM (SELECT id FROM webhook_deliveries WHERE webhook_id = ? ORDER BY id DESC LIMIT 1 OFFSET 200) x)', [$hook['id'], $hook['id']]);
    return $ok;
}
