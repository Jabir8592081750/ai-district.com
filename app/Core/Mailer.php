<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Minimal mailer for system mail (verification, password reset).
 * This is NOT used for client email: client replies only ever go to Outlook Drafts.
 * Drivers: "smtp" (Hostinger SMTP, SSL/465) or "mail" (PHP mail()).
 */
final class Mailer
{
    /** @return array{ok:bool,error?:string} */
    public static function send(string $to, string $subject, string $textBody): array
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Invalid recipient address.'];
        }
        $from = (string) Env::get('MAIL_FROM_ADDRESS', 'ali@ai-district.com');
        $fromName = (string) Env::get('MAIL_FROM_NAME', 'AI District');
        $subject = str_replace(["\r", "\n"], '', $subject);

        try {
            $result = Env::get('MAIL_DRIVER', 'mail') === 'smtp'
                ? self::smtp($from, $fromName, $to, $subject, $textBody)
                : self::phpMail($from, $fromName, $to, $subject, $textBody);
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => $e->getMessage()];
        }
        if (!$result['ok']) {
            Log::error('System mail failed', ['to_domain' => substr(strrchr($to, '@') ?: '', 1), 'error' => $result['error'] ?? '']);
        }
        return $result;
    }

    private static function headers(string $from, string $fromName, string $to, string $subject): array
    {
        return [
            'From' => sprintf('"%s" <%s>', addslashes($fromName), $from),
            'To' => $to,
            'Subject' => '=?UTF-8?B?' . base64_encode($subject) . '?=',
            'Date' => date(DATE_RFC2822),
            'Message-ID' => '<' . bin2hex(random_bytes(12)) . '@' . (substr(strrchr($from, '@') ?: '@localhost', 1)) . '>',
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'base64',
        ];
    }

    private static function phpMail(string $from, string $fromName, string $to, string $subject, string $body): array
    {
        $h = self::headers($from, $fromName, $to, $subject);
        unset($h['To'], $h['Subject']);
        $headerStr = implode("\r\n", array_map(fn($k, $v) => "$k: $v", array_keys($h), $h));
        $ok = mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', chunk_split(base64_encode($body)), $headerStr, '-f' . $from);
        return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'PHP mail() returned false.'];
    }

    private static function smtp(string $from, string $fromName, string $to, string $subject, string $body): array
    {
        $host = (string) Env::get('SMTP_HOST', 'smtp.hostinger.com');
        $port = Env::int('SMTP_PORT', 465);
        $enc = Env::get('SMTP_ENCRYPTION', 'ssl');
        $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            return ['ok' => false, 'error' => "SMTP connect failed: $errstr"];
        }
        stream_set_timeout($fp, 15);
        $expect = static function (array $codes) use ($fp): string {
            $resp = '';
            while (($line = fgets($fp, 515)) !== false) {
                $resp .= $line;
                if (isset($line[3]) && $line[3] === ' ') {
                    break;
                }
            }
            if (!in_array((int) substr($resp, 0, 3), $codes, true)) {
                throw new \RuntimeException('SMTP error: ' . trim(strtok($resp, "\n") ?: 'no response'));
            }
            return $resp;
        };
        $cmd = static function (string $c, array $codes) use ($fp, $expect): string {
            fwrite($fp, $c . "\r\n");
            return $expect($codes);
        };
        try {
            $expect([220]);
            $ehloHost = parse_url((string) Env::get('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost';
            $cmd("EHLO $ehloHost", [250]);
            if ($enc === 'tls') {
                $cmd('STARTTLS', [220]);
                stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                $cmd("EHLO $ehloHost", [250]);
            }
            $cmd('AUTH LOGIN', [334]);
            $cmd(base64_encode((string) Env::get('SMTP_USERNAME', $from)), [334]);
            $cmd(base64_encode((string) Env::get('SMTP_PASSWORD', '')), [235]);
            $cmd("MAIL FROM:<$from>", [250]);
            $cmd("RCPT TO:<$to>", [250, 251]);
            $cmd('DATA', [354]);
            $h = self::headers($from, $fromName, $to, $subject);
            $msg = implode("\r\n", array_map(fn($k, $v) => "$k: $v", array_keys($h), $h)) . "\r\n\r\n" . chunk_split(base64_encode($body));
            $cmd($msg . "\r\n.", [250]);
            $cmd('QUIT', [221]);
            return ['ok' => true];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } finally {
            fclose($fp);
        }
    }
}
