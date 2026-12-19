<?php

namespace License\Services;

/**
 * Safaricom's Daraja API for the nexapos.cc shop (2026-12-19): the M-Pesa PIN prompt ("STK push") on the customer's
 * phone, paying the owner's TILL (Buy Goods). Raw curl like Paystack, no SDK.
 *
 * The keys live only in this server's config/daraja.local.php, written by the owner on the server (never in this repo,
 * never sent to a browser, never logged): consumer_key, consumer_secret, shortcode (the store / head office number
 * Daraja gives a till), till (the till number customers pay), passkey. environment: 'live' (default) or 'sandbox'.
 *
 * Nothing Safaricom's callback says is trusted on its own: a payment counts only when Safaricom answers our own
 * question (the STK query) that this exact prompt was paid. The callback only tells us when to ask.
 */
class Daraja
{
    private string $key;
    private string $secret;
    private string $shortcode;
    private string $till;
    private string $passkey;
    private string $baseUrl;

    public function __construct(array $config)
    {
        $d = is_array($config['daraja'] ?? null) ? $config['daraja'] : [];
        $this->key = trim((string) ($d['consumer_key'] ?? ''));
        $this->secret = trim((string) ($d['consumer_secret'] ?? ''));
        $this->shortcode = preg_replace('/\D/', '', (string) ($d['shortcode'] ?? '')) ?? '';
        $this->till = preg_replace('/\D/', '', (string) ($d['till'] ?? '')) ?? '';
        $this->passkey = trim((string) ($d['passkey'] ?? ''));
        $base = trim((string) ($d['base_url'] ?? ''));
        if ($base === '') {
            $base = ($d['environment'] ?? 'live') === 'sandbox' ? 'https://sandbox.safaricom.co.ke' : 'https://api.safaricom.co.ke';
        }
        $this->baseUrl = rtrim($base, '/');
    }

    /** The names of the settings still missing (never their values), for the owner's admin page. @return list<string> */
    public function missing(): array
    {
        $missing = [];
        foreach (['consumer_key' => $this->key, 'consumer_secret' => $this->secret, 'shortcode' => $this->shortcode, 'till' => $this->till, 'passkey' => $this->passkey] as $name => $value) {
            if ($value === '') {
                $missing[] = $name;
            }
        }
        return $missing;
    }

    public function configured(): bool
    {
        return $this->missing() === [];
    }

    /** The till number customers pay (shown to them; not a secret). */
    public function till(): string
    {
        return $this->till;
    }

    /** Kenya time, as Daraja wants it in the password and timestamp. */
    private static function timestamp(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Africa/Nairobi')))->format('YmdHis');
    }

    /**
     * Ask for the M-Pesa PIN prompt on [$phone] (2547XXXXXXXX / 2541XXXXXXXX) for [$shillings] (whole shillings).
     * @return array{ok:bool, checkout_id?:string, merchant_id?:string, message:string, http:int}
     */
    public function prompt(string $phone, int $shillings, string $reference, string $description, string $callbackUrl, ?string $token): array
    {
        if ($token === null) {
            return ['ok' => false, 'message' => 'M-Pesa could not be reached just now.', 'http' => 0];
        }
        $time = self::timestamp();
        [$status, $data] = $this->call('/mpesa/stkpush/v1/processrequest', [
            'BusinessShortCode' => $this->shortcode,
            'Password' => base64_encode($this->shortcode . $this->passkey . $time),
            'Timestamp' => $time,
            'TransactionType' => 'CustomerBuyGoodsOnline',
            'Amount' => $shillings,
            'PartyA' => $phone,
            'PartyB' => $this->till,
            'PhoneNumber' => $phone,
            'CallBackURL' => $callbackUrl,
            'AccountReference' => substr($reference, 0, 12),
            'TransactionDesc' => substr($description, 0, 13),
        ], $token);
        if ($status === 200 && (string) ($data['ResponseCode'] ?? '') === '0' && is_string($data['CheckoutRequestID'] ?? null) && $data['CheckoutRequestID'] !== '') {
            return ['ok' => true, 'checkout_id' => $data['CheckoutRequestID'], 'merchant_id' => (string) ($data['MerchantRequestID'] ?? ''), 'message' => (string) ($data['CustomerMessage'] ?? ''), 'http' => $status];
        }
        error_log('[nexapos_license] Daraja prompt refused (HTTP ' . $status . ', ' . substr((string) ($data['errorCode'] ?? $data['ResponseCode'] ?? ''), 0, 40) . ': ' . substr((string) ($data['errorMessage'] ?? $data['ResponseDescription'] ?? ''), 0, 160) . ')');
        return ['ok' => false, 'message' => (string) ($data['errorMessage'] ?? $data['ResponseDescription'] ?? 'M-Pesa did not accept the request.'), 'http' => $status];
    }

    /**
     * Ask Safaricom how a prompt ended. state: paid | failed (cancelled, wrong PIN, no money, timed out...) | waiting
     * (still on the customer's phone) | unknown (no answer now - ask again later).
     * @return array{state:string, code:string, message:string}
     */
    public function query(string $checkoutId, ?string $token): array
    {
        if ($token === null) {
            return ['state' => 'unknown', 'code' => '', 'message' => 'M-Pesa could not be reached just now.'];
        }
        $time = self::timestamp();
        [$status, $data] = $this->call('/mpesa/stkpushquery/v1/query', [
            'BusinessShortCode' => $this->shortcode,
            'Password' => base64_encode($this->shortcode . $this->passkey . $time),
            'Timestamp' => $time,
            'CheckoutRequestID' => $checkoutId,
        ], $token);
        $result = $data['ResultCode'] ?? null;
        if ($status === 200 && $result !== null && (string) ($data['ResponseCode'] ?? '0') === '0') {
            $result = (string) $result;
            return ['state' => $result === '0' ? 'paid' : 'failed', 'code' => $result, 'message' => (string) ($data['ResultDesc'] ?? '')];
        }
        // "The transaction is being processed": the customer has not answered the prompt yet
        if ((string) ($data['errorCode'] ?? '') === '500.001.1001') {
            return ['state' => 'waiting', 'code' => '', 'message' => (string) ($data['errorMessage'] ?? '')];
        }
        return ['state' => 'unknown', 'code' => (string) ($data['errorCode'] ?? ''), 'message' => (string) ($data['errorMessage'] ?? '')];
    }

    /** A fresh access token (they last an hour); null when Safaricom cannot be reached or refuses the keys. */
    public function newToken(): ?array
    {
        $ch = curl_init($this->baseUrl . '/oauth/v1/generate?grant_type=client_credentials');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Basic ' . base64_encode($this->key . ':' . $this->secret), 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if ($status !== 200 || !is_array($data) || !is_string($data['access_token'] ?? null) || $data['access_token'] === '') {
            error_log('[nexapos_license] Daraja token refused (HTTP ' . $status . ').');
            return null;
        }
        return ['token' => $data['access_token'], 'expires_in' => max(60, (int) ($data['expires_in'] ?? 3599))];
    }

    /** @return array{0:int, 1:array} */
    private function call(string $path, array $body, string $token): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 30,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return [$status, is_array($data) ? $data : []];
    }
}
