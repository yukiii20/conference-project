<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Admin\AdminAuditLog;
use App\Modules\Emails\EmailLogService;
use App\Modules\Registration\AttendanceAdmin;
use App\Modules\Registration\RegistrationDirectory;
use App\Modules\Suggestions\SuggestionService;
use App\Validation\Z;
use PHPUnit\Framework\TestCase;

/**
 * Regression for the 2026-12-19 pagination review. The database layer binds a non-int as a quoted string (emulated
 * prepares), so an OFFSET that overflows to a float becomes `OFFSET '2.3E+20'`: an SQL error and a 500.
 * - AttendanceAdmin parsed `page` itself and overflowed: it now caps the page at 100,000.
 * - Every other paged list validates `page` with Z::coerceNumber()->int()->min(1), which refuses anything above
 *   2^53 - 1 (JavaScript number semantics, as in the Node API), so (page - 1) * page size stays an int.
 */
final class PaginationBoundsTest extends TestCase
{
    private const MAX_SAFE = 9007199254740991;

    private static function pageSchema(): \App\Validation\Schema
    {
        // The exact schema used by the activity log, admin users, admin audit log, e-mail log and suggestions routes.
        return Z::object(['page' => Z::coerceNumber()->int()->min(1)->default(1)]);
    }

    public function testValidatedPageRefusesNumbersAboveTheSafeIntegerRange(): void
    {
        foreach (['9007199254740992', '99999999999999999999', '1e300', '0', '-1', 'abc'] as $raw) {
            try {
                Z::parseOrFail(self::pageSchema(), ['page' => $raw]);
                self::fail("page={$raw} should be refused");
            } catch (\App\Core\BadRequestError) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame(self::MAX_SAFE, Z::parseOrFail(self::pageSchema(), ['page' => (string) self::MAX_SAFE])['page']);
    }

    public function testLargestValidatedPageGivesAnIntegerOffsetForEveryPageSize(): void
    {
        $sizes = [
            'activity log' => 50,
            'admin users' => 50,
            'admin audit log' => self::constant(AdminAuditLog::class, 'PAGE_SIZE'),
            'e-mail log' => self::constant(EmailLogService::class, 'PAGE_SIZE'),
            'registration directory' => self::constant(RegistrationDirectory::class, 'PAGE_SIZE'),
            'suggestions' => self::constant(SuggestionService::class, 'PAGE_SIZE'),
        ];
        foreach ($sizes as $list => $size) {
            self::assertIsInt((self::MAX_SAFE - 1) * $size, "{$list}: offset must stay an int");
        }
    }

    public function testAttendanceListsCapThePageNumber(): void
    {
        $page = new \ReflectionMethod(AttendanceAdmin::class, 'page');
        self::assertSame(100000, $page->invoke(null, ['page' => '99999999999999999999']));
        self::assertSame(100000, $page->invoke(null, ['page' => '100001']));
        self::assertSame(7, $page->invoke(null, ['page' => '7']));
        foreach (['0', '-5', 'abc', ''] as $raw) {
            self::assertSame(1, $page->invoke(null, ['page' => $raw]), "page={$raw}");
        }
        self::assertSame(1, $page->invoke(null, []));
        self::assertIsInt((100000 - 1) * AttendanceAdmin::PAGE_MAX);
    }

    private static function constant(string $class, string $name): int
    {
        return (int) (new \ReflectionClassConstant($class, $name))->getValue();
    }
}
