<?php

use App\Http\Kernel as CompatibilityKernel;
use App\Http\LegacyApiResponse;
use App\Http\Routes;
use App\Jobs\EmailWorker;
use App\Jobs\ScheduleChangeEmails;
use App\Jobs\SchedulerHeartbeat;
use App\Jobs\SessionCleanup;
use App\Modules\Announcements\AnnouncementService;
use App\Modules\Reviews\ReviewService;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// Composer does not ship TCPDF's generated font tables, so the app carries the ones it uses.
defined('K_PATH_FONTS') || define('K_PATH_FONTS', dirname(__DIR__).'/resources/pdf-fonts/');

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->call(static fn () => AnnouncementService::publishDue())
            ->name('announcement-publisher')
            ->everyMinute();
        $schedule->call(static fn () => EmailWorker::recover())->name('email-recovery')->everyFiveMinutes();
        $schedule->call(static fn () => ReviewService::sendDueReminders())->name('review-reminders')->hourly();
        $schedule->call(static fn () => ScheduleChangeEmails::run())->name('schedule-change-emails')->everyFiveMinutes();
        $schedule->call(static fn () => SessionCleanup::run())->name('session-cleanup')->daily();
        // Monitoring: cms.sh health reports the scheduler as stopped when this is older than 3 minutes.
        $schedule->call(static fn () => SchedulerHeartbeat::beat())->name('scheduler-heartbeat')->everyMinute();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // The compatibility bridge owns these Express-equivalent behaviors.
        // Laravel's defaults would trim/convert the request body or emit a
        // different CORS and oversized-body response before the bridge runs.
        $middleware->remove([
            HandleCors::class,
            PreventRequestsDuringMaintenance::class,
            ValidatePostSize::class,
            TrimStrings::class,
            ConvertEmptyStringsToNull::class,
        ]);

        // This backend serves no Laravel HTML/session routes. The compatibility
        // bridge owns authentication, cookies, CSRF policy and rate-limit headers.
        $middleware->web(remove: [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            ValidateCsrfToken::class,
            SubstituteBindings::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (Throwable $err, Request $request): LegacyApiResponse {
            $output = (new CompatibilityKernel(new Routes))->handleFrameworkException($request, $err);

            return new LegacyApiResponse($output);
        });
    })->create();
