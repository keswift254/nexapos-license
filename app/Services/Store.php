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
        'processing' => 'Order in preparation',
        'shipped' => 'On the way',
        'delivered' => 'Delivered',
        'cancelled' => 'Cancelled',
    ];
    /** Statuses in which the order's items are set aside (taken off the stock). */
    private const STOCK_TAKEN_IN = ['awaiting_payment', 'paid', 'processing', 'shipped', 'delivered'];
    /** Statuses in which money is known to have arrived (for the totals). */
    private const PAID_STATUSES = ['paid', 'processing', 'shipped', 'delivered'];

    public const MAX_IMAGES = 11;   // (2026-12-20 owner: 11 photos a product)
    // ---- last-mile delivery (owner 2026-12-21) ----
    // Each product has a delivery kind; everything that is not a laptop pays the phone fees. An order pays ONE fee: the highest
    // of its items for the region chosen. A region with no fee for a kind (or "Somewhere else") makes the order an order
    // request: the owner sets the fee when confirming it.
    public const DELIVERY_KINDS = ['phone' => 'Phone or small item', 'laptop' => 'Laptop'];
    public const OTHER_REGION = 'Somewhere else';
    private const DEFAULT_DELIVERY_FEES = [
        ['region' => 'Nairobi', 'phone' => 35000, 'laptop' => 75000],
        ['region' => 'Eldoret', 'phone' => 35000, 'laptop' => 75000],
        ['region' => 'Kisumu', 'phone' => 35000, 'laptop' => 75000],
        ['region' => 'Nakuru', 'phone' => 35000, 'laptop' => 75000],
        ['region' => 'Makueni', 'phone' => 100000, 'laptop' => 75000],
        ['region' => 'Bungoma', 'phone' => 50000, 'laptop' => null],
        ['region' => 'Mombasa', 'phone' => null, 'laptop' => 100000],
    ];
    private const MAX_DELIVERY_FEE_CENTS = 10_000_000;   // KSh 100,000
    private const MAX_REGIONS = 60;
    private const MAX_IMAGE_BYTES = 4 * 1024 * 1024;
    private const MAX_LINES = 50;
    private const MAX_QUANTITY = 1000;
    private const MAX_PRICE_CENTS = 100_000_000; // KSh 1,000,000
    private const SESSION_DAYS = 60;
    private const ORDERS_PER_CUSTOMER_PER_HOUR = 10;
    private const PAYMENT_REUSE_MINUTES = 30;
    private const NUMBER_CHARS = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    private const MAX_PARTS = 6;   // (owner 2026-12-21) an order paid in at most 6 parts
    /** (owner 2026-12-29) how a payment the owner records was made (shown on the buyer's receipt) */
    public const OWNER_PAYMENT_METHODS = ['Cash', 'M-Pesa', 'Bank transfer', 'Card', 'Other'];
    /** (owner 2026-12-29) where a sale recorded by hand can be when it is recorded */
    private const RECORDED_STATUSES = ['paid', 'processing', 'shipped', 'delivered'];

    // ---- paying in parts (owner 2026-12-21) ------------------------------------------------------------------------------
    // The owner splits a confirmed order into parts (a deposit and the rest); the customer is asked for the part due now,
    // by any way of paying. Every payment is recorded (store_order_payments) and added to paid_cents; the order is paid
    // once nothing is left. The owner decides when to prepare and send it (a balance can stay open while it is on its way).

    /** The owner's parts of an order (cents, adding up to its total), or null when it is paid in one go. */
    private static function partsOf(array $order): ?array
    {
        $parts = ($order['parts'] ?? null) === null ? null : json_decode((string) $order['parts'], true);
        return is_array($parts) && count($parts) >= 2 ? array_map('intval', array_values($parts)) : null;
    }

    /** (owner 2026-12-21) The customer paid for the items while the delivery fee was still to confirm: it is invoiced later. */
    private static function feeAfterPaying(array $order): bool
    {
        return ($order['delivery_region'] ?? null) !== null && ($order['delivery_fee_cents'] ?? null) === null
            && ($order['parts'] ?? null) === null && in_array($order['status'], self::PAID_STATUSES, true);
    }

    private static function paidSoFar(array $order): int
    {
        return (int) ($order['paid_cents'] ?? 0);
    }

    private static function balanceOf(array $order): int
    {
        return max(0, (int) $order['total_cents'] - self::paidSoFar($order));
    }

    /** What the customer is asked to pay now: what is left of the current part (paid in one go: the total). */
    private static function dueNow(array $order): int
    {
        if (self::byInvoice($order)) {
            return min(max(0, (int) ($order['invoice_cents'] ?? 0)), self::balanceOf($order));
        }
        $parts = self::partsOf($order);
        if ($parts === null) {
            return (int) $order['total_cents'];
        }
        $paid = self::paidSoFar($order);
        $sum = 0;
        foreach ($parts as $part) {
            $sum += $part;
            if ($sum > $paid) {
                return min($sum - $paid, self::balanceOf($order));
            }
        }
        return self::balanceOf($order);
    }

    /** The part being paid now, 1-based (the number of parts once all are paid). */
    private static function partNumber(array $order): int
    {
        $parts = self::partsOf($order) ?? [(int) $order['total_cents']];
        $paid = self::paidSoFar($order);
        $sum = 0;
        foreach ($parts as $i => $part) {
            $sum += $part;
            if ($sum > $paid) {
                return $i + 1;
            }
        }
        return count($parts);
    }

    /**
     * Whether a customer's payment can be taken on [$order] now. Paid in parts: while something is left, from the moment the
     * owner confirmed it (also while it is being prepared or on its way). Paid in one go: in one of [$statuses].
     */
    private static function payable(array $order, array $statuses): bool
    {
        // (owner 2026-12-29) a balance the owner invoices: payable only while an invoice is open
        if (self::byInvoice($order)) {
            return self::dueNow($order) > 0 && $order['status'] !== 'cancelled';
        }
        if (self::partsOf($order) !== null) {
            return self::balanceOf($order) > 0 && !in_array($order['status'], ['pending_payment', 'requested', 'cancelled'], true);
        }
        return in_array($order['status'], $statuses, true);
    }

    /**
     * Money arrived for an order paid in parts: recorded (for the receipt) and added to what is paid. Paid in full, a confirmed
     * order moves on to paid (one already further along stays where it is). Returns the order as it is afterwards.
     */
    private function receivePart(array $order, int $amount, string $method, string $reference, string $note, bool $byOwner, bool $recordedByOwner = false): array
    {
        $this->pdo->prepare('INSERT INTO store_order_payments (order_id, amount_cents, method, reference, created_at, by_owner) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), ?)')
            ->execute([$order['id'], $amount, mb_substr($method, 0, 40), mb_substr($reference, 0, 60), $recordedByOwner ? 1 : 0]);
        // (owner 2026-12-29) a balance the owner invoices: what is paid comes off the open invoice (closed once paid)
        $this->pdo->prepare('UPDATE store_orders SET paid_cents = paid_cents + ?, invoice_cents = IF(invoice_cents IS NULL OR invoice_cents <= ? OR paid_cents >= total_cents, NULL, invoice_cents - ?), updated_at = UTC_TIMESTAMP() WHERE id = ?')
            ->execute([$amount, $amount, $amount, $order['id']]);
        $order = $this->orderById((int) $order['id']);
        $total = (int) $order['total_cents'];
        $paid = self::paidSoFar($order);
        // (owner 2026-12-29) the buyer sees these updates: an invoiced balance is not written in them
        $words = $note . ' Paid so far: ' . self::money($paid) . (self::byInvoice($order) ? '' : ' of ' . self::money($total)) . '.';
        $cancelled = $order['status'] === 'cancelled' ? ' The order was cancelled - refund the customer or open the order again.' : '';
        if ($paid < $total) {
            $left = self::byInvoice($order) ? (self::dueNow($order) > 0 ? ' Invoice still open: ' . self::money(self::dueNow($order)) . '.' : '') : ' Left to pay: ' . self::money($total - $paid) . '.';
            $this->event((int) $order['id'], (string) $order['status'], $words . $left . $cancelled, $byOwner);
            return $order;
        }
        $words .= $paid > $total ? ' That is ' . self::money($paid - $total) . ' more than the total.' : ' Fully paid.';
        if ($order['status'] === 'awaiting_payment') {
            $this->moveTo($order, 'paid', $words, $byOwner);
        } else {
            $this->pdo->prepare('UPDATE store_orders SET paid_at = COALESCE(paid_at, UTC_TIMESTAMP()) WHERE id = ?')->execute([$order['id']]);
            $this->event((int) $order['id'], (string) $order['status'], $words . $cancelled, $byOwner);
        }
        return $this->orderById((int) $order['id']);
    }

    /**
     * (owner 2026-12-29) A sale recorded by hand with only part paid: the buyer sees the balance and that an invoice for it
     * will be sent; the owner sends one (an amount up to the balance) and the buyer pays it on their account (M-Pesa prompt).
     */
    private static function byInvoice(array $order): bool
    {
        return (int) ($order['by_invoice'] ?? 0) === 1 && self::partsOf($order) !== null;
    }

    /** What the buyer reads about the balance of such a sale (emails and notes) - never the balance itself. */
    private function invoiceWords(array $order): string
    {
        if (self::balanceOf($order) <= 0) {
            return 'Fully paid - thank you.';
        }
        // (owner 2026-12-29 "the remaining balance ... not seen in users dashboard ... they just see partial payment and an
        // invoice will be sent soon") the buyer never sees the balance: only the invoice to pay now, when there is one
        return self::dueNow($order) > 0
            ? 'Invoice: ' . self::money(self::dueNow($order)) . ' to pay now - pay it with M-Pesa on your order at ' . $this->siteBase() . '/account/'
            : 'Partial payment received. We will send you an invoice for the balance soon; you pay it on your order with M-Pesa.';
    }

    /** "Part 1 of 2: KSh 20,000 now, then KSh 25,000." - the parts in words (for notes and emails). */
    private static function partsWords(array $parts): string
    {
        $words = array_map(static fn (int $p): string => self::money($p), $parts);
        return 'Pay in ' . count($parts) . ' parts: ' . $words[0] . ' now, then ' . implode(', then ', array_slice($words, 1)) . '.';
    }

    private static bool $tablesChecked = false;

    public function __construct(
        private PDO $pdo,
        private array $config,
        private ?Paystack $paystack = null,
        private ?Daraja $daraja = null,
    ) {
        self::ensureTables($pdo);
    }

    // ---- tables ------------------------------------------------------------------------------------------------
    public static function ensureTables(PDO $pdo): void
    {
        if (self::$tablesChecked) {
            return;
        }
        $note = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nexapos_license_store_tables_v18_' . sha1((string) $pdo->query('SELECT DATABASE()')->fetchColumn());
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
                options TEXT NULL,
                category VARCHAR(40) NOT NULL DEFAULT \'\',
                confirm_first TINYINT(1) NOT NULL DEFAULT 0,
                status VARCHAR(10) NOT NULL DEFAULT \'active\',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                deleted_at TIMESTAMP NULL,
                INDEX (status, deleted_at)
            )',
            'CREATE TABLE IF NOT EXISTS store_images (
                id INT AUTO_INCREMENT PRIMARY KEY,
                product_id INT NULL,
                customer_id INT NULL,
                review_id INT NULL,
                position INT NOT NULL DEFAULT 0,
                mime VARCHAR(20) NOT NULL,
                width INT NOT NULL,
                height INT NOT NULL,
                bytes MEDIUMBLOB NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX (product_id, position),
                INDEX (review_id, position)
            )',
            'CREATE TABLE IF NOT EXISTS store_customers (
                id INT AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(190) NOT NULL UNIQUE,
                username VARCHAR(30) NULL UNIQUE,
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
                customer_id INT NULL,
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
                eta_date DATE NULL,
                status_label VARCHAR(60) NULL,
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
                name VARCHAR(250) NOT NULL,
                unit_price_cents INT NOT NULL,
                quantity INT NOT NULL,
                line_total_cents INT NOT NULL,
                auto_review_done TINYINT(1) NOT NULL DEFAULT 0,
                review_clock_at DATETIME NULL,
                INDEX (order_id),
                INDEX (product_id)
            )',
            'CREATE TABLE IF NOT EXISTS store_order_events (
                id INT AUTO_INCREMENT PRIMARY KEY,
                order_id INT NOT NULL,
                status VARCHAR(20) NOT NULL,
                label VARCHAR(60) NULL,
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
                auto TINYINT(1) NOT NULL DEFAULT 0,
                body VARCHAR(2000) NOT NULL DEFAULT \'\',
                status VARCHAR(10) NOT NULL DEFAULT \'visible\',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY one_per_product (product_id, customer_id),
                INDEX (status, id)
            )',
            // (2026-12-19) the owner's choices, e.g. which NexaPOS shop's till phone receives the website's M-Pesa payments
            'CREATE TABLE IF NOT EXISTS store_settings (
                name VARCHAR(40) PRIMARY KEY,
                value TEXT NULL
            )',
            // M-Pesa payments (from the till phone's messages) used on orders: one code, one order
            'CREATE TABLE IF NOT EXISTS store_mpesa (
                id INT AUTO_INCREMENT PRIMARY KEY,
                order_id INT NOT NULL,
                code VARCHAR(16) NOT NULL UNIQUE,
                amount_cents BIGINT NOT NULL,
                payer_name VARCHAR(120) NOT NULL DEFAULT \'\',
                payer_phone VARCHAR(20) NOT NULL DEFAULT \'\',
                received_at VARCHAR(25) NOT NULL DEFAULT \'\',
                how VARCHAR(10) NOT NULL,
                inbox_claimed TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX (order_id)
            )',
            // (2026-12-19) each M-Pesa PIN prompt sent with Daraja (order_id NULL = the owner's KSh 1 test)
            'CREATE TABLE IF NOT EXISTS store_daraja (
                id INT AUTO_INCREMENT PRIMARY KEY,
                order_id INT NULL,
                checkout_id VARCHAR(80) NOT NULL UNIQUE,
                merchant_id VARCHAR(80) NOT NULL DEFAULT \'\',
                phone VARCHAR(15) NOT NULL,
                amount_shillings INT NOT NULL,
                status VARCHAR(10) NOT NULL DEFAULT \'waiting\',
                result_code VARCHAR(20) NOT NULL DEFAULT \'\',
                result_desc VARCHAR(200) NOT NULL DEFAULT \'\',
                receipt VARCHAR(16) NOT NULL DEFAULT \'\',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_checked_at TIMESTAMP NULL,
                INDEX (order_id),
                INDEX (status, created_at)
            )',
            // a customer pasting M-Pesa messages: counted so a code cannot be guessed
            'CREATE TABLE IF NOT EXISTS store_mpesa_tries (
                id INT AUTO_INCREMENT PRIMARY KEY,
                order_id INT NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX (order_id, created_at)
            )',
            // (2026-12-20) customer accounts: one-time backup codes of the authenticator, and wrong sign-in tries
            'CREATE TABLE IF NOT EXISTS store_customer_codes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                customer_id INT NOT NULL,
                code_hash CHAR(64) NOT NULL,
                used_at DATETIME NULL,
                INDEX (customer_id)
            )',
            'CREATE TABLE IF NOT EXISTS store_signin_tries (
                id INT AUTO_INCREMENT PRIMARY KEY,
                ip VARCHAR(45) NOT NULL,
                email VARCHAR(190) NOT NULL,
                created_at DATETIME NOT NULL,
                INDEX (email, created_at),
                INDEX (ip, created_at)
            )',
            // (2026-12-20) the Dynamic QR picture of an order (made once per amount; Safaricom is not asked again)
            // (owner 2026-12-21) each payment on an order paid in parts (the receipt lists them)
            'CREATE TABLE IF NOT EXISTS store_order_payments (
                id INT AUTO_INCREMENT PRIMARY KEY,
                order_id INT NOT NULL,
                amount_cents INT NOT NULL,
                method VARCHAR(40) NOT NULL,
                reference VARCHAR(60) NOT NULL DEFAULT \'\',
                created_at DATETIME NOT NULL,
                INDEX (order_id)
            )',
            // (owner 2026-12-21) coupons the owner gives one customer: an amount off one order
            'CREATE TABLE IF NOT EXISTS store_coupons (
                id INT AUTO_INCREMENT PRIMARY KEY,
                code VARCHAR(20) NOT NULL UNIQUE,
                customer_id INT NOT NULL,
                amount_cents INT NOT NULL,
                note VARCHAR(300) NOT NULL DEFAULT \'\',
                expires_on DATE NULL,
                order_id INT NULL,
                used_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                deleted_at DATETIME NULL,
                INDEX (customer_id),
                INDEX (order_id)
            )',
            // (owner 2026-12-28 "I the admin will just do a one time signature then buyer will just sign there on the website
            // digitally") the owner's signature, saved once and put on each agreement as it is signed
            'CREATE TABLE IF NOT EXISTS store_owner_signature (
                id TINYINT PRIMARY KEY,
                name VARCHAR(120) NOT NULL,
                png MEDIUMBLOB NOT NULL,
                saved_at DATETIME NOT NULL
            )',
            // one signed sale and delivery agreement per order: what was agreed (snapshot + terms version), the signatures
            // (the seller's copied in at signing, so a later change of the owner's signature leaves it as signed), and a fingerprint
            'CREATE TABLE IF NOT EXISTS store_agreements (
                order_id INT PRIMARY KEY,
                customer_id INT NOT NULL,
                terms_version VARCHAR(20) NOT NULL,
                snapshot MEDIUMTEXT NOT NULL,
                buyer_name VARCHAR(120) NOT NULL,
                buyer_id_no VARCHAR(40) NOT NULL DEFAULT \'\',
                buyer_png MEDIUMBLOB NOT NULL,
                witness_name VARCHAR(120) NOT NULL DEFAULT \'\',
                witness_id_no VARCHAR(40) NOT NULL DEFAULT \'\',
                witness_phone VARCHAR(30) NOT NULL DEFAULT \'\',
                witness_png MEDIUMBLOB NULL,
                seller_name VARCHAR(120) NOT NULL,
                seller_png MEDIUMBLOB NOT NULL,
                fingerprint CHAR(64) NOT NULL,
                ip VARCHAR(45) NOT NULL DEFAULT \'\',
                user_agent VARCHAR(255) NOT NULL DEFAULT \'\',
                signed_at DATETIME NOT NULL,
                INDEX (customer_id)
            )',
            'CREATE TABLE IF NOT EXISTS store_order_qr (
                order_id INT PRIMARY KEY,
                customer_id INT NOT NULL,
                amount_cents INT NOT NULL,
                png MEDIUMBLOB NOT NULL,
                created_at DATETIME NOT NULL,
                INDEX (customer_id, created_at),
                INDEX (created_at)
            )',
        ];
        foreach ($tables as $sql) {
            $pdo->exec($sql);
        }
        // (2026-12-19) storage / colour / condition choices on products; an item's name then carries the choice
        $column = $pdo->prepare('SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $column->execute(['store_products', 'options']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_products ADD COLUMN options TEXT NULL AFTER stock');
        }
        // (2026-12-19) photos with reviews: a customer's photo belongs to them (customer_id) and to their review (review_id)
        $column->execute(['store_images', 'review_id']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_images ADD COLUMN customer_id INT NULL AFTER product_id, ADD COLUMN review_id INT NULL AFTER customer_id, ADD INDEX (review_id, position)');
        }
        // (2026-12-21) photos of an item in a sale the owner recorded by hand (a sale made outside the online shop): seen only by
        // the owner and that order's buyer
        $column->execute(['store_images', 'order_item_id']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_images ADD COLUMN order_item_id INT NULL AFTER review_id, ADD INDEX (order_item_id, position)');
        }
        // (2026-12-21) a small copy of each photo for the shop's cards and thumbnails, made the first time it is asked for
        $column->execute(['store_images', 'thumb']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_images ADD COLUMN thumb MEDIUMBLOB NULL');
        }
        // (2026-12-19) every customer has a username; reviews show it partly hidden (never the email)
        $column->execute(['store_customers', 'username']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_customers ADD COLUMN username VARCHAR(30) NULL AFTER email, ADD UNIQUE KEY (username)');
        }
        $column->execute(['store_orders', 'eta_date']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_orders ADD COLUMN eta_date DATE NULL AFTER payment_details');
        }
        // (2026-12-19) the owner's own words for a status ("Clearing customs at Mombasa"), on the order and each update
        $column->execute(['store_orders', 'status_label']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_orders ADD COLUMN status_label VARCHAR(60) NULL AFTER status');
        }
        $column->execute(['store_order_events', 'label']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_order_events ADD COLUMN label VARCHAR(60) NULL AFTER status');
        }
        // (2026-12-19) Daraja: items the owner confirms before the customer pays; a prompt's receipt still to be marked
        // used in the till phone's inbox
        $column->execute(['store_products', 'confirm_first']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_products ADD COLUMN confirm_first TINYINT(1) NOT NULL DEFAULT 0 AFTER category');
        }
        $column->execute(['store_mpesa', 'inbox_claimed']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_mpesa ADD COLUMN inbox_claimed TINYINT(1) NOT NULL DEFAULT 1 AFTER how');
        }
        // (2026-12-19) a category for each product ("Phones"), so the shop can be browsed by kind
        $column->execute(['store_products', 'category']);
        if ($column->fetchColumn() === false) {
            $pdo->exec("ALTER TABLE store_products ADD COLUMN category VARCHAR(40) NOT NULL DEFAULT '' AFTER options");
        }
        // (2026-12-19) an automatic 5-star rating, clearly marked, when no review came within 5 days of delivery
        $column->execute(['store_reviews', 'auto']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_reviews ADD COLUMN auto TINYINT(1) NOT NULL DEFAULT 0 AFTER rating');
        }
        $column->execute(['store_order_items', 'auto_review_done']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_order_items ADD COLUMN auto_review_done TINYINT(1) NOT NULL DEFAULT 0');
        }
        // (owner 2026-12-28: "also do it for sales recorded outside the shop") the automatic rating for the sales the owner
        // records too, 5 days after the buyer could first review them (recorded, or moved to their account). The sales already
        // recorded (none had a rating made for them) get their 5 days from today; done once, when the column is added.
        $column->execute(['store_order_items', 'review_clock_at']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_order_items ADD COLUMN review_clock_at DATETIME NULL AFTER auto_review_done');
            $pdo->exec("UPDATE store_order_items i JOIN store_orders o ON o.id = i.order_id SET i.auto_review_done = 0, i.review_clock_at = UTC_TIMESTAMP()
                        WHERE o.payment_method = 'manual' AND i.auto_review_done = 1");
        }
        // (2026-12-20) a password (optional: the emailed code always works) and the authenticator app (optional)
        $column->execute(['store_customers', 'password_hash']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_customers ADD COLUMN password_hash VARCHAR(255) NULL, ADD COLUMN totp_secret VARCHAR(64) NULL,
                ADD COLUMN totp_pending VARCHAR(64) NULL, ADD COLUMN totp_pending_at DATETIME NULL, ADD COLUMN last_totp_step BIGINT NOT NULL DEFAULT 0');
        }
        $column->execute(['store_order_items', 'name']);
        if ((int) $column->fetchColumn() < 250) {
            $pdo->exec('ALTER TABLE store_order_items MODIFY name VARCHAR(250) NOT NULL');
        }
        // (2026-12-20) the shipping time the owner gives each product ("2-3 days in Nairobi"), shown on its page
        $column->execute(['store_products', 'shipping_time']);
        if ($column->fetchColumn() === false) {
            $pdo->exec("ALTER TABLE store_products ADD COLUMN shipping_time VARCHAR(80) NOT NULL DEFAULT '' AFTER category");
        }
        // (2026-12-20) a special price for a while (a discount): the price while it lasts, and when it ends (UTC; NULL = until removed)
        $column->execute(['store_products', 'sale_price_cents']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_products ADD COLUMN sale_price_cents INT NULL AFTER price_cents, ADD COLUMN sale_ends_at DATETIME NULL AFTER sale_price_cents');
        }
        // (2026-12-20) a sale the owner records by hand may have no account yet (attached later, when the buyer signs up)
        $nullable = $pdo->prepare('SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $nullable->execute(['store_orders', 'customer_id']);
        if ($nullable->fetchColumn() === 'NO') {
            $pdo->exec('ALTER TABLE store_orders MODIFY customer_id INT NULL');
        }
        // (2026-12-21) last-mile delivery: a kind per product (laptops pay the laptop fees), the region and fee on each order
        // (fee NULL with a region = the owner sets it when confirming; region NULL = an order from before, shipping included)
        $column->execute(['store_products', 'delivery_kind']);
        if ($column->fetchColumn() === false) {
            $pdo->exec("ALTER TABLE store_products ADD COLUMN delivery_kind VARCHAR(10) NOT NULL DEFAULT 'phone' AFTER shipping_time");
            $pdo->exec("UPDATE store_products SET delivery_kind = 'laptop' WHERE LOWER(category) LIKE '%laptop%' OR LOWER(name) LIKE '%laptop%' OR LOWER(name) LIKE '%macbook%'");
        }
        $column->execute(['store_orders', 'delivery_region']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_orders ADD COLUMN delivery_region VARCHAR(80) NULL AFTER delivery_town, ADD COLUMN delivery_fee_cents INT NULL AFTER delivery_region');
        }
        // (owner 2026-12-21) paying in parts: the owner's parts (JSON list of cents; NULL = in one go) and what is paid so far;
        // a coupon used on the order and the amount it took off
        $column->execute(['store_orders', 'parts']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_orders ADD COLUMN parts VARCHAR(400) NULL AFTER total_cents, ADD COLUMN paid_cents INT NOT NULL DEFAULT 0 AFTER parts');
        }
        $column->execute(['store_orders', 'discount_cents']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_orders ADD COLUMN coupon_code VARCHAR(20) NULL AFTER paid_cents, ADD COLUMN discount_cents INT NOT NULL DEFAULT 0 AFTER coupon_code');
        }
        // (owner 2026-12-21) when the (new-look) review email went out for the order; NULL = never, or the old plain one.
        // The sales recorded until this column came get the new-look email once (resendReviewMails); later ones never again.
        $column->execute(['store_orders', 'review_mail_at']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_orders ADD COLUMN review_mail_at TIMESTAMP NULL DEFAULT NULL');
            $pdo->prepare('INSERT IGNORE INTO store_settings (name, value) VALUES (?, ?)')
                ->execute(['review_resend_upto', (string) (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM store_orders')->fetchColumn()]);
        }
        // (owner 2026-12-29) a sale recorded by hand with only part paid: the owner invoices the balance (by_invoice = 1;
        // invoice_cents = what the owner asked for and is not paid yet, NULL = no invoice open). by_owner marks a payment the
        // owner recorded (cash, or money they checked), not one that came through the shop.
        $column->execute(['store_orders', 'by_invoice']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_orders ADD COLUMN by_invoice TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN invoice_cents INT NULL');
        }
        $column->execute(['store_order_payments', 'by_owner']);
        if ($column->fetchColumn() === false) {
            $pdo->exec('ALTER TABLE store_order_payments ADD COLUMN by_owner TINYINT(1) NOT NULL DEFAULT 0');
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

    /** "Mon 22 Dec 2026" from "2026-12-22". */
    private static function day(string $ymd): string
    {
        $t = strtotime($ymd . ' 12:00 UTC');
        return $t === false ? $ymd : gmdate('D j M Y', $t);
    }

    /** "KSh 1,250" or "KSh 1,250.50". */
    public static function money(int $cents): string
    {
        $whole = intdiv($cents, 100);
        $rest = $cents % 100;
        return 'KSh ' . number_format($whole) . ($rest !== 0 ? '.' . str_pad((string) $rest, 2, '0', STR_PAD_LEFT) : '');
    }

    private function mail(string $to, string $subject, string $text, ?string $html = null): void
    {
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        try {
            (new Mailer($this->config))->send($to, $subject, $text, $html, (string) ($this->config['notify_email'] ?? ''));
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
        $this->autoReviews();
        $rows = $this->pdo->query(
            "SELECT p.id, p.name, p.description, p.price_cents, p.sale_price_cents, p.sale_ends_at, p.stock, p.options, p.category, p.shipping_time, p.delivery_kind, p.confirm_first, p.created_at, p.updated_at,
                    (SELECT AVG(r.rating) FROM store_reviews r WHERE r.product_id = p.id AND r.status = 'visible') AS rating,
                    (SELECT COUNT(*) FROM store_reviews r WHERE r.product_id = p.id AND r.status = 'visible') AS reviews,
                    (SELECT COALESCE(SUM(i.quantity), 0) FROM store_order_items i JOIN store_orders o ON o.id = i.order_id
                     WHERE i.product_id = p.id AND o.status IN ('" . implode("','", self::PAID_STATUSES) . "')) AS sold
             FROM store_products p WHERE p.status = 'active' AND p.deleted_at IS NULL ORDER BY p.id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
        $images = $this->imagesFor(array_map(static fn (array $r): int => (int) $r['id'], $rows));
        $products = [];
        foreach ($rows as $row) {
            $products[] = $this->publicProduct($row, $images[(int) $row['id']] ?? []);
        }
        return [['success' => true, 'currency' => 'KES', 'paystack' => $this->paystackOffered(), 'mpesa_prompt' => $this->darajaReady(), 'products' => $products,
            'delivery' => $this->deliveryInfo()], 200];
    }

    /** @return array{0: array, 1: int} */
    public function product(int $id): array
    {
        $this->autoReviews();
        $find = $this->pdo->prepare(
            "SELECT p.id, p.name, p.description, p.price_cents, p.sale_price_cents, p.sale_ends_at, p.stock, p.options, p.category, p.shipping_time, p.delivery_kind, p.confirm_first, p.created_at, p.updated_at,
                    (SELECT AVG(r.rating) FROM store_reviews r WHERE r.product_id = p.id AND r.status = 'visible') AS rating,
                    (SELECT COUNT(*) FROM store_reviews r WHERE r.product_id = p.id AND r.status = 'visible') AS reviews,
                    (SELECT COALESCE(SUM(i.quantity), 0) FROM store_order_items i JOIN store_orders o ON o.id = i.order_id
                     WHERE i.product_id = p.id AND o.status IN ('" . implode("','", self::PAID_STATUSES) . "')) AS sold
             FROM store_products p WHERE p.id = ? AND p.status = 'active' AND p.deleted_at IS NULL"
        );
        $find->execute([$id]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return self::fail('This product is not available.', 404);
        }
        $reviews = $this->pdo->prepare(
            "SELECT r.id, r.rating, r.auto, r.body, r.created_at, c.username,
                    (SELECT MAX(e.created_at) FROM store_order_events e JOIN store_orders o ON o.id = e.order_id JOIN store_order_items i ON i.order_id = o.id
                     WHERE o.customer_id = r.customer_id AND i.product_id = r.product_id AND e.status = 'delivered') AS delivered_at
             FROM store_reviews r JOIN store_customers c ON c.id = r.customer_id
             WHERE r.product_id = ? AND r.status = 'visible' ORDER BY r.id DESC LIMIT 100"
        );
        $reviews->execute([$id]);
        $rows = $reviews->fetchAll(PDO::FETCH_ASSOC);
        $photos = $this->reviewImages(array_map(static fn (array $r): int => (int) $r['id'], $rows));
        $list = [];
        foreach ($rows as $r) {
            // only part of the customer's username is shown (never the email or the name)
            $list[] = ['rating' => (int) $r['rating'], 'body' => (string) $r['body'], 'name' => self::maskedUsername($r['username']), 'auto' => (int) $r['auto'] === 1,
                // every review comes from a delivered order: a verified purchase, with the day it was delivered
                'verified' => $r['delivered_at'] !== null, 'delivered_at' => $r['delivered_at'] === null ? null : (string) $r['delivered_at'],
                'created_at' => (string) $r['created_at'], 'images' => $photos[(int) $r['id']] ?? []];
        }
        $counts = $this->pdo->prepare("SELECT rating, COUNT(*) FROM store_reviews WHERE product_id = ? AND status = 'visible' GROUP BY rating");
        $counts->execute([$id]);
        $byStars = ['5' => 0, '4' => 0, '3' => 0, '2' => 0, '1' => 0];
        foreach ($counts->fetchAll(PDO::FETCH_NUM) as [$stars, $n]) {
            $byStars[(string) (int) $stars] = (int) $n;
        }
        $product = $this->publicProduct($row, $this->imagesFor([$id])[$id] ?? []);
        $product['review_list'] = $list;
        $product['rating_counts'] = $byStars;
        return [['success' => true, 'product' => $product, 'delivery' => $this->deliveryInfo()], 200];
    }

    private function publicProduct(array $row, array $imageIds): array
    {
        $stock = $row['stock'] === null ? null : (int) $row['stock'];
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'description' => (string) $row['description'],
            // (2026-12-20) while a discount lasts the price IS the discounted one (orders are charged it); was_price_cents is the
            // usual price, shown crossed out, and sale_ends the last day (Kenya time) or null (until the owner removes it)
            'price_cents' => self::priceNow($row),
            'was_price_cents' => self::priceNow($row) < (int) $row['price_cents'] ? (int) $row['price_cents'] : null,
            'sale_ends' => self::priceNow($row) < (int) $row['price_cents'] ? self::saleLastDay($row['sale_ends_at'] ?? null) : null,
            'options' => self::storedOptions($row['options'] ?? null),
            'category' => (string) ($row['category'] ?? ''),
            'added_at' => (string) ($row['created_at'] ?? ''),
            'confirm_first' => (int) ($row['confirm_first'] ?? 0) === 1,
            'in_stock' => $stock === null || $stock > 0,
            // the count only when few are left ("Only 3 left"); otherwise the shop does not show it
            'few_left' => $stock !== null && $stock > 0 && $stock <= 5 ? $stock : null,
            // (2026-12-20, owner) how many are left (null: the owner does not count this product's stock) and how many
            // were bought (paid orders and sales recorded by hand), shown next to "Add to cart"
            'stock_left' => $stock === null ? null : max(0, $stock),
            'sold' => (int) ($row['sold'] ?? 0),
            'shipping_time' => (string) ($row['shipping_time'] ?? ''),
            'delivery_kind' => self::deliveryKind($row['delivery_kind'] ?? null),
            'images' => $imageIds,
            'rating' => $row['rating'] === null ? null : round((float) $row['rating'], 1),
            'reviews' => (int) $row['reviews'],
        ];
    }

    // ---- discounts (2026-12-20) -----------------------------------------------------------------------------------------
    /** The price a product sells at now: its discount while that lasts, else its usual price. */
    private static function priceNow(array $row): int
    {
        $sale = $row['sale_price_cents'] ?? null;
        if ($sale === null || (int) $sale < 1 || (int) $sale >= (int) $row['price_cents']) {
            return (int) $row['price_cents'];
        }
        $ends = $row['sale_ends_at'] ?? null;
        if ($ends !== null && $ends !== '' && strtotime($ends . ' UTC') <= time()) {
            return (int) $row['price_cents'];
        }
        return (int) $sale;
    }

    /** A discount's end (stored UTC, 23:59:59 Kenya time of its last day) as that last day, "2026-12-24". */
    private static function saleLastDay(?string $endsUtc): ?string
    {
        if ($endsUtc === null || $endsUtc === '') {
            return null;
        }
        return gmdate('Y-m-d', strtotime($endsUtc . ' UTC') + 3 * 3600);
    }

    // ---- product options (2026-12-19): storage, colour, condition ------------------------------------------------------
    // Stored as {"storage":[{"label":"256GB","extra_cents":0},...],"colour":[...],"condition":[...]}; a group with no choices is
    // left out. The customer picks one choice of each group; the item's price is the product's price plus the choices' extras.
    // (2026-12-20 owner: + RAM; 2026-12-28 owner: + version, e.g. "UK version", "Dual SIM", named as typed). The same order as
    // GROUPS in the website's store.js: an item is named "256GB, 8GB RAM, UK version, Blue, 90% new" on both.
    public const OPTION_GROUPS = ['storage' => 'Storage', 'ram' => 'RAM', 'version' => 'Version', 'colour' => 'Colour', 'condition' => 'Condition'];
    public const CONDITIONS = ['80%', '85%', '90%', '95%', '99%', 'Used', 'Good', 'Very good', 'Excellent'];   // (2026-12-20 owner: + Used, Good, Very good, Excellent)
    private const MAX_CHOICES = 12;

    /**
     * (owner 2026-12-21: "make it accept weeks and months if I type") The shipping time stays the owner's own words; only
     * a time typed short is written out: "2-3 wks" -> "2-3 weeks", "1 mo" -> "1 month", "5d" -> "5 days", "1 weeks" ->
     * "1 week", "2 to 3 Months" -> "2 to 3 months". Anything else is kept exactly as typed. A bare "m" is left alone
     * (minutes? metres?).
     */
    public static function shippingWords(string $text): string
    {
        $units = ['d' => 'day', 'day' => 'day', 'days' => 'day', 'dys' => 'day', 'w' => 'week', 'wk' => 'week', 'wks' => 'week',
            'week' => 'week', 'weeks' => 'week', 'mo' => 'month', 'mos' => 'month', 'mth' => 'month', 'mths' => 'month',
            'month' => 'month', 'months' => 'month'];
        $out = preg_replace_callback('/\b(\d{1,3})(?:\s*(-|–|to)\s*(\d{1,3}))?\s*(days|day|dys|d|weeks|week|wks|wk|w|months|month|mths|mth|mos|mo)\b/iu',
            static function (array $m) use ($units): string {
                $unit = $units[strtolower($m[4])];
                $last = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : (int) $m[1];
                $range = $m[1] . (isset($m[3]) && $m[3] !== '' ? (strtolower($m[2]) === 'to' ? ' to ' : $m[2]) . $m[3] : '');
                return $range . ' ' . $unit . ($last === 1 ? '' : 's');
            }, $text);
        return is_string($out) ? mb_substr($out, 0, 80) : $text;
    }

    /** "80% new", "Good condition", "Used": how a condition is worded to customers (owner 2026-12-21: "80% new"). */
    public static function conditionWords(string $label): string
    {
        return preg_match('/^\d+%$/', $label) ? $label . ' new' : ($label === 'Used' ? $label : $label . ' condition');
    }

    /**
     * (owner 2026-12-21) A price for each storage + condition pair; (owner 2026-12-28) for each mix of any groups, e.g.
     * storage + colour ("512GB comes only in Natural Titanium"): options.prices = [{"storage":"512GB","colour":"Natural Titanium",
     * "extra_cents":N}, ...], each on top of the product's price (the groups in the table then add nothing themselves).
     * Every row names the same groups (at least two); a mix not in the list is not sold.
     */
    private const MAX_PRICE_ROWS = 400;

    /** The groups a price table is for, in OPTION_GROUPS order (from its first row; [] for none). */
    private static function priceGroups(array $rows): array
    {
        $first = $rows[0] ?? null;
        return is_array($first) ? array_values(array_filter(array_keys(self::OPTION_GROUPS), static fn (string $g): bool => array_key_exists($g, $first))) : [];
    }

    /** "512GB Natural Titanium 80% new": a row of the price table in words. */
    private static function comboWords(array $row, array $groups): string
    {
        return implode(' ', array_map(static fn (string $g): string => $g === 'condition' ? self::conditionWords((string) ($row[$g] ?? '')) : (string) ($row[$g] ?? ''), $groups));
    }

    /** The extra of the chosen mix, or null when it is not sold. */
    private static function comboExtra(array $options, array $chosen): ?int
    {
        $groups = self::priceGroups($options['prices'] ?? []);
        foreach ($options['prices'] ?? [] as $row) {
            $match = true;
            foreach ($groups as $g) {
                if (($chosen[$g] ?? null) !== $row[$g]) {
                    $match = false;
                    break;
                }
            }
            if ($match) {
                return $row['extra_cents'];
            }
        }
        return null;
    }

    /** The smallest (or largest) the choices add to the price: each group's cheapest, plus the cheapest storage + condition pair. */
    private static function optionsExtraRange(array $options): array
    {
        $low = 0;
        $high = 0;
        foreach ($options as $choices) {
            if ($choices !== []) {
                $extras = array_column($choices, 'extra_cents');
                $low += min($extras);
                $high += max($extras);
            }
        }
        return [$low, $high];
    }

    /** The options saved on a product (never fails: bad JSON reads as none). */
    private static function storedOptions(?string $json): array
    {
        $data = $json === null || $json === '' ? null : json_decode($json, true);
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach (array_keys(self::OPTION_GROUPS) as $group) {
            if (is_array($data[$group] ?? null) && $data[$group] !== []) {
                $out[$group] = array_values(array_map(static fn (array $c): array => ['label' => (string) $c['label'], 'extra_cents' => (int) $c['extra_cents']]
                    + (isset($c['image_id']) && is_int($c['image_id']) ? ['image_id' => $c['image_id']] : []), $data[$group]));
            }
        }
        if (is_array($data['prices'] ?? null) && $data['prices'] !== []) {
            $groups = self::priceGroups($data['prices']);
            if (count($groups) >= 2 && array_diff($groups, array_keys($out)) === []) {
                $out['prices'] = array_values(array_map(static function (array $p) use ($groups): array {
                    $row = [];
                    foreach ($groups as $g) {
                        $row[$g] = (string) ($p[$g] ?? '');
                    }
                    return $row + ['extra_cents' => (int) $p['extra_cents']];
                }, $data['prices']));
            }
        }
        return $out;
    }

    /** The owner's options for a product, checked: [options, null] or [null, problem]. A colour may show one of [$imageIds]. */
    private static function cleanOptions(mixed $value, int $price, array $imageIds = []): array
    {
        if ($value === null || $value === []) {
            return [[], null];
        }
        if (!is_array($value) || self::isList($value)) {
            return [null, 'The options could not be read.'];
        }
        $out = [];
        $pairs = $value['prices'] ?? null;
        unset($value['prices']);
        foreach ($value as $group => $choices) {
            if (!isset(self::OPTION_GROUPS[$group])) {
                return [null, 'Unknown option group.'];
            }
            $words = self::OPTION_GROUPS[$group];
            if (!is_array($choices) || !self::isList($choices) || count($choices) > self::MAX_CHOICES) {
                return [null, $words . ': at most ' . self::MAX_CHOICES . ' choices.'];
            }
            if ($choices === []) {
                continue;
            }
            $seen = [];
            $list = [];
            foreach ($choices as $choice) {
                if (!is_array($choice) || !self::validUtf8($choice['label'] ?? null)) {
                    return [null, $words . ': a choice could not be read.'];
                }
                $label = self::line($choice['label'] ?? '', 40);
                $extra = $choice['extra_cents'] ?? 0;
                if ($label === '') {
                    return [null, $words . ': give every choice a name (or remove it).'];
                }
                if ($group === 'condition' && !in_array($label, self::CONDITIONS, true)) {
                    return [null, 'Condition is one of ' . implode(', ', self::CONDITIONS) . '.'];
                }
                if (isset($seen[mb_strtolower($label)])) {
                    return [null, $words . ': "' . $label . '" is there twice.'];
                }
                if (!is_int($extra) || abs($extra) > self::MAX_PRICE_CENTS) {
                    return [null, $words . ': the price difference of "' . $label . '" could not be read.'];
                }
                $image = $choice['image_id'] ?? null;
                if ($image !== null && ($group !== 'colour' || !is_int($image) || !in_array($image, $imageIds, true))) {
                    return [null, $words . ': the photo of "' . $label . '" is not one of this product\'s photos.'];
                }
                $seen[mb_strtolower($label)] = true;
                $list[] = ['label' => $label, 'extra_cents' => $extra] + ($image !== null ? ['image_id' => $image] : []);
            }
            $out[$group] = $list;
        }
        // (owner 2026-12-21) a price for each storage + condition pair; (owner 2026-12-28) for each mix of any groups
        if ($pairs !== null && $pairs !== []) {
            if (!is_array($pairs) || !self::isList($pairs) || count($pairs) > self::MAX_PRICE_ROWS) {
                return [null, 'The price table could not be read (at most ' . self::MAX_PRICE_ROWS . ' prices).'];
            }
            $groups = self::priceGroups($pairs);
            if (count($groups) < 2) {
                return [null, 'The price table needs at least two groups, for example storage and colour.'];
            }
            foreach ($groups as $g) {
                if (!isset($out[$g])) {
                    return [null, 'The price table is for ' . strtolower(self::OPTION_GROUPS[$g]) . ' but the product has no ' . strtolower(self::OPTION_GROUPS[$g]) . ' choices.'];
                }
            }
            $labels = [];
            foreach ($groups as $g) {
                $labels[$g] = array_column($out[$g], 'label');
            }
            $list = [];
            foreach ($pairs as $pair) {
                if (!is_array($pair) || count(array_intersect(array_keys($pair), array_keys(self::OPTION_GROUPS))) !== count($groups)) {
                    return [null, 'Every price in the table must be for the same groups. Check the price table.'];
                }
                $row = [];
                foreach ($groups as $g) {
                    $v = $pair[$g] ?? null;
                    if (!is_string($v) || !in_array($v, $labels[$g], true)) {
                        return [null, 'A price is for a choice the product does not have. Check the price table.'];
                    }
                    $row[$g] = $v;
                }
                $key = implode("\x1F", $row);
                $words = self::comboWords($row, $groups);
                if (isset($list[$key])) {
                    return [null, $words . ' has two prices.'];
                }
                $extra = $pair['extra_cents'] ?? null;
                if (!is_int($extra) || abs($extra) > self::MAX_PRICE_CENTS) {
                    return [null, 'The price of ' . $words . ' could not be read.'];
                }
                $list[$key] = $row + ['extra_cents' => $extra];
            }
            // the row's price is the whole difference: the choices of the groups in the table add nothing on their own
            foreach ($groups as $group) {
                foreach ($out[$group] as $i => $choice) {
                    $out[$group][$i]['extra_cents'] = 0;
                }
            }
            $out['prices'] = array_values($list);
        }
        [$low, $high] = self::optionsExtraRange($out);
        $cheapest = $price + $low;
        $dearest = $price + $high;
        if ($cheapest < 1) {
            return [null, 'With these price differences the cheapest choice would cost nothing or less. Raise the price or the differences.'];
        }
        if ($dearest > self::MAX_PRICE_CENTS) {
            return [null, 'With these price differences the dearest choice costs more than KSh 1,000,000.'];
        }
        return [$out, null];
    }

    /**
     * What a customer chose for one cart line, checked against the product's options:
     * [extra cents, words like "256GB, Mint, 95% condition", choice key] or [null, problem].
     */
    private static function chosenOptions(array $productOptions, mixed $chosen, string $productName): array
    {
        if ($productOptions === []) {
            return [0, '', ''];
        }
        $chosen = is_array($chosen) ? $chosen : [];
        $extra = 0;
        $words = [];
        foreach ($productOptions as $group => $choices) {
            if ($group === 'prices') {
                continue;   // (checked below, once the storage and condition are known)
            }
            $label = $chosen[$group] ?? null;
            $match = null;
            foreach ($choices as $c) {
                if (is_string($label) && $c['label'] === $label) {
                    $match = $c;
                }
            }
            if ($match === null) {
                return [null, 'Choose the ' . strtolower(self::OPTION_GROUPS[$group]) . ' of ' . $productName . ' again: remove it from your cart and add it once more.'];
            }
            $extra += $match['extra_cents'];
            $words[] = match (true) {
                $group === 'condition' => self::conditionWords($match['label']),   // "95% new", "Good condition", "Used"
                $group === 'ram' && stripos($match['label'], 'ram') === false => $match['label'] . ' RAM',   // "8GB RAM"
                default => $match['label'],
            };
        }
        if (isset($productOptions['prices'])) {
            $pair = self::comboExtra($productOptions, $chosen);
            if ($pair === null) {
                return [null, $productName . ' is no longer sold in ' . self::comboWords($chosen, self::priceGroups($productOptions['prices'])) . ': remove it from your cart and choose again.'];
            }
            $extra += $pair;
        }
        return [$extra, implode(', ', $words), implode("\x1F", $words)];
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
    /**
     * A photo for everyone: the owner's photos (products), and a customer's photo only once it is on a review that is shown.
     * A customer's photo that was never posted, or is on a hidden review, is not served (the shop cannot be used to host
     * pictures, and a hidden review's photo is hidden too). $owner = the admin page, which sees every photo.
     */
    public function image(int $id, bool $owner = false, bool $small = false): ?array
    {
        // $small (2026-12-21): the small copy for the shop's cards and thumbnails (the full photo is only read to make it)
        $stmt = $this->pdo->prepare(
            'SELECT i.mime, i.customer_id, ' . ($small ? 'i.thumb, IF(i.thumb IS NULL, i.bytes, NULL) AS bytes' : 'NULL AS thumb, i.bytes')
            . ' FROM store_images i LEFT JOIN store_reviews r ON r.id = i.review_id
             WHERE i.id = ?' . ($owner ? '' : " AND i.order_item_id IS NULL AND (i.customer_id IS NULL OR r.status = 'visible')")
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $customer = $row['customer_id'] !== null;
        if ($small && $row['thumb'] !== null) {
            return ['mime' => 'image/jpeg', 'bytes' => (string) $row['thumb'], 'customer' => $customer];
        }
        if ($small) {
            $thumb = self::smallCopy((string) $row['bytes']);
            if ($thumb !== null) {
                $this->pdo->prepare('UPDATE store_images SET thumb = ? WHERE id = ?')->execute([$thumb, $id]);
                return ['mime' => 'image/jpeg', 'bytes' => $thumb, 'customer' => $customer];
            }
        }
        return ['mime' => (string) $row['mime'], 'bytes' => (string) $row['bytes'], 'customer' => $customer];
    }

    public const THUMB_SHORT_SIDE = 400;

    /**
     * The photo with its short side THUMB_SHORT_SIDE px (JPEG): the shop's square cards fill with it even on sharp phone
     * screens, at about half the bytes; null when the server cannot draw pictures or the photo is already that small (the
     * full photo is served then).
     */
    private static function smallCopy(string $bytes): ?string
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || min($info[0], $info[1]) <= self::THUMB_SHORT_SIDE) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }
        $scale = self::THUMB_SHORT_SIDE / min($info[0], $info[1]);
        $w = max(1, (int) round($info[0] * $scale));
        $h = max(1, (int) round($info[1] * $scale));
        $canvas = imagecreatetruecolor($w, $h);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $w, $h, (int) $info[0], (int) $info[1]);
        ob_start();
        imagejpeg($canvas, null, 80);
        $out = (string) ob_get_clean();
        return $out !== '' && strlen($out) < strlen($bytes) ? $out : null;
    }

    /** A photo of an item in one of the customer's own orders (a sale the owner recorded with photos); null for any other. */
    public function orderImage(array $customer, int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT i.mime, i.bytes FROM store_images i JOIN store_order_items t ON t.id = i.order_item_id JOIN store_orders o ON o.id = t.order_id
             WHERE i.id = ? AND o.customer_id = ?'
        );
        $stmt->execute([$id, $customer['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? ['mime' => (string) $row['mime'], 'bytes' => (string) $row['bytes'], 'customer' => true] : null;
    }

    /** @return array<int, list<int>> order item id => its photo ids in order */
    private function itemPhotos(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT id, order_item_id FROM store_images WHERE order_item_id IN (' . implode(',', array_fill(0, count($itemIds), '?')) . ') ORDER BY position, id');
        $stmt->execute(array_values($itemIds));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['order_item_id']][] = (int) $r['id'];
        }
        return $out;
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
        $customer = $this->codeSignIn($email, $device, $body);
        if (isset($customer['success'])) {
            $status = $customer['status'];
            unset($customer['status']);
            return [$customer, $status];
        }
        return $this->newSession($customer);
    }

    /**
     * The emailed code (every time: a code works once) and, when the account has the authenticator on, its code too -
     * checked FIRST, so a missing authenticator code does not spend the emailed one. Creates the account the first time.
     * Answers the customer row, or a refusal ['success' => false, 'status' => ...].
     */
    private function codeSignIn(string $email, string $device, array $body): array
    {
        $code = trim((string) ($body['code'] ?? ''));
        if ($code === '') {
            return ['success' => false, 'status' => 422, 'email_code_required' => true, 'message' => 'Enter the 4-digit code we emailed you.'];
        }
        $find = $this->pdo->prepare('SELECT * FROM store_customers WHERE email = ?');
        $find->execute([$email]);
        $existing = $find->fetch(PDO::FETCH_ASSOC);
        if ($existing && ($existing['totp_secret'] ?? null) !== null) {
            // (security review 2026-12-25) an authenticator code is only looked at for a try of a live emailed code
            // (asked for with this browser): it could otherwise be guessed without end here, as it is checked first
            if (is_string($body['totp'] ?? null) && trim($body['totp']) !== '') {
                $spent = (new EmailCheck($this->pdo, $this->config))->spendAttempt(['device_id' => $device, 'email' => $email]);
                if ($spent !== null) {
                    return ['success' => false, 'status' => $spent[1]] + $spent[0];
                }
            }
            $problem = $this->secondStep($existing, $body);
            if ($problem !== null) {
                return $problem;
            }
        }
        [$payload, $status] = (new EmailCheck($this->pdo, $this->config))->verify(['device_id' => $device, 'email' => $email, 'code' => $code]);
        if ($status !== 200 || ($payload['confirmed'] ?? false) !== true) {
            return ['success' => false, 'status' => $status] + $payload;
        }
        $this->pdo->prepare('INSERT INTO store_customers (email, created_at) VALUES (?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE email = email')->execute([$email]);
        $find->execute([$email]);
        return $find->fetch(PDO::FETCH_ASSOC);
    }

    /** The authenticator step of a sign-in: null when passed, else the refusal. */
    private function secondStep(array $customer, array $body): ?array
    {
        $given = is_string($body['totp'] ?? null) ? trim($body['totp']) : '';
        if ($given === '') {
            return ['success' => false, 'status' => 422, 'totp_required' => true, 'message' => 'Enter the 6-digit code from your authenticator app (or one of your backup codes).'];
        }
        if (!$this->useSecondFactor($customer, $given)) {
            return ['success' => false, 'status' => 422, 'totp_required' => true, 'message' => 'That authenticator code is not right. Type the code shown now, or a backup code.'];
        }
        return null;
    }

    /** Uses a 6-digit authenticator code (once) or an unused backup code of [$customer]. */
    private function useSecondFactor(array $customer, string $given): bool
    {
        if (($customer['totp_secret'] ?? null) === null) {
            return false;
        }
        $step = Totp::step((string) $customer['totp_secret'], $given, (int) $customer['last_totp_step']);
        if ($step !== null) {
            $mark = $this->pdo->prepare('UPDATE store_customers SET last_totp_step = ? WHERE id = ? AND last_totp_step < ?');
            $mark->execute([$step, $customer['id'], $step]);
            return $mark->rowCount() === 1;
        }
        if (!Totp::looksLikeBackup($given)) {
            return false;
        }
        $use = $this->pdo->prepare('UPDATE store_customer_codes SET used_at = UTC_TIMESTAMP() WHERE customer_id = ? AND code_hash = ? AND used_at IS NULL LIMIT 1');
        $use->execute([$customer['id'], Totp::backupHash($given)]);
        if ($use->rowCount() !== 1) {
            return false;
        }
        $left = $this->backupCodesLeft((int) $customer['id']);
        $this->mail((string) $customer['email'], 'A backup code was used on your NexaPOS shop account',
            "A backup code was just used to sign in to your NexaPOS shop account (" . $left . " left).\n\nIf this was not you, sign in, change your password and make new backup codes under Account > Security & sign in.",
            GlassEmail::notice('A backup code was used on your NexaPOS shop account', 'A backup code was used',
                'A backup code was just used to sign in to your NexaPOS shop account. ' . $left . ' left.',
                'Sign in, change your password and make new backup codes under Account > Security & sign in.'));
        return true;
    }

    private function backupCodesLeft(int $customerId): int
    {
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM store_customer_codes WHERE customer_id = ? AND used_at IS NULL');
        $count->execute([$customerId]);
        return (int) $count->fetchColumn();
    }

    /** A new sign-in for [$customer]: the token (shown once, kept hashed) and the account. @return array{0: array, 1: int} */
    private function newSession(array $customer): array
    {
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare('INSERT INTO store_sessions (token_hash, customer_id, created_at, expires_at) VALUES (?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . self::SESSION_DAYS . ' DAY))')
            ->execute([hash('sha256', $token), $customer['id']]);
        // old sessions of anyone are tidied now and then
        if (random_int(1, 20) === 1) {
            $this->pdo->exec('DELETE FROM store_sessions WHERE expires_at < UTC_TIMESTAMP()');
        }
        return [['success' => true, 'token' => $token, 'customer' => self::customerView($customer)], 200];
    }

    // ---- passwords and the authenticator (2026-12-20) ---------------------------------------------------------------
    private const PASSWORD_MIN = 8;
    private const TRIES_PER_EMAIL = 8;   // wrong passwords or authenticator codes for one account in 15 minutes
    private const TRIES_PER_IP = 30;

    private static function passwordProblem(mixed $password): ?string
    {
        if (!is_string($password) || strlen($password) < self::PASSWORD_MIN) {
            return 'Use a password of at least ' . self::PASSWORD_MIN . ' characters.';
        }
        if (strlen($password) > 200 || !self::validUtf8($password)) {
            return 'That password cannot be used.';
        }
        return null;
    }

    private function tooManyTries(string $email, string $ip): bool
    {
        $count = $this->pdo->prepare('SELECT (SELECT COUNT(*) FROM store_signin_tries WHERE email = ? AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)),
            (SELECT COUNT(*) FROM store_signin_tries WHERE ip = ? AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE))');
        $count->execute([$email, $ip]);
        [$byEmail, $byIp] = $count->fetch(PDO::FETCH_NUM);
        // ('' = no address: counted by the account only, never against one shared empty address)
        return (int) $byEmail >= self::TRIES_PER_EMAIL || ($ip !== '' && (int) $byIp >= self::TRIES_PER_IP);
    }

    private function wrongTry(string $email, string $ip): void
    {
        $this->pdo->prepare('INSERT INTO store_signin_tries (ip, email, created_at) VALUES (?, ?, UTC_TIMESTAMP())')->execute([substr($ip, 0, 45), substr($email, 0, 190)]);
        if (random_int(1, 50) === 1) {
            $this->pdo->exec('DELETE FROM store_signin_tries WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
        }
    }

    /** Email + password (+ the authenticator code when it is on). @return array{0: array, 1: int} */
    public function signInPassword(array $body, string $ip): array
    {
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $password = $body['password'] ?? null;
        if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || !is_string($password) || $password === '' || strlen($password) > 200) {
            return self::fail('Enter your email and password.');
        }
        if ($this->tooManyTries($email, $ip)) {
            return self::fail('Too many wrong tries. Wait 15 minutes, or sign in with an emailed code.', 429);
        }
        $find = $this->pdo->prepare('SELECT * FROM store_customers WHERE email = ?');
        $find->execute([$email]);
        $customer = $find->fetch(PDO::FETCH_ASSOC);
        $hash = $customer ? (string) ($customer['password_hash'] ?? '') : '';
        // the same work whether or not the account (or its password) exists
        $ok = password_verify($password, $hash !== '' ? $hash : '$2y$10$3ejskh5VmprRsI8T0WBmF.1GZCnr6JGPvpKoJbygGhsdxv5jD/yiG') && $hash !== '';
        if (!$ok) {
            $this->wrongTry($email, $ip);
            return self::fail('The email or password is wrong. No password yet? Sign in with an emailed code, then set one under Account > Security & sign in.', 401);
        }
        if (($customer['totp_secret'] ?? null) !== null) {
            $problem = $this->secondStep($customer, $body);
            if ($problem !== null) {
                if (($body['totp'] ?? '') !== '') {
                    $this->wrongTry($email, $ip);
                }
                $status = $problem['status'];
                unset($problem['status']);
                return [$problem, $status];
            }
        }
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $this->pdo->prepare('UPDATE store_customers SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $customer['id']]);
        }
        return $this->newSession($customer);
    }

    /** Forgot the password: the emailed code (and the authenticator when on) sets a new one; every other sign-in ends. @return array{0: array, 1: int} */
    public function resetPassword(array $body): array
    {
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $device = self::browserDevice($body);
        if ($device === null) {
            return self::fail('Reload the page and try again.');
        }
        if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return self::fail('Enter a valid email address.');
        }
        if (($problem = self::passwordProblem($body['password'] ?? null)) !== null) {
            return self::fail($problem);
        }
        $customer = $this->codeSignIn($email, $device, $body);
        if (isset($customer['success'])) {
            $status = $customer['status'];
            unset($customer['status']);
            return [$customer, $status];
        }
        $this->pdo->prepare('UPDATE store_customers SET password_hash = ? WHERE id = ?')->execute([password_hash((string) $body['password'], PASSWORD_DEFAULT), $customer['id']]);
        $this->pdo->prepare('DELETE FROM store_sessions WHERE customer_id = ?')->execute([$customer['id']]);
        $this->mail($email, 'Your NexaPOS shop password was set', "The password of your NexaPOS shop account was just set with a code sent to this email. Every other sign-in was ended.\n\nIf this was not you, sign in with an emailed code and set a new password at once.",
            GlassEmail::notice('Your NexaPOS shop password was set', 'Your password was set',
                'The password of your NexaPOS shop account was just set with a code sent to this email. Every other sign-in was ended.',
                'Sign in with an emailed code and set a new password at once.'));
        return $this->newSession($customer);
    }

    /** A signed-in customer sets or changes the password (the current one needed when there is one). @return array{0: array, 1: int} */
    public function changePassword(array $customer, array $body, string $authorization): array
    {
        $current = (string) ($customer['password_hash'] ?? '');
        if ($current !== '' && (!is_string($body['current'] ?? null) || !password_verify($body['current'], $current))) {
            return self::fail('Your current password is not right. Forgot it? Sign out and use "Forgot password".');
        }
        if (($problem = self::passwordProblem($body['password'] ?? null)) !== null) {
            return self::fail($problem);
        }
        $this->pdo->prepare('UPDATE store_customers SET password_hash = ? WHERE id = ?')->execute([password_hash((string) $body['password'], PASSWORD_DEFAULT), $customer['id']]);
        $this->endOtherSessions((int) $customer['id'], $authorization);
        $done = $current === '' ? 'set' : 'changed';
        $this->mail((string) $customer['email'], 'Your NexaPOS shop password was ' . $done, "The password of your NexaPOS shop account was just " . $done . ". Other sign-ins were ended.\n\nIf this was not you, sign in with an emailed code and set a new password at once.",
            GlassEmail::notice('Your NexaPOS shop password was ' . $done, 'Your password was ' . $done,
                'The password of your NexaPOS shop account was just ' . $done . '. Other sign-ins were ended.',
                'Sign in with an emailed code and set a new password at once.'));
        return [['success' => true, 'customer' => self::customerView($this->customerById((int) $customer['id']))], 200];
    }

    /** Step 1 of turning the authenticator on: a new key for the app (not used until a code proves it). @return array{0: array, 1: int} */
    public function totpBegin(array $customer): array
    {
        if (($customer['totp_secret'] ?? null) !== null) {
            return self::fail('The authenticator app is already on.', 409);
        }
        $secret = Totp::newSecret();
        $this->pdo->prepare('UPDATE store_customers SET totp_pending = ?, totp_pending_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$secret, $customer['id']]);
        return [['success' => true, 'key' => $secret, 'key_words' => Totp::words($secret), 'uri' => Totp::uri('NexaPOS shop', (string) $customer['email'], $secret)], 200];
    }

    /** Step 2: a code from the app turns it on and answers 8 backup codes (shown once). @return array{0: array, 1: int} */
    public function totpEnable(array $customer, array $body, string $authorization): array
    {
        $pending = (string) ($customer['totp_pending'] ?? '');
        if ($pending === '' || $customer['totp_pending_at'] === null || strtotime($customer['totp_pending_at'] . ' UTC') < time() - 1800) {
            return self::fail('Start again: press "Turn on" to get a new key.');
        }
        $step = Totp::step($pending, is_string($body['code'] ?? null) ? $body['code'] : '', 0);
        if ($step === null) {
            return self::fail('That code is not right. Check the time on your phone is set automatically, then type the code shown now.');
        }
        $codes = Totp::backupCodes(8);
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('UPDATE store_customers SET totp_secret = ?, last_totp_step = ?, totp_pending = NULL, totp_pending_at = NULL WHERE id = ?')->execute([$pending, $step, $customer['id']]);
            $this->pdo->prepare('DELETE FROM store_customer_codes WHERE customer_id = ?')->execute([$customer['id']]);
            $insert = $this->pdo->prepare('INSERT INTO store_customer_codes (customer_id, code_hash) VALUES (?, ?)');
            foreach ($codes as $code) {
                $insert->execute([$customer['id'], Totp::backupHash($code)]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        $this->endOtherSessions((int) $customer['id'], $authorization);
        $this->mail((string) $customer['email'], 'Two-step sign-in is on for your NexaPOS shop account', "Signing in to your NexaPOS shop account now also needs a code from your authenticator app (or a backup code). Other sign-ins were ended.\n\nIf this was not you, contact us at once.",
            GlassEmail::notice('Two-step sign-in is on for your NexaPOS shop account', 'Two-step sign-in is on',
                'Signing in to your NexaPOS shop account now also needs a code from your authenticator app (or a backup code). Other sign-ins were ended.',
                'Contact us at once: reply to this email.'));
        return [['success' => true, 'backup_codes' => $codes, 'customer' => self::customerView($this->customerById((int) $customer['id']))], 200];
    }

    /** Turns the authenticator off: needs a code from it (or a backup code). @return array{0: array, 1: int} */
    public function totpDisable(array $customer, array $body): array
    {
        if (($customer['totp_secret'] ?? null) === null) {
            return self::fail('The authenticator app is not on.', 409);
        }
        // (security review 2026-12-25) wrong codes count like wrong passwords: a stolen sign-in cannot guess its way past
        if ($this->tooManyTries((string) $customer['email'], '')) {
            return self::fail('Too many wrong codes. Wait 15 minutes and try again.', 429);
        }
        if (!$this->useSecondFactor($customer, is_string($body['code'] ?? null) ? trim($body['code']) : '')) {
            $this->wrongTry((string) $customer['email'], '');
            return self::fail('That code is not right. Type the code your authenticator app shows now, or a backup code.');
        }
        $this->pdo->prepare('UPDATE store_customers SET totp_secret = NULL, totp_pending = NULL, totp_pending_at = NULL WHERE id = ?')->execute([$customer['id']]);
        $this->pdo->prepare('DELETE FROM store_customer_codes WHERE customer_id = ?')->execute([$customer['id']]);
        $this->mail((string) $customer['email'], 'Two-step sign-in is off for your NexaPOS shop account', "Signing in to your NexaPOS shop account no longer needs an authenticator code.\n\nIf this was not you, sign in, change your password and turn it on again.",
            GlassEmail::notice('Two-step sign-in is off for your NexaPOS shop account', 'Two-step sign-in is off',
                'Signing in to your NexaPOS shop account no longer needs an authenticator code.',
                'Sign in, change your password and turn two-step sign-in on again.'));
        return [['success' => true, 'customer' => self::customerView($this->customerById((int) $customer['id']))], 200];
    }

    /** 8 new backup codes (the old ones stop working); needs a code from the authenticator. @return array{0: array, 1: int} */
    public function newBackupCodes(array $customer, array $body): array
    {
        if (($customer['totp_secret'] ?? null) === null) {
            return self::fail('Turn the authenticator app on first.', 409);
        }
        if ($this->tooManyTries((string) $customer['email'], '')) {
            return self::fail('Too many wrong codes. Wait 15 minutes and try again.', 429);
        }
        $step = Totp::step((string) $customer['totp_secret'], is_string($body['code'] ?? null) ? $body['code'] : '', (int) $customer['last_totp_step']);
        if ($step === null) {
            $this->wrongTry((string) $customer['email'], '');
            return self::fail('That code from your authenticator app is not right.');
        }
        $this->pdo->prepare('UPDATE store_customers SET last_totp_step = ? WHERE id = ?')->execute([$step, $customer['id']]);
        $codes = Totp::backupCodes(8);
        $this->pdo->prepare('DELETE FROM store_customer_codes WHERE customer_id = ?')->execute([$customer['id']]);
        $insert = $this->pdo->prepare('INSERT INTO store_customer_codes (customer_id, code_hash) VALUES (?, ?)');
        foreach ($codes as $code) {
            $insert->execute([$customer['id'], Totp::backupHash($code)]);
        }
        return [['success' => true, 'backup_codes' => $codes, 'customer' => self::customerView($this->customerById((int) $customer['id']))], 200];
    }

    /** Signs the customer out everywhere but this browser. */
    public function signOutOthers(array $customer, string $authorization): array
    {
        $this->endOtherSessions((int) $customer['id'], $authorization);
        return [['success' => true], 200];
    }

    private function endOtherSessions(int $customerId, string $authorization): void
    {
        $mine = preg_match('/^Bearer\s+([0-9a-f]{64})$/i', trim($authorization), $m) === 1 ? hash('sha256', strtolower($m[1])) : '';
        $this->pdo->prepare('DELETE FROM store_sessions WHERE customer_id = ? AND token_hash <> ?')->execute([$customerId, $mine]);
    }

    private function customerById(int $id): array
    {
        $find = $this->pdo->prepare('SELECT * FROM store_customers WHERE id = ?');
        $find->execute([$id]);
        return $find->fetch(PDO::FETCH_ASSOC) ?: [];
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
        return ['email' => (string) $c['email'], 'username' => (string) ($c['username'] ?? ''), 'name' => (string) $c['name'], 'phone' => (string) $c['phone'], 'address' => (string) $c['address'], 'town' => (string) $c['town'],
            'has_password' => ($c['password_hash'] ?? null) !== null, 'totp_on' => ($c['totp_secret'] ?? null) !== null];
    }

    /** @return array{0: array, 1: int} */
    public function me(array $customer): array
    {
        $customer['username'] = $this->usernameFor($customer);
        $view = self::customerView($customer);
        $view['backup_codes_left'] = $view['totp_on'] ? $this->backupCodesLeft((int) $customer['id']) : 0;
        return [['success' => true, 'customer' => $view], 200];
    }

    /**
     * The customer's username, made the first time it is needed: the letters of their first name (or else of the start of
     * their email, or "shopper") and 4 digits, e.g. "wanjiru4821". Unique; never changes.
     */
    private function usernameFor(array $customer): string
    {
        $have = $this->pdo->prepare('SELECT username FROM store_customers WHERE id = ?');
        $have->execute([$customer['id']]);
        $current = $have->fetchColumn();
        if (is_string($current) && $current !== '') {
            return $current;
        }
        $first = strtolower(explode(' ', trim((string) ($customer['name'] ?? '')))[0] ?? '');
        $base = substr(preg_replace('/[^a-z]/', '', $first) ?? '', 0, 10);
        if (strlen($base) < 2) {
            $base = substr(preg_replace('/[^a-z]/', '', strtolower(explode('@', (string) ($customer['email'] ?? ''))[0])) ?? '', 0, 10);
        }
        if (strlen($base) < 2) {
            $base = 'shopper';
        }
        for ($try = 0; $try < 25; $try++) {
            $candidate = $base . random_int($try < 15 ? 1000 : 10000, $try < 15 ? 9999 : 999999);
            try {
                $set = $this->pdo->prepare('UPDATE store_customers SET username = ? WHERE id = ? AND username IS NULL');
                $set->execute([$candidate, $customer['id']]);
            } catch (\PDOException $e) {
                if ((string) $e->getCode() === '23000') {
                    continue; // taken: another number
                }
                throw $e;
            }
            $have->execute([$customer['id']]);
            return (string) $have->fetchColumn();
        }
        throw new \RuntimeException('No free username.');
    }

    /** "w•••1": only the first and last letters (owner 2026-12-28: "only show the first and last letters"). */
    public static function maskedUsername(?string $username): string
    {
        $u = (string) $username;
        if ($u === '') {
            return 'A customer';
        }
        return strlen($u) <= 2 ? substr($u, 0, 1) . '•••' : substr($u, 0, 1) . '•••' . substr($u, -1);
    }

    /** (owner 2026-12-28 "I dont want the users email displayed anywhere") a name that is really an email is not shown. */
    private static function notEmail(string $name): string
    {
        return str_contains($name, '@') ? '' : $name;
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
        if (!in_array($method, ['paystack', 'request', 'mpesa'], true)) {
            return self::fail('Choose how you will pay.');
        }
        if ($method === 'paystack' && !$this->paystackOffered()) {
            return self::fail('Paying online is not available right now. Send an order request instead.', 503);
        }
        if ($method === 'mpesa' && !$this->darajaReady()) {
            return self::fail('Paying with M-Pesa here is not available right now. Send an order request instead.', 503);
        }
        $promptPhone = null;
        if ($method === 'mpesa') {
            $promptPhone = self::mpesaPhone(($body['mpesa_phone'] ?? '') !== '' ? $body['mpesa_phone'] : (is_array($body['delivery'] ?? null) ? ($body['delivery']['phone'] ?? '') : ''));
            if ($promptPhone === null) {
                return self::fail('Enter the M-Pesa phone number to pay from, like 0712345678.');
            }
        }
        $delivery = is_array($body['delivery'] ?? null) ? $body['delivery'] : [];
        foreach (['name', 'phone', 'address', 'town', 'notes', 'region'] as $field) {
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
            if (isset($item['options']) && (!is_array($item['options']) || !self::validUtf8(implode('', array_filter($item['options'], 'is_string'))))) {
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

        $find = $this->pdo->prepare('SELECT id, name, price_cents, sale_price_cents, sale_ends_at, stock, options, confirm_first, delivery_kind FROM store_products WHERE id IN (' . implode(',', array_fill(0, count($wanted), '?')) . ") AND status = 'active' AND deleted_at IS NULL");
        $find->execute(array_keys($wanted));
        $products = [];
        foreach ($find->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $products[(int) $p['id']] = $p;
        }
        foreach ($wanted as $id => $qty) {
            $p = $products[$id] ?? null;
            if ($p === null) {
                return self::fail('An item in your cart is no longer for sale. Remove it and try again.');
            }
            if ($p['stock'] !== null && (int) $p['stock'] < $qty) {
                return self::fail((int) $p['stock'] <= 0 ? $p['name'] . ' is out of stock.' : 'Only ' . (int) $p['stock'] . ' ' . $p['name'] . ' left.');
            }
            if ($method === 'mpesa' && (int) $p['confirm_first'] === 1) {
                return self::fail('We confirm ' . $p['name'] . ' with you before you pay. Send an order request instead.');
            }
        }
        // one line per product and choice (the same phone in 256GB and in 512GB is two lines)
        $lines = [];
        $total = 0;
        foreach ($items as $item) {
            $p = $products[$item['product_id']];
            [$extra, $words, $key] = self::chosenOptions(self::storedOptions($p['options']), $item['options'] ?? null, (string) $p['name']);
            if ($extra === null) {
                return self::fail($words);
            }
            $lineKey = $item['product_id'] . "\x1E" . $key;
            if (!isset($lines[$lineKey])) {
                $lines[$lineKey] = ['product_id' => (int) $item['product_id'], 'name' => (string) $p['name'] . ($words !== '' ? ' (' . $words . ')' : ''), 'unit' => self::priceNow($p) + $extra, 'qty' => 0, 'total' => 0];
            }
            $lines[$lineKey]['qty'] += $item['quantity'];
            $lines[$lineKey]['total'] += (self::priceNow($p) + $extra) * $item['quantity'];
            $total += (self::priceNow($p) + $extra) * $item['quantity'];
        }
        $lines = array_values($lines);
        // (2026-12-21) last-mile delivery: one fee, the highest of the items' kinds for the region; unknown = confirmed first
        [$region, $fee, $problem] = $this->deliveryFor($delivery['region'] ?? '', array_map(static fn (array $p): string => self::deliveryKind($p['delivery_kind'] ?? null), array_values($products)));
        if ($problem !== null) {
            return self::fail($problem);
        }
        // (owner 2026-12-21) a delivery fee still to confirm no longer stops paying now: the customer pays for the items, and
        // when the owner sets the fee they get an invoice for it (it becomes the second part of the order, see adminUpdateOrder)
        $total += $fee ?? 0;
        // (owner 2026-12-21) a coupon the owner gave this customer: its amount comes off the order
        $coupon = null;
        if (is_string($body['coupon'] ?? null) && trim($body['coupon']) !== '') {
            [$coupon, $problem] = $this->couponFor($customer, $body['coupon']);
            if ($problem !== null) {
                return self::fail($problem);
            }
            if ((int) $coupon['amount_cents'] >= $total) {
                return self::fail('Coupon ' . $coupon['code'] . ' takes ' . self::money((int) $coupon['amount_cents']) . ' off: use it on an order of more than that.');
            }
            $total -= (int) $coupon['amount_cents'];
        }
        if ($total <= 0 || $total > 2_000_000_000) {
            return self::fail('This order cannot be placed. Chat with us.');
        }

        $status = $method === 'request' ? 'requested' : 'pending_payment';
        $this->pdo->beginTransaction();
        try {
            $number = $this->newNumber();
            $this->pdo->prepare(
                'INSERT INTO store_orders (number, customer_id, status, payment_method, total_cents, coupon_code, discount_cents, delivery_name, delivery_phone, delivery_address, delivery_town, delivery_region, delivery_fee_cents, delivery_notes, ip_address, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            )->execute([$number, $customer['id'], $status, $method, $total, $coupon['code'] ?? null, (int) ($coupon['amount_cents'] ?? 0), $name, $phone, $address, $town, $region, $fee, $notes, $ip !== '' ? $ip : null]);
            $orderId = (int) $this->pdo->lastInsertId();
            if ($coupon !== null) {
                // once: two orders at the same moment cannot both use it
                $use = $this->pdo->prepare('UPDATE store_coupons SET order_id = ?, used_at = UTC_TIMESTAMP() WHERE id = ? AND order_id IS NULL AND deleted_at IS NULL');
                $use->execute([$orderId, $coupon['id']]);
                if ($use->rowCount() !== 1) {
                    $this->pdo->rollBack();
                    return self::fail('Coupon ' . $coupon['code'] . ' was just used on another order.');
                }
            }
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
        // the delivery details are kept on the account for next time: always when the customer ticks "save as my delivery
        // address" (save_address: true), otherwise only the ones the account did not have yet
        if (($body['save_address'] ?? false) === true) {
            $this->pdo->prepare('UPDATE store_customers SET name = ?, phone = ?, address = ?, town = ? WHERE id = ?')
                ->execute([$name, $phone, $address, $town, $customer['id']]);
        } else {
            $this->pdo->prepare("UPDATE store_customers SET name = IF(name = '', ?, name), phone = IF(phone = '', ?, phone), address = IF(address = '', ?, address), town = IF(town = '', ?, town) WHERE id = ?")
                ->execute([$name, $phone, $address, $town, $customer['id']]);
        }

        $summary = $this->itemsText($lines) . "\n" . self::deliveryLine(['delivery_region' => $region, 'delivery_fee_cents' => $fee])
            . ($coupon !== null ? "\nCoupon " . $coupon['code'] . ': -' . self::money((int) $coupon['amount_cents']) : '') . "\nTotal: " . self::money($total)
            . ($fee === null ? ' + delivery' : '') . "\n\nDeliver to: $name, $phone\n$address, $town" . ($region !== self::OTHER_REGION ? " ($region)" : '') . ($notes !== '' ? "\nNotes: $notes" : '');
        if ($method === 'request') {
            $this->mail($this->ownerEmail(), "New order request $number: " . self::money($total),
                "A customer sent an order request. Confirm it and give the payment details on the shop admin page.\n\nOrder: $number\nCustomer: " . $customer['email'] . "\n\n" . $summary);
            $this->mail((string) $customer['email'], "Your NexaPOS order request $number",
                "Thank you - we got your order request.\n\nWe will confirm it and send you the payment details. You can follow it on " . $this->siteBase() . "/account/\n\nOrder: $number\n" . $summary);
            return [['success' => true, 'order' => $this->orderView($this->orderByNumber($number))], 200];
        }
        $order = $this->orderByNumber($number);
        // M-Pesa: the PIN prompt on the customer's phone straight away (if it cannot be sent, the order waits on My account)
        if ($method === 'mpesa') {
            $prompt = $this->sendPrompt($order, $promptPhone);
            return [['success' => true, 'order' => $this->orderView($this->orderByNumber($number)), 'prompt' => $prompt], 200];
        }
        // Paystack: start the payment straight away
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

    private function event(int $orderId, string $status, string $note, bool $byOwner, ?string $label = null): void
    {
        $this->pdo->prepare('INSERT INTO store_order_events (order_id, status, label, note, by_owner, created_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())')
            ->execute([$orderId, $status, $label, mb_substr($note, 0, 1000), $byOwner ? 1 : 0]);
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
        $items = $this->pdo->prepare('SELECT id, product_id, name, unit_price_cents, quantity, line_total_cents FROM store_order_items WHERE order_id = ? ORDER BY id');
        $items->execute([$order['id']]);
        $itemRows = $items->fetchAll(PDO::FETCH_ASSOC);
        $photos = $this->itemPhotos(array_map(static fn (array $i): int => (int) $i['id'], $itemRows));
        $events = $this->pdo->prepare('SELECT status, label, note, by_owner, created_at FROM store_order_events WHERE order_id = ? ORDER BY id');
        $events->execute([$order['id']]);
        $status = (string) $order['status'];
        $view = [
            'number' => (string) $order['number'],
            'status' => $status,
            'status_words' => ($order['status_label'] ?? null) !== null ? (string) $order['status_label'] : (self::STATUS_WORDS[$status] ?? $status),
            'status_label' => ($order['status_label'] ?? null) === null ? null : (string) $order['status_label'],
            'payment' => (string) $order['payment_method'],
            'total_cents' => (int) $order['total_cents'],
            // (2026-12-21) last-mile delivery: the items, the fee (null: not set yet, or an order from before) and the region
            'items_cents' => (int) $order['total_cents'] - (int) ($order['delivery_fee_cents'] ?? 0) + (int) ($order['discount_cents'] ?? 0),
            // (2026-12-21) a coupon's amount off, and paying in parts
            'coupon_code' => ($order['coupon_code'] ?? null) === null ? null : (string) $order['coupon_code'],
            'discount_cents' => (int) ($order['discount_cents'] ?? 0),
            'parts' => $this->partsView($order),
            // (owner 2026-12-29) a sale recorded with only part paid: the balance is invoiced by the owner; amount_cents = the
            // invoice open now (0 = none yet: "an invoice for the balance will be sent soon")
            'invoice' => self::byInvoice($order) ? ['amount_cents' => self::dueNow($order)] : null,
            'paid_cents' => self::partsOf($order) !== null ? self::paidSoFar($order) : (in_array($status, self::PAID_STATUSES, true) ? (int) $order['total_cents'] : 0),
            'balance_cents' => self::partsOf($order) !== null ? self::balanceOf($order) : (in_array($status, self::PAID_STATUSES, true) ? 0 : (int) $order['total_cents']),
            'due_now_cents' => self::partsOf($order) !== null ? (self::balanceOf($order) > 0 ? self::dueNow($order) : 0) : (int) $order['total_cents'],
            'delivery_fee_cents' => ($order['delivery_fee_cents'] ?? null) === null ? null : (int) $order['delivery_fee_cents'],
            'delivery_region' => ($order['delivery_region'] ?? null) === null ? null : (string) $order['delivery_region'],
            'delivery_fee_pending' => ($order['delivery_region'] ?? null) !== null && ($order['delivery_fee_cents'] ?? null) === null,
            'currency' => (string) $order['currency'],
            'delivery' => [
                'name' => $forOwner ? (string) $order['delivery_name'] : self::notEmail((string) $order['delivery_name']), 'phone' => (string) $order['delivery_phone'],
                'address' => (string) $order['delivery_address'], 'town' => (string) $order['delivery_town'], 'notes' => (string) $order['delivery_notes'],
            ],
            'payment_details' => $order['payment_details'] === null ? null : (string) $order['payment_details'],
            'eta_date' => ($order['eta_date'] ?? null) === null ? null : (string) $order['eta_date'],
            'items' => array_map(static fn (array $i): array => [
                'product_id' => $i['product_id'] === null ? null : (int) $i['product_id'], 'name' => (string) $i['name'],
                'unit_price_cents' => (int) $i['unit_price_cents'], 'quantity' => (int) $i['quantity'], 'line_total_cents' => (int) $i['line_total_cents'],
                'photos' => $photos[(int) $i['id']] ?? [],
            ], $itemRows),
            'history' => array_map(static fn (array $e): array => [
                'status' => (string) $e['status'], 'status_words' => $e['label'] !== null ? (string) $e['label'] : (self::STATUS_WORDS[$e['status']] ?? (string) $e['status']),
                'note' => (string) $e['note'], 'by_owner' => (int) $e['by_owner'] === 1, 'at' => (string) $e['created_at'],
            ], $events->fetchAll(PDO::FETCH_ASSOC)),
            'created_at' => (string) $order['created_at'],
            'paid_at' => $order['paid_at'] === null ? null : (string) $order['paid_at'],
            'can_pay_online' => self::payable($order, ['pending_payment', 'awaiting_payment']) && $this->paystackOffered(),
            'can_cancel' => in_array($status, ['pending_payment', 'requested', 'awaiting_payment'], true) && self::paidSoFar($order) === 0,
            'can_pay_mpesa' => self::payable($order, ['awaiting_payment']) && $this->inboxShopId() > 0,
            'can_prompt_mpesa' => self::payable($order, ['pending_payment', 'awaiting_payment']) && $this->darajaReady(),
            'can_qr_mpesa' => self::payable($order, ['awaiting_payment']) && $this->qrReady(),
            'mpesa_prompt' => $this->lastPrompt((int) $order['id']),
            'receipt' => $this->receiptInfo($order),
            'agreement_signed_at' => $this->agreementSignedAt((int) $order['id']),
        ];
        if ($view['receipt'] !== null) {
            $view['receipt']['check_url'] = $this->siteBase() . '/account/#check=' . $view['receipt']['number'] . '.' . $this->receiptCheckCode($view['receipt']['number']);
        }
        if (!$forOwner && self::byInvoice($order)) {
            // (owner 2026-12-29 "the remaining balance ... not seen in users dashboard ... they just see partial payment and an
            // invoice will be sent soon") the buyer gets no balance: balance_cents = only what is invoiced now (0 = no invoice)
            $open = self::balanceOf($order) > 0 && $status !== 'cancelled';
            $view['part_payment'] = $open;
            $view['balance_cents'] = $open ? self::dueNow($order) : 0;
            $view['parts']['list'] = [];
            $view['parts']['part_now'] = 0;
            if ($view['receipt'] !== null) {
                $view['receipt']['balance_cents'] = 0;
                $view['receipt']['part_payment'] = $open;
            }
        }
        if ($forOwner) {
            $c = $this->pdo->prepare('SELECT email, name, phone FROM store_customers WHERE id = ?');
            $c->execute([$order['customer_id']]);
            $customer = $c->fetch(PDO::FETCH_ASSOC) ?: ['email' => '', 'name' => '', 'phone' => ''];
            $view['customer'] = ['email' => (string) $customer['email'], 'name' => (string) $customer['name'], 'phone' => (string) $customer['phone']];
            $view['has_account'] = $order['customer_id'] !== null;
            $view['customer_id'] = $order['customer_id'] === null ? null : (int) $order['customer_id'];
            // (2026-12-21) when the review email went out (sales recorded by hand, and delivered orders); null = not (yet)
            $view['review_mail_at'] = ($order['review_mail_at'] ?? null) === null ? null : (string) $order['review_mail_at'];
            $view['stock_taken'] = (int) $order['stock_taken'] === 1;
            $p = $this->pdo->prepare('SELECT reference, amount_minor, status, paystack_status, created_at, paid_at FROM store_payments WHERE order_id = ? ORDER BY id');
            $p->execute([$order['id']]);
            $view['payments'] = $p->fetchAll(PDO::FETCH_ASSOC);
            $m = $this->pdo->prepare('SELECT code, amount_cents, payer_name, payer_phone, received_at, how, created_at FROM store_mpesa WHERE order_id = ? ORDER BY id');
            $m->execute([$order['id']]);
            $view['mpesa'] = $m->fetchAll(PDO::FETCH_ASSOC);
            $d = $this->pdo->prepare('SELECT phone, amount_shillings, status, result_code, result_desc, receipt, created_at FROM store_daraja WHERE order_id = ? ORDER BY id');
            $d->execute([$order['id']]);
            $view['prompts'] = $d->fetchAll(PDO::FETCH_ASSOC);
        }
        return $view;
    }

    /** The parts of an order paid in parts, each with what is paid of it; null when it is paid in one go. */
    private function partsView(array $order): ?array
    {
        $parts = self::partsOf($order);
        if ($parts === null) {
            return null;
        }
        $left = self::paidSoFar($order);
        $out = [];
        foreach ($parts as $part) {
            $paid = min($part, max(0, $left));
            $left -= $paid;
            $out[] = ['amount_cents' => $part, 'paid_cents' => $paid];
        }
        $p = $this->pdo->prepare('SELECT amount_cents, method, reference, created_at FROM store_order_payments WHERE order_id = ? ORDER BY id');
        $p->execute([$order['id']]);
        return ['list' => $out, 'payments' => array_map(static fn (array $r): array => [
            'amount_cents' => (int) $r['amount_cents'], 'method' => (string) $r['method'], 'reference' => (string) $r['reference'], 'at' => (string) $r['created_at'],
        ], $p->fetchAll(PDO::FETCH_ASSOC)), 'part_now' => self::partNumber($order)];
    }

    // ---- the customer's account ----------------------------------------------------------------------------------------
    /** @return array{0: array, 1: int} */
    public function myOrders(array $customer): array
    {
        $this->matchMpesa();
        $stmt = $this->pdo->prepare('SELECT * FROM store_orders WHERE customer_id = ? ORDER BY id DESC LIMIT 100');
        $stmt->execute([$customer['id']]);
        $orders = array_map(fn (array $o): array => $this->orderView($o), $stmt->fetchAll(PDO::FETCH_ASSOC));
        // products delivered to them, for "Write a review"
        $reviewable = $this->pdo->prepare(
            "SELECT DISTINCT i.product_id, p.name, r.id AS review_id, r.rating, r.auto, r.body, r.status
             FROM store_order_items i JOIN store_orders o ON o.id = i.order_id
             JOIN store_products p ON p.id = i.product_id AND p.deleted_at IS NULL
             LEFT JOIN store_reviews r ON r.product_id = i.product_id AND r.customer_id = o.customer_id
             WHERE o.customer_id = ? AND o.status = 'delivered'"
        );
        $reviewable->execute([$customer['id']]);
        $reviewRows = $reviewable->fetchAll(PDO::FETCH_ASSOC);
        $photos = $this->reviewImages(array_values(array_filter(array_map(static fn (array $r): int => (int) $r['review_id'], $reviewRows))));
        $reviews = array_map(static fn (array $r): array => [
            'product_id' => (int) $r['product_id'], 'name' => (string) $r['name'],
            'rating' => $r['rating'] === null ? null : (int) $r['rating'], 'body' => (string) ($r['body'] ?? ''),
            'hidden' => ($r['status'] ?? 'visible') === 'hidden',
            'images' => $photos[(int) $r['review_id']] ?? [],
            'auto' => (int) ($r['auto'] ?? 0) === 1,
        ], $reviewRows);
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
        if (!in_array($order['status'], ['pending_payment', 'requested', 'awaiting_payment'], true) || self::paidSoFar($order) > 0) {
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
        if (!self::payable($order, ['pending_payment', 'awaiting_payment'])) {
            return [['success' => true, 'order' => $this->orderView($order)], 200];
        }
        if (!$this->paystackOffered()) {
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
        $due = self::dueNow($order);   // (2026-12-21) paid in parts: the part due now
        $open = $this->pdo->prepare(
            "SELECT reference, authorization_url FROM store_payments WHERE order_id = ? AND status = 'pending' AND amount_minor = ? AND authorization_url IS NOT NULL
             AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . self::PAYMENT_REUSE_MINUTES . ' MINUTE) ORDER BY id DESC LIMIT 1'
        );
        $open->execute([$order['id'], $due]);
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
            ->execute([$order['id'], $reference, $due, $order['currency']]);
        $paymentId = (int) $this->pdo->lastInsertId();
        try {
            $answer = $this->paystack->initialize([
                'email' => $email,
                'amount' => $due,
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
        $this->checkPrompts((int) $order['id']);
        if ($order['status'] === 'awaiting_payment') {
            $this->matchMpesa(true);
        }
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
        $note = 'Paid with Paystack (' . $payment['reference'] . ').';
        if (self::partsOf($order) !== null) {
            // (2026-12-21) one part of an order paid in parts
            $this->receivePart($order, (int) $payment['amount_minor'], 'Paystack', (string) $payment['reference'], 'Paid with Paystack (' . $payment['reference'] . '): ' . self::money((int) $payment['amount_minor']) . '.', false);
        } elseif (in_array($order['status'], self::PAID_STATUSES, true)) {
            $this->pdo->prepare('UPDATE store_orders SET paid_at = COALESCE(paid_at, UTC_TIMESTAMP()) WHERE id = ?')->execute([$order['id']]);
            // already marked paid by the owner: keep the status, record the payment
            $this->event((int) $order['id'], (string) $order['status'], $note . ' The order was already marked paid - check for a double payment.', false);
        } else {
            $this->pdo->prepare('UPDATE store_orders SET paid_at = COALESCE(paid_at, UTC_TIMESTAMP()) WHERE id = ?')->execute([$order['id']]);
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
        $this->sendReceipt((int) $order['id'], $email);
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
    private function moveTo(array $order, string $status, string $note, bool $byOwner, ?string $label = null): array
    {
        $warnings = [];
        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->prepare('SELECT * FROM store_orders WHERE id = ? FOR UPDATE');
            $lock->execute([$order['id']]);
            $order = $lock->fetch(PDO::FETCH_ASSOC);
            $shouldHold = in_array($status, self::STOCK_TAKEN_IN, true);
            $holds = (int) $order['stock_taken'] === 1;
            // a sale the owner recorded by hand never touches the shop's stock (the item left outside the online shop)
            if ($shouldHold !== $holds && $order['payment_method'] !== 'manual') {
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
            // (2026-12-21) an order paid in parts counts as paid once nothing is left (not when it moves on with a balance)
            $this->pdo->prepare('UPDATE store_orders SET status = ?, status_label = ?, updated_at = UTC_TIMESTAMP(), paid_at = IF(? AND paid_at IS NULL AND (parts IS NULL OR paid_cents >= total_cents), UTC_TIMESTAMP(), paid_at) WHERE id = ?')
                ->execute([$status, $label, in_array($status, self::PAID_STATUSES, true) ? 1 : 0, $order['id']]);
            // (2026-12-21) a coupon on an order cancelled before anything was paid can be used again; reopened, it is taken back
            if (($order['coupon_code'] ?? null) !== null) {
                if ($status === 'cancelled' && $order['status'] !== 'cancelled' && (int) $order['paid_cents'] === 0) {
                    $this->pdo->prepare('UPDATE store_coupons SET order_id = NULL, used_at = NULL WHERE order_id = ?')->execute([$order['id']]);
                    $note = trim($note . ' Coupon ' . $order['coupon_code'] . ' can be used again.');
                } elseif ($status !== 'cancelled' && $order['status'] === 'cancelled') {
                    $back = $this->pdo->prepare('UPDATE store_coupons SET order_id = ?, used_at = UTC_TIMESTAMP() WHERE code = ? AND (order_id IS NULL OR order_id = ?)');
                    $back->execute([$order['id'], $order['coupon_code'], $order['id']]);
                    if ($back->rowCount() !== 1) {
                        $warnings[] = 'Coupon ' . $order['coupon_code'] . ' was used on another order meanwhile: this order still has its ' . self::money((int) $order['discount_cents']) . ' off.';
                    }
                }
            }
            $this->event((int) $order['id'], $status, trim($note . ($warnings !== [] ? ' ' . implode(' ', $warnings) : '')), $byOwner, $label);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $warnings;
    }

    // ---- M-Pesa from the owner's till phone (2026-12-19) ----------------------------------------------------------------
    // The customer pays the owner's own till or paybill. Safaricom's "payment received" SMS reaches the owner's till phone,
    // which passes it on to the owner's NexaPOS shop on the sync server (the payment inbox the tills use). This server
    // reads that inbox (store_inbox_*, admin secret) and uses a code on ONE order - then no till can use it on a sale.
    //  - automatically, only when certain: the paybill account number is the order number, or the amount is exactly one
    //    waiting order's total AND the payer's phone is that order's phone;
    //  - otherwise the customer pastes the M-Pesa message they got: only the CODE is taken from it, and the payment is
    //    what the till phone passed on (never the pasted text), received after the order, for at least its total;
    //  - or the owner types a code on the order.
    private const MPESA_CHECK_EVERY_SECONDS = 30;
    private const MPESA_TRIES_PER_HOUR = 10;

    private function setting(string $name): ?string
    {
        $stmt = $this->pdo->prepare('SELECT value FROM store_settings WHERE name = ?');
        $stmt->execute([$name]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    private function saveSetting(string $name, ?string $value): void
    {
        $this->pdo->prepare('INSERT INTO store_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')->execute([$name, $value]);
    }

    // ---- last-mile delivery fees (owner 2026-12-21) ----------------------------------------------------------------------
    private static function deliveryKind(mixed $kind): string
    {
        return is_string($kind) && isset(self::DELIVERY_KINDS[$kind]) ? $kind : 'phone';
    }

    /** The owner's regions and fees: [['region' => 'Nairobi', 'phone' => 35000, 'laptop' => 75000], ...]; null = confirm first. */
    private function deliveryFees(): array
    {
        $this->addKisiiOnce();
        $raw = $this->setting('delivery_fees');
        $list = $raw === null ? null : json_decode($raw, true);
        return is_array($list) ? $list : self::DEFAULT_DELIVERY_FEES;
    }

    private bool $kisiiChecked = false;

    /**
     * (owner 2026-12-21: "to Kisii is also 350") Kisii is added ONCE to the owner's places, KSh 350 for phones and small
     * items (laptops: the owner confirms the fee). The owner's other places and fees are kept; if the owner already has
     * Kisii, or removes it later, it is not touched again.
     */
    private function addKisiiOnce(): void
    {
        if ($this->kisiiChecked) {
            return;
        }
        $this->kisiiChecked = true;
        if ($this->setting('delivery_kisii_added') !== null) {
            return;
        }
        $raw = $this->setting('delivery_fees');
        $list = $raw === null ? null : json_decode($raw, true);
        $list = is_array($list) ? $list : self::DEFAULT_DELIVERY_FEES;
        $has = false;
        foreach ($list as $row) {
            $has = $has || (is_array($row) && strcasecmp((string) ($row['region'] ?? ''), 'Kisii') === 0);
        }
        if (!$has && count($list) < self::MAX_REGIONS) {
            $list[] = ['region' => 'Kisii', 'phone' => 35000, 'laptop' => null];
            $this->saveSetting('delivery_fees', json_encode($list, JSON_UNESCAPED_UNICODE));
        }
        $this->saveSetting('delivery_kisii_added', '1');
    }

    /**
     * What the shop shows: the owner's places and fees, every Kenyan town by county (owner 2026-12-21; Nairobi first, then
     * A to Z), the counties whose fee covers all their towns, and the "somewhere else" choice.
     */
    private function deliveryInfo(): array
    {
        $counties = array_keys(KenyaTowns::BY_COUNTY);
        usort($counties, static fn (string $a, string $b): int => ($a === 'Nairobi' ? -1 : ($b === 'Nairobi' ? 1 : strcmp($a, $b))));
        return ['regions' => $this->deliveryFees(), 'other' => self::OTHER_REGION, 'kinds' => self::DELIVERY_KINDS,
            'towns' => array_map(static fn (string $c): array => ['county' => $c, 'towns' => KenyaTowns::BY_COUNTY[$c]], $counties),
            'county_wide' => KenyaTowns::countyWideList()];
    }

    /** The owner's place with this name (any letter case), or null. */
    private function feeRow(string $name): ?array
    {
        foreach ($this->deliveryFees() as $row) {
            if (strcasecmp((string) $row['region'], $name) === 0) {
                return $row;
            }
        }
        return null;
    }

    /**
     * The region an order goes to and its fee: [region name, fee cents or null (the owner sets it), problem or null].
     * One fee per order: the highest of its items' kinds; null when the region has no fee for one of them.
     * @param list<string> $kinds
     */
    private function deliveryFor(mixed $region, array $kinds): array
    {
        $wanted = self::line($region, 80);
        if ($wanted === '') {
            return ['', null, 'Choose the region you want it delivered to.'];
        }
        if (strcasecmp($wanted, self::OTHER_REGION) === 0) {
            return [self::OTHER_REGION, null, null];
        }
        // the owner's own place first; else a Kenyan town: its own fee, else its county's (only where a county fee covers
        // all its towns), else the owner confirms the fee
        $row = $this->feeRow($wanted);
        $name = $row !== null ? (string) $row['region'] : null;
        if ($row === null) {
            $name = KenyaTowns::townName($wanted);
            if ($name === null) {
                return ['', null, 'Choose your delivery town again: the list has changed. Reload the page if you do not see it.'];
            }
            $county = (string) KenyaTowns::countyOf($name);
            $row = KenyaTowns::countyWide($county) ? $this->feeRow($county) : null;
            if ($row === null) {
                return [$name, null, null];
            }
        }
        $fee = 0;
        foreach (array_unique($kinds) as $kind) {
            $f = $row[$kind] ?? null;
            if (!is_int($f)) {
                return [$name, null, null];
            }
            $fee = max($fee, $f);
        }
        return [$name, $fee, null];
    }

    /** @return array{0: array, 1: int} */
    public function adminDeliveryFees(): array
    {
        return [['success' => true] + $this->deliveryInfo(), 200];
    }

    /** The owner's regions and fees (a fee left empty: the owner confirms the fee for that place first). @return array{0: array, 1: int} */
    public function adminSaveDeliveryFees(array $body): array
    {
        $regions = $body['regions'] ?? null;
        if (!is_array($regions) || !self::isList($regions) || count($regions) > self::MAX_REGIONS) {
            return self::fail('At most ' . self::MAX_REGIONS . ' places.');
        }
        $clean = [];
        $seen = [];
        foreach ($regions as $row) {
            if (!is_array($row) || !self::validUtf8($row['region'] ?? null)) {
                return self::fail('Some of the text could not be read. Type it again.');
            }
            $name = self::line($row['region'] ?? '', 60);
            if ($name === '') {
                return self::fail('Give every place a name, or remove it.');
            }
            if (strcasecmp($name, self::OTHER_REGION) === 0) {
                return self::fail('"' . self::OTHER_REGION . '" is always offered; give your places other names.');
            }
            if (isset($seen[mb_strtolower($name)])) {
                return self::fail($name . ' is in the list twice.');
            }
            $seen[mb_strtolower($name)] = true;
            $out = ['region' => $name];
            foreach (array_keys(self::DELIVERY_KINDS) as $kind) {
                $fee = $row[$kind] ?? null;
                if ($fee !== null && (!is_int($fee) || $fee < 0 || $fee > self::MAX_DELIVERY_FEE_CENTS)) {
                    return self::fail($name . ': write the fee in shillings, from 0 to 100,000 (or leave it empty to confirm it first).');
                }
                $out[$kind] = $fee;
            }
            $clean[] = $out;
        }
        $this->saveSetting('delivery_fees', json_encode($clean, JSON_UNESCAPED_UNICODE));
        return [['success' => true] + $this->deliveryInfo(), 200];
    }

    /** "Last-mile delivery (Nairobi): KSh 350", or the words for a fee the owner still sets; '' for orders from before. */
    private static function deliveryLine(array $order): string
    {
        $region = $order['delivery_region'] ?? null;
        if ($region === null) {
            return ($order['delivery_fee_cents'] ?? null) !== null ? 'Last-mile delivery: ' . self::money((int) $order['delivery_fee_cents']) : '';
        }
        $where = $region === self::OTHER_REGION ? '' : ' (' . $region . ')';
        return ($order['delivery_fee_cents'] ?? null) === null
            ? 'Last-mile delivery' . $where . ': we tell you the fee when we confirm your order.'
            : 'Last-mile delivery' . $where . ': ' . self::money((int) $order['delivery_fee_cents']);
    }

    /**
     * Paystack offered at checkout and on orders: set up on the server AND switched on by the owner (2026-12-19: off until
     * the owner switches it on - order requests only). Payments already started are still checked either way.
     */
    private function paystackOffered(): bool
    {
        return ($this->paystack?->enabled() ?? false) && $this->setting('paystack_offered') === '1';
    }

    /** The NexaPOS shop whose till phone receives the website's M-Pesa payments (0 = none chosen). */
    private function inboxShopId(): int
    {
        return (int) ($this->setting('mpesa_shop_id') ?? 0);
    }

    /** One call to the sync server's store_inbox_* actions, server to server. @return array{0: int, 1: array} */
    private function platform(string $action, array $query = [], ?array $body = null): array
    {
        $secret = (string) ($this->config['admin_secret'] ?? '');
        $base = rtrim((string) ($this->config['platform_base_url'] ?? ''), '/');
        if ($secret === '' || $base === '') {
            return [0, []];
        }
        $ch = curl_init($base . '?' . http_build_query(['action' => $action] + $query));
        $headers = ['Accept: application/json', 'X-Admin-Secret: ' . $secret];
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 8];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_CUSTOMREQUEST] = 'POST';
            $options[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false) {
            return [0, []];
        }
        $data = json_decode((string) $raw, true);
        return [$status, is_array($data) ? $data : []];
    }

    /** A Kenyan phone as 10 digits starting 0 ("0712345678"); '*' kept where M-Pesa hides digits. Null if not one. */
    private static function phoneKey(string $phone): ?string
    {
        $p = preg_replace('/[^0-9*]/', '', $phone) ?? '';
        if (str_starts_with($p, '254') && strlen($p) === 12) {
            $p = '0' . substr($p, 3);
        } elseif (strlen($p) === 9 && ($p[0] === '7' || $p[0] === '1')) {
            $p = '0' . $p;
        }
        return strlen($p) === 10 && $p[0] === '0' ? $p : null;
    }

    /** The same phone, digit by digit (a hidden digit matches any), with at least 6 digits really compared. */
    private static function samePhone(string $payer, string $other): bool
    {
        $o = self::phoneKey($other);
        if ($o === null || str_contains($o, '*')) {
            return false;
        }
        $known = 0;
        for ($i = 0; $i < 10; $i++) {
            if ($payer[$i] === '*') {
                continue;
            }
            if ($payer[$i] !== $o[$i]) {
                return false;
            }
            $known++;
        }
        return $known >= 6;
    }

    /** The M-Pesa code in a pasted message ("QFT4ABC123 Confirmed. ..."), or a code typed on its own. */
    public static function mpesaCode(string $text): ?string
    {
        $text = strtoupper($text);
        if (preg_match('/\b([A-Z0-9]{10})\b\s*CONFIRMED/', $text, $m) === 1 && preg_match('/[A-Z]/', $m[1]) && preg_match('/[0-9]/', $m[1])) {
            return $m[1];
        }
        if (preg_match_all('/\b([A-Z0-9]{10})\b/', $text, $all) > 0) {
            foreach ($all[1] as $candidate) {
                if (preg_match('/^[A-Z]/', $candidate) && preg_match('/[0-9]/', $candidate) && preg_match_all('/[A-Z]/', $candidate) >= 2) {
                    return $candidate;
                }
            }
        }
        return null;
    }

    /**
     * Matches the till phone's new payments to orders waiting for payment, when certain. At most every 30 seconds
     * (any page that shows orders asks); [$force] asks now. @return int orders marked paid
     */
    public function matchMpesa(bool $force = false, bool $owner = false): int
    {
        $shopId = $this->inboxShopId();
        if ($shopId <= 0) {
            return 0;
        }
        $last = (int) ($this->setting('mpesa_checked_at') ?? 0);
        // a customer waiting on their order asks sooner (5 s), but never more: many customers, or one asking in a loop,
        // cannot make this server ask the sync server more than once every 5 seconds
        if (!$owner && time() - $last < ($force ? 5 : self::MPESA_CHECK_EVERY_SECONDS)) {
            return 0;
        }
        $this->saveSetting('mpesa_checked_at', (string) time());
        // (2026-12-21) an order paid in parts waits for money while a balance is left (also while prepared or on its way)
        $open = $this->pdo->query("SELECT o.*, c.phone AS customer_phone FROM store_orders o JOIN store_customers c ON c.id = o.customer_id
                                   WHERE o.status = 'awaiting_payment' OR (o.parts IS NOT NULL AND o.paid_cents < o.total_cents AND o.status IN ('processing', 'shipped', 'delivered'))
                                   ORDER BY o.id")->fetchAll(PDO::FETCH_ASSOC);
        // M-Pesa codes paid through a Daraja prompt (last 7 days) whose till-phone message is not yet marked used: marked
        // used now for their order, so no till can sell something else against the same payment
        $prompted = [];
        foreach ($this->pdo->query("SELECT m.code, m.order_id, m.created_at, m.amount_cents, o.number, o.total_cents FROM store_mpesa m JOIN store_orders o ON o.id = m.order_id
                                    WHERE m.how = 'daraja' AND m.inbox_claimed = 0 AND m.created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $prompted[(string) $row['code']] = $row;
        }
        // prompts Safaricom confirmed without sending the receipt code (its notice never came): their till-phone message is
        // found by amount + phone + time, so it too is marked used and the order gets its receipt code
        $noCode = $this->pdo->query("SELECT d.*, o.number, o.total_cents FROM store_daraja d JOIN store_orders o ON o.id = d.order_id
                                     WHERE d.status = 'paid' AND d.receipt = '' AND d.created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)")->fetchAll(PDO::FETCH_ASSOC);
        if ($open === [] && $prompted === [] && $noCode === []) {
            return 0;
        }
        $times = array_merge(array_map(static fn (array $o): int => (int) strtotime($o['created_at'] . ' UTC'), $open),
            array_map(static fn (array $r): int => (int) strtotime($r['created_at'] . ' UTC'), array_values($prompted)),
            array_map(static fn (array $r): int => (int) strtotime($r['created_at'] . ' UTC'), $noCode));
        $oldest = min($times) - 600;
        [$status, $data] = $this->platform('store_inbox_payments', ['shop_id' => $shopId, 'since' => gmdate('Y-m-d H:i:s', $oldest)]);
        if ($status !== 200 || !is_array($data['payments'] ?? null)) {
            error_log('[nexapos_license] Store M-Pesa inbox could not be read (HTTP ' . $status . ').');
            return 0;
        }
        $matched = 0;
        $payments = array_values(array_filter($data['payments'], 'is_array'));
        foreach ($noCode as $row) {
            $start = (int) strtotime($row['created_at'] . ' UTC') - 120;
            $hits = array_values(array_filter($payments, static function (array $p) use ($row, $start, $prompted): bool {
                $received = strtotime((string) ($p['received_at'] ?? ''));
                $phone = self::phoneKey((string) ($p['payer_phone'] ?? ''));
                return !isset($prompted[(string) ($p['code'] ?? '')]) && ($p['amount_cents'] ?? null) === (int) $row['amount_shillings'] * 100
                    && $received !== false && $received >= $start && $received <= $start + 86400
                    && $phone !== null && self::samePhone($phone, (string) $row['phone']);
            }));
            // only when it is certain: exactly one payment fits, and it fits no other prompt
            if (count($hits) !== 1) {
                continue;
            }
            $code = (string) $hits[0]['code'];
            $others = array_filter($noCode, static fn (array $r): bool => (int) $r['id'] !== (int) $row['id'] && (int) $r['amount_shillings'] === (int) $row['amount_shillings']
                && ($p = self::phoneKey((string) ($hits[0]['payer_phone'] ?? ''))) !== null && self::samePhone($p, (string) $r['phone']));
            $known = $this->pdo->prepare('SELECT COUNT(*) FROM store_mpesa WHERE code = ?');
            $known->execute([$code]);
            if ($others !== [] || (int) $known->fetchColumn() > 0) {
                continue;
            }
            $set = $this->pdo->prepare("UPDATE store_daraja SET receipt = ? WHERE id = ? AND receipt = ''");
            $set->execute([$code, $row['id']]);
            if ($set->rowCount() !== 1) {
                continue;
            }
            $this->recordPromptReceipt(['id' => (int) $row['order_id']], $row, $code);
            $this->event((int) $row['order_id'], $this->statusOf((int) $row['order_id']), 'M-Pesa receipt: ' . $code . ' (found on your till phone).', false);
            $prompted[$code] = ['code' => $code, 'order_id' => $row['order_id'], 'created_at' => $row['created_at'], 'number' => $row['number'], 'total_cents' => $row['total_cents'], 'amount_cents' => (int) $row['amount_shillings'] * 100];
        }
        foreach ($payments as $payment) {
            $code = (string) ($payment['code'] ?? '');
            if (isset($prompted[$code])) {
                $row = $prompted[$code];
                [$claimStatus] = $this->platform('store_inbox_claim', [], [
                    'shop_id' => $shopId, 'code' => $code, 'order_number' => (string) $row['number'], 'amount_cents' => (int) ($row['amount_cents'] ?? 0) > 0 ? (int) $row['amount_cents'] : (int) $row['total_cents'],
                ]);
                if ($claimStatus === 200 || $claimStatus === 409) {
                    $this->pdo->prepare('UPDATE store_mpesa SET inbox_claimed = 1 WHERE code = ?')->execute([$code]);
                }
                if ($claimStatus === 409) {
                    error_log('[nexapos_license] Store: M-Pesa ' . $code . ' (paid by prompt for ' . $row['number'] . ') was already used by a till.');
                    $this->event((int) $row['order_id'], $this->statusOf((int) $row['order_id']), 'M-Pesa ' . $code . ' was also used for a sale at a till - check for a double use.', false);
                }
                continue;
            }
            $order = self::orderForPayment($payment, $open);
            if ($order !== null && $this->useMpesa($order, $payment, 'auto') === null) {
                $matched++;
                $open = array_values(array_filter($open, static fn (array $o): bool => (int) $o['id'] !== (int) $order['id']));
            }
        }
        return $matched;
    }

    /** The one waiting order a payment is certainly for, or null when it is not certain. */
    private static function orderForPayment(array $payment, array $open): ?array
    {
        $amount = $payment['amount_cents'] ?? null;
        $received = strtotime((string) ($payment['received_at'] ?? ''));
        if (!is_int($amount) || $amount <= 0 || ($payment['message_received'] ?? false) !== true || $received === false) {
            return null;
        }
        // only orders placed before the money arrived (2 minutes of clock difference allowed)
        $candidates = array_values(array_filter($open, static fn (array $o): bool => (int) strtotime($o['created_at'] . ' UTC') <= $received + 120));
        // Paybill: the account number the customer typed is the order number
        $ref = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($payment['account_ref'] ?? '')) ?? '');
        if ($ref !== '') {
            foreach ($candidates as $o) {
                // paid in parts: any amount with the order number is for that order (it is added to what is paid)
                if (str_replace('-', '', (string) $o['number']) === $ref && (self::partsOf($o) !== null || $amount >= (int) $o['total_cents'])) {
                    return $o;
                }
            }
        }
        // Till: the exact total of ONE waiting order, paid from that order's phone
        $phone = self::phoneKey((string) ($payment['payer_phone'] ?? ''));
        if ($phone === null) {
            return null;
        }
        // paid in parts: exactly the part due now, or exactly all that is left
        $hits = array_values(array_filter($candidates, static fn (array $o): bool => (self::partsOf($o) !== null ? in_array($amount, [self::dueNow($o), self::balanceOf($o)], true) : (int) $o['total_cents'] === $amount)
            && (self::samePhone($phone, (string) $o['delivery_phone']) || self::samePhone($phone, (string) ($o['customer_phone'] ?? '')))));
        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * Uses one payment of the till phone on [$order]: claimed on the sync server (one use), recorded here, order paid,
     * receipt sent. Null when done (also when it was already done); otherwise what went wrong, in the customer's words.
     */
    private function useMpesa(array $order, array $payment, string $how): ?string
    {
        $code = (string) ($payment['code'] ?? '');
        // a code already on an order here (a Daraja prompt's receipt, or pasted before) is never used for another one
        $known = $this->pdo->prepare('SELECT order_id FROM store_mpesa WHERE code = ?');
        $known->execute([$code]);
        $knownOrder = $known->fetchColumn();
        if ($knownOrder !== false) {
            return (int) $knownOrder === (int) $order['id'] ? null : 'This M-Pesa payment was already used for another purchase.';
        }
        $split = self::partsOf($order) !== null;
        [$status, $data] = $this->platform('store_inbox_claim', [], [
            'shop_id' => $this->inboxShopId(), 'code' => $code, 'order_number' => (string) $order['number'],
            'amount_cents' => $split && is_int($payment['amount_cents'] ?? null) && $payment['amount_cents'] > 0 ? $payment['amount_cents'] : (int) $order['total_cents'],
        ]);
        if ($status === 409) {
            return 'This M-Pesa payment was already used for another purchase.';
        }
        if ($status === 404) {
            return "We have not received M-Pesa payment $code yet.";
        }
        if ($status !== 200) {
            error_log('[nexapos_license] Store M-Pesa claim failed (HTTP ' . $status . ').');
            return 'The payment could not be checked just now. Try again in a minute.';
        }
        $amount = (int) ($payment['amount_cents'] ?? 0);
        $insert = $this->pdo->prepare('INSERT IGNORE INTO store_mpesa (order_id, code, amount_cents, payer_name, payer_phone, received_at, how, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())');
        $insert->execute([$order['id'], $code, $amount, mb_substr((string) ($payment['payer_name'] ?? ''), 0, 120), mb_substr((string) ($payment['payer_phone'] ?? ''), 0, 20), mb_substr((string) ($payment['received_at'] ?? ''), 0, 25), $how]);
        if ($insert->rowCount() !== 1) {
            return null; // recorded before (a retry, or two checks at once)
        }
        $order = $this->orderByNumber((string) $order['number']);
        $how_words = ['auto' => ' Matched automatically.', 'customer' => " Confirmed from the customer's M-Pesa message.", 'owner' => ' Code entered by the owner.'][$how];
        if ($split) {
            // (2026-12-21) one part of an order paid in parts
            $note = 'Paid with M-Pesa ' . $code . ': ' . self::money($amount) . (($payment['payer_name'] ?? '') !== '' ? ' from ' . $payment['payer_name'] : '') . '.' . $how_words;
            $order = $this->receivePart($order, $amount, 'M-Pesa', $code, $note, $how === 'owner');
            $c = $this->pdo->prepare('SELECT email FROM store_customers WHERE id = ?');
            $c->execute([$order['customer_id']]);
            $email = (string) $c->fetchColumn();
            $this->mail($this->ownerEmail(), 'Shop payment received: ' . $order['number'] . ' ' . self::money($amount),
                'Order ' . $order['number'] . " got an M-Pesa payment.\n" . $note . "\nPaid so far: " . self::money(self::paidSoFar($order)) . ' of ' . self::money((int) $order['total_cents']) . ".\nCustomer: $email");
            $this->sendReceipt((int) $order['id'], $email);
            return null;
        }
        $note = 'Paid with M-Pesa ' . $code . ': ' . self::money($amount) . (($payment['payer_name'] ?? '') !== '' ? ' from ' . $payment['payer_name'] : '') . '.'
            . ($amount > (int) $order['total_cents'] ? ' That is ' . self::money($amount - (int) $order['total_cents']) . ' more than the total.' : '')
            . $how_words;
        if (in_array($order['status'], self::PAID_STATUSES, true)) {
            $this->event((int) $order['id'], (string) $order['status'], $note . ' The order was already marked paid - check for a double payment.', false);
            return null;
        }
        $this->moveTo($order, 'paid', $note, $how === 'owner');
        $c = $this->pdo->prepare('SELECT email FROM store_customers WHERE id = ?');
        $c->execute([$order['customer_id']]);
        $email = (string) $c->fetchColumn();
        $this->mail($this->ownerEmail(), 'Shop payment received: ' . $order['number'] . ' ' . self::money($amount),
            'Order ' . $order['number'] . " was paid with M-Pesa.\n" . $note . "\nCustomer: $email\n\nDeliver it and update the order on the shop admin page.");
        $this->sendReceipt((int) $order['id'], $email);
        return null;
    }

    /** The customer pastes the M-Pesa message they got after paying (or types its code). @return array{0: array, 1: int} */
    public function payWithMpesa(array $customer, array $body): array
    {
        $order = $this->orderByNumber((string) ($body['number'] ?? ''), (int) $customer['id']);
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        if (in_array($order['status'], self::PAID_STATUSES, true) && !self::payable($order, [])) {
            return [['success' => true, 'order' => $this->orderView($order)], 200];
        }
        if ($order['status'] === 'requested') {
            return self::fail('We have not confirmed this order yet. Please wait for the payment details before paying.');
        }
        if (!self::payable($order, ['awaiting_payment'])) {
            return self::fail('This order is not waiting for an M-Pesa payment. Chat with us about it.');
        }
        if ($this->inboxShopId() <= 0) {
            return self::fail('M-Pesa payments cannot be checked here yet. Chat with us and we will confirm it.');
        }
        if (!self::validUtf8($body['message'] ?? null)) {
            return self::fail('The message could not be read. Paste it again.');
        }
        $tries = $this->pdo->prepare('SELECT COUNT(*) FROM store_mpesa_tries WHERE order_id = ? AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR');
        $tries->execute([$order['id']]);
        if ((int) $tries->fetchColumn() >= self::MPESA_TRIES_PER_HOUR) {
            return self::fail('Too many tries. Wait a while, or chat with us and we will confirm the payment.', 429);
        }
        $this->pdo->prepare('INSERT INTO store_mpesa_tries (order_id, created_at) VALUES (?, UTC_TIMESTAMP())')->execute([$order['id']]);
        $code = self::mpesaCode(mb_substr((string) ($body['message'] ?? ''), 0, 2000));
        if ($code === null) {
            return self::fail('Paste the whole M-Pesa message you got after paying. It starts with a code like QFT4ABC123.');
        }
        [$status, $data] = $this->platform('store_inbox_find', ['shop_id' => $this->inboxShopId(), 'code' => $code]);
        if ($status !== 200) {
            return self::fail('The payment could not be checked just now. Try again in a minute.', 503);
        }
        $payment = $data['payment'] ?? null;
        if (!is_array($payment) || ($payment['message_received'] ?? false) !== true) {
            return self::fail("We have not received M-Pesa payment $code yet. It usually shows within a minute of paying - try again shortly. If it still does not, chat with us.");
        }
        $used = $payment['used'] ?? null;
        if (is_array($used) && ($used['sale_number'] ?? '') !== 'Website order ' . $order['number']) {
            return self::fail('This M-Pesa payment was already used for another purchase.');
        }
        $amount = $payment['amount_cents'] ?? null;
        if (!is_int($amount)) {
            return self::fail('The amount of this payment could not be read. Chat with us and we will confirm it.');
        }
        // (2026-12-21) paid in parts: any amount counts towards what is left
        if (self::partsOf($order) === null && $amount < (int) $order['total_cents']) {
            return self::fail('This payment is ' . self::money($amount) . ' but the order is ' . self::money((int) $order['total_cents']) . '. Chat with us about the rest.');
        }
        $received = strtotime((string) ($payment['received_at'] ?? ''));
        if ($received === false || $received < (int) strtotime($order['created_at'] . ' UTC') - 600) {
            return self::fail('This payment was made before the order was placed. Chat with us and we will sort it out.');
        }
        $problem = $this->useMpesa($order, $payment, 'customer');
        if ($problem !== null) {
            return self::fail($problem);
        }
        return [['success' => true, 'order' => $this->orderView($this->orderByNumber((string) $order['number']))], 200];
    }

    /** The owner's M-Pesa setting and the NexaPOS shops that have a till phone. @return array{0: array, 1: int} */
    public function adminMpesaSettings(): array
    {
        [$status, $data] = $this->platform('store_inbox_shops');
        $last = (int) ($this->setting('mpesa_checked_at') ?? 0);
        return [['success' => true, 'shop_id' => $this->inboxShopId(),
            'paystack_offered' => $this->setting('paystack_offered') === '1', 'paystack_ready' => $this->paystack?->enabled() ?? false,
            'shops' => $status === 200 && is_array($data['shops'] ?? null) ? $data['shops'] : null,
            'problem' => $status === 200 ? null : 'The sync server could not be asked for the shops with a till phone (HTTP ' . $status . ').',
            'checked_at' => $last > 0 ? gmdate('Y-m-d H:i:s', $last) : null, 'daraja' => $this->darajaStatus()], 200];
    }

    /** @return array{0: array, 1: int} */
    public function adminSaveMpesaSettings(array $body): array
    {
        $shopId = $body['shop_id'] ?? null;
        if (!is_int($shopId) || $shopId < 0) {
            return self::fail('Choose a shop.');
        }
        if (array_key_exists('paystack_offered', $body)) {
            if (!is_bool($body['paystack_offered'])) {
                return self::fail('Choose whether Paystack is offered.');
            }
            if ($body['paystack_offered'] && !($this->paystack?->enabled() ?? false)) {
                return self::fail('Paystack is not set up on the licence server, so it cannot be offered.');
            }
        }
        if ($shopId > 0) {
            [$status, $data] = $this->platform('store_inbox_shops');
            if ($status !== 200) {
                return self::fail('The sync server could not be asked just now. Try again in a minute.', 503);
            }
            if (!in_array($shopId, array_map(static fn ($s): int => (int) ($s['id'] ?? 0), (array) ($data['shops'] ?? [])), true)) {
                return self::fail('That shop has no till phone passing M-Pesa messages on.');
            }
        }
        $this->saveSetting('mpesa_shop_id', (string) $shopId);
        if (array_key_exists('paystack_offered', $body)) {
            $this->saveSetting('paystack_offered', $body['paystack_offered'] ? '1' : '0');
        }
        return $this->adminMpesaSettings();
    }

    /** The till phones of a NexaPOS shop (the chosen one unless another number is given), never their keys. @return array{0: array, 1: int} */
    public function adminTillPhones(array $query): array
    {
        $shopId = isset($query['shop_id']) ? (int) $query['shop_id'] : $this->inboxShopId();
        if ($shopId <= 0) {
            return self::fail('Type the number of the NexaPOS shop (the device dashboard shows it).');
        }
        [$status, $data] = $this->platform('store_inbox_phones', ['shop_id' => $shopId]);
        return $this->tillPhoneAnswer($status, $data, 200);
    }

    /**
     * Sets a till phone up for a NexaPOS shop and answers its key with the set-up link, ONCE (the sync server keeps only
     * a hash). When no shop was chosen for website payments yet, this shop is chosen.
     *
     * @return array{0: array, 1: int}
     */
    public function adminAddTillPhone(array $body): array
    {
        $shopId = $body['shop_id'] ?? null;
        $label = $body['label'] ?? '';
        if (!is_int($shopId) || $shopId <= 0) {
            return self::fail('Type the number of the NexaPOS shop (the device dashboard shows it).');
        }
        if (!is_string($label) || trim($label) === '' || mb_strlen(trim($label)) > 60) {
            return self::fail('Give the phone a name of up to 60 letters, for example "Till phone".');
        }
        [$status, $data] = $this->platform('store_inbox_add_phone', [], ['shop_id' => $shopId, 'label' => trim($label)]);
        $key = (string) ($data['key'] ?? '');
        if ($status !== 201 || preg_match('/^npk_[0-9a-f]{16,128}$/', $key) !== 1) {
            return $this->tillPhoneAnswer($status, $data, 201);
        }
        $chosen = false;
        if ($this->inboxShopId() <= 0) {
            $this->saveSetting('mpesa_shop_id', (string) $shopId);
            $chosen = true;
        }
        [$listStatus, $list] = $this->platform('store_inbox_phones', ['shop_id' => $shopId]);
        return [['success' => true, 'key' => $key, 'setup_link' => 'https://nexapos.cc/lite/phone.html#k=' . $key,
            'phone' => $data['phone'] ?? null, 'shop' => $data['shop'] ?? ['id' => $shopId, 'name' => ''],
            'phones' => $listStatus === 200 && is_array($list['phones'] ?? null) ? $list['phones'] : null,
            'max_phones' => (int) ($list['max_phones'] ?? 0), 'chosen' => $chosen], 200];
    }

    /** Stops a till phone (its key no longer passes anything on; what it passed on stays). @return array{0: array, 1: int} */
    public function adminRemoveTillPhone(array $body): array
    {
        $shopId = $body['shop_id'] ?? null;
        $phoneId = $body['phone_id'] ?? null;
        if (!is_int($shopId) || $shopId <= 0 || !is_int($phoneId) || $phoneId <= 0) {
            return self::fail('Choose the phone to remove.');
        }
        [$status, $data] = $this->platform('store_inbox_remove_phone', [], ['shop_id' => $shopId, 'phone_id' => $phoneId]);
        if ($status === 200) {
            [$status, $data] = $this->platform('store_inbox_phones', ['shop_id' => $shopId]);
        }
        return $this->tillPhoneAnswer($status, $data, 200);
    }

    /** @return array{0: array, 1: int} */
    private function tillPhoneAnswer(int $status, array $data, int $expected): array
    {
        if ($status === $expected) {
            return [['success' => true, 'shop' => $data['shop'] ?? null, 'phones' => is_array($data['phones'] ?? null) ? $data['phones'] : [],
                'max_phones' => (int) ($data['max_phones'] ?? 0)], 200];
        }
        if (in_array($status, [404, 409, 422], true) && is_string($data['message'] ?? null)) {
            return self::fail(mb_substr($data['message'], 0, 200), $status);
        }
        if ($status === 0 || $status === 401 || $status === 403) {
            return self::fail('The sync server could not be asked just now (HTTP ' . $status . '). Try again in a minute.', 503);
        }
        return self::fail('The sync server does not know this yet (HTTP ' . $status . ') - its update may not be installed.', 503);
    }

    /** "Check M-Pesa now" on the admin page. @return array{0: array, 1: int} */
    public function adminCheckMpesa(): array
    {
        if ($this->inboxShopId() <= 0) {
            return self::fail('Choose the shop whose till phone receives the website payments first (Settings).');
        }
        return [['success' => true, 'matched' => $this->matchMpesa(true, true)], 200];
    }

    /** The owner types an M-Pesa code on an order (a payment the automatic check was not sure about). @return array{0: array, 1: int} */
    public function adminUseMpesa(array $body): array
    {
        $order = $this->orderByNumber((string) ($body['number'] ?? ''));
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        if ($this->inboxShopId() <= 0) {
            return self::fail('Choose the shop whose till phone receives the website payments first (Settings).');
        }
        $code = self::mpesaCode((string) ($body['code'] ?? ''));
        if ($code === null) {
            return self::fail('That does not look like an M-Pesa code (10 letters and numbers, like QFT4ABC123).');
        }
        [$status, $data] = $this->platform('store_inbox_find', ['shop_id' => $this->inboxShopId(), 'code' => $code]);
        if ($status !== 200) {
            return self::fail('The sync server could not be asked just now. Try again in a minute.', 503);
        }
        $payment = $data['payment'] ?? null;
        if (!is_array($payment) || ($payment['message_received'] ?? false) !== true) {
            return self::fail("The till phone has not passed on a message for $code. Mark the order paid yourself if you checked the payment another way.");
        }
        $used = $payment['used'] ?? null;
        if (is_array($used) && ($used['sale_number'] ?? '') !== 'Website order ' . $order['number']) {
            return self::fail('This M-Pesa payment was already used on ' . ($used['sale_number'] ?? 'another sale') . '.');
        }
        $problem = $this->useMpesa($order, $payment, 'owner');
        if ($problem !== null) {
            return self::fail($problem);
        }
        return [['success' => true, 'order' => $this->orderView($this->orderByNumber((string) $order['number']), true), 'warnings' => []], 200];
    }

    // ---- receipts ---------------------------------------------------------------------------------------------------------
    /** How a paid order was paid, for its receipt; null while it is not paid. */
    private function receiptInfo(array $order): ?array
    {
        // (2026-12-21) paid in parts: a receipt from the first payment on, listing each payment and what is left
        if (self::partsOf($order) !== null) {
            $p = $this->pdo->prepare('SELECT amount_cents, method, reference, created_at FROM store_order_payments WHERE order_id = ? ORDER BY id');
            $p->execute([$order['id']]);
            $rows = $p->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                return null;
            }
            $last = $rows[count($rows) - 1];
            return ['number' => 'R-' . $order['number'], 'paid_at' => (string) ($order['paid_at'] ?? $last['created_at']), 'method' => (string) $last['method'],
                'reference' => (string) $last['reference'], 'amount_cents' => self::paidSoFar($order), 'balance_cents' => self::balanceOf($order),
                'payments' => array_map(static fn (array $r): array => ['amount_cents' => (int) $r['amount_cents'], 'method' => (string) $r['method'],
                    'reference' => (string) $r['reference'], 'at' => (string) $r['created_at']], $rows)];
        }
        if ($order['paid_at'] === null || !in_array($order['status'], self::PAID_STATUSES, true)) {
            return null;
        }
        $m = $this->pdo->prepare('SELECT code, amount_cents FROM store_mpesa WHERE order_id = ? ORDER BY id LIMIT 1');
        $m->execute([$order['id']]);
        $mpesa = $m->fetch(PDO::FETCH_ASSOC);
        $p = $this->pdo->prepare("SELECT reference, amount_minor FROM store_payments WHERE order_id = ? AND status = 'paid' ORDER BY id LIMIT 1");
        $p->execute([$order['id']]);
        $paystack = $p->fetch(PDO::FETCH_ASSOC);
        $d = $this->pdo->prepare("SELECT receipt, amount_shillings FROM store_daraja WHERE order_id = ? AND status = 'paid' ORDER BY id LIMIT 1");
        $d->execute([$order['id']]);
        $prompt = $d->fetch(PDO::FETCH_ASSOC);
        if ($mpesa) {
            [$method, $reference, $amount] = ['M-Pesa', (string) $mpesa['code'], (int) $mpesa['amount_cents']];
        } elseif ($prompt) {
            [$method, $reference, $amount] = ['M-Pesa', (string) $prompt['receipt'], (int) $prompt['amount_shillings'] * 100];
        } elseif ($paystack) {
            [$method, $reference, $amount] = ['Paystack', (string) $paystack['reference'], (int) $paystack['amount_minor']];
        } else {
            [$method, $reference, $amount] = ['Payment confirmed by NexaPOS', '', (int) $order['total_cents']];
        }
        return ['number' => 'R-' . $order['number'], 'paid_at' => (string) $order['paid_at'], 'method' => $method, 'reference' => $reference, 'amount_cents' => $amount];
    }

    // ---- (owner 2026-12-28 "add a qr code to it" ... "when the qr code is scanned it just shows the reciet is authentic .. it
    // checks against nexapos servers") the QR code on a receipt opens a check of it on this server: genuine or not, with the
    // receipt number, day and amount to compare - no items, no buyer. The code in the link is a keyed hash of the receipt
    // number, so a receipt cannot be looked up from an order number alone.
    private function receiptCheckCode(string $receiptNumber): string
    {
        $key = $this->setting('receipt_check_key');
        if ($key === null || strlen($key) < 64) {
            // made once; INSERT IGNORE so two first receipts at the same moment agree on one key
            $this->pdo->prepare('INSERT IGNORE INTO store_settings (name, value) VALUES (?, ?)')->execute(['receipt_check_key', bin2hex(random_bytes(32))]);
            $key = (string) $this->setting('receipt_check_key');
        }
        return substr(hash_hmac('sha256', $receiptNumber, $key), 0, 16);
    }

    /** @return array{0: array, 1: int} */
    public function receiptCheck(mixed $receipt, mixed $code): array
    {
        $number = is_string($receipt) ? strtoupper(trim($receipt)) : '';
        $code = is_string($code) ? strtolower(trim($code)) : '';
        if (preg_match('/^R-(NX[0-9]{6}-[A-Z0-9]{2,10})$/', $number, $m) !== 1 || preg_match('/^[0-9a-f]{16}$/', $code) !== 1
            || !hash_equals($this->receiptCheckCode($number), $code)) {
            return self::fail('This receipt could not be checked. Scan the code on the receipt again, or ask the shop.', 404);
        }
        $find = $this->pdo->prepare('SELECT * FROM store_orders WHERE number = ?');
        $find->execute([$m[1]]);
        $order = $find->fetch(PDO::FETCH_ASSOC);
        $info = $order ? $this->receiptInfo($order) : null;
        if ($info === null) {
            return self::fail('No payment is on record for this receipt now: the order may have been cancelled or refunded. Ask the shop.', 404);
        }
        return [['success' => true, 'authentic' => true, 'receipt' => [
            'number' => (string) $info['number'], 'order_number' => (string) $order['number'], 'paid_at' => (string) $info['paid_at'],
            // (owner 2026-12-29) an invoiced balance is not shown to whoever scans the receipt either
            'amount_cents' => (int) $info['amount_cents'], 'balance_cents' => self::byInvoice($order) ? 0 : (int) ($info['balance_cents'] ?? 0), 'total_cents' => (int) $order['total_cents'],
            'part_payment' => self::byInvoice($order) && self::balanceOf($order) > 0,
        ]], 200];
    }

    /** The buyer as receipts show them: their partly hidden username, never the email (owner 2026-12-28). */
    private function receiptCustomer(array $order): string
    {
        $c = $this->pdo->prepare('SELECT * FROM store_customers WHERE id = ?');
        $c->execute([$order['customer_id']]);
        $customer = $c->fetch(PDO::FETCH_ASSOC);
        return self::maskedUsername($customer ? $this->usernameFor($customer) : null);
    }

    // ---- (owner 2026-12-28) the sale and delivery agreement, signed on the website: the owner signs once (Delivery tab of
    // the shop admin), the buyer signs each order's agreement on their account page, a witness may sign beside them.
    // The words of the agreement live on the account page under AGREEMENT_TERMS; the server keeps which words were signed.
    private const AGREEMENT_TERMS = '2026-12-29';
    private const SIGNATURE_MAX_BYTES = 300 * 1024;

    /** A signature drawn on the page (a PNG data URL) as PNG bytes on white; null when it is not one, or is empty. */
    private static function signaturePng(mixed $data): ?string
    {
        if (!is_string($data) || !str_starts_with($data, 'data:image/png;base64,')) {
            return null;
        }
        $b64 = substr($data, 22);
        if ($b64 === '' || strlen($b64) > intdiv(self::SIGNATURE_MAX_BYTES * 4, 3) + 8) {
            return null;
        }
        $bytes = base64_decode($b64, true);
        if ($bytes === false || $bytes === '') {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[2] !== IMAGETYPE_PNG || $info[0] < 60 || $info[1] < 20 || $info[0] > 2000 || $info[1] > 1000) {
            return null;
        }
        if (function_exists('imagecreatefromstring') && function_exists('imagepng')) {
            // drawn again from its pixels on white (only the picture is kept), and an empty box is not a signature
            $image = @imagecreatefromstring($bytes);
            if ($image === false) {
                return null;
            }
            $w = imagesx($image);
            $h = imagesy($image);
            $canvas = imagecreatetruecolor($w, $h);
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
            imagealphablending($canvas, true);
            imagecopy($canvas, $image, 0, 0, 0, 0, $w, $h);
            $ink = 0;
            for ($y = 0; $y < $h && $ink < 20; $y += 2) {
                for ($x = 0; $x < $w; $x += 2) {
                    $rgb = imagecolorat($canvas, $x, $y);
                    if ((($rgb >> 16) & 255) + (($rgb >> 8) & 255) + ($rgb & 255) < 450 && ++$ink >= 20) {
                        break;
                    }
                }
            }
            if ($ink < 20) {
                return null;
            }
            ob_start();
            imagepng($canvas, null, 9);
            $bytes = (string) ob_get_clean();
        }
        return $bytes;
    }

    private static function pngUrl(?string $png): ?string
    {
        return $png === null || $png === '' ? null : 'data:image/png;base64,' . base64_encode($png);
    }

    /** @return array{name: string, png: string, saved_at: string}|null */
    private function ownerSignature(): ?array
    {
        $row = $this->pdo->query('SELECT name, png, saved_at FROM store_owner_signature WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        return $row ? ['name' => (string) $row['name'], 'png' => (string) $row['png'], 'saved_at' => (string) $row['saved_at']] : null;
    }

    private function agreementSignedAt(int $orderId): ?string
    {
        $s = $this->pdo->prepare('SELECT signed_at FROM store_agreements WHERE order_id = ?');
        $s->execute([$orderId]);
        $at = $s->fetchColumn();
        return $at === false ? null : (string) $at;
    }

    /** What the agreement was about when it was signed: the order as the buyer saw it (never the email). */
    private function agreementSnapshot(array $order): array
    {
        $v = $this->orderView($order);
        return [
            'number' => $v['number'], 'created_at' => $v['created_at'], 'currency' => $v['currency'],
            'items' => array_map(static fn (array $i): array => ['name' => $i['name'], 'quantity' => $i['quantity'], 'unit_price_cents' => $i['unit_price_cents'], 'line_total_cents' => $i['line_total_cents']], $v['items']),
            'total_cents' => $v['total_cents'], 'delivery_fee_cents' => $v['delivery_fee_cents'], 'delivery_region' => $v['delivery_region'],
            'delivery_fee_pending' => $v['delivery_fee_pending'], 'discount_cents' => $v['discount_cents'], 'coupon_code' => $v['coupon_code'],
            'delivery' => ['name' => self::notEmail((string) $v['delivery']['name']), 'phone' => $v['delivery']['phone'], 'address' => $v['delivery']['address'], 'town' => $v['delivery']['town']],
            'eta_date' => $v['eta_date'], 'paid_cents' => $v['paid_cents'], 'balance_cents' => $v['balance_cents'], 'receipt' => $v['receipt'] !== null,
        ];
    }

    private function agreementView(array $order, bool $forOwner = false): array
    {
        $s = $this->pdo->prepare('SELECT * FROM store_agreements WHERE order_id = ?');
        $s->execute([$order['id']]);
        $row = $s->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $view = [
                'signed' => true, 'terms_version' => (string) $row['terms_version'], 'signed_at' => (string) $row['signed_at'],
                'snapshot' => json_decode((string) $row['snapshot'], true),
                'buyer' => ['name' => (string) $row['buyer_name'], 'id_no' => (string) $row['buyer_id_no'], 'signature' => self::pngUrl((string) $row['buyer_png'])],
                'witness' => (string) $row['witness_name'] === '' ? null : [
                    'name' => (string) $row['witness_name'], 'id_no' => (string) $row['witness_id_no'], 'phone' => (string) $row['witness_phone'],
                    'signature' => self::pngUrl($row['witness_png'] === null ? null : (string) $row['witness_png']),
                ],
                'seller' => ['name' => (string) $row['seller_name'], 'signature' => self::pngUrl((string) $row['seller_png'])],
                'fingerprint' => substr((string) $row['fingerprint'], 0, 16),
            ];
            if ($forOwner) {
                $view['ip'] = (string) $row['ip'];
                $view['user_agent'] = (string) $row['user_agent'];
            }
            return $view;
        }
        $owner = $this->ownerSignature();
        return [
            'signed' => false, 'terms_version' => self::AGREEMENT_TERMS,
            'can_sign' => $owner !== null && in_array((string) $order['status'], self::STOCK_TAKEN_IN, true),
            'seller' => $owner === null ? null : ['name' => $owner['name'], 'signature' => self::pngUrl($owner['png'])],
        ];
    }

    /** @return array{0: array, 1: int} */
    public function agreement(array $customer, mixed $number): array
    {
        $order = $this->orderByNumber(is_string($number) ? strtoupper(trim($number)) : '', (int) $customer['id']);
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        return [['success' => true, 'agreement' => $this->agreementView($order)], 200];
    }

    /** @return array{0: array, 1: int} */
    public function signAgreement(array $customer, array $body, string $ip, string $agent): array
    {
        $order = $this->orderByNumber(is_string($body['number'] ?? null) ? strtoupper(trim($body['number'])) : '', (int) $customer['id']);
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        if ($this->agreementSignedAt((int) $order['id']) !== null) {
            return self::fail('This agreement is already signed.', 409);
        }
        if (!in_array((string) $order['status'], self::STOCK_TAKEN_IN, true)) {
            return self::fail('This order cannot be signed now.', 409);
        }
        if (($body['terms_version'] ?? null) !== self::AGREEMENT_TERMS) {
            return self::fail('The agreement has changed. Reload the page and read it again before you sign.', 409);
        }
        $owner = $this->ownerSignature();
        if ($owner === null) {
            return self::fail('The seller has not signed yet. Try again later, or ask us in the chat.', 409);
        }
        if (($body['agree'] ?? null) !== true) {
            return self::fail('Tick the box to say you have read the agreement and agree to it.');
        }
        foreach (['buyer_name', 'buyer_id_no', 'witness_name', 'witness_id_no', 'witness_phone'] as $field) {
            if (!self::validUtf8($body[$field] ?? null)) {
                return self::fail('Some of the writing could not be read. Type it again.');
            }
        }
        $buyerName = self::line($body['buyer_name'] ?? '', 120);
        $buyerId = self::line($body['buyer_id_no'] ?? '', 40);
        if (mb_strlen($buyerName) < 2 || str_contains($buyerName, '@')) {
            return self::fail('Write your full name.');
        }
        $buyerPng = self::signaturePng($body['buyer_signature'] ?? null);
        if ($buyerPng === null) {
            return self::fail('Sign in your box with your finger or the mouse.');
        }
        $witnessName = self::line($body['witness_name'] ?? '', 120);
        $witnessId = self::line($body['witness_id_no'] ?? '', 40);
        $witnessPhone = self::line($body['witness_phone'] ?? '', 30);
        $witnessRaw = $body['witness_signature'] ?? null;
        $witnessPng = null;
        if ($witnessName !== '' || $witnessId !== '' || $witnessPhone !== '' || (is_string($witnessRaw) && $witnessRaw !== '')) {
            if (mb_strlen($witnessName) < 2 || str_contains($witnessName, '@')) {
                return self::fail('Write the witness\'s full name, or clear the witness part.');
            }
            $witnessPng = self::signaturePng($witnessRaw);
            if ($witnessPng === null) {
                return self::fail('The witness signs in their box, or clear the witness part.');
            }
        }
        $snapshot = json_encode($this->agreementSnapshot($order), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $signedAt = gmdate('Y-m-d H:i:s');
        $fingerprint = hash('sha256', (string) json_encode([
            self::AGREEMENT_TERMS, $snapshot, $buyerName, $buyerId, hash('sha256', $buyerPng),
            $witnessName, $witnessId, $witnessPhone, $witnessPng === null ? '' : hash('sha256', $witnessPng),
            $owner['name'], hash('sha256', $owner['png']), $signedAt,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        try {
            $this->pdo->prepare(
                'INSERT INTO store_agreements (order_id, customer_id, terms_version, snapshot, buyer_name, buyer_id_no, buyer_png, witness_name,
                 witness_id_no, witness_phone, witness_png, seller_name, seller_png, fingerprint, ip, user_agent, signed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $order['id'], $customer['id'], self::AGREEMENT_TERMS, $snapshot, $buyerName, $buyerId, $buyerPng, $witnessName,
                $witnessId, $witnessPhone, $witnessPng, $owner['name'], $owner['png'], $fingerprint, substr($ip, 0, 45), substr((string) preg_replace('/[^\x20-\x7E]/', '?', $agent), 0, 255), $signedAt,
            ]);
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                return self::fail('This agreement is already signed.', 409);
            }
            throw $e;
        }
        return [['success' => true, 'agreement' => $this->agreementView($order)], 200];
    }

    /** @return array{0: array, 1: int} */
    public function adminSignature(): array
    {
        $owner = $this->ownerSignature();
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM store_agreements')->fetchColumn();
        return [['success' => true, 'signed_count' => $count, 'signature' => $owner === null ? null : [
            'name' => $owner['name'], 'signature' => self::pngUrl($owner['png']), 'saved_at' => $owner['saved_at'],
        ]], 200];
    }

    /** @return array{0: array, 1: int} */
    public function adminSaveSignature(array $body): array
    {
        if (!self::validUtf8($body['name'] ?? null)) {
            return self::fail('The name could not be read. Type it again.');
        }
        $name = self::line($body['name'] ?? '', 120);
        if (mb_strlen($name) < 2) {
            return self::fail('Write the name that goes beside your signature.');
        }
        $png = self::signaturePng($body['signature'] ?? null);
        if ($png === null) {
            return self::fail('Sign in the box with your finger or the mouse.');
        }
        $this->pdo->prepare('REPLACE INTO store_owner_signature (id, name, png, saved_at) VALUES (1, ?, ?, ?)')->execute([$name, $png, gmdate('Y-m-d H:i:s')]);
        return $this->adminSignature();
    }

    /** @return array{0: array, 1: int} */
    public function adminAgreement(mixed $number): array
    {
        $order = $this->orderByNumber(is_string($number) ? strtoupper(trim($number)) : '');
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        return [['success' => true, 'agreement' => $this->agreementView($order, true)], 200];
    }

    /** Emails the customer the receipt of a paid order. */
    private function sendReceipt(int $orderId, string $email, string $ownerNote = ''): void
    {
        $find = $this->pdo->prepare('SELECT * FROM store_orders WHERE id = ?');
        $find->execute([$orderId]);
        $order = $find->fetch(PDO::FETCH_ASSOC);
        $receipt = $order ? $this->receiptInfo($order) : null;
        if ($receipt === null) {
            return;
        }
        $items = $this->pdo->prepare('SELECT name, unit_price_cents, quantity, line_total_cents FROM store_order_items WHERE order_id = ? ORDER BY id');
        $items->execute([$orderId]);
        $itemRows = $items->fetchAll(PDO::FETCH_ASSOC);
        $lines = '';
        foreach ($itemRows as $i) {
            $lines .= $i['quantity'] . ' x ' . $i['name'] . ' @ ' . self::money((int) $i['unit_price_cents']) . ' = ' . self::money((int) $i['line_total_cents']) . "\n";
        }
        // (owner 2026-12-29) a recorded sale with an invoiced balance: the receipt says part paid, not how much is left
        $hidden = self::byInvoice($order) && self::balanceOf($order) > 0
            ? (self::dueNow($order) > 0 ? 'Partial payment - your invoice of ' . self::money(self::dueNow($order)) . ' is on your order.' : 'Partial payment - an invoice for the balance will be sent to you.')
            : null;
        $paidLines = "\nPaid: " . self::money((int) $receipt['amount_cents']) . ' by ' . $receipt['method'] . ($receipt['reference'] !== '' ? ' (' . $receipt['reference'] . ')' : '');
        if (isset($receipt['payments'])) {
            // (2026-12-21) paid in parts: each payment, what is paid and what is left
            $paidLines = '';
            foreach ($receipt['payments'] as $i => $pay) {
                $paidLines .= "\nPayment " . ($i + 1) . ': ' . self::money($pay['amount_cents']) . ' by ' . $pay['method'] . ($pay['reference'] !== '' ? ' (' . $pay['reference'] . ')' : '')
                    . ', ' . gmdate('j M Y', (int) strtotime($pay['at'] . ' UTC') + 3 * 3600);
            }
            $paidLines .= "\nPaid so far: " . self::money((int) $receipt['amount_cents'])
                . ($hidden !== null ? "\n" . $hidden : ($receipt['balance_cents'] > 0 ? "\nLeft to pay: " . self::money((int) $receipt['balance_cents']) : "\nFully paid - thank you."));
        }
        $text = ($receipt['balance_cents'] ?? 0) > 0 && $hidden === null ? "Thank you - your payment was received. The rest is shown below.\n\n" : "Thank you - your payment was received.\n\n";
        $text .= "RECEIPT " . $receipt['number'] . "\nNexaPOS - nexapos.cc\n"
            . 'Date: ' . gmdate('j M Y, H:i', (isset($receipt['payments']) ? (int) strtotime($receipt['payments'][count($receipt['payments']) - 1]['at'] . ' UTC') : (int) strtotime($receipt['paid_at'] . ' UTC')) + 3 * 3600) . " (Kenya time)\nOrder: " . $order['number'] . "\n\n"
            . $lines . (self::deliveryLine($order) !== '' ? self::deliveryLine($order) . "\n" : '')
            . ((int) ($order['discount_cents'] ?? 0) > 0 ? 'Coupon ' . $order['coupon_code'] . ': -' . self::money((int) $order['discount_cents']) . "\n" : '')
            . "\nTotal: " . self::money((int) $order['total_cents'])
            . $paidLines
            . "\n\nDeliver to: " . trim(self::notEmail((string) $order['delivery_name']) . ', ' . $order['delivery_phone'], ', ') . "\n" . trim($order['delivery_address'] . ', ' . $order['delivery_town'], ', ')
            . ($ownerNote !== '' ? "\n\n" . $ownerNote : '')
            . "\n\nWe will let you know when it is on the way. Print this receipt or follow your order on " . $this->siteBase() . '/account/';
        // (owner 2026-12-21 "the receipts ... too plain") the same receipt as an HTML email (ShopReceiptMail)
        $kenya = static fn (string $utc): string => gmdate('j M Y, H:i', (int) strtotime($utc . ' UTC') + 3 * 3600);
        $extra = [];
        $delivery = self::deliveryLine($order);
        if ($delivery !== '') {
            $cut = strrpos($delivery, ': ');
            $extra[] = $cut === false ? [$delivery, ''] : [substr($delivery, 0, $cut), substr($delivery, $cut + 2)];
        }
        if ((int) ($order['discount_cents'] ?? 0) > 0) {
            $extra[] = ['Coupon ' . $order['coupon_code'], '-' . self::money((int) $order['discount_cents'])];
        }
        $payments = isset($receipt['payments'])
            ? array_map(static fn (array $pay, int $n): array => ['Payment ' . ($n + 1) . ' · ' . $pay['method'] . ($pay['reference'] !== '' ? ' (' . $pay['reference'] . ')' : '') . ' · ' . $kenya($pay['at']),
                self::money($pay['amount_cents'])], $receipt['payments'], array_keys($receipt['payments']))
            : [[$receipt['method'] . ($receipt['reference'] !== '' ? ' (' . $receipt['reference'] . ')' : ''), self::money((int) $receipt['amount_cents'])]];
        $html = ShopReceiptMail::html([
            'receipt_number' => (string) $receipt['number'], 'order_number' => (string) $order['number'],
            'date' => $kenya(isset($receipt['payments']) ? $receipt['payments'][count($receipt['payments']) - 1]['at'] : (string) $receipt['paid_at']) . ' (Kenya time)',
            'customer' => $this->receiptCustomer($order),
            'items' => array_map(static fn (array $i): array => ['name' => (string) $i['name'], 'quantity' => (int) $i['quantity'],
                'unit' => self::money((int) $i['unit_price_cents']), 'total' => self::money((int) $i['line_total_cents'])], $itemRows),
            'extra' => $extra, 'total' => self::money((int) $order['total_cents']), 'payments' => $payments,
            'paid' => self::money((int) $receipt['amount_cents']),
            'left' => isset($receipt['payments']) && $receipt['balance_cents'] > 0 && $hidden === null ? self::money((int) $receipt['balance_cents']) : null,
            'part_note' => $hidden,
            'deliver_to' => trim(implode("\n", array_filter([trim(self::notEmail((string) $order['delivery_name']) . ', ' . $order['delivery_phone'], ', '), trim($order['delivery_address'] . ', ' . $order['delivery_town'], ', ')]))),
            'note' => $ownerNote, 'follow_url' => $this->siteBase() . '/account/',
        ]);
        $this->mail($email, 'Receipt for your NexaPOS order ' . $order['number'] . (isset($receipt['payments']) && $receipt['balance_cents'] > 0 ? ' (part payment)' : ''), $text, $html);
    }

    /** (owner 2026-12-21) Emails the invoice for the delivery fee of an order whose items are paid (paid in 2 parts now). */
    private function sendDeliveryInvoice(array $order, string $note): void
    {
        $c = $this->pdo->prepare('SELECT email FROM store_customers WHERE id = ?');
        $c->execute([$order['customer_id']]);
        $email = (string) $c->fetchColumn();
        if ($email === '') {
            return;
        }
        $fee = (int) $order['delivery_fee_cents'];
        $paid = self::paidSoFar($order);
        $where = ($order['delivery_region'] ?? null) !== null && $order['delivery_region'] !== self::OTHER_REGION ? ' to ' . $order['delivery_region'] : '';
        $details = trim((string) ($order['payment_details'] ?? ''));
        $url = $this->siteBase() . '/account/';
        $text = 'INVOICE - last-mile delivery' . "\nOrder: " . $order['number'] . "\n\n"
            . 'Items: ' . self::money($paid) . " - paid, thank you.\n"
            . 'Last-mile delivery' . $where . ': ' . self::money($fee) . "\n\n"
            . 'To pay now: ' . self::money(self::balanceOf($order))
            . "\n\nPay it on your order (M-Pesa) at " . $url . ($details !== '' ? "\n\nOr pay with:\n" . $details : '')
            . ($note !== '' ? "\n\n" . $note : '');
        $html = ShopReceiptMail::invoiceHtml([
            'order_number' => (string) $order['number'], 'customer' => $this->receiptCustomer($order),
            'items_paid' => self::money($paid), 'delivery_label' => 'Last-mile delivery' . $where, 'delivery' => self::money($fee),
            'to_pay' => self::money(self::balanceOf($order)), 'details' => $details, 'pay_url' => $url,
        ]);
        $this->mail($email, 'Invoice for delivery: NexaPOS order ' . $order['number'] . ' (' . self::money(self::balanceOf($order)) . ')', $text, $html);
    }

    // ---- coupons (owner 2026-12-21) -----------------------------------------------------------------------------------------
    // The owner gives ONE customer an amount off (by email and on their account). The customer types the code at checkout;
    // it works only on that customer's account, once, until its last day. An order cancelled before anything was paid frees it.
    private const MAX_COUPON_CENTS = 100_000_000;   // KSh 1,000,000

    private static function couponKey(mixed $raw): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', is_string($raw) ? $raw : ''));
    }

    private static function kenyaToday(): string
    {
        return gmdate('Y-m-d', time() + 3 * 3600);
    }

    /** The customer's unused coupon with this code. @return array{0: ?array, 1: ?string} the coupon, or what is wrong */
    private function couponFor(array $customer, mixed $raw): array
    {
        $code = self::couponKey($raw);
        if ($code === '' || strlen($code) > 20) {
            return [null, 'Type the coupon code as it was sent to you.'];
        }
        $find = $this->pdo->prepare('SELECT c.*, o.number AS order_number FROM store_coupons c LEFT JOIN store_orders o ON o.id = c.order_id WHERE c.code = ? AND c.customer_id = ? AND c.deleted_at IS NULL');
        $find->execute([$code, $customer['id']]);
        $coupon = $find->fetch(PDO::FETCH_ASSOC);
        if (!$coupon) {
            return [null, "Coupon $code is not on your account. Check the code, or sign in with the email it was sent to."];
        }
        if ($coupon['order_id'] !== null) {
            return [null, "Coupon $code was already used" . ($coupon['order_number'] !== null ? ' on order ' . $coupon['order_number'] : '') . '.'];
        }
        if ($coupon['expires_on'] !== null && (string) $coupon['expires_on'] < self::kenyaToday()) {
            return [null, "Coupon $code ended on " . self::day((string) $coupon['expires_on']) . '.'];
        }
        return [$coupon, null];
    }

    private static function couponView(array $c): array
    {
        return ['code' => (string) $c['code'], 'amount_cents' => (int) $c['amount_cents'], 'note' => (string) $c['note'],
            'expires_on' => $c['expires_on'] === null ? null : (string) $c['expires_on']];
    }

    /** The customer's coupons they can still use. @return array{0: array, 1: int} */
    public function myCoupons(array $customer): array
    {
        $rows = $this->pdo->prepare('SELECT * FROM store_coupons WHERE customer_id = ? AND order_id IS NULL AND deleted_at IS NULL AND (expires_on IS NULL OR expires_on >= ?) ORDER BY id DESC LIMIT 50');
        $rows->execute([$customer['id'], self::kenyaToday()]);
        return [['success' => true, 'coupons' => array_map(static fn (array $c): array => self::couponView($c), $rows->fetchAll(PDO::FETCH_ASSOC))], 200];
    }

    /** Checkout asks whether a code works before the order is placed. @return array{0: array, 1: int} */
    public function checkCoupon(array $customer, array $body): array
    {
        [$coupon, $problem] = $this->couponFor($customer, $body['code'] ?? '');
        if ($problem !== null) {
            return self::fail($problem);
        }
        return [['success' => true, 'coupon' => self::couponView($coupon)], 200];
    }

    /** @return array{0: array, 1: int} */
    public function adminCoupons(): array
    {
        $rows = $this->pdo->query('SELECT c.*, s.email, s.name, o.number AS order_number FROM store_coupons c JOIN store_customers s ON s.id = c.customer_id
                                   LEFT JOIN store_orders o ON o.id = c.order_id WHERE c.deleted_at IS NULL ORDER BY c.id DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
        $today = self::kenyaToday();
        return [['success' => true, 'coupons' => array_map(static fn (array $c): array => self::couponView($c) + [
            'email' => (string) $c['email'], 'name' => (string) $c['name'], 'created_at' => (string) $c['created_at'],
            'state' => $c['order_id'] !== null ? 'used' : ($c['expires_on'] !== null && (string) $c['expires_on'] < $today ? 'ended' : 'unused'),
            'order_number' => $c['order_number'] === null ? null : (string) $c['order_number'],
            'used_at' => $c['used_at'] === null ? null : (string) $c['used_at'],
        ], $rows)], 200];
    }

    /** The owner gives one customer a coupon: saved on their account and emailed to them. @return array{0: array, 1: int} */
    public function adminSendCoupon(array $body): array
    {
        foreach (['email', 'note', 'code'] as $field) {
            if (!self::validUtf8($body[$field] ?? null)) {
                return self::fail('Some of the text could not be read. Type it again.');
            }
        }
        $email = strtolower(self::line($body['email'] ?? '', 190));
        $find = $this->pdo->prepare('SELECT * FROM store_customers WHERE email = ?');
        $find->execute([$email]);
        $customer = $find->fetch(PDO::FETCH_ASSOC);
        if (!$customer) {
            return self::fail('Choose a customer: there is no shop account with that email. They sign up on the shop first.');
        }
        $amount = $body['amount_cents'] ?? null;
        if (!is_int($amount) || $amount < 100 || $amount % 100 !== 0 || $amount > self::MAX_COUPON_CENTS) {
            return self::fail('Write the amount off in whole shillings, from KSh 1 to KSh 1,000,000.');
        }
        $ends = null;
        if (($body['expires_on'] ?? '') !== '' && ($body['expires_on'] ?? null) !== null) {
            $ends = (string) $body['expires_on'];
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $ends, new \DateTimeZone('UTC'));
            if ($day === false || $day->format('Y-m-d') !== $ends || $ends < self::kenyaToday() || $day->getTimestamp() > time() + 2 * 366 * 86400) {
                return self::fail('Choose the last day it can be used: from today to two years ahead (or leave it empty).');
            }
        }
        $note = self::line($body['note'] ?? '', 300);
        $code = self::couponKey($body['code'] ?? '');
        if (($body['code'] ?? '') !== '' && (strlen($code) < 4 || strlen($code) > 20)) {
            return self::fail('A coupon code has 4 to 20 letters and numbers (or leave it empty for one made for you).');
        }
        $insert = $this->pdo->prepare('INSERT IGNORE INTO store_coupons (code, customer_id, amount_cents, note, expires_on, created_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())');
        for ($i = 0; ; $i++) {
            $try = $code !== '' ? $code : '';
            if ($try === '') {
                for ($j = 0; $j < 8; $j++) {
                    $try .= self::NUMBER_CHARS[random_int(0, strlen(self::NUMBER_CHARS) - 1)];
                }
            }
            $insert->execute([$try, $customer['id'], $amount, $note, $ends]);
            if ($insert->rowCount() === 1) {
                $code = $try;
                break;
            }
            if ($code !== '') {
                return self::fail("There is already a coupon $code. Choose another code, or leave it empty.");
            }
            if ($i >= 5) {
                throw new \RuntimeException('Could not make a unique coupon code.');
            }
        }
        $this->mail((string) $customer['email'], 'A NexaPOS coupon for you: ' . self::money($amount) . ' off',
            ((string) $customer['name'] !== '' ? 'Hello ' . $customer['name'] . ",\n\n" : '')
            . 'Here is a coupon for ' . self::money($amount) . " off your next order on the NexaPOS shop.\n\nCoupon code: $code\n"
            . ($ends !== null ? 'Use it by: ' . self::day($ends) . "\n" : '') . ($note !== '' ? "\n" . $note . "\n" : '')
            . "\nIt works only when you are signed in as " . $customer['email'] . ', once, on an order of more than ' . self::money($amount) . '. '
            . "Type the code at checkout - it is also on your account.\n\nShop: " . $this->siteBase() . '/shop/');
        [$list] = $this->adminCoupons();
        return [['success' => true, 'code' => $code, 'coupons' => $list['coupons']], 200];
    }

    /** The owner takes back a coupon not used yet. @return array{0: array, 1: int} */
    public function adminDeleteCoupon(array $body): array
    {
        $take = $this->pdo->prepare('UPDATE store_coupons SET deleted_at = UTC_TIMESTAMP() WHERE code = ? AND order_id IS NULL AND deleted_at IS NULL');
        $take->execute([self::couponKey($body['code'] ?? '')]);
        if ($take->rowCount() !== 1) {
            return self::fail('Only a coupon that is not used yet can be taken back.');
        }
        [$list] = $this->adminCoupons();
        return [['success' => true, 'coupons' => $list['coupons']], 200];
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
        $this->usernameFor($customer);
        $images = $body['images'] ?? [];
        if (!is_array($images) || !self::isList($images) || count($images) > self::REVIEW_PHOTOS || count(array_unique($images, SORT_REGULAR)) !== count($images)) {
            return self::fail('At most ' . self::REVIEW_PHOTOS . ' photos with a review.');
        }
        foreach ($images as $imageId) {
            if (!is_int($imageId)) {
                return self::fail('A photo could not be read. Add it again.');
            }
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'INSERT INTO store_reviews (product_id, customer_id, rating, body, created_at, updated_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE rating = VALUES(rating), body = VALUES(body), auto = 0, updated_at = UTC_TIMESTAMP()'
            )->execute([$productId, $customer['id'], $rating, $text]);
            $find = $this->pdo->prepare('SELECT id FROM store_reviews WHERE product_id = ? AND customer_id = ?');
            $find->execute([$productId, $customer['id']]);
            $reviewId = (int) $find->fetchColumn();
            if ($images !== []) {
                // only the customer's own photos, not used on another review or a product
                $own = $this->pdo->prepare('SELECT COUNT(*) FROM store_images WHERE id IN (' . implode(',', array_fill(0, count($images), '?')) . ') AND customer_id = ? AND product_id IS NULL AND order_item_id IS NULL AND (review_id IS NULL OR review_id = ?)');
                $own->execute(array_merge($images, [$customer['id'], $reviewId]));
                if ((int) $own->fetchColumn() !== count($images)) {
                    $this->pdo->rollBack();
                    return self::fail('A photo could not be found. Add it again.');
                }
            }
            $remove = $this->pdo->prepare('DELETE FROM store_images WHERE review_id = ?' . ($images !== [] ? ' AND id NOT IN (' . implode(',', array_fill(0, count($images), '?')) . ')' : ''));
            $remove->execute(array_merge([$reviewId], $images));
            $place = $this->pdo->prepare('UPDATE store_images SET review_id = ?, position = ? WHERE id = ?');
            foreach ($images as $position => $imageId) {
                $place->execute([$reviewId, $position, $imageId]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return [['success' => true], 200];
    }

    // ---- sales made before the online shop (2026-12-19) ---------------------------------------------------------------------
    /**
     * The owner records a sale made by hand before the online shop: a delivered order for that email (the buyer's account is
     * made if they have none), so the buyer can sign in with the email and review what they bought, with photos. The stock is
     * not touched (the item left long ago). (owner 2026-12-28) Not reviewed within 5 days of being recorded (or of being
     * delivered, for one recorded on the way), it gets the automatic 5-star rating like a shop order.
     * (2026-12-20) Also an order that is still on the way ("shipped"; the owner marks it delivered later as usual), and the
     * email is optional: with none the sale is on no account until the owner moves it to the buyer's (store_admin_link_order).
     */
    public const PAST_SALE_PHOTOS = 4;

    public function adminRecordPastSale(array $body): array
    {
        foreach (['email', 'name', 'phone', 'town', 'note', 'paid_method', 'paid_reference', 'status_label'] as $field) {
            if (!self::validUtf8($body[$field] ?? null)) {
                return self::fail('Some of the text could not be read. Type it again.');
            }
        }
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        if ($email !== '' && (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            return self::fail("Enter the buyer's email address correctly, or leave it empty and add it later.");
        }
        $status = (string) ($body['status'] ?? 'delivered');
        // (owner 2026-12-29 "diverse option for order status or even write my own") paid, in preparation, on the way or
        // delivered, with the owner's own words for the buyer if they like (moved along later like any order)
        if (!in_array($status, self::RECORDED_STATUSES, true)) {
            return self::fail('Choose where the order is now: paid, in preparation, on the way or delivered.');
        }
        $statusLabel = self::line($body['status_label'] ?? '', 60);
        $statusLabel = $statusLabel === '' ? null : $statusLabel;
        $delivered = $status === 'delivered';
        $name = self::line($body['name'] ?? '', 120);
        $phone = trim((string) ($body['phone'] ?? '')) === '' ? '' : self::phone($body['phone']);
        if ($phone === null) {
            return self::fail('Enter a valid phone number, like 0712345678, or leave it empty.');
        }
        $town = self::line($body['town'] ?? '', 80);
        $day = (string) ($body['delivered_on'] ?? '');
        $when = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        if ($when === false || $when->format('Y-m-d') !== $day || $when->getTimestamp() > time() || $when->getTimestamp() < time() - 5 * 366 * 86400) {
            return self::fail('Choose the day it was ' . ($delivered ? 'delivered' : ($status === 'shipped' ? 'sent' : 'sold')) . ' (today or earlier, at most 5 years ago).');
        }
        $items = $body['items'] ?? null;
        if (!is_array($items) || $items === [] || count($items) > 20 || !self::isList($items)) {
            return self::fail('Add what they bought.');
        }
        $lines = [];
        $total = 0;
        $allPhotos = [];
        $find = $this->pdo->prepare('SELECT id, name FROM store_products WHERE id = ? AND deleted_at IS NULL');
        foreach ($items as $item) {
            $id = is_array($item) ? ($item['product_id'] ?? null) : null;
            $qty = is_array($item) ? ($item['quantity'] ?? null) : null;
            $price = is_array($item) ? ($item['price_cents'] ?? null) : null;
            if (!is_int($id) || !is_int($qty) || $qty < 1 || $qty > self::MAX_QUANTITY || !is_int($price) || $price < 0 || $price > self::MAX_PRICE_CENTS) {
                return self::fail('Each item needs a product, how many, and the price paid.');
            }
            if (!self::validUtf8($item['details'] ?? null)) {
                return self::fail('Some of the text could not be read. Type it again.');
            }
            $find->execute([$id]);
            $p = $find->fetch(PDO::FETCH_ASSOC);
            if (!$p) {
                return self::fail('A product was not found. Add it to the shop first (it can be hidden).');
            }
            $details = self::line($item['details'] ?? '', 100);
            // (2026-12-21) photos of what was sold (the owner's uploads), shown on the order to the owner and the buyer only
            $photos = $item['photos'] ?? [];
            if (!is_array($photos) || !self::isList($photos) || count($photos) > self::PAST_SALE_PHOTOS) {
                return self::fail('At most ' . self::PAST_SALE_PHOTOS . ' photos for each item.');
            }
            foreach ($photos as $photo) {
                if (!is_int($photo) || $photo < 1 || isset($allPhotos[$photo])) {
                    return self::fail('A photo could not be found. Add it again.');
                }
                $allPhotos[$photo] = true;
            }
            $lines[] = ['product_id' => $id, 'name' => (string) $p['name'] . ($details !== '' ? ' (' . $details . ')' : ''), 'unit' => $price, 'qty' => $qty, 'total' => $price * $qty, 'photos' => $photos];
            $total += $price * $qty;
        }
        if ($allPhotos !== []) {
            $ids = array_keys($allPhotos);
            $free = $this->pdo->prepare('SELECT COUNT(*) FROM store_images WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND product_id IS NULL AND customer_id IS NULL AND review_id IS NULL AND order_item_id IS NULL');
            $free->execute($ids);
            if ((int) $free->fetchColumn() !== count($ids)) {
                return self::fail('A photo could not be found. Add it again.');
            }
        }
        // (owner 2026-12-29) only part paid: what they paid so far (the rest is the balance, invoiced by the owner later)
        $paidPart = $body['paid_cents'] ?? null;
        $paidMethod = '';
        $paidReference = '';
        if ($paidPart !== null) {
            if (!is_int($paidPart) || $paidPart < 100 || $paidPart >= $total) {
                return self::fail('What they paid so far: at least KSh 1 and less than the total (' . self::money($total) . '). Leave it empty if they paid it all.');
            }
            $paidMethod = self::line($body['paid_method'] ?? '', 30);
            if (!in_array($paidMethod, self::OWNER_PAYMENT_METHODS, true)) {
                return self::fail('Choose how they paid.');
            }
            $paidReference = self::line($body['paid_reference'] ?? '', 60);
        }
        $at = $day . ' 12:00:00';
        // (owner 2026-12-21: "I emailed a client twice the same review request and now store.html records that as 2 orders")
        // the same sale recorded again (same buyer, day, items and prices) is refused unless the owner says it is another sale
        if (($body['again'] ?? false) !== true) {
            $same = $this->sameRecordedSale($email, $name, $phone, $at, $total, $lines);
            if ($same !== null) {
                return [['success' => false, 'duplicate_of' => $same, 'message' => 'This sale is already recorded as order ' . $same
                    . '. To email the buyer again, open that order and press "Send the review email again". Only record it again if it is another sale.'], 409];
            }
        }
        $this->pdo->beginTransaction();
        try {
            $customerId = null;
            if ($email !== '') {
                $this->pdo->prepare('INSERT IGNORE INTO store_customers (email, name, phone, town, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())')
                    ->execute([$email, $name, $phone, $town]);
                $c = $this->pdo->prepare('SELECT * FROM store_customers WHERE email = ?');
                $c->execute([$email]);
                $customer = $c->fetch(PDO::FETCH_ASSOC);
                $customerId = (int) $customer['id'];
                $this->pdo->prepare("UPDATE store_customers SET name = IF(name = '', ?, name), phone = IF(phone = '', ?, phone), town = IF(town = '', ?, town) WHERE id = ?")
                    ->execute([$name, $phone, $town, $customerId]);
            }
            $number = $this->newNumber();
            $this->pdo->prepare(
                "INSERT INTO store_orders (number, customer_id, status, status_label, payment_method, total_cents, parts, paid_cents, by_invoice, delivery_name, delivery_phone, delivery_address, delivery_town, delivery_notes, stock_taken, paid_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 'manual', ?, ?, ?, ?, ?, ?, '', ?, '', 0, ?, ?, UTC_TIMESTAMP())"
            )->execute([$number, $customerId, $status, $statusLabel, $total, $paidPart === null ? null : json_encode([$paidPart, $total - $paidPart]), $paidPart ?? 0, $paidPart === null ? 0 : 1,
                $name !== '' ? $name : ($email !== '' ? $email : 'Buyer'), $phone, $town, $paidPart === null ? $at : null, $at]);
            $orderId = (int) $this->pdo->lastInsertId();
            if ($paidPart !== null) {
                // the part paid at the sale: on the receipt (a part payment) like any payment
                $this->pdo->prepare('INSERT INTO store_order_payments (order_id, amount_cents, method, reference, created_at, by_owner) VALUES (?, ?, ?, ?, ?, 1)')
                    ->execute([$orderId, $paidPart, $paidMethod, $paidReference, $at]);
            }
            $insert = $this->pdo->prepare('INSERT INTO store_order_items (order_id, product_id, name, unit_price_cents, quantity, line_total_cents, auto_review_done, review_clock_at) VALUES (?, ?, ?, ?, ?, ?, 0, UTC_TIMESTAMP())');
            $attach = $this->pdo->prepare('UPDATE store_images SET order_item_id = ?, position = ? WHERE id = ? AND product_id IS NULL AND customer_id IS NULL AND review_id IS NULL AND order_item_id IS NULL');
            foreach ($lines as $l) {
                $insert->execute([$orderId, $l['product_id'], $l['name'], $l['unit'], $l['qty'], $l['total']]);
                $itemId = (int) $this->pdo->lastInsertId();
                foreach ($l['photos'] as $position => $photo) {
                    $attach->execute([$itemId, $position, $photo]);
                    if ($attach->rowCount() !== 1) {
                        $this->pdo->rollBack();
                        return self::fail('A photo could not be found. Add it again.');
                    }
                }
            }
            $note = ($delivered ? 'Bought before the online shop; recorded by NexaPOS.' : ($status === 'shipped' ? 'Ordered outside the online shop and on the way; recorded by NexaPOS.' : 'Ordered outside the online shop; recorded by NexaPOS.'))
                . (self::line($body['note'] ?? '', 300) !== '' ? ' ' . self::line($body['note'], 300) : '')
                . ($paidPart === null ? '' : ' Partial payment: ' . self::money($paidPart) . ' (' . $paidMethod . ($paidReference !== '' ? ' ' . $paidReference : '') . '). An invoice for the balance will be sent.');
            $this->pdo->prepare('INSERT INTO store_order_events (order_id, status, label, note, by_owner, created_at) VALUES (?, ?, ?, ?, 1, ?)')->execute([$orderId, $status, $statusLabel, $note, $at]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        $balanceWords = $paidPart === null ? '' : $this->invoiceWords($this->orderByNumber($number));
        if ($email !== '' && ($body['invite'] ?? true) !== false && !$delivered) {
            $words = $statusLabel ?? self::STATUS_WORDS[$status];
            $this->mail($email, 'Your NexaPOS order ' . $number . ($status === 'shipped' && $statusLabel === null ? ' is on the way' : ': ' . $words),
                'Hello' . ($name !== '' ? ' ' . explode(' ', $name)[0] : '') . ",\n\nThank you for your order:\n" . $this->itemsText($lines)
                . "\nStatus: " . $words . "\n" . ($status === 'shipped' ? 'Sent: ' : 'Date: ') . self::day($day) . ($balanceWords !== '' ? "\n\n" . $balanceWords : '') . "\n\nYou can follow it on " . $this->siteBase() . "/account/ - sign in with this email address (we send you a 4-digit code). "
                . "We will email you when it is delivered, and then you can review what you bought.\n\nThank you!");
        } elseif ($email !== '' && ($body['invite'] ?? true) !== false) {
            // (2026-12-21) the new-look review email (ReviewMail)
            $this->sendReviewMail('past', $email, $name, [$orderId], self::day($day), $number, $balanceWords, $customerId);
        }
        return [['success' => true, 'order' => $this->orderView($this->orderByNumber($number), true)], 200];
    }

    // ---- (owner 2026-12-29) the balance of a sale recorded with only part paid --------------------------------------------
    /**
     * The owner sends the buyer an invoice for (part of) the balance: the buyer is emailed and pays it on their order with
     * M-Pesa (the PIN prompt). A new invoice replaces the open one. @return array{0: array, 1: int}
     */
    public function adminSendInvoice(array $body): array
    {
        if (!self::validUtf8($body['number'] ?? null) || !self::validUtf8($body['note'] ?? null)) {
            return self::fail('Some of the text could not be read. Type it again.');
        }
        $order = $this->orderByNumber((string) ($body['number'] ?? ''));
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        if (!self::byInvoice($order)) {
            return self::fail('Invoices for a balance are for the sales you recorded with only part paid.');
        }
        if ($order['status'] === 'cancelled') {
            return self::fail('This order is cancelled.');
        }
        $balance = self::balanceOf($order);
        if ($balance <= 0) {
            return self::fail('Nothing is left to pay on this order.');
        }
        if ($order['customer_id'] === null) {
            return self::fail("This sale is on no account yet: move it to the buyer's account first, then send the invoice.");
        }
        $amount = $body['amount_cents'] ?? null;
        if (!is_int($amount) || $amount < 100 || $amount > $balance || ($amount % 100 !== 0 && $amount !== $balance)) {
            return self::fail('Write the amount to invoice in whole shillings, from KSh 1 to the balance (' . self::money($balance) . ').');
        }
        $note = self::text($body['note'] ?? '', 500);
        $this->pdo->prepare('UPDATE store_orders SET invoice_cents = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$amount, $order['id']]);
        $order = $this->orderById((int) $order['id']);
        $this->event((int) $order['id'], (string) $order['status'], 'Invoice sent: ' . self::money($amount) . ' to pay.' . ($note !== '' ? ' ' . $note : ''), true, $order['status_label'] ?? null);
        if (($body['notify'] ?? true) !== false) {
            $this->sendBalanceInvoice($order, $note);
        }
        return [['success' => true, 'order' => $this->orderView($order, true)], 200];
    }

    /**
     * The owner records money they received for an order with a balance (cash, a bank transfer, an M-Pesa payment they
     * checked): added to what is paid, on the receipt; the buyer gets the receipt. @return array{0: array, 1: int}
     */
    public function adminRecordPayment(array $body): array
    {
        foreach (['number', 'method', 'reference', 'note'] as $field) {
            if (!self::validUtf8($body[$field] ?? null)) {
                return self::fail('Some of the text could not be read. Type it again.');
            }
        }
        $order = $this->orderByNumber((string) ($body['number'] ?? ''));
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        if (self::partsOf($order) === null) {
            return self::fail('Payments are recorded here for orders with a balance. An order paid in one go: mark it Paid.');
        }
        if ($order['status'] === 'cancelled') {
            return self::fail('This order is cancelled.');
        }
        $balance = self::balanceOf($order);
        if ($balance <= 0) {
            return self::fail('Nothing is left to pay on this order.');
        }
        $amount = $body['amount_cents'] ?? null;
        if (!is_int($amount) || $amount < 1 || $amount > $balance) {
            return self::fail('Write the amount they paid, up to what is left (' . self::money($balance) . ').');
        }
        $method = self::line($body['method'] ?? '', 30);
        if (!in_array($method, self::OWNER_PAYMENT_METHODS, true)) {
            return self::fail('Choose how they paid.');
        }
        $reference = self::line($body['reference'] ?? '', 60);
        if ($reference !== '') {
            $same = $this->pdo->prepare('SELECT COUNT(*) FROM store_order_payments WHERE order_id = ? AND reference = ?');
            $same->execute([$order['id'], $reference]);
            if ((int) $same->fetchColumn() > 0) {
                return self::fail('A payment with the reference ' . $reference . ' is already recorded on this order.');
            }
        }
        $note = self::line($body['note'] ?? '', 300);
        $words = 'Payment received: ' . self::money($amount) . ' (' . $method . ($reference !== '' ? ' ' . $reference : '') . ').' . ($note !== '' ? ' ' . $note : '');
        $order = $this->receivePart($order, $amount, $method, $reference, $words, true, true);
        if (($body['notify'] ?? true) !== false && $order['customer_id'] !== null) {
            $c = $this->pdo->prepare('SELECT email FROM store_customers WHERE id = ?');
            $c->execute([$order['customer_id']]);
            $this->sendReceipt((int) $order['id'], (string) $c->fetchColumn(), $note);
        }
        return [['success' => true, 'order' => $this->orderView($this->orderById((int) $order['id']), true)], 200];
    }

    private function sendBalanceInvoice(array $order, string $note): void
    {
        $c = $this->pdo->prepare('SELECT email FROM store_customers WHERE id = ?');
        $c->execute([$order['customer_id']]);
        $email = (string) $c->fetchColumn();
        if ($email === '') {
            return;
        }
        $due = self::dueNow($order);
        $balance = self::balanceOf($order);
        $url = $this->siteBase() . '/account/';
        // (owner 2026-12-29) the buyer sees what to pay now, never the balance left
        $text = 'INVOICE' . "\nOrder: " . $order['number'] . "\n\n"
            . 'Paid so far: ' . self::money(self::paidSoFar($order)) . " - thank you.\n\n"
            . 'To pay now: ' . self::money($due)
            . "\n\nPay it on your order with M-Pesa (you get the PIN prompt on your phone): " . $url
            . ($note !== '' ? "\n\n" . $note : '');
        $html = ShopReceiptMail::invoiceHtml([
            'order_number' => (string) $order['number'], 'customer' => $this->receiptCustomer($order),
            'title' => 'Your invoice', 'subtitle' => 'For the balance of your order. Thank you for what you paid already.',
            'lines' => [['Paid so far', self::money(self::paidSoFar($order)), true]],
            'to_pay' => self::money($due), 'details' => $note, 'details_label' => 'Note', 'pay_url' => $url, 'button' => 'Pay with M-Pesa',
            'hint' => 'Open your order and press Pay: you get the M-Pesa PIN prompt on your phone. Your receipt is updated when it is paid.',
        ]);
        $this->mail($email, 'Invoice: NexaPOS order ' . $order['number'] . ' (' . self::money($due) . ' to pay)', $text, $html);
    }

    // ---- the M-Pesa PIN prompt (Safaricom Daraja, 2026-12-19) ---------------------------------------------------------
    public const PROMPTS_PER_ORDER_PER_HOUR = 5;
    private const PROMPTS_PER_CUSTOMER_PER_HOUR = 10;
    private const PROMPTS_PER_PHONE_PER_HOUR = 6;
    public const PROMPT_WAIT_SECONDS = 60;

    /** Whether checkout offers the prompt: the owner's keys are on the server AND the owner switched it on. */
    public function darajaReady(): bool
    {
        return ($this->daraja?->configured() ?? false) && $this->setting('daraja_enabled') === '1';
    }

    private function statusOf(int $orderId): string
    {
        $s = $this->pdo->prepare('SELECT status FROM store_orders WHERE id = ?');
        $s->execute([$orderId]);
        return (string) $s->fetchColumn();
    }

    /** 2547XXXXXXXX / 2541XXXXXXXX, as Daraja wants a phone, or null. */
    private static function mpesaPhone(mixed $value): ?string
    {
        $local = self::phone($value);
        return $local === null ? null : '254' . substr($local, 1);
    }

    /** "0712•••678" for showing a prompt's phone. */
    private static function maskedPhone(string $phone): string
    {
        $local = '0' . substr($phone, 3);
        return substr($local, 0, 4) . '•••' . substr($local, -3);
    }

    /** An access token (kept in the database for its hour, less a minute), or null when Safaricom refuses or is away. */
    private function darajaToken(): ?string
    {
        $until = (int) ($this->setting('daraja_token_until') ?? 0);
        $token = (string) ($this->setting('daraja_token') ?? '');
        if ($token !== '' && $until > time() + 60) {
            return $token;
        }
        $fresh = $this->daraja?->newToken();
        if ($fresh === null) {
            return null;
        }
        $this->saveSetting('daraja_token', $fresh['token']);
        $this->saveSetting('daraja_token_until', (string) (time() + $fresh['expires_in']));
        return $fresh['token'];
    }

    /** The secret part of the address Safaricom calls back (made once, kept in the database). */
    private function noticeKey(): string
    {
        $key = (string) ($this->setting('daraja_notice_key') ?? '');
        if (strlen($key) !== 48) {
            $key = bin2hex(random_bytes(24));
            $this->saveSetting('daraja_notice_key', $key);
        }
        return $key;
    }

    private function noticeUrl(): string
    {
        // (the address avoids words Safaricom refuses in callback addresses, like "mpesa")
        return (string) ($this->config['public_base_url'] ?? 'https://license.nexapos.cc/index.php') . '?action=store_pay_notice&k=' . $this->noticeKey();
    }

    /**
     * Send the PIN prompt for [$order] to [$phone] (254...). One prompt waits at a time per order (a minute), and at most
     * PROMPTS_PER_ORDER_PER_HOUR an hour. @return array{ok:bool, message:string}
     */
    private function sendPrompt(array $order, string $phone): array
    {
        if (!self::payable($order, ['pending_payment', 'awaiting_payment'])) {
            return ['ok' => false, 'message' => 'This order is not waiting for a payment.'];
        }
        $recent = $this->pdo->prepare('SELECT COUNT(*) AS n, MAX(CASE WHEN status = \'waiting\' THEN created_at END) AS waiting_since FROM store_daraja WHERE order_id = ? AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
        $recent->execute([$order['id']]);
        $r = $recent->fetch(PDO::FETCH_ASSOC);
        if ($r['waiting_since'] !== null && time() - (int) strtotime($r['waiting_since'] . ' UTC') < self::PROMPT_WAIT_SECONDS) {
            return ['ok' => false, 'message' => 'A prompt was just sent. Check your phone and enter your M-Pesa PIN, or wait a minute to send another.'];
        }
        if ((int) $r['n'] >= self::PROMPTS_PER_ORDER_PER_HOUR) {
            return ['ok' => false, 'message' => 'Too many prompts for this order. Wait a while, or chat with us.'];
        }
        // nobody can use the shop to flood a phone with prompts: limits per customer (any orders) and per phone (any customers)
        $byCustomer = $this->pdo->prepare('SELECT COUNT(*) FROM store_daraja d JOIN store_orders o ON o.id = d.order_id WHERE o.customer_id = ? AND d.created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
        $byCustomer->execute([$order['customer_id']]);
        $byPhone = $this->pdo->prepare('SELECT COUNT(*) FROM store_daraja WHERE phone = ? AND order_id IS NOT NULL AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
        $byPhone->execute([$phone]);
        if ((int) $byCustomer->fetchColumn() >= self::PROMPTS_PER_CUSTOMER_PER_HOUR || (int) $byPhone->fetchColumn() >= self::PROMPTS_PER_PHONE_PER_HOUR) {
            return ['ok' => false, 'message' => 'Too many M-Pesa prompts in a short time. Wait a while, or chat with us.'];
        }
        $shillings = intdiv(self::dueNow($order) + 99, 100);   // (2026-12-21) paid in parts: the part due now
        $answer = $this->daraja?->prompt($phone, $shillings, str_replace('-', '', (string) $order['number']), 'Order', $this->noticeUrl(), $this->darajaToken())
            ?? ['ok' => false, 'message' => '', 'http' => 0];
        if (!$answer['ok']) {
            if ($answer['http'] === 401) {
                $this->saveSetting('daraja_token_until', '0'); // a refused token is not used again
            }
            return ['ok' => false, 'message' => 'The M-Pesa prompt could not be sent just now. Try again in a minute, or chat with us.'];
        }
        $this->pdo->prepare('INSERT INTO store_daraja (order_id, checkout_id, merchant_id, phone, amount_shillings, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, \'waiting\', UTC_TIMESTAMP(), UTC_TIMESTAMP())')
            ->execute([$order['id'], $answer['checkout_id'], substr($answer['merchant_id'], 0, 80), $phone, $shillings]);
        return ['ok' => true, 'message' => 'Check your phone (' . self::maskedPhone($phone) . ') and enter your M-Pesa PIN to pay ' . self::money($shillings * 100) . '.'];
    }

    /** The latest prompt of an order, for the customer's page. */
    private function lastPrompt(int $orderId): ?array
    {
        $d = $this->pdo->prepare('SELECT phone, amount_shillings, status, result_desc, receipt, created_at FROM store_daraja WHERE order_id = ? ORDER BY id DESC LIMIT 1');
        $d->execute([$orderId]);
        $row = $d->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return ['status' => (string) $row['status'], 'phone' => self::maskedPhone((string) $row['phone']), 'amount_cents' => (int) $row['amount_shillings'] * 100,
            'message' => self::promptWords((string) $row['status'], (string) $row['result_desc']), 'at' => (string) $row['created_at']];
    }

    private static function promptWords(string $status, string $desc): string
    {
        return match ($status) {
            'paid' => 'Paid with M-Pesa.',
            'waiting' => 'Waiting for you to enter your M-Pesa PIN on your phone.',
            default => 'The M-Pesa payment did not go through' . ($desc !== '' ? ' (' . mb_substr($desc, 0, 120) . ')' : '') . '. You can try again.',
        };
    }

    /** Ask Safaricom about this order's waiting prompts (each at most every 5 seconds). */
    private function checkPrompts(int $orderId): void
    {
        if (!($this->daraja?->configured() ?? false)) {
            return;
        }
        $d = $this->pdo->prepare("SELECT * FROM store_daraja WHERE order_id = ? AND status = 'waiting' AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)
                                  AND (last_checked_at IS NULL OR last_checked_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 SECOND)) ORDER BY id DESC LIMIT 3");
        $d->execute([$orderId]);
        foreach ($d->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $this->settlePrompt($row);
        }
    }

    /** Prompts nobody is watching (the customer closed the page, no notice came): asked about when the owner looks. */
    private function sweepPrompts(): void
    {
        if (!($this->daraja?->configured() ?? false)) {
            return;
        }
        $last = (int) ($this->setting('daraja_swept_at') ?? 0);
        if (time() - $last < 30) {
            return;
        }
        $this->saveSetting('daraja_swept_at', (string) time());
        $rows = $this->pdo->query("SELECT * FROM store_daraja WHERE status = 'waiting' AND order_id IS NOT NULL AND created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND)
                                   AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY) ORDER BY id LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $this->settlePrompt($row);
        }
    }

    /** Ask Safaricom how one prompt ended and act on it. Only Safaricom's own answer marks an order paid. */
    private function settlePrompt(array $row): void
    {
        $this->pdo->prepare('UPDATE store_daraja SET last_checked_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$row['id']]);
        $answer = $this->daraja?->query((string) $row['checkout_id'], $this->darajaToken()) ?? ['state' => 'unknown', 'code' => '', 'message' => ''];
        // still on the phone, or no answer from Safaricom now: asked again later (only Safaricom's answer decides -
        // an unanswered prompt comes back from Safaricom as failed, "timed out")
        if ($answer['state'] === 'waiting' || $answer['state'] === 'unknown') {
            return;
        }
        if ($answer['state'] === 'failed') {
            $this->pdo->prepare("UPDATE store_daraja SET status = 'failed', result_code = ?, result_desc = ?, updated_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'waiting'")
                ->execute([substr($answer['code'], 0, 20), mb_substr($answer['message'], 0, 200), $row['id']]);
            return;
        }
        // paid: exactly once (two checks at once cannot both pay the order)
        $mark = $this->pdo->prepare("UPDATE store_daraja SET status = 'paid', result_code = '0', result_desc = ?, updated_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'waiting'");
        $mark->execute([mb_substr($answer['message'], 0, 200), $row['id']]);
        if ($mark->rowCount() !== 1 || $row['order_id'] === null) {
            return;
        }
        $order = $this->orderById((int) $row['order_id']);
        if ($order === null) {
            return;
        }
        $fresh = $this->pdo->prepare('SELECT receipt FROM store_daraja WHERE id = ?');
        $fresh->execute([$row['id']]);
        $receipt = (string) $fresh->fetchColumn();
        $note = 'Paid with M-Pesa' . ($receipt !== '' ? ' ' . $receipt : '') . ': ' . self::money((int) $row['amount_shillings'] * 100) . ' (PIN prompt to ' . self::maskedPhone((string) $row['phone']) . ').';
        if ($receipt !== '') {
            $this->recordPromptReceipt($order, $row, $receipt);
        }
        if (self::partsOf($order) !== null) {
            // (2026-12-21) one part of an order paid in parts
            $order = $this->receivePart($order, (int) $row['amount_shillings'] * 100, 'M-Pesa', $receipt, $note, false);
            $c = $this->pdo->prepare('SELECT email FROM store_customers WHERE id = ?');
            $c->execute([$order['customer_id']]);
            $email = (string) $c->fetchColumn();
            $this->mail($this->ownerEmail(), 'Shop payment received: ' . $order['number'] . ' ' . self::money((int) $row['amount_shillings'] * 100),
                'Order ' . $order['number'] . " got an M-Pesa payment.\n" . $note . "\nPaid so far: " . self::money(self::paidSoFar($order)) . ' of ' . self::money((int) $order['total_cents']) . ".\nCustomer: $email");
            $this->sendReceipt((int) $order['id'], $email);
            return;
        }
        if (in_array($order['status'], self::PAID_STATUSES, true) || $order['status'] === 'cancelled') {
            $this->event((int) $order['id'], (string) $order['status'], $note . ' The order was already ' . ($order['status'] === 'cancelled' ? 'cancelled' : 'marked paid') . ' - check for a refund or double payment.', false);
            $this->mail($this->ownerEmail(), 'Check shop order ' . $order['number'] . ': an extra M-Pesa payment', $note . "\nThe order was already " . $order['status'] . '. Check it on the shop admin page.');
            return;
        }
        $this->moveTo($order, 'paid', $note, false);
        $c = $this->pdo->prepare('SELECT email FROM store_customers WHERE id = ?');
        $c->execute([$order['customer_id']]);
        $email = (string) $c->fetchColumn();
        $this->mail($this->ownerEmail(), 'Shop payment received: ' . $order['number'] . ' ' . self::money((int) $row['amount_shillings'] * 100),
            'Order ' . $order['number'] . " was paid with M-Pesa.\n" . $note . "\nCustomer: $email\n\nDeliver it and update the order on the shop admin page.");
        $this->sendReceipt((int) $order['id'], $email);
    }

    private function orderById(int $id): ?array
    {
        $o = $this->pdo->prepare('SELECT * FROM store_orders WHERE id = ?');
        $o->execute([$id]);
        $row = $o->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** The receipt code on the order's M-Pesa list (and later marked used in the till phone's inbox). */
    private function recordPromptReceipt(array $order, array $row, string $receipt): void
    {
        $this->pdo->prepare("INSERT IGNORE INTO store_mpesa (order_id, code, amount_cents, payer_name, payer_phone, received_at, how, inbox_claimed, created_at) VALUES (?, ?, ?, '', ?, ?, 'daraja', 0, UTC_TIMESTAMP())")
            ->execute([$order['id'], $receipt, (int) $row['amount_shillings'] * 100, '0' . substr((string) $row['phone'], 3), gmdate('Y-m-d\TH:i:s\Z')]);
        // (2026-12-21) a part paid by prompt before its receipt code came: the code goes on that payment for the receipt
        $this->pdo->prepare("UPDATE store_order_payments SET reference = ? WHERE order_id = ? AND method = 'M-Pesa' AND reference = '' AND amount_cents = ? ORDER BY id LIMIT 1")
            ->execute([$receipt, $order['id'], (int) $row['amount_shillings'] * 100]);
    }

    /**
     * Safaricom's notice that a prompt ended (public address, secret key in it). Its words are not trusted: it only says
     * which prompt to ask about, and gives the receipt code. Always answered "accepted" (Safaricom does not retry).
     */
    public function payNotice(string $key, string $raw): array
    {
        $accepted = [['ResultCode' => 0, 'ResultDesc' => 'Accepted'], 200];
        if (!hash_equals($this->noticeKey(), $key)) {
            return [['ResultCode' => 1, 'ResultDesc' => 'Rejected'], 403];
        }
        $data = json_decode($raw, true);
        $cb = is_array($data) ? ($data['Body']['stkCallback'] ?? null) : null;
        if (!is_array($cb) || !is_string($cb['CheckoutRequestID'] ?? null)) {
            return $accepted;
        }
        $find = $this->pdo->prepare('SELECT * FROM store_daraja WHERE checkout_id = ?');
        $find->execute([$cb['CheckoutRequestID']]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $accepted;
        }
        if ((string) ($cb['ResultCode'] ?? '') === '0') {
            $items = [];
            foreach ((array) ($cb['CallbackMetadata']['Item'] ?? []) as $item) {
                if (is_array($item) && isset($item['Name'])) {
                    $items[(string) $item['Name']] = $item['Value'] ?? null;
                }
            }
            $receipt = strtoupper((string) ($items['MpesaReceiptNumber'] ?? ''));
            if (preg_match('/^[A-Z0-9]{8,12}$/', $receipt) === 1 && (int) ($items['Amount'] ?? -1) === (int) $row['amount_shillings']) {
                $set = $this->pdo->prepare("UPDATE store_daraja SET receipt = ? WHERE id = ? AND receipt = ''");
                $set->execute([$receipt, $row['id']]);
                // already marked paid by an earlier check: the receipt is added now (once - a repeated notice adds nothing)
                if ($set->rowCount() === 1 && $row['status'] === 'paid' && $row['order_id'] !== null && ($order = $this->orderById((int) $row['order_id'])) !== null) {
                    $this->recordPromptReceipt($order, $row, $receipt);
                    $this->event((int) $order['id'], (string) $order['status'], 'M-Pesa receipt: ' . $receipt . '.', false);
                }
            }
        }
        if ($row['status'] === 'waiting') {
            $this->settlePrompt($row);
        }
        return $accepted;
    }

    /** "Pay with M-Pesa" on the customer's order: a new PIN prompt. @return array{0: array, 1: int} */
    public function promptOrder(array $customer, array $body): array
    {
        $order = $this->orderByNumber((string) ($body['number'] ?? ''), (int) $customer['id']);
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        if (!$this->darajaReady()) {
            return self::fail('Paying with M-Pesa here is not available right now. Use the payment details on the order, or chat with us.', 503);
        }
        if (!self::validUtf8($body['phone'] ?? null)) {
            return self::fail('Enter the M-Pesa phone number to pay from, like 0712345678.');
        }
        $this->checkPrompts((int) $order['id']);
        $order = $this->orderByNumber((string) $order['number']);
        $phone = self::mpesaPhone(($body['phone'] ?? '') !== '' ? $body['phone'] : $order['delivery_phone']);
        if ($phone === null) {
            return self::fail('Enter the M-Pesa phone number to pay from, like 0712345678.');
        }
        $prompt = $this->sendPrompt($order, $phone);
        return [['success' => $prompt['ok'], 'message' => $prompt['message'], 'order' => $this->orderView($this->orderByNumber((string) $order['number']))], $prompt['ok'] ? 200 : 422];
    }

    /** Whether customers are shown the M-Pesa QR code (the owner's switch, and the settings it needs). */
    private function qrReady(): bool
    {
        return $this->setting('daraja_qr_enabled') === '1' && ($this->daraja?->qrConfigured() ?? false);
    }

    /** A token for the QR code: its own when it has its own keys, else the prompt's. */
    private function darajaQrToken(): ?string
    {
        if (!($this->daraja?->qrHasOwnKeys() ?? false)) {
            return $this->darajaToken();
        }
        $until = (int) ($this->setting('daraja_qr_token_until') ?? 0);
        $token = (string) ($this->setting('daraja_qr_token') ?? '');
        if ($token !== '' && $until > time() + 60) {
            return $token;
        }
        $fresh = $this->daraja?->newToken(true);
        if ($fresh === null) {
            return null;
        }
        $this->saveSetting('daraja_qr_token', $fresh['token']);
        $this->saveSetting('daraja_qr_token_until', (string) (time() + $fresh['expires_in']));
        return $fresh['token'];
    }

    /**
     * The QR code of a customer's own confirmed order: scanned with the M-Pesa app, it fills in the till and the amount
     * (whole shillings, rounded up like the prompt). Made once per order and amount; at most 10 new ones an hour per
     * customer and 60 an hour in all. The payment is confirmed like any till payment: by the till phone's message.
     *
     * @return array{0: array, 1: int}
     */
    public function orderQr(array $customer, array $body): array
    {
        $order = $this->orderByNumber((string) ($body['number'] ?? ''), (int) $customer['id']);
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        if (!self::payable($order, ['awaiting_payment'])) {
            return self::fail('This order is not waiting for a payment.', 409);
        }
        if (!$this->qrReady()) {
            return self::fail('The QR code is not available right now. Use the payment details on the order.', 503);
        }
        $shillings = (int) ceil(self::dueNow($order) / 100);   // (2026-12-21) paid in parts: the part due now
        $amount = $shillings * 100;
        $kept = $this->pdo->prepare('SELECT png FROM store_order_qr WHERE order_id = ? AND amount_cents = ?');
        $kept->execute([$order['id'], $amount]);
        $png = $kept->fetchColumn();
        if ($png === false) {
            $mine = $this->pdo->prepare('SELECT COUNT(*) FROM store_order_qr WHERE customer_id = ? AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
            $mine->execute([$customer['id']]);
            $all = (int) $this->pdo->query('SELECT COUNT(*) FROM store_order_qr WHERE created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)')->fetchColumn();
            if ((int) $mine->fetchColumn() >= 10 || $all >= 60) {
                return self::fail('Too many QR codes just now. Use the till number on the order, or try again in an hour.', 429);
            }
            // the reference without "NX" (11 characters: short enough for any limit Safaricom keeps)
            $png = $this->daraja?->qrCode($shillings, (string) preg_replace('/^NX/', '', (string) $order['number']), $this->darajaQrToken());
            if ($png === null) {
                return self::fail('M-Pesa could not make the QR code just now. Use the till number on the order, or try again in a minute.', 502);
            }
            $this->pdo->prepare('REPLACE INTO store_order_qr (order_id, customer_id, amount_cents, png, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())')
                ->execute([$order['id'], $customer['id'], $amount, $png]);
        }
        return [['success' => true, 'qr' => 'data:image/png;base64,' . base64_encode((string) $png), 'amount_cents' => $amount,
            'till' => $this->daraja?->till() ?? '', 'phone' => (string) $order['delivery_phone']], 200];
    }

    public const TEST_MAX_SHILLINGS = 250000;

    /**
     * (owner 2026-12-21: "I can prompt any amount apart from KSh 1") The owner's test prompt and test QR code are for KSh 1
     * unless the owner types another whole amount, up to M-Pesa's KSh 250,000 a payment. [shillings, or the refusal]
     * @return array{0: ?int, 1: string}
     */
    private static function testShillings(array $body): array
    {
        $raw = $body['amount'] ?? 1;
        if (is_string($raw)) {
            $raw = str_replace([',', ' '], '', trim($raw));
            $raw = $raw === '' ? 1 : $raw;
        }
        if (!(is_int($raw) || (is_string($raw) && preg_match('/^[0-9]{1,7}$/', $raw))) || (int) $raw < 1 || (int) $raw > self::TEST_MAX_SHILLINGS) {
            return [null, 'Type a whole amount in shillings, from 1 to ' . number_format(self::TEST_MAX_SHILLINGS) . '.'];
        }
        return [(int) $raw, ''];
    }

    /** A QR code (KSh 1 unless the owner typed another amount) for the owner to scan, to try the settings (not kept). @return array{0: array, 1: int} */
    public function adminDarajaQrTest(array $body = []): array
    {
        [$shillings, $refusal] = self::testShillings($body);
        if ($shillings === null) {
            return self::fail($refusal);
        }
        if (!($this->daraja?->qrConfigured() ?? false)) {
            return self::fail('Add the Daraja settings on the server first (config/daraja.local.php): ' . implode(', ', $this->daraja?->qrMissing() ?? []) . '.');
        }
        $last = (int) ($this->setting('daraja_qr_test_at') ?? 0);
        if (time() - $last < 20) {
            return self::fail('Wait a few seconds between tests.', 429);
        }
        $this->saveSetting('daraja_qr_test_at', (string) time());
        $token = $this->darajaQrToken();
        if ($token === null) {
            return self::fail('Safaricom did not accept the keys for the QR code (or could not be reached). Check qr_consumer_key and qr_consumer_secret (or consumer_key and consumer_secret) in config/daraja.local.php.', 502);
        }
        $png = $this->daraja?->qrCode($shillings, 'TEST', $token);
        if ($png === null) {
            return self::fail('Safaricom did not make the QR code. Check that the Dynamic QR API is on your Daraja app and that till is your till number.', 502);
        }
        return [['success' => true, 'qr' => 'data:image/png;base64,' . base64_encode($png), 'till' => $this->daraja?->till() ?? '', 'amount' => $shillings], 200];
    }

    /** The owner's Daraja status: which settings are missing (names only), the switch, the till. */
    private function darajaStatus(): array
    {
        return ['configured' => $this->daraja?->configured() ?? false, 'missing' => $this->daraja?->missing() ?? ['consumer_key', 'consumer_secret', 'shortcode', 'till', 'passkey'],
            'enabled' => $this->setting('daraja_enabled') === '1', 'till' => $this->daraja?->till() ?? '',
            'qr_configured' => $this->daraja?->qrConfigured() ?? false, 'qr_missing' => $this->daraja?->qrMissing() ?? [],
            'qr_enabled' => $this->setting('daraja_qr_enabled') === '1'];
    }

    /** @return array{0: array, 1: int} */
    public function adminSaveDaraja(array $body): array
    {
        if (!is_bool($body['enabled'] ?? null) || (array_key_exists('qr_enabled', $body) && !is_bool($body['qr_enabled']))) {
            return self::fail('Choose on or off.');
        }
        if ($body['enabled'] && !($this->daraja?->configured() ?? false)) {
            return self::fail('Add the Daraja settings on the server first (config/daraja.local.php): ' . implode(', ', $this->daraja?->missing() ?? []) . '.');
        }
        if (($body['qr_enabled'] ?? false) && !($this->daraja?->qrConfigured() ?? false)) {
            return self::fail('Add the QR code settings on the server first (config/daraja.local.php): ' . implode(', ', $this->daraja?->qrMissing() ?? []) . '.');
        }
        $this->saveSetting('daraja_enabled', $body['enabled'] ? '1' : '0');
        if (array_key_exists('qr_enabled', $body)) {
            $this->saveSetting('daraja_qr_enabled', $body['qr_enabled'] ? '1' : '0');
        }
        return [['success' => true, 'daraja' => $this->darajaStatus()], 200];
    }

    /** A prompt (KSh 1 unless the owner typed another amount) to a phone the owner types, to try the keys. @return array{0: array, 1: int} */
    public function adminDarajaTest(array $body): array
    {
        [$shillings, $refusal] = self::testShillings($body);
        if ($shillings === null) {
            return self::fail($refusal);
        }
        if (!($this->daraja?->configured() ?? false)) {
            return self::fail('Add the Daraja settings on the server first (config/daraja.local.php).');
        }
        $phone = self::mpesaPhone($body['phone'] ?? '');
        if ($phone === null) {
            return self::fail('Enter your M-Pesa phone number, like 0712345678.');
        }
        $last = (int) ($this->setting('daraja_test_at') ?? 0);
        if (time() - $last < 30) {
            return self::fail('Wait half a minute between tests.', 429);
        }
        $this->saveSetting('daraja_test_at', (string) time());
        $token = $this->darajaToken();
        if ($token === null) {
            return self::fail('Safaricom did not accept the consumer key and secret (or could not be reached). Check them in config/daraja.local.php.', 502);
        }
        // KSh 1 is the owner's own test; another amount may be a real payment, so the phone shows "NEXAPOS", not "test"
        $answer = $shillings === 1 ? $this->daraja->prompt($phone, 1, 'NEXAPOSTEST', 'Test', $this->noticeUrl(), $token)
            : $this->daraja->prompt($phone, $shillings, 'NEXAPOS', 'Payment', $this->noticeUrl(), $token);
        if (!$answer['ok']) {
            return self::fail('Safaricom refused the prompt: ' . mb_substr($answer['message'], 0, 200) . ' Check the shortcode, till number and passkey.', 502);
        }
        $this->pdo->prepare("INSERT INTO store_daraja (order_id, checkout_id, merchant_id, phone, amount_shillings, status, created_at, updated_at) VALUES (NULL, ?, ?, ?, ?, 'waiting', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$answer['checkout_id'], substr($answer['merchant_id'], 0, 80), $phone, $shillings]);
        return [['success' => true, 'checkout_id' => $answer['checkout_id'], 'message' => 'A ' . self::money($shillings * 100) . ' prompt was sent to ' . self::maskedPhone($phone) . '. Enter the PIN on that phone, then press Check the test.'], 200];
    }

    /** @return array{0: array, 1: int} */
    public function adminDarajaTestCheck(array $body): array
    {
        $find = $this->pdo->prepare('SELECT * FROM store_daraja WHERE checkout_id = ? AND order_id IS NULL');
        $find->execute([(string) ($body['checkout_id'] ?? '')]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return self::fail('That test was not found.', 404);
        }
        if ($row['status'] === 'waiting') {
            $this->settlePrompt($row);
            $find->execute([(string) $body['checkout_id']]);
            $row = $find->fetch(PDO::FETCH_ASSOC);
        }
        $words = match ((string) $row['status']) {
            'paid' => 'It works: Safaricom confirmed the ' . self::money((int) $row['amount_shillings'] * 100) . ' payment' . ($row['receipt'] !== '' ? ' (' . $row['receipt'] . ')' : '') . '. You can switch the prompt on for customers.',
            'waiting' => 'Still waiting for the PIN on your phone. Press Check the test again in a few seconds.',
            default => 'Not paid: ' . ($row['result_desc'] !== '' ? $row['result_desc'] : 'the prompt was cancelled or timed out') . '.',
        };
        return [['success' => true, 'status' => (string) $row['status'], 'message' => $words], 200];
    }

    /** The number of a sale recorded by hand that is the same as this one (same buyer, day, total and items), or null. */
    private function sameRecordedSale(string $email, string $name, string $phone, string $at, int $total, array $lines): ?string
    {
        if ($email !== '') {
            $find = $this->pdo->prepare("SELECT o.id, o.number FROM store_orders o JOIN store_customers c ON c.id = o.customer_id
                WHERE c.email = ? AND o.payment_method = 'manual' AND o.created_at = ? AND o.total_cents = ?");
            $find->execute([$email, $at, $total]);
        } else {
            $find = $this->pdo->prepare("SELECT o.id, o.number FROM store_orders o
                WHERE o.customer_id IS NULL AND o.payment_method = 'manual' AND o.created_at = ? AND o.total_cents = ? AND o.delivery_phone = ? AND o.delivery_name = ?");
            $find->execute([$at, $total, $phone, $name !== '' ? $name : 'Buyer']);
        }
        $want = array_map(static fn (array $l): string => $l['product_id'] . '|' . $l['name'] . '|' . $l['unit'] . '|' . $l['qty'], $lines);
        sort($want);
        $items = $this->pdo->prepare('SELECT product_id, name, unit_price_cents, quantity FROM store_order_items WHERE order_id = ?');
        foreach ($find->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $items->execute([$o['id']]);
            $have = array_map(static fn (array $i): string => $i['product_id'] . '|' . $i['name'] . '|' . $i['unit_price_cents'] . '|' . $i['quantity'], $items->fetchAll(PDO::FETCH_ASSOC));
            sort($have);
            if ($have === $want) {
                return (string) $o['number'];
            }
        }
        return null;
    }

    /**
     * (owner 2026-12-21) Delete a sale the owner recorded by hand (a copy made by mistake): the order, its items, their photos
     * and its updates. Only sales recorded by hand, and never one with a payment of any kind on it. Reviews stay (they belong
     * to the buyer and the product). @return array{0: array, 1: int}
     */
    public function adminDeleteRecordedSale(array $body): array
    {
        $order = $this->orderByNumber((string) ($body['number'] ?? ''));
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        if ((string) $order['payment_method'] !== 'manual') {
            return self::fail('Only sales you recorded by hand can be deleted. Cancel an online order instead.');
        }
        $id = (int) $order['id'];
        // (owner 2026-12-29) a payment the owner recorded on the sale (what was paid at the sale, cash later) does not
        // keep it: it goes with the sale; money that came through the shop does
        foreach (['store_payments', 'store_mpesa', 'store_daraja', 'store_order_payments', 'store_coupons'] as $table) {
            $has = $this->pdo->prepare("SELECT COUNT(*) FROM $table WHERE order_id = ?" . ($table === 'store_order_payments' ? ' AND by_owner = 0' : ''));
            $has->execute([$id]);
            if ((int) $has->fetchColumn() > 0) {
                return self::fail('This sale has a payment or a coupon on it, so it is kept. Cancel it instead.');
            }
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE i FROM store_images i JOIN store_order_items t ON t.id = i.order_item_id WHERE t.order_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM store_order_items WHERE order_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM store_order_events WHERE order_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM store_mpesa_tries WHERE order_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM store_order_qr WHERE order_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM store_order_payments WHERE order_id = ? AND by_owner = 1')->execute([$id]);
            $this->pdo->prepare("DELETE FROM store_orders WHERE id = ? AND payment_method = 'manual'")->execute([$id]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return [['success' => true, 'deleted' => (string) $order['number']], 200];
    }

    /** (owner 2026-12-21) Send the review email for a delivered order again (instead of recording the sale twice). @return array{0: array, 1: int} */
    public function adminResendReview(array $body): array
    {
        $order = $this->orderByNumber((string) ($body['number'] ?? ''));
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        if ((string) $order['status'] !== 'delivered') {
            return self::fail('The review email is for delivered orders.');
        }
        if ($order['customer_id'] === null) {
            return self::fail("This sale has no buyer's email yet: attach it to their account first.");
        }
        $sent = $order['review_mail_at'] ?? null;
        if ($sent !== null && strtotime((string) $sent . ' UTC') > time() - 600) {
            return self::fail('The review email was sent less than 10 minutes ago. Give the buyer a moment to see it.', 429);
        }
        $c = $this->pdo->prepare('SELECT email, name FROM store_customers WHERE id = ?');
        $c->execute([$order['customer_id']]);
        $customer = $c->fetch(PDO::FETCH_ASSOC);
        if (!$customer) {
            return self::fail("This sale has no buyer's email yet: attach it to their account first.");
        }
        $day = substr((string) (($order['paid_at'] ?? null) ?: $order['created_at']), 0, 10);
        $ok = $this->sendReviewMail((string) $order['payment_method'] === 'manual' ? 'past' : 'delivered', (string) $customer['email'],
            self::buyerName((string) $order['delivery_name'], (string) $customer['name']), [(int) $order['id']],
            preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? self::day($day) : 'recently', (string) $order['number'], '', (int) $order['customer_id']);
        if (!$ok) {
            return self::fail('Nothing to ask: the buyer has already reviewed everything in this order.');
        }
        return [['success' => true, 'order' => $this->orderView($this->orderByNumber((string) $order['number']), true),
            'message' => 'The review email was sent again to ' . $customer['email'] . '.'], 200];
    }

    // ---- the review email (owner 2026-12-21: "too plain fix that and if the email was already sent resend it") ---------
    /**
     * The new-look review email (ReviewMail) to [$email] for [$orderIds] (one customer's): the items they can review and have
     * not reviewed in their own words yet, each once, with the product's photo. Nothing is sent when no such item is left.
     * The orders are marked with the time it went out. @return bool whether it was sent
     */
    private function sendReviewMail(string $kind, string $email, string $name, array $orderIds, string $day, string $orderNumber, string $note, ?int $customerId): bool
    {
        if ($orderIds === [] || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $in = implode(',', array_fill(0, count($orderIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT i.name, i.product_id FROM store_order_items i JOIN store_products p ON p.id = i.product_id AND p.deleted_at IS NULL
             WHERE i.order_id IN ($in)" . ($customerId !== null
                ? ' AND NOT EXISTS (SELECT 1 FROM store_reviews r WHERE r.product_id = i.product_id AND r.customer_id = ? AND r.auto = 0)' : '')
            . ' ORDER BY i.order_id, i.id'
        );
        $stmt->execute($customerId !== null ? array_merge(array_values($orderIds), [$customerId]) : array_values($orderIds));
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[(int) $r['product_id']] ??= (string) $r['name'];
        }
        if ($rows === []) {
            return false;
        }
        $images = $this->imagesFor(array_keys($rows));
        $base = (string) ($this->config['public_base_url'] ?? 'https://license.nexapos.cc/index.php');
        $items = [];
        foreach ($rows as $productId => $itemName) {
            $first = $images[$productId][0] ?? null;
            $items[] = ['name' => $itemName, 'image_url' => $first === null ? null : $base . '?action=store_image&id=' . $first . '&s=t'];
        }
        $mail = ReviewMail::build(['kind' => $kind, 'first_name' => $name !== '' ? explode(' ', trim($name))[0] : '', 'items' => $items,
            'day' => $day, 'order_number' => $orderNumber, 'note' => $note, 'site' => $this->siteBase()]);
        $this->mail($email, $mail['subject'], $mail['text'], $mail['html']);
        $this->pdo->prepare("UPDATE store_orders SET review_mail_at = UTC_TIMESTAMP() WHERE id IN ($in)")->execute(array_values($orderIds));
        return true;
    }

    /** An order the owner just marked delivered: the new-look email asking for a review. False = not sent (no email, nothing to review). */
    private function deliveredReviewMail(array $order, string $note): bool
    {
        $c = $this->pdo->prepare('SELECT email, name FROM store_customers WHERE id = ?');
        $c->execute([$order['customer_id']]);
        $customer = $c->fetch(PDO::FETCH_ASSOC);
        if (!$customer) {
            return false;
        }
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
        return $this->sendReviewMail('delivered', (string) $customer['email'], self::buyerName((string) $order['delivery_name'], (string) $customer['name']),
            [(int) $order['id']], self::day($today), (string) $order['number'], $note, (int) $order['customer_id']);
    }

    /** The name to greet: the order's name, unless it is only the email or "Buyer" (a sale recorded with no name). */
    private static function buyerName(string $deliveryName, string $accountName): string
    {
        $name = trim($deliveryName);
        return $name === '' || $name === 'Buyer' || str_contains($name, '@') ? trim($accountName) : $name;
    }

    /**
     * (owner 2026-12-21: "if the email was already sent resend it", "automatically once") The sales the owner recorded as
     * already delivered with the buyer's email before the new-look email came (the ones that got the old plain review
     * email) get the new one once: one email per buyer, only the items they have not reviewed in their own words. Sales
     * recorded after it are never resent (review_resend_upto is the last order id from before). Runs when the owner opens
     * the orders (up to 5 buyers) and with the hourly automatic ratings (up to 3), so no page waits long for the emails,
     * until none is left; each order is claimed before its email goes, so two pages at once cannot send it twice.
     * @return int emails sent
     */
    public function resendReviewMails(int $limit = 5): int
    {
        if ($this->setting('review_resend_done') === '1') {
            return 0;
        }
        $upto = (int) ($this->setting('review_resend_upto') ?? 0);
        // recorded already delivered = its first update is "delivered" (sales recorded on the way got no review email)
        $due = $this->pdo->prepare(
            "SELECT o.id, o.number, o.customer_id, o.paid_at, o.delivery_name, c.email, c.name FROM store_orders o JOIN store_customers c ON c.id = o.customer_id
             WHERE o.id <= ? AND o.payment_method = 'manual' AND o.status = 'delivered' AND o.review_mail_at IS NULL AND c.email <> ''
               AND (SELECT e.status FROM store_order_events e WHERE e.order_id = o.id ORDER BY e.id LIMIT 1) = 'delivered'
             ORDER BY o.customer_id, o.id"
        );
        $due->execute([$upto]);
        $byCustomer = [];
        foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $byCustomer[(int) $o['customer_id']][] = $o;
        }
        if ($byCustomer === []) {
            $this->saveSetting('review_resend_done', '1');
            return 0;
        }
        $claim = $this->pdo->prepare('UPDATE store_orders SET review_mail_at = UTC_TIMESTAMP() WHERE id = ? AND review_mail_at IS NULL');
        $sent = 0;
        foreach (array_slice($byCustomer, 0, max(1, $limit), true) as $customerId => $orders) {
            $mine = [];
            foreach ($orders as $o) {
                $claim->execute([$o['id']]);
                if ($claim->rowCount() === 1) {
                    $mine[] = $o;
                }
            }
            if ($mine === []) {
                continue;
            }
            $last = end($mine);
            $day = substr((string) ($last['paid_at'] ?? ''), 0, 10);
            $name = self::buyerName((string) $last['delivery_name'], (string) $last['name']);
            if ($this->sendReviewMail('past', (string) $last['email'], $name, array_map(static fn (array $o): int => (int) $o['id'], $mine),
                preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? self::day($day) : 'some time ago', (string) $last['number'], '', $customerId)) {
                $sent++;
            }
        }
        return $sent;
    }

    // ---- automatic ratings ------------------------------------------------------------------------------------------------
    public const AUTO_REVIEW_DAYS = 5;
    public const AUTO_REVIEW_WORDS = 'Automatic rating: no problem reported within 5 days of delivery';

    /**
     * An item delivered 5 days ago or more that its customer has not reviewed gets an automatic 5-star rating, marked as
     * automatic wherever it shows (never passed off as the customer's words). Each item is considered once: a customer who
     * deletes it does not get it again; a customer who reviews replaces it. Shop pages run this at most once an hour.
     * (owner 2026-12-28) Sales the owner recorded too: their 5 days start no earlier than review_clock_at (when the sale
     * was recorded or moved to the buyer's account), since a sale delivered long ago is recorded with that old day.
     */
    public function autoReviews(bool $force = false): int
    {
        $last = (int) ($this->setting('auto_reviews_at') ?? 0);
        if (!$force && time() - $last < 3600) {
            return 0;
        }
        $this->saveSetting('auto_reviews_at', (string) time());
        $this->resendReviewMails(3);
        $due = $this->pdo->query(
            "SELECT i.id, i.product_id, o.customer_id FROM store_order_items i JOIN store_orders o ON o.id = i.order_id
             WHERE o.status = 'delivered' AND i.auto_review_done = 0 AND i.product_id IS NOT NULL AND o.customer_id IS NOT NULL
               AND (SELECT MAX(e.created_at) FROM store_order_events e WHERE e.order_id = o.id AND e.status = 'delivered') < DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . self::AUTO_REVIEW_DAYS . " DAY)
               AND (i.review_clock_at IS NULL OR i.review_clock_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . self::AUTO_REVIEW_DAYS . " DAY))
             LIMIT 500"
        )->fetchAll(PDO::FETCH_ASSOC);
        $made = 0;
        $add = $this->pdo->prepare(
            "INSERT IGNORE INTO store_reviews (product_id, customer_id, rating, auto, body, created_at, updated_at)
             SELECT p.id, ?, 5, 1, '', UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM store_products p WHERE p.id = ? AND p.deleted_at IS NULL"
        );
        $done = $this->pdo->prepare('UPDATE store_order_items SET auto_review_done = 1 WHERE id = ?');
        foreach ($due as $item) {
            $add->execute([$item['customer_id'], $item['product_id']]);
            $made += $add->rowCount();
            $done->execute([$item['id']]);
        }
        return $made;
    }

    /** @return array<int, list<int>> review id => photo ids in order */
    private function reviewImages(array $reviewIds): array
    {
        if ($reviewIds === []) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT id, review_id FROM store_images WHERE review_id IN (' . implode(',', array_fill(0, count($reviewIds), '?')) . ') ORDER BY position, id');
        $stmt->execute(array_values($reviewIds));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['review_id']][] = (int) $row['id'];
        }
        return $out;
    }

    /** @return array{0: array, 1: int} */
    public function deleteMyReview(array $customer, array $body): array
    {
        $productId = $body['product_id'] ?? null;
        if (!is_int($productId)) {
            return self::fail('Which review?');
        }
        $this->pdo->prepare('DELETE i FROM store_images i JOIN store_reviews r ON r.id = i.review_id WHERE r.product_id = ? AND r.customer_id = ?')->execute([$productId, $customer['id']]);
        $this->pdo->prepare('DELETE FROM store_reviews WHERE product_id = ? AND customer_id = ?')->execute([$productId, $customer['id']]);
        return [['success' => true], 200];
    }

    // ---- the owner's admin page -----------------------------------------------------------------------------------------------
    /** @return array{0: array, 1: int} */
    public function adminOverview(): array
    {
        $this->matchMpesa();
        $counts = [];
        foreach ($this->pdo->query('SELECT status, COUNT(*) AS n FROM store_orders GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $counts[$r['status']] = (int) $r['n'];
        }
        // (2026-12-21) an order paid in parts counts what is paid of it (by the day each part came)
        $paid = $this->pdo->query("SELECT COALESCE(SUM(CASE WHEN parts IS NULL THEN total_cents ELSE LEAST(paid_cents, total_cents) END), 0) FROM store_orders
                                   WHERE (parts IS NULL AND status IN ('" . implode("','", self::PAID_STATUSES) . "')) OR (parts IS NOT NULL AND status <> 'cancelled')")->fetchColumn();
        $month = (int) $this->pdo->query("SELECT COALESCE(SUM(total_cents), 0) FROM store_orders WHERE parts IS NULL AND status IN ('" . implode("','", self::PAID_STATUSES) . "') AND paid_at >= DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-01')")->fetchColumn()
            + (int) $this->pdo->query("SELECT COALESCE(SUM(p.amount_cents), 0) FROM store_order_payments p JOIN store_orders o ON o.id = p.order_id
                                       WHERE o.parts IS NOT NULL AND o.status <> 'cancelled' AND p.created_at >= DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-01')")->fetchColumn();
        return [['success' => true, 'statuses' => self::STATUSES, 'status_words' => self::STATUS_WORDS, 'counts' => $counts,
            'paid_total_cents' => (int) $paid, 'paid_this_month_cents' => (int) $month,
            'products' => (int) $this->pdo->query('SELECT COUNT(*) FROM store_products WHERE deleted_at IS NULL')->fetchColumn(),
            'customers' => (int) $this->pdo->query('SELECT COUNT(*) FROM store_customers')->fetchColumn(),
            'reviews' => (int) $this->pdo->query('SELECT COUNT(*) FROM store_reviews')->fetchColumn(),
            'paystack' => $this->paystackOffered(), 'paystack_ready' => $this->paystack?->enabled() ?? false], 200];
    }

    /** @return array{0: array, 1: int} */
    public function adminOrders(array $query): array
    {
        $this->matchMpesa();
        $this->sweepPrompts();
        $this->resendReviewMails(5);
        $where = [];
        $args = [];
        $status = (string) ($query['status'] ?? '');
        if ($status === 'open') {
            $where[] = "o.status NOT IN ('delivered', 'cancelled')";
        } elseif ($status === 'balance') {
            // (owner 2026-12-29) orders with something left to pay (paid in parts, or a recorded sale with a balance)
            $where[] = "o.parts IS NOT NULL AND o.paid_cents < o.total_cents AND o.status <> 'cancelled'";
        } elseif ($status === 'manual') {
            // (owner 2026-12-21) the sales recorded by hand (outside the shop): they are saved delivered, so "open" never shows them
            $where[] = "o.payment_method = 'manual'";
        } elseif (in_array($status, self::STATUSES, true)) {
            $where[] = 'o.status = ?';
            $args[] = $status;
        }
        // (owner 2026-12-21) one customer's orders (the customer's page in the admin)
        $customer = $query['customer'] ?? null;
        if (is_string($customer) && preg_match('/^[1-9][0-9]{0,9}$/', $customer)) {
            $where[] = 'o.customer_id = ?';
            $args[] = (int) $customer;
        }
        $q = self::line($query['q'] ?? '', 100);
        if ($q !== '') {
            // (owner 2026-12-21 "add search") also the items bought ("iPhone 12") and the customer's name on the account
            $where[] = '(o.number LIKE ? OR c.email LIKE ? OR c.name LIKE ? OR o.delivery_name LIKE ? OR o.delivery_phone LIKE ?
                OR EXISTS (SELECT 1 FROM store_order_items si WHERE si.order_id = o.id AND si.name LIKE ?))';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($args, $like, $like, $like, $like, $like, $like);
        }
        $stmt = $this->pdo->prepare('SELECT o.* FROM store_orders o LEFT JOIN store_customers c ON c.id = o.customer_id' . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY o.id DESC LIMIT 200');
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
        foreach (['note', 'payment_details', 'status_label'] as $field) {
            if (!self::validUtf8($body[$field] ?? null)) {
                return self::fail('Some of the text could not be read. Type it again.');
            }
        }
        $note = self::text($body['note'] ?? '', 1000);
        // the owner's own words for the status: kept while the status stays, back to the standard words when it changes
        $currentLabel = ($order['status_label'] ?? null) === null ? null : (string) $order['status_label'];
        if (array_key_exists('status_label', $body) && $body['status_label'] !== null) {
            $label = self::line($body['status_label'], 60);
            $label = $label === '' ? null : $label;
        } else {
            $label = $status === $order['status'] ? $currentLabel : null;
        }
        // (2026-12-21) the last-mile delivery fee, set (or changed) by the owner before the customer pays
        $fee = null;
        if (array_key_exists('delivery_fee_cents', $body) && $body['delivery_fee_cents'] !== null) {
            $fee = $body['delivery_fee_cents'];
            if (!is_int($fee) || $fee < 0 || $fee > self::MAX_DELIVERY_FEE_CENTS) {
                return self::fail('Write the delivery fee in shillings, from 0 to 100,000.');
            }
            $feeLater = self::feeAfterPaying($order);
            if (!in_array($order['status'], ['requested', 'awaiting_payment'], true) && !$feeLater) {
                return self::fail(($order['delivery_fee_cents'] ?? null) !== null && in_array($order['status'], self::PAID_STATUSES, true)
                    ? 'The delivery fee of this order is set already (' . self::money((int) $order['delivery_fee_cents']) . ').'
                    : 'The delivery fee can only be set before the customer pays.');
            }
            if ($fee === (($order['delivery_fee_cents'] ?? null) === null ? null : (int) $order['delivery_fee_cents'])) {
                $fee = null;   // unchanged
            }
        }
        $feePending = ($order['delivery_region'] ?? null) !== null && ($order['delivery_fee_cents'] ?? null) === null;
        // (owner 2026-12-21) an order the customer chose to pay now (fee still to confirm) can be marked paid by the owner: the
        // fee is invoiced afterwards
        $payNowOrder = $feePending && $order['payment_method'] !== 'request' && $order['status'] === 'pending_payment' && in_array($status, self::PAID_STATUSES, true);
        if ($feePending && $fee === null && !in_array($status, ['requested', 'cancelled'], true) && !$payNowOrder) {
            return self::fail('Enter the last-mile delivery fee' . ($order['delivery_region'] !== self::OTHER_REGION ? ' to ' . $order['delivery_region'] : '') . ' first: '
                . (self::feeAfterPaying($order) ? 'the customer paid for the items and gets an invoice for the delivery.' : 'the customer pays it with the order.'));
        }
        if ($fee !== null && self::feeAfterPaying($order) && $status === 'cancelled') {
            return self::fail('Set the delivery fee or cancel the order, not both at once.');
        }
        // (owner 2026-12-21) paying in parts: a list of amounts (cents) adding up to the total; [] = in one go again
        $newParts = null;
        if (array_key_exists('parts', $body) && $body['parts'] !== null && self::byInvoice($order)) {
            return self::fail('The balance of this sale is paid by invoice: use "Send an invoice" or "Record a payment" on the order.');
        }
        if (array_key_exists('parts', $body) && $body['parts'] !== null) {
            $list = $body['parts'];
            if (!is_array($list) || !self::isList($list)) {
                return self::fail('The parts could not be read. Enter them again.');
            }
            $totalAfter = $fee !== null ? (int) $this->itemsSum((int) $order['id']) + $fee - (int) ($order['discount_cents'] ?? 0) : (int) $order['total_cents'];
            if ($list === []) {
                if (self::partsOf($order) !== null && self::paidSoFar($order) > 0) {
                    return self::fail('Part of this order is paid already: keep the parts (you can change the amounts still to pay).');
                }
                $newParts = self::partsOf($order) === null ? null : [];
            } else {
                if (count($list) < 2 || count($list) > self::MAX_PARTS) {
                    return self::fail('Split the payment into 2 to ' . self::MAX_PARTS . ' parts.');
                }
                foreach ($list as $part) {
                    if (!is_int($part) || $part < 100 || $part % 100 !== 0) {
                        return self::fail('Write each part in whole shillings, at least KSh 1.');
                    }
                }
                if (array_sum($list) !== $totalAfter) {
                    return self::fail('The parts add up to ' . self::money(array_sum($list)) . ' but the order is ' . self::money($totalAfter) . '. Make them add up to the total.');
                }
                if (in_array($status, ['pending_payment', 'requested', 'cancelled'], true)) {
                    return self::fail('Choose "' . self::STATUS_WORDS['awaiting_payment'] . '" to send the customer the parts to pay.');
                }
                $newParts = $list === self::partsOf($order) ? null : $list;
            }
        } elseif ($fee !== null && self::partsOf($order) !== null) {
            return self::fail('The total changes with the delivery fee: set the parts again so they add up to it.');
        }
        $details = array_key_exists('payment_details', $body) && $body['payment_details'] !== null ? self::text($body['payment_details'], 2000) : null;
        if ($status === 'awaiting_payment' && ($details ?? (string) $order['payment_details']) === '') {
            return self::fail('Write the payment details the customer should use (for example the Paybill or Till number and the amount).');
        }
        // the estimated delivery day: 'YYYY-MM-DD', or '' to take it away
        $eta = null;
        if (array_key_exists('eta', $body) && $body['eta'] !== null) {
            $eta = (string) $body['eta'];
            if ($eta !== '') {
                $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $eta, new \DateTimeZone('UTC'));
                if ($day === false || $day->format('Y-m-d') !== $eta || $day->getTimestamp() < time() - 2 * 86400 || $day->getTimestamp() > time() + 366 * 86400) {
                    return self::fail('Choose a delivery date from today to a year ahead.');
                }
            }
            if ($eta === (string) ($order['eta_date'] ?? '')) {
                $eta = null; // unchanged
            }
        }
        if ($details !== null) {
            $this->pdo->prepare('UPDATE store_orders SET payment_details = ? WHERE id = ?')->execute([$details === '' ? null : $details, $order['id']]);
        }
        $invoice = false;
        if ($fee !== null && self::feeAfterPaying($order)) {
            // (owner 2026-12-21) the items are paid; the delivery fee is invoiced: the order becomes 2 parts (what was paid, then
            // the fee), the first payment is recorded for the receipt, and the customer pays the fee like any part
            $paidBefore = (int) $order['total_cents'];
            $info = $this->receiptInfo($order);
            $newTotal = $paidBefore + $fee;
            if ($fee > 0) {
                $this->pdo->beginTransaction();
                try {
                    $this->pdo->prepare('INSERT INTO store_order_payments (order_id, amount_cents, method, reference, created_at) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$order['id'], $paidBefore, mb_substr((string) ($info['method'] ?? 'Payment confirmed by NexaPOS'), 0, 40),
                            mb_substr((string) ($info['reference'] ?? ''), 0, 60), (string) ($order['paid_at'] ?? gmdate('Y-m-d H:i:s'))]);
                    $this->pdo->prepare('UPDATE store_orders SET delivery_fee_cents = ?, total_cents = ?, parts = ?, paid_cents = ? WHERE id = ?')
                        ->execute([$fee, $newTotal, json_encode([$paidBefore, $fee]), $paidBefore, $order['id']]);
                    $this->pdo->commit();
                } catch (\Throwable $e) {
                    $this->pdo->rollBack();
                    throw $e;
                }
            } else {
                $this->pdo->prepare('UPDATE store_orders SET delivery_fee_cents = 0 WHERE id = ?')->execute([$order['id']]);
            }
            $where = ($order['delivery_region'] ?? null) !== null && $order['delivery_region'] !== self::OTHER_REGION ? ' to ' . $order['delivery_region'] : '';
            $feeWords = $fee > 0
                ? 'Last-mile delivery' . $where . ': ' . self::money($fee) . '. The items are paid (' . self::money($paidBefore) . '); the delivery fee is invoiced: ' . self::money($fee) . ' to pay.'
                : 'Last-mile delivery' . $where . ': free. Nothing more to pay.';
            $note = $note === '' ? $feeWords : $note . "\n" . $feeWords;
            $order = $this->orderByNumber((string) $order['number']);
            $invoice = $fee > 0;
            $fee = null;   // done here
        }
        if ($fee !== null) {
            $newTotal = $this->itemsSum((int) $order['id']) + $fee - (int) ($order['discount_cents'] ?? 0);
            $this->pdo->prepare('UPDATE store_orders SET delivery_fee_cents = ?, total_cents = ? WHERE id = ?')->execute([$fee, $newTotal, $order['id']]);
            $feeWords = 'Last-mile delivery' . (($order['delivery_region'] ?? null) !== null && $order['delivery_region'] !== self::OTHER_REGION ? ' to ' . $order['delivery_region'] : '') . ': ' . self::money($fee) . '. Total to pay: ' . self::money($newTotal) . '.';
            $note = $note === '' ? $feeWords : $note . "\n" . $feeWords;
            $order = $this->orderByNumber((string) $order['number']);
        }
        if ($newParts !== null) {
            $this->pdo->prepare('UPDATE store_orders SET parts = ? WHERE id = ?')->execute([$newParts === [] ? null : json_encode($newParts), $order['id']]);
            $partsNote = $newParts === [] ? 'The order is paid in one go: ' . self::money((int) $order['total_cents']) . '.' : self::partsWords($newParts);
            if ($newParts !== [] && self::paidSoFar($order) > 0) {
                $partsNote .= ' Paid so far: ' . self::money(self::paidSoFar($order)) . '.';
            }
            $note = $note === '' ? $partsNote : $note . "\n" . $partsNote;
            $order = $this->orderByNumber((string) $order['number']);
        }
        if ($eta !== null) {
            $this->pdo->prepare('UPDATE store_orders SET eta_date = ? WHERE id = ?')->execute([$eta === '' ? null : $eta, $order['id']]);
            $etaWords = $eta === '' ? 'The estimated delivery date was removed.' : 'Estimated delivery: ' . self::day($eta) . '.';
            $note = $note === '' ? $etaWords : $note . "\n" . $etaWords;
        }
        $changed = $status !== $order['status'] || $label !== $currentLabel;
        if (!$changed && $note === '' && $details === null) {
            return [['success' => true, 'order' => $this->orderView($order, true), 'warnings' => []], 200];
        }
        $wasPaid = in_array($order['status'], self::PAID_STATUSES, true);
        // (2026-12-21) paid in parts: "Paid" from the owner = the rest arrived (checked by the owner); the receipt lists it
        $split = self::partsOf($order) !== null;
        $ownerPaidRest = $split && $status === 'paid' && $order['status'] !== 'paid' && self::balanceOf($order) > 0;
        if ($ownerPaidRest) {
            $rest = self::balanceOf($order);
            $this->pdo->prepare("INSERT INTO store_order_payments (order_id, amount_cents, method, reference, created_at) VALUES (?, ?, 'Confirmed by NexaPOS', '', UTC_TIMESTAMP())")->execute([$order['id'], $rest]);
            $this->pdo->prepare('UPDATE store_orders SET paid_cents = paid_cents + ? WHERE id = ?')->execute([$rest, $order['id']]);
            $note = trim($note . "\n" . 'The rest (' . self::money($rest) . ') was marked paid by the owner. Fully paid.');
            $order = $this->orderByNumber((string) $order['number']);
        }
        $warnings = $this->moveTo($order, $status, $note, true, $label);
        $order = $this->orderByNumber((string) $order['number']);
        if ($split && self::balanceOf($order) > 0 && in_array($status, ['processing', 'shipped', 'delivered'], true)) {
            $warnings[] = self::money(self::balanceOf($order)) . ' is still to be paid on this order.';
        }
        $words = $label ?? (self::STATUS_WORDS[$status] ?? $status);
        if (($body['notify'] ?? true) !== false && ($split ? $ownerPaidRest : !$wasPaid && in_array($status, self::PAID_STATUSES, true))) {
            // the owner marked it paid (a payment they checked themselves): the customer gets the receipt
            $c = $this->pdo->prepare('SELECT email FROM store_customers WHERE id = ?');
            $c->execute([$order['customer_id']]);
            $this->sendReceipt((int) $order['id'], (string) $c->fetchColumn(), $note);
        } elseif (($body['notify'] ?? true) !== false && $invoice && $order['customer_id'] !== null) {
            // (owner 2026-12-21) the invoice for the delivery fee of an order whose items are paid
            $this->sendDeliveryInvoice($order, $note);
        } elseif (($body['notify'] ?? true) !== false && $status === 'delivered' && $order['customer_id'] !== null
            && !($split && self::balanceOf($order) > 0 && !self::byInvoice($order))
            && $this->deliveredReviewMail($order, trim($note . (self::byInvoice($order) && self::balanceOf($order) > 0 ? "\n" . $this->invoiceWords($order) : '')))) {
            // (owner 2026-12-29) a sale with an invoiced balance: delivered is delivered (the review email says what is left)
            // (2026-12-21) delivered: the new-look email that also asks for a review (sent by deliveredReviewMail)
        } elseif (($body['notify'] ?? true) !== false) {
            $c = $this->pdo->prepare('SELECT email FROM store_customers WHERE id = ?');
            $c->execute([$order['customer_id']]);
            $text = 'Your order ' . $order['number'] . ' (' . self::money((int) $order['total_cents']) . "):\n\n" . $words . ($note !== '' ? "\n\n" . $note : '');
            if (self::byInvoice($order) && self::balanceOf($order) > 0 && $status !== 'cancelled') {
                $text .= "\n\n" . $this->invoiceWords($order);
            } elseif ($split && self::balanceOf($order) > 0 && !in_array($status, ['cancelled', 'requested'], true)) {
                $text .= "\n\nPay now: " . self::money(self::dueNow($order)) . ' (part ' . self::partNumber($order) . ' of ' . count(self::partsOf($order)) . '). Left to pay in all: ' . self::money(self::balanceOf($order)) . '.';
            }
            if (($status === 'awaiting_payment' || ($split && self::balanceOf($order) > 0 && $status !== 'cancelled')) && (string) $order['payment_details'] !== '') {
                $text .= "\n\nHow to pay:\n" . $order['payment_details'];
            }
            if (($order['eta_date'] ?? null) !== null && $status !== 'delivered' && $status !== 'cancelled' && $eta === null) {
                $text .= "\n\nEstimated delivery: " . self::day((string) $order['eta_date']);
            }
            $text .= "\n\nFollow your order on " . $this->siteBase() . '/account/';
            $this->mail((string) $c->fetchColumn(), 'NexaPOS order ' . $order['number'] . ': ' . $words, $text);
        }
        return [['success' => true, 'order' => $this->orderView($order, true), 'warnings' => $warnings], 200];
    }

    private function itemsSum(int $orderId): int
    {
        $sum = $this->pdo->prepare('SELECT COALESCE(SUM(line_total_cents), 0) FROM store_order_items WHERE order_id = ?');
        $sum->execute([$orderId]);
        return (int) $sum->fetchColumn();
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
            'sale_price_cents' => $p['sale_price_cents'] === null ? null : (int) $p['sale_price_cents'], 'sale_ends' => self::saleLastDay($p['sale_ends_at']),
            'on_sale' => self::priceNow($p) < (int) $p['price_cents'],
            'options' => self::storedOptions($p['options']), 'category' => (string) $p['category'], 'shipping_time' => (string) $p['shipping_time'], 'confirm_first' => (int) $p['confirm_first'] === 1,
            'delivery_kind' => self::deliveryKind($p['delivery_kind'] ?? null),
            'status' => (string) $p['status'], 'images' => $images[(int) $p['id']] ?? [], 'sold_orders' => (int) $p['sold_orders'],
            'updated_at' => (string) $p['updated_at'],
        ], $rows)], 200];
    }

    /** Add (no id) or change a product. */
    public function adminSaveProduct(array $body): array
    {
        foreach (['name', 'description', 'category'] as $field) {
            if (!self::validUtf8($body[$field] ?? null)) {
                return self::fail('Some of the text could not be read. Type it again.');
            }
        }
        $id = $body['id'] ?? null;
        // "confirm with me first" (an item the owner orders in): changed only when the page sends it
        $confirmFirst = null;
        if (array_key_exists('confirm_first', $body)) {
            if (!is_bool($body['confirm_first'])) {
                return self::fail('Choose whether you confirm this item first.');
            }
            $confirmFirst = $body['confirm_first'];
        }
        // the category is changed only when the page sends it; typed like one already used ("phones") it takes that
        // one's spelling ("Phones"), so the shop does not show the same category twice
        $category = null;
        if (array_key_exists('category', $body)) {
            $category = self::line($body['category'] ?? '', 40);
            if ($category !== '') {
                $same = $this->pdo->prepare("SELECT category FROM store_products WHERE deleted_at IS NULL AND category <> '' AND LOWER(category) = LOWER(?) ORDER BY id LIMIT 1");
                $same->execute([$category]);
                $existing = $same->fetchColumn();
                if (is_string($existing) && $existing !== '') {
                    $category = $existing;
                }
            }
        }
        $name = self::line($body['name'] ?? '', 120);
        $description = self::text($body['description'] ?? '', 5000);
        // (2026-12-20) the shipping time, one line ("2-3 days in Nairobi"); changed only when the page sends it
        $shippingTime = null;
        if (array_key_exists('shipping_time', $body)) {
            if (!is_string($body['shipping_time']) || mb_strlen(trim($body['shipping_time'])) > 80) {
                return self::fail('Keep the shipping time short: at most 80 characters.');
            }
            $shippingTime = self::shippingWords(self::line($body['shipping_time'], 80));
        }
        // (2026-12-21) which last-mile delivery fees it pays; changed only when the page sends it (a new product without it:
        // a laptop when its category says so, else phone fees)
        $deliveryKind = null;
        if (array_key_exists('delivery_kind', $body)) {
            if (!is_string($body['delivery_kind']) || !isset(self::DELIVERY_KINDS[$body['delivery_kind']])) {
                return self::fail('Choose which delivery fees it pays.');
            }
            $deliveryKind = $body['delivery_kind'];
        }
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
        // (2026-12-20) a discount: a lower price, until the end of a day (Kenya time) or until removed; changed only when sent
        $saleSent = array_key_exists('sale_price_cents', $body);
        $sale = $saleSent ? $body['sale_price_cents'] : null;
        $saleEndsUtc = null;
        if ($saleSent && $sale !== null) {
            if (!is_int($sale) || $sale < 1 || $sale >= $price) {
                return self::fail('The discounted price must be above 0 and below the usual price.');
            }
            $day = $body['sale_ends'] ?? '';
            if ($day !== '' && $day !== null) {
                $d = is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('Africa/Nairobi')) : false;
                $today = new \DateTimeImmutable('today', new \DateTimeZone('Africa/Nairobi'));
                if ($d === false || $d->format('Y-m-d') !== $day || $d < $today || $d > $today->modify('+1 year')) {
                    return self::fail('The discount\'s last day must be from today to a year ahead (or empty: until you remove it).');
                }
                $saleEndsUtc = $d->setTime(23, 59, 59)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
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
        // a discount with the choices already saved (not sent now) must still leave the cheapest choice above 0
        if ($saleSent && $sale !== null && !array_key_exists('options', $body) && is_int($id)) {
            $stored = $this->pdo->prepare('SELECT options FROM store_products WHERE id = ? AND deleted_at IS NULL');
            $stored->execute([$id]);
            $cheapest = $sale + self::optionsExtraRange(self::storedOptions(($o = $stored->fetchColumn()) === false ? null : $o))[0];
            if ($cheapest < 1) {
                return self::fail('With this discount the cheapest choice would cost nothing or less. Raise the discounted price.');
            }
        }
        // the options are changed only when the page sends them
        $optionsJson = null;
        if (array_key_exists('options', $body)) {
            [$options, $problem] = self::cleanOptions($body['options'], $saleSent && $sale !== null ? $sale : $price, $imageIds);
            if ($problem !== null) {
                return self::fail($problem);
            }
            $optionsJson = $options === [] ? '' : json_encode($options, JSON_UNESCAPED_UNICODE);
        }
        $this->pdo->beginTransaction();
        try {
            if ($id === null) {
                $this->pdo->prepare('INSERT INTO store_products (name, description, price_cents, stock, options, category, shipping_time, delivery_kind, confirm_first, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
                    ->execute([$name, $description, $price, $stock, $optionsJson === '' ? null : $optionsJson, $category ?? '', $shippingTime ?? '',
                        $deliveryKind ?? (stripos((string) $category, 'laptop') !== false ? 'laptop' : 'phone'), $confirmFirst ? 1 : 0, $status]);
                $id = (int) $this->pdo->lastInsertId();
                if ($saleSent && $sale !== null) {
                    $this->pdo->prepare('UPDATE store_products SET sale_price_cents = ?, sale_ends_at = ? WHERE id = ?')->execute([$sale, $saleEndsUtc, $id]);
                }
            } else {
                if (!is_int($id)) {
                    throw new \InvalidArgumentException('bad id');
                }
                $update = $this->pdo->prepare('UPDATE store_products SET name = ?, description = ?, price_cents = ?, stock = ?, status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ? AND deleted_at IS NULL');
                $update->execute([$name, $description, $price, $stock, $status, $id]);
                if ($optionsJson !== null) {
                    $this->pdo->prepare('UPDATE store_products SET options = ? WHERE id = ?')->execute([$optionsJson === '' ? null : $optionsJson, $id]);
                }
                if ($category !== null) {
                    $this->pdo->prepare('UPDATE store_products SET category = ? WHERE id = ?')->execute([$category, $id]);
                }
                if ($confirmFirst !== null) {
                    $this->pdo->prepare('UPDATE store_products SET confirm_first = ? WHERE id = ?')->execute([$confirmFirst ? 1 : 0, $id]);
                }
                if ($shippingTime !== null) {
                    $this->pdo->prepare('UPDATE store_products SET shipping_time = ? WHERE id = ?')->execute([$shippingTime, $id]);
                }
                if ($deliveryKind !== null) {
                    $this->pdo->prepare('UPDATE store_products SET delivery_kind = ? WHERE id = ?')->execute([$deliveryKind, $id]);
                }
                if ($saleSent) {
                    $this->pdo->prepare('UPDATE store_products SET sale_price_cents = ?, sale_ends_at = ? WHERE id = ?')->execute([$sale, $sale === null ? null : $saleEndsUtc, $id]);
                }
                $exists = $this->pdo->prepare('SELECT 1 FROM store_products WHERE id = ? AND deleted_at IS NULL');
                $exists->execute([$id]);
                if (!$exists->fetchColumn()) {
                    $this->pdo->rollBack();
                    return self::fail('This product was deleted.', 404);
                }
            }
            // the photos: these, in this order; any other photo of the product is removed
            if ($imageIds !== []) {
                $own = $this->pdo->prepare('SELECT id FROM store_images WHERE id IN (' . implode(',', array_fill(0, count($imageIds), '?')) . ') AND customer_id IS NULL AND review_id IS NULL AND order_item_id IS NULL AND (product_id IS NULL OR product_id = ?)');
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
        return $this->uploadImage($body, null);
    }

    private const REVIEW_PHOTOS = 4;
    private const REVIEW_UPLOADS_PER_DAY = 30;

    /** A customer adds a photo for a review (sent with the review afterwards). @return array{0: array, 1: int} */
    public function uploadReviewImage(array $customer, array $body): array
    {
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM store_images WHERE customer_id = ? AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
        $count->execute([$customer['id']]);
        if ((int) $count->fetchColumn() >= self::REVIEW_UPLOADS_PER_DAY) {
            return self::fail('Too many photos today. Try again tomorrow.', 429);
        }
        return $this->uploadImage($body, (int) $customer['id']);
    }

    private function uploadImage(array $body, ?int $customerId): array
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
        $this->pdo->prepare('INSERT INTO store_images (product_id, customer_id, position, mime, width, height, bytes, created_at) VALUES (NULL, ?, 0, ?, ?, ?, ?, UTC_TIMESTAMP())')
            ->execute([$customerId, $mime, $width, $height, $bytes]);
        $id = (int) $this->pdo->lastInsertId();
        // photos added but never saved with a product, a review or a recorded sale are cleared after a day
        $this->pdo->exec('DELETE FROM store_images WHERE product_id IS NULL AND review_id IS NULL AND order_item_id IS NULL AND created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
        return [['success' => true, 'id' => $id, 'width' => $width, 'height' => $height], 200];
    }

    /** @return array{0: array, 1: int} */
    public function adminReviews(): array
    {
        $this->autoReviews(true);
        $rows = $this->pdo->query(
            'SELECT r.id, r.rating, r.auto, r.body, r.status, r.created_at, r.updated_at, p.name AS product, p.id AS product_id, c.email, c.name, c.username
             FROM store_reviews r JOIN store_products p ON p.id = r.product_id JOIN store_customers c ON c.id = r.customer_id ORDER BY r.id DESC LIMIT 500'
        )->fetchAll(PDO::FETCH_ASSOC);
        $photos = $this->reviewImages(array_map(static fn (array $r): int => (int) $r['id'], $rows));
        return [['success' => true, 'reviews' => array_map(static fn (array $r): array => [
            'images' => $photos[(int) $r['id']] ?? [], 'auto' => (int) $r['auto'] === 1,
            'id' => (int) $r['id'], 'rating' => (int) $r['rating'], 'body' => (string) $r['body'], 'status' => (string) $r['status'],
            'product' => (string) $r['product'], 'product_id' => (int) $r['product_id'], 'email' => (string) $r['email'], 'name' => (string) $r['name'],
            'username' => (string) ($r['username'] ?? ''), 'shown_as' => self::maskedUsername($r['username'] ?? null),
            'created_at' => (string) $r['created_at'],
        ], $rows)], 200];
    }

    /**
     * (owner 2026-12-28: "If I have sent review request show them so that I can see pending ones and completed ones") Every
     * order the review email went out for (newest first): each item's state for that buyer - written (their own review),
     * auto (only the automatic 5 stars, they can still write one), waiting (nothing yet) or gone (the product was deleted,
     * so it cannot be reviewed) - and the whole request: reviewed once no item is waiting or auto, else waiting.
     * @return array{0: array, 1: int}
     */
    public function adminReviewRequests(): array
    {
        $orders = $this->pdo->query(
            'SELECT * FROM store_orders WHERE review_mail_at IS NOT NULL AND customer_id IS NOT NULL ORDER BY review_mail_at DESC, id DESC LIMIT 300'
        )->fetchAll(PDO::FETCH_ASSOC);
        $items = $this->pdo->prepare(
            'SELECT i.product_id, i.name, p.id AS live_id, r.rating, r.auto, r.updated_at AS reviewed_at
             FROM store_order_items i
             LEFT JOIN store_products p ON p.id = i.product_id AND p.deleted_at IS NULL
             LEFT JOIN store_reviews r ON r.product_id = i.product_id AND r.customer_id = ?
             WHERE i.order_id = ? ORDER BY i.id'
        );
        $requests = [];
        $waitingCount = 0;
        foreach ($orders as $order) {
            $items->execute([(int) $order['customer_id'], (int) $order['id']]);
            $seen = [];
            $list = [];
            $waiting = 0;
            $written = 0;
            foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $i) {
                $key = $i['product_id'] === null ? 'n' . count($list) : 'p' . (int) $i['product_id'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                if ($i['live_id'] === null) {
                    $state = 'gone';
                } elseif ($i['rating'] === null) {
                    $state = 'waiting';
                } else {
                    $state = (int) $i['auto'] === 1 ? 'auto' : 'written';
                }
                if ($state === 'waiting' || $state === 'auto') {
                    $waiting++;
                } elseif ($state === 'written') {
                    $written++;
                }
                $list[] = ['name' => (string) $i['name'], 'product_id' => $i['product_id'] === null ? null : (int) $i['product_id'], 'state' => $state,
                    'rating' => $i['rating'] === null ? null : (int) $i['rating'], 'reviewed_at' => $state === 'written' ? (string) $i['reviewed_at'] : null];
            }
            if ($waiting > 0) {
                $waitingCount++;
            }
            $requests[] = ['number' => (string) $order['number'], 'sent_at' => (string) $order['review_mail_at'],
                'state' => $waiting > 0 ? 'waiting' : 'reviewed', 'waiting' => $waiting, 'written' => $written, 'items' => $list,
                'order' => $this->orderView($order, true)];
        }
        return [['success' => true, 'requests' => $requests, 'waiting' => $waitingCount, 'reviewed' => count($requests) - $waitingCount], 200];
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
            $this->pdo->prepare('DELETE FROM store_images WHERE review_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM store_reviews WHERE id = ?')->execute([$id]);
        } else {
            $this->pdo->prepare('UPDATE store_reviews SET status = ? WHERE id = ?')->execute([$do === 'show' ? 'visible' : 'hidden', $id]);
        }
        return [['success' => true], 200];
    }

    /** @return array{0: array, 1: int} */
    /**
     * Moves a sale recorded by hand (a past sale) to another customer's account - e.g. the buyer signed up with another
     * email - so they can review what they bought. Online orders never move.
     */
    public function adminLinkOrder(array $body): array
    {
        if (!self::validUtf8($body['number'] ?? null) || !self::validUtf8($body['email'] ?? null)) {
            return self::fail('Some of the text could not be read. Type it again.');
        }
        $order = $this->orderByNumber((string) ($body['number'] ?? ''));
        if ($order === null) {
            return self::fail('Order not found.', 404);
        }
        if ($order['payment_method'] !== 'manual') {
            return self::fail('Only sales you recorded by hand (sales before the online shop) can be moved to another account.');
        }
        $c = $this->pdo->prepare('SELECT * FROM store_customers WHERE email = ?');
        $c->execute([strtolower(trim((string) ($body['email'] ?? '')))]);
        $customer = $c->fetch(PDO::FETCH_ASSOC);
        if (!$customer) {
            return self::fail('No account has that email. The buyer signs up on nexapos.cc first, or record the sale with their email.');
        }
        if ($order['customer_id'] !== null && (int) $customer['id'] === (int) $order['customer_id']) {
            return self::fail('This sale is already on that account.');
        }
        $this->pdo->prepare('UPDATE store_orders SET customer_id = ?, updated_at = UTC_TIMESTAMP() WHERE id = ? AND payment_method = \'manual\'')->execute([$customer['id'], $order['id']]);
        // the buyer gets their own 5 days to write a review before the automatic rating (owner 2026-12-28)
        $this->pdo->prepare('UPDATE store_order_items SET review_clock_at = UTC_TIMESTAMP() WHERE order_id = ? AND auto_review_done = 0')->execute([$order['id']]);
        // dated like the sale's last update, so "Verified purchase - delivered <date>" keeps the real delivery day
        $this->pdo->prepare("INSERT INTO store_order_events (order_id, status, note, by_owner, created_at)
                             SELECT ?, ?, ?, 1, MAX(created_at) FROM store_order_events WHERE order_id = ?")
            ->execute([$order['id'], $order['status'], $order['status'] === 'delivered' ? 'Added to your account, so you can review what you bought.' : 'Added to your account, so you can follow it here.', $order['id']]);
        return [['success' => true, 'order' => $this->orderView($this->orderByNumber((string) $order['number']), true)], 200];
    }

    public function adminCustomers(): array
    {
        $rows = $this->pdo->query(
            "SELECT c.id, c.email, c.username, c.name, c.phone, c.town, c.created_at, c.last_seen_at,
                    (SELECT COUNT(*) FROM store_orders o WHERE o.customer_id = c.id) AS orders,
                    (SELECT COUNT(*) FROM store_orders o WHERE o.customer_id = c.id AND o.payment_method = 'manual') AS outside_orders,
                    (SELECT COUNT(*) FROM store_orders o WHERE o.customer_id = c.id AND o.status = 'requested') AS requests,
                    (SELECT MAX(o.created_at) FROM store_orders o WHERE o.customer_id = c.id) AS last_order_at,
                    (SELECT COALESCE(SUM(CASE WHEN o.parts IS NULL THEN o.total_cents ELSE LEAST(o.paid_cents, o.total_cents) END), 0) FROM store_orders o WHERE o.customer_id = c.id
                       AND ((o.parts IS NULL AND o.status IN ('" . implode("','", self::PAID_STATUSES) . "')) OR (o.parts IS NOT NULL AND o.status <> 'cancelled'))) AS paid_cents
             FROM store_customers c ORDER BY c.id DESC LIMIT 1000"
        )->fetchAll(PDO::FETCH_ASSOC);
        return [['success' => true, 'customers' => array_map(static fn (array $c): array => [
            'id' => (int) $c['id'], 'outside_orders' => (int) $c['outside_orders'], 'requests' => (int) $c['requests'],
            'last_order_at' => $c['last_order_at'] === null ? null : (string) $c['last_order_at'],
            'email' => (string) $c['email'], 'username' => (string) ($c['username'] ?? ''), 'name' => (string) $c['name'], 'phone' => (string) $c['phone'], 'town' => (string) $c['town'],
            'orders' => (int) $c['orders'], 'paid_cents' => (int) $c['paid_cents'], 'created_at' => (string) $c['created_at'],
            'last_seen_at' => $c['last_seen_at'] === null ? null : (string) $c['last_seen_at'],
        ], $rows)], 200];
    }
}
