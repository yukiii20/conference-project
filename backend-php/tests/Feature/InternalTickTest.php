<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Env;
use App\Jobs\TickRoutes;
use Tests\TestCase;

final class InternalTickTest extends TestCase
{
    public function test_unconfigured_tick_is_hidden_and_wrong_bearer_token_is_rejected(): void
    {
        try {
            Env::override(['CRON_SECRET' => null]);
            $this->post('/api/internal/tick')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
            Env::override(['CRON_SECRET' => 'synthetic-cron-test-secret']);
            $this->post('/api/internal/tick', [], ['Authorization' => 'Bearer invalid'])
                ->assertUnauthorized()->assertExactJson(['message' => 'Invalid token.']);
        } finally {
            Env::reset();
        }
    }

    public function test_tick_runs_later_jobs_after_an_individual_job_fails(): void
    {
        $calls = [];
        $jobs = [
            'first' => static function () use (&$calls): void { $calls[] = 'first'; },
            'second' => static function () use (&$calls): void {
                $calls[] = 'second';
                throw new \RuntimeException('Synthetic job failure');
            },
            'third' => static function () use (&$calls): void { $calls[] = 'third'; },
        ];
        self::assertSame(['first' => 'ok', 'second' => 'failed', 'third' => 'ok'], TickRoutes::run($jobs));
        self::assertSame(['first', 'second', 'third'], $calls);
    }

    public function test_authorized_tick_reports_an_existing_worker_without_running_jobs(): void
    {
        $lock = fopen(storage_path('framework/internal-tick.lock'), 'c');
        self::assertIsResource($lock);
        try {
            self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $secret = 'synthetic-cron-test-secret';
            Env::override(['CRON_SECRET' => $secret]);
            $this->post('/api/internal/tick', [], ['Authorization' => 'Bearer ' . $secret])
                ->assertAccepted()->assertExactJson(['message' => 'A tick is already running.']);
        } finally {
            fclose($lock);
            Env::reset();
        }
    }
}
