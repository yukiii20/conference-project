<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** XLSX layouts mirror modules/analytics/export.ts (ExcelJS). */
final class AnalyticsExport
{
    private static function addSheet(Spreadsheet $book,string $name,array $header,array $rows):void
    {
        $sheet=$book->getSheetCount()===1&&$book->getActiveSheet()->getCell('A1')->getValue()===null
            ?$book->getActiveSheet():$book->createSheet();
        $sheet->setTitle(substr($name,0,31));
        foreach($header as $i=>$value){$cell=Coordinate::stringFromColumnIndex($i+1).'1';$sheet->setCellValueExplicit($cell,$value,DataType::TYPE_STRING);}
        $sheet->getStyle('1:1')->getFont()->setBold(true);
        foreach($rows as $ri=>$row){
            foreach($row as $ci=>$value){
                $cell=Coordinate::stringFromColumnIndex($ci+1).($ri+2);
                if($value===null)$value='';
                if(is_string($value))$sheet->setCellValueExplicit($cell,$value,DataType::TYPE_STRING);
                else $sheet->setCellValue($cell,$value);
            }
        }
        foreach($header as $i=>$_)$sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i+1))->setWidth(20);
    }

    private static function pct(float $rate):string
    {
        return number_format($rate*100,1,'.','').'%';
    }

    private static function write(Spreadsheet $book):string
    {
        $path=tempnam(sys_get_temp_dir(),'cms-analytics-');
        if($path===false)throw new \RuntimeException('Could not create a temporary analytics workbook.');
        try{
            (new Xlsx($book))->save($path);
            $bytes=file_get_contents($path);
            if($bytes===false)throw new \RuntimeException('Could not read the generated analytics workbook.');
            return $bytes;
        }finally{
            $book->disconnectWorksheets();
            @unlink($path);
        }
    }

    public static function conference(array $data):string
    {
        $book=new Spreadsheet();
        self::addSheet($book,'Submissions per day',['Date','Count'],array_map(static fn($p)=>[$p['date'],$p['count']],$data['submissions_per_day']));
        self::addSheet($book,'Submissions per track',['Track','Count'],array_map(static fn($p)=>[$p['name'],$p['count']],$data['submissions_per_track']));
        self::addSheet($book,'Acceptance rate',['Accepted','Decided','Rate'],[[$data['acceptance_rate']['numerator'],$data['acceptance_rate']['denominator'],self::pct($data['acceptance_rate']['rate'])]]);
        self::addSheet($book,'Review progress',['Assigned','Submitted','Overdue'],[[$data['review_progress']['assigned'],$data['review_progress']['submitted'],$data['review_progress']['overdue']]]);
        self::addSheet($book,'Avg review score per track',['Track','Average score'],array_map(static fn($p)=>[$p['name'],$p['avg_score']??''],$data['avg_review_score_per_track']));
        self::addSheet($book,'Registrations over time',['Date','Count'],array_map(static fn($p)=>[$p['date'],$p['count']],$data['registrations_over_time']));
        self::addSheet($book,'Registrations by category',['Category','Count'],array_map(static fn($p)=>[$p['name'],$p['count']],$data['registrations_by_category']));
        self::addSheet($book,'Check-ins per hour',['Hour','Count'],array_map(static fn($p)=>[$p['hour'],$p['count']],$data['checkins_per_hour']));
        self::addSheet($book,'Attendance rate',['Checked in','Confirmed','Rate'],[[$data['attendance_rate']['numerator'],$data['attendance_rate']['denominator'],self::pct($data['attendance_rate']['rate'])]]);
        return self::write($book);
    }

    public static function platform(array $data):string
    {
        $book=new Spreadsheet();
        self::addSheet($book,'Conferences by status',['Status','Count'],array_map(static fn($p)=>[$p['name'],$p['count']],$data['conferences_by_status']));
        self::addSheet($book,'Users over time',['Date','Count'],array_map(static fn($p)=>[$p['date'],$p['count']],$data['users_over_time']));
        self::addSheet($book,'Emails per day',['Date','Sent','Failed'],array_map(static fn($p)=>[$p['date'],$p['sent'],$p['failed']],$data['emails_per_day']));
        self::addSheet($book,'Suggestions per week',['Week start','Count'],array_map(static fn($p)=>[$p['week_start'],$p['count']],$data['suggestions_per_week']));
        return self::write($book);
    }
}
