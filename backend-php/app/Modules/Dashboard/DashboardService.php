<?php

declare(strict_types=1);

namespace App\Modules\Dashboard;

use App\Db\Db;

final class DashboardService
{
    private const ACCEPTED = ['accepted','full_paper_pending','full_paper_submitted','final_approved','scheduled','presented','completed'];

    public static function get(string $conference): array
    {
        $statusRows=Db::query('SELECT status,COUNT(*) AS count FROM submissions WHERE conference_id=? AND deleted_at IS NULL GROUP BY status',[$conference]);
        $statuses=[];foreach($statusRows as $r)$statuses[$r['status']]=(int)$r['count'];
        $review=Db::query("SELECT SUM(CASE WHEN status IN ('assigned','in_progress') THEN 1 ELSE 0 END) AS assigned,SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) AS completed FROM review_assignments WHERE conference_id=?",[$conference])[0]??[];
        $members=[];foreach(Db::query("SELECT role_code,COUNT(*) AS count FROM conference_members WHERE conference_id=? AND status='active' GROUP BY role_code",[$conference]) as $r)$members[$r['role_code']]=(int)$r['count'];
        $deadline=Db::query('SELECT deadline_type,COALESCE(closes_at,opens_at) AS at FROM conference_deadlines WHERE conference_id=? AND COALESCE(closes_at,opens_at)>=NOW(3) ORDER BY at ASC LIMIT 1',[$conference])[0]??null;
        if($deadline){$at=$deadline['at'] instanceof \DateTimeInterface?$deadline['at']->getTimestamp():strtotime((string)$deadline['at']);$deadline=['deadline_type'=>$deadline['deadline_type'],'at'=>$deadline['at'],'days'=>(int)ceil(($at-microtime(true))/86400)];}
        $tracks=Db::query('SELECT t.name AS track_name,COUNT(s.id) AS count FROM conference_tracks t LEFT JOIN submissions s ON s.track_id=t.id AND s.deleted_at IS NULL AND s.status<>\'draft\' WHERE t.conference_id=? GROUP BY t.id,t.name ORDER BY t.display_order',[$conference]);
        $count=static fn(string $sql,array $params):int=>(int)(Db::query($sql,$params)[0]['count']??0);
        $pendingRoles=$count("SELECT COUNT(*) AS count FROM role_requests WHERE conference_id=? AND status='pending'",[$conference]);
        $noReviewer=$count("SELECT COUNT(*) AS count FROM submissions s WHERE s.conference_id=? AND s.deleted_at IS NULL AND s.status='submitted' AND NOT EXISTS (SELECT 1 FROM review_assignments ra WHERE ra.submission_id=s.id AND ra.round=s.current_round AND ra.status IN ('assigned','in_progress','completed'))",[$conference]);
        $overdue=$count("SELECT COUNT(*) AS count FROM review_assignments WHERE conference_id=? AND status IN ('assigned','in_progress') AND due_at<NOW(3)",[$conference]);
        $awaiting=$count("SELECT COUNT(*) AS count FROM submissions s JOIN conference_settings cs ON cs.conference_id=s.conference_id WHERE s.conference_id=? AND s.deleted_at IS NULL AND s.status='under_review' AND (SELECT COUNT(*) FROM review_assignments ra WHERE ra.submission_id=s.id AND ra.round=s.current_round AND ra.status='completed')>=cs.reviews_required AND NOT EXISTS (SELECT 1 FROM submission_decisions sd WHERE sd.submission_id=s.id AND sd.stage='abstract' AND sd.round=s.current_round)",[$conference]);
        $registrations=$count("SELECT COUNT(*) AS count FROM registrations WHERE conference_id=? AND status<>'cancelled'",[$conference]);
        $conf=Db::query('SELECT description,logo_path,status FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conference])[0]??null;
        $deadlineCount=$count('SELECT COUNT(*) AS count FROM conference_deadlines WHERE conference_id=?',[$conference]);
        $trackCount=$count('SELECT COUNT(*) AS count FROM conference_tracks WHERE conference_id=?',[$conference]);
        $categoryCount=$count('SELECT COUNT(*) AS count FROM registration_categories WHERE conference_id=?',[$conference]);
        $certificateCount=$count('SELECT COUNT(*) AS count FROM certificate_templates WHERE conference_id=?',[$conference]);
        $pendingRegistrations=$count("SELECT COUNT(*) AS count FROM registrations WHERE conference_id=? AND status='pending'",[$conference]);
        $accepted=0;foreach(self::ACCEPTED as $s)$accepted+=$statuses[$s]??0;
        return ['submissions_by_status'=>(object)$statuses,'reviews'=>['assigned'=>(int)($review['assigned']??0),'completed'=>(int)($review['completed']??0)],'accepted_papers'=>$accepted,
            'members_by_role'=>(object)$members,'registrations'=>$registrations,'next_key_date'=>$deadline,
            'submissions_per_track'=>array_map(static fn($r)=>['track_name'=>$r['track_name'],'count'=>(int)$r['count']],$tracks),
            'needs_attention'=>['pending_role_requests'=>$pendingRoles,'submitted_no_reviewer'=>$noReviewer,'overdue_reviews'=>$overdue,'awaiting_decision'=>$awaiting,'pending_registrations'=>$pendingRegistrations,
                'deadline_within_week'=>$deadline&&$deadline['days']<=7&&$deadline['days']>=0?$deadline:null],
            'setup_checklist'=>['details_done'=>!empty(trim((string)($conf['description']??''))),'logo_done'=>!empty($conf['logo_path']??null),'key_dates_done'=>$deadlineCount>0,'tracks_done'=>$trackCount>0,
                'registration_categories_done'=>$categoryCount>0,'certificate_template_done'=>$certificateCount>0,'published'=>($conf['status']??null)!=='draft']];
    }
}
