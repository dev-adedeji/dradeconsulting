<?php
/**
 * Drade Consulting - SMTP mailer and email templates.
 *
 * Hand-rolled SMTP over stream_socket_client: no Composer, no PHPMailer.
 * Supports implicit TLS ("ssl") and STARTTLS ("tls"), plus AUTH LOGIN.
 * On any failure it logs to the private mail log and returns false; it never
 * throws and never exposes transport details to the caller.
 */

declare(strict_types=1);

/**
 * Append a line to the private mail log (best effort).
 */
function drade_mail_log(string $message): void
{
    $line = '[' . date('c') . '] ' . $message . PHP_EOL;
    $dir  = drade_private_dir();

    if ($dir !== null) {
        @file_put_contents($dir . '/mail.log', $line, FILE_APPEND | LOCK_EX);
        return;
    }

    error_log('[drade-mail] ' . $message);
}

/**
 * Read one SMTP reply (handles multi-line "250-..." continuations).
 *
 * @param resource $fp
 * @return array{code:int,text:string}
 */
function drade_smtp_read($fp): array
{
    $text = '';
    $code = 0;

    for ($i = 0; $i < 100; $i++) {
        $line = fgets($fp, 515);
        if ($line === false) {
            break;
        }
        $text .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') {
            $code = (int) substr($line, 0, 3);
            break;
        }
    }

    return ['code' => $code, 'text' => trim($text)];
}

/**
 * Send a raw SMTP command and read the reply.
 *
 * @param resource $fp
 * @return array{code:int,text:string}
 */
function drade_smtp_cmd($fp, string $command): array
{
    fwrite($fp, $command . "\r\n");
    return drade_smtp_read($fp);
}

/**
 * Encode an email address (with optional display name) for a header.
 */
function drade_mail_address(string $email, ?string $name = null): string
{
    $email = trim($email);
    if ($name === null || trim($name) === '') {
        return $email;
    }

    return drade_mail_encode_header(trim($name)) . ' <' . $email . '>';
}

/**
 * RFC 2047 encode a header value when it contains non-ASCII bytes.
 */
function drade_mail_encode_header(string $value): string
{
    if (preg_match('/[\x80-\xFF]/', $value) === 1) {
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    return $value;
}

/**
 * Send an email via SMTP.
 *
 * @param string      $to        Recipient address.
 * @param string      $subject   Subject line.
 * @param string      $bodyText  Plain-text body (always sent).
 * @param string|null $replyTo   Optional Reply-To address.
 * @param string|null $bodyHtml  Optional HTML alternative.
 *
 * @return bool True when the message was accepted by the server.
 */
function drade_send_mail(
    string $to,
    string $subject,
    string $bodyText,
    ?string $replyTo = null,
    ?string $bodyHtml = null
): bool {
    try {
        $config = drade_config();

        $host   = trim((string) ($config['smtp_host'] ?? ''));
        $port   = (int) ($config['smtp_port'] ?? 0);
        $user   = (string) ($config['smtp_user'] ?? '');
        $pass   = (string) ($config['smtp_pass'] ?? '');
        $secure = strtolower(trim((string) ($config['smtp_secure'] ?? '')));

        if ($host === '' || strpos($host, 'CHANGE_ME') !== false) {
            drade_mail_log('SMTP not configured; dropping message to ' . $to);
            return false;
        }

        $to = trim($to);
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            drade_mail_log('Invalid recipient address; dropping message.');
            return false;
        }

        $from = drade_setting('booking_email', '');
        if ($from === null || trim((string) $from) === '' || strpos((string) $from, 'CHANGE_ME') !== false) {
            $from = (string) ($config['booking_email'] ?? '');
        }
        $from = trim((string) $from);
        if ($from === '' || strpos($from, 'CHANGE_ME') !== false || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            drade_mail_log('No valid From address configured; dropping message.');
            return false;
        }

        // Default ports per transport when not explicitly configured.
        if ($port <= 0) {
            $port = ($secure === 'ssl') ? 465 : (($secure === 'tls') ? 587 : 25);
        }

        $transport = ($secure === 'ssl') ? 'ssl://' : '';
        $remote    = $transport . $host . ':' . $port;

        $context = stream_context_create([
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'SNI_enabled'      => true,
            ],
        ]);

        $fp = @stream_socket_client(
            $remote,
            $errno,
            $errstr,
            20,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if ($fp === false) {
            drade_mail_log('SMTP connect failed (' . $errno . '): ' . $errstr);
            return false;
        }

        stream_set_timeout($fp, 20);

        if (!drade_mail_converse($fp, $secure, $host, $user, $pass, $from, $to, $subject, $bodyText, $bodyHtml, $replyTo)) {
            @fclose($fp);
            return false;
        }

        // Polite QUIT, ignore reply.
        @fwrite($fp, "QUIT\r\n");
        @fclose($fp);
        return true;
    } catch (Throwable $e) {
        drade_mail_log('SMTP exception: ' . $e->getMessage());
        return false;
    }
}

/**
 * Drive the SMTP conversation once a socket is open.
 *
 * Kept separate so the caller owns socket lifecycle/cleanup.
 *
 * @param resource $fp
 */
function drade_mail_converse(
    $fp,
    string $secure,
    string $host,
    string $user,
    string $pass,
    string $from,
    string $to,
    string $subject,
    string $bodyText,
    ?string $bodyHtml,
    ?string $replyTo
): bool {
    $greeting = drade_smtp_read($fp);
    if ($greeting['code'] !== 220) {
        drade_mail_log('SMTP bad greeting: ' . $greeting['text']);
        return false;
    }

    $ehlo = drade_smtp_cmd($fp, 'EHLO ' . drade_mail_ehlo_name());
    if ($ehlo['code'] !== 250) {
        drade_mail_log('SMTP EHLO failed: ' . $ehlo['text']);
        return false;
    }

    if ($secure === 'tls') {
        $starttls = drade_smtp_cmd($fp, 'STARTTLS');
        if ($starttls['code'] !== 220) {
            drade_mail_log('SMTP STARTTLS refused: ' . $starttls['text']);
            return false;
        }
        $crypto = STREAM_CRYPTO_METHOD_TLS_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
            $crypto |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        }
        if (@stream_socket_enable_crypto($fp, true, $crypto) !== true) {
            drade_mail_log('SMTP TLS negotiation failed.');
            return false;
        }
        $ehlo = drade_smtp_cmd($fp, 'EHLO ' . drade_mail_ehlo_name());
        if ($ehlo['code'] !== 250) {
            drade_mail_log('SMTP EHLO (post-TLS) failed: ' . $ehlo['text']);
            return false;
        }
    }

    if ($user !== '' && $pass !== '' && strpos($user, 'CHANGE_ME') === false) {
        $auth = drade_smtp_cmd($fp, 'AUTH LOGIN');
        if ($auth['code'] !== 334) {
            drade_mail_log('SMTP AUTH not accepted: ' . $auth['text']);
            return false;
        }
        $u = drade_smtp_cmd($fp, base64_encode($user));
        if ($u['code'] !== 334) {
            drade_mail_log('SMTP username rejected.');
            return false;
        }
        $p = drade_smtp_cmd($fp, base64_encode($pass));
        if ($p['code'] !== 235) {
            drade_mail_log('SMTP authentication failed.');
            return false;
        }
    }

    $mailFrom = drade_smtp_cmd($fp, 'MAIL FROM:<' . $from . '>');
    if ($mailFrom['code'] !== 250) {
        drade_mail_log('SMTP MAIL FROM failed: ' . $mailFrom['text']);
        return false;
    }

    $rcpt = drade_smtp_cmd($fp, 'RCPT TO:<' . $to . '>');
    if ($rcpt['code'] !== 250 && $rcpt['code'] !== 251) {
        drade_mail_log('SMTP RCPT TO failed: ' . $rcpt['text']);
        return false;
    }

    $data = drade_smtp_cmd($fp, 'DATA');
    if ($data['code'] !== 354) {
        drade_mail_log('SMTP DATA refused: ' . $data['text']);
        return false;
    }

    $message = drade_mail_build_message($from, $to, $subject, $bodyText, $bodyHtml, $replyTo);
    fwrite($fp, $message . "\r\n.\r\n");

    $result = drade_smtp_read($fp);
    if ($result['code'] !== 250) {
        drade_mail_log('SMTP message rejected: ' . $result['text']);
        return false;
    }

    return true;
}

/**
 * Build a local EHLO hostname (falls back to a syntactically valid name).
 */
function drade_mail_ehlo_name(): string
{
    $host = (string) ($_SERVER['SERVER_NAME'] ?? '');
    if ($host === '' || strpos($host, 'CHANGE_ME') !== false) {
        $host = 'dradeconsulting.com.ng';
    }

    return preg_replace('/[^A-Za-z0-9.\-]/', '', $host) ?: 'localhost';
}

/**
 * Assemble an RFC 5322 message, choosing multipart when HTML is supplied.
 */
function drade_mail_build_message(
    string $from,
    string $to,
    string $subject,
    string $bodyText,
    ?string $bodyHtml,
    ?string $replyTo
): string {
    $eol        = "\r\n";
    $boundary   = 'drade_' . bin2hex(random_bytes(12));
    $hasHtml    = is_string($bodyHtml) && trim($bodyHtml) !== '';

    $headers   = [];
    $headers[] = 'Date: ' . date('r');
    $headers[] = 'From: ' . drade_mail_address($from, 'Drade Consulting');
    $headers[] = 'To: ' . $to;
    $headers[] = 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . drade_mail_ehlo_name() . '>';
    $headers[] = 'Subject: ' . drade_mail_encode_header($subject);
    $headers[] = 'MIME-Version: 1.0';

    if ($replyTo !== null && trim($replyTo) !== '' && filter_var(trim($replyTo), FILTER_VALIDATE_EMAIL)) {
        $headers[] = 'Reply-To: ' . trim($replyTo);
    }

    if ($hasHtml) {
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
        $body  = '--' . $boundary . $eol;
        $body .= 'Content-Type: text/plain; charset=UTF-8' . $eol;
        $body .= 'Content-Transfer-Encoding: base64' . $eol . $eol;
        $body .= chunk_split(base64_encode(drade_mail_dot_stuff($bodyText))) . $eol;
        $body .= '--' . $boundary . $eol;
        $body .= 'Content-Type: text/html; charset=UTF-8' . $eol;
        $body .= 'Content-Transfer-Encoding: base64' . $eol . $eol;
        $body .= chunk_split(base64_encode(drade_mail_dot_stuff($bodyHtml))) . $eol;
        $body .= '--' . $boundary . '--';
    } else {
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: base64';
        $body      = chunk_split(base64_encode(drade_mail_dot_stuff($bodyText)));
    }

    // Header lines must be CRLF-terminated; then a blank line separates body.
    return implode($eol, $headers) . $eol . $eol . $body;
}

/**
 * Guard against SMTP dot-stuffing: a line starting with "." must be doubled.
 */
function drade_mail_dot_stuff(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace('/^\./m', '..', $text) ?? $text;
    return str_replace("\n", "\r\n", $text);
}

/**
 * Build an HTML email body using the site's dark/gold palette (inline styles).
 *
 * @param string                    $heading Email heading.
 * @param array<string,string>      $rows    Label => value detail rows.
 * @param string                    $intro   Optional lead paragraph.
 * @param string                    $paymentUrl Optional checkout URL.
 */
function drade_email_template(string $heading, array $rows, string $intro = '', string $paymentUrl = ''): string
{
    $gold  = '#d7b36a';
    $dark  = '#0d0f10';
    $card  = '#1a1c1c';
    $line  = '#363635';
    $paper = '#f5f0e6';
    $muted = '#a5a59f';

    $html  = '<!doctype html><html lang="en"><head><meta charset="utf-8">';
    $html .= '<meta name="viewport" content="width=device-width,initial-scale=1">';
    $html .= '<title>' . drade_h($heading) . '</title></head>';
    $html .= '<body style="margin:0;padding:24px;background:' . $dark . ';color:' . $paper . ';'
        . 'font-family:system-ui,-apple-system,Segoe UI,Helvetica,Arial,sans-serif;">';
    $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center">';
    $html .= '<table role="presentation" width="600" cellpadding="0" cellspacing="0" '
        . 'style="max-width:600px;width:100%;background:' . $card . ';border:1px solid ' . $line . ';">';
    $html .= '<tr><td style="padding:28px 30px;border-bottom:1px solid ' . $line . ';">';
    $html .= '<div style="font-size:11px;letter-spacing:.24em;font-weight:800;color:' . $gold . ';">DRADE CONSULTING</div>';
    $html .= '<div style="font-size:22px;font-weight:700;color:' . $paper . ';margin-top:8px;">' . drade_h($heading) . '</div>';
    $html .= '</td></tr>';

    $html .= '<tr><td style="padding:26px 30px;">';
    if (trim($intro) !== '') {
        $html .= '<p style="margin:0 0 20px;font-size:14px;line-height:1.7;color:' . $paper . ';">'
            . drade_h($intro) . '</p>';
    }

    if ($rows !== []) {
        $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">';
        foreach ($rows as $label => $value) {
            $html .= '<tr>';
            $html .= '<td style="padding:9px 0;border-bottom:1px solid ' . $line . ';font-size:12px;'
                . 'font-weight:700;color:' . $muted . ';vertical-align:top;width:40%;">' . drade_h((string) $label) . '</td>';
            $html .= '<td style="padding:9px 0;border-bottom:1px solid ' . $line . ';font-size:14px;'
                . 'color:' . $paper . ';vertical-align:top;">' . drade_h((string) $value) . '</td>';
            $html .= '</tr>';
        }
        $html .= '</table>';
    }

    if (in_array(parse_url($paymentUrl, PHP_URL_SCHEME), ['http', 'https'], true)) {
        $html .= '<p style="margin:24px 0 0;"><a href="' . drade_h($paymentUrl)
            . '" style="display:inline-block;padding:12px 20px;border-radius:6px;background:' . $gold
            . ';color:' . $dark . ';font-weight:700;text-decoration:none;">Pay for your booking</a></p>';
    }

    $html .= '</td></tr>';
    $html .= '<tr><td style="padding:18px 30px;border-top:1px solid ' . $line . ';font-size:11px;color:' . $muted . ';">';
    $html .= 'Drade Consulting &middot; Abuja, Nigeria';
    $html .= '</td></tr>';
    $html .= '</table></td></tr></table></body></html>';

    return $html;
}

/**
 * Build a plain-text companion for a template, for clients without HTML.
 *
 * @param array<string,string> $rows
 */
function drade_email_text(string $heading, array $rows, string $intro = ''): string
{
    $lines   = [];
    $lines[] = 'DRADE CONSULTING';
    $lines[] = strtoupper($heading);
    $lines[] = str_repeat('=', max(8, strlen($heading)));

    if (trim($intro) !== '') {
        $lines[] = '';
        $lines[] = trim($intro);
    }

    if ($rows !== []) {
        $lines[] = '';
        foreach ($rows as $label => $value) {
            $lines[] = $label . ': ' . $value;
        }
    }

    $lines[] = '';
    $lines[] = '--';
    $lines[] = 'Drade Consulting, Abuja, Nigeria';

    return implode("\n", $lines) . "\n";
}
