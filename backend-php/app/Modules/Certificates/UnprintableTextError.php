<?php

declare(strict_types=1);

namespace App\Modules\Certificates;

use App\Core\BadRequestError;

/**
 * A certificate text has characters no bundled font can print (2026-12-21). Raised before anything is stored, so no
 * certificate is ever issued with a corrupted name ("?" instead of letters). 400 with the field and the characters.
 */
final class UnprintableTextError extends BadRequestError
{
    /** @param list<string> $characters */
    public function __construct(public readonly string $field, public readonly array $characters)
    {
        $shown = implode(' ', array_slice($characters, 0, 8));
        parent::__construct(
            "The certificate cannot print these characters in the $field: $shown. Certificates support Latin (including "
            . 'accented and Vietnamese letters), Greek, Cyrillic and Devanagari (Nepali, Hindi). Correct the text, or write the name in a supported script.',
            ['field' => $field, 'characters' => implode(' ', $characters)],
        );
    }
}
