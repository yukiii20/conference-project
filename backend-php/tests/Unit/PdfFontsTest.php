<?php

declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;

/** A clean "composer install" has no TCPDF font tables, so every PDF failed outside the developer's machine. */
final class PdfFontsTest extends TestCase
{
    public function test_every_font_used_by_the_pdf_documents_ships_with_the_app(): void
    {
        $this->assertSame(realpath(resource_path('pdf-fonts')), realpath((string) constant('K_PATH_FONTS')));
        foreach (['helvetica', 'times'] as $family) {
            foreach (['', 'b', 'i', 'bi'] as $style) {
                $this->assertFileExists(resource_path("pdf-fonts/{$family}{$style}.json"));
            }
        }
    }
}
