<?php
/* Loads the whole application. Every entry point (index, login, api, cron, platform, webform, health) starts here. */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/core.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/platform.php';
require_once __DIR__ . '/modules.php';
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/migrations.php';
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/automation.php';
require_once __DIR__ . '/crud.php';
require_once __DIR__ . '/backup.php';
require_once __DIR__ . '/actions.php';
require_once __DIR__ . '/insights.php';
require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/view.php';
require_once __DIR__ . '/layout.php';
