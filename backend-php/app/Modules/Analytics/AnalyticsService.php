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

    /** Longest chart range. Every series holds one entry per day, so 0001-01-01..9999-12-31 built ~3.6M entries per
     *  series and exhausted the worker's memory (code review audit, CR-15). */
    public const MAX_RANGE_DAYS = 1096;

    private static function assertRange(string $from,string $to):void
    {
        $days=(int)round((strtotime($to.' 00:00:00 UTC')-strtotime($from.' 00:00:00 UTC'))/86400);
        if($days>self::MAX_RANGE_DAYS)throw new \App\Core\BadRequestError('Choose a date range of at most 3 years.',['from'=>'Choose a date range of at most 3 years.']);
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
        self::assertRange($from,$to);
        $acceptance=Db::query("SELECT sd.decision,COUNT(*) AS count FROM submission_decisions sd JOIN submissions s ON s.id=sd.submission_id WHERE s.conference_id=? AND s.deleted_at IS NULL AND sd.stage='abstract' GROUP BY sd.decision",[$id]);
        $accepted=0;$decided=0;foreach($acceptance as $r){$n=(int)$r['count'];$decided+=$n;if($r['decision']==='accepted')$accepted+=$n;}
        $review=Db::query("SELECT SUM(CASE WHEN status IN ('assigned','in_progress') THEN 1 ELSE 0 END) AS assigned,SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) AS submitted,SUM(CASE WHEN status IN ('assigned','in_progress') AND due_at<NOW(3) THEN 1 ELSE 0 END) AS overdue FROM review_assignments WHERE conference_id=?",[$id])[0]??[];
        $avg=Db::query("SELECT t.name,AVG(r.overall_score) AS avg_score FROM conference_tracks t LEFT JOIN submissions s ON s.track_id=t.id AND s.deleted_at IS NULL LEFT JOIN review_assignments ra ON ra.submission_id=s.id LEFT JOIN reviews r ON r.assignment_id=ra.id AND r.status='submitted' WHERE t.conference_id=? GROUP BY t.id,t.name ORDER BY t.display_order,t.name",[$id]);
        $track=Db::query("SELECT t.name,COUNT(s.id) AS count FROM conference_tracks t LEFT JOIN submissions s ON s.track_id=t.id AND s.deleted_at IS NULL AND s.status<>'draft' WHERE t.conference_id=? GROUP BY t.id,t.name ORDER BY t.display_order,t.name",[$id]);
        $categories=Db::query("SELECT rc.name,COUNT(r.id) AS count FROM registration_categories rc LEFT JOIN registrations r ON r.category_id=rc.id AND r.status<>'cancelled' WHERE rc.conference_id=? GROUP BY rc.id,rc.name ORDER BY rc.display_order,rc.name",[$id]);
        $range=Timezone::localDateRangeToUtc($conf['start_date'],$conf['end_date'],$zone);$checkins=Db::query('SELECT checked_in_at FROM conference_attendance WHERE conference_id=? AND voided_at IS NULL AND checked_in_at BETWEEN ? AND ?',[$id,$range['startUtc'],$range['endUtc']]);$hours=array_fill(0,24,0);$fmt=new \IntlDateFormatter('en-US',\IntlDateFormatter::NONE,\IntlDateFormatter::NONE,$zone,\IntlDateFormatter::GREGORIAN,'HH');
        foreach($checkins as $r){$h=(int)$fmt->format(self::stamp($r['checked_in_at']))%24;$hours[$h]++;}
        $confirmed=(int)(Db::query("SELECT COUNT(*) AS count FROM registrations WHERE conference_id=? AND status='confirmed'",[$id])[0]['count']??0);
        $checked=(int)(Db::query('SELECT COUNT(DISTINCT registration_id) AS count FROM conference_attendance WHERE conference_id=? AND voided_at IS NULL AND attendance_date<=?',[$id,$today])[0]['count']??0);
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

    private static function platformSeries(string $from,string $to,array $counts):array
    {
        $out=[];
        for($date=$from;$date<=$to;$date=Timezone::addDaysToDateKey($date,1))$out[]=['date'=>$date,'count'=>$counts[$date]??0];
        return $out;
    }

    private static function platformDateRange(string $from,string $to):array
    {
        return Timezone::localDateRangeToUtc($from,$to,Timezone::PLATFORM);
    }

    private static function platformCounts(string $table,string $column,string $from,string $to):array
    {
        $range=self::platformDateRange($from,$to);
        $rows=Db::query("SELECT $column AS at FROM $table WHERE $column BETWEEN ? AND ?",[$range['startUtc'],$range['endUtc']]);
        $counts=[];
        foreach($rows as $row){$key=Timezone::localDateKey(Timezone::PLATFORM,self::stamp($row['at']));$counts[$key]=($counts[$key]??0)+1;}
        return self::platformSeries($from,$to,$counts);
    }

    /** Port of getPlatformAnalytics; all buckets use the platform's Kathmandu-local date range. */
    public static function platform(array $input):array
    {
        $to=$input['to']??Timezone::localDateKey(Timezone::PLATFORM);
        $from=$input['from']??Timezone::addDaysToDateKey($to,-29);
        self::assertRange($from,$to);
        $range=['from'=>$from,'to'=>$to];
        $conferenceRows=Db::query('SELECT status AS name,COUNT(*) AS count FROM conferences WHERE deleted_at IS NULL GROUP BY status ORDER BY status');
        $conferences=array_map(static fn($row)=>['name'=>$row['name'],'count'=>(int)$row['count']],$conferenceRows);
        $users=self::platformCounts('users','created_at',$from,$to);

        $dateRange=self::platformDateRange($from,$to);
        $emailRows=Db::query('SELECT queued_at,status FROM email_logs WHERE queued_at BETWEEN ? AND ?',[$dateRange['startUtc'],$dateRange['endUtc']]);
        $sent=[];$failed=[];
        foreach($emailRows as $row){
            $date=Timezone::localDateKey(Timezone::PLATFORM,self::stamp($row['queued_at']));
            if(in_array($row['status'],['sent','delivered'],true))$sent[$date]=($sent[$date]??0)+1;
            elseif(in_array($row['status'],['failed','bounced'],true))$failed[$date]=($failed[$date]??0)+1;
        }
        $days=self::platformSeries($from,$to,[]);
        $emails=array_map(static fn($day)=>['date'=>$day['date'],'sent'=>$sent[$day['date']]??0,'failed'=>$failed[$day['date']]??0],$days);

        $suggestionRange=self::platformDateRange($from,$to);
        $suggestionRows=Db::query('SELECT created_at FROM suggestions WHERE created_at BETWEEN ? AND ?',[$suggestionRange['startUtc'],$suggestionRange['endUtc']]);
        $weeks=[];
        foreach($suggestionRows as $row){$local=Timezone::localDateKey(Timezone::PLATFORM,self::stamp($row['created_at']));$week=Timezone::weekStartKey($local);$weeks[$week]=($weeks[$week]??0)+1;}
        ksort($weeks,SORT_STRING);
        $suggestions=array_map(static fn($week,$count)=>['week_start'=>$week,'count'=>$count],array_keys($weeks),array_values($weeks));
        return ['range'=>$range,'conferences_by_status'=>$conferences,'users_over_time'=>$users,'emails_per_day'=>$emails,'suggestions_per_week'=>$suggestions];
    }
}
