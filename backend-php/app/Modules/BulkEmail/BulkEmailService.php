<?php

declare(strict_types=1);

namespace App\Modules\BulkEmail;

use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\Env;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Support\Audit;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

final class BulkEmailService
{
    private const LIMIT=300;
    private const GROUPS=['all_authors','authors_accepted','authors_rejected','reviewers','reviewers_pending','attendees_registered','attendees_confirmed','attendees_checked_in','committee_members','session_chairs','speakers','staff'];

    /** Queries mirror the original GROUP_QUERIES map; each remains conference-scoped. */
    private static function groupSql(string $g): string
    {
        return match($g){
            'all_authors'=>"SELECT sa.user_id,sa.email,sa.full_name FROM submission_authors sa JOIN submissions s ON s.id=sa.submission_id LEFT JOIN users u ON u.id=sa.user_id WHERE s.conference_id=? AND s.deleted_at IS NULL AND (u.id IS NULL OR (u.status<>'deactivated' AND u.anonymized_at IS NULL))",
            'authors_accepted'=>"SELECT sa.user_id,sa.email,sa.full_name FROM submission_authors sa JOIN submissions s ON s.id=sa.submission_id LEFT JOIN users u ON u.id=sa.user_id WHERE s.conference_id=? AND s.deleted_at IS NULL AND s.status IN ('accepted','full_paper_pending','full_paper_submitted','final_approved','scheduled','presented','completed') AND (u.id IS NULL OR (u.status<>'deactivated' AND u.anonymized_at IS NULL))",
            'authors_rejected'=>"SELECT sa.user_id,sa.email,sa.full_name FROM submission_authors sa JOIN submissions s ON s.id=sa.submission_id LEFT JOIN users u ON u.id=sa.user_id WHERE s.conference_id=? AND s.deleted_at IS NULL AND s.status='rejected' AND (u.id IS NULL OR (u.status<>'deactivated' AND u.anonymized_at IS NULL))",
            'reviewers'=>"SELECT u.id user_id,u.email,u.full_name FROM conference_members cm JOIN users u ON u.id=cm.user_id WHERE cm.conference_id=? AND cm.status='active' AND cm.role_code='reviewer' AND u.status<>'deactivated' AND u.anonymized_at IS NULL",
            'reviewers_pending'=>"SELECT DISTINCT u.id user_id,u.email,u.full_name FROM review_assignments ra JOIN users u ON u.id=ra.reviewer_id WHERE ra.conference_id=? AND ra.status IN ('assigned','in_progress') AND u.status<>'deactivated' AND u.anonymized_at IS NULL",
            'attendees_registered'=>"SELECT DISTINCT u.id user_id,u.email,u.full_name FROM registrations r JOIN users u ON u.id=r.user_id WHERE r.conference_id=? AND r.status<>'cancelled' AND u.status<>'deactivated' AND u.anonymized_at IS NULL",
            'attendees_confirmed'=>"SELECT DISTINCT u.id user_id,u.email,u.full_name FROM registrations r JOIN users u ON u.id=r.user_id WHERE r.conference_id=? AND r.status='confirmed' AND u.status<>'deactivated' AND u.anonymized_at IS NULL",
            'attendees_checked_in'=>"SELECT DISTINCT u.id user_id,u.email,u.full_name FROM conference_attendance ca JOIN users u ON u.id=ca.user_id WHERE ca.conference_id=? AND u.status<>'deactivated' AND u.anonymized_at IS NULL",
            'committee_members'=>"SELECT DISTINCT u.id user_id,u.email,u.full_name FROM committee_members cmem JOIN committees c ON c.id=cmem.committee_id JOIN users u ON u.id=cmem.user_id WHERE c.conference_id=? AND cmem.user_id IS NOT NULL AND u.status<>'deactivated' AND u.anonymized_at IS NULL",
            'session_chairs'=>"SELECT u.id user_id,u.email,u.full_name FROM conference_members cm JOIN users u ON u.id=cm.user_id WHERE cm.conference_id=? AND cm.status='active' AND cm.role_code='session_chair' AND u.status<>'deactivated' AND u.anonymized_at IS NULL",
            'speakers'=>"SELECT DISTINCT u.id user_id,u.email,u.full_name FROM (SELECT ? cid) x JOIN users u ON u.id IN (SELECT cs.user_id FROM conference_speakers cs WHERE cs.conference_id=x.cid AND cs.user_id IS NOT NULL UNION SELECT p.presenter_user_id FROM presentations p WHERE p.conference_id=x.cid AND p.presenter_user_id IS NOT NULL AND p.status<>'cancelled') WHERE u.status<>'deactivated' AND u.anonymized_at IS NULL",
            'staff'=>"SELECT u.id user_id,u.email,u.full_name FROM conference_members cm JOIN users u ON u.id=cm.user_id WHERE cm.conference_id=? AND cm.status='active' AND cm.role_code='staff' AND u.status<>'deactivated' AND u.anonymized_at IS NULL",
            default=>throw new \InvalidArgumentException('Unknown recipient group.'),
        };
    }

    private static function parseGroups(mixed $value): array
    {
        if(is_string($value))$value=json_decode($value,true);
        return is_array($value)?$value:[];
    }

    private static function recipients(Connection $db,string $conference,array $groups): array
    {
        $byEmail=[];
        foreach($groups as $group){if(!in_array($group,self::GROUPS,true))continue;
            foreach($db->query(self::groupSql($group),[$conference]) as $row){$key=strtolower((string)$row['email']);$existing=$byEmail[$key]??null;if($existing===null||(!$existing['user_id']&&$row['user_id']))$byEmail[$key]=$row;}
        }
        return array_values($byEmail);
    }

    private static function quota(Connection $db): array
    {
        $row=$db->first("SELECT COUNT(*) c FROM email_logs WHERE status IN ('queued','sending','sent') AND queued_at>=UTC_DATE()")??['c'=>0];$used=(int)$row['c'];
        return ['daily_limit'=>self::LIMIT,'used_today'=>$used,'remaining_today'=>max(0,self::LIMIT-$used)];
    }

    private static function conference(Connection $db,string $id): array
    {
        $row=$db->first('SELECT id,name,slug FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$id]);
        if(!$row)throw new NotFoundError('This conference does not exist.');return $row;
    }

    private static function decodeGroups(mixed $value): array{return self::parseGroups($value);}

    public static function previewRecipients(string $conference,array $groups): array
    {
        $db=Db::pool();$people=self::recipients($db,$conference,$groups);$quota=self::quota($db);
        return ['count'=>count($people),'preview'=>array_map(static fn($r)=>['name'=>$r['full_name'],'email'=>$r['email']],array_slice($people,0,25)),...$quota];
    }

    private static function sanitizer(): HtmlSanitizer
    {
        $c=(new HtmlSanitizerConfig())->withMaxInputLength(100000);
        foreach(['p','br','strong','em','a','ul','ol','li','h2','h3'] as $tag)$c=$c->allowElement($tag,$tag==='a'?['href']:[]);
        return new HtmlSanitizer($c->allowLinkSchemes(['http','https','mailto']));
    }

    private static function escape(mixed $value): string{return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function renderHtml(string $tpl,array $data): string
    {
        return preg_replace_callback('/\{\{(\w+)\}\}/',static fn($m)=>array_key_exists($m[1],$data)&&$data[$m[1]]!==null?self::escape($data[$m[1]]):$m[0],$tpl)??$tpl;
    }
    private static function wrap(string $body): string
    {
        return "<!doctype html>\n<html>\n  <body style=\"margin:0;padding:0;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;\">\n    <table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"background:#f4f4f5;padding:24px 0;\">\n      <tr>\n        <td align=\"center\">\n          <table role=\"presentation\" width=\"100%\" style=\"max-width:560px;background:#ffffff;border-radius:8px;overflow:hidden;\">\n            <tr>\n              <td style=\"background:#2747A0;color:#ffffff;padding:16px 24px;font-size:16px;font-weight:bold;\">Conference CMS</td>\n            </tr>\n            <tr>\n              <td style=\"padding:24px;color:#18181b;font-size:14px;line-height:1.6;\">$body</td>\n            </tr>\n            <tr>\n              <td style=\"padding:16px 24px;color:#71717a;font-size:12px;border-top:1px solid #e4e4e7;\">\n                This is an automated message from Conference CMS. Please do not reply.\n              </td>\n            </tr>\n          </table>\n        </td>\n      </tr>\n    </table>\n  </body>\n</html>";
    }

    private static function firstName(string $name): string{return preg_split('/\s+/',trim($name))[0]??$name;}
    private static function sampleName(string $conference): string
    {
        $r=Db::pool()->first("SELECT u.full_name FROM registrations r JOIN users u ON u.id=r.user_id WHERE r.conference_id=? AND r.status<>'cancelled' ORDER BY (r.status='confirmed') DESC,r.registered_at ASC LIMIT 1",[$conference]);
        $n=trim((string)($r['full_name']??''));return $n!==''?$n:'Recipient Name';
    }

    public static function previewContent(string $conferenceId,array $input): array
    {
        $c=self::conference(Db::pool(),$conferenceId);$name=self::sampleName($conferenceId);$data=['first_name'=>self::firstName($name),'full_name'=>$name,'conference_name'=>$c['name'],'conference_url'=>rtrim((string)Env::get('APP_URL'),'/').'/c/'.$c['slug']];
        $clean=self::sanitizer()->sanitize($input['body_html']);
        return ['subject'=>EmailQueue::render($input['subject'],$data),'html'=>self::wrap(self::renderHtml($clean,$data))];
    }

    public static function list(string $conferenceId): array
    {
        $rows=Db::query("SELECT be.id,be.subject,be.status,be.recipient_groups,be.recipient_count,be.sent_at,be.created_at,u.full_name created_by_name,SUM(CASE WHEN el.status IN ('sent','delivered') THEN 1 ELSE 0 END) sent_count,SUM(CASE WHEN el.status IN ('failed','bounced') THEN 1 ELSE 0 END) failed_count FROM bulk_emails be JOIN users u ON u.id=be.created_by LEFT JOIN bulk_email_recipients ber ON ber.bulk_email_id=be.id LEFT JOIN email_logs el ON el.id=ber.email_log_id WHERE be.conference_id=? GROUP BY be.id ORDER BY be.created_at DESC",[$conferenceId]);
        foreach($rows as &$row)$row['recipient_groups']=self::decodeGroups($row['recipient_groups']);unset($row);return $rows;
    }

    public static function detail(string $conferenceId,string $id): array
    {
        $row=Db::pool()->first('SELECT be.id,be.subject,be.body_html,be.status,be.recipient_groups,be.recipient_count,be.sent_at,be.created_at,u.full_name created_by_name FROM bulk_emails be JOIN users u ON u.id=be.created_by WHERE be.id=? AND be.conference_id=? LIMIT 1',[$id,$conferenceId]);
        if(!$row)throw new NotFoundError('This bulk email does not exist.');
        $recipients=Db::query('SELECT ber.recipient_email,ber.recipient_name,el.status delivery_status,el.error_message FROM bulk_email_recipients ber LEFT JOIN email_logs el ON el.id=ber.email_log_id WHERE ber.bulk_email_id=? ORDER BY ber.recipient_email',[$id]);
        $row['recipient_groups']=self::decodeGroups($row['recipient_groups']);
        $row['sent_count']=count(array_filter($recipients,static fn($x)=>in_array($x['delivery_status'],['sent','delivered'],true)));
        $row['failed_count']=count(array_filter($recipients,static fn($x)=>in_array($x['delivery_status'],['failed','bounced'],true)));
        $row['recipients']=$recipients;
        return $row;
    }

    private static function draft(Connection $c,string $conference,string $id): array
    {
        $r=$c->first('SELECT id,subject,body_html,recipient_groups,status FROM bulk_emails WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$id,$conference]);
        if(!$r)throw new NotFoundError('This bulk email does not exist.');$r['recipient_groups']=self::decodeGroups($r['recipient_groups']);return $r;
    }

    public static function createDraft(string $actor,string $conference,array $input): array
    {
        return Db::tx($actor,static function(Connection $c)use($actor,$conference,$input):array{
            self::conference($c,$conference);$body=self::sanitizer()->sanitize($input['body_html']);
            $c->run("INSERT INTO bulk_emails(conference_id,created_by,subject,body_html,recipient_groups,status) VALUES(?,?,?,?,?,'draft')",[$conference,$actor,$input['subject'],$body,json_encode($input['recipient_groups'],JSON_THROW_ON_ERROR)]);
            $r=$c->first('SELECT id FROM bulk_emails WHERE conference_id=? ORDER BY created_at DESC LIMIT 1',[$conference]);if(!$r)throw new \RuntimeException('Could not save this draft.');
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'bulk_email.draft_save','entityType'=>'bulk_emails','entityId'=>$r['id'],'newValues'=>['subject'=>$input['subject'],'recipient_groups'=>$input['recipient_groups']]]);
            return ['id'=>$r['id']];
        });
    }

    public static function updateDraft(string $actor,string $conference,string $id,array $input): void
    {
        Db::tx($actor,static function(Connection $c)use($actor,$conference,$id,$input):void{
            $old=self::draft($c,$conference,$id);if($old['status']!=='draft')throw new BadRequestError('This bulk email has already been sent and can no longer be edited.');
            $c->run('UPDATE bulk_emails SET subject=?,body_html=?,recipient_groups=? WHERE id=?',[$input['subject'],self::sanitizer()->sanitize($input['body_html']),json_encode($input['recipient_groups'],JSON_THROW_ON_ERROR),$id]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'bulk_email.draft_save','entityType'=>'bulk_emails','entityId'=>$id,'oldValues'=>['subject'=>$old['subject'],'recipient_groups'=>$old['recipient_groups']],'newValues'=>['subject'=>$input['subject'],'recipient_groups'=>$input['recipient_groups']]]);
        });
    }

    public static function deleteDraft(string $actor,string $conference,string $id): void
    {
        Db::tx($actor,static function(Connection $c)use($actor,$conference,$id):void{
            $old=self::draft($c,$conference,$id);if($old['status']!=='draft')throw new BadRequestError('Only a draft can be deleted — sent bulk emails stay in history.');
            $c->run('DELETE FROM bulk_emails WHERE id=?',[$id]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'bulk_email.draft_delete','entityType'=>'bulk_emails','entityId'=>$id,'oldValues'=>['subject'=>$old['subject']]]);
        });
    }

    public static function send(string $actor,string $conference,string $id): array
    {
        return Db::tx($actor,static function(Connection $c)use($actor,$conference,$id):array{
            $draft=self::draft($c,$conference,$id);if($draft['status']!=='draft')throw new BadRequestError('This bulk email has already been sent.');
            $conf=self::conference($c,$conference);$people=self::recipients($c,$conference,$draft['recipient_groups']);if(!$people)throw new BadRequestError('No one matches the chosen recipient groups.');
            $quota=self::quota($c);if(count($people)>$quota['remaining_today'])throw new BadRequestError("Sending to ".count($people)." people would exceed today's remaining email quota (".$quota['remaining_today'].' of '.self::LIMIT." left today). Choose fewer recipients or try again tomorrow.");
            foreach($people as $person){$data=['first_name'=>self::firstName($person['full_name']),'full_name'=>$person['full_name'],'conference_name'=>$conf['name'],'conference_url'=>rtrim((string)Env::get('APP_URL'),'/').'/c/'.$conf['slug'],'bulk_email_id'=>$id];
                $log=EmailQueue::queue($c,['userId'=>$person['user_id'],'conferenceId'=>$conference,'recipientEmail'=>$person['email'],'templateKey'=>'bulk_email','subject'=>EmailQueue::render($draft['subject'],$data),'templateData'=>$data,'entityType'=>'bulk_emails','entityId'=>$id]);
                $c->run('INSERT INTO bulk_email_recipients(bulk_email_id,email_log_id,user_id,recipient_email,recipient_name) VALUES(?,?,?,?,?)',[$id,$log,$person['user_id'],$person['email'],$person['full_name']]);
            }
            $c->run("UPDATE bulk_emails SET status='sent',recipient_count=?,sent_at=NOW(3) WHERE id=?",[count($people),$id]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'bulk_email.send','entityType'=>'bulk_emails','entityId'=>$id,'newValues'=>['recipient_count'=>count($people),'recipient_groups'=>$draft['recipient_groups']]]);
            return ['recipient_count'=>count($people)];
        });
    }

    public static function sendTest(string $actor,string $conference,string $id): void
    {
        Db::tx($actor,static function(Connection $c)use($actor,$conference,$id):void{
            $draft=self::draft($c,$conference,$id);$conf=self::conference($c,$conference);$me=$c->first('SELECT email,full_name FROM users WHERE id=? LIMIT 1',[$actor]);if(!$me)throw new NotFoundError('Your account could not be found.');
            $data=['first_name'=>self::firstName($me['full_name']),'full_name'=>$me['full_name'],'conference_name'=>$conf['name'],'conference_url'=>rtrim((string)Env::get('APP_URL'),'/').'/c/'.$conf['slug'],'bulk_email_id'=>$id];
            EmailQueue::queue($c,['userId'=>$actor,'conferenceId'=>$conference,'recipientEmail'=>$me['email'],'templateKey'=>'bulk_email','subject'=>'[Test] '.EmailQueue::render($draft['subject'],$data),'templateData'=>$data,'entityType'=>'bulk_emails','entityId'=>$id]);
        });
    }
}
