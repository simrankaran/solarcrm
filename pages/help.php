<?php
/*
 * Help & guide: a live getting-started checklist, quick starts per role and a searchable guide to every module.
 * Only the parts that match the reader's role are shown.
 */
$u = user();
$admin = is_admin() || can('settings');
$aiOn = ai_on();
$ex = static fn(string $q) => url('ai', ['q' => $q]);

/* ---------------- Getting-started checklist (checked against the real data) ---------------- */
$checks = [];
$hash = (string)val('SELECT password_hash FROM users WHERE id = ?', [$u['id']]);
$checks[] = ['Change the default password', 'Your account still uses a default password. Choose your own on your profile page.',
    !password_verify('Admin@123', $hash), url('profile'), 'Open profile'];
if ($admin) {
    $checks[] = ['Add your company details', 'Name, address, tax number and bank details appear on quotations and invoices.',
        setting('company_name') !== '' && setting('company_address') !== '', url('settings'), 'Open settings'];
    $checks[] = ['Add your products and prices', 'Panels, inverters, structures and services, so quotations price themselves.',
        (int)val('SELECT COUNT(*) FROM products') > 0, url('products', ['a' => 'new']), 'Add a product'];
    $checks[] = ['Invite your team', 'Give each person a user account and a role (Sales, Technician, Accounts, Manager or your own).',
        (int)val('SELECT COUNT(*) FROM users') > 1, url('users', ['a' => 'new']), 'Add a user'];
    $checks[] = ['Set up email', 'Lets reminders and automations send email.', setting('smtp_host') !== '', url('settings') . '#email', 'Email settings'];
    $checks[] = ['Connect the AI assistant', 'Add a Claude API key to switch on the assistant, summaries and document checks.',
        ai_key() !== '', url('settings') . '#ai', 'AI settings'];
    if (can('backups')) {
        $checks[] = ['Take your first backup', 'Backups also run every night. Keep a copy off this computer.',
            (bool)glob(backup_dir() . '/*.scbk'), url('backups'), 'Backups'];
    }
}
if (can('leads')) {
    $checks[] = ['Add your first lead', 'Or let enquiries arrive from your website form (API & Integrations → Website forms).',
        (int)val('SELECT COUNT(*) FROM leads WHERE ' . scope_sql('leads')) > 0, url('leads', ['a' => 'new']), 'New lead'];
}
$done = count(array_filter($checks, static fn($c) => $c[2]));
$pct = $checks ? (int)round($done / count($checks) * 100) : 100;

/* ---------------- Quick starts by role ---------------- */
$roles = [];
if (can('leads')) {
    $roles[] = ['Sales', 'target', 'tone-blue', 'From first enquiry to signed order.', [
        'Add a <a href="' . e(url('leads', ['a' => 'new'])) . '">new lead</a> with the monthly electricity bill and roof details.',
        'Log every call or visit on the lead\'s timeline and set the <b>next follow-up</b> date.',
        'Schedule a <b>site survey</b> from the lead page, then create the <b>quotation</b>.',
        'Drag the lead across the <a href="' . e(url('pipeline')) . '">Sales Pipeline</a> as it progresses.',
        'When it is won, press <b>Convert to customer</b>.',
    ]];
}
if (can('projects')) {
    $roles[] = ['Projects & installation', 'sun', 'tone-amber', 'From accepted quotation to commissioned system.', [
        'On an accepted quotation press <b>Create project</b>; set the manager, installation lead and target date.',
        'Work through the 12 <b>installation milestones</b>: set due dates, mark them done.',
        'Upload documents with their <b>document type</b>; the checklist shows what is still missing.',
        'Track net metering, subsidy and approvals under <a href="' . e(url('applications')) . '">Permits &amp; Subsidy</a>.',
        'Record the commissioning date when the system is handed over (it starts the warranty).',
    ]];
}
if (can('invoices') || can('payments')) {
    $roles[] = ['Accounts', 'receipt', 'tone-green', 'Billing, collections and costs.', [
        'Create invoices from a quotation (<b>Create invoice</b>) or from scratch.',
        'Use <b>Record payment</b> on the invoice; balance and status update automatically.',
        'Record expenses against projects so margins stay accurate.',
        'Check <a href="' . e(url('invoices', ['view' => 'overdue'])) . '">overdue invoices</a> every week.',
    ]];
}
if (can('tickets')) {
    $roles[] = ['Service', 'wrench', 'tone-red', 'After-sales support and maintenance.', [
        'Log a <a href="' . e(url('tickets', ['a' => 'new'])) . '">service ticket</a> for every complaint or visit.',
        'Assign a technician and a visit date; urgent tickets notify them.',
        'Write what was done in <b>Resolution</b> before closing.',
        'Manage maintenance contracts and visit dates under <a href="' . e(url('amc')) . '">AMC Contracts</a>.',
    ]];
}
if (can('reports') || can('ai_insights')) {
    $roles[] = ['Managers', 'chart', 'tone-violet', 'Keep the whole business on track.', [
        'Start the day with the <a href="' . e(url('dashboard')) . '">Dashboard</a> and its AI briefing.',
        can('ai_insights') ? 'Review <a href="' . e(url('ai_insights')) . '">AI Insights</a>: risks, data quality and forecasts.' : 'Review the <a href="' . e(url('reports')) . '">Reports</a>.',
        'Use <a href="' . e(url('reports', ['tab' => 'forecast'])) . '">Forecast &amp; pipeline</a> for the weighted sales forecast.',
        'Build your own reports in the <b>Report builder</b> and save them for the team.',
    ]];
}
if ($admin) {
    $roles[] = ['Administrators', 'gear', 'tone-blue', 'Set up and protect the workspace.', [
        'Fill in <a href="' . e(url('settings')) . '">Settings</a>: company, tax, email, AI and calculator defaults.',
        'Create users and decide what each <a href="' . e(url('roles')) . '">role</a> may see and do.',
        'Switch on the <a href="' . e(url('automations')) . '">automations</a> you want (follow-ups, reminders, assignment).',
        'Copy the encryption master key and the backups to a safe place outside this computer.',
    ]];
}

/* ---------------- Topics ---------------- */
$topics = [];
$topics['basics'] = ['The basics', 'home', 'tone-blue', 'Finding your way around', true, '
    <h4>Getting around</h4>
    <ul>
        <li><b>Sidebar:</b> every module your role can open, grouped by Sales, Operations, Inventory, Finance, Service, Insights and Admin. Menus you do not see are not part of your role.</li>
        <li><b>Search</b> (top bar): press <span class="kbd">/</span> anywhere to jump to it. It searches names, numbers, phone numbers and cities across modules.</li>
        <li><b>Bell:</b> notifications, for example a lead assigned to you or an urgent ticket.</li>
        <li><b>Your name</b> (top right): your profile, password and the permissions of your role.</li>
        <li><b>?</b> (top bar): opens the help for the page you are on.</li>
    </ul>
    <h4>Lists and records</h4>
    <ul>
        <li>Every list has search, filters and quick views (for example <i>My leads</i>, <i>Follow-ups due</i>, <i>Overdue</i>). Click a column title to sort; <b>Export</b> downloads CSV if your role allows it.</li>
        <li>Open a record to see its details, related records, <b>timeline</b> (calls, meetings, notes), tasks, documents and <b>change history</b> (who changed what, and when).</li>
    </ul>
    <div class="tip"><b>Tip</b> <span>What you can see depends on your role. Some roles see only their own records (or their team\'s). If a record or menu is missing, ask your administrator.</span></div>'];
if (can('leads')) {
    $topics['leads'] = ['Leads, customers & pipeline', 'target', 'tone-blue', 'Capture, follow up and win', true, '
    <div class="flow"><span>New</span><i>→</i><span>Contacted</span><i>→</i><span>Qualified</span><i>→</i><span>Site Survey</span><i>→</i><span>Proposal Sent</span><i>→</i><span>Negotiation</span><i>→</i><span>Won / Lost</span></div>
    <ol class="steps">
        <li>Add the lead with contact details, monthly electricity bill, roof details and estimated value. Leads from your website form arrive automatically.</li>
        <li>On the lead page, log each call, WhatsApp or meeting in the <b>timeline</b> and set the <b>next follow-up</b> date (it appears on your dashboard and calendar).</li>
        <li>Set an <b>expected close date</b>: it puts the lead into the sales forecast.</li>
        <li>Move the lead through the stages on the <b>Sales Pipeline</b> board (drag and drop) or by editing it.</li>
        <li>When won, press <b>Convert to customer</b>. The customer record keeps the link to the lead, surveys and quotations.</li>
    </ol>
    ' . ($aiOn ? '<div class="tip ai"><b>AI</b> <span>Every open lead has an <b>AI lead score</b> (0–100) with the reasons, missing information and a suggested next step, shown on the lead page.</span></div>' : '')];
}
if (can('quotes') || can('surveys') || can('calculator')) {
    $topics['quotes'] = ['Site surveys, calculator & quotations', 'file', 'tone-amber', 'Size the system and send a proposal', true, '
    <h4>Site survey</h4>
    <p>From a lead, press <b>Schedule survey</b>. Record roof type and area, shadow-free area, orientation, sanctioned load, consumption and the recommended size.</p>
    <h4>Solar calculator</h4>
    <p>Enter a monthly bill or consumption to get a suggested system size, cost, savings and payback. Defaults (tariff, generation per kW, cost per kW) are set in Settings.</p>
    <h4>Quotations</h4>
    <ol class="steps">
        <li>From the lead press <b>New quotation</b>. Add lines from your product list; tax, discount and expected subsidy are calculated for you.</li>
        <li>Use <b>Print / PDF</b> to send it, then set the status to <b>Sent</b>.</li>
        <li>When accepted, press <b>Create project</b> and/or <b>Create invoice</b>: the details carry over.</li>
    </ol>'];
}
if (can('projects')) {
    $rules = '';
    foreach (PROJECT_DOC_RULES as $type => $stage) $rules .= '<tr><td>' . e($type) . '</td><td>' . e($stage) . '</td></tr>';
    $topics['projects'] = ['Projects, milestones, documents & permits', 'sun', 'tone-amber', 'Deliver the installation', true, '
    <div class="flow"><span>Planning</span><i>→</i><span>Design</span><i>→</i><span>Permitting</span><i>→</i><span>Procurement</span><i>→</i><span>Installation</span><i>→</i><span>Inspection</span><i>→</i><span>Net Metering</span><i>→</i><span>Commissioned</span><i>→</i><span>Completed</span></div>
    <ul>
        <li>Each project gets 12 standard <b>milestones</b>. Set due dates and mark them In progress / Done; overdue ones turn red and feed the AI risk check.</li>
        <li>Issue material to the project from <b>Stock Movements</b> (Out) so stock and margins stay right.</li>
        <li>Track net metering, subsidy, inspection and loans under <b>Permits &amp; Subsidy</b>.</li>
    </ul>
    <h4>Documents and the checklist</h4>
    <p>When you upload a file, choose its <b>document type</b>. Each project shows which documents are expected at its stage and which are missing (files on the customer record count too). Files are stored encrypted.</p>
    <div class="table-wrap"><table class="table"><thead><tr><th>Document</th><th>Expected from stage</th></tr></thead><tbody>' . $rules . '</tbody></table></div>'];
}
if (can('products') || can('stock') || can('suppliers')) {
    $topics['inventory'] = ['Products, stock & suppliers', 'box', 'tone-blue', 'Keep material in stock', true, '
    <ul>
        <li><b>Products</b> hold your price list: selling price, tax rate, warranty and reorder level. Purchase prices are visible only to roles with <i>Costs &amp; margins</i>.</li>
        <li><b>Stock movements:</b> <i>In</i> for purchases, <i>Out</i> for material issued to a project, <i>Adjustment</i> for corrections (use a negative number to reduce).</li>
        <li>Products at or below their reorder level show as <b>low stock</b> on the dashboard.</li>
    </ul>' . (can('ai_insights') ? '<div class="tip ai"><b>AI</b> <span>AI Insights → Forecasts estimates the material you will need for active projects and open quotations, and what to order.</span></div>' : '')];
}
if (can('invoices') || can('payments') || can('expenses')) {
    $topics['finance'] = ['Invoices, payments & expenses', 'receipt', 'tone-green', 'Bill and collect', true, '
    <ol class="steps">
        <li>Create an invoice from a quotation (<b>Create invoice</b>) or from a project (<b>New invoice</b>), for an advance or the full amount.</li>
        <li>Print it or download the PDF, then set the status to <b>Sent</b>.</li>
        <li>Press <b>Record payment</b> on the invoice. The amount paid, balance and status (Partially Paid / Paid) update automatically.</li>
        <li>Record expenses against the project so the project page shows an accurate margin.</li>
    </ol>
    <div class="tip"><b>Tip</b> <span>Invoices past their due date are marked <b>Overdue</b> and listed under Invoices → Overdue and in AI risks.</span></div>'];
}
if (can('tickets') || can('amc')) {
    $topics['service'] = ['Service tickets & AMC', 'wrench', 'tone-red', 'Look after installed systems', true, '
    <ul>
        <li>Log a <b>ticket</b> for each complaint (low generation, inverter fault, cleaning...), choose a priority and assign a technician.</li>
        <li>Record the visit date and, when fixed, what was done under <b>Resolution</b>, then mark it Resolved.</li>
        <li><b>AMC contracts</b> track maintenance plans, visits per year and the next visit date. Contracts that expire within 30 days appear under <i>Expiring</i>.</li>
    </ul>'];
}
$topics['tasks'] = ['Tasks, calendar & notifications', 'calendar', 'tone-violet', 'Never miss a date', true, '
    <ul>
        <li>Add tasks from any record (Tasks → <b>Add</b>); they stay linked to it. Tick the circle to complete one.</li>
        <li>The <b>calendar</b> shows follow-ups, surveys, tasks, project deadlines, invoice due dates and AMC visits.</li>
        <li>The bell shows notifications, for example when a lead is assigned to you or an automation reminds you.</li>
    </ul>'];
if ($aiOn) {
    $q1 = 'Which projects are waiting for commissioning, and what is missing?';
    $q2 = 'Which of my leads should I call first today, and why?';
    $q3 = 'Which invoices are more than 30 days overdue?';
    $q4 = 'Summarise this month\'s sales pipeline compared with last month.';
    $topics['ai'] = ['AI Assistant', 'sparkle', 'tone-violet', 'Ask questions about your business in plain words', true, '
    <p>Press <b>Ask AI</b> in the top bar. The assistant looks up the CRM records <b>your role can see</b>, answers with links to them, explains its reasoning and says when information is missing.</p>
    <h4>Try asking</h4>
    <div class="example-q"><a href="' . e($ex($q1)) . '">' . e($q1) . '</a><a href="' . e($ex($q2)) . '">' . e($q2) . '</a><a href="' . e($ex($q3)) . '">' . e($q3) . '</a><a href="' . e($ex($q4)) . '">' . e($q4) . '</a></div>
    <h4>On every record</h4>
    <ul>
        <li><b>Summarise record:</b> status, recent activity, open items, risks and next steps.</li>
        <li><b>Notes assistant:</b> paste rough notes from a call or visit; the AI drafts a structured note. You edit it and press <b>Save to timeline</b>. Nothing is saved until you do; saved notes are marked <i>AI-assisted</i>.</li>
        <li><b>AI check</b> on a PDF or photo: identifies the document, extracts its details, compares them with the record and lists what is missing or unclear.</li>
        <li><b>Explain score</b> on a lead: why it scored as it did and what to do next.</li>
    </ul>
    <h4>AI search</h4>
    <p>AI Assistant → <b>AI search</b> (or <i>Search with AI</i> on the search page) finds records from a description, such as “hot commercial leads in Pune with no survey yet”.</p>
    <div class="tip warn"><b>Good to know</b> <span>The AI is <b>read-only</b>: it can explain and suggest, but it never creates, changes, deletes, approves or sends anything; you do that yourself. Answers can be wrong: check technical, financial and compliance conclusions before acting. Every AI request is recorded in the audit log, and encrypted fields (tax and consumer numbers, payment references) are never sent to the AI.</span></div>
    <h4>Better answers</h4>
    <ul>
        <li>Be specific: name the city, stage, period or customer (“this month”, “in Brisbane”, “above 50 kW”).</li>
        <li>Ask follow-up questions in the same conversation; start a new conversation for a new topic.</li>
        <li>If the answer says your role cannot see something, ask someone whose role can.</li>
    </ul>'];
    $topics['insights'] = ['AI insights: scores, risks & forecasts', 'radar', 'tone-violet', 'How the built-in insights work', true, '
    <p>These run inside the CRM (no data leaves your server) and update every few minutes. ' . (can('ai_insights') ? 'Open them under <a href="' . e(url('ai_insights')) . '">AI Insights</a>.' : 'Your role sees them on records and in the dashboard briefing.') . '</p>
    <h4>Lead score (0–100)</h4>
    <div class="table-wrap"><table class="table"><thead><tr><th>Factor</th><th class="num">Points</th><th>What counts</th></tr></thead><tbody>
        <tr><td>Requirement details</td><td class="num">20</td><td>Electricity bill, system size, roof, system type, sanctioned load</td></tr>
        <tr><td>Deal size</td><td class="num">15</td><td>System size (kW) or value; business customers score higher</td></tr>
        <tr><td>Engagement</td><td class="num">25</td><td>Recent calls / meetings logged, survey done, proposal sent</td></tr>
        <tr><td>Stage</td><td class="num">20</td><td>How far along the pipeline the lead is</td></tr>
        <tr><td>Lead temperature</td><td class="num">10</td><td>Hot, warm or cold</td></tr>
        <tr><td>Contact details</td><td class="num">10</td><td>Phone, email, organisation or address</td></tr>
        <tr><td>Penalties</td><td class="num">−</td><td>Overdue follow-up, no activity for 30 days, close date passed</td></tr>
    </tbody></table></div>
    <p>75+ high potential · 50–74 medium · 30–49 low · below 30 very low. Logging activity and filling in missing details raises the score.</p>
    <h4>Risks</h4>
    <p>Project delays and approaching deadlines, overdue milestones, missing project documents, overdue payments, AMC contracts expiring or visits overdue, expiring equipment warranties, stuck permits, stalled deals, ageing tickets, lapsing quotations and low stock. Each risk explains why and suggests a next step.</p>
    <h4>Data quality</h4>
    <p>Possible duplicate leads or customers (same phone or email), leads that may already be customers, missing contact details and conflicting records (for example a lead marked Won but not converted, or payments that do not match an invoice). You fix them on the records.</p>
    <h4>Forecasts</h4>
    <p>Sales for the next three months (weighted pipeline plus a trend line), project workload by month and installer, and the material needed for active projects and open quotations. Each forecast shows its method and how confident it is.</p>'];
}
if (can('reports')) {
    $topics['reports'] = ['Reports & exports', 'chart', 'tone-green', 'Figures, forecasts and your own reports', true, '
    <ul>
        <li><b>Overview:</b> sales, conversions, collections, expenses and capacity for any date range.</li>
        <li><b>Forecast &amp; pipeline:</b> open leads weighted by the win probability of their stage (set the probabilities in Settings), the conversion funnel and sales velocity.</li>
        <li><b>Report builder:</b> pick a module, filters and grouping, count / sum / average, view a chart, export CSV and save the report (optionally shared with the team).</li>
    </ul>
    <div class="tip"><b>Tip</b> <span>Figures refresh every few minutes; use <b>Refresh</b> next to “Figures as of” for the latest numbers.</span></div>'];
}
if (can('automations') || can('integrations')) {
    $topics['automations'] = ['Automations, API & website forms', 'bolt', 'tone-amber', 'Let the CRM do routine work', true, '
    <ul>
        <li><b>Automations:</b> <i>When</i> something happens (record created, stage changes, owner changes, or a time-based check) <i>and</i> conditions match, <i>then</i> create a task, assign round-robin, set a field, add a note, notify, email or call a webhook. Eight ready-made rules are included; the ones that change data start switched off.</li>
        <li><b>Website forms:</b> copy the generated form onto your website; enquiries become leads and run through your automations.</li>
        <li><b>API keys and webhooks:</b> connect other systems. The API reference tab lists every field.</li>
    </ul>'];
}
if ($admin || can('users') || can('roles')) {
    $topics['admin'] = ['Users, roles & settings', 'lock', 'tone-blue', 'Who can see and do what', true, '
    <ul>
        <li><b>Users:</b> one account per person, with a role and (optionally) <i>Reports to</i>, which builds teams.</li>
        <li><b>Roles &amp; Permissions:</b> for each module choose View / Create / Edit / Delete / Export and the data access: <i>All records</i>, <i>Own + team</i> or <i>Own only</i>. <i>Costs &amp; margins</i> hides purchase prices and margins. <i>AI Assistant</i> and <i>AI Insights</i> control the AI features.</li>
        <li><b>Settings:</b> company details, tax, email (SMTP), AI, forecast probabilities, calculator defaults and quotation / invoice terms.</li>
    </ul>
    <div class="tip warn"><b>Safety</b> <span>Only an Administrator can create other Administrators; nobody can change their own role or deactivate themselves.</span></div>'];
}
if (can('activity') || can('backups') || $admin) {
    $topics['security'] = ['Security, audit log & backups', 'shield', 'tone-green', 'Protect your data', true, '
    <ul>
        <li><b>Encryption:</b> tax numbers, consumer numbers, payment references, bank details and every uploaded file are encrypted.</li>
        <li><b>Audit log:</b> every change, sign-in, export, download and AI request, with old → new values. <b>Verify integrity</b> proves nothing was altered or removed.</li>
        <li><b>Backups:</b> encrypted, checked and taken every night. <b>Restore</b> checks the file first and takes a safety backup before replacing anything.</li>
    </ul>
    <div class="tip warn"><b>Important</b> <span>Keep a copy of the <b>master key</b> (in the data folder under <code>keys/master.key</code>) and of the backups somewhere safe and separate. Without the key, encrypted data and backups cannot be read.</span></div>'];
}
$topics['faq'] = ['Questions & answers', 'help', 'tone-blue', 'Quick answers to common questions', true, '
    <h4>I cannot see a menu, record or field.</h4><p>Your role does not include it, or it belongs to someone outside your data access. Your profile page shows exactly what your role allows; ask an administrator to change it.</p>
    <h4>I forgot my password.</h4><p>Ask an administrator to set a new one under Users. Change it yourself on your profile page afterwards.</p>
    <h4>Can I undo a change?</h4><p>There is no undo button, but every record\'s <b>change history</b> shows the old and new value of every field, so you can put a value back.</p>
    <h4>Emails are not being sent.</h4><p>Check Settings → Email and use <b>Send test email</b>. Emails are queued and retried automatically for a while.</p>
    <h4>The AI says “No Claude API key is set”.</h4><p>An administrator needs to add a key in Settings → AI. The built-in scores, risks and forecasts work without it.</p>
    <h4>Is my data sent anywhere?</h4><p>Only when someone uses a Claude-powered AI feature: the question and the records the AI reads to answer it go to Anthropic\'s API. Encrypted fields are never sent, and every request is logged.</p>
    <h4>How do I bring in existing data?</h4><p>Add records on screen, connect your website form, or use the REST API (API &amp; Integrations → API reference). Ask your administrator for bulk loads.</p>'];
$topics['glossary'] = ['Glossary', 'book', 'tone-amber', 'Solar and CRM terms used in the app', true, '
    <dl class="glossary">
        <div><dt>AMC</dt><dd>Annual maintenance contract: paid cleaning and service visits for an installed system.</dd></div>
        <div><dt>Net metering</dt><dd>A meter that records power exported to the grid, so it is credited against the bill.</dd></div>
        <div><dt>Sanctioned load</dt><dd>The connected load (kW) approved by the electricity utility for the premises.</dd></div>
        <div><dt>DISCOM / utility</dt><dd>The electricity distribution company that approves the connection and net meter.</dd></div>
        <div><dt>On-grid / Off-grid / Hybrid</dt><dd>Grid-connected without batteries / batteries only / grid-connected with batteries.</dd></div>
        <div><dt>kW / kWp</dt><dd>System size: the peak power of the panels.</dd></div>
        <div><dt>Weighted forecast</dt><dd>Open lead value × the win probability of its stage, added up.</dd></div>
        <div><dt>Lead temperature</dt><dd>Hot, warm or cold: how ready the customer seems to buy.</dd></div>
        <div><dt>Data access (scope)</dt><dd>Whether a role sees all records, its own and its team\'s, or only its own.</dd></div>
        <div><dt>Commissioning</dt><dd>Testing and handing over the installed system; starts the warranty period.</dd></div>
    </dl>'];

layout_header('Help & Guide', 'help');
?>
<div class="hero">
    <div style="flex:1;min-width:280px">
        <div class="eyebrow"><?= icon('book') ?> Help &amp; guide</div>
        <h1>How can we help, <?= e(explode(' ', $u['name'])[0]) ?>?</h1>
        <p>Step-by-step guides for everything your role can do<?= $aiOn ? ', including the AI assistant' : '' ?>.</p>
        <div class="help-search-box" style="margin-top:16px">
            <input type="search" id="help-search" placeholder="Search the guide, e.g. invoice, net metering, follow-up, AI…" autocomplete="off" aria-label="Search the guide">
        </div>
    </div>
    <div class="actions">
        <?php if ($aiOn): ?><a class="btn btn-primary" href="<?= e(url('ai')) ?>"><?= icon('sparkle') ?> Ask the AI</a><?php endif; ?>
        <button class="btn" type="button" data-print>Print guide</button>
    </div>
</div>

<div class="help-layout">
    <nav class="card help-toc" aria-label="Help topics">
        <b>On this page</b>
        <a href="#start"><?= icon('rocket') ?> Getting started</a>
        <?php foreach ($topics as $id => $t): ?><a href="#<?= e($id) ?>"><?= icon($t[1]) ?> <?= e($t[0]) ?></a><?php endforeach; ?>
    </nav>
    <div>
        <div class="card help-item" id="start">
            <div class="card-head">
                <h3 class="card-title"><?= icon('rocket') ?> Getting started</h3>
                <span class="muted small"><?= $done ?> of <?= count($checks) ?> done</span>
            </div>
            <div class="setup-progress"><div class="progress"><span style="width:<?= $pct ?>%"></span></div><b><?= $pct ?>%</b></div>
            <ul class="checklist">
                <?php foreach ($checks as [$title, $desc, $ok, $link, $label]): ?>
                    <li class="<?= $ok ? 'done' : '' ?>">
                        <span class="tick"><?= $ok ? '✓' : '' ?></span>
                        <div class="check-body"><div class="check-title"><?= e($title) ?></div><small><?= e($desc) ?></small></div>
                        <?php if (!$ok): ?><a class="btn btn-sm" href="<?= e($link) ?>"><?= e($label) ?></a><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($admin): ?><div class="tip warn"><b>Also</b> <span>Copy the encryption master key (<code>keys/master.key</code> in the data folder) to a safe place, such as a password manager or an offline drive. It cannot be checked from here.</span></div><?php endif; ?>
        </div>

        <?php if ($roles): ?>
            <h3 class="section-title">Quick start for your role</h3>
            <div class="role-grid">
                <?php foreach ($roles as [$name, $ic, $tone, $intro, $steps]): ?>
                    <div class="card role-card help-item">
                        <span class="role-icon kpi-icon <?= e($tone) ?>"><?= icon($ic) ?></span>
                        <h3><?= e($name) ?></h3>
                        <p><?= e($intro) ?></p>
                        <ol class="steps"><?php foreach ($steps as $s): ?><li><?= $s ?></li><?php endforeach; ?></ol>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <h3 class="section-title">Guides</h3>
        <?php foreach ($topics as $id => [$title, $ic, $tone, $sub, , $body]): ?>
            <details class="card help-topic help-item" id="<?= e($id) ?>">
                <summary><span class="t-icon kpi-icon <?= e($tone) ?>"><?= icon($ic) ?></span><span><?= e($title) ?><small class="block"><?= e($sub) ?></small></span></summary>
                <div class="help-body"><?= $body ?></div>
            </details>
        <?php endforeach; ?>
        <div class="card empty help-none" id="help-none"><p>Nothing in the guide matches your search.<?= $aiOn ? ' Try asking the <a href="' . e(url('ai')) . '">AI assistant</a> instead.' : '' ?></p></div>
    </div>
</div>
<?php layout_footer(); ?>
