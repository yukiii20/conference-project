<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Env;
use Tests\TestCase;

/** SEC-08: the Brevo webhook secret travels in the Authorization header, not the URL. */
final class EmailWebhookAuthTest extends TestCase
{
    private const SECRET = 'webhook-test-secret-0123456789abcdef';

    protected function tearDown(): void
    {
        Env::reset();
        parent::tearDown();
    }

    private function webhook(string $uri, array $server = []): \Illuminate\Testing\TestResponse
    {
        // An empty event list never reaches the database.
        return $this->call('POST', $uri, [], [], [], $server + ['CONTENT_TYPE' => 'application/json'], '[]');
    }

    public function test_bearer_header_is_accepted(): void
    {
        Env::override(['BREVO_WEBHOOK_SECRET' => self::SECRET, 'BREVO_WEBHOOK_ALLOW_QUERY_TOKEN' => false]);
        $this->webhook('/api/webhooks/brevo', ['HTTP_AUTHORIZATION' => 'Bearer ' . self::SECRET])
            ->assertOk()->assertExactJson(['received' => 0, 'updated' => 0]);
    }

    public function test_wrong_bearer_is_refused(): void
    {
        Env::override(['BREVO_WEBHOOK_SECRET' => self::SECRET, 'BREVO_WEBHOOK_ALLOW_QUERY_TOKEN' => false]);
        $this->webhook('/api/webhooks/brevo', ['HTTP_AUTHORIZATION' => 'Bearer nope'])->assertStatus(401);
    }

    public function test_query_token_is_refused_by_default(): void
    {
        Env::override(['BREVO_WEBHOOK_SECRET' => self::SECRET, 'BREVO_WEBHOOK_ALLOW_QUERY_TOKEN' => false]);
        $this->webhook('/api/webhooks/brevo?token=' . self::SECRET)->assertStatus(401);
    }

    public function test_query_token_works_only_when_explicitly_allowed(): void
    {
        Env::override(['BREVO_WEBHOOK_SECRET' => self::SECRET, 'BREVO_WEBHOOK_ALLOW_QUERY_TOKEN' => true]);
        $this->webhook('/api/webhooks/brevo?token=' . self::SECRET)->assertOk();
        $this->webhook('/api/webhooks/brevo?token=wrong')->assertStatus(401);
    }

    public function test_webhook_is_hidden_without_a_secret(): void
    {
        Env::override(['BREVO_WEBHOOK_SECRET' => null]);
        $this->webhook('/api/webhooks/brevo', ['HTTP_AUTHORIZATION' => 'Bearer x'])->assertNotFound();
    }
}
