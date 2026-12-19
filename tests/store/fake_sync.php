<?php
// A stand-in for the sync server's store_inbox_* actions (the owner's till phone's M-Pesa payments), for
// tests/store/run.sh only. Run: php -S 127.0.0.1:8994 tests/store/fake_sync.php   (env FAKE_SYNC_SECRET = the admin secret)
// Test hooks: POST /_test/add {code, amount_cents, payer_name, payer_phone, account_ref, received_at?} adds a payment the
// till phone "passed on"; GET /_test/payment?code= shows one (with what used it).
declare(strict_types=1);

header('Content-Type: application/json');
$stateFile = sys_get_temp_dir() . '/fake_sync_state_' . ($_SERVER['SERVER_PORT'] ?? '0') . '.json';
$state = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
$state += ['payments' => []];
$save = static function () use (&$state, $stateFile): void { file_put_contents($stateFile, json_encode($state)); };
$out = static function (array $body, int $status = 200): never { http_response_code($status); echo json_encode($body); exit; };
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];

if ($path === '/_test/add') {
    $code = (string) $body['code'];
    $state['payments'][$code] = [
        'code' => $code, 'message_received' => true, 'amount_cents' => $body['amount_cents'] ?? null,
        'payer_name' => $body['payer_name'] ?? null, 'payer_phone' => $body['payer_phone'] ?? null, 'account_ref' => $body['account_ref'] ?? null,
        'received_at' => $body['received_at'] ?? gmdate('Y-m-d\TH:i:s\Z'), 'used' => $body['used'] ?? null, 'shop_id' => (int) ($body['shop_id'] ?? 7),
    ];
    $save();
    $out(['ok' => true]);
}
if ($path === '/_test/payment') {
    $out(['payment' => $state['payments'][(string) ($_GET['code'] ?? '')] ?? null]);
}

if (($_SERVER['HTTP_X_ADMIN_SECRET'] ?? '') !== (string) getenv('FAKE_SYNC_SECRET')) {
    $out(['success' => false, 'message' => 'Invalid or missing admin secret.'], 401);
}
$action = (string) ($_GET['action'] ?? '');
$shopId = (int) ($_GET['shop_id'] ?? $body['shop_id'] ?? 0);
$view = static fn (array $p): array => array_diff_key($p, ['shop_id' => 1]);

if ($action === 'store_inbox_shops') {
    $out(['success' => true, 'shops' => [['id' => 7, 'name' => 'Owner Shop', 'phones' => 1, 'last_used_at' => null]]]);
}
if ($action === 'store_inbox_payments') {
    $since = (string) ($_GET['since'] ?? '1970-01-01 00:00:00');
    $list = array_values(array_filter($state['payments'], static fn (array $p): bool => $p['shop_id'] === $shopId && $p['used'] === null
        && strtotime($p['received_at']) >= strtotime($since . ' UTC')));
    $out(['success' => true, 'payments' => array_map($view, $list)]);
}
if ($action === 'store_inbox_find') {
    $p = $state['payments'][strtoupper((string) ($_GET['code'] ?? ''))] ?? null;
    $out(['success' => true, 'payment' => $p !== null && $p['shop_id'] === $shopId ? $view($p) : null]);
}
if ($action === 'store_inbox_claim') {
    $code = (string) ($body['code'] ?? '');
    $p = $state['payments'][$code] ?? null;
    if ($p === null || $p['shop_id'] !== $shopId) {
        $out(['success' => false, 'reason' => 'not_received', 'message' => 'No M-Pesa message with this code has arrived yet.'], 404);
    }
    $sale = 'Website order ' . (string) ($body['order_number'] ?? '');
    if ($p['used'] !== null && $p['used']['sale_number'] !== $sale) {
        $out(['success' => false, 'reason' => 'used', 'message' => 'Already used.'], 409);
    }
    $state['payments'][$code]['used'] = ['sale_number' => $sale, 'amount_cents' => $body['amount_cents'] ?? null, 'at' => gmdate('Y-m-d\TH:i:s\Z')];
    $save();
    $out(['success' => true, 'payment' => $view($state['payments'][$code])]);
}
$out(['success' => false, 'message' => 'Unknown action.'], 404);
