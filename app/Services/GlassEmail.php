<?php

declare(strict_types=1);

namespace License\Services;

/**
 * The glass look of the emails people get when they sign in or sign up on nexapos.cc (owner 2027-01-02): the code
 * email (shop sign-in, the website's Get NexaPOS form, paying in the app), the welcome email after the website
 * sign-up, and the shop account's sign-in notices (password, two-step sign-in, backup code).
 *
 * Email apps cannot blur what is behind a card - only Apple Mail can - so the glass is built from layers every app
 * understands: a deep navy backdrop with indigo glows (the colours of the shop's own glass look), a see-through card
 * with a fine light edge that is brighter along its top, and a solid colour under every see-through layer. Outlook on
 * Windows only shows those solid colours; Gmail shows the gradients and see-through layers but no blur; Apple Mail
 * also blurs the glows behind the card (the @supports block). Nothing here needs images, so it looks the same when an
 * app blocks images. Each <style> block stands alone: Gmail drops a whole block when it meets a rule it does not know.
 */
final class GlassEmail
{
    private const PAGE = '#0b0d1d';          // page colour, also what Outlook shows
    private const CARD = '#181b38';          // the card as a solid colour (Outlook)
    private const CARD_EDGE = '#2f335e';     // the card's edge as a solid colour (Outlook)
    private const HEADING = '#f4f5ff';
    private const TEXT = '#c5c8ea';
    private const MUTED = '#8e93c4';
    private const LINK = '#a5b4fc';
    private const FONT = "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif";

    /** The code email. $label is the small word above the heading ("Sign in", "Confirm email"). */
    public static function code(string $code, string $label, string $heading, string $whatNext, int $minutes): string
    {
        $digits = self::esc($code);
        $inner = self::label($label)
            . self::heading($heading)
            . self::paragraph(self::esc($whatNext))
            . '<table role="presentation" align="center" cellpadding="0" cellspacing="0" border="0" style="margin: 26px auto 12px; border-collapse: separate;"><tr>'
            . '<td class="digits" bgcolor="#23275a" style="background-color: #23275a; background-color: rgba(99, 102, 241, 0.16);'
            . ' background-image: linear-gradient(180deg, rgba(255, 255, 255, 0.12) 0%, rgba(255, 255, 255, 0.02) 100%);'
            . ' border: 1px solid #3b4080; border-color: rgba(165, 180, 252, 0.4); border-radius: 18px;'
            . ' box-shadow: 0 18px 40px -18px rgba(99, 102, 241, 0.95), inset 0 1px 0 rgba(255, 255, 255, 0.24);'
            . " padding: 18px 16px 18px 30px; font-family: 'SF Mono', 'Cascadia Mono', 'Roboto Mono', Menlo, Consolas, monospace;"
            . ' font-size: 40px; line-height: 44px; font-weight: 700; letter-spacing: 14px; color: #f5f6ff; text-align: center;">'
            . $digits . '</td></tr></table>'
            . self::pill('Works for ' . $minutes . ' minutes')
            . self::rule()
            . self::small('Never share this code with anyone, not even someone who says they are from NexaPOS.')
            . self::small('Did not ask for it? Ignore this email. Nothing happens unless the code is entered.');
        return self::page(
            'Your NexaPOS code: ' . $code,
            'Your code is ' . $code . '. It works for ' . $minutes . ' minutes.',
            $inner
        );
    }

    /**
     * A shop account sign-in notice: what changed, then what to do if it was not them, with a button to the account.
     * $message and $ifNotYou are plain text.
     */
    public static function notice(string $subject, string $heading, string $message, string $ifNotYou): string
    {
        $inner = self::label('Account security')
            . self::heading($heading)
            . self::paragraph(self::esc($message))
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 22px 0 6px; border-collapse: separate;"><tr>'
            . '<td bgcolor="#2a2418" style="background-color: #2a2418; background-color: rgba(251, 191, 36, 0.09);'
            . ' border: 1px solid #5c4a1f; border-color: rgba(251, 191, 36, 0.32); border-radius: 16px; padding: 16px 18px;'
            . ' font-family: ' . self::FONT . '; font-size: 14px; line-height: 21px; color: #fde68a; text-align: left;">'
            . '<strong style="color: #fcd34d;">Was this not you?</strong><br>' . self::esc($ifNotYou) . '</td></tr></table>'
            . self::button('Open my account', 'https://nexapos.cc/account/')
            . self::rule()
            . self::small('This email went to the address of your NexaPOS shop account.');
        return self::page($subject, $heading . '. ' . $ifNotYou, $inner);
    }

    /** The welcome email after the website's Get NexaPOS sign-up. */
    public static function welcome(string $name): string
    {
        $steps = [
            'Download the app for your device.',
            "Install it and open it. You'll land on an activation screen.",
            'Choose a plan and pay in the app, by card or M-Pesa. It activates by itself.',
            "Prefer to pay another way? Message us and we'll send you a license key to enter.",
        ];
        $rows = '';
        foreach ($steps as $i => $step) {
            $rows .= '<tr>'
                . '<td width="38" valign="top" style="padding: 0 0 14px; vertical-align: top;">'
                . '<div style="width: 26px; height: 26px; line-height: 26px; border-radius: 13px; text-align: center;'
                . ' background-color: #4f46e5; background-image: linear-gradient(135deg, #818cf8 0%, #4f46e5 100%);'
                . ' box-shadow: 0 6px 14px -6px rgba(99, 102, 241, 0.9); color: #ffffff; font-family: ' . self::FONT . ';'
                . ' font-size: 13px; font-weight: 700;">' . ($i + 1) . '</div></td>'
                . '<td valign="top" style="padding: 3px 0 14px; vertical-align: top; font-family: ' . self::FONT . ';'
                . ' font-size: 14px; line-height: 21px; color: ' . self::TEXT . '; text-align: left;">' . self::esc($step) . '</td>'
                . '</tr>';
        }
        $inner = self::label('Welcome')
            . self::heading('Welcome, ' . $name . '!')
            . self::paragraph('Offline-first point of sale for your business. Here is how to start.')
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 24px 0 8px; border-collapse: separate;"><tr>'
            . '<td bgcolor="#1f2247" style="background-color: #1f2247; background-color: rgba(255, 255, 255, 0.05);'
            . ' border: 1px solid #343868; border-color: rgba(255, 255, 255, 0.12); border-radius: 18px; padding: 20px 18px 6px;">'
            . '<div style="font-family: ' . self::FONT . '; font-size: 12px; font-weight: 700; letter-spacing: 1.4px;'
            . ' text-transform: uppercase; color: #c7d2fe; margin: 0 0 14px; text-align: left;">Next steps</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">' . $rows . '</table>'
            . '</td></tr></table>'
            . self::button('Download NexaPOS', 'https://nexapos.cc/#get-started')
            . self::button('Chat on WhatsApp', 'https://wa.me/message/M5SGWZ664XJ4C1', '#1fb457', 'linear-gradient(135deg, #3be37f 0%, #1ea952 100%)', 'rgba(37, 211, 102, 0.8)')
            . self::rule()
            . self::small('Questions? Just reply to this email or message us on WhatsApp.');
        return self::page('Welcome to NexaPOS - next steps', 'Thanks for registering. Here is how to start with NexaPOS.', $inner);
    }

    // ---- the pieces ----------------------------------------------------------------------------------------------

    /** The whole email around [$inner] (already HTML): backdrop, logo, glass card, footer. */
    private static function page(string $title, string $preview, string $inner): string
    {
        $page = self::PAGE;
        $card = self::CARD;
        $edge = self::CARD_EDGE;
        $font = self::FONT;
        $muted = self::MUTED;
        $link = self::LINK;
        $titleHtml = self::esc($title);
        // the preview line mail apps show under the subject, then filler so they do not pull in the email's own text
        $previewHtml = self::esc($preview) . str_repeat('&#8199;&#847; ', 40);
        $backdrop = 'radial-gradient(circle at 18% 8%, rgba(99, 102, 241, 0.55) 0%, rgba(99, 102, 241, 0) 42%),'
            . ' radial-gradient(circle at 86% 30%, rgba(129, 140, 248, 0.32) 0%, rgba(129, 140, 248, 0) 38%),'
            . ' radial-gradient(circle at 50% 72%, rgba(79, 70, 229, 0.42) 0%, rgba(79, 70, 229, 0) 40%),'
            . ' linear-gradient(180deg, #161a3a 0%, #0f1126 50%, #0b0d1d 100%)';
        return <<<HTML
        <!DOCTYPE html>
        <html lang="en" xmlns="http://www.w3.org/1999/xhtml" xmlns:o="urn:schemas-microsoft-com:office:office">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta http-equiv="X-UA-Compatible" content="IE=edge">
        <meta name="x-apple-disable-message-reformatting">
        <meta name="format-detection" content="telephone=no, date=no, address=no, email=no">
        <meta name="color-scheme" content="light dark">
        <meta name="supported-color-schemes" content="light dark">
        <title>{$titleHtml}</title>
        <!--[if mso]><noscript><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml></noscript><![endif]-->
        <style>
          body { margin: 0; padding: 0; width: 100%; -webkit-text-size-adjust: 100%; -ms-text-size-adjust: 100%; }
          table { border-collapse: collapse; }
          a { text-decoration: none; }
        </style>
        <style>
          @media (max-width: 520px) {
            .shell { padding: 28px 12px !important; }
            .card { padding: 30px 20px 26px !important; }
            .digits { font-size: 34px !important; letter-spacing: 11px !important; padding: 16px 12px 16px 24px !important; }
          }
        </style>
        <style>
          @supports ((-webkit-backdrop-filter: blur(1px)) or (backdrop-filter: blur(1px))) {
            .card { -webkit-backdrop-filter: blur(22px) saturate(160%); backdrop-filter: blur(22px) saturate(160%); }
          }
        </style>
        </head>
        <body style="margin: 0; padding: 0; background-color: {$page};">
        <div style="display: none; max-height: 0; max-width: 0; overflow: hidden; opacity: 0; mso-hide: all; font-size: 1px; line-height: 1px; color: {$page};">{$previewHtml}</div>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="{$page}" style="background-color: {$page}; background-image: {$backdrop};">
          <tr>
            <td class="shell" align="center" style="padding: 44px 16px;">
              <!--[if mso]><table role="presentation" width="480" cellpadding="0" cellspacing="0" border="0" align="center"><tr><td><![endif]-->
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 480px; margin: 0 auto; border-collapse: separate;">
                <tr>
                  <td align="center" style="padding: 0 0 22px;">
                    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse: separate;">
                      <tr>
                        <td width="46" height="46" align="center" valign="middle" bgcolor="#4f46e5" style="width: 46px; height: 46px; background-color: #4f46e5; background-image: linear-gradient(135deg, #818cf8 0%, #4f46e5 55%, #3730a3 100%); border-radius: 14px; box-shadow: 0 12px 28px -8px rgba(99, 102, 241, 0.85), inset 0 1px 0 rgba(255, 255, 255, 0.35); font-family: {$font}; font-size: 22px; line-height: 46px; font-weight: 800; color: #ffffff;">N</td>
                        <td style="padding-left: 12px; font-family: {$font}; font-size: 19px; font-weight: 700; letter-spacing: 0.2px; color: #e3e6ff;">NexaPOS</td>
                      </tr>
                    </table>
                  </td>
                </tr>
                <tr>
                  <td class="card" bgcolor="{$card}" style="background-color: {$card}; background-color: rgba(255, 255, 255, 0.07); background-image: linear-gradient(150deg, rgba(255, 255, 255, 0.16) 0%, rgba(255, 255, 255, 0.04) 42%, rgba(255, 255, 255, 0.02) 100%); border: 1px solid {$edge}; border-color: rgba(255, 255, 255, 0.16); border-top-color: rgba(255, 255, 255, 0.34); border-radius: 24px; box-shadow: 0 30px 60px -24px rgba(0, 0, 0, 0.7), inset 0 1px 0 rgba(255, 255, 255, 0.2); padding: 36px 32px 30px; text-align: center;">
                    {$inner}
                  </td>
                </tr>
                <tr>
                  <td align="center" style="padding: 24px 12px 0; font-family: {$font}; font-size: 12px; line-height: 19px; color: {$muted};">
                    NexaPOS &middot; point of sale that keeps working offline<br>
                    <a href="https://nexapos.cc/" style="color: {$link}; text-decoration: none;">nexapos.cc</a>
                  </td>
                </tr>
              </table>
              <!--[if mso]></td></tr></table><![endif]-->
            </td>
          </tr>
        </table>
        </body>
        </html>
        HTML;
    }

    private static function label(string $text): string
    {
        return '<table role="presentation" align="center" cellpadding="0" cellspacing="0" border="0" style="margin: 0 auto 16px; border-collapse: separate;"><tr>'
            . '<td bgcolor="#262a5a" style="background-color: #262a5a; background-color: rgba(129, 140, 248, 0.16); border: 1px solid #3d4285;'
            . ' border-color: rgba(165, 180, 252, 0.35); border-radius: 999px; padding: 5px 12px; font-family: ' . self::FONT . ';'
            . ' font-size: 11px; line-height: 14px; font-weight: 700; letter-spacing: 1.5px; text-transform: uppercase; color: #c7d2fe;">'
            . self::esc($text) . '</td></tr></table>';
    }

    private static function heading(string $text): string
    {
        return '<h1 style="margin: 0 0 10px; font-family: ' . self::FONT . '; font-size: 25px; line-height: 32px; font-weight: 700;'
            . ' letter-spacing: -0.2px; color: ' . self::HEADING . ';">' . self::esc($text) . '</h1>';
    }

    /** [$html] is already escaped. */
    private static function paragraph(string $html): string
    {
        return '<p style="margin: 0; font-family: ' . self::FONT . '; font-size: 15px; line-height: 24px; color: ' . self::TEXT . ';">' . $html . '</p>';
    }

    private static function pill(string $text): string
    {
        return '<p style="margin: 0; font-family: ' . self::FONT . '; font-size: 13px; line-height: 20px; color: ' . self::MUTED . ';">' . self::esc($text) . '</p>';
    }

    private static function rule(): string
    {
        return '<div style="height: 1px; line-height: 1px; font-size: 0; margin: 26px 0 18px; background-color: #2a2e58;'
            . ' background-image: linear-gradient(90deg, rgba(255, 255, 255, 0) 0%, rgba(255, 255, 255, 0.16) 50%, rgba(255, 255, 255, 0) 100%);">&nbsp;</div>';
    }

    private static function small(string $text): string
    {
        return '<p style="margin: 0 0 8px; font-family: ' . self::FONT . '; font-size: 12px; line-height: 19px; color: ' . self::MUTED . ';">' . self::esc($text) . '</p>';
    }

    /** A button every app shows: the colour sits on the cell, so Outlook (no rounded corners there) still shows it. */
    private static function button(string $text, string $href, string $solid = '#4f46e5', string $gradient = 'linear-gradient(135deg, #818cf8 0%, #4f46e5 60%, #4338ca 100%)', string $glow = 'rgba(99, 102, 241, 0.9)'): string
    {
        return '<table role="presentation" align="center" cellpadding="0" cellspacing="0" border="0" style="margin: 18px auto 0; border-collapse: separate;"><tr>'
            . '<td bgcolor="' . $solid . '" style="background-color: ' . $solid . '; background-image: ' . $gradient . '; border-radius: 14px;'
            . ' box-shadow: 0 14px 30px -14px ' . $glow . ', inset 0 1px 0 rgba(255, 255, 255, 0.3);">'
            . '<a href="' . self::esc($href) . '" style="display: inline-block; padding: 14px 30px; font-family: ' . self::FONT . ';'
            . ' font-size: 15px; line-height: 20px; font-weight: 700; color: #ffffff; text-decoration: none; border-radius: 14px;">'
            . self::esc($text) . '</a></td></tr></table>';
    }

    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
