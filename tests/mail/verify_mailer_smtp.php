<?php

declare(strict_types=1);

// The license server's code / receipt emails through the shop's mailbox (SMTP) when there is no
// Brevo key - owner, 2026-12-19: "I'm not able to register an account or login ... unable to send
// email code" (no Brevo key on NameCrane: every code email failed). Uses a fake SMTP server; nothing
// here contacts a real mail server.
// Run: C:/xampp/php/php.exe tests/mail/verify_mailer_smtp.php

require __DIR__ . '/../../app/Services/SmtpClient.php';
require __DIR__ . '/../../app/Services/Mailer.php';

use License\Services\Mailer;

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    if (!$ok) {
        $failures++;
    }
}

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nexapos_lic_smtp_' . bin2hex(random_bytes(4));
mkdir($tmp);
register_shutdown_function(static function () use ($tmp): void {
    foreach (glob($tmp . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($tmp);
});

$servers = [];
function startServer(string $auth, string $user, string $pass): array
{
    global $tmp, $servers;
    $port = random_int(30000, 39999);
    $out = $tmp . '/mail_' . $port . '.jsonl';
    $cmd = [PHP_BINARY, __DIR__ . '/fake_smtp_server.php', 'plain', (string) $port, $out, $auth, $user, $pass, ''];
    $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    stream_set_blocking($pipes[1], false);
    $deadline = microtime(true) + 8;
    while (microtime(true) < $deadline) {
        if (str_contains((string) fgets($pipes[1]), 'READY')) {
            $servers[] = [$process, $pipes];
            return ['port' => $port, 'out' => $out];
        }
        usleep(50000);
    }
    throw new RuntimeException('fake SMTP server did not start: ' . stream_get_contents($pipes[2]));
}
register_shutdown_function(static function () use (&$servers): void {
    foreach ($servers as [$process]) {
        @proc_terminate($process);
        @proc_close($process);
    }
});

function received(string $out): array
{
    return array_values(array_filter(array_map(
        static fn (string $line) => json_decode($line, true),
        is_file($out) ? file($out, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : []
    ), static fn ($event) => is_array($event) && isset($event['data'])));
}

function header_of(string $data, string $name): string
{
    $head = preg_replace('/\r\n[ \t]+/', ' ', explode("\r\n\r\n", $data, 2)[0]);
    foreach (explode("\r\n", $head) as $line) {
        if (stripos($line, $name . ': ') === 0) {
            return substr($line, strlen($name) + 2);
        }
    }
    return '';
}

/** @return array<string,string> content type => decoded body */
function parts_of(string $data): array
{
    [$head, $body] = explode("\r\n\r\n", $data, 2);
    $type = header_of($data, 'Content-Type');
    if (!preg_match('/boundary="([^"]+)"/', $type, $m)) {
        return [strtok($type, ';') => (string) base64_decode($body)];
    }
    $parts = [];
    foreach (explode('--' . $m[1], $body) as $chunk) {
        $chunk = ltrim($chunk, "\r\n");
        if ($chunk === '' || str_starts_with($chunk, '--')) {
            continue;
        }
        [$partHead, $partBody] = explode("\r\n\r\n", $chunk, 2) + ['', ''];
        preg_match('/Content-Type: ([^;\r\n]+)/', $partHead, $t);
        check(str_contains($partHead, 'Content-Transfer-Encoding: base64'), 'each part is base64 (' . ($t[1] ?? '?') . ')');
        $parts[$t[1] ?? '?'] = (string) base64_decode(trim($partBody));
    }
    return $parts;
}

$user = 'support@nexapos.test';
$pass = 'S3cret-Pa$$w0rd!';

// --- the config file: mail.local.php in the same format as the sync server's support.local.php
$s = startServer('both', $user, $pass);
$configDir = $tmp . '/config';
@mkdir($configDir);
copy(__DIR__ . '/../../config/license.php', $configDir . '/license.php');
file_put_contents($configDir . '/mail.local.php', '<?php return ' . var_export([
    'support_email_from' => 'support@nexapos.test',
    'smtp_host' => '127.0.0.1',
    'smtp_port' => $s['port'],
    'smtp_secure' => 'none',
    'smtp_user' => $user,
    'smtp_pass' => $pass,
], true) . ';');
putenv('BREVO_API_KEY');
putenv('MAIL_FROM');
$config = require $configDir . '/license.php';
check(($config['mail_from'] ?? '') === 'support@nexapos.test', 'mail.local.php: its support_email_from becomes the sender');
check(($config['smtp']['host'] ?? '') === '127.0.0.1' && ($config['smtp']['user'] ?? '') === $user, 'mail.local.php: its smtp_* settings are read');
check(($config['brevo_api_key'] ?? 'x') === '', 'no Brevo key (as on NameCrane)');

// --- a website code email: HTML + plain text, the right sender, subject and recipient
$text = "Your NexaPOS code is: 0427\n\nType it on nexapos.cc to confirm this is your email.";
$html = '<p>Your NexaPOS code is: <b>0427</b></p><p>café €</p>';
$threw = null;
try {
    (new Mailer($config))->send('visitor@example.com', 'Your NexaPOS code: 0427', $text, $html);
} catch (Throwable $e) {
    $threw = $e->getMessage();
}
check($threw === null, 'a code email with no Brevo key goes out through the mailbox' . ($threw ? " ($threw)" : ''));
$mails = received($s['out']);
check(count($mails) === 1, 'exactly one message reached the mail server');
$mail = $mails[0] ?? ['data' => "x\r\n\r\n", 'to' => [], 'from' => ''];
check(($mail['from'] ?? '') === 'support@nexapos.test' && ($mail['to'] ?? []) === ['visitor@example.com'], 'envelope: from the mailbox, to the visitor');
check(header_of($mail['data'], 'Subject') === 'Your NexaPOS code: 0427', 'subject is right');
check(header_of($mail['data'], 'From') === 'NexaPOS <support@nexapos.test>', 'From shows NexaPOS and the mailbox');
check(header_of($mail['data'], 'Reply-To') === 'support@nexapos.test', 'with no reply address given, replies go to the mailbox');
check(str_starts_with(header_of($mail['data'], 'Content-Type'), 'multipart/alternative; boundary="nexapos-'), 'HTML + text: multipart/alternative');
$parts = parts_of($mail['data']);
check(($parts['text/plain'] ?? null) === $text, 'the plain-text part arrives intact');
check(($parts['text/html'] ?? null) === $html, 'the HTML part arrives intact (UTF-8 too)');

// --- a receipt: a reply address (the owner's) is used; text only works too
(new Mailer($config))->send('buyer@example.com', 'Your NexaPOS receipt', 'Thank you.', null, 'owner@example.com');
$mail = received($s['out'])[1] ?? ['data' => "x\r\n\r\n"];
check(header_of($mail['data'], 'Reply-To') === 'owner@example.com', 'a given reply address is used');
check(str_starts_with(header_of($mail['data'], 'Content-Type'), 'text/plain') && (parts_of($mail['data'])['text/plain'] ?? '') === 'Thank you.', 'text only: a plain text message');

// --- refused before anything is sent: header injection and bad addresses
$before = count(received($s['out']));
foreach ([
    ['to' => "a@example.com\r\nBcc: x@example.com", 'subject' => 's', 'reply' => null, 'what' => 'a recipient carrying a header'],
    ['to' => 'a@example.com', 'subject' => "s\r\nBcc: x@example.com", 'reply' => null, 'what' => 'a subject carrying a header'],
    ['to' => 'a@example.com', 'subject' => 's', 'reply' => "o@example.com\r\nBcc: x@example.com", 'what' => 'a reply address carrying a header'],
    ['to' => 'not-an-address', 'subject' => 's', 'reply' => null, 'what' => 'an invalid recipient'],
] as $case) {
    $refused = false;
    try {
        (new Mailer($config))->send($case['to'], $case['subject'], 'x', null, $case['reply']);
    } catch (RuntimeException) {
        $refused = true;
    }
    check($refused, 'refused: ' . $case['what']);
}
check(count(received($s['out'])) === $before, 'none of the refused messages reached the server');

// --- the mailbox refuses the password: an exception (so the caller says "could not be emailed"), no password in it
$badConfig = $config;
$badConfig['smtp']['pass'] = 'wrong-password';
$reason = '';
try {
    (new Mailer($badConfig))->send('visitor@example.com', 'code', 'x');
} catch (RuntimeException $e) {
    $reason = $e->getMessage();
}
check(str_contains($reason, '535'), 'a refused sign-in throws, naming the 535 refusal');
check(!str_contains($reason, 'wrong-password') && !str_contains($reason, $pass) && !preg_match('/[A-Za-z0-9+\/=]{16,}/', $reason), 'the reason holds no password, plain or encoded');

// --- a Brevo key, when there is one, is still used first (nothing goes to the mailbox)
$brevoConfig = $config;
$brevoConfig['brevo_api_key'] = 'fake-brevo-key';
$brevoConfig['brevo_base_url'] = 'http://127.0.0.1:9';
$before = count(received($s['out']));
$reason = '';
try {
    (new Mailer($brevoConfig))->send('visitor@example.com', 'code', 'x');
} catch (RuntimeException $e) {
    $reason = $e->getMessage();
}
check(str_contains($reason, 'Brevo') && count(received($s['out'])) === $before, 'with a Brevo key, Brevo is used (unchanged behaviour)');

// --- nothing configured: the same "not configured" failure as before
$reason = '';
try {
    (new Mailer(['brevo_api_key' => '', 'mail_from' => '', 'smtp' => []]))->send('visitor@example.com', 'code', 'x');
} catch (RuntimeException $e) {
    $reason = $e->getMessage();
}
check(str_contains($reason, 'Mail is not configured'), 'nothing configured: "Mail is not configured"');

// --- without mail.local.php the config is exactly as before (no mailbox)
unlink($configDir . '/mail.local.php');
$plain = require $configDir . '/license.php';
check(($plain['smtp'] ?? null) === [] && ($plain['mail_from'] ?? 'x') === '', 'no mail.local.php: no mailbox, no sender (as before)');

echo $failures === 0 ? "\nAll license mail checks passed.\n" : "\n$failures license mail check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
