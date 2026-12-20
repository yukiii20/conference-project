<?php

declare(strict_types=1);

namespace App\Modules\Conferences;

use App\Support\Phone;
use App\Validation\Schema;
use App\Validation\Z;

final class ManageValidation
{
    public static function update(): Schema
    {
        $text = static fn (int $max, string $label) => Z::string()->trim()
            ->max($max, "$label must be $max characters or fewer.")
            ->transform(self::emptyToNull(...))->nullable()->optional();

        return Z::object([
            'code' => Z::string()->trim()->toUpperCase()->regex('/^[A-Z0-9]{2,20}$/D', 'Use 2-20 uppercase letters or numbers.')->optional(),
            'name' => Z::string()->trim()->min(3, 'Name must be at least 3 characters.')->max(300)->optional(),
            'short_name' => $text(50, 'Short name'),
            'tagline' => $text(200, 'Tagline'),
            'theme' => $text(300, 'Theme'),
            'description' => $text(5000, 'Description'),
            'welcome_text' => $text(3000, 'Welcome text'),
            'submission_guidelines' => $text(10000, 'Submission guidelines'),
            'primary_color' => self::formatted('/^#[A-Fa-f0-9]{6}$/D', 'Enter a 6-digit hex color, e.g. #2747A0.', strtoupper(...)),
            'venue_name' => $text(300, 'Venue name'),
            'address' => $text(500, 'Address'),
            'city' => $text(120, 'City'),
            'country' => self::formatted('/^[A-Za-z]{2}$/D', 'Use a 2-letter country code, e.g. NP.', strtoupper(...)),
            'location_map_url' => self::formatted('~^https://~i', 'Paste the embed URL — it must start with https://.'),
            'contact_email' => Z::string()->trim()->toLowerCase()
                ->refine(static fn (string $value): bool => $value === '' || Z::string()->email()->safeParse($value)['success'],
                    'Enter a valid email address.')
                ->transform(self::emptyToNull(...))->nullable()->optional(),
            'contact_phone' => Z::string()->trim()
                ->refine(static fn (string $value): bool => $value === '' || Phone::normalize($value) !== null,
                    'Enter a Nepal mobile number, e.g. 98XXXXXXXX or +97798XXXXXXXX.')
                ->transform(static fn (string $value): ?string => Phone::normalize($value))->nullable()->optional(),
            'website_url' => self::formatted('~^https?://~i', 'Website must start with http:// or https://.'),
            'start_date' => Z::string()->trim()->min(1)->refine(self::isCalendarDate(...), 'Enter the start date as YYYY-MM-DD.')->optional(),
            'end_date' => Z::string()->trim()->min(1)->refine(self::isCalendarDate(...), 'Enter the end date as YYYY-MM-DD.')->optional(),
        ]);
    }

    /**
     * A real calendar day as YYYY-MM-DD. Anything else used to reach the DATE column and come back as an unhandled MySQL
     * error (500) instead of a field message (code review audit, CR-14). The date inputs always send this format.
     */
    public static function isCalendarDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function formatted(string $regex, string $message, ?callable $format = null): Schema
    {
        return Z::string()->trim()
            ->refine(static fn (string $value): bool => $value === '' || preg_match($regex, $value) === 1, $message)
            ->transform(static fn (string $value): ?string => $value === '' ? null : ($format === null ? $value : $format($value)))
            ->nullable()->optional();
    }

    private static function emptyToNull(string $value): ?string
    {
        return $value === '' ? null : $value;
    }
}
