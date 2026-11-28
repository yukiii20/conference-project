<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;

/** Batched registered-Audience schedule-change email delivery (15-minute window). */
final class ScheduleChangeEmails
{
    public static function run(?string $onlyConference = null): array
    {
        $sql = 'SELECT conference_id FROM schedule_changes WHERE emailed_at IS NULL';
        $params = [];
        if ($onlyConference !== null) {
            $sql .= ' AND conference_id = ?';
            $params[] = $onlyConference;
        }
        $sql .= ' GROUP BY conference_id HAVING MIN(created_at) <= NOW(3) - INTERVAL 15 MINUTE';
        $ids = array_column(Db::query($sql, $params), 'conference_id');
        $emails = 0;
        foreach ($ids as $conference) {
            $emails += self::sendConference((string) $conference);
        }
        return ['conferences' => count($ids), 'emails' => $emails];
    }

    private static function sendConference(string $conference):int
    {
        $conn=Db::connection();
        try{
            $conn->begin();$conn->run('SET @app_user_id=NULL');
            $changes=$conn->query('SELECT id,summary FROM schedule_changes WHERE conference_id=? AND emailed_at IS NULL ORDER BY id FOR UPDATE SKIP LOCKED',[$conference]);
            if($changes===[]){$conn->rollback();return 0;}
            $row=$conn->first('SELECT c.code,c.name,c.slug,COALESCE(cs.schedule_change_emails,TRUE) AS emails_on FROM conferences c LEFT JOIN conference_settings cs ON cs.conference_id=c.id WHERE c.id=? LIMIT 1',[$conference]);
            $queued=0;
            if($row&&\App\Core\Js::truthy($row['emails_on'])){
                $recipients=$conn->query("SELECT DISTINCT u.id AS user_id,u.full_name,u.email FROM registrations r JOIN users u ON u.id=r.user_id
                    JOIN conference_members cm ON cm.conference_id=r.conference_id AND cm.user_id=r.user_id AND cm.role_code='attendee' AND cm.status='active'
                    WHERE r.conference_id=? AND r.status='confirmed'",[$conference]);
                $template=$conn->first("SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key='audience_schedule_changed' LIMIT 1");
                $subjectTemplate=$template['subject']??'[{{conference_code}}] Programme changes';
                $changesText=implode("\n",array_map(static fn($change)=>'• '.$change['summary'],$changes));
                foreach($recipients as $recipient){$data=['full_name'=>$recipient['full_name'],'conference_code'=>$row['code'],'conference_name'=>$row['name'],
                    'changes'=>$changesText,'programme_url'=>(string)Env::get('APP_URL').'/portal/programme'];
                    EmailQueue::queue($conn,['userId'=>$recipient['user_id'],'conferenceId'=>$conference,'recipientEmail'=>$recipient['email'],
                        'templateKey'=>'audience_schedule_changed','subject'=>EmailQueue::render($subjectTemplate,$data),'templateData'=>$data,
                        'entityType'=>'schedule_changes','entityId'=>(string)$changes[count($changes)-1]['id']]);$queued++;}
            }
            $ids=array_column($changes,'id');$conn->run('UPDATE schedule_changes SET emailed_at=NOW(3) WHERE id IN (?)',[$ids]);
            $conn->commit();return $queued;
        }catch(\Throwable $e){$conn->rollback();throw $e;}
        finally{try{$conn->run('SET @app_user_id=NULL');Db::release($conn);}catch(\Throwable){}}
    }
}
