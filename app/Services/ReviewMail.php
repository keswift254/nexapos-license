<?php

declare(strict_types=1);

namespace License\Services;

/**
 * (owner 2026-12-21: "the email customers get for reviews is too plain") The email that asks a shop customer to review what
 * they bought: after the owner records a sale made outside the online shop, and when an order is delivered. Same look as the
 * payment receipt (indigo header, white card, table-and-inline-style so every mail client draws it), with a photo of each
 * item, a row of stars and one button to the Reviews tab of their account. Everything the customer or owner typed is
 * escaped. Shows no email address of ours: help is "reply to this email" or WhatsApp.
 */
final class ReviewMail
{
    /**
     * @param array{
     *   kind: 'past'|'delivered',
     *   first_name: string,
     *   items: list<array{name: string, image_url: ?string}>,
     *   day: string,
     *   order_number: string,
     *   note: string,
     *   site: string,
     * } $m
     * @return array{subject: string, text: string, html: string}
     */
    public static function build(array $m): array
    {
        $items = $m['items'];
        $one = count($items) === 1;
        $first = $one ? self::itemName($items[0]['name']) : '';
        $hello = 'Hello' . ($m['first_name'] !== '' ? ' ' . $m['first_name'] : '') . ',';
        $link = rtrim($m['site'], '/') . '/account/#reviews';

        if ($m['kind'] === 'delivered') {
            $subject = 'Your NexaPOS order ' . $m['order_number'] . ' was delivered - how is it?';
            $title = 'Delivered!';
            $lead = 'Your order ' . $m['order_number'] . ' was delivered on ' . $m['day'] . '. We hope you love '
                . ($one ? 'your ' . $first : 'everything in it') . '.';
        } else {
            $subject = $one ? 'How is your ' . $first . '? Tell us in a minute' : 'How are the things you bought from NexaPOS?';
            $title = 'Thank you for buying from NexaPOS';
            $lead = 'You bought ' . ($one ? 'your ' . $first : 'these') . ' from us (delivered ' . $m['day'] . '). '
                . 'We now have an online shop, and your review helps other buyers choose.';
        }
        $ask = $one ? 'How would you rate it?' : 'How would you rate them?';
        $how = 'Sign in with this email address - we send you a 4-digit code, no password - then give your stars. A few words and photos are welcome too.';

        $text = $hello . "\n\n" . $lead . "\n\n";
        foreach ($items as $item) {
            $text .= '- ' . $item['name'] . "\n";
        }
        if ($m['note'] !== '') {
            $text .= "\nNote from NexaPOS: " . $m['note'] . "\n";
        }
        $text .= "\n" . $ask . ' Review ' . ($one ? 'it' : 'them') . ' here: ' . $link . "\n\n" . $how . "\n\n"
            . 'Questions? Reply to this email or message us on WhatsApp: ' . Receipt::WHATSAPP_URL . "\n\n- The NexaPOS team";

        return ['subject' => $subject, 'text' => $text, 'html' => self::html($m, $hello, $title, $lead, $ask, $how, $link)];
    }

    /** "Apple iPhone 12 5G Fully unlocked (128GB, 90% new)" -> "Apple iPhone 12 5G Fully unlocked": the choices stay in the list. */
    private static function itemName(string $name): string
    {
        $short = trim((string) preg_replace('/\s*\([^()]*\)\s*$/u', '', $name));
        return $short !== '' ? $short : $name;
    }

    private static function html(array $m, string $hello, string $title, string $lead, string $ask, string $how, string $link): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $href = $e($link);
        $whatsapp = $e(Receipt::WHATSAPP_URL);

        $rows = '';
        foreach ($m['items'] as $item) {
            $picture = $item['image_url'] !== null && $item['image_url'] !== ''
                ? '<img src="' . $e($item['image_url']) . '" width="64" height="64" alt="" style="display:block;width:64px;height:64px;border-radius:10px;object-fit:cover;background:#f1f1f7;border:0;">'
                : '<div style="width:64px;height:64px;border-radius:10px;background:#eef0ff;color:#4f46e5;font-size:26px;line-height:64px;text-align:center;">&#128717;</div>';
            $rows .= <<<HTML
              <tr>
                <td style="padding: 10px 12px 10px 0; width: 64px; border-bottom: 1px solid #ececf4;"><a href="{$href}" style="text-decoration:none;">{$picture}</a></td>
                <td style="padding: 10px 0; border-bottom: 1px solid #ececf4; color: #14141f; font-size: 15px; line-height: 1.35;"><a href="{$href}" style="color:#14141f;text-decoration:none;font-weight:600;">{$e($item['name'])}</a></td>
              </tr>
            HTML;
        }
        $note = $m['note'] !== ''
            ? '<div style="background:#f7f7fb;border-radius:10px;padding:12px 14px;margin:0 0 18px;color:#3b3b52;font-size:14px;line-height:1.5;"><b style="color:#14141f;">Note from NexaPOS:</b> ' . nl2br($e($m['note'])) . '</div>'
            : '';

        return <<<HTML
        <div style="background: #f7f7fb; padding: 28px 12px; font-family: -apple-system, 'Segoe UI', Roboto, Arial, sans-serif;">
          <div style="max-width: 480px; margin: 0 auto;">
            <div style="background: #4f46e5; padding: 26px 20px 22px; text-align: center; border-radius: 14px 14px 0 0;">
              <div style="width: 44px; height: 44px; background: #ffffff; border-radius: 12px; display: inline-block; color: #4f46e5; font-size: 20px; font-weight: 700; line-height: 44px; text-align: center; margin-bottom: 8px;">N</div>
              <div style="color: #ffffff; font-size: 21px; font-weight: 700; line-height: 1.3;">{$e($title)}</div>
            </div>
            <div style="background: #ffffff; padding: 24px 22px 26px; border-radius: 0 0 14px 14px; border: 1px solid #ececf4; border-top: 0;">
              <p style="margin: 0 0 10px; color: #14141f; font-size: 15px;">{$e($hello)}</p>
              <p style="margin: 0 0 16px; color: #3b3b52; font-size: 15px; line-height: 1.55;">{$e($lead)}</p>
              <table role="presentation" style="width: 100%; border-collapse: collapse; margin: 0 0 18px;">
        {$rows}
              </table>
              {$note}
              <p style="margin: 0 0 6px; color: #14141f; font-size: 16px; font-weight: 700; text-align: center;">{$e($ask)}</p>
              <p style="margin: 0 0 16px; text-align: center; font-size: 34px; letter-spacing: 4px; line-height: 1;"><a href="{$href}" style="color: #f59e0b; text-decoration: none;">&#9733;&#9733;&#9733;&#9733;&#9733;</a></p>
              <div style="text-align: center; margin: 0 0 16px;">
                <a href="{$href}" style="display: inline-block; background: #4f46e5; color: #ffffff; text-decoration: none; font-size: 16px; font-weight: 700; padding: 13px 28px; border-radius: 10px;">Write your review</a>
              </div>
              <p style="margin: 0; color: #6b6b80; font-size: 13px; line-height: 1.55; text-align: center;">{$e($how)}</p>
            </div>
            <p style="margin: 18px 0 0; color: #8a8aa0; font-size: 13px; line-height: 1.55; text-align: center;">Questions? Reply to this email or <a href="{$whatsapp}" style="color: #4f46e5;">message us on WhatsApp</a>.<br>NexaPOS &middot; nexapos.cc</p>
          </div>
        </div>
        HTML;
    }
}
