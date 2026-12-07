<?php
/**
 * REST API v1.  Base: /api.php/v1   Auth: "Authorization: Bearer sc_..." or "X-Api-Key: sc_...".
 * A key belongs to one workspace and acts as one user, so that user's role, field permissions and data access apply.
 * Reference: Admin → API & Integrations → API reference.
 */
define('NO_SESSION', true);
define('API_REQUEST', true);
require __DIR__ . '/includes/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function api_error(int $status, string $code, string $message, array $details = [], array $headers = []): void
{
    json_out(['error' => ['code' => $code, 'message' => $message] + ($details ? ['details' => $details] : [])], $status, $headers);
}

function api_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) return $_POST;
    $data = json_decode($raw, true);
    if (!is_array($data)) api_error(400, 'invalid_json', 'The request body must be a JSON object.');
    return $data;
}

function api_key_from_request(): string
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($auth === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) if (strcasecmp($k, 'Authorization') === 0) $auth = $v;
    }
    if (preg_match('/^Bearer\s+(\S+)$/i', trim((string)$auth), $m)) return $m[1];
    return trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ''));
}

function api_record_full(string $mkey, array $r): array
{
    $out = api_record($mkey, $r);
    $mod = modules()[$mkey];
    if (!empty($mod['items'])) {
        $out['items'] = array_map(static fn($it) => [
            'product_id' => $it['product_id'] !== null ? (int)$it['product_id'] : null, 'description' => $it['description'],
            'qty' => (float)$it['qty'], 'unit' => $it['unit'], 'unit_price' => (float)$it['unit_price'],
            'tax_rate' => (float)$it['tax_rate'], 'line_total' => (float)$it['line_total'],
        ], rows("SELECT * FROM `{$mod['items']}` WHERE parent_id = ? ORDER BY id", [$r['id']]));
    }
    return $out;
}

/* ---------- Authenticate ---------- */
platform_ready();
$key = api_key_from_request();
if ($key === '') api_error(401, 'unauthorized', 'Send an API key: "Authorization: Bearer sc_...".');
if (rate_hit('api-ip:' . client_ip(), 60) > (int)API_RATE_PER_MIN * 5) api_error(429, 'rate_limited', 'Too many requests from this address.', [], ['Retry-After' => '60']);
$apiKey = api_key_lookup($key);
if (!$apiKey) api_error(401, 'unauthorized', 'The API key is invalid or has been revoked.');
$tenant = tenant_by_id((int)$apiKey['tenant_id']);
if (!$tenant || $tenant['status'] !== 'active') api_error(403, 'workspace_unavailable', 'This workspace is suspended.');
set_tenant($tenant);
ensure_schema();
$GLOBALS['AUTH_UID'] = (int)$apiKey['user_id'];
define('API_KEY_NAME', $apiKey['name'] . ' (sc_' . $apiKey['prefix'] . ')');
if (!user()) api_error(403, 'user_inactive', 'The user this key acts as is inactive or has been removed.');

$limit = (int)API_RATE_PER_MIN;
$used = rate_hit('api-key:' . $apiKey['id'], 60);
$rateHeaders = ['X-RateLimit-Limit' => (string)$limit, 'X-RateLimit-Remaining' => (string)max(0, $limit - $used)];
foreach ($rateHeaders as $k => $v) header("$k: $v");
if ($used > $limit) api_error(429, 'rate_limited', "Rate limit of $limit requests per minute exceeded.", [], ['Retry-After' => (string)(60 - time() % 60)]);
if (!$apiKey['last_used_at'] || strtotime($apiKey['last_used_at']) < time() - 60) {
    pq('UPDATE api_keys SET last_used_at = NOW(), last_ip = ? WHERE id = ?', [client_ip(), $apiKey['id']]);
}

$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET' && $apiKey['scope'] !== 'write') api_error(403, 'read_only_key', 'This API key is read-only.');

/* ---------- Route ---------- */
$path = trim((string)($_SERVER['PATH_INFO'] ?? ($_GET['route'] ?? '')), '/');
$seg = $path === '' ? [] : explode('/', $path);
if (($seg[0] ?? '') !== 'v1') api_error(404, 'not_found', 'Use /api.php/v1/...');
array_shift($seg);
$resource = $seg[0] ?? '';
$id = isset($seg[1]) ? (ctype_digit($seg[1]) ? (int)$seg[1] : -1) : 0;
$sub = $seg[2] ?? '';
if ($id === -1 || count($seg) > 3) api_error(404, 'not_found', 'Unknown endpoint.');

try {
    if ($resource === '') {
        json_out(['name' => APP_NAME . ' API', 'version' => 'v1', 'workspace' => $tenant['slug'], 'endpoints' => ['/me', '/modules', '/{module}', '/{module}/{id}', '/{module}/{id}/notes']]);
    }
    if ($resource === 'me' && $method === 'GET') {
        $u = user();
        $perms = [];
        foreach (perm_catalog() as $pk => [$label, , $actions, $scoped]) {
            $allowed = array_values(array_filter($actions, static fn($a) => can($pk, $a)));
            if ($allowed) $perms[$pk] = ['actions' => $allowed] + ($scoped ? ['data_access' => scope_of($pk)] : []);
        }
        json_out(['data' => ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role_name'],
            'workspace' => $tenant['slug'], 'key' => ['name' => $apiKey['name'], 'scope' => $apiKey['scope']], 'permissions' => $perms]]);
    }
    if ($resource === 'modules' && $method === 'GET') {
        $out = [];
        foreach (modules() as $mk => $m) {
            if (!can($mk)) continue;
            $fields = [];
            foreach ($m['fields'] as $fk => $f) {
                if ($f['type'] === 'password' && $mk !== 'users') continue;
                if (!can_field($f)) continue;
                $fields[] = array_filter([
                    'name' => $fk, 'label' => $f['label'], 'type' => $f['type'] === 'fk' ? 'reference' : $f['type'],
                    'references' => $f['type'] === 'fk' ? $f['fk'][2] : null, 'required' => !empty($f['req']), 'read_only' => !empty($f['hide']),
                    'options' => $f['opts'] ?? null, 'encrypted' => !empty($f['encrypt']) ?: null,
                ], static fn($v) => $v !== null && $v !== false);
            }
            $out[] = ['module' => $mk, 'title' => $m['title'], 'actions' => array_values(array_filter(array_keys(PERM_ACTIONS), static fn($a) => can($mk, $a))),
                'data_access' => scope_of($mk), 'has_items' => !empty($m['items']), 'fields' => $fields];
        }
        json_out(['data' => $out]);
    }

    $mods = modules();
    if (!isset($mods[$resource]) || $resource === 'users' && $method !== 'GET') api_error(404, 'not_found', 'Unknown module "' . $resource . '". See /modules.');
    $mod = $mods[$resource];
    $mkey = $resource;

    /* Notes on a record */
    if ($sub !== '') {
        if ($sub !== 'notes' || !$id) api_error(404, 'not_found', 'Unknown endpoint.');
        if (!can($mkey) || !record_visible($mkey, $id)) api_error(404, 'not_found', 'Record not found.');
        if ($method === 'GET') {
            $notes = rows('SELECT i.id, i.itype AS type, i.body, i.created_at, u.name AS user FROM interactions i LEFT JOIN users u ON u.id = i.user_id WHERE i.entity_type = ? AND i.entity_id = ? ORDER BY i.id DESC LIMIT 200', [$mod['singular'], $id]);
            json_out(['data' => $notes]);
        }
        if ($method === 'POST') {
            $b = api_body();
            $body = trim((string)($b['body'] ?? ''));
            $type = in_array($b['type'] ?? 'Note', ['Note', 'Call', 'Email', 'Meeting', 'WhatsApp', 'Site Visit'], true) ? ($b['type'] ?? 'Note') : 'Note';
            if ($body === '') api_error(422, 'validation_failed', 'body is required.');
            q('INSERT INTO interactions (entity_type, entity_id, itype, body, user_id) VALUES (?, ?, ?, ?, ?)', [$mod['singular'], $id, $type, mb_substr($body, 0, 5000), uid()]);
            $nid = (int)db()->lastInsertId();
            audit('Logged ' . strtolower($type), $mod['singular'], $id, mb_substr($body, 0, 200));
            json_out(['data' => ['id' => $nid, 'type' => $type, 'body' => $body]], 201);
        }
        api_error(405, 'method_not_allowed', 'Use GET or POST.');
    }

    switch ($method) {
        case 'GET':
            if (!can($mkey)) api_error(403, 'forbidden', 'Your role cannot view ' . strtolower($mod['title']) . '.');
            if ($id) {
                $r = row("SELECT * FROM `{$mod['table']}` WHERE id = ? AND " . scope_sql($mkey), [$id]);
                if (!$r) api_error(404, 'not_found', 'Record not found.');
                json_out(['data' => api_record_full($mkey, $r)]);
            }
            [$where, $params] = list_filter($mkey, $mod, $_GET);
            if (!empty($_GET['created_since'])) {
                $d = DateTime::createFromFormat('Y-m-d', (string)$_GET['created_since']);
                if (!$d) api_error(400, 'invalid_parameter', 'created_since must be YYYY-MM-DD.');
                $where .= ($where ? ' AND ' : ' WHERE ') . 'created_at >= ?';
                $params[] = $d->format('Y-m-d') . ' 00:00:00';
            }
            $per = max(1, min(100, (int)($_GET['per_page'] ?? 25)));
            $page = max(1, (int)($_GET['page'] ?? 1));
            $sort = (string)($_GET['sort'] ?? 'id');
            $sort = ($sort === 'id' || $sort === 'created_at' || (isset($mod['fields'][$sort]) && empty($mod['fields'][$sort]['encrypt']) && can_field($mod['fields'][$sort]))) ? $sort : 'id';
            $dir = strtolower((string)($_GET['dir'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
            $total = (int)val("SELECT COUNT(*) FROM `{$mod['table']}`$where", $params);
            $list = rows("SELECT * FROM `{$mod['table']}`$where ORDER BY `$sort` $dir, id $dir LIMIT $per OFFSET " . (($page - 1) * $per), $params);
            json_out(['data' => array_map(static fn($r) => api_record($mkey, $r), $list),
                'meta' => ['page' => $page, 'per_page' => $per, 'total' => $total, 'pages' => (int)ceil($total / $per)]]);

        case 'POST':
            if ($id) api_error(405, 'method_not_allowed', 'POST to /' . $mkey . ' to create. Use PATCH to update.');
            if (!can($mkey, 'create')) api_error(403, 'forbidden', 'Your role cannot create ' . strtolower($mod['title']) . '.');
            $b = api_body();
            $items = !empty($mod['items']) && isset($b['items']) ? ['rows' => (array)$b['items'], 'discount' => $b['discount'] ?? 0] : null;
            $res = record_save($mkey, 0, $b, $items);
            if ($res['errors']) api_error(422, 'validation_failed', 'The record was not saved.', $res['errors']);
            $saved = row("SELECT * FROM `{$mod['table']}` WHERE id = ?", [$res['id']]);
            json_out(['data' => api_record_full($mkey, $saved)], 201, ['Location' => base_url() . '/api.php/v1/' . $mkey . '/' . $res['id']]);

        case 'PATCH':
        case 'PUT':
            if (!$id) api_error(405, 'method_not_allowed', 'Use /' . $mkey . '/{id}.');
            if (!can($mkey, 'edit')) api_error(403, 'forbidden', 'Your role cannot edit ' . strtolower($mod['title']) . '.');
            if (!record_visible($mkey, $id)) api_error(404, 'not_found', 'Record not found.');
            $b = api_body();
            $items = !empty($mod['items']) && isset($b['items']) ? ['rows' => (array)$b['items'], 'discount' => $b['discount'] ?? 0] : null;
            $res = record_save($mkey, $id, $b, $items, $method === 'PATCH');
            if ($res['notfound']) api_error(409, 'not_editable', 'This record cannot be edited.');
            if ($res['errors']) api_error(422, 'validation_failed', 'The record was not saved.', $res['errors']);
            $saved = row("SELECT * FROM `{$mod['table']}` WHERE id = ?", [$id]);
            json_out(['data' => api_record_full($mkey, $saved)]);

        case 'DELETE':
            if (!$id) api_error(405, 'method_not_allowed', 'Use /' . $mkey . '/{id}.');
            if (!can($mkey, 'delete')) api_error(403, 'forbidden', 'Your role cannot delete ' . strtolower($mod['title']) . '.');
            $err = record_delete($mkey, $id);
            if ($err === 'Record not found.') api_error(404, 'not_found', $err);
            if ($err !== null) api_error(409, 'conflict', $err);
            json_out(null, 204);
    }
    api_error(405, 'method_not_allowed', 'Unsupported method.');
} catch (Throwable $ex) {
    error_log('SolarCRM API error: ' . $ex->getMessage());
    api_error(500, 'server_error', 'Something went wrong. The error has been logged.');
}
