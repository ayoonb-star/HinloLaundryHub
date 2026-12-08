<?php

declare(strict_types=1);

require_once __DIR__ . '/Environment.php';

final class MailDeliveryException extends RuntimeException
{
    private string $phase;
    private ?int $smtpStatus;

    public function __construct(string $phase, ?int $smtpStatus = null)
    {
        $this->phase = preg_match('/^[a-z0-9-]{1,80}$/i', $phase) === 1
            ? $phase
            : 'unknown';
        $this->smtpStatus = $smtpStatus;
        parent::__construct('Mail delivery failed.');
    }

    public function diagnostic(): string
    {
        return $this->smtpStatus === null
            ? 'phase=' . $this->phase
            : 'phase=' . $this->phase . ', smtp_status=' . $this->smtpStatus;
    }
}

final class Mailer
{
    private array $config;

    public function __construct()
    {
        Environment::load();
        $this->config = [
            'host' => trim(Environment::get('SMTP_HOST')),
            'port' => (int) (Environment::get('SMTP_PORT') ?: '587'),
            'username' => Environment::get('SMTP_USERNAME'),
            'password' => Environment::get('SMTP_PASSWORD'),
            'encryption' => strtolower(trim(Environment::get('SMTP_ENCRYPTION') ?: 'tls')),
            'from_email' => trim(Environment::get('SMTP_FROM_EMAIL')),
            'from_name' => trim(Environment::get('SMTP_FROM_NAME') ?: 'Hinlo Laundry Hub'),
            'base_url' => rtrim(trim(Environment::get('APP_BASE_URL')), '/'),
        ];
    }

    public function send(string $to, string $subject, string $textBody): void
    {
        $this->assertReady($to);
        self::logEvent('smtp-send-started');

        $transport = $this->config['encryption'] === 'ssl'
            ? 'ssl://' . $this->config['host'] . ':' . $this->config['port']
            : 'tcp://' . $this->config['host'] . ':' . $this->config['port'];
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $this->config['host'],
                'SNI_enabled' => true,
            ],
        ]);
        $socket = @stream_socket_client(
            $transport,
            $errorNumber,
            $errorString,
            20,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if (!is_resource($socket)) {
            throw new MailDeliveryException('connect-' . max(0, (int) $errorNumber));
        }

        stream_set_timeout($socket, 20);
        try {
            $this->readResponse($socket, 'greeting', [220]);
            $this->command($socket, 'EHLO hinlo-laundry-hub', 'ehlo', [250]);

            if ($this->config['encryption'] === 'tls') {
                $this->command($socket, 'STARTTLS', 'starttls', [220]);
                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new MailDeliveryException('tls-handshake');
                }
                $this->command($socket, 'EHLO hinlo-laundry-hub', 'ehlo-tls', [250]);
            }

            $this->command($socket, 'AUTH LOGIN', 'auth-init', [334]);
            $this->command($socket, base64_encode($this->config['username']), 'auth-username', [334]);
            $this->command($socket, base64_encode($this->config['password']), 'auth-password', [235]);
            $this->command($socket, 'MAIL FROM:<' . $this->config['from_email'] . '>', 'mail-from', [250]);
            $this->command($socket, 'RCPT TO:<' . $to . '>', 'recipient', [250, 251]);
            $this->command($socket, 'DATA', 'data', [354]);

            $boundary = '=_hinlo_' . bin2hex(random_bytes(16));
            $escapedText = preg_replace('/(?m)^\./', '..', str_replace(["\r\n", "\r"], "\n", $textBody));
            if (!is_string($escapedText)) {
                throw new MailDeliveryException('message-encode');
            }
            $htmlText = nl2br(htmlspecialchars($textBody, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            $message = [
                'From: ' . $this->mailHeaderName($this->config['from_name'], $this->config['from_email']),
                'To: ' . $to,
                'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
                'Date: ' . date(DATE_RFC2822),
                'MIME-Version: 1.0',
                'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
                '',
                '--' . $boundary,
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
                '',
                $escapedText,
                '--' . $boundary,
                'Content-Type: text/html; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
                '',
                '<!doctype html><html><body>' . $htmlText . '</body></html>',
                '--' . $boundary . '--',
                '.',
            ];
            $this->write($socket, implode("\r\n", $message) . "\r\n", 'message-write');
            $this->readResponse($socket, 'message-accept', [250]);
            self::logEvent('smtp-server-accepted-message');
            $this->command($socket, 'QUIT', 'quit', [221]);
        } finally {
            fclose($socket);
        }
    }

    public function baseUrl(): string
    {
        $baseUrl = $this->config['base_url'];
        $parts = parse_url($baseUrl);
        if (
            $baseUrl === ''
            || filter_var($baseUrl, FILTER_VALIDATE_URL) === false
            || !is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || (isset($parts['path']) && !in_array($parts['path'], ['', '/'], true))
        ) {
            throw new MailDeliveryException('invalid-app-base-url');
        }

        return $baseUrl;
    }

    public function assertReady(string $recipient): void
    {
        $this->validateConfiguration($recipient);
        $this->baseUrl();
    }

    public static function logFailure(string $context, Throwable $exception): void
    {
        if (preg_match('/^[a-z][a-z0-9-]{0,79}$/', $context) !== 1) {
            $context = 'unknown';
        }
        $details = $exception instanceof MailDeliveryException
            ? $exception->diagnostic()
            : 'exception=' . get_class($exception);
        self::writeDiagnostic('Mail delivery failure [' . $context . ']: ' . $details);
    }

    private static function logEvent(string $event): void
    {
        self::writeDiagnostic('Customer authentication mail: ' . $event . '.');
    }

    private static function writeDiagnostic(string $message): void
    {
        $configuredLog = trim((string) ini_get('error_log'));
        if ($configuredLog === '' || self::isWritableLogDestination($configuredLog)) {
            if (@error_log($message)) {
                return;
            }
        }

        $applicationLog = dirname(__DIR__, 2)
            . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'logs'
            . DIRECTORY_SEPARATOR . 'customer-authentication.log';
        if (@file_put_contents($applicationLog, $message . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            @error_log('Customer authentication diagnostics could not be written.');
        }
    }

    private static function isWritableLogDestination(string $destination): bool
    {
        $directory = dirname($destination);
        return is_dir($directory)
            && is_writable($directory)
            && (!is_file($destination) || is_writable($destination));
    }

    private function validateConfiguration(string $to): void
    {
        $missing = [];
        foreach (['SMTP_HOST', 'SMTP_USERNAME', 'SMTP_PASSWORD', 'SMTP_FROM_EMAIL', 'APP_BASE_URL'] as $name) {
            if ($name === 'SMTP_HOST' && $this->config['host'] === '') {
                $missing[] = $name;
            } elseif ($name === 'SMTP_USERNAME' && $this->config['username'] === '') {
                $missing[] = $name;
            } elseif ($name === 'SMTP_PASSWORD' && $this->config['password'] === '') {
                $missing[] = $name;
            } elseif ($name === 'SMTP_FROM_EMAIL' && $this->config['from_email'] === '') {
                $missing[] = $name;
            } elseif ($name === 'APP_BASE_URL' && $this->config['base_url'] === '') {
                $missing[] = $name;
            }
        }
        if ($missing !== []) {
            throw new MailDeliveryException('missing-config-' . implode('-', $missing));
        }
        if (
            preg_match('/[\r\n\x00]/', $this->config['host']) === 1
            || $this->config['port'] < 1
            || $this->config['port'] > 65535
            || !in_array($this->config['encryption'], ['tls', 'ssl'], true)
            || filter_var($this->config['from_email'], FILTER_VALIDATE_EMAIL) === false
            || filter_var($to, FILTER_VALIDATE_EMAIL) === false
            || preg_match('/[\r\n\x00]/', $this->config['from_name']) === 1
        ) {
            throw new MailDeliveryException('invalid-smtp-config');
        }
    }

    private function mailHeaderName(string $name, string $email): string
    {
        return '=?UTF-8?B?' . base64_encode($name) . '?= <' . $email . '>';
    }

    private function command($socket, string $command, string $phase, array $expected): string
    {
        $this->write($socket, $command . "\r\n", $phase . '-write');
        return $this->readResponse($socket, $phase, $expected);
    }

    private function write($socket, string $data, string $phase): void
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $written = @fwrite($socket, substr($data, $offset));
            if (!is_int($written) || $written <= 0) {
                throw new MailDeliveryException($phase);
            }
            $offset += $written;
        }
    }

    private function readResponse($socket, string $phase, array $expected): string
    {
        $response = '';
        $status = null;
        do {
            $line = @fgets($socket, 515);
            if (!is_string($line)) {
                throw new MailDeliveryException($phase . '-read');
            }
            if (preg_match('/^([0-9]{3})([ -])/', $line, $matches) !== 1) {
                throw new MailDeliveryException($phase . '-protocol');
            }
            $lineStatus = (int) $matches[1];
            if ($status !== null && $lineStatus !== $status) {
                throw new MailDeliveryException($phase . '-protocol');
            }
            $status = $lineStatus;
            $response .= $line;
        } while ($matches[2] === '-');

        if (!in_array($status, $expected, true)) {
            throw new MailDeliveryException($phase, $status);
        }

        return $response;
    }
}
