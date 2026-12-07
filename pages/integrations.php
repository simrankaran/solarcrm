<?php
/* API keys, webhooks, website lead forms and the API reference. */
$tab = in_array($_GET['tab'] ?? '', ['keys', 'webhooks', 'forms', 'docs'], true) ? $_GET['tab'] : 'keys';
$users = fk_options(['users', 'name']);
$apiBase = base_url() . '/api.php/v1';
$newKey = null;
$errors = [];

if ($isPost) {
    $do = (string)($_POST['do'] ?? '');
    switch ($do) {
        /* ---------- API keys ---------- */
        case 'key_create':
            $tab = 'keys';
            $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120);
            $forUser = (int)($_POST['user_id'] ?? 0);
            if (!is_admin()) $forUser = (int)uid(); // only administrators may create keys that act as someone else
            $scope = ($_POST['scope'] ?? '') === 'write' ? 'write' : 'read';
            $u = row('SELECT id, is_active FROM users WHERE id = ?', [$forUser]);
            if ($name === '') $errors[] = 'Give the key a name, e.g. "Website" or "Accounting sync".';
            if (!$u || !(int)$u['is_active']) $errors[] = 'Choose an active user for the key to act as.';
            if (!$errors) {
                $newKey = api_key_create($forUser, $name, $scope);
                audit('Created API key', 'User', $forUser, $name . ' (' . $scope . ', ' . substr($newKey, 0, 11) . '…)', null, 'integration');
            }
            break;
        case 'key_revoke':
            $tab = 'keys';
            $k = prow('SELECT * FROM api_keys WHERE id = ? AND tenant_id = ?', [(int)($_POST['id'] ?? 0), tid()]);
            if ($k && !$k['revoked_at'] && (is_admin() || (int)$k['user_id'] === uid())) {
                pq('UPDATE api_keys SET revoked_at = NOW() WHERE id = ?', [$k['id']]);
                audit('Revoked API key', 'User', (int)$k['user_id'], $k['name'] . ' (sc_' . $k['prefix'] . '…)', null, 'integration');
                flash('API key revoked. Requests using it now fail.');
            }
            redirect(url('integrations', ['tab' => 'keys']));
            break;

        /* ---------- Webhooks ---------- */
        case 'hook_save':
            $hid = (int)($_POST['id'] ?? 0);
            $old = $hid ? row('SELECT * FROM webhooks WHERE id = ?', [$hid]) : null;
            $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120);
            $hookUrl = trim((string)($_POST['url'] ?? ''));
            $events = array_values(array_intersect((array)($_POST['events'] ?? []), array_merge(['*'], webhook_events())));
            if ($name === '') $errors[] = 'Give the webhook a name.';
            if (!url_is_public($hookUrl)) $errors[] = 'The URL must be a public http or https address.';
            if (!$events) $errors[] = 'Choose at least one event.';
            if (!$errors) {
                $active = !empty($_POST['is_active']) ? 1 : 0;
                if ($old) {
                    q('UPDATE webhooks SET name = ?, url = ?, events = ?, is_active = ? WHERE id = ?', [$name, $hookUrl, json_encode($events), $active, $hid]);
                } else {
                    q('INSERT INTO webhooks (name, url, events, secret, is_active, created_by) VALUES (?, ?, ?, ?, ?, ?)',
                        [$name, $hookUrl, json_encode($events), enc('whsec_' . bin2hex(random_bytes(24))), $active, uid()]);
                    $hid = (int)db()->lastInsertId();
                }
                audit(($old ? 'Updated' : 'Created') . ' webhook', 'Webhook', $hid, $name, [
                    'URL' => [$old['url'] ?? '', $hookUrl], 'Events' => [$old['events'] ?? '', json_encode($events)], 'Active' => [$old ? ((int)$old['is_active'] ? 'Yes' : 'No') : '', $active ? 'Yes' : 'No'],
                ], 'integration');
                flash('Webhook saved.');
                redirect(url('integrations', ['tab' => 'webhooks', 'hook' => $hid]));
            }
            $tab = 'webhooks';
            break;
        case 'hook_delete':
            $h = row('SELECT * FROM webhooks WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
            if ($h) {
                q('DELETE FROM webhooks WHERE id = ?', [$h['id']]);
                q('DELETE FROM webhook_deliveries WHERE webhook_id = ?', [$h['id']]);
                audit('Deleted webhook', 'Webhook', (int)$h['id'], $h['name'] . ' (' . $h['url'] . ')', null, 'integration');
                flash('Webhook deleted.');
            }
            redirect(url('integrations', ['tab' => 'webhooks']));
            break;
        case 'hook_secret':
            $h = row('SELECT * FROM webhooks WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
            if ($h) {
                q('UPDATE webhooks SET secret = ? WHERE id = ?', [enc('whsec_' . bin2hex(random_bytes(24))), $h['id']]);
                audit('Rotated webhook signing secret', 'Webhook', (int)$h['id'], $h['name'], null, 'integration');
                flash('New signing secret created. Update it in the receiving system.');
            }
            redirect(url('integrations', ['tab' => 'webhooks', 'hook' => $h['id'] ?? 0]));
            break;
        case 'hook_test':
            $h = row('SELECT * FROM webhooks WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
            if ($h) {
                $err = null;
                $ok = webhook_deliver(['webhook_id' => (int)$h['id'], 'event' => 'ping', 'payload' => [
                    'id' => bin2hex(random_bytes(8)), 'event' => 'ping', 'occurred_at' => date('c'), 'workspace' => tenant()['slug'],
                    'data' => ['message' => 'Test delivery from SolarCRM'],
                ]], 1, $err);
                audit('Sent test webhook', 'Webhook', (int)$h['id'], $h['name'] . ($ok ? ' (delivered)' : ' (failed: ' . $err . ')'), null, 'integration');
                flash($ok ? 'Test delivered successfully.' : 'Test failed: ' . $err, $ok ? 'success' : 'error');
            }
            redirect(url('integrations', ['tab' => 'webhooks', 'hook' => $h['id'] ?? 0]));
            break;

        /* ---------- Web forms ---------- */
        case 'form_save':
            $tab = 'forms';
            $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120);
            $source = (string)($_POST['source'] ?? 'Website');
            $assign = (int)($_POST['assign_to'] ?? 0);
            $redirectUrl = trim((string)($_POST['redirect_url'] ?? ''));
            if ($name === '') $errors[] = 'Give the form a name.';
            if (!in_array($source, modules()['leads']['fields']['source']['opts'], true)) $source = 'Website';
            if ($redirectUrl !== '' && !preg_match('#^https?://#i', $redirectUrl)) $errors[] = 'The thank-you page must start with http:// or https://';
            if ($assign && !isset($users[$assign])) $assign = 0;
            if (!$errors) {
                q('INSERT INTO web_forms (name, form_key, source, assign_to, redirect_url, created_by) VALUES (?, ?, ?, ?, ?, ?)',
                    [$name, bin2hex(random_bytes(16)), $source, $assign ?: null, $redirectUrl ?: null, uid()]);
                audit('Created website form', 'Web form', (int)db()->lastInsertId(), $name, null, 'integration');
                flash('Form created. Copy the embed code below onto your website.');
                redirect(url('integrations', ['tab' => 'forms']));
            }
            break;
        case 'form_toggle':
        case 'form_delete':
            $wf = row('SELECT * FROM web_forms WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
            if ($wf && $do === 'form_delete') {
                q('DELETE FROM web_forms WHERE id = ?', [$wf['id']]);
                audit('Deleted website form', 'Web form', (int)$wf['id'], $wf['name'], null, 'integration');
                flash('Form deleted. Submissions to it are now rejected.');
            } elseif ($wf) {
                q('UPDATE web_forms SET is_active = 1 - is_active WHERE id = ?', [$wf['id']]);
                audit(((int)$wf['is_active'] ? 'Paused' : 'Resumed') . ' website form', 'Web form', (int)$wf['id'], $wf['name'], null, 'integration');
            }
            redirect(url('integrations', ['tab' => 'forms']));
            break;
    }
}

layout_header('API & Integrations', 'integrations');
$tabs = ['keys' => 'API keys', 'webhooks' => 'Webhooks', 'forms' => 'Website forms', 'docs' => 'API reference'];
?>
<div class="page-head">
    <div><h1>API &amp; Integrations</h1><p class="muted">Connect your website, accounting software, dialers and other tools to <?= e(setting('company_name', APP_NAME)) ?>.</p></div>
</div>
<div class="tabs">
    <?php foreach ($tabs as $tk => $tl): ?><a class="<?= $tab === $tk ? 'active' : '' ?>" href="<?= e(url('integrations', ['tab' => $tk])) ?>"><?= e($tl) ?></a><?php endforeach; ?>
</div>
<?php if ($errors): ?><div class="alert alert-error"><ul><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<?php if ($tab === 'keys'):
    $keys = prows('SELECT * FROM api_keys WHERE tenant_id = ? ORDER BY revoked_at IS NULL DESC, id DESC', [tid()]); ?>
    <?php if ($newKey): ?>
        <div class="card key-reveal">
            <h3 class="card-title">Copy your new API key now</h3>
            <p>For security only a fingerprint is stored. This is the only time the full key is shown.</p>
            <code class="secret" id="new-key"><?= e($newKey) ?></code>
            <p><button type="button" class="btn btn-sm" data-copy="new-key">Copy</button></p>
        </div>
    <?php endif; ?>
    <div class="grid-2">
        <div class="card">
            <h3 class="card-title">Keys</h3>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Name</th><th>Acts as</th><th>Access</th><th>Last used</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($keys as $k): ?>
                    <tr class="<?= $k['revoked_at'] ? 'dim' : '' ?>">
                        <td><b><?= e($k['name']) ?></b><small class="muted block"><code>sc_<?= e($k['prefix']) ?>_…</code></small></td>
                        <td><?= e($users[(int)$k['user_id']] ?? '#' . $k['user_id']) ?></td>
                        <td><?= badge($k['scope'] === 'write' ? 'Read & write' : 'Read only') ?></td>
                        <td><?= $k['last_used_at'] ? e(fdatetime($k['last_used_at'])) . '<small class="muted block">' . e($k['last_ip']) . '</small>' : '<span class="muted">never</span>' ?></td>
                        <td class="row-actions"><?php if ($k['revoked_at']): ?><?= badge('Revoked') ?><?php elseif (is_admin() || (int)$k['user_id'] === uid()): ?><?= post_button(url('integrations', ['tab' => 'keys']), 'Revoke', 'link', 'Revoke this key? Anything using it stops working immediately.', ['do' => 'key_revoke', 'id' => $k['id']]) ?><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$keys): ?><tr><td colspan="5" class="muted">No API keys yet.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
        <form class="card form-card" method="post" action="<?= e(url('integrations', ['tab' => 'keys'])) ?>">
            <?= csrf_field() ?><input type="hidden" name="do" value="key_create">
            <h3 class="card-title">Create an API key</h3>
            <div class="field"><label for="k_name">Name</label><input id="k_name" name="name" required maxlength="120" placeholder="e.g. Website, Tally sync, Dialer"></div>
            <div class="field"><label for="k_user">Acts as user</label>
                <select id="k_user" name="user_id" <?= is_admin() ? '' : 'disabled' ?>>
                    <?php foreach ($users as $uk => $un): ?><option value="<?= $uk ?>" <?= $uk === uid() ? 'selected' : '' ?>><?= e($un) ?></option><?php endforeach; ?>
                </select>
                <small>The key can do exactly what this user's role allows, with the same data access. Tip: create a dedicated user with a limited role for each integration.</small>
            </div>
            <div class="field"><label for="k_scope">Access</label>
                <select id="k_scope" name="scope"><option value="read">Read only</option><option value="write">Read &amp; write</option></select>
            </div>
            <button class="btn btn-primary" type="submit">Create key</button>
            <p class="muted small">Limit: <?= (int)API_RATE_PER_MIN ?> requests per minute per key. Every write made through the API is recorded in the audit log.</p>
        </form>
    </div>

<?php elseif ($tab === 'webhooks'):
    $hooks = rows('SELECT * FROM webhooks ORDER BY id DESC');
    $hookId = (int)($_GET['hook'] ?? ($_POST['id'] ?? 0));
    $hook = $hookId ? row('SELECT * FROM webhooks WHERE id = ?', [$hookId]) : null;
    $sel = $hook ? (json_decode((string)$hook['events'], true) ?: []) : ($_POST['events'] ?? ['lead.created']);
    $byModule = [];
    foreach (webhook_events() as $ev) $byModule[strtok($ev, '.')][] = $ev; ?>
    <div class="card">
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Name</th><th>URL</th><th>Events</th><th>Last delivery</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($hooks as $h): $evs = json_decode((string)$h['events'], true) ?: []; ?>
                <tr>
                    <td><a class="strong" href="<?= e(url('integrations', ['tab' => 'webhooks', 'hook' => $h['id']])) ?>"><?= e($h['name']) ?></a></td>
                    <td class="wrap"><small><?= e($h['url']) ?></small></td>
                    <td><?= in_array('*', $evs, true) ? 'All events' : count($evs) . ' event' . (count($evs) === 1 ? '' : 's') ?></td>
                    <td><?= $h['last_delivery_at'] ? e(fdatetime($h['last_delivery_at'])) . ' · HTTP ' . (int)$h['last_status'] : '<span class="muted">never</span>' ?></td>
                    <td><?= badge((int)$h['is_active'] ? 'Active' : 'Off') ?></td>
                    <td class="row-actions"><a href="<?= e(url('integrations', ['tab' => 'webhooks', 'hook' => $h['id']])) ?>">Edit</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$hooks): ?><tr><td colspan="6" class="muted">No webhooks yet. A webhook tells another system the moment something happens here, e.g. a new lead or a paid invoice.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div>
    <div class="grid-2">
        <form class="card form-card" method="post" action="<?= e(url('integrations', ['tab' => 'webhooks'])) ?>">
            <?= csrf_field() ?><input type="hidden" name="do" value="hook_save"><input type="hidden" name="id" value="<?= (int)($hook['id'] ?? 0) ?>">
            <h3 class="card-title"><?= $hook ? 'Edit webhook' : 'New webhook' ?></h3>
            <div class="field"><label for="h_name">Name</label><input id="h_name" name="name" value="<?= e($hook['name'] ?? ($_POST['name'] ?? '')) ?>" required maxlength="120"></div>
            <div class="field"><label for="h_url">Endpoint URL</label><input id="h_url" name="url" type="url" value="<?= e($hook['url'] ?? ($_POST['url'] ?? '')) ?>" required placeholder="https://example.com/solarcrm-webhook"></div>
            <div class="field"><label>Events</label>
                <label class="check"><input type="checkbox" name="events[]" value="*" <?= in_array('*', $sel, true) ? 'checked' : '' ?>> All events</label>
                <div class="event-grid">
                    <?php foreach ($byModule as $group => $evs): ?>
                        <div><b><?= e(str_replace('_', ' ', $group)) ?></b>
                            <?php foreach ($evs as $ev): ?><label class="check"><input type="checkbox" name="events[]" value="<?= e($ev) ?>" <?= in_array($ev, $sel, true) ? 'checked' : '' ?>> <?= e(substr($ev, strpos($ev, '.') + 1)) ?></label><?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <label class="check"><input type="checkbox" name="is_active" value="1" <?= !$hook || (int)$hook['is_active'] ? 'checked' : '' ?>> Active</label>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save webhook</button>
                <?php if ($hook): ?><a class="btn btn-ghost" href="<?= e(url('integrations', ['tab' => 'webhooks'])) ?>">New webhook</a><?php endif; ?>
            </div>
        </form>
        <?php if ($hook): $deliveries = rows('SELECT * FROM webhook_deliveries WHERE webhook_id = ? ORDER BY id DESC LIMIT 25', [$hook['id']]); ?>
            <div class="card">
                <h3 class="card-title">Signing secret</h3>
                <code class="secret" id="hook-secret"><?= e(dec($hook['secret'])) ?></code>
                <p class="actions"><button type="button" class="btn btn-sm" data-copy="hook-secret">Copy</button>
                    <?= post_button(url('integrations', ['tab' => 'webhooks']), 'Rotate secret', 'btn btn-sm', 'Create a new secret? The receiver must be updated.', ['do' => 'hook_secret', 'id' => $hook['id']]) ?>
                    <?= post_button(url('integrations', ['tab' => 'webhooks']), 'Send test', 'btn btn-sm', '', ['do' => 'hook_test', 'id' => $hook['id']]) ?>
                    <?= post_button(url('integrations', ['tab' => 'webhooks']), 'Delete', 'btn btn-sm btn-danger', 'Delete this webhook?', ['do' => 'hook_delete', 'id' => $hook['id']]) ?></p>
                <p class="muted small">Each call carries <code>X-SolarCRM-Signature: t=&lt;timestamp&gt;,v1=&lt;hex&gt;</code>, where v1 is HMAC-SHA256 of <code>timestamp + "." + body</code> with this secret. Failed calls are retried 4 times (2, 4, 8 and 16 minutes).</p>
                <h3 class="card-title">Recent deliveries</h3>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>When</th><th>Event</th><th>Result</th><th class="num">Time</th></tr></thead>
                    <tbody>
                    <?php foreach ($deliveries as $d): ?>
                        <tr><td><?= e(fdatetime($d['created_at'])) ?></td><td><?= e($d['event']) ?><?= (int)$d['attempt'] > 1 ? ' <small class="muted">try ' . (int)$d['attempt'] . '</small>' : '' ?></td>
                            <td><?= badge((int)$d['success'] ? 'Delivered' : 'Failed') ?> <small class="muted"><?= $d['status_code'] ? 'HTTP ' . (int)$d['status_code'] : e(mb_substr((string)$d['response'], 0, 60)) ?></small></td>
                            <td class="num"><?= (int)$d['duration_ms'] ?> ms</td></tr>
                    <?php endforeach; ?>
                    <?php if (!$deliveries): ?><tr><td colspan="4" class="muted">No deliveries yet.</td></tr><?php endif; ?>
                    </tbody>
                </table></div>
            </div>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'forms'):
    $forms = rows('SELECT * FROM web_forms ORDER BY id DESC'); ?>
    <div class="grid-2">
        <div>
            <?php foreach ($forms as $wf):
                $action = base_url() . '/webform.php?w=' . urlencode(tenant()['slug']) . '&f=' . $wf['form_key'];
                $embed = '<form method="post" action="' . $action . '">' . "\n"
                    . '  <input name="name" placeholder="Your name" required>' . "\n"
                    . '  <input name="phone" placeholder="Phone" required>' . "\n"
                    . '  <input name="email" type="email" placeholder="Email">' . "\n"
                    . '  <input name="city" placeholder="City">' . "\n"
                    . '  <input name="monthly_bill" type="number" placeholder="Average monthly electricity bill">' . "\n"
                    . '  <textarea name="message" placeholder="Anything else?"></textarea>' . "\n"
                    . '  <input name="website" style="display:none" tabindex="-1" autocomplete="off">' . "\n"
                    . '  <button type="submit">Get a free solar quote</button>' . "\n"
                    . '</form>'; ?>
                <div class="card">
                    <div class="card-head">
                        <h3 class="card-title"><?= e($wf['name']) ?> <?= badge((int)$wf['is_active'] ? 'Active' : 'Off') ?></h3>
                        <span class="actions">
                            <?= post_button(url('integrations', ['tab' => 'forms']), (int)$wf['is_active'] ? 'Pause' : 'Resume', 'btn btn-sm', '', ['do' => 'form_toggle', 'id' => $wf['id']]) ?>
                            <?= post_button(url('integrations', ['tab' => 'forms']), 'Delete', 'btn btn-sm btn-danger', 'Delete this form?', ['do' => 'form_delete', 'id' => $wf['id']]) ?>
                        </span>
                    </div>
                    <p class="muted small">Source: <?= e($wf['source']) ?> · Assigned to: <?= e($users[(int)$wf['assign_to']] ?? 'automations / unassigned') ?> · <?= (int)$wf['submissions'] ?> submissions<?= $wf['last_submission_at'] ? ', last ' . e(fdatetime($wf['last_submission_at'])) : '' ?></p>
                    <label class="small muted" for="embed-<?= (int)$wf['id'] ?>">Embed code: paste into your website's HTML</label>
                    <textarea class="code" id="embed-<?= (int)$wf['id'] ?>" rows="10" readonly><?= e($embed) ?></textarea>
                    <p><button type="button" class="btn btn-sm" data-copy="embed-<?= (int)$wf['id'] ?>">Copy code</button></p>
                </div>
            <?php endforeach; ?>
            <?php if (!$forms): ?><div class="card muted">No website forms yet. A form puts enquiries from your website straight into Leads, where your automations pick them up.</div><?php endif; ?>
        </div>
        <form class="card form-card" method="post" action="<?= e(url('integrations', ['tab' => 'forms'])) ?>">
            <?= csrf_field() ?><input type="hidden" name="do" value="form_save">
            <h3 class="card-title">New website form</h3>
            <div class="field"><label for="w_name">Name</label><input id="w_name" name="name" required maxlength="120" placeholder="e.g. Homepage quote form"></div>
            <div class="field"><label for="w_source">Lead source</label><select id="w_source" name="source"><?php foreach (modules()['leads']['fields']['source']['opts'] as $s): ?><option <?= $s === 'Website' ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="w_assign">Assign new leads to</label><select id="w_assign" name="assign_to"><option value="">Nobody (let automations assign)</option><?php foreach ($users as $uk => $un): ?><option value="<?= $uk ?>"><?= e($un) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="w_redirect">Thank-you page (optional)</label><input id="w_redirect" name="redirect_url" type="url" placeholder="https://yoursite.com/thank-you"></div>
            <button class="btn btn-primary" type="submit">Create form</button>
            <p class="muted small">Spam protection: a hidden honeypot field and a limit of 10 submissions per hour per visitor.</p>
        </form>
    </div>

<?php else: ?>
    <div class="card docs">
        <h3 class="card-title">Getting started</h3>
        <p>Base URL: <code><?= e($apiBase) ?></code></p>
        <p>Authenticate every request with an API key (tab "API keys"): <code>Authorization: Bearer sc_xxxxxxxx_…</code> (or the header <code>X-Api-Key</code>). Requests and responses are JSON. A key acts as its user: the same role permissions, field permissions and data access apply. Read-only keys can only use GET.</p>
        <pre><code>curl <?= e($apiBase) ?>/leads?per_page=10 \
  -H "Authorization: Bearer sc_your_key"

curl -X POST <?= e($apiBase) ?>/leads \
  -H "Authorization: Bearer sc_your_key" -H "Content-Type: application/json" \
  -d '{"name":"Asha Verma","phone":"9876500000","source":"Website","status":"New","monthly_bill":4500}'</code></pre>
        <h3 class="card-title">Endpoints</h3>
        <table class="table">
            <thead><tr><th>Method</th><th>Path</th><th>Does</th></tr></thead>
            <tbody>
                <tr><td>GET</td><td><code>/me</code></td><td>The key's user, role and permissions</td></tr>
                <tr><td>GET</td><td><code>/modules</code></td><td>Every module you can access, with its fields, types and allowed values</td></tr>
                <tr><td>GET</td><td><code>/{module}</code></td><td>List. Query: <code>q</code> (search), <code>filter[field]=value</code>, <code>view</code>, <code>sort</code>, <code>dir</code>=asc|desc, <code>page</code>, <code>per_page</code> (max 100), <code>created_since</code>=YYYY-MM-DD</td></tr>
                <tr><td>GET</td><td><code>/{module}/{id}</code></td><td>One record (quotations and invoices include <code>items</code>)</td></tr>
                <tr><td>POST</td><td><code>/{module}</code></td><td>Create. Quotations and invoices take <code>items</code> [{product_id, description, qty, unit, unit_price, tax_rate}] and <code>discount</code></td></tr>
                <tr><td>PATCH</td><td><code>/{module}/{id}</code></td><td>Update only the fields you send</td></tr>
                <tr><td>PUT</td><td><code>/{module}/{id}</code></td><td>Replace all editable fields</td></tr>
                <tr><td>DELETE</td><td><code>/{module}/{id}</code></td><td>Delete (needs delete permission)</td></tr>
                <tr><td>GET / POST</td><td><code>/{module}/{id}/notes</code></td><td>Timeline entries. POST {"body": "...", "type": "Call"}</td></tr>
            </tbody>
        </table>
        <p>Errors: <code>{"error": {"code": "validation_failed", "message": "...", "details": [...]}}</code> with status 400, 401, 403, 404, 409, 422 or 429. Rate limit: <?= (int)API_RATE_PER_MIN ?> requests per minute per key (headers <code>X-RateLimit-Limit</code>, <code>X-RateLimit-Remaining</code>).</p>
        <h3 class="card-title">Modules and fields</h3>
        <?php foreach (modules() as $mk => $m): if (!can($mk)) continue; ?>
            <details><summary><code>/<?= e($mk) ?></code> · <?= e($m['title']) ?></summary>
                <table class="table">
                    <thead><tr><th>Field</th><th>Type</th><th>Notes</th></tr></thead>
                    <tbody>
                    <?php foreach ($m['fields'] as $fk => $f): if ($f['type'] === 'password' && $mk !== 'users') continue; ?>
                        <tr><td><code><?= e($fk) ?></code></td><td><?= e($f['type'] === 'fk' ? 'id of ' . $f['fk'][2] : $f['type']) ?></td>
                            <td class="wrap"><small><?= !empty($f['req']) ? '<b>required</b> · ' : '' ?><?= !empty($f['hide']) ? 'read-only · ' : '' ?><?= !empty($f['encrypt']) ? 'stored encrypted · ' : '' ?><?= !empty($f['perm']) ? 'needs "' . e(SPECIAL_PERMS[$f['perm']] ?? $f['perm']) . '" permission · ' : '' ?><?= isset($f['opts']) ? 'one of: ' . e(implode(', ', $f['opts'])) : '' ?></small></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </details>
        <?php endforeach; ?>
        <h3 class="card-title">Webhook events</h3>
        <p><?= e(implode(', ', webhook_events())) ?></p>
        <p>Payload: <code>{"id", "event", "occurred_at", "workspace", "data": {record}, "changes": {"Field": ["old", "new"]}}</code>. Verify the signature before trusting a call, for example in PHP:</p>
        <pre><code>[$t, $v1] = sscanf($_SERVER['HTTP_X_SOLARCRM_SIGNATURE'], 't=%d,v1=%s');
$ok = hash_equals(hash_hmac('sha256', $t . '.' . file_get_contents('php://input'), $secret), $v1)
      &amp;&amp; abs(time() - $t) &lt; 300;</code></pre>
    </div>
<?php endif; ?>
<?php layout_footer(); ?>
