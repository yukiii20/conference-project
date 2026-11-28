<?php

use App\Http\Kernel as CompatibilityKernel;
use App\Http\LegacyApiResponse;
use App\Http\Routes;
use App\Modules\Announcements\AnnouncementService;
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

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->call(static fn () => AnnouncementService::publishDue())
            ->name('announcement-publisher')
            ->everyMinute();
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
