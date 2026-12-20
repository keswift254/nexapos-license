<?php
// A FAKE Safaricom Daraja for tests/store/run.sh - nothing here talks to Safaricom. Keys it accepts: testkey/testsecret,
// shortcode 174379, till 5551234, passkey testpasskey (the same test values run.sh gives the licence server).
//
// Test hooks: GET /_test/set?checkout=ID&state=paid|failed|waiting|processing (how the customer answered the prompt;
// processing = Safaricom's LIVE "ResultCode 4999, still under processing" answer while the prompt is on its way);
// GET /_test/last (the last prompt asked for, with its checkout id); GET /_test/counts (prompts and questions so far).
$stateFile = sys_get_temp_dir() . '/fake_daraja_state_' . ($_SERVER['SERVER_PORT'] ?? '0') . '.json';
$state = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
$state += ['n' => 0, 'tokens' => [], 'prompts' => [], 'last' => null, 'queries' => 0, 'qr' => 0];
$save = static function () use (&$state, $stateFile): void { file_put_contents($stateFile, json_encode($state)); };
$out = static function (array $body, int $status = 200): never { http_response_code($status); header('Content-Type: application/json'); echo json_encode($body); exit; };
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/_test/set') {
    $id = (string) ($_GET['checkout'] ?? '');
    if (!isset($state['prompts'][$id])) {
        $out(['ok' => false], 404);
    }
    $state['prompts'][$id]['state'] = (string) ($_GET['state'] ?? 'paid');
    $save();
    $out(['ok' => true]);
}
if ($path === '/_test/last') {
    $out(['last' => $state['last']]);
}
if ($path === '/_test/counts') {
    $out(['prompts' => count($state['prompts']), 'queries' => $state['queries'], 'qr' => $state['qr']]);
}

if ($path === '/oauth/v1/generate') {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Basic ' . base64_encode('testkey:testsecret')) {
        $out(['errorCode' => '400.008.01', 'errorMessage' => 'Invalid Authentication passed'], 400);
    }
    $token = 'tok' . (++$state['n']);
    $state['tokens'][] = $token;
    $save();
    $out(['access_token' => $token, 'expires_in' => '3599']);
}

$auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if (!str_starts_with($auth, 'Bearer ') || !in_array(substr($auth, 7), $state['tokens'], true)) {
    $out(['errorCode' => '404.001.03', 'errorMessage' => 'Invalid Access Token'], 401);
}
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
// the Dynamic QR (no shortcode or password: the till is the CPI). Answers a real 1x1 PNG.
if ($path === '/mpesa/qrcode/v1/generate') {
    if (($body['TrxCode'] ?? '') !== 'BG' || ($body['CPI'] ?? '') !== '5551234' || !is_int($body['Amount'] ?? null) || $body['Amount'] < 1
        || trim((string) ($body['MerchantName'] ?? '')) === '' || strlen((string) ($body['RefNo'] ?? '')) > 12 || ($body['Size'] ?? '') !== '300') {
        $out(['errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid request'], 400);
    }
    $state['qr']++;
    $state['last'] = ['qr' => true, 'body' => $body];
    $save();
    $out(['ResponseCode' => 'AG_20261220_0001', 'RequestID' => 'q-' . $state['qr'], 'ResponseDescription' => 'QR Code Successfully Generated.',
        'QRCode' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=']);
}
$password = base64_encode('174379' . 'testpasskey' . ($body['Timestamp'] ?? ''));
if (($body['BusinessShortCode'] ?? '') !== '174379' || ($body['Password'] ?? '') !== $password || !preg_match('/^\d{14}$/', (string) ($body['Timestamp'] ?? ''))) {
    $out(['errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid BusinessShortCode or Password'], 400);
}

if ($path === '/mpesa/stkpush/v1/processrequest') {
    if (($body['TransactionType'] ?? '') !== 'CustomerBuyGoodsOnline' || ($body['PartyB'] ?? '') !== '5551234' || !is_int($body['Amount'] ?? null) || $body['Amount'] < 1
        || !preg_match('/^254[17]\d{8}$/', (string) ($body['PhoneNumber'] ?? '')) || ($body['PartyA'] ?? '') !== ($body['PhoneNumber'] ?? '')
        || strlen((string) ($body['AccountReference'] ?? '')) > 12 || !str_starts_with((string) ($body['CallBackURL'] ?? ''), 'http')) {
        $out(['errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid request'], 400);
    }
    // a number ending 000 is "not registered for M-Pesa"
    if (str_ends_with((string) $body['PhoneNumber'], '000')) {
        $out(['errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid PhoneNumber'], 400);
    }
    $id = 'ws_CO_' . gmdate('dmYHis') . '_' . (++$state['n']);
    $state['prompts'][$id] = ['state' => 'waiting', 'body' => $body];
    $state['last'] = ['checkout' => $id, 'body' => $body];
    $save();
    $out(['MerchantRequestID' => 'm-' . $state['n'], 'CheckoutRequestID' => $id, 'ResponseCode' => '0',
        'ResponseDescription' => 'Success. Request accepted for processing', 'CustomerMessage' => 'Success. Request accepted for processing']);
}

if ($path === '/mpesa/stkpushquery/v1/query') {
    $state['queries']++;
    $save();
    $p = $state['prompts'][(string) ($body['CheckoutRequestID'] ?? '')] ?? null;
    if ($p === null) {
        $out(['errorCode' => '400.002.02', 'errorMessage' => 'Bad Request - Invalid CheckoutRequestID'], 400);
    }
    if ($p['state'] === 'waiting') {
        $out(['requestId' => 'r', 'errorCode' => '500.001.1001', 'errorMessage' => 'The transaction is being processed'], 500);
    }
    if ($p['state'] === 'processing') {
        $out(['ResponseCode' => '0', 'ResponseDescription' => 'The service request has been accepted successsfully', 'MerchantRequestID' => 'm',
            'CheckoutRequestID' => $body['CheckoutRequestID'], 'ResultCode' => '4999', 'ResultDesc' => 'The transaction is still under processing']);
    }
    if ($p['state'] === 'paid') {
        $out(['ResponseCode' => '0', 'ResponseDescription' => 'The service request has been accepted successsfully', 'MerchantRequestID' => 'm',
            'CheckoutRequestID' => $body['CheckoutRequestID'], 'ResultCode' => '0', 'ResultDesc' => 'The service request is processed successfully.']);
    }
    $out(['ResponseCode' => '0', 'ResponseDescription' => 'The service request has been accepted successsfully', 'MerchantRequestID' => 'm',
        'CheckoutRequestID' => $body['CheckoutRequestID'], 'ResultCode' => '1032', 'ResultDesc' => 'Request cancelled by user']);
}

$out(['errorCode' => '404', 'errorMessage' => 'Not found'], 404);
