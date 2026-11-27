<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\AfterResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Runs deferred compatibility tasks only after Laravel has sent the response. */
final class RunAfterResponse
{
    public function handle(Request $request, \Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        AfterResponse::run();
    }
}
