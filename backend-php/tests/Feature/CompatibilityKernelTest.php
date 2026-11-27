<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\ValidatePostSize;
use Tests\TestCase;

final class CompatibilityKernelTest extends TestCase
{
    public function test_laravel_transforming_and_cors_middleware_are_removed_from_the_global_stack(): void
    {
        $stack = $this->app->make(Kernel::class)->getGlobalMiddleware();

        foreach ([
            HandleCors::class,
            ValidatePostSize::class,
            TrimStrings::class,
            ConvertEmptyStringsToNull::class,
        ] as $middleware) {
            self::assertNotContains($middleware, $stack);
        }
    }

    public function test_unknown_route_uses_express_style_html_404_and_security_headers(): void
    {
        $response = $this->get('/api/no-such-foundation-route?x=1');

        $response->assertNotFound();
        $response->assertHeader('content-type', 'text/html; charset=utf-8');
        $response->assertSee('Cannot GET /api/no-such-foundation-route', false);
        $response->assertHeader('x-content-type-options', 'nosniff');
        $response->assertHeader('access-control-allow-credentials', 'true');
    }

    public function test_head_unknown_route_has_no_response_body(): void
    {
        $response = $this->call('HEAD', '/api/no-such-foundation-route');

        $response->assertNotFound();
        self::assertSame('', $response->getContent());
    }

    public function test_options_preflight_returns_204_with_requested_headers(): void
    {
        $response = $this->call('OPTIONS', '/api/anything', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:5273',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-custom',
        ]);

        $response->assertNoContent();
        $response->assertHeader('access-control-allow-methods', 'GET,HEAD,PUT,PATCH,POST,DELETE');
        $response->assertHeader('access-control-allow-headers', 'content-type,x-custom');
        $response->assertHeader('vary', 'Origin, Access-Control-Request-Headers');
    }

    public function test_state_changing_cross_origin_request_is_rejected(): void
    {
        $response = $this->call('POST', '/api/no-such-route', [], [], [], ['HTTP_ORIGIN' => 'https://untrusted.invalid']);

        $response->assertForbidden();
        $response->assertExactJson(['error' => ['message' => 'Cross-origin request blocked.']]);
    }

    public function test_malformed_json_uses_generic_server_error_shape(): void
    {
        $response = $this->call('POST', '/api/no-such-route', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost:5273',
        ], '{bad json');

        $response->assertStatus(500);
        $response->assertExactJson(['error' => ['message' => 'Something went wrong. Please try again.']]);
    }
}
