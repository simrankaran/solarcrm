<?php
/**
 * Background job queue (per workspace). Email and webhook calls are queued so pages and API calls stay fast,
 * and failures are retried with back-off (2, 4, 8, 16 minutes) before a job is marked failed.
 * The queue is worked by cron.php.
 */

function job_push(string $type, array $payload, int $delaySeconds = 0): void
{
    q('INSERT INTO jobs (type, payload, run_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))',
        [$type, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), max(0, $delaySeconds)]);
}

/** Work through due jobs for the current workspace. Only one worker runs per workspace at a time. */
function jobs_run(int $limit = 100, int $maxSeconds = 45): array
{
    $lock = 'solarcrm_jobs_' . tenant()['db_name'];
    if (!(int)val('SELECT GET_LOCK(?, 0)', [$lock])) return ['done' => 0, 'failed' => 0, 'retry' => 0, 'busy' => 1];
    $stats = ['done' => 0, 'failed' => 0, 'retry' => 0, 'busy' => 0];
    $start = microtime(true);
    try {
        foreach (rows("SELECT * FROM jobs WHERE status = 'pending' AND run_at <= NOW() ORDER BY id LIMIT " . (int)$limit) as $job) {
            if (microtime(true) - $start > $maxSeconds) break;
            $err = null;
            try {
                $ok = job_handle($job, $err);
            } catch (Throwable $ex) {
                $ok = false;
                $err = $ex->getMessage();
            }
            $attempts = (int)$job['attempts'] + 1;
            if ($ok) {
                q("UPDATE jobs SET status = 'done', attempts = ?, done_at = NOW(), last_error = NULL WHERE id = ?", [$attempts, $job['id']]);
                $stats['done']++;
            } elseif ($attempts >= 5) {
                q("UPDATE jobs SET status = 'failed', attempts = ?, last_error = ? WHERE id = ?", [$attempts, mb_substr((string)$err, 0, 490), $job['id']]);
                $stats['failed']++;
                audit('Background job failed: ' . $job['type'], null, null, mb_substr((string)$err, 0, 240), null, 'system');
            } else {
                q('UPDATE jobs SET attempts = ?, last_error = ?, run_at = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id = ?',
                    [$attempts, mb_substr((string)$err, 0, 490), 2 ** $attempts, $job['id']]);
                $stats['retry']++;
            }
        }
        q("DELETE FROM jobs WHERE status = 'done' AND done_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
    } finally {
        val('SELECT RELEASE_LOCK(?)', [$lock]);
    }
    return $stats;
}

function job_handle(array $job, ?string &$err): bool
{
    $p = json_decode((string)$job['payload'], true) ?: [];
    switch ($job['type']) {
        case 'email':
            return smtp_send((string)($p['to'] ?? ''), (string)($p['subject'] ?? ''), (string)($p['body'] ?? ''), $err);
        case 'webhook':
            return webhook_deliver($p, (int)$job['attempts'] + 1, $err);
        case 'http':
            [$ok, $code, $body] = http_post_json((string)($p['url'] ?? ''), $p['payload'] ?? [], [], $err);
            return $ok;
    }
    $err = 'Unknown job type ' . $job['type'];
    return false;
}

/** Is this URL safe for the server to call? Blocks local and private network addresses (SSRF protection). */
function url_is_public(string $url, ?string &$ip = null): bool
{
    $parts = parse_url($url);
    if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) return false;
    $host = trim($parts['host'], '[]');
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    if (!$ips) return false;
    $ip = $ips[0];
    if ((string)ALLOW_PRIVATE_WEBHOOKS === '1') return true;
    foreach ($ips as $candidate) {
        if (!filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
    }
    return true;
}

/** POST JSON. Returns [success, http status, response body]. */
function http_post_json(string $url, $payload, array $headers, ?string &$err, ?string $body = null): array
{
    $ip = null;
    if (!url_is_public($url, $ip)) {
        $err = 'The URL is not allowed (it must be a public http or https address).';
        return [false, 0, ''];
    }
    $body ??= json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $headers = array_merge(['Content-Type: application/json', 'User-Agent: SolarCRM-Webhooks/' . APP_VERSION], $headers);
    if (!function_exists('curl_init')) {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => 10, 'ignore_errors' => true, 'follow_location' => 0]]);
        $resp = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $code = (int)$m[1];
        if ($code < 200 || $code >= 300) $err = 'HTTP ' . $code;
        return [$code >= 200 && $code < 300, $code, (string)$resp];
    }
    $parts = parse_url($url);
    $port = $parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        // Pin the address that passed the public-address check, so DNS cannot be switched afterwards.
        CURLOPT_RESOLVE => [trim($parts['host'], '[]') . ':' . $port . ':' . $ip],
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($resp === false) $err = curl_error($ch);
    elseif ($code < 200 || $code >= 300) $err = 'HTTP ' . $code;
    curl_close($ch);
    return [$resp !== false && $code >= 200 && $code < 300, $code, (string)$resp];
}
