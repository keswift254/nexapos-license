<?php
// A stand-in for the sync server's store_inbox_* actions (the owner's till phone's M-Pesa payments), for
// tests/store/run.sh only. Run: php -S 127.0.0.1:8994 tests/store/fake_sync.php   (env FAKE_SYNC_SECRET = the admin secret)
// Test hooks: POST /_test/add {code, amount_cents, payer_name, payer_phone, account_ref, received_at?} adds a payment the
// till phone "passed on"; GET /_test/payment?code= shows one (with what used it).
declare(strict_types=1);

header('Content-Type: application/json');
$stateFile = sys_get_temp_dir() . '/fake_sync_state_' . ($_SERVER['SERVER_PORT'] ?? '0') . '.json';
$state = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
$state += ['payments' => [], 'phones' => [7 => [['id' => 1, 'label' => 'Shop phone', 'added_by' => 'admin', 'added_at' => '2026-12-01T08:00:00Z', 'last_message_at' => null]]], 'next_phone' => 2];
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
// (2026-12-20) two of the dashboard's actions, for the admin pages' pass-through (tests/admin_auth/run.sh)
if ($action === 'list_all_devices') {
    $out(['success' => true, 'devices' => [['device_id' => 'dev-1', 'device_label' => 'Till 1']], 'echo' => ['method' => $_SERVER['REQUEST_METHOD'], 'q' => $_GET['q'] ?? null]]);
}
if ($action === 'admin_support_reply') {
    $out(['success' => true, 'echo' => ['method' => $_SERVER['REQUEST_METHOD'], 'body' => $body]]);
}
if ($action === 'admin_support_attachment') {
    header('Content-Type: image/png');
    echo base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAFklEQVR4nGP8z8DAwMDAxMDAwMAAAA0IAQH3pXFYAAAAAElFTkSuQmCC');
    exit;
}
$view = static fn (array $p): array => array_diff_key($p, ['shop_id' => 1]);

if ($action === 'store_inbox_shops') {
    $out(['success' => true, 'shops' => [['id' => 7, 'name' => 'Owner Shop', 'phones' => 1, 'last_used_at' => null]]]);
}
if (in_array($action, ['store_inbox_phones', 'store_inbox_add_phone', 'store_inbox_remove_phone'], true)) {
    if (!in_array($shopId, [7, 8], true)) {
        $out(['success' => false, 'reason' => 'not_found', 'message' => 'There is no shop number ' . $shopId . '.'], 404);
    }
    $shop = ['id' => $shopId, 'name' => $shopId === 7 ? 'Owner Shop' : 'Other Shop'];
    $phones = array_values($state['phones'][$shopId] ?? []);
    if ($action === 'store_inbox_phones') {
        $out(['success' => true, 'shop' => $shop, 'phones' => $phones, 'max_phones' => 5]);
    }
    if ($action === 'store_inbox_add_phone') {
        if (count($phones) >= 5) {
            $out(['success' => false, 'reason' => 'too_many', 'message' => 'This shop already has 5 phones set up. Remove one first.'], 409);
        }
        $phone = ['id' => $state['next_phone']++, 'label' => (string) ($body['label'] ?? ''), 'added_by' => 'NexaPOS shop admin', 'added_at' => gmdate('Y-m-d\TH:i:s\Z'), 'last_message_at' => null];
        $state['phones'][$shopId][] = $phone;
        $save();
        $out(['success' => true, 'shop' => $shop, 'key' => 'npk_' . bin2hex(random_bytes(24)), 'phone' => $phone], 201);
    }
    $left = array_values(array_filter($phones, static fn (array $p): bool => $p['id'] !== (int) ($body['phone_id'] ?? 0)));
    if (count($left) === count($phones)) {
        $out(['success' => false, 'reason' => 'not_found', 'message' => 'The shop has no such phone.'], 404);
    }
    $state['phones'][$shopId] = $left;
    $save();
    $out(['success' => true, 'shop' => $shop, 'phones' => $left]);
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
