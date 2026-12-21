<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Certificates\CertificatePdf;
use App\Modules\Certificates\UnicodePdf;
use Tests\TestCase;

/**
 * Certificate text outside Windows-1252 (release issue FV-8, 2026-12-21). The base-14 fonts printed "Ānanda Śrī" as
 * "?nanda ?r?" and Devanagari as "?"; such text is now drawn in the bundled Noto fonts, Devanagari shaped by HarfBuzz,
 * with a ToUnicode map so the PDF text can be searched and copied. Text that fits Windows-1252 keeps the base-14 fonts.
 */
final class CertificateUnicodeTest extends TestCase
{
    private static function render(string $name, string $conference = 'Test Conference 2026'): string
    {
        return CertificatePdf::render($name, $conference, 'participation', 'TEST-0001', 'abcdefghijklmnopqrstuvwxyz012345', '2026-12-21 06:00:00', null, null, null, [], []);
    }

    /** Every stream of the PDF, inflated where it is compressed. */
    private static function streams(string $pdf): string
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m);
        $out = '';
        foreach ($m[1] as $raw) {
            $inflated = @gzuncompress($raw);
            $out .= ($inflated === false ? $raw : $inflated) . "\n";
        }
        return $out;
    }

    /** ToUnicode targets as upper-case hex (UTF-16BE), e.g. "0100" for Ā or "0928094D0926" for न्द. */
    private static function toUnicodeTargets(string $pdf): string
    {
        preg_match_all('/beginbf(?:char|range)(.*?)endbf(?:char|range)/s', self::streams($pdf), $m);
        return strtoupper(implode("\n", $m[1]));
    }

    public function test_only_text_outside_windows_1252_needs_the_unicode_fonts(): void
    {
        foreach (['Chandan Bikram Silwal', 'José García', 'Zoë Müller', 'Œuvre — “quote” €'] as $plain) {
            self::assertFalse(UnicodePdf::needsUnicode($plain), $plain);
        }
        foreach (['Ānanda Śrī', 'Nguyễn Văn An', 'चन्दन विक्रम सिलवाल', 'Γιώργος', 'Анна', 'Łukasz'] as $other) {
            self::assertTrue(UnicodePdf::needsUnicode($other), $other);
        }
    }

    public function test_a_windows_1252_name_keeps_the_base14_design(): void
    {
        $pdf = self::render('Zoë Müller');
        self::assertStringNotContainsString('Noto', $pdf, 'no Noto font embedded for a Windows-1252 name');
        self::assertMatchesRegularExpression('/BaseFont\s*\/Times-BoldItalic/', $pdf);
    }

    public function test_latin_extended_and_vietnamese_names_print_their_letters(): void
    {
        $pdf = self::render('Ānanda Śrī · Nguyễn Văn An');
        self::assertMatchesRegularExpression('/BaseFont\s*\/[A-Z]{6}\+NotoSerif-BoldItalic/', $pdf, 'Noto Serif Bold Italic embedded as a subset');
        $targets = self::toUnicodeTargets($pdf);
        foreach (['0100' => 'Ā', '015A' => 'Ś', '012B' => 'ī', '1EC5' => 'ễ', '0103' => 'ă'] as $hex => $char) {
            self::assertStringContainsString('<' . $hex . '>', $targets, "ToUnicode maps a glyph to $char");
        }
        self::assertStringNotContainsString('?nanda', self::streams($pdf), 'no question-mark substitution');
    }

    public function test_devanagari_is_shaped_into_conjuncts(): void
    {
        if (UnicodePdf::shaper() === null) self::markTestSkipped('hb-shape not installed (the image and CI have it)');
        $pdf = self::render('चन्दन विक्रम सिलवाल');
        self::assertMatchesRegularExpression('/BaseFont\s*\/[A-Z]{6}\+NotoSerifDevanagari-Bold/', $pdf);
        $targets = self::toUnicodeTargets($pdf);
        // HarfBuzz formed the half form न् (U+0928 U+094D) of न्द and the conjunct क्र (U+0915 U+094D U+0930) as one glyph
        // each; the PDF library alone draws the halant (U+094D) as a glyph of its own.
        self::assertStringContainsString('<0928094D>', $targets);
        self::assertStringContainsString('<0915094D0930>', $targets);
        self::assertStringNotContainsString('<094D>', $targets, 'no stand-alone halant glyph');
        // The run carries its typed text (ActualText, UTF-16BE) for copy and search.
        self::assertStringContainsString(strtoupper(bin2hex("\xFE\xFF" . mb_convert_encoding('चन्दन विक्रम सिलवाल', 'UTF-16BE', 'UTF-8'))), strtoupper(self::streams($pdf)));
    }

    public function test_a_name_too_long_for_one_line_is_wrapped_not_lost(): void
    {
        $name = 'Ānanda Śrī Maharjan-Bhattarai de la Peña Müller Shrestha Rajbhandari Joshi';
        $pdf = self::render($name);
        $targets = self::toUnicodeTargets($pdf);
        foreach (['0100', '015A', '00F1', '00FC'] as $hex) self::assertStringContainsString('<' . $hex . '>', $targets);
        // Two name lines: two text objects in the name's font size with the 2 x 1.12 line spacing, not one squeezed line.
        preg_match_all('/\/F\d+ (\d+(?:\.\d+)?) Tf/', self::streams($pdf), $sizes);
        $nameSizes = array_filter(array_map('floatval', $sizes[1]), static fn (float $s): bool => $s >= 20);
        self::assertGreaterThanOrEqual(2, count($nameSizes), 'name drawn as two lines');
    }

    public function test_a_script_without_a_bundled_font_does_not_break_the_certificate(): void
    {
        $pdf = self::render('আনন্দ সেন'); // Bengali: not bundled (documented); the certificate is still produced
        self::assertStringStartsWith('%PDF-', $pdf);
    }
}
