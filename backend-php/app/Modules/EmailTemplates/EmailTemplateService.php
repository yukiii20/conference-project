<?php

declare(strict_types=1);

namespace App\Modules\EmailTemplates;

use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;
use App\Validation\Z;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/** Port of server/src/modules/emailTemplates/service.ts. */
final class EmailTemplateService
{
    private static function sanitizer(): HtmlSanitizer
    {
        $config = (new HtmlSanitizerConfig())->withMaxInputLength(100000);
        foreach (['p', 'br', 'strong', 'em', 'a', 'ul', 'ol', 'li', 'h2', 'h3'] as $tag) {
            $config = $config->allowElement($tag, $tag === 'a' ? ['href'] : []);
        }
        $config = $config->allowLinkSchemes(['http', 'https', 'mailto']);
        return new HtmlSanitizer($config);
    }

    private static function defaults(): array
    {
        return Db::query('SELECT template_key, subject, body_html FROM email_templates WHERE conference_id IS NULL ORDER BY template_key');
    }

    private static function placeholders(string ...$texts): array
    {
        $found = [];
        foreach ($texts as $text) {
            preg_match_all('/\{\{(\w+)\}\}/', $text, $matches);
            foreach ($matches[1] as $key) $found[$key] = true;
        }
        $keys = array_keys($found);
        sort($keys, SORT_STRING);
        return $keys;
    }

    public static function list(string $conferenceId): array
    {
        $overrides = Db::query('SELECT template_key, subject, body_html FROM email_templates WHERE conference_id = ?', [$conferenceId]);
        $byKey = [];
        foreach ($overrides as $row) $byKey[$row['template_key']] = $row;
        $result = [];
        foreach (self::defaults() as $default) {
            $override = $byKey[$default['template_key']] ?? null;
            $result[] = [
                'template_key' => $default['template_key'],
                'subject' => $override['subject'] ?? $default['subject'],
                'body_html' => $override['body_html'] ?? $default['body_html'],
                'is_customized' => $override !== null,
                'placeholders' => self::placeholders($default['subject'], $default['body_html']),
            ];
        }
        return $result;
    }

    private static function default(string $key): array
    {
        $row = Db::pool()->first('SELECT template_key, subject, body_html FROM email_templates WHERE conference_id IS NULL AND template_key = ? LIMIT 1', [$key]);
        if ($row === null) throw new NotFoundError('This email template does not exist.');
        return $row;
    }

    public static function save(string $actor, string $conferenceId, string $key, array $input): void
    {
        self::default($key); // Match the Node 404 before any write.
        $body = self::sanitizer()->sanitize($input['body_html']);
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $key, $input, $body): void {
            $existing = $conn->first('SELECT id FROM email_templates WHERE conference_id = ? AND template_key = ? LIMIT 1 FOR UPDATE', [$conferenceId, $key]);
            if ($existing !== null) {
                $conn->run('UPDATE email_templates SET subject = ?, body_html = ? WHERE id = ?', [$input['subject'], $body, $existing['id']]);
            } else {
                $conn->run('INSERT INTO email_templates (conference_id, template_key, subject, body_html) VALUES (?, ?, ?, ?)', [$conferenceId, $key, $input['subject'], $body]);
            }
            Audit::insert($conn, ['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'email_template.save','entityType'=>'email_templates','entityId'=>$key,'newValues'=>['subject'=>$input['subject']]]);
        });
    }

    public static function reset(string $actor, string $conferenceId, string $key): void
    {
        self::default($key);
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $key): void {
            $result = $conn->run('DELETE FROM email_templates WHERE conference_id = ? AND template_key = ?', [$conferenceId, $key]);
            if ($result->affectedRows === 0) return;
            Audit::insert($conn, ['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'email_template.reset','entityType'=>'email_templates','entityId'=>$key]);
        });
    }

    private static function sampleValue(string $key): string
    {
        $values = [
            'platform_name'=>'Conference CMS', 'conference_name'=>'International Conference on Sample Research 2026',
            'conference_code'=>'ICSR26', 'role_name'=>'reviewer', 'title'=>'A Sample Paper Title',
            'submission_code'=>'ICSR26-0042', 'due_at'=>'15 Dec 2026, 5:00 PM', 'deadline'=>'15 Dec 2026',
            'deadline_name'=>'Full paper submission', 'starts_at'=>'20 Dec 2026, 10:00 AM', 'room_name'=>'Hall A',
            'body'=>'This is a sample announcement body.', 'amount'=>'2,500', 'currency'=>'NPR',
            'registration_number'=>'REG-0042', 'certificate_type'=>'Participation',
            'certificate_number'=>'CERT-0042', 'reason'=>'Sample reason text.',
        ];
        if (isset($values[$key])) return $values[$key];
        if (preg_match('/_url$|_link$/', $key)) return 'https://example.com/sample-link';
        if (str_contains($key, 'email')) return 'sample@example.com';
        return 'Sample ' . str_replace('_', ' ', $key);
    }

    public static function preview(string $conferenceId, string $key): array
    {
        $template = null;
        foreach (self::list($conferenceId) as $row) if ($row['template_key'] === $key) { $template = $row; break; }
        if ($template === null) throw new NotFoundError('This email template does not exist.');
        $data = [];
        foreach ($template['placeholders'] as $name) $data[$name] = self::sampleValue($name);
        if (in_array('full_name', $template['placeholders'], true)) {
            $row = Db::pool()->first("SELECT u.full_name FROM registrations r JOIN users u ON u.id=r.user_id WHERE r.conference_id=? AND r.status <> 'cancelled' ORDER BY (r.status='confirmed') DESC, r.registered_at ASC LIMIT 1", [$conferenceId]);
            $data['full_name'] = is_string($row['full_name'] ?? null) && trim($row['full_name']) !== '' ? trim($row['full_name']) : 'Recipient Name';
        }
        $subject = preg_replace('/<[^>]+>/', '', self::render($template['subject'], $data)) ?? self::render($template['subject'], $data);
        $html = self::wrap(self::render($template['body_html'], $data));
        return ['subject'=>$subject, 'html'=>$html, 'text'=>self::toText($html)];
    }

    private static function render(string $template, array $data): string
    {
        return preg_replace_callback('/\{\{(\w+)\}\}/', static function ($m) use ($data): string {
            if (!array_key_exists($m[1], $data) || $data[$m[1]] === null) return $m[0];
            return htmlspecialchars((string)$data[$m[1]], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }, $template) ?? $template;
    }

    private static function wrap(string $body): string
    {
        return "<!doctype html>\n<html>\n  <body style=\"margin:0;padding:0;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;\">\n    <table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"background:#f4f4f5;padding:24px 0;\">\n      <tr>\n        <td align=\"center\">\n          <table role=\"presentation\" width=\"100%\" style=\"max-width:560px;background:#ffffff;border-radius:8px;overflow:hidden;\">\n            <tr>\n              <td style=\"background:#2747A0;color:#ffffff;padding:16px 24px;font-size:16px;font-weight:bold;\">Conference CMS</td>\n            </tr>\n            <tr>\n              <td style=\"padding:24px;color:#18181b;font-size:14px;line-height:1.6;\">$body</td>\n            </tr>\n            <tr>\n              <td style=\"padding:16px 24px;color:#71717a;font-size:12px;border-top:1px solid #e4e4e7;\">\n                This is an automated message from Conference CMS. Please do not reply.\n              </td>\n            </tr>\n          </table>\n        </td>\n      </tr>\n    </table>\n  </body>\n</html>";
    }

    private static function toText(string $html): string
    {
        $text = preg_replace('~<style[\s\S]*?</style>~i', '', $html) ?? $html;
        $text = preg_replace('~<br\s*/?>~i', "\n", $text) ?? $text;
        $text = preg_replace('~</(?:p|div|tr|table|h[1-6])>~i', "\n", $text) ?? $text;
        $text = preg_replace_callback('~<a\b[^>]*?\bhref\s*=\s*(["\'])(.*?)\1[^>]*>([\s\S]*?)</a>~i', static function ($m): string {
            $label = trim(strip_tags($m[3]));
            return $label === '' || $label === $m[2] ? $m[2] : $label . ' (' . $m[2] . ')';
        }, $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t]+\n/', "\n", $text) ?? $text;
        return trim(preg_replace('/\n{3,}/', "\n\n", $text) ?? $text);
    }
}
