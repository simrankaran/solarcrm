<?php
/**
 * Outgoing email over SMTP (STARTTLS or SSL, AUTH LOGIN), configured per workspace under Settings → Email.
 * Set the SMTP host to "log" to write messages to a file instead of sending them (for testing).
 */

function smtp_send(string $to, string $subject, string $body, ?string &$err = null): bool
{
    $to = trim($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $err = 'Invalid recipient address: ' . $to;
        return false;
    }
    $host = setting('smtp_host');
    $fromEmail = setting('smtp_from_email', setting('company_email'));
    $fromName = setting('smtp_from_name', setting('company_name', APP_NAME));
    if ($host === '') {
        $err = 'Email is not set up. Add SMTP details under Settings → Email.';
        return false;
    }
    $subject = str_replace(["\r", "\n"], ' ', $subject);
    if ($host === 'log') {
        $line = date('c') . "\nTo: $to\nFrom: $fromName <$fromEmail>\nSubject: $subject\n\n$body\n" . str_repeat('-', 60) . "\n";
        return file_put_contents(tenant_dir() . '/mail.log', $line, FILE_APPEND | LOCK_EX) !== false;
    }
    if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        $err = 'Set a valid "From" address under Settings → Email.';
        return false;
    }
    $port = (int)setting('smtp_port', '587');
    $secure = setting('smtp_secure', 'tls');
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
    $fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        $err = "Cannot connect to $host:$port ($errstr)";
        return false;
    }
    stream_set_timeout($fp, 20);
    try {
        smtp_expect($fp, null, [220]);
        $helo = preg_replace('/[^A-Za-z0-9.-]/', '', parse_url(base_url(), PHP_URL_HOST) ?: 'localhost');
        smtp_expect($fp, "EHLO $helo", [250]);
        if ($secure === 'tls') {
            smtp_expect($fp, 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('TLS negotiation failed.');
            smtp_expect($fp, "EHLO $helo", [250]);
        }
        $user = setting('smtp_user');
        if ($user !== '') {
            smtp_expect($fp, 'AUTH LOGIN', [334], 'Authentication');
            smtp_expect($fp, base64_encode($user), [334], 'Authentication (user name)');
            smtp_expect($fp, base64_encode(setting('smtp_pass')), [235], 'Authentication (password)');
        }
        smtp_expect($fp, "MAIL FROM:<$fromEmail>", [250]);
        smtp_expect($fp, "RCPT TO:<$to>", [250, 251]);
        smtp_expect($fp, 'DATA', [354]);
        $headers = [
            'Date: ' . date('r'),
            'From: ' . mb_encode_mimeheader($fromName, 'UTF-8') . " <$fromEmail>",
            "To: <$to>",
            'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8'),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $helo . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
        $data = implode("\r\n", $headers) . "\r\n\r\n" . rtrim(chunk_split(base64_encode($body), 76, "\r\n")) . "\r\n.";
        smtp_expect($fp, $data, [250], 'Message delivery');
        fwrite($fp, "QUIT\r\n");
        return true;
    } catch (Throwable $ex) {
        $err = $ex->getMessage();
        return false;
    } finally {
        fclose($fp);
    }
}

/** Send one SMTP command (or none) and check the reply code. Multi-line replies are read fully. */
function smtp_expect($fp, ?string $command, array $codes, ?string $label = null): string
{
    if ($command !== null) fwrite($fp, $command . "\r\n");
    $reply = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $reply .= $line;
        if (strlen($line) < 4 || $line[3] !== '-') break;
    }
    $code = (int)substr($reply, 0, 3);
    if (!in_array($code, $codes, true)) {
        // Never echo credentials or message content back into error messages.
        $shown = $label ?? ($command === null ? 'Connection' : strtok($command, ' :'));
        throw new RuntimeException("$shown failed: " . trim($reply ?: 'no reply from server'));
    }
    return $reply;
}
