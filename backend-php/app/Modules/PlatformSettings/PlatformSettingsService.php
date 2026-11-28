<?php

declare(strict_types=1);

namespace App\Modules\PlatformSettings;

use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;

/** Port of server/src/modules/platformSettings/service.ts. */
final class PlatformSettingsService
{
    private const KEY = 'platform';

    public static function defaults(): array
    {
        return [
            'platform_name'=>'Conference Management System',
            'support_email'=>'conferencemanagment4@gmail.com',
            'footer_text'=>'A platform for running academic conferences — calls for papers, peer review, programme and participants.',
            'hero_headline'=>'Where research meets the world.',
            'hero_subheadline'=>'Find a conference, send in your abstract, follow its review, register and download your certificate. Organisers run calls for papers, reviews, the programme and check-in from the same place.',
            'faq_items'=>[
                ['q'=>'How do I submit an abstract?','a'=>'Sign up and choose "Author" for the conference you want to submit to. Once the convenor approves your account, go to your Author dashboard, choose "New abstract" and fill in the track, title, abstract and keywords — you can type the abstract, upload a file, or both.'],
                ['q'=>'Who can see my paper?','a'=>"Review is double-blind: reviewers see only your submission's content, never your name or affiliation. The convenor of that conference can see full submission details, since they manage the process."],
                ['q'=>'How long does review take?','a'=>"Review timelines are set by each conference's own organisers. Check that conference's Key dates section for the review period and other deadlines."],
                ['q'=>'Can I edit after submitting?','a'=>'You can edit freely while your submission is a draft. Once you submit it for review, it is locked — you can withdraw it, but only before a decision is made. If a revision is requested, it reopens for editing.'],
                ['q'=>'How do I become a reviewer?','a'=>"Sign up and choose \"Reviewer\" for the conference, or add the reviewer role to an existing account from your profile flow. The conference's convenor reviews and approves every reviewer request before it becomes active."],
                ['q'=>'I forgot my password.','a'=>'Use the "Forgot password?" link on the sign-in page. We\'ll email you a secure link to set a new one.'],
                ['q'=>'How do I organise a conference on this platform?','a'=>"Conferences are set up by our team. Contact us with your conference's details and we'll create it and set you up as the convenor so you can take it from there."],
            ],
            'notify_admins_of_suggestions'=>true,
        ];
    }

    public static function get(): array
    {
        $row = Db::pool()->first('SELECT setting_value FROM platform_settings WHERE setting_key = ? LIMIT 1', [self::KEY]);
        if (!$row) return self::defaults();
        $value = is_string($row['setting_value'])
            ? json_decode($row['setting_value'], true, 512, JSON_THROW_ON_ERROR)
            : (is_object($row['setting_value']) ? json_decode(\App\Core\Json::encode($row['setting_value']), true, 512, JSON_THROW_ON_ERROR) : $row['setting_value']);
        return array_replace(self::defaults(), is_array($value) ? $value : []);
    }

    private static function clean(?string $s): ?string
    {
        if ($s === null) return null;
        // sanitize-html with no allowed tags preserves ordinary text children,
        // but discards script/style contents. Keep that distinction here.
        $withoutActiveContent = preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is', '', $s) ?? $s;
        return trim(strip_tags($withoutActiveContent));
    }

    public static function update(string $actor, array $input, array $ctx): array
    {
        $faq = array_map(static fn(array $x) => ['q'=>self::clean($x['q']), 'a'=>self::clean($x['a'])], $input['faq_items']);
        $clean = [
            'platform_name'=>self::clean($input['platform_name']), 'support_email'=>$input['support_email'],
            'footer_text'=>self::clean($input['footer_text']), 'hero_headline'=>self::clean($input['hero_headline']),
            'hero_subheadline'=>self::clean($input['hero_subheadline']), 'faq_items'=>$faq,
            'notify_admins_of_suggestions'=>$input['notify_admins_of_suggestions'],
        ];
        $before = self::get();
        Db::tx($actor, static function (Connection $conn) use ($actor, $ctx, $before, $clean): void {
            $conn->run('INSERT INTO platform_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)', [self::KEY, \App\Core\Json::encode($clean), $actor]);
            Audit::insert($conn, ['actorUserId'=>$actor,'action'=>'platform_settings.update','entityType'=>'platform_settings','entityId'=>self::KEY,'oldValues'=>$before,'newValues'=>$clean,'ipAddress'=>$ctx['ipAddress'] ?? null,'userAgent'=>$ctx['userAgent'] ?? null]);
        });
        return $clean;
    }
}
