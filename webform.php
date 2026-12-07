<?php
/**
 * Public endpoint for website lead forms (Admin → API & Integrations → Website forms).
 * POST /webform.php?w=<workspace>&f=<form key>. Creates a lead, which then runs through the normal automations.
 */
define('NO_SESSION', true);
define('WEBFORM_REQUEST', true);
require __DIR__ . '/includes/bootstrap.php';
header('X-Content-Type-Options: nosniff');

function webform_reply(bool $ok, string $message, ?string $redirect = null, int $status = 200): void
{
    $wantsJson = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    if ($wantsJson) json_out(['ok' => $ok, 'message' => $message], $status);
    if ($ok && $redirect) redirect($redirect);
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    exit('<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . ($ok ? 'Thank you' : 'Sorry') . '</title>'
        . '<div style="font-family:system-ui;max-width:520px;margin:80px auto;padding:28px;border:1px solid #e5e7eb;border-radius:14px;text-align:center">'
        . '<h2>' . ($ok ? 'Thank you!' : 'Something went wrong') . '</h2><p>' . e($message) . '</p></div>');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') webform_reply(false, 'This address only accepts form submissions.', null, 405);
platform_ready();
if (rate_hit('webform:' . client_ip(), 3600) > 10) webform_reply(false, 'Too many submissions. Please try again later.', null, 429);

$tenant = tenant_by_slug((string)($_GET['w'] ?? ''));
if (!$tenant || $tenant['status'] !== 'active') webform_reply(false, 'This form is not available.', null, 404);
set_tenant($tenant);
ensure_schema();
$form = row('SELECT * FROM web_forms WHERE form_key = ? AND is_active = 1', [(string)($_GET['f'] ?? '')]);
if (!$form) webform_reply(false, 'This form is not available.', null, 404);

// Honeypot: real visitors never fill the hidden "website" field. Pretend success so bots learn nothing.
if (trim((string)($_POST['website'] ?? '')) !== '') webform_reply(true, 'We have received your request and will contact you soon.', $form['redirect_url']);

$val = static fn(string $k, int $max = 250) => mb_substr(trim((string)(is_string($_POST[$k] ?? null) ? $_POST[$k] : '')), 0, $max);
$name = $val('name', 150);
$phone = $val('phone', 30);
$email = $val('email', 160);
if ($name === '' || ($phone === '' && $email === '')) webform_reply(false, 'Please enter your name and a phone number or email.', null, 422);
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';
$bill = $val('monthly_bill', 20);
$message = $val('message', 2000);

$res = as_system(static fn() => record_save('leads', 0, [
    'name' => $name, 'phone' => $phone, 'email' => $email, 'city' => $val('city', 80), 'address' => $val('address'),
    'company' => $val('company', 150), 'monthly_bill' => is_numeric($bill) ? $bill : '',
    'source' => $form['source'] ?: 'Website', 'status' => 'New', 'priority' => 'Warm',
    'customer_type' => 'Residential', 'assigned_to' => $form['assign_to'] ? (string)$form['assign_to'] : '',
    'notes' => trim(($message !== '' ? $message . "\n\n" : '') . 'Received through website form "' . $form['name'] . '".'),
]), $form['assign_to'] ? (int)$form['assign_to'] : null);
if ($res['errors']) webform_reply(false, 'We could not save your request: ' . implode(' ', $res['errors']), null, 422);
q('UPDATE web_forms SET submissions = submissions + 1, last_submission_at = NOW() WHERE id = ?', [$form['id']]);
webform_reply(true, 'We have received your request and will contact you soon.', $form['redirect_url'], 201);
