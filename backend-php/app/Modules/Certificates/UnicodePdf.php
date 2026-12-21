<?php

declare(strict_types=1);

namespace App\Modules\Certificates;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * TCPDF with text the base-14 fonts cannot print (2026-12-21, release issue FV-8).
 *
 * The base-14 fonts (Times, Helvetica) cover Windows-1252 only: any other letter used to print as "?". Text that fits
 * Windows-1252 is still drawn by the caller exactly as before, so existing certificates do not change. Other text is
 * split into script runs: Devanagari runs are shaped by HarfBuzz (`hb-shape`: conjuncts, reph, vowel-sign positions,
 * which the PDF library cannot form) and their glyphs placed one by one; every other run (Latin Extended, Vietnamese,
 * Greek, Cyrillic) is written in Noto through the library's own glyph encoding. Each glyph is recorded with the
 * characters it stands for, so the text stays searchable and can be copied (ToUnicode).
 * Without hb-shape (a development machine) Devanagari falls back to the library's own layout, which positions vowel
 * signs but forms no conjuncts, and a warning is logged once.
 */
final class UnicodePdf extends \TCPDF
{
    /** Base-14 family => Noto families for [other scripts, Devanagari]. */
    private const FAMILIES = ['times' => ['notoserif', 'notoserifdevanagari'], 'helvetica' => ['notosans', 'notosansdevanagari']];
    /** Styles each Noto family has; a missing one falls back as listed (Devanagari has no italics). */
    private const STYLES = [
        'notoserif' => ['' => '', 'B' => 'B', 'I' => 'I', 'BI' => 'BI'],
        'notosans' => ['' => '', 'B' => 'B', 'I' => '', 'BI' => 'B'],
        'notoserifdevanagari' => ['' => '', 'B' => 'B', 'I' => '', 'BI' => 'B'],
        'notosansdevanagari' => ['' => '', 'B' => 'B', 'I' => '', 'BI' => 'B'],
    ];
    /** TTF files HarfBuzz shapes with (the same fonts the PDF embeds). */
    private const TTF = [
        'notoserifdevanagari' => 'NotoSerifDevanagari-Regular.ttf', 'notoserifdevanagarib' => 'NotoSerifDevanagari-Bold.ttf',
        'notosansdevanagari' => 'NotoSansDevanagari-Regular.ttf', 'notosansdevanagarib' => 'NotoSansDevanagari-Bold.ttf',
    ];
    /** Baseline below the line top, as a share of the font size: the base-14 ascenders the layout was drawn for. */
    private const BASELINE = ['times' => 0.683, 'helvetica' => 0.718];
    /** Windows-1252 characters above U+00FF. */
    private const CP1252_EXTRA = [0x152, 0x153, 0x160, 0x161, 0x178, 0x17D, 0x17E, 0x192, 0x2C6, 0x2DC, 0x2013, 0x2014, 0x2018, 0x2019, 0x201A, 0x201C, 0x201D, 0x201E, 0x2020, 0x2021, 0x2022, 0x2026, 0x2030, 0x2039, 0x203A, 0x20AC, 0x2122];

    private static ?string $shaper = null;
    private static bool $shaperLooked = false;
    private static bool $warned = false;
    /** @var array<string, list<array{g:int,cl:int,ax:int,dx:int,dy:int}>> */
    private static array $shaped = [];
    /** @var array<string, int> */
    private static array $upem = [];

    /** True when the text has a character outside Windows-1252, which the base-14 fonts would print as "?". */
    public static function needsUnicode(string $text): bool
    {
        foreach (self::ords($text) as $ord) {
            if ($ord > 0xFF && !in_array($ord, self::CP1252_EXTRA, true)) return true;
        }
        return false;
    }

    /** @var ?array<int, true> */
    private static ?array $coverage = null;

    /**
     * Characters of the text that no bundled font can print (e.g. Bengali, Tamil, Arabic, Chinese), each once, in order.
     * A character counts as printable when both the serif and the sans families have it (a certificate text may be
     * drawn in either), or when it is Windows-1252 (base-14 fonts). Certificates are never made with such characters:
     * CertificatePdf::assertPrintable() refuses them instead of printing "?".
     * @return list<string>
     */
    public static function unprintable(string $text): array
    {
        if (self::$coverage === null) {
            $dir = (defined('K_PATH_FONTS') ? (string) constant('K_PATH_FONTS') : dirname(__DIR__, 3) . '/resources/pdf-fonts/');
            $family = static function (array $names) use ($dir): array {
                $keys = [];
                foreach ($names as $name) {
                    $json = json_decode((string) @file_get_contents($dir . $name . '.json'), true);
                    foreach (array_keys(is_array($json['cw'] ?? null) ? $json['cw'] : []) as $ord) $keys[(int) $ord] = true;
                }
                return $keys;
            };
            self::$coverage = array_intersect_key($family(['notoserif', 'notoserifdevanagari']), $family(['notosans', 'notosansdevanagari']));
        }
        $bad = [];
        foreach (self::ords($text) as $ord) {
            if ($ord < 0x20 || in_array($ord, [0x200B, 0x200C, 0x200D], true)) continue; // controls and joiners print nothing
            if (($ord <= 0xFF && $ord >= 0x20) || in_array($ord, self::CP1252_EXTRA, true) || isset(self::$coverage[$ord])) continue;
            $bad[mb_chr($ord, 'UTF-8')] = true;
        }
        return array_keys($bad);
    }

    /** Width in mm of the text at the given size, with the same fonts drawText() uses. */
    public function textWidth(string $text, string $family, string $style, float $size, float $spacing = 0): float
    {
        $width = 0.0;
        foreach (self::runs($text) as [$deva, $run]) {
            $width += $this->runWidth($run, $deva, $family, $style, $size, $spacing);
        }
        return $width;
    }

    /**
     * Draws the text on one line whose top is at $top (mm), aligned in [$x, $x + $width] like the base-14 cells.
     * Letter spacing (pt) is applied to non-Devanagari runs only: spacing would break the Devanagari headline.
     */
    public function drawText(string $text, float $x, float $top, float $width, float $size, string $family, string $style, array $rgb, string $align, float $spacing = 0): void
    {
        $runs = self::runs($text);
        $widths = [];
        foreach ($runs as $i => [$deva, $run]) $widths[$i] = $this->runWidth($run, $deva, $family, $style, $size, $spacing);
        $total = array_sum($widths);
        // Like the base-14 cells (stretch mode 1): text wider than the cell is compressed horizontally to fit.
        $scale = $total > $width && $total > 0 ? $width / $total : 1.0;
        $total *= $scale;
        $pen = match ($align) { 'C' => $x + ($width - $total) / 2, 'R' => $x + $width - $total, default => $x };
        $baseline = $top + $size * (self::BASELINE[$family] ?? 0.7) * 25.4 / 72;
        foreach ($runs as $i => [$deva, $run]) {
            if ($deva && ($glyphs = $this->shape($run, $family, $style)) !== null) {
                $this->emitGlyphs($run, $glyphs, $pen, $baseline, $size, $family, $style, $rgb, $scale);
            } else {
                $this->emitRun($run, $deva, $pen, $baseline, $size, $family, $style, $rgb, $deva ? 0 : $spacing, $scale);
            }
            $pen += $widths[$i] * $scale;
        }
    }

    /** @return list<int> */
    private static function ords(string $text): array
    {
        $text = class_exists(\Normalizer::class) ? (\Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text) : $text;
        return array_values(array_map('mb_ord', mb_str_split($text, 1, 'UTF-8')));
    }

    private static function isDevanagari(int $ord): bool
    {
        return ($ord >= 0x900 && $ord <= 0x97F) || ($ord >= 0xA8E0 && $ord <= 0xA8FF) || ($ord >= 0x1CD0 && $ord <= 0x1CFF);
    }

    /**
     * Script runs: [isDevanagari, text]. Spaces and joiners stay with the run they are in, so a Devanagari name keeps
     * its spaces inside one shaped run.
     * @return list<array{bool,string}>
     */
    private static function runs(string $text): array
    {
        $runs = [];
        foreach (self::ords($text) as $ord) {
            $neutral = $ord === 0x20 || $ord === 0x200C || $ord === 0x200D || $ord === 0xA0;
            $deva = self::isDevanagari($ord);
            $last = count($runs) - 1;
            if ($last >= 0 && ($neutral || $runs[$last][0] === $deva)) {
                $runs[$last][1] .= mb_chr($ord, 'UTF-8');
            } else {
                $runs[] = [$deva, mb_chr($ord, 'UTF-8')];
            }
        }
        return $runs;
    }

    /** @return array{string,string} Noto family and style for a run. */
    private static function font(bool $deva, string $family, string $style): array
    {
        $noto = (self::FAMILIES[$family] ?? self::FAMILIES['times'])[$deva ? 1 : 0];
        return [$noto, self::STYLES[$noto][strtoupper($style)] ?? ''];
    }

    private function runWidth(string $run, bool $deva, string $family, string $style, float $size, float $spacing): float
    {
        if ($deva && ($glyphs = $this->shape($run, $family, $style)) !== null) {
            [$noto, $st] = self::font(true, $family, $style);
            $upem = self::upem($noto . strtolower($st));
            return array_sum(array_column($glyphs, 'ax')) / $upem * $size * 25.4 / 72;
        }
        [$noto, $st] = self::font($deva, $family, $style);
        $this->SetFont($noto, $st, $size);
        $chars = mb_strlen($run, 'UTF-8');
        return $this->GetStringWidth($run, $noto, $st, $size) + ($deva ? 0 : max(0, $chars) * $spacing * 25.4 / 72);
    }

    /** Writes a run in Noto with the library's glyph encoding (records the glyphs for the subset and ToUnicode). */
    private function emitRun(string $run, bool $deva, float $x, float $baseline, float $size, string $family, string $style, array $rgb, float $spacing, float $scale): void
    {
        [$noto, $st] = self::font($deva, $family, $style);
        $this->SetFont($noto, $st, $size);
        $eng = $this->engine();
        $font = $eng->font->getCurrentFont();
        // The Noto definitions are TrueTypeUnicode: always glyph-index encoded (CID == GID).
        if (!$eng->font->isCurrentGidEncoded()) throw new \RuntimeException($noto . ' is not glyph-index encoded');
        $codes = $eng->font->ordArrToGidStr(self::ords($run));
        $this->emitToPage('BT ' . $font['outraw'] . ' ' . self::fill($rgb) . sprintf(' %.3F Tc %.3F Tz ', $spacing, $scale * 100) . self::at($x, $baseline, $this->getPageHeight()) . ' <' . bin2hex($codes) . '> Tj 0 Tc 100 Tz ET' . "\r");
    }

    /**
     * Writes HarfBuzz glyphs at their visual positions, in logical (typing) order, so copied text comes out in the
     * order it was typed although a vowel sign such as ि is drawn before its consonant.
     * Each glyph has one fixed meaning for ToUnicode: a glyph the font's character map gives for a single character of
     * its cluster stands for that character; a conjunct, half form or reph stands for the cluster's characters no
     * other glyph accounts for. (A glyph index can carry only one text in the PDF, so it must not depend on context.)
     * @param list<array{g:int,cl:int,ax:int,dx:int,dy:int}> $glyphs
     */
    private function emitGlyphs(string $run, array $glyphs, float $x, float $baseline, float $size, string $family, string $style, array $rgb, float $scale): void
    {
        [$noto, $st] = self::font(true, $family, $style);
        $this->SetFont($noto, $st, $size);
        $eng = $this->engine();
        $font = $eng->font->getCurrentFont();
        $key = $font['key'];
        $upem = self::upem($noto . strtolower($st));
        $ords = self::ords($run);
        $starts = array_values(array_unique(array_column($glyphs, 'cl')));
        sort($starts);
        $unit = $size / $upem * 25.4 / 72; // font units -> mm
        $pageH = $this->getPageHeight();

        // Visual position of every glyph (pen position before it), then the clusters.
        $pen = 0;
        $clusters = [];
        foreach ($glyphs as $g) {
            $clusters[$g['cl']][] = $g + ['pen' => $pen];
            $pen += $g['ax'];
        }
        $placed = [];
        foreach ($starts as $i => $start) {
            $end = $starts[$i + 1] ?? count($ords);
            $text = array_slice($ords, $start, max(1, $end - $start)); // the cluster's characters, logical order
            $members = $clusters[$start];
            $remaining = array_keys($text);
            $meaning = [];
            foreach ($members as $m => $g) {
                foreach ($remaining as $r => $pos) {
                    if ($eng->font->getGidForOrd($text[$pos]) === $g['g']) {
                        $meaning[$m] = [$pos, [$text[$pos]]];
                        unset($remaining[$r]);
                        break;
                    }
                }
            }
            foreach ($members as $m => $g) {
                if (isset($meaning[$m])) continue;
                $rest = array_values($remaining);
                $remaining = [];
                // A second unmatched glyph of the same cluster (rare): an invisible mark keeps the text unchanged.
                $meaning[$m] = $rest === [] ? [PHP_INT_MAX, [0x200B]] : [$rest[0], array_map(static fn (int $p): int => $text[$p], $rest)];
            }
            uksort($meaning, static fn (int $a, int $b): int => $meaning[$a][0] <=> $meaning[$b][0]);
            foreach ($meaning as $m => [, $chars]) $placed[] = [$members[$m], $chars];
        }

        // ActualText (ISO 32000-1 14.9.4): readers that honour it (Acrobat, PDFium) copy and search the run exactly as
        // typed; others use the per-glyph ToUnicode above (same characters, possibly a space after a pre-base vowel).
        $actual = bin2hex("\xFE\xFF" . mb_convert_encoding($run, 'UTF-16BE', 'UTF-8'));
        $out = '/Span <</ActualText <' . $actual . '>>> BDC BT ' . $font['outraw'] . ' ' . self::fill($rgb) . sprintf(' %.3F Tz ', $scale * 100);
        foreach ($placed as [$g, $chars]) {
            $code = $eng->font->addUsedGlyph($key, $g['g'], $chars);
            $out .= self::at($x + ($g['pen'] + $g['dx']) * $unit * $scale, $baseline - $g['dy'] * $unit, $pageH) . ' <' . bin2hex(pack('n', $code)) . '> Tj ';
        }
        $this->emitToPage($out . '100 Tz ET EMC' . "\r");
    }

    private static function at(float $xmm, float $ymm, float $pageHmm): string
    {
        $k = 72 / 25.4;
        return sprintf('1 0 0 1 %.3F %.3F Tm', $xmm * $k, ($pageHmm - $ymm) * $k);
    }

    /** @param array{int,int,int} $rgb */
    private static function fill(array $rgb): string
    {
        return sprintf('%.3F %.3F %.3F rg', $rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255);
    }

    /**
     * HarfBuzz glyphs for a Devanagari run, or null without hb-shape. The text goes to hb-shape as a list of code
     * points in an argument vector (no shell, no text encoding), with a time limit.
     * @return ?list<array{g:int,cl:int,ax:int,dx:int,dy:int}>
     */
    private function shape(string $run, string $family, string $style): ?array
    {
        [$noto, $st] = self::font(true, $family, $style);
        $fontKey = $noto . strtolower($st);
        $cacheKey = $fontKey . "\0" . $run;
        if (array_key_exists($cacheKey, self::$shaped)) return self::$shaped[$cacheKey];
        $hb = self::shaper();
        if ($hb === null) {
            if (!self::$warned) {
                self::$warned = true;
                error_log('certificates: hb-shape not found; Devanagari is printed without conjunct shaping');
            }
            return null;
        }
        $unicodes = implode(',', array_map(static fn (int $o): string => sprintf('U+%04X', $o), self::ords($run)));
        $process = new Process([$hb, '--output-format=json', '--no-glyph-names', '--direction=ltr', '--script=deva', '--unicodes=' . $unicodes, self::ttf($fontKey)]);
        $process->setTimeout(10);
        $process->run();
        if (!$process->isSuccessful()) throw new \RuntimeException('hb-shape failed: ' . trim($process->getErrorOutput()));
        $json = json_decode(trim($process->getOutput()), true);
        if (!is_array($json) || $json === []) throw new \RuntimeException('hb-shape returned no glyphs');
        $glyphs = [];
        foreach ($json as $g) {
            $glyphs[] = ['g' => (int) $g['g'], 'cl' => (int) $g['cl'], 'ax' => (int) $g['ax'], 'dx' => (int) ($g['dx'] ?? 0), 'dy' => (int) ($g['dy'] ?? 0)];
        }
        return self::$shaped[$cacheKey] = $glyphs;
    }

    public static function shaper(): ?string
    {
        if (!self::$shaperLooked) {
            self::$shaperLooked = true;
            $configured = getenv('HB_SHAPE');
            self::$shaper = is_string($configured) && $configured !== '' && is_executable($configured) ? $configured : (new ExecutableFinder())->find('hb-shape');
        }
        return self::$shaper;
    }

    private static function ttf(string $fontKey): string
    {
        $file = self::TTF[$fontKey] ?? throw new \RuntimeException('no TTF for ' . $fontKey);
        return dirname(__DIR__, 3) . '/resources/fonts/noto/' . $file;
    }

    /** Units per em from the TTF's head table (offset 18). */
    private static function upem(string $fontKey): int
    {
        if (isset(self::$upem[$fontKey])) return self::$upem[$fontKey];
        $data = (string) file_get_contents(self::ttf($fontKey));
        $tables = unpack('n', $data, 4)[1];
        for ($i = 0; $i < $tables; $i++) {
            $entry = 12 + 16 * $i;
            if (substr($data, $entry, 4) === 'head') {
                $offset = unpack('N', $data, $entry + 8)[1];
                return self::$upem[$fontKey] = unpack('n', $data, $offset + 18)[1];
            }
        }
        throw new \RuntimeException('no head table in ' . $fontKey);
    }
}
