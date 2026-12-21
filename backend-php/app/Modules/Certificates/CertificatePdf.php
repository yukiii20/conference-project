<?php

declare(strict_types=1);

namespace App\Modules\Certificates;

use App\Core\Env;
use App\Storage\Storage;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/** TCPDF renderer for the certificate design in server/src/modules/certificates/export.ts. */
final class CertificatePdf
{
    private const WORDING = [
        'participation' => 'has participated in', 'presentation' => 'has presented a paper at',
        'speaker' => 'has delivered an invited talk at', 'reviewer' => 'has served as a reviewer for',
        'session_chair' => 'has chaired a session at', 'staff' => 'has served as organising staff for',
        'best_paper' => 'has received the Best Paper Award at',
    ];
    private const SUBTITLE = [
        'participation' => 'of Participation', 'presentation' => 'of Presentation',
        'speaker' => 'of Appreciation', 'reviewer' => 'of Appreciation',
        'session_chair' => 'of Appreciation', 'staff' => 'of Appreciation', 'best_paper' => 'of Excellence',
    ];
    private const INK = '#1F2328';
    /** While the name is laid out: true when any part of it needs Noto, so every line of it uses the same font. */
    private static bool $unicodeName = false;

    /**
     * @param array{name?:array{y?:float|int,font_size?:float|int,color?:string},texts?:array<string,string>,colors?:array<string,string>,show?:array<string,bool>,font?:string} $layout
     * @param list<array{name:string,title:string,signature_path?:?string}> $signatories
     */
    /**
     * Refuses texts with characters no bundled font can print (UnprintableTextError), so a certificate is never made
     * with a corrupted name. $fields: label => text, e.g. ['recipient name' => 'Ānanda'].
     * @param array<string,string> $fields
     */
    public static function assertPrintable(array $fields): void
    {
        foreach ($fields as $label => $text) {
            $bad = UnicodePdf::unprintable($text);
            if ($bad !== []) throw new UnprintableTextError($label, $bad);
        }
    }

    /**
     * Every text of the event and the template a certificate prints, except the recipient's name.
     * @param array{texts?:array<string,string>} $layout
     * @param list<array{name?:string,title?:string}> $signatories
     * @return array<string,string>
     */
    public static function eventTexts(string $conference, array $layout, array $signatories): array
    {
        $fields = ['conference name' => $conference];
        foreach (($layout['texts'] ?? []) as $key => $value) $fields["certificate template text \"$key\""] = (string) $value;
        foreach ($signatories as $i => $sig) {
            $fields['signatory ' . ($i + 1) . ' name'] = (string) ($sig['name'] ?? '');
            $fields['signatory ' . ($i + 1) . ' title'] = (string) ($sig['title'] ?? '');
        }
        return $fields;
    }

    public static function render(string $recipient, string $conference, string $type, string $number, string $token, mixed $issuedAt, ?string $logoPath, ?string $backgroundPath, ?string $primaryColor, array $layout, array $signatories): string
    {
        // Never draw a "?" in place of a letter: every caller gets a clear 400 instead (2026-12-21).
        self::assertPrintable(['recipient name' => $recipient] + self::eventTexts($conference, $layout, $signatories));
        // UnicodePdf: text outside Windows-1252 (Ā, ễ, Devanagari, ...) in Noto instead of "?" (FV-8, 2026-12-21).
        $pdf = new UnicodePdf('L', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);
        $pdf->SetCreator('Conference Management System');
        $pdf->SetTitle('Certificate ' . $number);
        $pdf->AddPage('L', 'A4');

        $w = $pdf->getPageWidth();
        $h = $pdf->getPageHeight();
        $cx = $w / 2;
        $point = static fn(float $n): float => $n * 25.4 / 72;
        $defaults = [
            'header' => '{conference}', 'title' => 'CERTIFICATE', 'subtitle' => self::SUBTITLE[$type] ?? 'of Recognition',
            'intro' => 'This is to certify that', 'wording' => self::WORDING[$type] ?? 'is recognised at', 'event' => '{conference}',
        ];
        $texts = $layout['texts'] ?? [];
        $fill = static fn(string $s): string => str_replace(['{conference}', '{name}'], [$conference, $recipient], $s);
        $text = static function (string $key) use ($texts, $defaults, $fill): string {
            $value = trim((string) ($texts[$key] ?? ''));
            return $fill($value !== '' ? $value : $defaults[$key]);
        };
        $show = array_merge(['logo'=>true,'frame'=>true,'header'=>true,'subtitle'=>true,'intro'=>true,'seal'=>true,'number'=>true,'issued'=>true,'qr'=>true,'verification'=>true], $layout['show'] ?? []);
        $colors = $layout['colors'] ?? [];
        $frame = self::hex($colors['frame'] ?? null) ? $colors['frame'] : (self::hex($primaryColor) ? $primaryColor : '#2747A0');
        $accent = self::hex($colors['accent'] ?? null) ? $colors['accent'] : '#B8913A';
        $titleColor = self::hex($colors['title'] ?? null) ? $colors['title'] : self::INK;
        $bodyColor = self::hex($colors['text'] ?? null) ? $colors['text'] : '#5B6168';
        $paper = self::hex($colors['background'] ?? null) ? $colors['background'] : '#FFFDF8';
        $font = ($layout['font'] ?? 'serif') === 'sans' ? 'helvetica' : 'times';
        $styles = ['regular'=>'','bold'=>'B','italic'=>'I','name'=>$font === 'helvetica' ? 'B' : 'BI'];

        $image = static function (?string $path, string $area = 'public'): ?string {
            if (!$path) return null;
            try {
                return Storage::driver()->get($area, $path);
            } catch (\Throwable) {
                return null;
            }
        };
        $logoBytes = $show['logo'] ? $image($logoPath) : null;
        if ($logoBytes !== null) {
            $y = $point(128);
        } else {
            $y = $point(104);
        }
        $pdf->SetFillColor(...self::rgb($paper));
        $pdf->Rect(0, 0, $w, $h, 'F');
        // The uploaded background covers the paper fill, as in the Node renderer.
        $background = $image($backgroundPath);
        if (is_string($background) && $background !== '') {
            $pdf->Image('@' . $background, 0, 0, $w, $h, '', '', '', false, 300, '', false, false, 0);
        }
        if ($show['frame']) {
            $pdf->SetLineWidth($point(10)); $pdf->SetDrawColor(...self::rgb($frame)); $pdf->Rect($point(20), $point(20), $w - $point(40), $h - $point(40));
            $pdf->SetLineWidth($point(1.2)); $pdf->SetDrawColor(...self::rgb($accent)); $pdf->Rect($point(34), $point(34), $w - $point(68), $h - $point(68));
            $pdf->SetLineWidth($point(.5)); $pdf->Rect($point(39), $point(39), $w - $point(78), $h - $point(78));
            foreach ([[36.5,36.5],[$w/$point(1)-36.5,36.5],[36.5,$h/$point(1)-36.5],[$w/$point(1)-36.5,$h/$point(1)-36.5]] as [$x,$yy]) {
                self::diamond($pdf, $point((float)$x), $point((float)$yy), $point(6), $accent);
            }
        }
        if ($logoBytes !== null) {
            $pdf->Image('@' . $logoBytes, $cx - 28, $point(62), 56, 20, '', '', '', false, 300, '', false, false, 0, 'CM');
        }
        if ($show['header']) self::cell($pdf, mb_strtoupper($text('header'), 'UTF-8'), $point(90), $y, $w - $point(180), 9, 'helvetica', 'B', $frame, 'C', 1.6);
        $title = $text('title');
        $titleSize = self::fit($pdf, $title, 40, 18, $w - $point(200), $font, 'B', 7);
        self::cell($pdf, $title, $point(100), $y + $point(20 + (40 - $titleSize) * .5), $w - $point(200), $titleSize, $font, 'B', $titleColor, 'C', 7);

        $subY = $y + $point(72);
        if ($show['subtitle']) {
            $subtitle = mb_strtoupper($text('subtitle'), 'UTF-8');
            $subW = min(self::measure($pdf, $subtitle, 10.5, 'helvetica', '', 4), $w - $point(360));
            self::cell($pdf, $subtitle, $point(180), $subY, $w - $point(360), 10.5, 'helvetica', '', $accent, 'C', 4);
            $pdf->SetLineWidth($point(.8)); $pdf->SetDrawColor(...self::rgb($accent));
            $pdf->Line($cx - $subW/2 - $point(70), $subY + $point(5), $cx - $subW/2 - $point(16), $subY + $point(5));
            $pdf->Line($cx + $subW/2 + $point(16), $subY + $point(5), $cx + $subW/2 + $point(70), $subY + $point(5));
        }
        $nameLayout = array_merge(['y'=>260,'font_size'=>48,'color'=>'#1A1A1A'], $layout['name'] ?? []);
        $nameY = max($point((float)$nameLayout['y']), $subY + $point(52));
        if ($show['intro']) self::cell($pdf, $text('intro'), $point(110), $nameY - $point(28), $w - $point(220), 13, $font, 'I', $bodyColor, 'C');
        $nameW = $w - $point(220);
        $nameColor = self::hex($nameLayout['color']) ? $nameLayout['color'] : self::INK;
        // A name too long for one line even at the smallest size goes on two lines (split at the space that balances
        // them) instead of being squeezed (2026-12-21); every other name keeps the one-line layout.
        self::$unicodeName = UnicodePdf::needsUnicode($recipient);
        try {
            $nameLines = self::measure($pdf, $recipient, 20, $font, $styles['name']) > $nameW ? self::splitName($pdf, $recipient, $font, $styles['name']) : [$recipient];
            $nameSize = min(array_map(static fn (string $line): float => self::fit($pdf, $line, (float) $nameLayout['font_size'], 20, $nameW, $font, $styles['name']), $nameLines));
            foreach ($nameLines as $i => $line) {
                self::cell($pdf, $line, $point(110), $nameY + $point($i * $nameSize * 1.12), $nameW, $nameSize, $font, $styles['name'], $nameColor, 'C');
            }
        } finally {
            self::$unicodeName = false; // never carried into the next certificate of this worker
        }
        $ruleY = $nameY + $point($nameSize * 1.12 * count($nameLines) + 6);
        self::ornamentRule($pdf, $cx, $ruleY, $point(190), $accent);
        self::cell($pdf, $text('wording'), $point(120), $ruleY + $point(14), $w - $point(240), 13.5, $font, '', $bodyColor, 'C');
        self::cell($pdf, $text('event'), $point(120), $ruleY + $point(34), $w - $point(240), 16, $font, 'B', $frame, 'C');

        $usable = array_slice(array_values(array_filter($signatories, static fn(array $s): bool => trim((string)($s['name']??'')) !== '' || trim((string)($s['title']??'')) !== '')), 0, 2);
        $sigY = $h - $point(118); $block = $point(170); $centres = match(count($usable)) {2 => $show['seal'] ? [$cx-$point(180),$cx+$point(180)] : [$cx-$point(150),$cx+$point(150)],1 => [$show['seal'] ? $cx+$point(95) : $cx],default=>[]};
        $sealX = count($usable)===1 ? $cx-$point(125) : $cx;
        foreach ($usable as $i=>$sig) {
            $centre=$centres[$i];$x=$centre-$block/2;
            $sigImage=$image($sig['signature_path']??null);
            if($sigImage!==null)$pdf->Image('@'.$sigImage,$centre-$point(60),$sigY-$point(44),$point(120),$point(40),'','','',false,300,'',false,false,0,'CM');
            $pdf->SetLineWidth($point(.8));$pdf->SetDrawColor(...self::rgb(self::INK));$pdf->Line($x,$sigY,$x+$block,$sigY);
            self::cell($pdf,(string)($sig['name']??''),$x-$point(10),$sigY+$point(7),$block+$point(20),12,$font,'B',self::INK,'C');
            self::cell($pdf,(string)($sig['title']??''),$x-$point(10),$sigY+$point(23),$block+$point(20),8.5,'helvetica','',$bodyColor,'C');
        }
        if($show['seal'])self::seal($pdf,$sealX,$sigY-$point(6),mb_strtoupper(trim((string)($texts['seal']??'')) ?: self::initials($conference),'UTF-8'),$accent,$font,$styles['bold']);

        $footerX=$point(64);$footerBottom=$h-$point(60);
        if($show['number']){self::cell($pdf,'CERTIFICATE NO.',$footerX,$footerBottom-$point(34),$point(150),7.5,'helvetica','',$bodyColor,'L',.8);self::cell($pdf,$number,$footerX,$footerBottom-$point(24),$point(180),9,'helvetica','B',self::INK);}
        if($show['issued'])self::cell($pdf,'Issued '.self::formatIssued($issuedAt),$footerX,$footerBottom-$point(10),$point(220),7.5,'helvetica','',$bodyColor);
        if($show['qr']){
            $qrSize=$point(58);$qrX=$w-$point(64)-$qrSize;$qrY=$footerBottom-$qrSize-$point(4);
            $opts=new QROptions(['outputInterface'=>QRGdImagePNG::class,'outputBase64'=>false,'scale'=>6,'quietzoneSize'=>0,'imageTransparent'=>false]);
            $qr=(new QRCode($opts))->render(rtrim((string)Env::get('APP_URL'),'/').'/verify/'.$token);
            $pdf->SetFillColor(255,255,255);$pdf->Rect($qrX-$point(4),$qrY-$point(4),$qrSize+$point(8),$qrSize+$point(8),'F');
            $pdf->Image('@'.$qr,$qrX,$qrY,$qrSize,$qrSize,'PNG');
            self::cell($pdf,'SCAN TO VERIFY',$qrX-$point(20),$qrY+$qrSize+$point(6),$qrSize+$point(40),6.5,'helvetica','',$bodyColor,'C',.8);
        }
        // Printed verification ID and address, so the certificate can be checked without scanning (2026-12-15).
        $base=rtrim((string)Env::get('APP_URL'),'/');
        $pdf->SetSubject('Verification ID '.$token);
        if($show['verification']??true){
            $address=(preg_replace('~^https?://~','',$base)?:$base).'/verify';
            self::cell($pdf,'Verification ID '.$token.'  ·  verify at '.$address,$footerX,$footerBottom+$point(6),$w-2*$footerX-$point(80),6.5,'helvetica','',$bodyColor,'L');
        }
        // A certificate made where the verification address is not a public HTTPS site cannot be checked by anyone
        // else: say so on the page, so a demonstration copy is never mistaken for a real one.
        if(self::isLocalBase($base)){
            $pdf->SetFillColor(255,244,229);$pdf->Rect(0,0,$w,$point(22),'F');
            self::cell($pdf,'LOCAL DEMONSTRATION CERTIFICATE  -  NOT PUBLICLY VERIFIABLE',0,$point(7),$w,8,'helvetica','B','#8A4B00','C',.6);
        }
        return $pdf->Output('', 'S');
    }

    /** True for a verification address nobody else can reach (no HTTPS, or a loopback / private / .local host). */
    public static function isLocalBase(string $base): bool
    {
        $parts = parse_url($base);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])) {
            return true;
        }
        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.test')) {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }
        return false;
    }

    private static function cell(\TCPDF $pdf,string $text,float $x,float $y,float $width,float $size,string $font,string $style,string $color,string $align='L',float $spacing=0):void
    {
        if ($pdf instanceof UnicodePdf && (self::$unicodeName || UnicodePdf::needsUnicode($text))) {
            $pdf->drawText($text, $x, $y, $width, $size, $font, $style, self::rgb($color), $align, $spacing);
            return;
        }
        $pdf->SetFont($font, $style, $size);
        $pdf->SetTextColor(...self::rgb($color));
        $pdf->setCellPaddings(0, 0, 0, 0);
        $pdf->setCellMargins(0, 0, 0, 0);
        $pdf->setFontSpacing($spacing * 25.4 / 72);
        // Certificate positions are PDFKit line tops. TCPDF vertically centers its glyphs in the cell.
        $topOffset = $font === 'times' ? match ($style) {
            'B' => 0.30, 'BI' => 0.294, 'I' => 0.275, default => 0.28,
        } : 0.27;
        $pdf->SetXY($x, $y - $size * $topOffset * 25.4 / 72);
        $pdf->Cell($width, $size * 25.4 / 72, $text, 0, 0, $align, false, '', 1, false, 'T', 'M');
        $pdf->setFontSpacing(0);
    }
    private static function measure(\TCPDF $pdf,string $text,float $size,string $font,string $style,float $spacing=0):float{if($pdf instanceof UnicodePdf&&(self::$unicodeName||UnicodePdf::needsUnicode($text)))return $pdf->textWidth($text,$font,$style,$size,$spacing);$pdf->SetFont($font,$style,$size);return $pdf->GetStringWidth($text,$font,$style,$size)+max(0,mb_strlen($text)-1)*$spacing*25.4/72;}
    private static function fit(\TCPDF $pdf,string $text,float $size,float $min,float $maxWidth,string $font,string $style,float $spacing=0):float{while($size>$min&&self::measure($pdf,$text,$size,$font,$style,$spacing)>$maxWidth)$size-=1;return $size;}
    /** @return list<string> one or two lines: split at the space whose halves differ least in width. */
    private static function splitName(\TCPDF $pdf, string $name, string $font, string $style): array
    {
        $words = preg_split('/\s+/u', trim($name)) ?: [];
        if (count($words) < 2) return [$name];
        $best = null;
        for ($i = 1; $i < count($words); $i++) {
            $a = implode(' ', array_slice($words, 0, $i));
            $b = implode(' ', array_slice($words, $i));
            $diff = abs(self::measure($pdf, $a, 20, $font, $style) - self::measure($pdf, $b, 20, $font, $style));
            if ($best === null || $diff < $best[0]) $best = [$diff, $a, $b];
        }
        return [$best[1], $best[2]];
    }
    private static function hex(?string $s):bool{return is_string($s)&&preg_match('/^#[0-9A-Fa-f]{6}$/',$s)===1;}
    /** @return array{int,int,int} */ private static function rgb(?string $hex):array{$v=ltrim($hex??'#000000','#');return [hexdec(substr($v,0,2)),hexdec(substr($v,2,2)),hexdec(substr($v,4,2))];}
    private static function diamond(\TCPDF $p,float $x,float $y,float $r,string $color):void{$p->SetFillColor(...self::rgb($color));$p->Polygon([$x,$y-$r,$x+$r,$y,$x,$y+$r,$x-$r,$y],'F');}
    private static function ornamentRule(\TCPDF $p,float $cx,float $y,float $half,string $color):void{$gap=8*25.4/72;$p->SetDrawColor(...self::rgb($color));$p->SetLineWidth(.8*25.4/72);$p->Line($cx-$half,$y,$cx-$gap,$y);$p->Line($cx+$gap,$y,$cx+$half,$y);self::diamond($p,$cx,$y,3.2*25.4/72,$color);}
    private static function seal(\TCPDF $p,float $cx,float $cy,string $label,string $color,string $font,string $bold):void{$points=[];for($i=0;$i<=72;$i++){$a=M_PI*$i/36;$r=$i%2===0?36:32;$points[]=$cx+$r*25.4/72*cos($a);$points[]=$cy+$r*25.4/72*sin($a);}$p->SetFillColor(...self::rgb($color));$p->Polygon($points,'F');$p->SetFillColor(...self::rgb(self::tint($color,.35)));$p->Circle($cx,$cy,27*25.4/72,0,360,'F');$p->SetDrawColor(255,255,255);$p->SetLineWidth(.3);$p->Circle($cx,$cy,25*25.4/72,0,360);$p->Circle($cx,$cy,21*25.4/72,0,360);$size=mb_strlen($label)>=5?9:(mb_strlen($label)===4?11:(mb_strlen($label)===3?13:16));self::cell($p,mb_substr($label,0,6),$cx-22*25.4/72,$cy-$size*.42*25.4/72,44*25.4/72,$size,$font,$bold,'#FFFFFF','C');}
    private static function tint(string $hex,float $amount):string{$n=hexdec(substr($hex,1));$mix=static fn(int $c):int=>(int)round($c+(255-$c)*$amount);return sprintf('#%02X%02X%02X',$mix(($n>>16)&255),$mix(($n>>8)&255),$mix($n&255));}
    private static function initials(string $name):string{if(preg_match('/\(([A-Za-z]{2,5})\)/',$name,$m))return strtoupper($m[1]);$skip=['of','and','the','on','for','in','at','&'];$letters=[];foreach(preg_split('/\s+/',$name)?:[] as $word)if($word!==''&&!in_array(strtolower($word),$skip,true)&&preg_match('/^[A-Za-z]/',$word))$letters[]=strtoupper($word[0]);return implode('',array_slice($letters,0,3))?:'C';}
    private static function formatIssued(mixed $value):string{$date=$value instanceof \DateTimeInterface?$value:new \DateTimeImmutable((string)$value,new \DateTimeZone('UTC'));$date=$date->setTimezone(new \DateTimeZone('Asia/Kathmandu'));return $date->format('j F Y');}
}
