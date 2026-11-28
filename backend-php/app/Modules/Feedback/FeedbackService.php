<?php

declare(strict_types=1);

namespace App\Modules\Feedback;

use App\Db\Db;

final class FeedbackService
{
    public static function mine(string $user):array
    {
        $rows=Db::query('SELECT fs.id,fs.conference_id,c.name AS conference_name,c.slug AS conference_slug,fs.title,fs.closes_at,
                EXISTS(SELECT 1 FROM feedback_responses fr WHERE fr.survey_id=fs.id AND fr.user_id=?) AS responded
            FROM feedback_surveys fs JOIN conferences c ON c.id=fs.conference_id AND c.deleted_at IS NULL
            WHERE fs.is_open=TRUE AND fs.opens_at<=NOW(3) AND fs.closes_at>NOW(3) ORDER BY fs.closes_at',[$user]);
        $out=[];
        foreach($rows as $row){$eligible=Db::query("SELECT 1 FROM (
                SELECT ca.user_id FROM conference_attendance ca WHERE ca.conference_id=?
                UNION SELECT sc.user_id FROM session_chairs sc JOIN conference_sessions s ON s.id=sc.session_id WHERE s.conference_id=? AND s.status<>'cancelled'
                UNION SELECT sa.user_id FROM submission_authors sa JOIN presentations p ON p.submission_id=sa.submission_id WHERE p.conference_id=? AND p.status<>'cancelled' AND sa.user_id IS NOT NULL
                UNION SELECT p.presenter_user_id FROM presentations p WHERE p.conference_id=? AND p.status<>'cancelled' AND p.presenter_user_id IS NOT NULL
            ) e WHERE e.user_id=? LIMIT 1",[$row['conference_id'],$row['conference_id'],$row['conference_id'],$row['conference_id'],$user]);
            if(!$eligible)continue;$row['closes_at']=$row['closes_at'] instanceof \DateTimeInterface?$row['closes_at']->format('Y-m-d\TH:i:s.v\Z'):(string)$row['closes_at'];$row['responded']=(bool)$row['responded'];unset($row['id']);$out[]=$row;}
        return $out;
    }
}
