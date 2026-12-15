<?php

declare(strict_types=1);

namespace App\Modules\Badges;

use App\Core\BadRequestError;
use App\Core\Env;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Http\Req;
use App\Storage\Storage;
use App\Support\Audit;
use App\Support\Timezone;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use TCPDF;

final class BadgeService
{
    private const LABELS = ['speaker'=>'Speaker','author'=>'Author','reviewer'=>'Reviewer','staff'=>'Staff'];
    private const ROLE_COLORS = ['Speaker'=>'#B8860B','Author'=>'#2747A0','Reviewer'=>'#6B4FA0','Staff'=>'#555555','Attendee'=>'#2E8B57'];

    public static function candidates(string $conferenceId, array $filter): array
    {
        $rows = self::select($conferenceId, $filter);
        return array_map(static fn (array $r): array => [
            'registration_id'=>$r['registration_id'], 'full_name'=>$r['full_name'],
            'affiliation'=>$r['affiliation'], 'category_name'=>$r['category_name'],
            'role_label'=>self::LABELS[$r['role_code'] ?? ''] ?? 'Attendee',
            'checked_in_today'=>(bool)$r['checked_in_today'], 'printed'=>$r['printed_at'] !== null,
        ], $rows);
    }

    public static function sheet(string $actor, string $conferenceId, array $filter, Req $req): string
    {
        $rows = self::select($conferenceId, $filter);
        if (!$rows) throw new BadRequestError('No one matches the chosen filters.');
        $conference = self::conference($conferenceId);
        $pdf = self::newPdf();
        $w = 186.3; $h = 65.95; $gap = 3.53; $perPage = 8;
        foreach ($rows as $i => $row) {
            if ($i > 0 && $i % $perPage === 0) $pdf->AddPage();
            $slot = $i % $perPage; $x = 8.47 + ($slot % 2) * ($w + $gap); $y = 8.47 + intdiv($slot, 2) * ($h + $gap);
            self::draw($pdf, $x, $y, $w, $h, $conference, $row);
        }
        $out = $pdf->Output('', 'S');
        self::markPrinted($actor, $conferenceId, array_column($rows, 'registration_id'), $req);
        return $out;
    }

    public static function single(string $actor, string $conferenceId, string $registrationId, Req $req): string
    {
        $rows = self::select($conferenceId, ['ids'=>$registrationId]);
        if (!$rows) throw new NotFoundError('This registration does not exist, or is not confirmed.');
        $pdf = self::newPdf(); $w = 194.06; $h = 65.95; $y = (297 - $h) / 2;
        self::draw($pdf, 8.47, $y, $w, $h, self::conference($conferenceId), $rows[0]);
        $out = $pdf->Output('', 'S');
        self::markPrinted($actor, $conferenceId, [$rows[0]['registration_id']], $req);
        return $out;
    }

    private static function select(string $conferenceId, array $filter): array
    {
        $conf = Db::query('SELECT timezone FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1', [$conferenceId]);
        if (!$conf) throw new NotFoundError('This conference does not exist.');
        $today = Timezone::localDateKey($conf[0]['timezone']);
        $ids = null;
        if (isset($filter['ids']) && $filter['ids'] !== '') {
            $ids = array_values(array_filter(array_map('trim', explode(',', $filter['ids'])), static fn ($v) => $v !== ''));
            if ($ids && array_filter($ids, static fn ($id) => !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id))) {
                throw new BadRequestError('One of the selected rows is not valid.');
            }
            if (!$ids) $ids = null;
        }
        $where = ['r.conference_id=?']; $params = [$today, $conferenceId];
        if ($ids !== null) {
            $where[] = 'r.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'; $params = [...$params, ...$ids];
        } else {
            $where[] = "r.status='confirmed'";
            if (isset($filter['category_id'])) { $where[]='r.category_id=?'; $params[]=$filter['category_id']; }
            if (($filter['not_printed_only'] ?? null) === '1') $where[]='r.printed_at IS NULL';
        }
        $having=[];
        if ($ids === null && isset($filter['role'])) { $having[]='role_code=?'; $params[]=$filter['role']; }
        if ($ids === null && ($filter['checked_in_today'] ?? null) === '1') $having[]='checked_in_today=1';
        $sql = "SELECT r.id registration_id,u.full_name,u.institution affiliation,rc.name category_name,r.qr_token,r.printed_at,
            (SELECT cm.role_code FROM conference_members cm WHERE cm.conference_id=r.conference_id AND cm.user_id=r.user_id AND cm.status='active' AND cm.role_code IN ('speaker','author','reviewer','staff') ORDER BY FIELD(cm.role_code,'speaker','author','reviewer','staff') LIMIT 1) role_code,
            EXISTS(SELECT 1 FROM conference_attendance ca WHERE ca.registration_id=r.id AND ca.attendance_date=? AND ca.voided_at IS NULL) checked_in_today
            FROM registrations r JOIN users u ON u.id=r.user_id JOIN registration_categories rc ON rc.id=r.category_id
            WHERE " . implode(' AND ', $where) . ($having ? ' HAVING '.implode(' AND ', $having) : '') . ' ORDER BY u.full_name';
        return Db::query($sql, $params);
    }

    private static function conference(string $id): array
    {
        $rows=Db::query('SELECT short_name,code,primary_color,logo_path FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$id]);
        if (!$rows) throw new NotFoundError('This conference does not exist.');
        $r=$rows[0]; $logo=null;
        if ($r['logo_path']) { try { $logo=Storage::driver()->get('public',$r['logo_path']); } catch (\Throwable) { $logo=null; } }
        return ['name'=>$r['short_name'] ?? $r['code'],'color'=>$r['primary_color'] ?? '#2747A0','logo'=>$logo];
    }

    private static function markPrinted(string $actor,string $conferenceId,array $ids,Req $req): void
    {
        if (!$ids) return;
        Db::tx($actor,static function(Connection $c) use($actor,$conferenceId,$ids,$req):void {
            $c->run('UPDATE registrations SET printed_at=NOW(3) WHERE conference_id=? AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')',[$conferenceId,...$ids]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'badge.print','entityType'=>'registrations','newValues'=>['registration_ids'=>$ids,'count'=>count($ids)],...Audit::context($req)]);
        });
    }

    private static function newPdf(): TCPDF
    {
        $pdf=new TCPDF('P','mm','A4',true,'UTF-8',false); $pdf->SetMargins(0,0,0); $pdf->SetAutoPageBreak(false,0); $pdf->setPrintHeader(false); $pdf->setPrintFooter(false); $pdf->AddPage(); return $pdf;
    }

    private static function draw(TCPDF $pdf,float $x,float $y,float $w,float $h,array $conference,array $person):void
    {
        $pdf->SetDrawColor(170,170,170); $pdf->SetLineStyle(['width'=>0.26,'dash'=>'1,1']); $pdf->Rect($x,$y,$w,$h); $pdf->SetLineStyle(['dash'=>0]);
        $pad=3.53; $headerX=$x+$pad;
        if ($conference['logo']) { $pdf->Image('@'.$conference['logo'],$headerX,$y+$pad-0.7,7.05,7.05); $headerX+=9.17; }
        $pdf->SetTextColor(...self::rgb($conference['color'])); $pdf->SetFont('helvetica','B',11); $pdf->SetXY($headerX,$y+$pad); $pdf->Cell(max(10,$x+$w-$pad-$headerX),5.0,$conference['name'],0,0,'L',false,'',1);
        $role=self::LABELS[$person['role_code'] ?? ''] ?? 'Attendee'; $bandY=$y+$pad+7.76;
        $pdf->SetFillColor(...self::rgb(self::ROLE_COLORS[$role])); $pdf->RoundedRect($x+$pad,$bandY,24.7,5.64,1.06,'1111','F');
        $pdf->SetTextColor(255,255,255); $pdf->SetFont('helvetica','B',8); $pdf->SetXY($x+$pad,$bandY+0.8); $pdf->Cell(24.7,3.5,strtoupper($role),0,0,'C');
        $qrSize=min($h-2*$pad-15.52,24.7); $textWidth=$w-2*$pad-$qrSize-3.53;
        $name=$person['full_name']; $size=strlen($name)<=18?15:(strlen($name)<=26?13:(strlen($name)<=34?11:9.5));
        $pdf->SetTextColor(26,26,26);$pdf->SetFont('helvetica','B',$size);$pdf->SetXY($x+$pad,$bandY+9.17);$pdf->MultiCell($textWidth,5,$name,0,'L',false,1);
        if($person['affiliation']){$pdf->SetTextColor(85,85,85);$pdf->SetFont('helvetica','',8.5);$pdf->SetXY($x+$pad,$y+$h-$pad-7.76);$pdf->Cell($textWidth,4,$person['affiliation'],0,0,'L',false,'',1);}
        $options=new QROptions(['outputInterface'=>QRGdImagePNG::class,'outputBase64'=>false,'scale'=>6,'quietzoneSize'=>1,'imageTransparent'=>false]);
        $qr=(new QRCode($options))->render(rtrim((string)Env::get('APP_URL'),'/').'/checkin/'.$person['qr_token']);
        $pdf->Image('@'.$qr,$x+$w-$pad-$qrSize,$y+$h-$pad-$qrSize,$qrSize,$qrSize,'PNG');
    }

    private static function rgb(string $hex):array
    {
        if(!preg_match('/^#?([0-9a-f]{6})$/i',$hex,$m))$m=[0,'2747A0'];
        return [hexdec(substr($m[1],0,2)),hexdec(substr($m[1],2,2)),hexdec(substr($m[1],4,2))];
    }
}
