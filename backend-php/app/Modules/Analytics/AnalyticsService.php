<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use App\Db\Db;
use App\Core\NotFoundError;
use App\Support\Timezone;
use DateTimeImmutable;
use DateTimeZone;

final class AnalyticsService
{
    private static function stamp(mixed $date): DateTimeImmutable
    {
        return $date instanceof \DateTimeInterface?DateTimeImmutable::createFromInterface($date):new DateTimeImmutable((string)$date,new DateTimeZone('UTC'));
    }

    private static function series(string $from,string $to,array $counts):array
    {
        $out=[];$start=new DateTimeImmutable($from,new DateTimeZone('UTC'));$end=new DateTimeImmutable($to,new DateTimeZone('UTC'));
        for($d=$start;$d<=$end;$d=$d->modify('+1 day')){$key=$d->format('Y-m-d');$out[]=['date'=>$key,'count'=>$counts[$key]??0];}return $out;
    }

    private static function countByLocalDate(string $table,string $column,string $conference,string $zone,string $from,string $to):array
    {
        $range=Timezone::localDateRangeToUtc($from,$to,$zone);$rows=Db::query("SELECT $column AS at FROM $table WHERE conference_id=? AND $column BETWEEN ? AND ?",[$conference,$range['startUtc'],$range['endUtc']]);$counts=[];
        foreach($rows as $row){$key=Timezone::localDateKey($zone,self::stamp($row['at']));$counts[$key]=($counts[$key]??0)+1;}return self::series($from,$to,$counts);
    }

    public static function conference(string $id,array $input):array
    {
        $conf=Db::query('SELECT timezone,start_date,end_date FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$id])[0]??null;
        if(!$conf)throw new NotFoundError('This conference does not exist.');
        $zone=$conf['timezone'];$today=Timezone::localDateKey($zone);$to=$input['to']??$today;$from=$input['from']??Timezone::addDaysToDateKey($to,-29);
        $acceptance=Db::query("SELECT sd.decision,COUNT(*) AS count FROM submission_decisions sd JOIN submissions s ON s.id=sd.submission_id WHERE s.conference_id=? AND s.deleted_at IS NULL AND sd.stage='abstract' GROUP BY sd.decision",[$id]);
        $accepted=0;$decided=0;foreach($acceptance as $r){$n=(int)$r['count'];$decided+=$n;if($r['decision']==='accepted')$accepted+=$n;}
        $review=Db::query("SELECT SUM(CASE WHEN status IN ('assigned','in_progress') THEN 1 ELSE 0 END) AS assigned,SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) AS submitted,SUM(CASE WHEN status IN ('assigned','in_progress') AND due_at<NOW(3) THEN 1 ELSE 0 END) AS overdue FROM review_assignments WHERE conference_id=?",[$id])[0]??[];
        $avg=Db::query("SELECT t.name,AVG(r.overall_score) AS avg_score FROM conference_tracks t LEFT JOIN submissions s ON s.track_id=t.id AND s.deleted_at IS NULL LEFT JOIN review_assignments ra ON ra.submission_id=s.id LEFT JOIN reviews r ON r.assignment_id=ra.id AND r.status='submitted' WHERE t.conference_id=? GROUP BY t.id,t.name ORDER BY t.display_order,t.name",[$id]);
        $track=Db::query("SELECT t.name,COUNT(s.id) AS count FROM conference_tracks t LEFT JOIN submissions s ON s.track_id=t.id AND s.deleted_at IS NULL AND s.status<>'draft' WHERE t.conference_id=? GROUP BY t.id,t.name ORDER BY t.display_order,t.name",[$id]);
        $categories=Db::query("SELECT rc.name,COUNT(r.id) AS count FROM registration_categories rc LEFT JOIN registrations r ON r.category_id=rc.id AND r.status<>'cancelled' WHERE rc.conference_id=? GROUP BY rc.id,rc.name ORDER BY rc.display_order,rc.name",[$id]);
        $range=Timezone::localDateRangeToUtc($conf['start_date'],$conf['end_date'],$zone);$checkins=Db::query('SELECT checked_in_at FROM conference_attendance WHERE conference_id=? AND checked_in_at BETWEEN ? AND ?',[$id,$range['startUtc'],$range['endUtc']]);$hours=array_fill(0,24,0);$fmt=new \IntlDateFormatter('en-US',\IntlDateFormatter::NONE,\IntlDateFormatter::NONE,$zone,\IntlDateFormatter::GREGORIAN,'HH');
        foreach($checkins as $r){$h=(int)$fmt->format(self::stamp($r['checked_in_at']))%24;$hours[$h]++;}
        $confirmed=(int)(Db::query("SELECT COUNT(*) AS count FROM registrations WHERE conference_id=? AND status='confirmed'",[$id])[0]['count']??0);
        $checked=(int)(Db::query('SELECT COUNT(DISTINCT registration_id) AS count FROM conference_attendance WHERE conference_id=? AND attendance_date<=?',[$id,$today])[0]['count']??0);
        return ['range'=>['from'=>$from,'to'=>$to],
            'submissions_per_day'=>self::countByLocalDate('submissions','submitted_at',$id,$zone,$from,$to),
            'submissions_per_track'=>array_map(static fn($r)=>['name'=>$r['name'],'count'=>(int)$r['count']],$track),
            'acceptance_rate'=>['numerator'=>$accepted,'denominator'=>$decided,'rate'=>$decided?$accepted/$decided:0],
            'review_progress'=>['assigned'=>(int)($review['assigned']??0),'submitted'=>(int)($review['submitted']??0),'overdue'=>(int)($review['overdue']??0)],
            'avg_review_score_per_track'=>array_map(static fn($r)=>['name'=>$r['name'],'avg_score'=>$r['avg_score']===null?null:(float)$r['avg_score']],$avg),
            'registrations_over_time'=>self::countByLocalDate('registrations','registered_at',$id,$zone,$from,$to),
            'registrations_by_category'=>array_map(static fn($r)=>['name'=>$r['name'],'count'=>(int)$r['count']],$categories),
            'checkins_per_hour'=>array_map(static fn($h,$n)=>['hour'=>$h,'count'=>$n],array_keys($hours),array_values($hours)),
            'attendance_rate'=>['numerator'=>$checked,'denominator'=>$confirmed,'rate'=>$confirmed?$checked/$confirmed:0]];
    }
}
