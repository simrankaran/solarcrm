# SolarCRM 2.2

A CRM for solar sales and installation companies, built as a multi-company (multi-tenant) platform. Plain PHP 8.1+ and MySQL/MariaDB; no framework. The only library, the Anthropic PHP SDK for the AI features, ships in `vendor/`, so there is no Composer step. Runs on XAMPP, WAMP, Laragon or any PHP hosting. The AI assistant needs a Claude API key; everything else works without external services.

## What is included

| Area | Features |
|---|---|
| **Sales** | Leads with follow-ups, expected close dates and lead temperature; drag-and-drop pipeline; customers; site surveys; quotations with line items, tax, discount and subsidy; printable quotation; solar savings calculator |
| **Operations** | Projects with 12 installation milestones; permits, net metering, subsidy and loan tracking; tasks; calendar |
| **Inventory** | Products, stock in / out / adjustment, low-stock alerts, suppliers |
| **Finance** | Invoices, payments (balance and status update automatically), expenses, receivables ageing |
| **Service** | Service tickets, AMC contracts |
| **Multi-tenant** | Every company (workspace) gets its **own database** and **own encryption key**; platform console to create, suspend, limit (users, storage), back up and delete workspaces |
| **Access control** | Custom roles with View / Create / Edit / Delete / Export per module; data access All / Own + team / Own only; field-level permission for costs and margins |
| **Audit** | Append-only, hash-chained audit log of every change (old → new values), sign-in, failed sign-in, export, download, permission change, automation and API call, with IP and device; one-click integrity check |
| **Encryption & backup** | AES-256-GCM encryption of tax numbers, consumer numbers, payment references, bank details, SMTP password, webhook secrets and **all uploaded documents**; encrypted, checksummed backups with verify, download, restore and daily schedule |
| **Automation** | Rule engine: on create / update / stage change / owner change, or hourly time-based checks; actions: create task, assign (round-robin), set field, add note, notify, email, webhook; in-app notifications; SMTP email queue with retries |
| **Reporting** | Overview, weighted sales forecast, conversion funnel, sales velocity, and a report builder (any module, filters, group by, count / sum / average, charts, CSV, saved and shared reports) |
| **API & integrations** | REST API with API keys that follow the user's role; signed webhooks with retries and delivery log; website lead-capture forms; built-in API reference |
| **AI intelligence layer** | Read-only AI across the CRM: AI assistant (questions about any module), AI search, lead scoring with reasons, next-best-action recommendations, notes assistant (draft for review), document check, risk detection, data-quality checks, sales / workload / inventory forecasts, management summary. Respects each employee's permissions; every request audited |
| **Help & guide** | Built-in guide (sidebar → Help & guide, or the **?** button on any page for that page's topic): a live getting-started checklist, quick starts per role, searchable how-tos for every module and the AI features, FAQ and glossary, filtered to what each role can use |
| **Performance** | Background job queue, database indexes, cached report figures, type-to-search for large tables, streamed exports, rate limiting, health check, slow-query log |

## Install (XAMPP on Windows)

1. Install XAMPP. Start **Apache** and **MySQL** from `C:\xampp\xampp-control.exe`.
2. Copy this folder to `C:\xampp\htdocs\solarcrm`. If you cloned it from GitHub, run `composer install` in the folder first: the `vendor/` folder (Anthropic PHP SDK) is not stored in the repository.
3. Create `C:\xampp\htdocs\solarcrm\config.local.php` so private data lives outside the web root:
   ```php
   <?php
   define('DATA_DIR', 'C:/xampp/solarcrm-data');
   ```
4. Open `http://localhost/solarcrm/install.php`, enter the company name, workspace address, your name, email and password. You become the workspace administrator **and** the platform owner.
5. **Back up the master key** (see below) and set up Settings → Company and Settings → Email.

Upgrading from version 1.x: copy the new files over the old ones and open any page. The old database is adopted automatically as workspace **main** (in place, nothing copied) and upgraded; its first administrator becomes platform owner with the same email and password. Take a database backup first.

## The master key (read this)

All encryption keys are protected by one master key: `DATA_DIR/keys/master.key` (or the environment variable `SOLAR_MASTER_KEY`). **Copy it somewhere safe and separate from your backups** (password manager, offline drive). Without it, encrypted fields, uploaded documents and every backup are permanently unreadable. Never commit it to version control or email it.

## Workspaces and the platform console

- Company users sign in at `login.php` (with a workspace field once there is more than one company).
- Platform administrators use `platform.php`: create workspaces (each gets database `solarcrm_<address>`), set plan, user and storage limits, suspend / reactivate (users are signed out immediately and API keys stop), back up, restore admin access, delete (a final encrypted backup is kept in `DATA_DIR/deleted`), view the platform audit log and system status.
- Self-service sign-up (`signup.php`) is off by default; enable with `define('ALLOW_SIGNUP', '1');`.
- A workspace can be moved to another database server by changing its `db_host` in the `tenants` table.

## Roles and permissions

Admin → Roles & Permissions. Built-in roles: Administrator (always full access), Manager, Sales, Technician, Accounts; edit or duplicate them, or create your own.

- **Data access** per module: All records, Own + team (the user and everyone who reports to them through "Reports to"), or Own only. Applied to lists, records, dropdowns, search, exports, pipeline, calendar, dashboard and the API.
- **Costs & margins** (Sensitive data) controls purchase prices, unit costs, stock value and project margins.
- Safety rules: only an Administrator can create or change Administrator accounts; nobody can change their own role or deactivate themselves; roles in use cannot be deleted; reporting loops are refused.

## Audit log

Admin → Audit Log. Filter by user, category, record type, source (web, API, automation, scheduler, web form) and date; full-text search; CSV export. Every entry stores the hash of the previous one, so **Verify integrity** detects any entry that was edited, inserted or deleted, even directly in the database. Record pages show their own change history. Secrets are never written to the log.

## Backups and recovery

Admin → Backup & Restore (per workspace) and Platform console → System (platform database).

- A backup contains the whole workspace database and its files, compressed and encrypted in authenticated 1 MB chunks. A SHA-256 checksum is kept next to each file.
- Daily automatic backups; keep the newest N (default 14).
- **Verify** decrypts a backup completely to prove it can be restored.
- **Restore** checks the file first (a damaged or altered file changes nothing), takes a safety backup, then replaces the workspace's data and files.
- Disaster recovery: regularly copy `DATA_DIR/tenants/*/backups`, `DATA_DIR/platform/backups` **and** the master key to another place. Backups restore on any server with the same master key.
- Command line: `php cron.php backup <workspace|all>`.

## Automations, email and notifications

Admin → Automations has 8 ready-made rules (the ones that change data or email customers start switched off). Build your own: **When** (created, updated, stage changes, owner changes, time-based) → **only if** (conditions) → **then** (create task, assign round-robin or to a user, set a field, add a note, notify, email, call a webhook). Placeholders such as `{name}`, `{phone}`, `{url}`, `{owner_name}` fill in record values.

Email uses Settings → Email (SMTP with STARTTLS or SSL). Set the SMTP server to `log` to write emails to `DATA_DIR/tenants/<id>/mail.log` instead of sending (testing). Emails and webhooks are queued and retried 4 times with back-off.

## AI assistant and insights

One AI layer serves every module. **The AI is read-only and advisory.** It analyses, explains, summarises, predicts and recommends. It never creates, changes, deletes, approves, assigns, submits or sends anything.

**Setup:** Admin → Settings → AI. Paste a Claude API key from console.anthropic.com (stored encrypted), keep the model at Claude Opus 5.5 or choose a faster or cheaper one, then press **Test connection**. Without a key, the built-in insights (lead scores, risks, recommendations, data quality, forecasts) still work. They are calculated inside the CRM and no data leaves the server.

**Who gets what:** Roles & Permissions has two entries under *Insights*:

- **AI Assistant** (every built-in role) covers the assistant, AI search, lead scores, the AI panel on records, recommendations and the dashboard AI briefing.
- **AI Insights** (Manager by default) covers the team or company view of risks, data quality, forecasts and the management summary.

Both only ever cover the records that role can see.

| Feature | Where | How it works |
|---|---|---|
| AI Assistant | Top bar "Ask AI", Insights → AI Assistant | Claude answers using read-only tools over the records you can open, cites them as links, explains its reasoning and says what data is missing |
| AI search | AI Assistant → AI search, or "Search with AI" on the search page | Plain-language search across modules, ranked with a reason per match |
| Lead scoring | Lead page, AI Insights → Lead scores | 0–100 score built from requirement details, deal size, engagement, stage, temperature and contact details, minus penalties for overdue follow-ups and inactivity. Lists the factors, the missing data and a next step. "Explain score" adds a Claude explanation |
| Recommendations | Dashboard AI briefing, AI Insights | Next best actions from your own tasks, leads, quotations and risks |
| Notes assistant | Record page → AI assistant → Notes assistant | Rough notes become a structured draft in an editable box. Nothing is saved until you click Save; the saved note is marked "AI-assisted" |
| Record summary | Record page → Summarise record | Status, recent activity, open items, risks and gaps |
| Document check | Documents → "AI check" (PDF, images, TXT, CSV) | Identifies the document type, extracts the details, compares them with the record and lists missing or unclear items. Documents now carry a type, which drives the project document checklist |
| Risk detection | Record pages, AI Insights → Risks | Project delays, approaching deadlines, overdue milestones, missing project documents, overdue payments, AMC expiry or overdue visits, expiring warranties, stuck permits, stalled deals, ageing tickets, lapsing quotations, low stock |
| Data quality | AI Insights → Data quality | Possible duplicates (phone and email), leads that may be existing customers, missing contact details, and conflicts such as Won but not converted, overpaid invoices, payments that don't match, or contract value differing from the quotation |
| Forecasting | AI Insights → Forecasts | Weighted sales pipeline plus a trend estimate for 3 months, project workload by month and installer, and inventory needs from active projects and weighted open quotations |
| Management summary | AI Insights → Management summary | Claude writes a leadership summary from aggregated figures only (no customer records) |

**Safety, enforced in code rather than only in the prompt:**

- **Read-only tools.** The model has five read tools (`describe_module`, `find_records`, `get_record`, `aggregate_records`, `get_insights`) and no tool that writes. While a tool runs:
  - every query goes through a separate database connection in a READ ONLY transaction;
  - non-SELECT statements are refused;
  - `record_save` and `record_delete` refuse to run.

  Model-supplied filters are validated against the fields the role may see and passed as parameters, never as SQL.
- **Permissions and data boundaries.** Tools run as the signed-in employee: module access, data scope (own / team / all) and field permissions (for example Costs & margins) apply. Employee accounts and encrypted fields (tax numbers, consumer numbers, payment references) are never sent to Claude. Each request reads only the current workspace's database.
- **Human in control.** Drafts go into normal forms that the employee reviews and submits. Every AI output is labelled *AI-generated*, with a reminder that technical, financial and compliance conclusions need verification by a person. Answers are rendered as escaped text: no HTML, no external links, and record links only to records the user can open.
- **Audit.**
  - Every request is written to the Audit Log (category "AI assistant") and to the AI activity log (Insights → AI Assistant → AI activity log): who asked, the feature, the records read, tokens used and duration.
  - Questions, answers and chats are stored encrypted.
  - Opening a request's details is itself audited.
- **Limits.** Settings → AI has a daily request limit per person (default 100) and an optional monthly token allowance per workspace. Document reading can be switched off.
- **Optional extra hardening.** Create a MySQL account with SELECT rights only and set `AI_DB_USER` / `AI_DB_PASS`; the AI then reads through that account:
  ```sql
  CREATE USER 'solarcrm_ai'@'localhost' IDENTIFIED BY 'a-long-password';
  GRANT SELECT ON `solar_crm`.* TO 'solarcrm_ai'@'localhost';          -- each workspace database
  GRANT SELECT ON `solarcrm\_%`.* TO 'solarcrm_ai'@'localhost';
  ```

**Data handling:** questions and the record data the AI reads are sent to Anthropic's API to produce answers. Tell your staff, and check this against your privacy obligations before you switch the assistant on.

## Scheduler

`cron.php` sends queued emails and webhooks, runs time-based automations (hourly) and takes the daily backups. Without any setup, page views start it in the background at most every 5 minutes. For reliability on a server, schedule it every 5 minutes:

- Windows: `schtasks /Create /SC MINUTE /MO 5 /TN SolarCRM /TR "C:\xampp\php\php.exe C:\xampp\htdocs\solarcrm\cron.php"`
- Linux: `*/5 * * * * php /var/www/solarcrm/cron.php`
- Or call the scheduler URL shown in Platform console → System.

Other commands: `php cron.php migrate` (upgrade all workspaces), `php cron.php verify-audit <workspace|all>`.

## API and integrations

Admin → API & Integrations.

- **API keys**: shown once, stored only as a SHA-256 fingerprint; read-only or read & write; each key acts as one user, so that user's role and data access apply. Limit: 120 requests per minute per key.
- **REST API**: base `https://your-server/solarcrm/api.php/v1`, `Authorization: Bearer sc_…`. Endpoints `/me`, `/modules`, `/{module}`, `/{module}/{id}`, `/{module}/{id}/notes`; list paging, search, filters and sorting; JSON errors with field details. The full reference with every field is on the "API reference" tab.
- **Webhooks**: choose events (e.g. `lead.created`, `invoice.status_changed`); each call is signed with `X-SolarCRM-Signature: t=<time>,v1=HMAC-SHA256(secret, time + "." + body)`; delivery log; test button. Calls to private or local network addresses are blocked.
- **Website forms**: copy the generated HTML onto your website; enquiries become leads (with honeypot spam protection and per-visitor limits) and run through your automations.

## Performance and scaling

Measured on a Windows laptop (XAMPP, PHP 8.2, MariaDB 10.4) with 50,000 leads, 20,000 customers, 20,000 tasks, 10,000 quotations and 83,000 audit entries: lists, records, dashboard, reports and API calls answer in roughly 60–200 ms; 20 simultaneous users get a median of 93 ms (95th percentile 213 ms) at about 120 requests per second with no errors.

Recommended server settings (applied to this XAMPP install):

- `php.ini`: `zend_extension=opcache`, `opcache.enable=1`, `opcache.memory_consumption=128`, `realpath_cache_size=4096k`
- `my.ini` `[mysqld]`: `innodb_buffer_pool_size` = 50–70 % of RAM on a dedicated database server (512M here), `innodb_log_file_size=128M`, `max_allowed_packet=64M`
- `SOLAR_SLOW_QUERY_MS=200` (or `define('SLOW_QUERY_MS', '200');`) logs slow queries to the PHP error log
- Monitoring: `health.php` returns `{"status":"ok"}`; add `?token=<scheduler token>` for scheduler, queue and backup status of every workspace

To grow: put several web servers behind a load balancer (sessions, rate limits and locks already live in MySQL; share `DATA_DIR`), and spread workspaces across database servers.

## Configuration reference (`config.local.php` or environment variables)

| Constant / env | Default | Meaning |
|---|---|---|
| `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASS` | 127.0.0.1, 3306, root, empty | MySQL server |
| `PLATFORM_DB` | solar_crm_platform | Platform database |
| `TENANT_DB_PREFIX` | solarcrm_ | Prefix for workspace databases |
| `DB_NAME` | solar_crm | Version-1 database to adopt as workspace "main" |
| `DATA_DIR` | ./storage | Keys, encrypted files, backups (keep outside the web root) |
| `MASTER_KEY` | (file) | Base64 32-byte master key instead of the key file |
| `ALLOW_SIGNUP` | 0 | Self-service workspace sign-up |
| `ALLOW_PRIVATE_WEBHOOKS` | 0 | Allow webhooks to local/private addresses |
| `API_RATE_PER_MIN` | 120 | API requests per minute per key |
| `LOGIN_MAX_ATTEMPTS` | 8 | Failed sign-ins per 15 minutes before lockout |
| `SESSION_IDLE_MINUTES` | 240 | Sign out after inactivity |
| `UPLOAD_MAX_MB` | 10 | Upload size limit |
| `REPORT_CACHE_SECONDS` | 300 | How long report figures are reused |
| `SLOW_QUERY_MS` | 0 | Log queries slower than this |
| `AI_API_KEY` | empty | Platform-wide Claude API key, used by workspaces without their own key |
| `AI_BASE_URL` | empty | Only for an approved API gateway or proxy; empty = Anthropic directly |
| `AI_TIMEOUT` | 120 | Seconds per call to Claude |
| `AI_DB_USER`, `AI_DB_PASS` | empty | Optional SELECT-only MySQL account for the AI's reads |

Environment variables use the `SOLAR_` prefix, e.g. `SOLAR_DB_PASS`.

## Going live checklist

- HTTPS only (secure cookies and HSTS switch on automatically).
- `DATA_DIR` outside the web root; master key backed up separately.
- A MySQL user with rights only to the platform and workspace databases (it needs `CREATE` to add workspaces).
- Schedule `cron.php` every 5 minutes; monitor `health.php`.
- Copy backups and the master key off the server regularly.
- Delete or protect `install.php` after setup (it refuses to run once a workspace exists).
- On Nginx (no `.htaccess`): deny `/includes`, `/pages`, `/uploads`, `/storage`, `/vendor`, `*.sql`, `*.md`, `config*.php`, `composer.*`, and pass the `Authorization` header to PHP.
- AI: decide who gets the AI permissions, set the daily limit, and tell staff that AI questions and the records the AI reads are sent to Anthropic.

## Files

```
config.php          defaults (override in config.local.php)
database.sql        schema for a new workspace (imported automatically)
install.php         first-time setup
login.php           sign-in (workspace, lockout, audit)
index.php           the application
platform.php        platform console (workspaces)
api.php             REST API
webform.php         website lead forms
cron.php            scheduler and command-line tools
health.php          health check
signup.php          optional self-service sign-up
includes/           core, crypto, platform, migrations, RBAC, audit, CRUD, automation, jobs, mailer, backup, views,
                    insights (lead scores, risks, data quality, forecasts), ai (Claude client, read-only tools, prompts)
pages/              dashboard, pipeline, calendar, reports, AI assistant, AI insights, automations, integrations, backups, audit log, roles, settings
vendor/             Anthropic PHP SDK and Guzzle (shipped; composer.json lists them)
assets/             stylesheet and JavaScript
```
