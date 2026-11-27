<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\BadRequestError;
use App\Core\BodyParseError;
use App\Http\ErrorHandler;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Router;
use App\Validation\Z;
use PHPUnit\Framework\TestCase;

final class HttpFoundationTest extends TestCase
{
    public function test_router_preserves_registration_order_case_and_head_behavior(): void
    {
        $router = new Router;
        $router->get('/:slug', static fn (Req $req) => null);
        $router->get('/public-deadlines', static fn (Req $req) => null);

        self::assertSame(['slug' => 'PUBLIC-DEADLINES'], $router->match('GET', '/PUBLIC-DEADLINES')['params']);

        $specific = new Router;
        $firstHandler = static fn (Req $req) => null;
        $specific->get('/public-deadlines', $firstHandler);
        $specific->get('/:slug', static fn (Req $req) => null);
        self::assertSame($firstHandler, $specific->match('GET', '/PUBLIC-DEADLINES')['stack'][0]);
        self::assertSame(['slug' => 'conference-a'], $specific->match('HEAD', '/conference-a/')['params']);
    }

    public function test_validation_middleware_replaces_body_with_parsed_data(): void
    {
        $request = new Req('POST', '/test', '/test', [], [], '127.0.0.1', '', '{}');
        $request->body = ['name' => '  Alice  '];
        $middleware = Validate::body(Z::object(['name' => Z::string()->trim()->min(2)]));
        $response = $middleware($request, static fn (Req $next) => $next->body['name']);

        self::assertSame('Alice', $response);
    }

    public function test_validation_errors_keep_field_details_and_error_status(): void
    {
        $request = new Req('POST', '/test', '/test', [], [], '127.0.0.1', '', '{}');
        $request->body = ['name' => ''];
        $middleware = Validate::body(Z::object(['name' => Z::string()->min(2, 'Name is too short.')]));

        try {
            $middleware($request, static fn () => self::fail('Invalid input should not reach the handler.'));
            self::fail('Invalid input should raise a validation error.');
        } catch (BadRequestError $error) {
            $response = ErrorHandler::render($error);
            self::assertSame(400, $response->getStatusCode());
            self::assertSame(
                ['error' => ['message' => 'Please fix the highlighted fields.', 'fields' => ['name' => 'Name is too short.']]],
                json_decode((string) $response->getContent(), true),
            );
        }
    }

    public function test_router_rejects_malformed_encoded_parameters(): void
    {
        $router = new Router;
        $router->get('/:id', static fn (Req $req) => null);

        $this->expectException(BodyParseError::class);
        $router->match('GET', '/bad%2');
    }
}
