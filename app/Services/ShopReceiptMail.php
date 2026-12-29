<?php

declare(strict_types=1);

namespace License\Services;

/**
 * (owner 2026-12-21: "fix the receipts generated for orders, it's too plain") The HTML part of the shop's receipt email:
 * the same look as the licence receipt and the review email (indigo header, white card, table-and-inline-style so every
 * mail client draws it). An items table, delivery, coupon, the total, how it was paid (each part when paid in parts),
 * a PAID / PART PAID badge, where it goes, and a button to follow the order. Every value is escaped. The plain-text part
 * is still written by Store::sendReceipt.
 */
final class ShopReceiptMail
{
    /**
     * @param array{
     *   receipt_number: string, order_number: string, date: string, customer: string,
     *   items: list<array{name: string, quantity: int, unit: string, total: string}>,
     *   extra: list<array{0: string, 1: string}>, total: string,
     *   payments: list<array{0: string, 1: string}>, paid: string, left: ?string,
     *   deliver_to: string, note: string, follow_url: string,
     * } $m
     */
    public static function html(array $m): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // (owner 2026-12-29) a recorded sale with an invoiced balance: PART PAID, but the balance itself is not shown
        $partNote = $m['part_note'] ?? null;
        $part = $m['left'] !== null || $partNote !== null;
        $badge = $part
            ? '<span style="display:inline-block;background:#fef3c7;color:#92400e;font-size:12px;font-weight:700;letter-spacing:1px;padding:4px 10px;border-radius:999px;">PART PAID</span>'
            : '<span style="display:inline-block;background:#dcfce7;color:#166534;font-size:12px;font-weight:700;letter-spacing:1px;padding:4px 10px;border-radius:999px;">PAID</span>';

        $meta = '';
        foreach ([['Receipt', $m['receipt_number']], ['Order', $m['order_number']], ['Date', $m['date']], ['Customer', $m['customer']]] as [$k, $v]) {
            if ($v === '') {
                continue;
            }
            $meta .= '<tr><td style="padding:3px 0;color:#6b6b80;font-size:13px;width:34%;">' . $e($k) . '</td><td style="padding:3px 0;color:#14141f;font-size:13px;">' . $e($v) . '</td></tr>';
        }

        $rows = '';
        foreach ($m['items'] as $i) {
            $rows .= '<tr>'
                . '<td style="padding:10px 6px 10px 0;border-bottom:1px solid #ececf4;color:#14141f;font-size:14px;line-height:1.35;">' . $e($i['name'])
                . '<div style="color:#8a8aa0;font-size:12px;margin-top:2px;">' . $e((string) $i['quantity']) . ' &times; ' . $e($i['unit']) . '</div></td>'
                . '<td style="padding:10px 0;border-bottom:1px solid #ececf4;color:#14141f;font-size:14px;text-align:right;white-space:nowrap;vertical-align:top;">' . $e($i['total']) . '</td>'
                . '</tr>';
        }
        foreach ($m['extra'] as [$label, $amount]) {
            $rows .= '<tr><td style="padding:8px 6px 8px 0;border-bottom:1px solid #ececf4;color:#3b3b52;font-size:14px;">' . $e($label) . '</td>'
                . '<td style="padding:8px 0;border-bottom:1px solid #ececf4;color:#3b3b52;font-size:14px;text-align:right;white-space:nowrap;">' . $e($amount) . '</td></tr>';
        }
        $rows .= '<tr><td style="padding:12px 6px 4px 0;color:#14141f;font-size:16px;font-weight:700;">Total</td>'
            . '<td style="padding:12px 0 4px;color:#14141f;font-size:18px;font-weight:700;text-align:right;white-space:nowrap;">' . $e($m['total']) . '</td></tr>';

        $pay = '';
        foreach ($m['payments'] as [$label, $amount]) {
            $pay .= '<tr><td style="padding:4px 6px 4px 0;color:#3b3b52;font-size:13px;">' . $e($label) . '</td>'
                . '<td style="padding:4px 0;color:#3b3b52;font-size:13px;text-align:right;white-space:nowrap;">' . $e($amount) . '</td></tr>';
        }
        $pay .= '<tr><td style="padding:6px 6px 2px 0;color:#14141f;font-size:14px;font-weight:700;">' . ($part ? 'Paid so far' : 'Paid') . '</td>'
            . '<td style="padding:6px 0 2px;color:#166534;font-size:14px;font-weight:700;text-align:right;white-space:nowrap;">' . $e($m['paid']) . '</td></tr>';
        if ($partNote !== null) {
            $pay .= '<tr><td colspan="2" style="padding:4px 0 2px;color:#92400e;font-size:13px;font-weight:700;">' . $e($partNote) . '</td></tr>';
        } elseif ($part) {
            $pay .= '<tr><td style="padding:2px 6px 2px 0;color:#92400e;font-size:14px;font-weight:700;">Left to pay</td>'
                . '<td style="padding:2px 0;color:#92400e;font-size:14px;font-weight:700;text-align:right;white-space:nowrap;">' . $e((string) $m['left']) . '</td></tr>';
        }

        $note = $m['note'] !== ''
            ? '<div style="background:#f7f7fb;border-radius:10px;padding:12px 14px;margin:16px 0 0;color:#3b3b52;font-size:14px;line-height:1.5;"><b style="color:#14141f;">Note from NexaPOS:</b> ' . nl2br($e($m['note'])) . '</div>'
            : '';
        $deliver = $m['deliver_to'] !== ''
            ? '<div style="margin:16px 0 0;color:#3b3b52;font-size:13px;line-height:1.5;"><b style="color:#14141f;">Deliver to</b><br>' . nl2br($e($m['deliver_to'])) . '</div>'
            : '';
        $title = $part ? 'Payment received - thank you!' : 'Thank you for your order!';
        $lead = $partNote !== null ? 'We received your payment. ' . $partNote : ($part ? 'We received your payment. What is paid and what is left are below.' : 'Your payment was received. Here is your receipt.');
        $href = $e($m['follow_url']);
        $whatsapp = $e(Receipt::WHATSAPP_URL);

        return <<<HTML
        <div style="background: #f7f7fb; padding: 28px 12px; font-family: -apple-system, 'Segoe UI', Roboto, Arial, sans-serif;">
          <div style="max-width: 520px; margin: 0 auto;">
            <div style="background: #4f46e5; padding: 24px 20px 20px; text-align: center; border-radius: 14px 14px 0 0;">
              <div style="width: 44px; height: 44px; background: #ffffff; border-radius: 12px; display: inline-block; color: #4f46e5; font-size: 20px; font-weight: 700; line-height: 44px; text-align: center; margin-bottom: 8px;">N</div>
              <div style="color: #ffffff; font-size: 21px; font-weight: 700; line-height: 1.3;">{$e($title)}</div>
              <div style="color: #c7d2fe; font-size: 14px; margin-top: 4px;">{$e($lead)}</div>
            </div>
            <div style="background: #ffffff; padding: 22px 22px 24px; border-radius: 0 0 14px 14px; border: 1px solid #ececf4; border-top: 0;">
              <table role="presentation" style="width: 100%; border-collapse: collapse; margin: 0 0 6px;">
                <tr>
                  <td style="color: #14141f; font-size: 18px; font-weight: 800; letter-spacing: 2px;">RECEIPT</td>
                  <td style="text-align: right;">{$badge}</td>
                </tr>
              </table>
              <table role="presentation" style="width: 100%; border-collapse: collapse; margin: 0 0 14px; border-bottom: 1px dashed #d4d4e2; padding-bottom: 8px;">
                {$meta}
              </table>
              <table role="presentation" style="width: 100%; border-collapse: collapse;">
                {$rows}
              </table>
              <table role="presentation" style="width: 100%; border-collapse: collapse; margin: 12px 0 0; background: #f7f7fb; border-radius: 10px;">
                <tr><td style="padding: 8px 12px 0; color: #6b6b80; font-size: 12px; font-weight: 700; letter-spacing: 1px;" colspan="2">PAYMENT</td></tr>
                <tr><td colspan="2" style="padding: 0 12px 10px;"><table role="presentation" style="width: 100%; border-collapse: collapse;">{$pay}</table></td></tr>
              </table>
              {$deliver}
              {$note}
              <div style="text-align: center; margin: 20px 0 4px;">
                <a href="{$href}" style="display: inline-block; background: #4f46e5; color: #ffffff; text-decoration: none; font-size: 15px; font-weight: 700; padding: 12px 24px; border-radius: 10px;">Follow your order</a>
              </div>
              <p style="margin: 8px 0 0; color: #6b6b80; font-size: 12px; text-align: center;">Keep this email as your receipt, or print it from your account.</p>
            </div>
            <p style="margin: 18px 0 0; color: #8a8aa0; font-size: 13px; line-height: 1.55; text-align: center;">Questions? Reply to this email or <a href="{$whatsapp}" style="color: #4f46e5;">message us on WhatsApp</a>.<br>NexaPOS &middot; nexapos.cc</p>
          </div>
        </div>
        HTML;
    }

    /**
     * (owner 2026-12-21) The invoice for the last-mile delivery fee of an order whose items are already paid.
     * @param array{order_number: string, customer: string, items_paid: string, delivery_label: string, delivery: string,
     *   to_pay: string, details: string, pay_url: string} $m
     */
    public static function invoiceHtml(array $m): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $row = static fn (string $k, string $v, string $style = ''): string => '<tr><td style="padding:9px 6px 9px 0;border-bottom:1px solid #ececf4;color:#3b3b52;font-size:14px;' . $style . '">' . $k
            . '</td><td style="padding:9px 0;border-bottom:1px solid #ececf4;color:#14141f;font-size:14px;text-align:right;white-space:nowrap;' . $style . '">' . $v . '</td></tr>';
        // (owner 2026-12-29) also the invoice for the balance of a sale: its own lines, title and button
        $tick = ' <span style="color:#166534;font-weight:700;">&#10003;</span>';
        $lines = $m['lines'] ?? [['Items (paid, thank you)', $m['items_paid'], true], [$m['delivery_label'], $m['delivery'], false]];
        $rows = '';
        foreach ($lines as [$label, $value, $paid]) {
            $rows .= $row($e($label), $e($value) . ($paid ? $tick : ''));
        }
        $rows .= '<tr><td style="padding:12px 6px 4px 0;color:#14141f;font-size:16px;font-weight:700;">To pay now</td><td style="padding:12px 0 4px;color:#92400e;font-size:18px;font-weight:700;text-align:right;white-space:nowrap;">' . $e($m['to_pay']) . '</td></tr>';
        $details = $m['details'] !== ''
            ? '<div style="background:#f7f7fb;border-radius:10px;padding:12px 14px;margin:16px 0 0;color:#3b3b52;font-size:14px;line-height:1.5;"><b style="color:#14141f;">' . $e($m['details_label'] ?? 'Or pay with') . ':</b><br>' . nl2br($e($m['details'])) . '</div>'
            : '';
        $title = $e($m['title'] ?? 'Your delivery fee');
        $subtitle = $e($m['subtitle'] ?? 'Your items are paid. Here is the invoice for the delivery.');
        $button = $e($m['button'] ?? 'Pay the delivery fee');
        $hint = $e($m['hint'] ?? 'Open your order and pay with M-Pesa; your receipt is updated when it is paid.');
        $href = $e($m['pay_url']);
        $whatsapp = $e(Receipt::WHATSAPP_URL);
        $customer = $m['customer'] !== '' ? '<tr><td style="padding:3px 0;color:#6b6b80;font-size:13px;width:34%;">Customer</td><td style="padding:3px 0;color:#14141f;font-size:13px;">' . $e($m['customer']) . '</td></tr>' : '';

        return <<<HTML
        <div style="background: #f7f7fb; padding: 28px 12px; font-family: -apple-system, 'Segoe UI', Roboto, Arial, sans-serif;">
          <div style="max-width: 520px; margin: 0 auto;">
            <div style="background: #4f46e5; padding: 24px 20px 20px; text-align: center; border-radius: 14px 14px 0 0;">
              <div style="width: 44px; height: 44px; background: #ffffff; border-radius: 12px; display: inline-block; color: #4f46e5; font-size: 20px; font-weight: 700; line-height: 44px; text-align: center; margin-bottom: 8px;">N</div>
              <div style="color: #ffffff; font-size: 21px; font-weight: 700; line-height: 1.3;">{$title}</div>
              <div style="color: #c7d2fe; font-size: 14px; margin-top: 4px;">{$subtitle}</div>
            </div>
            <div style="background: #ffffff; padding: 22px 22px 24px; border-radius: 0 0 14px 14px; border: 1px solid #ececf4; border-top: 0;">
              <table role="presentation" style="width: 100%; border-collapse: collapse; margin: 0 0 6px;">
                <tr>
                  <td style="color: #14141f; font-size: 18px; font-weight: 800; letter-spacing: 2px;">INVOICE</td>
                  <td style="text-align: right;"><span style="display:inline-block;background:#fef3c7;color:#92400e;font-size:12px;font-weight:700;letter-spacing:1px;padding:4px 10px;border-radius:999px;">TO PAY</span></td>
                </tr>
              </table>
              <table role="presentation" style="width: 100%; border-collapse: collapse; margin: 0 0 14px;">
                <tr><td style="padding:3px 0;color:#6b6b80;font-size:13px;width:34%;">Order</td><td style="padding:3px 0;color:#14141f;font-size:13px;">{$e($m['order_number'])}</td></tr>
                {$customer}
              </table>
              <table role="presentation" style="width: 100%; border-collapse: collapse;">{$rows}</table>
              <div style="text-align: center; margin: 20px 0 4px;">
                <a href="{$href}" style="display: inline-block; background: #4f46e5; color: #ffffff; text-decoration: none; font-size: 15px; font-weight: 700; padding: 12px 24px; border-radius: 10px;">{$button}</a>
              </div>
              <p style="margin: 8px 0 0; color: #6b6b80; font-size: 12px; text-align: center;">{$hint}</p>
              {$details}
            </div>
            <p style="margin: 18px 0 0; color: #8a8aa0; font-size: 13px; line-height: 1.55; text-align: center;">Questions? Reply to this email or <a href="{$whatsapp}" style="color: #4f46e5;">message us on WhatsApp</a>.<br>NexaPOS &middot; nexapos.cc</p>
          </div>
        </div>
        HTML;
    }
}
