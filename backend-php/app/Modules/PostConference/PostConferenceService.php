<?php

declare(strict_types=1);

namespace App\Modules\PostConference;

use App\Core\Env;
use App\Core\NotFoundError;
use App\Db\Db;
use App\Support\ConferenceEnded;
use App\Modules\BulkEmail\BulkEmailService;
use App\Core\ConflictError;

final class PostConferenceService
{
    private const GROUPS=['attendees_registered','all_authors','reviewers','speakers','staff'];

    public static function state(string $conference):array
    {
        $row=Db::query('SELECT id,name,slug,end_date FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conference])[0]??null;
        if(!$row)throw new NotFoundError('This conference does not exist.');
        $base=rtrim((string)Env::get('APP_URL'),'/').'/c/'.$row['slug'];
        $links=['certificates'=>rtrim((string)Env::get('APP_URL'),'/').'/portal/certificates','report'=>$base.'#archive','publication'=>$base.'#publication','archive'=>$base.'#archive'];
        $body=['<p>Dear {{first_name}},</p>','<p>Thank you for being part of {{conference_name}}. The conference has now ended.</p>','<ul>',
            '<li>Certificates: <a href="'.$links['certificates'].'">'.$links['certificates'].'</a></li>',
            '<li>Conference report: <a href="'.$links['report'].'">'.$links['report'].'</a></li>',
            '<li>Publication information: <a href="'.$links['publication'].'">'.$links['publication'].'</a></li>',
            '<li>Archive of presentations and papers: <a href="'.$links['archive'].'">'.$links['archive'].'</a></li>','</ul>',
            '<p>You can always find the conference page at <a href="{{conference_url}}">{{conference_url}}</a>.</p>','<p>With thanks,<br>The organising team</p>'];
        $rows=Db::query("SELECT be.id,be.subject,be.status,be.recipient_groups,be.recipient_count,be.sent_at,be.created_at,u.full_name AS created_by_name,
                SUM(CASE WHEN el.status IN ('sent','delivered') THEN 1 ELSE 0 END) AS sent_count,
                SUM(CASE WHEN el.status IN ('failed','bounced') THEN 1 ELSE 0 END) AS failed_count
            FROM bulk_emails be JOIN users u ON u.id=be.created_by LEFT JOIN bulk_email_recipients ber ON ber.bulk_email_id=be.id
            LEFT JOIN email_logs el ON el.id=ber.email_log_id WHERE be.conference_id=? AND be.kind='post_conference' GROUP BY be.id ORDER BY be.created_at DESC",[$conference]);
        $sent=[];foreach($rows as $email){if($email['status']!=='sent')continue;$groups=$email['recipient_groups'];if(is_string($groups))$groups=json_decode($groups,true)?:[];
            $email['recipient_groups']=is_array($groups)?$groups:(array)$groups;$email['recipient_count']=(int)$email['recipient_count'];$email['sent_count']=(string)$email['sent_count'];$email['failed_count']=(string)$email['failed_count'];$sent[]=$email;}
        $ended=ConferenceEnded::isEnded($row['end_date']);
        return ['ended'=>$ended,'end_date'=>$row['end_date'],'groups'=>self::GROUPS,'defaults'=>['subject'=>'Thank you for joining {{conference_name}}','body_html'=>implode("\n",$body),'links'=>$links],
            'sent'=>$sent,'reminder'=>$ended&&count($sent)===0];
    }

    public static function send(string $actor,string $conference,array $input):array
    {
        $row=Db::query('SELECT id,end_date FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conference])[0]??null;
        if(!$row)throw new NotFoundError('This conference does not exist.');
        if(!ConferenceEnded::isEnded($row['end_date']))throw new ConflictError('The post-conference email can be sent only after the conference has ended.');
        $previouslySent=count(self::state($conference)['sent']);
        $draft=BulkEmailService::createDraft($actor,$conference,$input);$id=$draft['id'];
        try{
            Db::tx($actor,static function(\App\Db\Connection $c)use($actor,$conference,$id,$input,$previouslySent):void{
                $c->run("UPDATE bulk_emails SET kind='post_conference' WHERE id=? AND conference_id=?",[$id,$conference]);
                \App\Support\Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'post_conference_email.send','entityType'=>'bulk_emails','entityId'=>$id,'newValues'=>['recipient_groups'=>$input['recipient_groups'],'previously_sent'=>$previouslySent]]);
            });
            $sent=BulkEmailService::send($actor,$conference,$id);
            return ['id'=>$id,'recipient_count'=>$sent['recipient_count'],'previously_sent'=>$previouslySent];
        }catch(\Throwable $error){
            try{BulkEmailService::deleteDraft($actor,$conference,$id);}catch(\Throwable){}
            throw $error;
        }
    }
}
