<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\SchedulerHeartbeat;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class SchedulerHeartbeatTest extends TestCase
{
    public function test_the_scheduler_writes_its_heartbeat_every_minute(): void
    {
        // The schedule is built when Artisan runs; schedule:list is what an operator sees.
        Artisan::call('schedule:list');
        $lines = explode(PHP_EOL, Artisan::output());
        $line = array_values(array_filter($lines, static fn ($l) => str_contains($l, 'scheduler-heartbeat')));
        self::assertCount(1, $line);
        self::assertMatchesRegularExpression('/^\s*\*\s+\*\s+\*\s+\*\s+\*\s+scheduler-heartbeat\b/', $line[0]);
    }

    public function test_a_failed_write_never_throws(): void
    {
        // No database in the unit tests: the write fails and must be swallowed (monitoring only).
        SchedulerHeartbeat::beat();
        self::assertSame('scheduler_status', SchedulerHeartbeat::STATUS_KEY);
    }
}
