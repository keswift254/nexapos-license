<?php

declare(strict_types=1);

namespace License\Services;

use PDO;
use PDOException;

/**
 * The nexapos.cc shop (owner, 2026-12-19): "add another page labeled shop, here we can sell items like an online
 * store", "an admin dashboard ... to view my orders, reviews etc, and list or delete items on my store", "after the
 * order has been made I'm the one to update its current status from my admin dashboard".
 *
 *  - Products: whatever the owner lists (name, description, price, optional stock, up to 8 photos), shown or hidden.
 *  - Customers sign in with their email and a 4-digit code (EmailCheck, the codes the website already uses) and get a
 *    session token; their account page lists their orders, delivery details and reviews.
 *  - Two ways to pay: Paystack (M-Pesa or card, confirmed with Paystack before an order counts as paid - the same rules
 *    as Purchases), or an ORDER REQUEST: the owner confirms it from the admin page and writes how to pay
 *    ("payment details"), which the customer then sees and is emailed.
 *  - Delivery to the address the customer gives. After that the OWNER moves the order along (paid, being prepared, on
 *    the way, delivered, or cancelled); every change is kept with an optional note and emailed to the customer.
 *  - Stock (when a product has a count): taken when an order is confirmed or paid, given back when it is cancelled.
 *    Two people paying for the last item at once both get their order; the count then goes below zero and the order
 *    says so, for the owner to sort out - money that arrived is never refused.
 *  - Reviews: a customer may review a product from an order that was delivered to them, one review per product; the
 *    owner can hide or delete any review.
 *
 * Every answer is [payload, http status], like the rest of this server.
 */
final class Store
{
    public const STATUSES = ['pending_payment', 'requested', 'awaiting_payment', 'paid', 'processing', 'shipped', 'delivered', 'cancelled'];
    /** The customer's words for each status. */
    public const STATUS_WORDS = [
        'pending_payment' => 'Waiting for your payment',
        'requested' => 'Request sent - waiting for confirmation',
        'awaiting_payment' => 'Confirmed - pay using the details given',
        'paid' => 'Paid',
        'processing' => 'Being prepared',
        'shipped' => 'On the way',
        'delivered' => 'Delivered',
        'cancelled' => 'Cancelled',
    ];
    /** Statuses in which the order's items are set aside (taken off the stock). */
    private const STOCK_TAKEN_IN = ['awaiting_payment', 'paid', 'processing', 'shipped', 'delivered'];
    /** Statuses in which money is known to have arrived (for the totals). */
    private const PAID_STATUSES = ['paid', 'processing', 'shipped', 'delivered'];

    public const MAX_IMAGES = 8;
    private const MAX_IMAGE_BYTES = 4 * 1024 * 1024;
    private const MAX_LINES = 50;
    private const MAX_QUANTITY = 1000;
    private const MAX_PRICE_CENTS = 100_000_000; // KSh 1,000,000
    private const SESSION_DAYS = 60;
    private const ORDERS_PER_CUSTOMER_PER_HOUR = 10;
    private const PAYMENT_REUSE_MINUTES = 30;
    private const NUMBER_CHARS = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    private static bool $tablesChecked = false;

    public function __construct(
        private PDO $pdo,
        private array $config,
        private ?Paystack $paystack = null,
    ) {
        self::ensureTables($pdo);
    }

    // ---- tables ------------------------------------------------------------------------------------------------
    public static function ensureTables(PDO $pdo): void
    {
        if (self::$tablesChecked) {
            return;
        }
        $note = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nexapos_license_store_tables_v1_' . sha1((string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        $noteTime = @filemtime($note);
        if ($noteTime !== false && (time() - $noteTime) < 6 * 3600) {
            self::$tablesChecked = true;
            return;
        }
        $tables = [
            'CREATE TABLE IF NOT EXISTS store_products (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(120) NOT NULL,
                description TEXT NOT NULL,
                price_cents INT NOT NULL,
                stock INT NULL,
                status VARCHAR(10) NOT NULL DEFAULT \'active\',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                deleted_at TIMESTAMP NULL,
                INDEX (status, deleted_at)
            )',
            'CREATE TABLE IF NOT EXISTS store_images (
                id INT AUTO_INCREMENT PRIMARY KEY,
                product_id INT NULL,
                position INT NOT NULL DEFAULT 0,
                mime VARCHAR(20) NOT NULL,
                width INT NOT NULL,
                height INT NOT NULL,
                bytes MEDIUMBLOB NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX (product_id, position)
            )',
            'CREATE TABLE IF NOT EXISTS store_customers (
                id INT AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(190) NOT NULL UNIQUE,
                name VARCHAR(120) NOT NULL DEFAULT \'\',
                phone VARCHAR(20) NOT NULL DEFAULT \'\',
                address VARCHAR(300) NOT NULL DEFAULT \'\',
                town VARCHAR(80) NOT NULL DEFAULT \'\',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_seen_at TIMESTAMP NULL
            )',
            'CREATE TABLE IF NOT EXISTS store_sessions (
                token_hash CHAR(64) PRIMARY KEY,
                customer_id INT NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                expires_at DATETIME NOT NULL,
                INDEX (customer_id)
            )',
            'CREATE TABLE IF NOT EXISTS store_orders (
                id INT AUTO_INCREMENT PRIMARY KEY,
                number VARCHAR(20) NOT NULL UNIQUE,
                customer_id INT NOT NULL,
                status VARCHAR(20) NOT NULL,
                payment_method VARCHAR(10) NOT NULL,
                total_cents INT NOT NULL,
                currency CHAR(3) NOT NULL DEFAULT \'KES\',
                delivery_name VARCHAR(120) NOT NULL,
                delivery_phone VARCHAR(20) NOT NULL,
                delivery_address VARCHAR(300) NOT NULL,
                delivery_town VARCHAR(80) NOT NULL,
                delivery_notes VARCHAR(500) NOT NULL DEFAULT \'\',
                payment_details TEXT NULL,
                stock_taken TINYINT(1) NOT NULL DEFAULT 0,
                ip_address VARCHAR(45) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                paid_at TIMESTAMP NULL,
                INDEX (customer_id, id),
                INDEX (status, id)
            )',
            'CREATE TABLE IF NOT EXISTS store_order_items (
                id INT AUTO_INCREMENT PRIMARY KEY,
                order_id INT NOT NULL,
                product_id INT NULL,
                name VARCHAR(120) NOT NULL,
                unit_price_cents INT NOT NULL,
                quantity INT NOT NULL,
                line_total_cents INT NOT NULL,
                INDEX (order_id),
                INDEX (product_id)
            )',
            'CREATE TABLE IF NOT EXISTS store_order_events (
                id INT AUTO_INCREMENT PRIMARY KEY,
                order_id INT NOT NULL,
                status VARCHAR(20) NOT NULL,
                note VARCHAR(1000) NOT NULL DEFAULT \'\',
                by_owner TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX (order_id, id)
            )',
            'CREATE TABLE IF NOT EXISTS store_payments (
                id INT AUTO_INCREMENT PRIMARY KEY,
                order_id INT NOT NULL,
                reference VARCHAR(64) NOT NULL UNIQUE,
                amount_minor INT NOT NULL,
                currency CHAR(3) NOT NULL DEFAULT \'KES\',
                status VARCHAR(10) NOT NULL DEFAULT \'pending\',
                paystack_status VARCHAR(40) NULL,
                authorization_url VARCHAR(500) NULL,
                last_checked_at TIMESTAMP NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                paid_at TIMESTAMP NULL,
                INDEX (order_id, id)
            )',
            'CREATE TABLE IF NOT EXISTS store_reviews (
                id INT AUTO_INCREMENT PRIMARY KEY,
                product_id INT NOT NULL,
                customer_id INT NOT NULL,
                rating TINYINT NOT NULL,
                body VARCHAR(2000) NOT NULL DEFAULT \'\',
                status VARCHAR(10) NOT NULL DEFAULT \'visible\',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY one_per_product (product_id, customer_id),
                INDEX (status, id)
            )',
        ];
        foreach ($tables as $sql) {
            $pdo->exec($sql);
        }
        self::$tablesChecked = true;
        @file_put_contents($note, gmdate('c'));
    }

    // ---- small helpers -------------------------------------------------------------------------------------------
    private static function fail(string $message, int $status = 422): array
    {
        return [['success' => false, 'message' => $message], $status];
    }

    /** One line of text: trimmed, control characters out, at most [$max] characters. */
    private static function line(mixed $value, int $max): string
    {
        $text = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', is_scalar($value) ? (string) $value : '') ?? '');
        return mb_substr($text, 0, $max);
    }

    /** Several lines of text (new lines kept, other control characters out). */
    private static function text(mixed $value, int $max): string
    {
        $text = is_scalar($value) ? str_replace(["\r\n", "\r"], "\n", (string) $value) : '';
        $text = trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $text) ?? '');
        return mb_substr($text, 0, $max);
    }

    /** A JSON array (0, 1, 2 ... keys), not an object. */
    private static function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

    private static function validUtf8(mixed $value): bool
    {
        return !is_string($value) || mb_check_encoding($value, 'UTF-8');
    }

    /** "KSh 1,250" or "KSh 1,250.50". */
    public static function money(int $cents): string
    {
        $whole = intdiv($cents, 100);
        $rest = $cents % 100;
        return 'KSh ' . number_format($whole) . ($rest !== 0 ? '.' . str_pad((string) $rest, 2, '0', STR_PAD_LEFT) : '');
    }

    private function mail(string $to, string $subject, string $text): void
    {
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        try {
            (new Mailer($this->config))->send($to, $subject, $text, null, (string) ($this->config['notify_email'] ?? ''));
        } catch (\Throwable $e) {
            // best effort: an email hiccup never touches an order
            error_log('[nexapos_license] Store email failed: ' . $e->getMessage());
        }
    }

    private function ownerEmail(): string
    {
        return (string) ($this->config['notify_email'] ?? '');
    }

    private function siteBase(): string
    {
        return rtrim((string) ($this->config['store_site_url'] ?? 'https://nexapos.cc'), '/');
    }

    // ---- the shop window (no sign-in) ------------------------------------------------------------------------------
    /** @return array{0: array, 1: int} */
    public function products(): array
    {
        $rows = $this->pdo->query(
            "SELECT p.id, p.name, p.description, p.price_cents, p.stock, p.updated_at,
                    (SELECT AVG(r.rating) FROM store_reviews r WHERE r.product_id = p.id AND r.status = 'visible') AS rating,
                    (SELECT COUNT(*) FROM store_reviews r WHERE r.product_id = p.id AND r.status = 'visible') AS reviews
             FROM store_products p WHERE p.status = 'active' AND p.deleted_at IS NULL ORDER BY p.id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
        $images = $this->imagesFor(array_map(static fn (array $r): int => (int) $r['id'], $rows));
        $products = [];
        foreach ($rows as $row) {
            $products[] = $this->publicProduct($row, $images[(int) $row['id']] ?? []);
        }
        return [['success' => true, 'currency' => 'KES', 'paystack' => $this->paystack?->enabled() ?? false, 'products' => $products], 200];
    }

    /** @return array{0: array, 1: int} */
    public function product(int $id): array
    {
        $find = $this->pdo->prepare(
            "SELECT p.id, p.name, p.description, p.price_cents, p.stock, p.updated_at,
                    (SELECT AVG(r.rating) FROM store_reviews r WHERE r.product_id = p.id AND r.status = 'visible') AS rating,
                    (SELECT COUNT(*) FROM store_reviews r WHERE r.product_id = p.id AND r.status = 'visible') AS reviews
             FROM store_products p WHERE p.id = ? AND p.status = 'active' AND p.deleted_at IS NULL"
        );
        $find->execute([$id]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return self::fail('This product is not available.', 404);
        }
        $reviews = $this->pdo->prepare(
            "SELECT r.rating, r.body, r.created_at, c.name FROM store_reviews r JOIN store_customers c ON c.id = r.customer_id
             WHERE r.product_id = ? AND r.status = 'visible' ORDER BY r.id DESC LIMIT 100"
        );
        $reviews->execute([$id]);
        $list = [];
        foreach ($reviews->fetchAll(PDO::FETCH_ASSOC) as $r) {
            // only the first name of the customer is shown
            $first = trim(explode(' ', trim((string) $r['name']))[0] ?? '');
            $list[] = ['rating' => (int) $r['rating'], 'body' => (string) $r['body'], 'name' => $first !== '' ? $first : 'A customer', 'created_at' => (string) $r['created_at']];
        }
        $product = $this->publicProduct($row, $this->imagesFor([$id])[$id] ?? []);
        $product['review_list'] = $list;
        return [['success' => true, 'product' => $product], 200];
    }

    private function publicProduct(array $row, array $imageIds): array
    {
        $stock = $row['stock'] === null ? null : (int) $row['stock'];
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'description' => (string) $row['description'],
            'price_cents' => (int) $row['price_cents'],
            'in_stock' => $stock === null || $stock > 0,
            // the count only when few are left ("Only 3 left"); otherwise the shop does not show it
            'few_left' => $stock !== null && $stock > 0 && $stock <= 5 ? $stock : null,
            'images' => $imageIds,
            'rating' => $row['rating'] === null ? null : round((float) $row['rating'], 1),
            'reviews' => (int) $row['reviews'],
        ];
    }

    /** @return array<int, list<int>> product id => image ids in order */
    private function imagesFor(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT id, product_id FROM store_images WHERE product_id IN (' . implode(',', array_fill(0, count($productIds), '?')) . ') ORDER BY position, id');
        $stmt->execute(array_values($productIds));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['product_id']][] = (int) $r['id'];
        }
        return $out;
    }

    /** @return array{mime: string, bytes: string}|null */
    public function image(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT mime, bytes FROM store_images WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? ['mime' => (string) $row['mime'], 'bytes' => (string) $row['bytes']] : null;
    }

    // ---- signing in ---------------------------------------------------------------------------------------------------
    private static function browserDevice(array $body): ?string
    {
        $browserId = trim((string) ($body['browser_id'] ?? ''));
        return preg_match('/^[A-Za-z0-9_-]{16,58}$/', $browserId) === 1 ? 'shop-' . $browserId : null;
    }

    /** @return array{0: array, 1: int} */
    public function signInCode(array $body, string $ip): array
    {
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $device = self::browserDevice($body);
        if ($device === null) {
            return self::fail('Reload the page and try again.');
        }
        if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return self::fail('Enter a valid email address.');
        }
        return (new EmailCheck($this->pdo, $this->config))->send(['device_id' => $device, 'email' => $email], $ip, true, true);
    }

    /** @return array{0: array, 1: int} */
    public function signIn(array $body): array
    {
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $device = self::browserDevice($body);
        if ($device === null) {
            return self::fail('Reload the page and try again.');
        }
        if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return self::fail('Enter a valid email address.');
        }
        $check = new EmailCheck($this->pdo, $this->config);
        $code = trim((string) ($body['code'] ?? ''));
        if ($code !== '') {
            [$payload, $status] = $check->verify(['device_id' => $device, 'email' => $email, 'code' => $code]);
            if ($status !== 200 || ($payload['confirmed'] ?? false) !== true) {
                return [$payload, $status];
            }
        } elseif (!$check->confirmedRecently($email, $device)) {
            return [['success' => false, 'email_code_required' => true, 'message' => 'Enter the 4-digit code we emailed you.'], 422];
        }
        $this->pdo->prepare('INSERT INTO store_customers (email, created_at) VALUES (?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE email = email')->execute([$email]);
        $find = $this->pdo->prepare('SELECT * FROM store_customers WHERE email = ?');
        $find->execute([$email]);
        $customer = $find->fetch(PDO::FETCH_ASSOC);
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare('INSERT INTO store_sessions (token_hash, customer_id, created_at, expires_at) VALUES (?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . self::SESSION_DAYS . ' DAY))')
            ->execute([hash('sha256', $token), $customer['id']]);
        // old sessions of anyone are tidied now and then
        if (random_int(1, 20) === 1) {
            $this->pdo->exec('DELETE FROM store_sessions WHERE expires_at < UTC_TIMESTAMP()');
        }
        return [['success' => true, 'token' => $token, 'customer' => self::customerView($customer)], 200];
    }

    /** The signed-in customer for a "Bearer <token>" header, or null. */
    public function customerFor(string $authorization): ?array
    {
        if (preg_match('/^Bearer\s+([0-9a-f]{64})$/i', trim($authorization), $m) !== 1) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT c.* FROM store_sessions s JOIN store_customers c ON c.id = s.customer_id WHERE s.token_hash = ? AND s.expires_at > UTC_TIMESTAMP()'
        );
        $stmt->execute([hash('sha256', strtolower($m[1]))]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$customer) {
            return null;
        }
        if ($customer['last_seen_at'] === null || strtotime($customer['last_seen_at'] . ' UTC') < time() - 3600) {
            $this->pdo->prepare('UPDATE store_customers SET last_seen_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$customer['id']]);
        }
        return $customer;
    }

    /** @return array{0: array, 1: int} */
    public function signOut(string $authorization): array
    {
        if (preg_match('/^Bearer\s+([0-9a-f]{64})$/i', trim($authorization), $m) === 1) {
            $this->pdo->prepare('DELETE FROM store_sessions WHERE token_hash = ?')->execute([hash('sha256', strtolower($m[1]))]);
        }
        return [['success' => true], 200];
    }

    private static function customerView(array $c): array
    {
        return ['email' => (string) $c['email'], 'name' => (string) $c['name'], 'phone' => (string) $c['phone'], 'address' => (string) $c['address'], 'town' => (string) $c['town']];
    }

    /** @return array{0: array, 1: int} */
    public function me(array $customer): array
    {
        return [['success' => true, 'customer' => self::customerView($customer)], 200];
    }

    /** @return array{0: array, 1: int} */
    public function updateMe(array $customer, array $body): array
    {
        foreach (['name', 'phone', 'address', 'town'] as $field) {
            if (!self::validUtf8($body[$field] ?? null)) {
                return self::fail('Some of the text could not be read. Type it again.');
            }
        }
        $name = self::line($body['name'] ?? '', 120);
        $phone = self::phone($body['phone'] ?? '');
        if (trim((string) ($body['phone'] ?? '')) !== '' && $phone === null) {
            return self::fail('Enter a valid phone number, like 0712345678.');
        }
        $this->pdo->prepare('UPDATE store_customers SET name = ?, phone = ?, address = ?, town = ? WHERE id = ?')
            ->execute([$name, $phone ?? '', self::line($body['address'] ?? '', 300), self::line($body['town'] ?? '', 80), $customer['id']]);
        $find = $this->pdo->prepare('SELECT * FROM store_customers WHERE id = ?');
        $find->execute([$customer['id']]);
        return [['success' => true, 'customer' => self::customerView($find->fetch(PDO::FETCH_ASSOC))], 200];
    }

    /** A Kenyan phone number as 07XXXXXXXX / 01XXXXXXXX (also from +254 / 254), or null. */
    private static function phone(mixed $value): ?string
    {
        $digits = preg_replace('/[\s\-()]/', '', is_scalar($value) ? (string) $value : '') ?? '';
        if (preg_match('/^(?:\+?254|0)([17]\d{8})$/', $digits, $m) === 1) {
            return '0' . $m[1];
        }
        return null;
    }

    // ---- placing an order -------------------------------------------------------------------------------------------
    /** @return array{0: array, 1: int} */
    public function placeOrder(array $customer, array $body, string $ip): array
    {
        $method = (string) ($body['payment'] ?? '');
        if (!in_array($method, ['paystack', 'request'], true)) {
            return self::fail('Choose how you will pay.');
        }
        if ($method === 'paystack' && !($this->paystack?->enabled() ?? false)) {
            return self::fail('Paying online is not available right now. Send an order request instead.', 503);
        }
        $delivery = is_array($body['delivery'] ?? null) ? $body['delivery'] : [];
        foreach (['name', 'phone', 'address', 'town', 'notes'] as $field) {
            if (!self::validUtf8($delivery[$field] ?? null)) {
                return self::fail('Some of the text could not be read. Type it again.');
            }
        }
        $name = self::line($delivery['name'] ?? '', 120);
        $phone = self::phone($delivery['phone'] ?? '');
        $address = self::line($delivery['address'] ?? '', 300);
        $town = self::line($delivery['town'] ?? '', 80);
        $notes = self::text($delivery['notes'] ?? '', 500);
        if ($name === '') {
            return self::fail('Enter the name of the person receiving the order.');
        }
        if ($phone === null) {
            return self::fail('Enter a valid phone number for the delivery, like 0712345678.');
        }
        if ($address === '' || $town === '') {
            return self::fail('Enter the delivery address and town.');
        }

        $items = $body['items'] ?? null;
        if (!is_array($items) || $items === [] || count($items) > self::MAX_LINES || !self::isList($items)) {
            return self::fail('Your cart is empty.');
        }
        $wanted = [];
        foreach ($items as $item) {
            $id = is_array($item) ? ($item['product_id'] ?? null) : null;
            $qty = is_array($item) ? ($item['quantity'] ?? null) : null;
            if (!is_int($id) || $id < 1 || !is_int($qty) || $qty < 1 || $qty > self::MAX_QUANTITY) {
                return self::fail('Something in your cart could not be read. Remove it and add it again.');
            }
            $wanted[$id] = ($wanted[$id] ?? 0) + $qty;
            if ($wanted[$id] > self::MAX_QUANTITY) {
                return self::fail('That is too many of one item for one order.');
            }
        }

        $recent = $this->pdo->prepare('SELECT COUNT(*) FROM store_orders WHERE customer_id = ? AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
        $recent->execute([$customer['id']]);
        if ((int) $recent->fetchColumn() >= self::ORDERS_PER_CUSTOMER_PER_HOUR) {
            return self::fail('Too many orders in a short time. Try again later, or chat with us.', 429);
        }

        $find = $this->pdo->prepare('SELECT id, name, price_cents, stock FROM store_products WHERE id IN (' . implode(',', array_fill(0, count($wanted), '?')) . ") AND status = 'active' AND deleted_at IS NULL");
        $find->execute(array_keys($wanted));
        $products = [];
        foreach ($find->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $products[(int) $p['id']] = $p;
        }
        $lines = [];
        $total = 0;
        foreach ($wanted as $id => $qty) {
            $p = $products[$id] ?? null;
            if ($p === null) {
                return self::fail('An item in your cart is no longer for sale. Remove it and try again.');
            }
            if ($p['stock'] !== null && (int) $p['stock'] < $qty) {
                return self::fail((int) $p['stock'] <= 0 ? $p['name'] . ' is out of stock.' : 'Only ' . (int) $p['stock'] . ' ' . $p['name'] . ' left.');
            }
            $lineTotal = (int) $p['price_cents'] * $qty;
            $lines[] = ['product_id' => $id, 'name' => (string) $p['name'], 'unit' => (int) $p['price_cents'], 'qty' => $qty, 'total' => $lineTotal];
            $total += $lineTotal;
        }
        if ($total <= 0 || $total > 2_000_000_000) {
            return self::fail('This order cannot be placed. Chat with us.');
        }

        $status = $method === 'paystack' ? 'pending_payment' : 'requested';
        $this->pdo->beginTransaction();
        try {
            $number = $this->newNumber();
            $this->pdo->prepare(
                'INSERT INTO store_orders (number, customer_id, status, payment_method, total_cents, delivery_name, delivery_phone, delivery_address, delivery_town, delivery_notes, ip_address, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            )->execute([$number, $customer['id'], $status, $method, $total, $name, $phone, $address, $town, $notes, $ip !== '' ? $ip : null]);
            $orderId = (int) $this->pdo->lastInsertId();
            $insert = $this->pdo->prepare('INSERT INTO store_order_items (order_id, product_id, name, unit_price_cents, quantity, line_total_cents) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($lines as $l) {
                $insert->execute([$orderId, $l['product_id'], $l['name'], $l['unit'], $l['qty'], $l['total']]);
            }
            $this->event($orderId, $status, '', false);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        // the customer's own details are filled in for next time when they had none
        $this->pdo->prepare("UPDATE store_customers SET name = IF(name = '', ?, name), phone = IF(phone = '', ?, phone), address = IF(address = '', ?, address), town = IF(town = '', ?, town) WHERE id = ?")
            ->execute([$name, $phone, $address, $town, $customer['id']]);

        $summary = $this->itemsText($lines) . "\nTotal: " . self::money($total) . "\n\nDeliver to: $name, $phone\n$address, $town" . ($notes !== '' ? "\nNotes: $notes" : '');
        if ($method === 'request') {
            $this->mail($this->ownerEmail(), "New order request $number: " . self::money($total),
                "A customer sent an order request. Confirm it and give the payment details on the shop admin page.\n\nOrder: $number\nCustomer: " . $customer['email'] . "\n\n" . $summary);
            $this->mail((string) $customer['email'], "Your NexaPOS order request $number",
                "Thank you - we got your order request.\n\nWe will confirm it and send you the payment details. You can follow it on " . $this->siteBase() . "/account/\n\nOrder: $number\n" . $summary);
            return [['success' => true, 'order' => $this->orderView($this->orderByNumber($number))], 200];
        }
        // Paystack: start the payment straight away
        $order = $this->orderByNumber($number);
        [$payment, $code] = $this->startPayment($order, (string) $customer['email']);
        if ($code !== 200) {
            return [$payment + ['order' => $this->orderView($order)], $code];
        }
        return [['success' => true, 'order' => $this->orderView($order), 'authorization_url' => $payment['authorization_url']], 200];
    }

    private function newNumber(): string
    {
        for ($i = 0; $i < 6; $i++) {
            $suffix = '';
            for ($j = 0; $j < 4; $j++) {
                $suffix .= self::NUMBER_CHARS[random_int(0, strlen(self::NUMBER_CHARS) - 1)];
            }
            $number = 'NX' . gmdate('ymd') . '-' . $suffix;
            $exists = $this->pdo->prepare('SELECT 1 FROM store_orders WHERE number = ?');
            $exists->execute([$number]);
            if (!$exists->fetchColumn()) {
                return $number;
            }
        }
        throw new \RuntimeException('Could not make a unique order number.');
    }

    private function itemsText(array $lines): string
    {
        $out = [];
        foreach ($lines as $l) {
            $out[] = '- ' . ($l['name'] ?? '') . ' x ' . ($l['qty'] ?? $l['quantity'] ?? 0) . ' = ' . self::money((int) ($l['total'] ?? $l['line_total_cents'] ?? 0));
        }
        return implode("\n", $out);
    }

    private function event(int $orderId, string $status, string $note, bool $byOwner): void
    {
        $this->pdo->prepare('INSERT INTO store_order_events (order_id, status, note, by_owner, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())')
            ->execute([$orderId, $status, mb_substr($note, 0, 1000), $byOwner ? 1 : 0]);
    }

    private function orderByNumber(string $number, ?int $customerId = null): ?array
    {
        $sql = 'SELECT * FROM store_orders WHERE number = ?' . ($customerId !== null ? ' AND customer_id = ?' : '');
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($customerId !== null ? [$number, $customerId] : [$number]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** An order as its customer sees it. */
    private function orderView(array $order, bool $forOwner = false): array
    {
        $items = $this->pdo->prepare('SELECT product_id, name, unit_price_cents, quantity, line_total_cents FROM store_order_items WHERE order_id = ? ORDER BY id');
        $items->execute([$order['id']]);
        $events = $this->pdo->prepare('SELECT status, note, by_owner, created_at FROM store_order_events WHERE order_id = ? ORDER BY id');
        $events->execute([$order['id']]);
        $status = (string) $order['status'];
        $view = [
            'number' => (string) $order['number'],
            'status' => $status,
            'status_words' => self::STATUS_WORDS[$status] ?? $status,
            'payment' => (string) $order['payment_method'],
            'total_cents' => (int) $order['total_cents'],
            'currency' => (string) $order['currency'],
            'delivery' => [
                'name' => (string) $order['delivery_name'], 'phone' => (string) $order['delivery_phone'],
                'address' => (string) $order['delivery_address'], 'town' => (string) $order['delivery_town'], 'notes' => (string) $order['delivery_notes'],
            ],
            'payment_details' => $order['payment_details'] === null ? null : (string) $order['payment_details'],
            'items' => array_map(static fn (array $i): array => [
                'product_id' => $i['product_id'] === null ? null : (int) $i['product_id'], 'name' => (string) $i['name'],
                'unit_price_cents' => (int) $i['unit_price_cents'], 'quantity' => (int) $i['quantity'], 'line_total_cents' => (int) $i['line_total_cents'],
            ], $items->fetchAll(PDO::FETCH_ASSOC)),
            'history' => array_map(static fn (array $e): array => [
                'status' => (string) $e['status'], 'status_words' => self::STATUS_WORDS[$e['status']] ?? (string) $e['status'],
                'note' => (string) $e['note'], 'by_owner' => (int) $e['by_owner'] === 1, 'at' => (string) $e['created_at'],
            ], $events->fetchAll(PDO::FETCH_ASSOC)),
            'created_at' => (string) $order['created_at'],
            'paid_at' => $order['paid_at'] === null ? null : (string) $order['paid_at'],
            'can_pay_online' => in_array($status, ['pending_payment', 'awaiting_payment'], true) && ($this->paystack?->enabled() ?? false),
            'can_cancel' => in_array($status, ['pending_payment', 'requested', 'awaiting_payment'], true),
        ];
        if ($forOwner) {
            $c = $this->pdo->prepare('SELECT email, name, phone FROM store_customers WHERE id = ?');
            $c->execute([$order['customer_id']]);
            $customer = $c->fetch(PDO::FETCH_ASSOC) ?: ['email' => '', 'name' => '', 'phone' => ''];
            $view['customer'] = ['email' => (string) $customer['email'], 'name' => (string) $customer['name'], 'phone' => (string) $customer['phone']];
            $view['stock_taken'] = (int) $order['stock_taken'] === 1;
            $p = $this->pdo->prepare('SELECT reference, amount_minor, status, paystack_status, created_at, paid_at FROM store_payments WHERE order_id = ? ORDER BY id');
            $p->execute([$order['id']]);
            $view['payments'] = $p->fetchAll(PDO::FETCH_ASSOC);
        }
        return $view;
    }

    // ---- the customer's account ----------------------------------------------------------------------------------------
    /** @return array{0: array, 1: int} */
    public function myOrders(array $customer): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM store_orders WHERE customer_id = ? ORDER BY id DESC LIMIT 100');
        $stmt->execute([$customer['id']]);
        $orders = array_map(fn (array $o): array => $this->orderView($o), $stmt->fetchAll(PDO::FETCH_ASSOC));
        // products delivered to them, for "Write a review"
        $reviewable = $this->pdo->prepare(
            "SELECT DISTINCT i.product_id, p.name, r.rating, r.body, r.status
             FROM store_order_items i JOIN store_orders o ON o.id = i.order_id
             JOIN store_products p ON p.id = i.product_id AND p.deleted_at IS NULL
             LEFT JOIN store_reviews r ON r.product_id = i.product_id AND r.customer_id = o.customer_id
             WHERE o.customer_id = ? AND o.status = 'delivered'"
        );
        $reviewable->execute([$customer['id']]);
        $reviews = array_map(static fn (array $r): array => [
            'product_id' => (int) $r['product_id'], 'name' => (string) $r['name'],
            'rating' => $r['rating'] === null ? null : (int) $r['rating'], 'body' => (string) ($r['body'] ?? ''),
            'hidden' => ($r['status'] ?? 'visible') === 'hidden',
        ], $reviewable->fetchAll(PDO::FETCH_ASSOC));
        return [['success' => true, 'orders' => $orders, 'reviewable' => $reviews], 200];
    }

    /** @return array{0: array, 1: int} */
    public function cancelOrder(array $customer, array $body): array
    {
        $order = $this->orderByNumber((string) ($body['number'] ?? ''), (int) $customer['id']);
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        // a payment that went through meanwhile must not be lost by a cancel
        $this->checkPayments($order);
        $order = $this->orderByNumber((string) $order['number']);
        if (!in_array($order['status'], ['pending_payment', 'requested', 'awaiting_payment'], true)) {
            return self::fail('This order can no longer be cancelled here. Chat with us about it.');
        }
        $this->moveTo($order, 'cancelled', 'Cancelled by the customer.', false);
        $this->mail($this->ownerEmail(), 'Order ' . $order['number'] . ' was cancelled by the customer', 'The customer (' . $customer['email'] . ') cancelled order ' . $order['number'] . ' (' . self::money((int) $order['total_cents']) . ').');
        return [['success' => true, 'order' => $this->orderView($this->orderByNumber((string) $order['number']))], 200];
    }

    // ---- Paystack -------------------------------------------------------------------------------------------------------
    /** @return array{0: array, 1: int} */
    public function payOrder(array $customer, array $body): array
    {
        $order = $this->orderByNumber((string) ($body['number'] ?? ''), (int) $customer['id']);
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        $this->checkPayments($order);
        $order = $this->orderByNumber((string) $order['number']);
        if (!in_array($order['status'], ['pending_payment', 'awaiting_payment'], true)) {
            return [['success' => true, 'order' => $this->orderView($order)], 200];
        }
        if (!($this->paystack?->enabled() ?? false)) {
            return self::fail('Paying online is not available right now. Use the payment details on the order, or chat with us.', 503);
        }
        [$payment, $code] = $this->startPayment($order, (string) $customer['email']);
        if ($code !== 200) {
            return [$payment, $code];
        }
        return [['success' => true, 'order' => $this->orderView($order), 'authorization_url' => $payment['authorization_url']], 200];
    }

    /** @return array{0: array, 1: int} */
    private function startPayment(array $order, string $email): array
    {
        $open = $this->pdo->prepare(
            "SELECT reference, authorization_url FROM store_payments WHERE order_id = ? AND status = 'pending' AND amount_minor = ? AND authorization_url IS NOT NULL
             AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . self::PAYMENT_REUSE_MINUTES . ' MINUTE) ORDER BY id DESC LIMIT 1'
        );
        $open->execute([$order['id'], $order['total_cents']]);
        $existing = $open->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            return [['authorization_url' => (string) $existing['authorization_url']], 200];
        }
        $started = $this->pdo->prepare('SELECT COUNT(*) FROM store_payments WHERE order_id = ? AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
        $started->execute([$order['id']]);
        if ((int) $started->fetchColumn() >= 8) {
            return self::fail('Too many payment attempts for this order. Try again in a little while.', 429);
        }
        $reference = 'nxs-' . bin2hex(random_bytes(10));
        $this->pdo->prepare('INSERT INTO store_payments (order_id, reference, amount_minor, currency, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())')
            ->execute([$order['id'], $reference, $order['total_cents'], $order['currency']]);
        $paymentId = (int) $this->pdo->lastInsertId();
        try {
            $answer = $this->paystack->initialize([
                'email' => $email,
                'amount' => (int) $order['total_cents'],
                'currency' => (string) $order['currency'],
                'reference' => $reference,
                'callback_url' => $this->siteBase() . '/account/?paid=' . rawurlencode((string) $order['number']),
                'metadata' => [
                    'product' => 'NexaPOS shop',
                    'order' => (string) $order['number'],
                    'custom_fields' => [['display_name' => 'Order', 'variable_name' => 'order', 'value' => (string) $order['number']]],
                ],
            ]);
        } catch (\Throwable $e) {
            error_log('[nexapos_license] Store Paystack initialize failed: ' . $e->getMessage());
            $this->pdo->prepare("UPDATE store_payments SET status = 'failed', paystack_status = 'init_failed' WHERE id = ?")->execute([$paymentId]);
            return self::fail('Could not start the payment. Check your internet connection and try again.', 502);
        }
        $url = (string) ($answer['data']['authorization_url'] ?? '');
        if (($answer['status'] ?? false) !== true || $url === '' || !str_starts_with($url, 'https://')) {
            error_log('[nexapos_license] Paystack refused a store payment: ' . (string) ($answer['message'] ?? 'no message'));
            $this->pdo->prepare("UPDATE store_payments SET status = 'failed', paystack_status = 'init_refused' WHERE id = ?")->execute([$paymentId]);
            return self::fail('The payment could not be started. Try again, or chat with us.', 502);
        }
        $this->pdo->prepare('UPDATE store_payments SET authorization_url = ? WHERE id = ?')->execute([substr($url, 0, 500), $paymentId]);
        return [['authorization_url' => $url], 200];
    }

    /** The customer came back from Paystack, or their page asks again: check the order's open payments. */
    public function checkOrder(array $customer, array $body): array
    {
        $order = $this->orderByNumber((string) ($body['number'] ?? ''), (int) $customer['id']);
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        $this->checkPayments($order);
        return [['success' => true, 'order' => $this->orderView($this->orderByNumber((string) $order['number']))], 200];
    }

    private function checkPayments(array $order): void
    {
        if (!($this->paystack?->enabled() ?? false)) {
            return;
        }
        $open = $this->pdo->prepare("SELECT * FROM store_payments WHERE order_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 3");
        $open->execute([$order['id']]);
        foreach ($open->fetchAll(PDO::FETCH_ASSOC) as $payment) {
            $recent = $payment['last_checked_at'] !== null
                && (time() - (int) strtotime($payment['last_checked_at'] . ' UTC')) < (int) ($this->config['purchase_verify_every_seconds'] ?? 2);
            if ($recent) {
                continue;
            }
            $this->pdo->prepare('UPDATE store_payments SET last_checked_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$payment['id']]);
            try {
                $answer = $this->paystack->verify((string) $payment['reference']);
            } catch (\Throwable $e) {
                error_log('[nexapos_license] Store Paystack verify failed: ' . $e->getMessage());
                continue;
            }
            $this->apply($answer, $payment);
        }
    }

    /** Paystack's word on one payment: paid, failed, or still nothing. */
    private function apply(array $answer, array $payment): void
    {
        $data = $answer['data'] ?? null;
        if (($answer['status'] ?? false) !== true || !is_array($data)) {
            return;
        }
        $status = strtolower((string) ($data['status'] ?? ''));
        if ($status === 'failed' || $status === 'reversed') {
            $this->pdo->prepare("UPDATE store_payments SET status = 'failed', paystack_status = ? WHERE id = ? AND status = 'pending'")->execute([substr($status, 0, 40), $payment['id']]);
            return;
        }
        if ($status !== 'success') {
            return;
        }
        $matches = (int) ($data['amount'] ?? -1) === (int) $payment['amount_minor']
            && strtoupper((string) ($data['currency'] ?? '')) === (string) $payment['currency']
            && (string) ($data['reference'] ?? '') === (string) $payment['reference'];
        if (!$matches) {
            $this->pdo->prepare("UPDATE store_payments SET status = 'failed', paystack_status = 'amount_mismatch' WHERE id = ? AND status = 'pending'")->execute([$payment['id']]);
            return;
        }
        $update = $this->pdo->prepare("UPDATE store_payments SET status = 'paid', paystack_status = 'success', paid_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'");
        $update->execute([$payment['id']]);
        if ($update->rowCount() !== 1) {
            return; // someone else (the webhook, another poll) recorded it first
        }
        $find = $this->pdo->prepare('SELECT * FROM store_orders WHERE id = ?');
        $find->execute([$payment['order_id']]);
        $order = $find->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            return;
        }
        $this->pdo->prepare('UPDATE store_orders SET paid_at = COALESCE(paid_at, UTC_TIMESTAMP()) WHERE id = ?')->execute([$order['id']]);
        $note = 'Paid with Paystack (' . $payment['reference'] . ').';
        if (in_array($order['status'], self::PAID_STATUSES, true)) {
            // already marked paid by the owner: keep the status, record the payment
            $this->event((int) $order['id'], (string) $order['status'], $note . ' The order was already marked paid - check for a double payment.', false);
        } else {
            if ($order['status'] === 'cancelled') {
                $note .= ' The order had been cancelled - it is open again because money arrived.';
            }
            $this->moveTo($order, 'paid', $note, false);
        }
        $c = $this->pdo->prepare('SELECT email FROM store_customers WHERE id = ?');
        $c->execute([$order['customer_id']]);
        $email = (string) $c->fetchColumn();
        $this->mail($this->ownerEmail(), 'Shop payment received: ' . $order['number'] . ' ' . self::money((int) $payment['amount_minor']),
            "Order " . $order['number'] . " was paid with Paystack.\nAmount: " . self::money((int) $payment['amount_minor']) . "\nCustomer: $email\nReference: " . $payment['reference'] . "\n\nDeliver it and update the order on the shop admin page.");
        $this->mail($email, 'Payment received for your NexaPOS order ' . $order['number'],
            "Thank you - we received your payment of " . self::money((int) $payment['amount_minor']) . " for order " . $order['number'] . ".\n\nWe will let you know when it is on the way. Follow it on " . $this->siteBase() . "/account/");
    }

    /** Paystack's webhook for a shop payment (reference nxs-...). The caller has already checked the signature. */
    public function webhookEvent(array $event): void
    {
        if (($event['event'] ?? '') !== 'charge.success' || !is_array($event['data'] ?? null)) {
            return;
        }
        $reference = (string) ($event['data']['reference'] ?? '');
        $find = $this->pdo->prepare("SELECT * FROM store_payments WHERE reference = ? AND status = 'pending'");
        $find->execute([$reference]);
        $payment = $find->fetch(PDO::FETCH_ASSOC);
        if ($payment) {
            $this->apply(['status' => true, 'data' => $event['data']], $payment);
        }
    }

    // ---- moving an order along (stock follows) ------------------------------------------------------------------------
    private function moveTo(array $order, string $status, string $note, bool $byOwner): array
    {
        $warnings = [];
        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->prepare('SELECT * FROM store_orders WHERE id = ? FOR UPDATE');
            $lock->execute([$order['id']]);
            $order = $lock->fetch(PDO::FETCH_ASSOC);
            $shouldHold = in_array($status, self::STOCK_TAKEN_IN, true);
            $holds = (int) $order['stock_taken'] === 1;
            if ($shouldHold !== $holds) {
                $items = $this->pdo->prepare('SELECT product_id, name, quantity FROM store_order_items WHERE order_id = ? AND product_id IS NOT NULL');
                $items->execute([$order['id']]);
                foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $item) {
                    $p = $this->pdo->prepare('SELECT stock FROM store_products WHERE id = ? FOR UPDATE');
                    $p->execute([$item['product_id']]);
                    $stock = $p->fetchColumn();
                    if ($stock === false || $stock === null) {
                        continue; // no count kept for this product (or it is gone)
                    }
                    $change = $shouldHold ? -(int) $item['quantity'] : (int) $item['quantity'];
                    $this->pdo->prepare('UPDATE store_products SET stock = stock + ? WHERE id = ?')->execute([$change, $item['product_id']]);
                    if ($shouldHold && (int) $stock + $change < 0) {
                        $warnings[] = 'Only ' . max(0, (int) $stock) . ' ' . $item['name'] . ' were in stock.';
                    }
                }
                $this->pdo->prepare('UPDATE store_orders SET stock_taken = ? WHERE id = ?')->execute([$shouldHold ? 1 : 0, $order['id']]);
            }
            $this->pdo->prepare('UPDATE store_orders SET status = ?, updated_at = UTC_TIMESTAMP(), paid_at = IF(? AND paid_at IS NULL, UTC_TIMESTAMP(), paid_at) WHERE id = ?')
                ->execute([$status, in_array($status, self::PAID_STATUSES, true) ? 1 : 0, $order['id']]);
            $this->event((int) $order['id'], $status, trim($note . ($warnings !== [] ? ' ' . implode(' ', $warnings) : '')), $byOwner);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $warnings;
    }

    // ---- reviews ------------------------------------------------------------------------------------------------------------
    /** @return array{0: array, 1: int} */
    public function saveReview(array $customer, array $body): array
    {
        $productId = $body['product_id'] ?? null;
        $rating = $body['rating'] ?? null;
        if (!is_int($productId) || !is_int($rating) || $rating < 1 || $rating > 5) {
            return self::fail('Choose from 1 to 5 stars.');
        }
        if (!self::validUtf8($body['body'] ?? null)) {
            return self::fail('Some of the text could not be read. Type it again.');
        }
        $delivered = $this->pdo->prepare(
            "SELECT 1 FROM store_order_items i JOIN store_orders o ON o.id = i.order_id WHERE o.customer_id = ? AND o.status = 'delivered' AND i.product_id = ? LIMIT 1"
        );
        $delivered->execute([$customer['id'], $productId]);
        if (!$delivered->fetchColumn()) {
            return self::fail('You can review a product once it has been delivered to you.', 403);
        }
        $text = self::text($body['body'] ?? '', 2000);
        $this->pdo->prepare(
            'INSERT INTO store_reviews (product_id, customer_id, rating, body, created_at, updated_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE rating = VALUES(rating), body = VALUES(body), updated_at = UTC_TIMESTAMP()'
        )->execute([$productId, $customer['id'], $rating, $text]);
        return [['success' => true], 200];
    }

    /** @return array{0: array, 1: int} */
    public function deleteMyReview(array $customer, array $body): array
    {
        $productId = $body['product_id'] ?? null;
        if (!is_int($productId)) {
            return self::fail('Which review?');
        }
        $this->pdo->prepare('DELETE FROM store_reviews WHERE product_id = ? AND customer_id = ?')->execute([$productId, $customer['id']]);
        return [['success' => true], 200];
    }

    // ---- the owner's admin page -----------------------------------------------------------------------------------------------
    /** @return array{0: array, 1: int} */
    public function adminOverview(): array
    {
        $counts = [];
        foreach ($this->pdo->query('SELECT status, COUNT(*) AS n FROM store_orders GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $counts[$r['status']] = (int) $r['n'];
        }
        $paid = $this->pdo->query("SELECT COALESCE(SUM(total_cents), 0) FROM store_orders WHERE status IN ('" . implode("','", self::PAID_STATUSES) . "')")->fetchColumn();
        $month = $this->pdo->query("SELECT COALESCE(SUM(total_cents), 0) FROM store_orders WHERE status IN ('" . implode("','", self::PAID_STATUSES) . "') AND paid_at >= DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-01')")->fetchColumn();
        return [['success' => true, 'statuses' => self::STATUSES, 'status_words' => self::STATUS_WORDS, 'counts' => $counts,
            'paid_total_cents' => (int) $paid, 'paid_this_month_cents' => (int) $month,
            'products' => (int) $this->pdo->query('SELECT COUNT(*) FROM store_products WHERE deleted_at IS NULL')->fetchColumn(),
            'customers' => (int) $this->pdo->query('SELECT COUNT(*) FROM store_customers')->fetchColumn(),
            'reviews' => (int) $this->pdo->query('SELECT COUNT(*) FROM store_reviews')->fetchColumn(),
            'paystack' => $this->paystack?->enabled() ?? false], 200];
    }

    /** @return array{0: array, 1: int} */
    public function adminOrders(array $query): array
    {
        $where = [];
        $args = [];
        $status = (string) ($query['status'] ?? '');
        if ($status === 'open') {
            $where[] = "o.status NOT IN ('delivered', 'cancelled')";
        } elseif (in_array($status, self::STATUSES, true)) {
            $where[] = 'o.status = ?';
            $args[] = $status;
        }
        $q = self::line($query['q'] ?? '', 100);
        if ($q !== '') {
            $where[] = '(o.number LIKE ? OR c.email LIKE ? OR o.delivery_name LIKE ? OR o.delivery_phone LIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($args, $like, $like, $like, $like);
        }
        $stmt = $this->pdo->prepare('SELECT o.* FROM store_orders o JOIN store_customers c ON c.id = o.customer_id' . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY o.id DESC LIMIT 200');
        $stmt->execute($args);
        return [['success' => true, 'orders' => array_map(fn (array $o): array => $this->orderView($o, true), $stmt->fetchAll(PDO::FETCH_ASSOC))], 200];
    }

    /** The owner moves an order along: any status, with a note; payment details for a confirmed request. */
    public function adminUpdateOrder(array $body): array
    {
        $order = $this->orderByNumber((string) ($body['number'] ?? ''));
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        $status = (string) ($body['status'] ?? '');
        if (!in_array($status, self::STATUSES, true)) {
            return self::fail('Choose a status.');
        }
        foreach (['note', 'payment_details'] as $field) {
            if (!self::validUtf8($body[$field] ?? null)) {
                return self::fail('Some of the text could not be read. Type it again.');
            }
        }
        $note = self::text($body['note'] ?? '', 1000);
        $details = array_key_exists('payment_details', $body) && $body['payment_details'] !== null ? self::text($body['payment_details'], 2000) : null;
        if ($status === 'awaiting_payment' && ($details ?? (string) $order['payment_details']) === '') {
            return self::fail('Write the payment details the customer should use (for example the Paybill or Till number and the amount).');
        }
        if ($details !== null) {
            $this->pdo->prepare('UPDATE store_orders SET payment_details = ? WHERE id = ?')->execute([$details === '' ? null : $details, $order['id']]);
        }
        $changed = $status !== $order['status'];
        if (!$changed && $note === '' && $details === null) {
            return [['success' => true, 'order' => $this->orderView($order, true), 'warnings' => []], 200];
        }
        $warnings = $this->moveTo($order, $status, $note, true);
        $order = $this->orderByNumber((string) $order['number']);
        if (($body['notify'] ?? true) !== false) {
            $c = $this->pdo->prepare('SELECT email FROM store_customers WHERE id = ?');
            $c->execute([$order['customer_id']]);
            $text = 'Your order ' . $order['number'] . ' (' . self::money((int) $order['total_cents']) . "):\n\n" . (self::STATUS_WORDS[$status] ?? $status) . ($note !== '' ? "\n\n" . $note : '');
            if ($status === 'awaiting_payment' && (string) $order['payment_details'] !== '') {
                $text .= "\n\nHow to pay:\n" . $order['payment_details'];
            }
            $text .= "\n\nFollow your order on " . $this->siteBase() . '/account/';
            $this->mail((string) $c->fetchColumn(), 'NexaPOS order ' . $order['number'] . ': ' . (self::STATUS_WORDS[$status] ?? $status), $text);
        }
        return [['success' => true, 'order' => $this->orderView($order, true), 'warnings' => $warnings], 200];
    }

    /** @return array{0: array, 1: int} */
    public function adminProducts(): array
    {
        $rows = $this->pdo->query(
            "SELECT p.*, (SELECT COUNT(*) FROM store_order_items i JOIN store_orders o ON o.id = i.order_id WHERE i.product_id = p.id AND o.status IN ('" . implode("','", self::PAID_STATUSES) . "')) AS sold_orders
             FROM store_products p WHERE p.deleted_at IS NULL ORDER BY p.id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
        $images = $this->imagesFor(array_map(static fn (array $r): int => (int) $r['id'], $rows));
        return [['success' => true, 'products' => array_map(static fn (array $p): array => [
            'id' => (int) $p['id'], 'name' => (string) $p['name'], 'description' => (string) $p['description'],
            'price_cents' => (int) $p['price_cents'], 'stock' => $p['stock'] === null ? null : (int) $p['stock'],
            'status' => (string) $p['status'], 'images' => $images[(int) $p['id']] ?? [], 'sold_orders' => (int) $p['sold_orders'],
            'updated_at' => (string) $p['updated_at'],
        ], $rows)], 200];
    }

    /** Add (no id) or change a product. */
    public function adminSaveProduct(array $body): array
    {
        foreach (['name', 'description'] as $field) {
            if (!self::validUtf8($body[$field] ?? null)) {
                return self::fail('Some of the text could not be read. Type it again.');
            }
        }
        $id = $body['id'] ?? null;
        $name = self::line($body['name'] ?? '', 120);
        $description = self::text($body['description'] ?? '', 5000);
        $price = $body['price_cents'] ?? null;
        $stock = $body['stock'] ?? null;
        $status = (string) ($body['status'] ?? 'active');
        $imageIds = $body['images'] ?? [];
        if ($name === '') {
            return self::fail('Give the product a name.');
        }
        if (!is_int($price) || $price < 1 || $price > self::MAX_PRICE_CENTS) {
            return self::fail('Enter a price above 0 and at most KSh 1,000,000.');
        }
        if ($stock !== null && (!is_int($stock) || $stock < 0 || $stock > 1_000_000)) {
            return self::fail('Stock is a whole number from 0, or empty when you do not count it.');
        }
        if (!in_array($status, ['active', 'hidden'], true)) {
            return self::fail('Choose shown or hidden.');
        }
        if (!is_array($imageIds) || !self::isList($imageIds) || count($imageIds) > self::MAX_IMAGES || count(array_unique($imageIds, SORT_REGULAR)) !== count($imageIds)) {
            return self::fail('At most ' . self::MAX_IMAGES . ' photos.');
        }
        foreach ($imageIds as $imageId) {
            if (!is_int($imageId)) {
                return self::fail('A photo could not be read. Add it again.');
            }
        }
        $this->pdo->beginTransaction();
        try {
            if ($id === null) {
                $this->pdo->prepare('INSERT INTO store_products (name, description, price_cents, stock, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
                    ->execute([$name, $description, $price, $stock, $status]);
                $id = (int) $this->pdo->lastInsertId();
            } else {
                if (!is_int($id)) {
                    throw new \InvalidArgumentException('bad id');
                }
                $update = $this->pdo->prepare('UPDATE store_products SET name = ?, description = ?, price_cents = ?, stock = ?, status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ? AND deleted_at IS NULL');
                $update->execute([$name, $description, $price, $stock, $status, $id]);
                $exists = $this->pdo->prepare('SELECT 1 FROM store_products WHERE id = ? AND deleted_at IS NULL');
                $exists->execute([$id]);
                if (!$exists->fetchColumn()) {
                    $this->pdo->rollBack();
                    return self::fail('This product was deleted.', 404);
                }
            }
            // the photos: these, in this order; any other photo of the product is removed
            if ($imageIds !== []) {
                $own = $this->pdo->prepare('SELECT id FROM store_images WHERE id IN (' . implode(',', array_fill(0, count($imageIds), '?')) . ') AND (product_id IS NULL OR product_id = ?)');
                $own->execute(array_merge($imageIds, [$id]));
                if (count($own->fetchAll(PDO::FETCH_COLUMN)) !== count($imageIds)) {
                    $this->pdo->rollBack();
                    return self::fail('A photo could not be found. Add it again.');
                }
            }
            $remove = $this->pdo->prepare('DELETE FROM store_images WHERE product_id = ?' . ($imageIds !== [] ? ' AND id NOT IN (' . implode(',', array_fill(0, count($imageIds), '?')) . ')' : ''));
            $remove->execute(array_merge([$id], $imageIds));
            $place = $this->pdo->prepare('UPDATE store_images SET product_id = ?, position = ? WHERE id = ?');
            foreach ($imageIds as $position => $imageId) {
                $place->execute([$id, $position, $imageId]);
            }
            $this->pdo->commit();
        } catch (\InvalidArgumentException) {
            $this->pdo->rollBack();
            return self::fail('Which product?');
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return [['success' => true, 'id' => $id], 200];
    }

    /** Deleting takes it out of the shop for good; orders that had it keep their own copy of its name and price. */
    public function adminDeleteProduct(array $body): array
    {
        $id = $body['id'] ?? null;
        if (!is_int($id)) {
            return self::fail('Which product?');
        }
        $this->pdo->prepare('UPDATE store_products SET deleted_at = UTC_TIMESTAMP(), status = \'hidden\' WHERE id = ? AND deleted_at IS NULL')->execute([$id]);
        $this->pdo->prepare('DELETE FROM store_images WHERE product_id = ?')->execute([$id]);
        return [['success' => true], 200];
    }

    /** A product photo (base64 JPEG, PNG or WebP, the page shrinks it first). Stored unattached until a product is saved with it. */
    public function adminUploadImage(array $body): array
    {
        $data = (string) ($body['data'] ?? '');
        if (str_starts_with($data, 'data:')) {
            $data = substr($data, (int) strpos($data, ',') + 1);
        }
        if ($data === '' || strlen($data) > intdiv(self::MAX_IMAGE_BYTES * 4, 3) + 8) {
            return self::fail('The photo is too large (at most 4 MB).');
        }
        $bytes = base64_decode($data, true);
        if ($bytes === false || $bytes === '') {
            return self::fail('The photo could not be read.');
        }
        $info = @getimagesizefromstring($bytes);
        $types = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];
        if ($info === false || !isset($types[$info[2]]) || $info[0] < 1 || $info[1] < 1 || $info[0] > 8000 || $info[1] > 8000) {
            return self::fail('Use a JPEG, PNG or WebP photo.');
        }
        $mime = $types[$info[2]];
        $width = (int) $info[0];
        $height = (int) $info[1];
        // When the server can, the photo is drawn again from its pixels: only the picture is kept (no hidden data).
        if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
            $image = @imagecreatefromstring($bytes);
            if ($image !== false) {
                $scale = min(1.0, 1600 / max($width, $height));
                $w = max(1, (int) round($width * $scale));
                $h = max(1, (int) round($height * $scale));
                $canvas = imagecreatetruecolor($w, $h);
                imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
                imagecopyresampled($canvas, $image, 0, 0, 0, 0, $w, $h, $width, $height);
                ob_start();
                imagejpeg($canvas, null, 85);
                $redrawn = (string) ob_get_clean();
                if ($redrawn !== '') {
                    [$bytes, $mime, $width, $height] = [$redrawn, 'image/jpeg', $w, $h];
                }
            }
        }
        $this->pdo->prepare('INSERT INTO store_images (product_id, position, mime, width, height, bytes, created_at) VALUES (NULL, 0, ?, ?, ?, ?, UTC_TIMESTAMP())')
            ->execute([$mime, $width, $height, $bytes]);
        $id = (int) $this->pdo->lastInsertId();
        // photos added but never saved with a product are cleared after a day
        $this->pdo->exec('DELETE FROM store_images WHERE product_id IS NULL AND created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
        return [['success' => true, 'id' => $id, 'width' => $width, 'height' => $height], 200];
    }

    /** @return array{0: array, 1: int} */
    public function adminReviews(): array
    {
        $rows = $this->pdo->query(
            'SELECT r.id, r.rating, r.body, r.status, r.created_at, r.updated_at, p.name AS product, p.id AS product_id, c.email, c.name
             FROM store_reviews r JOIN store_products p ON p.id = r.product_id JOIN store_customers c ON c.id = r.customer_id ORDER BY r.id DESC LIMIT 500'
        )->fetchAll(PDO::FETCH_ASSOC);
        return [['success' => true, 'reviews' => array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'rating' => (int) $r['rating'], 'body' => (string) $r['body'], 'status' => (string) $r['status'],
            'product' => (string) $r['product'], 'product_id' => (int) $r['product_id'], 'email' => (string) $r['email'], 'name' => (string) $r['name'],
            'created_at' => (string) $r['created_at'],
        ], $rows)], 200];
    }

    /** Show, hide or delete a review. */
    public function adminReview(array $body): array
    {
        $id = $body['id'] ?? null;
        $do = (string) ($body['do'] ?? '');
        if (!is_int($id) || !in_array($do, ['show', 'hide', 'delete'], true)) {
            return self::fail('Which review, and show, hide or delete?');
        }
        if ($do === 'delete') {
            $this->pdo->prepare('DELETE FROM store_reviews WHERE id = ?')->execute([$id]);
        } else {
            $this->pdo->prepare('UPDATE store_reviews SET status = ? WHERE id = ?')->execute([$do === 'show' ? 'visible' : 'hidden', $id]);
        }
        return [['success' => true], 200];
    }

    /** @return array{0: array, 1: int} */
    public function adminCustomers(): array
    {
        $rows = $this->pdo->query(
            "SELECT c.id, c.email, c.name, c.phone, c.town, c.created_at, c.last_seen_at,
                    (SELECT COUNT(*) FROM store_orders o WHERE o.customer_id = c.id) AS orders,
                    (SELECT COALESCE(SUM(total_cents), 0) FROM store_orders o WHERE o.customer_id = c.id AND o.status IN ('" . implode("','", self::PAID_STATUSES) . "')) AS paid_cents
             FROM store_customers c ORDER BY c.id DESC LIMIT 1000"
        )->fetchAll(PDO::FETCH_ASSOC);
        return [['success' => true, 'customers' => array_map(static fn (array $c): array => [
            'email' => (string) $c['email'], 'name' => (string) $c['name'], 'phone' => (string) $c['phone'], 'town' => (string) $c['town'],
            'orders' => (int) $c['orders'], 'paid_cents' => (int) $c['paid_cents'], 'created_at' => (string) $c['created_at'],
            'last_seen_at' => $c['last_seen_at'] === null ? null : (string) $c['last_seen_at'],
        ], $rows)], 200];
    }
}
