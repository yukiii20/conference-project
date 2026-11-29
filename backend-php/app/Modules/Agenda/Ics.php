<?php

declare(strict_types=1);

namespace App\Modules\Agenda;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/** RFC 5545 calendar serialization shared by agenda downloads and private feeds. */
final class Ics
{
    public static function escape(string $value): string
    {
        return str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ["\\\\", '\\;', '\\,', '\\n', '\\n', '\\n'], $value);
    }

    private static function instant(mixed $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) return DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'));
        return new DateTimeImmutable((string)$value, new DateTimeZone('UTC'));
    }

    private static function utcStamp(mixed $value): string { return self::instant($value)->format('Ymd\THis\Z'); }

    private static function localStamp(mixed $value,string $timezone): string
    {
        return self::instant($value)->setTimezone(new DateTimeZone($timezone))->format('Ymd\THis');
    }

    private static function offset(string $timezone,mixed $at): string
    {
        $minutes=(new DateTimeZone($timezone))->getOffset(self::instant($at))/60;$sign=$minutes<0?'-':'+';$minutes=abs((int)$minutes);
        return $sign.str_pad((string)intdiv($minutes,60),2,'0',STR_PAD_LEFT).str_pad((string)($minutes%60),2,'0',STR_PAD_LEFT);
    }

    private static function fold(string $line): string
    {
        preg_match_all('/./us',$line,$m);$out=[];$current='';$bytes=0;
        foreach($m[0] as $ch){$size=strlen($ch);$limit=$out===[]?75:74;if($bytes+$size>$limit){$out[]=$current;$current='';$bytes=0;}$current.=$ch;$bytes+=$size;}
        $out[]=$current;return implode("\r\n ",$out);
    }

    /** @param list<array<string,mixed>> $events */
    public static function generate(string $name,string $timezone,array $events,?int $refreshMinutes=null): string
    {
        $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));$offset=self::offset($timezone,$events[0]['starts_at']??$now);
        $lines=['BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//Conference Management System//EN','CALSCALE:GREGORIAN','METHOD:PUBLISH',
            'X-WR-CALNAME:'.self::escape($name),'X-WR-TIMEZONE:'.$timezone];
        if($refreshMinutes){$lines[]="REFRESH-INTERVAL;VALUE=DURATION:PT{$refreshMinutes}M";$lines[]="X-PUBLISHED-TTL:PT{$refreshMinutes}M";}
        array_push($lines,'BEGIN:VTIMEZONE','TZID:'.$timezone,'BEGIN:STANDARD','DTSTART:19700101T000000','TZOFFSETFROM:'.$offset,'TZOFFSETTO:'.$offset,'TZNAME:'.$offset,'END:STANDARD','END:VTIMEZONE');
        foreach($events as $event){array_push($lines,'BEGIN:VEVENT','UID:'.$event['uid'],'DTSTAMP:'.self::utcStamp($now),
            'DTSTART;TZID='.$timezone.':'.self::localStamp($event['starts_at'],$timezone),'DTEND;TZID='.$timezone.':'.self::localStamp($event['ends_at'],$timezone),
            'SUMMARY:'.self::escape($event['summary']));
            if(!empty($event['location']))$lines[]='LOCATION:'.self::escape($event['location']);
            if(!empty($event['description']))$lines[]='DESCRIPTION:'.self::escape($event['description']);
            if(!empty($event['url']))$lines[]='URL:'.$event['url'];$lines[]='END:VEVENT';}
        $lines[]='END:VCALENDAR';return implode("\r\n",array_map(self::fold(...),$lines))."\r\n";
    }
}
