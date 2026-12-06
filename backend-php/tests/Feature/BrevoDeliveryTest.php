<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Env;
use App\Email\DeliveryException;
use App\Email\EmailDelivery;
use App\Email\EmailRenderer;
use App\Email\EmailSafety;
use App\Jobs\EmailWorker;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Tests\TestCase;

/** Brevo request shape, failure classification and the database guard. No network, no database. */
final class BrevoDeliveryTest extends TestCase
{
    private const BODY = ['html' => '<p>Hello</p>', 'text' => 'Hello'];
    /** @var list<array{request: Request, options: array}> */
    private array $history = [];

    protected function tearDown(): void
    {
        EmailDelivery::fakeBrevo(null);
        Env::reset();
        parent::tearDown();
    }

    private function brevo(string $db, mixed ...$answers): void
    {
        Env::override(['NODE_ENV' => 'test', 'DB_NAME' => $db, 'EMAIL_MODE' => 'brevo', 'BREVO_API_KEY' => 'xkeysib-synthetic',
            'MAIL_FROM' => 'Conference CMS <cms@corp.test>', 'EMAIL_ALLOWED_RECIPIENTS' => ['qa@corp.test']]);
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($this->history));
        EmailDelivery::fakeBrevo($stack);
    }

    private function failure(): DeliveryException
    {
        try {
            EmailDelivery::send('qa@corp.test', 'Hi', self::BODY);
        } catch (DeliveryException $e) {
            return $e;
        }
        self::fail('Delivery should have failed.');
    }

    private static function connectError(int $errno, float $pretransfer): ConnectException
    {
        return new ConnectException('x', new Request('POST', '/'), null, ['errno' => $errno, 'pretransfer_time' => $pretransfer]);
    }

    public function test_request_matches_the_brevo_api_and_keeps_tls_verification_on(): void
    {
        $this->brevo('conference_cms_local', new Response(201, [], '{"messageId":"<1@brevo>"}'));
        self::assertSame('<1@brevo>', EmailDelivery::send('qa@corp.test', 'Hi', self::BODY));
        $request = $this->history[0]['request'];
        self::assertSame('https://api.brevo.com/v3/smtp/email', (string) $request->getUri());
        self::assertSame('xkeysib-synthetic', $request->getHeaderLine('api-key'));
        self::assertTrue($this->history[0]['options']['verify']);
        self::assertSame(['sender' => ['email' => 'cms@corp.test', 'name' => 'Conference CMS'], 'to' => [['email' => 'qa@corp.test']],
            'subject' => 'Hi', 'htmlContent' => '<p>Hello</p>', 'textContent' => 'Hello'], json_decode((string) $request->getBody(), true));
    }

    public function test_a_timeout_after_sending_is_never_retried_but_an_unreachable_server_is(): void
    {
        $this->brevo('conference_cms_local', self::connectError(CURLE_OPERATION_TIMEOUTED, 0.2),
            self::connectError(CURLE_GOT_NOTHING, 0.2), self::connectError(CURLE_OPERATION_TIMEOUTED, 0.0), self::connectError(CURLE_COULDNT_CONNECT, 0.0),
            new RequestException('bad certificate', new Request('POST', '/'), null, null, ['errno' => 60]));
        self::assertTrue($this->failure()->isFinal());
        self::assertTrue($this->failure()->isFinal());
        self::assertFalse($this->failure()->isFinal());
        self::assertFalse($this->failure()->isFinal());
        self::assertStringContainsString('certificate could not be verified', $this->failure()->getMessage());
    }

    public function test_multi_line_values_keep_their_line_breaks(): void
    {
        $body = EmailRenderer::render('<p>{{body}}</p>', ['body' => "One <b>
Two"]);
        self::assertStringContainsString('<p>One &lt;b&gt;<br>Two</p>', $body['html']);
        self::assertStringContainsString("One <b>
Two", $body['text']);
    }

    public function test_exhausted_credits_are_retried(): void
    {
        $this->brevo('conference_cms_local', new Response(402, [], '{"code":"not_enough_credits"}'));
        self::assertFalse($this->failure()->isFinal());
    }

    public function test_account_wide_refusals_wait_without_using_attempts_and_say_why(): void
    {
        $this->brevo('conference_cms_local',
            new Response(401, [], '{"message":"We have detected you are using an unrecognised IP address 198.51.100.17. If you performed this action make sure to add the new IP address in this link: https://app.brevo.com/security/authorised_ips","code":"unauthorized"}'),
            new Response(401, [], '{"message":"We have detected you are using an unrecognised IP address 2001:db8:1306:4a9c::799d. If you performed this action","code":"unauthorized"}'),
            new Response(401, [], '{"message":"Key not found","code":"unauthorized"}'),
            new Response(403, [], '{"message":"Permission denied","code":"permission_denied"}'),
            new Response(429, [], '{"message":"Too many requests"}'),
            new Response(503, [], 'Service Unavailable'),
            new Response(400, [], '{"message":"Sender is invalid / inactive","code":"invalid_parameter"}'),
            self::connectError(CURLE_COULDNT_CONNECT, 0.0));
        $expected = ["IPv4 address 198.51.100.17 is not authorised", 'IPv6 address 2001:db8:1306:4a9c::799d is not authorised',
            'API key was rejected', 'lacks permission', 'rate limit', 'having a problem', 'sender (MAIL_FROM)', 'could not be reached'];
        foreach ($expected as $text) {
            $e = $this->failure();
            self::assertTrue($e->providerWide, $text);
            self::assertFalse($e->isFinal(), $text);
            self::assertStringContainsString($text, $e->getMessage());
        }
    }

    public function test_a_refused_message_is_final_and_does_not_pause_the_queue(): void
    {
        $this->brevo('conference_cms_local', new Response(400, [], '{"message":"email is not valid in to","code":"invalid_parameter"}'));
        $e = $this->failure();
        self::assertTrue($e->isFinal());
        self::assertFalse($e->providerWide);
    }

    public function test_the_key_never_appears_in_an_error(): void
    {
        $this->brevo('conference_cms_local', new Response(401, [], '{"message":"Key xkeysib-synthetic not found"}'));
        self::assertStringNotContainsString('xkeysib-synthetic', $this->failure()->getMessage());
    }

    public function test_brevo_can_be_reached_over_ipv4_only(): void
    {
        $this->brevo('conference_cms_local', new Response(201, [], '{"messageId":"<1@brevo>"}'), new Response(201, [], '{"messageId":"<2@brevo>"}'));
        EmailDelivery::send('qa@corp.test', 'Hi', self::BODY);
        self::assertArrayNotHasKey(CURLOPT_IPRESOLVE, $this->history[0]['options']['curl'] ?? []);
        Env::override(['BREVO_IP_VERSION' => '4']);
        EmailDelivery::send('qa@corp.test', 'Hi', self::BODY);
        self::assertSame(CURL_IPRESOLVE_V4, $this->history[1]['options']['curl'][CURLOPT_IPRESOLVE]);
    }

    public function test_only_the_working_database_can_send_real_email(): void
    {
        foreach (['conference_cms_php_test', 'conference_cms_php_verify', 'conference_cms_restore_20261203', 'foundation', 'conference_cms'] as $db) {
            $this->history = [];
            $this->brevo($db);
            Env::override(['EMAIL_WORKER_ENABLED' => 'true', 'EMAIL_WORKER_NOT_BEFORE' => '2026-12-01 00:00:00.000']);
            self::assertStringContainsString('not allowed to send real email', $this->failure()->getMessage(), $db);
            self::assertSame([], $this->history, "$db must not contact Brevo");
            self::assertFalse(EmailWorker::run(), "$db: the worker must not claim rows");
            self::assertFalse(EmailWorker::recover(), "$db: the scheduler's recovery must not touch rows");
        }
    }

    public function test_production_mode_does_not_lift_the_guard_for_test_databases(): void
    {
        Env::override(['NODE_ENV' => 'production', 'EMAIL_MODE' => 'smtp', 'SMTP_HOST' => 'smtp.corp.test', 'DB_NAME' => 'conference_cms_php_verify']);
        self::assertFalse(EmailSafety::workerEnabled());
        Env::override(['DB_NAME' => 'conference_production']);
        self::assertTrue(EmailSafety::workerEnabled());
    }
}
