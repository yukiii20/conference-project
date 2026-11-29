<?php

declare(strict_types=1);

namespace App\Modules\Schedule;

use App\Core\NotFoundError;
use App\Db\Db;
use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;

/** Small vector-text PDF writer using the PDF standard Helvetica font. */
final class ProgrammePdf
{
    private static function winAnsi(string $text): string
    {
        try {
            $encoded = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);
        } catch (\Throwable) {
            $encoded = false;
        }
        return $encoded === false ? mb_convert_encoding($text, 'Windows-1252', 'UTF-8') : $encoded;
    }

    private static function pdfText(string $encoded): string
    {
        return str_replace(['\\','(',')'],['\\\\','\\(','\\)'],$encoded);
    }

    private static function instant(mixed $value):DateTimeImmutable
    {return $value instanceof \DateTimeInterface?DateTimeImmutable::createFromInterface($value):new DateTimeImmutable((string)$value,new DateTimeZone('UTC'));}

    private static function drawText(array &$lines,string $text,int $size,float $y,array $rgb=[0,0,0],bool $center=false):void
    {
        $encoded=self::winAnsi($text);$escaped=self::pdfText($encoded);
        $x=$center?max(50,297.64-strlen($encoded)*$size*0.25):50;$color=implode(' ',array_map(static fn($v)=>number_format($v/255,3,'.',''),$rgb));
        $lines[]="BT {$color} rg /F1 {$size} Tf 1 0 0 1 ".number_format($x,2,'.','').' '.number_format($y,2,'.','')." Tm ({$escaped}) Tj ET";
    }

    public static function generate(string $conferenceId):string
    {
        $conference=Db::pool()->first('SELECT name,timezone FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conferenceId]);
        if(!$conference)throw new NotFoundError('This conference does not exist.');
        $sessions=ScheduleService::getPublicSchedule($conferenceId);$pages=[];$lines=[];$y=792;$currentDay='';
        $dayFmt=new IntlDateFormatter('en-GB',IntlDateFormatter::FULL,IntlDateFormatter::NONE,$conference['timezone'],IntlDateFormatter::GREGORIAN,'EEEE, d MMMM y');
        $timeFmt=new IntlDateFormatter('en-GB',IntlDateFormatter::NONE,IntlDateFormatter::NONE,$conference['timezone'],IntlDateFormatter::GREGORIAN,'HH:mm');
        self::drawText($lines,$conference['name'],20,$y,[0,0,0],true);$y-=25;self::drawText($lines,'Programme',14,$y,[85,85,85],true);$y-=45;
        $line=static function(string $text,int $font,float &$cursor,array &$commands,array $rgb=[0,0,0])use(&$pages){foreach(explode("\n",wordwrap($text,90,"\n",true)) as $part){if($cursor<45){$pages[]=$commands;$commands=[];$cursor=792;}self::drawText($commands,$part,$font,$cursor,$rgb);$cursor-=max(12,$font+3);}};
        foreach($sessions as $s){$start=self::instant($s['starts_at']);$end=self::instant($s['ends_at']);$day=$dayFmt->format($start);
            if($day!==$currentDay){$currentDay=$day;$line($day,15,$y,$lines,[26,26,26]);$y-=4;}
            $room=$s['room']['name']??'';$line($timeFmt->format($start).' - '.$timeFmt->format($end).'  '.$s['title'].($room?'  ('.$room.')':''),11,$y,$lines);
            if($s['chairs'])$line('Chair: '.implode(', ',array_column($s['chairs'],'full_name')),9,$y,$lines,[85,85,85]);
            foreach($s['presentations'] as $p){$who=$p['authors']&&count($p['authors'])?implode(', ',$p['authors']):($p['speaker_name']??'');$line('  - '.$p['title'].($who?' — '.$who:''),9,$y,$lines,[51,51,51]);}
            $y-=10;
        }
        if(!$sessions)$line('The programme has not been published yet.',12,$y,$lines);
        $pages[]=$lines;
        $objects=[];$objects[1]='<< /Type /Catalog /Pages 2 0 R >>';$objects[3]='<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';$pageRefs=[];$n=count($pages);
        foreach($pages as $i=>$commands){$pageId=4+$i*2;$streamId=$pageId+1;$pageRefs[]="$pageId 0 R";$content=implode("\n",array_filter($commands,static fn($v)=>is_string($v)));$objects[$pageId]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] /Resources << /Font << /F1 3 0 R >> >> /Contents '.$streamId.' 0 R >>';$objects[$streamId]='<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream";}
        $objects[2]='<< /Type /Pages /Kids ['.implode(' ',$pageRefs).'] /Count '.$n.' >>';$infoId=4+$n*2;$objects[$infoId]='<< /Author () /Creator (PDFKit) /Producer (PDFKit) /Subject () >>';ksort($objects);
        $pdf="%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";$offsets=[0];$max=max(array_keys($objects));
        for($i=1;$i<=$max;$i++){$offsets[$i]=strlen($pdf);$pdf.="$i 0 obj\n".($objects[$i]??'null')."\nendobj\n";}
        $xref=strlen($pdf);$pdf.="xref\n0 ".($max+1)."\n0000000000 65535 f \n";for($i=1;$i<=$max;$i++)$pdf.=sprintf('%010d 00000 n ',$offsets[$i])."\n";
        return $pdf."trailer\n<< /Size ".($max+1)." /Root 1 0 R /Info {$infoId} 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }
}
