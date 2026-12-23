<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Db\Db;
use App\Support\Timezone;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class ReportService
{
    /** @return array{0:list<string>,1:list<array<int,mixed>>} */
    private static function data(string $kind, string $conference, bool $confidential): array
    {
        return match ($kind) {
            'submissions' => self::submissions($conference),
            'reviews' => self::reviews($conference, $confidential),
            'members' => self::members($conference),
            'committees' => self::committees($conference),
            'registrations' => self::registrations($conference),
            'attendance' => self::attendance($conference),
        };
    }

    private static function submissions(string $id): array
    {
        $rows=Db::query("SELECT s.submission_code,s.title,t.name track_name,s.status,
            (SELECT GROUP_CONCAT(sa.full_name ORDER BY sa.author_order SEPARATOR '; ') FROM submission_authors sa WHERE sa.submission_id=s.id) authors,
            (SELECT AVG(r.overall_score) FROM reviews r JOIN review_assignments ra ON ra.id=r.assignment_id WHERE ra.submission_id=s.id AND r.status='submitted') avg_score,
            (SELECT sd.decision FROM submission_decisions sd WHERE sd.submission_id=s.id AND sd.stage='abstract' ORDER BY sd.round DESC LIMIT 1) decision
            FROM submissions s JOIN conference_tracks t ON t.id=s.track_id WHERE s.conference_id=? AND s.deleted_at IS NULL AND s.status<>'draft' ORDER BY s.submission_code",[$id]);
        $out=[];foreach($rows as $r)$out[]=[$r['submission_code']??'',$r['title'],$r['track_name'],$r['status'],$r['authors']??'',($r['avg_score']??null)===null?'':number_format((float)$r['avg_score'],2,'.',''),$r['decision']??''];
        return [['Code','Title','Track','Status','Authors','Average score','Decision'],$out];
    }

    private static function reviews(string $id,bool $confidential):array
    {
        $rows=Db::query("SELECT s.submission_code,s.title,u.full_name reviewer_name,r.originality,r.quality,r.relevance,r.methodology,r.overall_score,r.confidence,r.recommendation,r.confidential_comments
            FROM reviews r JOIN review_assignments ra ON ra.id=r.assignment_id JOIN submissions s ON s.id=ra.submission_id JOIN users u ON u.id=ra.reviewer_id
            WHERE ra.conference_id=? AND r.status='submitted' ORDER BY s.submission_code",[$id]);
        $header=['Paper code','Title','Reviewer','Originality','Quality','Relevance','Methodology','Overall score','Confidence','Recommendation'];if($confidential)$header[]='Confidential comments';
        $out=[];foreach($rows as $r){$v=[$r['submission_code']??'',$r['title'],$confidential?$r['reviewer_name']:'Reviewer',$r['originality']??'',$r['quality']??'',$r['relevance']??'',$r['methodology']??'',$r['overall_score']??'',$r['confidence']??'',$r['recommendation']??''];if($confidential)$v[]=$r['confidential_comments']??'';$out[]=$v;}
        return [$header,$out];
    }

    private static function members(string $id):array
    {
        $rows=Db::query('SELECT u.full_name,u.email,cm.role_code,cm.status,cm.created_at FROM conference_members cm JOIN users u ON u.id=cm.user_id WHERE cm.conference_id=? ORDER BY u.full_name',[$id]);
        $out=[];foreach($rows as $r)$out[]=[$r['full_name'],$r['email'],$r['role_code'],$r['status'],$r['created_at']];
        return [['Name','Email','Role','Status','Joined'],$out];
    }

    private static function committees(string $id):array
    {
        $rows=Db::query('SELECT c.name committee_name,c.committee_type,COALESCE(u.full_name,cm.display_name) member_name,cm.member_role,cm.affiliation,cm.country FROM committees c JOIN committee_members cm ON cm.committee_id=c.id LEFT JOIN users u ON u.id=cm.user_id WHERE c.conference_id=? ORDER BY c.display_order,cm.display_order',[$id]);
        $out=[];foreach($rows as $r)$out[]=[$r['committee_name'],$r['committee_type'],$r['member_name'],$r['member_role'],$r['affiliation']??'',$r['country']??''];
        return [['Committee','Type','Member','Role','Affiliation','Country'],$out];
    }

    private static function timezone(string $id):string
    {return Db::query('SELECT timezone FROM conferences WHERE id=? LIMIT 1',[$id])[0]['timezone']??'UTC';}

    private static function localDateTime(mixed $value,string $zone):string
    {
        if(!$value)return '';
        try{$d=$value instanceof DateTimeInterface?DateTimeImmutable::createFromInterface($value):new DateTimeImmutable((string)$value,new DateTimeZone('UTC'));return $d->setTimezone(new DateTimeZone($zone))->format('Y-m-d H:i');}catch(\Throwable){return '';}
    }

    private static function registrations(string $id):array
    {
        $zone=self::timezone($id);$rows=Db::query("SELECT r.registration_number,u.full_name,u.email,rc.name category_name,r.status,r.amount_due,r.currency,r.registered_at,r.confirmed_at,r.cancelled_at,
            (SELECT COUNT(*) FROM conference_attendance ca WHERE ca.registration_id=r.id AND ca.voided_at IS NULL) days_attended,(SELECT COUNT(*) FROM session_attendance sa WHERE sa.registration_id=r.id AND sa.voided_at IS NULL) sessions_attended
            FROM registrations r JOIN users u ON u.id=r.user_id JOIN registration_categories rc ON rc.id=r.category_id WHERE r.conference_id=? ORDER BY r.registered_at",[$id]);
        $header=['Registration no.','Name','Email','Category','Status','Amount due','Currency','Registered','Confirmed','Cancelled','Days attended','Sessions attended'];$out=[];
        foreach($rows as $r)$out[]=[$r['registration_number'],$r['full_name'],$r['email'],$r['category_name'],$r['status'],(float)$r['amount_due'],$r['currency'],self::localDateTime($r['registered_at'],$zone),self::localDateTime($r['confirmed_at'],$zone),self::localDateTime($r['cancelled_at'],$zone),(int)$r['days_attended'],(int)$r['sessions_attended']];
        return [$header,$out];
    }

    private static function attendance(string $id):array
    {
        $zone=self::timezone($id);$rows=Db::query('SELECT ca.attendance_date,r.registration_number,u.full_name,u.email,rc.name category_name,ca.checked_in_at,ca.checked_out_at,ca.method,staff.full_name checked_in_by FROM conference_attendance ca JOIN registrations r ON r.id=ca.registration_id JOIN users u ON u.id=ca.user_id JOIN registration_categories rc ON rc.id=r.category_id LEFT JOIN users staff ON staff.id=ca.checked_in_by WHERE ca.conference_id=? AND ca.voided_at IS NULL ORDER BY ca.attendance_date,ca.checked_in_at',[$id]);
        $out=[];foreach($rows as $r)$out[]=[$r['attendance_date'],$r['registration_number'],$r['full_name'],$r['email'],$r['category_name'],self::localDateTime($r['checked_in_at'],$zone),self::localDateTime($r['checked_out_at'],$zone),$r['method']==='qr'?'QR scan':'Manual',$r['checked_in_by']??''];
        return [['Date','Registration no.','Name','Email','Category','Checked in','Checked out','Method','Checked in by'],$out];
    }

    private static function csvCell(mixed $value):string
    {
        if($value===null)$text='';elseif($value instanceof DateTimeInterface)$text=$value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');elseif(is_string($value))$text=preg_match('/^[=+\-@\t\r]/',$value)?"'".$value:$value;elseif(is_bool($value))$text=$value?'true':'false';elseif(is_array($value)||is_object($value))$text=json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'';else $text=(string)$value;
        return '"'.str_replace('"','""',$text).'"';
    }

    public static function csv(string $kind,string $id,bool $confidential):string
    {[$header,$rows]=self::data($kind,$id,$confidential);$lines=[implode(',',array_map(self::csvCell(...),$header))];foreach($rows as $row)$lines[]=implode(',',array_map(self::csvCell(...),$row));return implode("\n",$lines);}

    public static function xlsx(string $kind,string $id,bool $confidential):string
    {
        [$header,$rows]=self::data($kind,$id,$confidential);$book=new Spreadsheet();$sheet=$book->getActiveSheet();$sheet->setTitle($kind);
        foreach($header as $i=>$value)$sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($i+1).'1',$value,DataType::TYPE_STRING);
        $sheet->getStyle('1:1')->getFont()->setBold(true);
        $emptyCells=[];foreach($rows as $ri=>$row)foreach($row as $ci=>$value){$cell=Coordinate::stringFromColumnIndex($ci+1).($ri+2);if($value instanceof DateTimeInterface){$sheet->setCellValue($cell,ExcelDate::PHPToExcel($value));$sheet->getStyle($cell)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_DATE_XLSX14);}elseif($value===''){$emptyCells[]=$cell;}elseif(is_string($value)){$sheet->setCellValueExplicit($cell,$value,DataType::TYPE_STRING);}else{$sheet->setCellValue($cell,$value);}}
        foreach($header as $i=>$_)$sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i+1))->setWidth(22);
        $tmp=tempnam(sys_get_temp_dir(),'cms-report-');if($tmp===false)throw new \RuntimeException('Could not create a temporary report workbook.');
        try{(new Xlsx($book))->save($tmp);if($emptyCells)self::writeEmptyStrings($tmp,$emptyCells);$bytes=file_get_contents($tmp);return $bytes===false?'':$bytes;}finally{$book->disconnectWorksheets();@unlink($tmp);}
    }

    /** PhpSpreadsheet omits empty strings; ExcelJS preserves them as shared strings. Restore those cells for XLSX parity. */
    private static function writeEmptyStrings(string $path,array $coordinates):void
    {
        $zip=new \ZipArchive();if($zip->open($path)!==true)throw new \RuntimeException('Could not reopen the report workbook.');
        try{$strings=$zip->getFromName('xl/sharedStrings.xml');$sheetXml=$zip->getFromName('xl/worksheets/sheet1.xml');if($strings===false||$sheetXml===false)throw new \RuntimeException('Report workbook is missing expected XLSX parts.');
            $dom=new \DOMDocument();$dom->preserveWhiteSpace=false;if(!$dom->loadXML($strings,LIBXML_NONET))throw new \RuntimeException('Could not parse report workbook strings.');$xp=new \DOMXPath($dom);$xp->registerNamespace('x','http://schemas.openxmlformats.org/spreadsheetml/2006/main');$root=$dom->documentElement;$emptyIndex=$xp->query('/x:sst/x:si')->length;$si=$dom->createElementNS($root->namespaceURI,'si');$si->appendChild($dom->createElementNS($root->namespaceURI,'t',''));$root->appendChild($si);$root->setAttribute('uniqueCount',(string)($emptyIndex+1));
            $sheet=new \DOMDocument();$sheet->preserveWhiteSpace=false;if(!$sheet->loadXML($sheetXml,LIBXML_NONET))throw new \RuntimeException('Could not parse report worksheet.');$sx=new \DOMXPath($sheet);$sx->registerNamespace('x','http://schemas.openxmlformats.org/spreadsheetml/2006/main');$stringCellCount=$sx->query('/x:worksheet/x:sheetData/x:row/x:c[@t="s"]')->length;
            // Each row and its cells are indexed once (2026-12-23, DBE-4): searching the whole sheet for every empty cell
            // made 10k-participant exports take 50-260 s (beyond the gateway's 130 s). Same insertion order and output.
            $rows=[];foreach($sx->query('/x:worksheet/x:sheetData/x:row') as $rowNode){$r=$rowNode->getAttribute('r');if(!isset($rows[$r]))$rows[$r]=$rowNode;}
            $cellsOf=static function(\DOMElement $rowNode)use($sx):array{$list=[];foreach($sx->query('./x:c',$rowNode) as $c){[$col]=Coordinate::coordinateFromString($c->getAttribute('r'));$list[]=[Coordinate::columnIndexFromString($col),$c];}return $list;};
            // Only the current row's cells are kept (the empty cells arrive row by row; a row seen again is re-read).
            $currentKey=null;$list=[];
            foreach($coordinates as $coordinate){[$column,$row]=Coordinate::coordinateFromString($coordinate);$key=(string)(int)$row;$rowNode=$rows[$key]??null;if(!$rowNode)continue;$ci=Coordinate::columnIndexFromString($column);$cell=$sheet->createElementNS($root->namespaceURI,'c');$cell->setAttribute('r',$coordinate);$cell->setAttribute('t','s');$value=$sheet->createElementNS($root->namespaceURI,'v',(string)$emptyIndex);$cell->appendChild($value);
                if($key!==$currentKey){$list=$cellsOf($rowNode);$currentKey=$key;}$at=count($list);foreach($list as $i=>[$existingColumn,$existing]){if($existingColumn>$ci){$rowNode->insertBefore($cell,$existing);$at=$i;break;}}if($at===count($list))$rowNode->appendChild($cell);array_splice($list,$at,0,[[$ci,$cell]]);
                $maxColumn=0;foreach($list as [$currentColumn])$maxColumn=max($maxColumn,$currentColumn);$rowNode->setAttribute('spans','1:'.$maxColumn);}
            $root->setAttribute('count',(string)($stringCellCount+count($coordinates)));
            $zip->addFromString('xl/sharedStrings.xml',$dom->saveXML());$zip->addFromString('xl/worksheets/sheet1.xml',$sheet->saveXML());
        }finally{$zip->close();}
    }
}
