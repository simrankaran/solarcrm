<?php
/* Workspace settings. Secret values (SMTP password, bank details) are stored encrypted. */
$fields = [
    'Company' => [
        'company_name' => ['Company name', 'text'],
        'company_phone' => ['Phone', 'text'],
        'company_email' => ['Email', 'text'],
        'company_website' => ['Website', 'text'],
        'company_tax_no' => ['GSTIN / Tax registration number', 'text'],
        'company_address' => ['Address (printed on quotations and invoices)', 'textarea'],
        'bank_details' => ['Bank details (printed on invoices, stored encrypted)', 'textarea', 'encrypt'],
    ],
    'Money and tax' => [
        'currency' => ['Currency symbol', 'text'],
        'default_tax_rate' => ['Default tax rate (%)', 'number'],
    ],
    'Email (SMTP)' => [
        'smtp_host' => ['SMTP server', 'text', null, 'e.g. smtp.gmail.com or your provider. Enter "log" to write emails to a file instead of sending (testing).'],
        'smtp_port' => ['Port', 'number', null, '587 for STARTTLS, 465 for SSL.'],
        'smtp_secure' => ['Security', 'select', null, '', ['tls' => 'STARTTLS (port 587)', 'ssl' => 'SSL / TLS (port 465)', 'none' => 'None (not recommended)']],
        'smtp_user' => ['User name', 'text'],
        'smtp_pass' => ['Password', 'password', 'encrypt', 'Stored encrypted. Leave empty to keep the current password.'],
        'smtp_from_email' => ['From address', 'text'],
        'smtp_from_name' => ['From name', 'text'],
    ],
    'AI' => [
        'ai_enabled' => ['AI features', 'select', null, 'Lead scores, risks, recommendations, data quality, forecasts and (with a key) the Claude assistant. Which roles get them is set under Roles & Permissions.', ['1' => 'On', '0' => 'Off']],
        'ai_api_key' => ['Claude API key', 'password', 'encrypt', 'From console.anthropic.com → API keys. Stored encrypted. Leave empty to keep the current key. Without a key, only the built-in insights work.'],
        'ai_model' => ['Claude model', 'select', null, '', AI_MODELS],
        'ai_documents' => ['Let the AI read uploaded documents', 'select', null, 'When on, "AI check" sends the selected file to Claude to extract and check its details.', ['1' => 'Yes', '0' => 'No']],
        'ai_daily_limit' => ['AI requests per person per day', 'number', null, '0 = no limit.'],
        'ai_monthly_tokens' => ['Monthly token allowance for the workspace', 'number', null, '0 = no limit. Requests stop when it is used up.'],
    ],
    'Solar calculator defaults' => [
        'tariff_per_unit' => ['Electricity tariff per kWh', 'number'],
        'units_per_kw_day' => ['Generation per kW per day (kWh)', 'number'],
        'cost_per_kw' => ['Installed cost per kW', 'number'],
        'sqft_per_kw' => ['Roof area per kW (sq ft)', 'number'],
        'panel_watt' => ['Standard panel wattage (W)', 'number'],
    ],
    'Document text' => [
        'quote_terms' => ['Default quotation terms and conditions', 'textarea'],
        'invoice_terms' => ['Default invoice terms', 'textarea'],
    ],
];
$probs = json_decode(setting('stage_probabilities', '{}'), true) ?: [];

if ($isPost && ($_POST['do'] ?? '') === 'test_email') {
    $to = (string)(user()['email'] ?? '');
    $err = null;
    $ok = smtp_send($to, 'Test email from ' . setting('company_name', APP_NAME), "This is a test email from SolarCRM.\n\nIf you can read this, email sending is set up correctly.", $err);
    audit('Sent test email', null, null, $to . ($ok ? ' (delivered to server)' : ' (failed: ' . $err . ')'), null, 'system');
    flash($ok ? 'Test email sent to ' . $to . '.' : 'Test email failed: ' . $err, $ok ? 'success' : 'error');
    redirect(url('settings') . '#email');
}
if ($isPost && ($_POST['do'] ?? '') === 'test_ai') {
    if (($why = ai_unavailable_reason()) !== null) {
        flash($why, 'error');
    } else {
        session_write_close();
        $res = ai_test_connection();
        @session_start();
        flash($res['ok'] ? 'Connected to Claude (' . ai_model() . '). AI features are ready.' : 'AI connection failed: ' . $res['error'], $res['ok'] ? 'success' : 'error');
    }
    redirect(url('settings') . '#ai');
}
if ($isPost) {
    $changes = [];
    foreach ($fields as $group) {
        foreach ($group as $key => $def) {
            $v = trim((string)($_POST[$key] ?? ''));
            $type = $def[1];
            $secret = ($def[2] ?? null) === 'encrypt';
            if ($type === 'number' && $v !== '' && !is_numeric($v)) continue;
            if ($type === 'select' && !isset($def[4][$v])) continue;
            if ($type === 'password' && $v === '') continue; // keep current password
            $v = mb_substr($v, 0, $type === 'textarea' ? 5000 : 250);
            $old = setting($key);
            if ($old === $v) continue;
            setting_set($key, $v, $secret);
            $changes[$def[0]] = $secret ? ['(hidden)', '(changed)'] : [$old, $v];
        }
    }
    $newProbs = [];
    foreach (LEAD_STATUSES as $stage) {
        $p = $_POST['prob'][$stage] ?? ($probs[$stage] ?? 0);
        $newProbs[$stage] = max(0, min(100, (int)$p));
    }
    if ($newProbs !== $probs) {
        setting_set('stage_probabilities', json_encode($newProbs));
        $changes['Stage probabilities'] = [json_encode($probs), json_encode($newProbs)];
    }
    if ($changes) audit('Updated settings', null, null, count($changes) . ' setting(s)', $changes, 'system');
    flash('Settings saved.');
    redirect(url('settings'));
}
layout_header('Settings', 'settings');
?>
<div class="page-head">
    <div><h1>Settings</h1><p class="muted">Company profile, tax, email, pipeline forecasting, calculator assumptions and document templates.</p></div>
    <div class="actions">
        <?php if (can('users')): ?><a class="btn" href="<?= e(url('users')) ?>">Manage users</a><?php endif; ?>
        <?php if (can('backups')): ?><a class="btn" href="<?= e(url('backups')) ?>">Backup &amp; restore</a><?php endif; ?>
    </div>
</div>
<form method="post" action="<?= e(url('settings')) ?>" class="card form-card" autocomplete="off">
    <?= csrf_field() ?>
    <?php foreach ($fields as $group => $items): ?>
        <h3 class="section-title" <?= $group === 'Email (SMTP)' ? 'id="email"' : ($group === 'AI' ? 'id="ai"' : '') ?>><?= e($group) ?></h3>
        <?php if ($group === 'AI'): ?>
            <p class="muted">The AI is read-only: it can analyse, explain, summarise and suggest, but never creates, changes, deletes, approves or sends anything. It sees only what the signed-in person's role allows, and encrypted fields are never sent to it.
                Every AI request is recorded in the Audit Log and the <a href="<?= e(url('ai', ['tab' => 'activity'])) ?>">AI activity log</a>.
                <?= AI_API_KEY !== '' && setting('ai_api_key') === '' ? ' A platform-wide key is configured, so this workspace can use AI without its own key.' : '' ?></p>
        <?php endif; ?>
        <div class="form-grid">
            <?php foreach ($items as $key => $def):
                $v = $def[1] === 'password' ? '' : setting($key); ?>
                <div class="field<?= $def[1] === 'textarea' ? ' full' : '' ?>">
                    <label for="s_<?= e($key) ?>"><?= e($def[0]) ?><?= ($def[2] ?? null) === 'encrypt' ? ' <span class="lock" title="Stored encrypted">' . icon('lock') . '</span>' : '' ?></label>
                    <?php if ($def[1] === 'textarea'): ?>
                        <textarea id="s_<?= e($key) ?>" name="<?= e($key) ?>" rows="4"><?= e($v) ?></textarea>
                    <?php elseif ($def[1] === 'select'): ?>
                        <select id="s_<?= e($key) ?>" name="<?= e($key) ?>">
                            <?php foreach ($def[4] as $ov => $ol): ?><option value="<?= e($ov) ?>" <?= $v === (string)$ov ? 'selected' : '' ?>><?= e($ol) ?></option><?php endforeach; ?>
                        </select>
                    <?php elseif ($def[1] === 'password'): ?>
                        <input type="password" id="s_<?= e($key) ?>" name="<?= e($key) ?>" value="" autocomplete="new-password" placeholder="<?= setting($key) !== '' ? '•••••••• (saved)' : '' ?>">
                    <?php else: ?>
                        <input type="<?= $def[1] === 'number' ? 'number' : 'text' ?>" step="any" id="s_<?= e($key) ?>" name="<?= e($key) ?>" value="<?= e($v) ?>">
                    <?php endif; ?>
                    <?php if (!empty($def[3])): ?><small><?= e($def[3]) ?></small><?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <?php if ($group === 'Email (SMTP)'): ?>
            <p class="muted">Used by automations (reminders, follow-ups) and test emails. Emails are queued and sent in the background, with automatic retries.</p>
        <?php endif; ?>
    <?php endforeach; ?>

    <h3 class="section-title">Sales forecast: win probability by stage (%)</h3>
    <p class="muted">The weighted forecast multiplies each open lead's value by the probability of its stage.</p>
    <div class="form-grid prob-grid">
        <?php foreach (LEAD_STATUSES as $stage): ?>
            <div class="field"><label for="p_<?= e(md5($stage)) ?>"><?= e($stage) ?></label><input type="number" min="0" max="100" id="p_<?= e(md5($stage)) ?>" name="prob[<?= e($stage) ?>]" value="<?= (int)($probs[$stage] ?? 0) ?>"></div>
        <?php endforeach; ?>
    </div>
    <div class="form-actions"><button class="btn btn-primary" type="submit">Save settings</button></div>
</form>
<form method="post" action="<?= e(url('settings')) ?>" class="card form-card">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="test_email">
    <h3 class="card-title">Test email</h3>
    <p class="muted">Sends a test message to your own address (<?= e(user()['email']) ?>) using the saved settings above.</p>
    <button class="btn" type="submit">Send test email</button>
</form>
<form method="post" action="<?= e(url('settings')) ?>" class="card form-card" data-busy="Contacting Claude…">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="test_ai">
    <h3 class="card-title">Test AI connection</h3>
    <p class="muted">Sends a tiny request to Claude with the saved key and model (no CRM data).</p>
    <button class="btn" type="submit" <?= ai_unavailable_reason() !== null ? 'disabled' : '' ?>>Test connection</button>
    <?php if (($why = ai_unavailable_reason()) !== null): ?><small class="muted block"><?= e($why) ?></small><?php endif; ?>
</form>
<?php layout_footer(); ?>
