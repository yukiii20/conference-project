<?php

declare(strict_types=1);

namespace App\Email;

use App\Core\JsString;

final class EmailRenderer
{
    public static function render(string $template, array $data): array
    {
        $unresolved = [];
        $inner = preg_replace_callback('/\{\{(\w+)\}\}/', static function (array $match) use ($data, &$unresolved): string {
            $value = $data[$match[1]] ?? null;
            if ($value === null) {
                $unresolved[$match[1]] = true;
            }
            return $value === null ? $match[0] : str_replace(["
", "
"], '<br>', self::escape(JsString::from($value)));
        }, $template);
        if ($unresolved !== []) {
            // Names only (never values): a template expects data its sender does not supply.
            \App\Support\Log::warn('Email template placeholder(s) without a value: ' . implode(', ', array_keys($unresolved)));
        }
        $url = $data['sign_in_url'] ?? null;
        if (is_string($url) && preg_match('~^https?://~', $url) && !str_contains($template, '{{sign_in_url}}')) {
            $name = $data['conference_name'] ?? null;
            $conference = is_string($name) ? $name : 'your conference';
            $inner .= '<p><a href="' . self::escape($url) . '">Sign in to ' . self::escape($conference) . '</a></p>';
        }
        $html = <<<HTML
<!doctype html>
<html lang="en">
  <head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
  <body style="margin:0;padding:0;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;padding:24px 0;">
      <tr>
        <td align="center">
          <table role="presentation" width="100%" style="max-width:560px;background:#ffffff;border-radius:8px;overflow:hidden;">
            <tr>
              <td style="background:#2747A0;color:#ffffff;padding:16px 24px;font-size:16px;font-weight:bold;">Conference CMS</td>
            </tr>
            <tr>
              <td style="padding:24px;color:#18181b;font-size:14px;line-height:1.6;">$inner</td>
            </tr>
            <tr>
              <td style="padding:16px 24px;color:#71717a;font-size:12px;border-top:1px solid #e4e4e7;">
                This is an automated message from Conference CMS. Please do not reply.
              </td>
            </tr>
          </table>
        </td>
      </tr>
    </table>
  </body>
</html>
HTML;
        $text = preg_replace('~<style[\s\S]*?</style>~i', '', $html);
        $text = preg_replace('~<br\s*/?>|</(?:p|div|tr|table|h[1-6])>~i', "\n", $text);
        $text = preg_replace_callback(
            '~<a\b[^>]*?\bhref\s*=\s*(["\'])(.*?)\1[^>]*>([\s\S]*?)</a>~i',
            static function (array $match): string {
                $label = trim(preg_replace('/<[^>]+>/', '', $match[3]));
                return $label === '' || $label === $match[2] ? $match[2] : "$label ({$match[2]})";
            },
            $text,
        );
        $text = str_replace(
            ['&amp;', '&lt;', '&gt;', '&quot;', '&#39;'],
            ['&', '<', '>', '"', "'"],
            preg_replace('/<[^>]+>/', '', $text),
        );
        $text = preg_replace("/[ \t]+\n/", "\n", $text);
        return ['html' => $html, 'text' => trim(preg_replace('/\n{3,}/', "\n\n", $text))];
    }

    private static function escape(string $text): string
    {
        return strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#39;']);
    }
}
