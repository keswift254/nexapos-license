<?php

namespace License\Services;

/**
 * Sends mail via Brevo's HTTP API (https://api.brevo.com/v3/smtp/email)
 * over plain curl - same raw-curl pattern nexapos_platform's
 * PaystackClient already uses, no Composer/SDK. NOT raw SMTP: Render
 * blocks outbound traffic to SMTP ports (25/465/587) on free web
 * services entirely, confirmed by a real "Connection timed out" in
 * production logs after configuring real Outlook SMTP credentials -
 * this is a platform-level block, not a credentials problem, and it
 * applies to every SMTP provider equally. An HTTP API sidesteps it
 * completely since it's just a normal HTTPS POST on port 443, the same
 * port everything else in this app already uses.
 */
class Mailer
{
    private string $apiKey;
    private string $fromEmail;
    private string $fromName;
    private string $baseUrl;
    /** @var array<string,mixed> the NameCrane mailbox (see config/mail.local.php); used when there is no Brevo key */
    private array $smtp;

    public function __construct(array $config)
    {
        $this->apiKey = (string) $config['brevo_api_key'];
        $this->fromEmail = (string) $config['mail_from'];
        $this->fromName = (string) ($config['mail_from_name'] ?? 'NexaPOS');
        // Only ever changed to point the tests at a fake.
        $this->baseUrl = rtrim((string) ($config['brevo_base_url'] ?? 'https://api.brevo.com'), '/');
        $this->smtp = (array) ($config['smtp'] ?? []);
    }

    /**
     * $htmlBody is optional - when given, mail clients that render HTML
     * show it instead of $textBody, which then only serves as the
     * fallback (some clients, spam filters, and previews still read it).
     */
    public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null, ?string $replyTo = null): void
    {
        if ($this->fromEmail !== '' && $this->apiKey === '' && trim((string) ($this->smtp['host'] ?? '')) !== '') {
            $this->sendThroughMailbox($toEmail, $subject, $textBody, $htmlBody, $replyTo);
            return;
        }
        if ($this->apiKey === '' || $this->fromEmail === '') {
            throw new \RuntimeException('Mail is not configured (BREVO_API_KEY/MAIL_FROM, or the mailbox in config/mail.local.php).');
        }

        $payload = [
            'sender' => ['name' => $this->fromName, 'email' => $this->fromEmail],
            'to' => [['email' => $toEmail]],
            'subject' => $subject,
            'textContent' => $textBody,
        ];
        if ($htmlBody !== null) {
            $payload['htmlContent'] = $htmlBody;
        }
        // Where a reply goes, without the address being printed anywhere in the mail.
        if ($replyTo !== null && $replyTo !== '') {
            $payload['replyTo'] = ['email' => $replyTo, 'name' => $this->fromName];
        }

        $ch = curl_init($this->baseUrl . '/v3/smtp/email');
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => [
                'api-key: ' . $this->apiKey,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($payload),
        ]);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException("Could not reach Brevo: $error");
        }
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode >= 300) {
            $decoded = json_decode((string) $raw, true);
            $message = is_array($decoded) ? (string) ($decoded['message'] ?? $raw) : (string) $raw;
            throw new \RuntimeException("Brevo rejected the email (HTTP $httpCode): $message");
        }
    }

    /**
     * Sends through the shop's own mailbox over authenticated SMTP - the same way (and the
     * same mailbox settings) the sync server sends its support emails on NameCrane, whose
     * PHP mail() is refused. Added 2026-12-19: there was no Brevo key on NameCrane, so the
     * license server could not send any code email.
     */
    private function sendThroughMailbox(string $toEmail, string $subject, string $textBody, ?string $htmlBody, ?string $replyTo): void
    {
        if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL) || !filter_var($this->fromEmail, FILTER_VALIDATE_EMAIL)
            || preg_match('/[\r\n]/', $toEmail . $subject . $this->fromName . (string) $replyTo)) {
            throw new \RuntimeException('The email address or subject is not valid.');
        }
        $headers = [];
        if ($replyTo !== null && $replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $headers['Reply-To'] = $replyTo;
        }
        $secure = strtolower((string) ($this->smtp['secure'] ?? 'tls'));
        if (!in_array($secure, ['ssl', 'tls', 'none'], true)) {
            $secure = 'tls';
        }
        $host = trim((string) $this->smtp['host']);
        $port = (int) ($this->smtp['port'] ?? 0) ?: match ($secure) {
            'ssl' => 465,
            'tls' => 587,
            default => 25,
        };
        // This very server by the name "localhost": its certificate is for its public name.
        $local = in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true);
        $verify = array_key_exists('verify_peer', $this->smtp) ? (bool) $this->smtp['verify_peer'] : !$local;
        $client = new SmtpClient(
            $host,
            $port,
            $secure,
            (string) ($this->smtp['user'] ?? ''),
            (string) ($this->smtp['pass'] ?? ''),
            (int) ($this->smtp['timeout'] ?? 12) ?: 12,
            $verify,
        );
        if (!$client->send($this->fromEmail, $this->fromName, $toEmail, $subject, $textBody, $headers, $htmlBody)) {
            throw new \RuntimeException('The mailbox did not send the email: ' . $client->lastError);
        }
    }
}
