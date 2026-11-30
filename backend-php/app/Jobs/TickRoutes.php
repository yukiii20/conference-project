<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Env;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Modules\Announcements\AnnouncementService;
use App\Modules\Reviews\ReviewService;
use App\Support\Log;
use Symfony\Component\HttpFoundation\Response;

final class TickRoutes
{
    public static function router(): Router
    {
        return (new Router())->post('/tick', self::handle(...));
    }

    private static function handle(Req $req): Response
    {
        $secret = Env::get('CRON_SECRET');
        if (!$secret) {
            return Res::json(['message' => 'Not found.'], 404);
        }
        preg_match('/^Bearer\s+(.+)$/iD', $req->header('authorization') ?? '', $matches);
        if (!hash_equals($secret, trim($matches[1] ?? ''))) {
            return Res::json(['message' => 'Invalid token.'], 401);
        }

        // One advisory lock shared by workers of this PHP instance.
        $lock = fopen(storage_path('framework/internal-tick.lock'), 'c');
        if ($lock === false) {
            throw new \RuntimeException('Could not open the internal tick lock.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                if ($wouldBlock) {
                    return Res::json(['message' => 'A tick is already running.'], 202);
                }
                throw new \RuntimeException('Could not acquire the internal tick lock.');
            }
            $jobs = [
                'email_recover' => EmailWorker::recover(...),
                'email' => EmailWorker::run(...),
                'announcements' => AnnouncementService::publishDue(...),
                'review_reminders' => ReviewService::sendDueReminders(...),
                'schedule_change_emails' => ScheduleChangeEmails::run(...),
                'session_cleanup' => SessionCleanup::run(...),
            ];
            return Res::json(['jobs' => self::run($jobs)]);
        } finally {
            fclose($lock);
        }
    }

    /** @param array<string, callable(): mixed> $jobs */
    public static function run(array $jobs): array
    {
        $result = [];
        foreach ($jobs as $name => $job) {
            try {
                // A job returns exactly `false` when a safety gate kept it from running
                // (e.g. the email worker outside production); report that instead of 'ok'.
                $result[$name] = $job() === false ? 'skipped' : 'ok';
            } catch (\Throwable $exception) {
                Log::error("Tick job $name failed (" . $exception::class . ').');
                $result[$name] = 'failed';
            }
        }
        return $result;
    }
}
