<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Env;
use App\Email\DeliveryException;
use App\Email\EmailDelivery;
use App\Email\EmailSafety;
use App\Jobs\EmailWorker;
use App\Jobs\TickRoutes;
use Tests\TestCase;

/**
 * Regression tests for the fail-closed email guards. None of these tests opens a network
 * connection or touches a database: a guard that let a call through would surface as a
 * connection error rather than the asserted result.
 */
final class EmailSafetyTest extends TestCase
{
    private const BODY = ['html' => '<p>x</p>', 'text' => 'x'];

    protected function tearDown(): void
    {
        EmailDelivery::stopFaking();
        Env::reset();
        parent::tearDown();
    }

    /** SMTP settings that point at a closed local port: reaching the transport would fail loudly. */
    private function smtp(array $extra = []): void
    {
        Env::override([
            'EMAIL_MODE' => 'smtp', 'SMTP_HOST' => '127.0.0.1', 'SMTP_PORT' => 9,
            'SMTP_USER' => 'u', 'SMTP_PASS' => 'p', 'MAIL_FROM' => 'cms@example.test',
        ] + $extra);
    }

    private function assertBlocked(string $to): void
    {
        try {
            EmailDelivery::send($to, 'Subject', self::BODY);
            self::fail("Delivery to $to was not blocked.");
        } catch (DeliveryException $e) {
            self::assertTrue($e->permanent, 'A blocked recipient must be a permanent (never retried) failure.');
            self::assertStringStartsWith('Not delivered:', $e->getMessage());
        }
    }

    public function test_non_production_blocks_every_recipient_when_allow_list_is_empty(): void
    {
        $this->smtp(['EMAIL_ALLOWED_RECIPIENTS' => []]);
        $this->assertBlocked('real.person@gmail.com');
        $this->assertBlocked('someone@example.com');
    }

    public function test_non_production_blocks_recipients_outside_the_allow_list_on_every_outbound_mode(): void
    {
        foreach (['smtp', 'brevo'] as $mode) {
            $this->smtp(['EMAIL_MODE' => $mode, 'BREVO_API_KEY' => 'synthetic', 'EMAIL_ALLOWED_RECIPIENTS' => ['@mail.localhost', 'qa@corp.test']]);
            $this->assertBlocked('attacker@gmail.com');
            $this->assertBlocked('qa@corp.test.evil.com');
            $this->assertBlocked('someone@sub.mail.localhost');
        }
    }

    public function test_allowed_recipient_passes_the_guard(): void
    {
        $this->smtp(['EMAIL_ALLOWED_RECIPIENTS' => ['@mail.localhost', 'qa@corp.test']]);
        EmailDelivery::fake();
        EmailDelivery::send('Someone@Mail.Localhost', 'Hi', self::BODY);
        EmailDelivery::send('qa@corp.test', 'Hi', self::BODY);
        self::assertSame(['Someone@Mail.Localhost', 'qa@corp.test'], array_column(EmailDelivery::captured(), 'to'));
    }

    public function test_fake_transport_still_enforces_the_guard(): void
    {
        $this->smtp(['EMAIL_ALLOWED_RECIPIENTS' => ['qa@corp.test']]);
        EmailDelivery::fake();
        $this->assertBlocked('other@corp.test');
        self::assertSame([], EmailDelivery::captured());
    }

    public function test_production_refuses_reserved_domains_and_honours_an_allow_list(): void
    {
        $this->smtp(['NODE_ENV' => 'production', 'EMAIL_ALLOWED_RECIPIENTS' => []]);
        foreach (['a@example.com', 'b@x.example.org', 'c@site.test', 'd@host.invalid', 'e@box.localhost'] as $to) {
            $this->assertBlocked($to);
        }
        Env::override(['EMAIL_ALLOWED_RECIPIENTS' => ['@staging.org']]);
        $this->assertBlocked('person@gmail.com');
    }

    public function test_open_recipients_on_the_working_database_reach_real_people_but_not_reserved_domains(): void
    {
        Env::override(['NODE_ENV' => 'development', 'DB_NAME' => 'conference_cms_local', 'EMAIL_MODE' => 'brevo',
            'BREVO_API_KEY' => 'synthetic', 'MAIL_FROM' => 'cms@corp.org', 'EMAIL_RECIPIENTS' => 'open', 'EMAIL_ALLOWED_RECIPIENTS' => []]);
        self::assertTrue(EmailSafety::openDelivery());
        EmailSafety::assertDeliverable('new.convenor@gmail.com');   // no exception: deliverable
        foreach (['a@example.com', 'b@site.test', 'c@host.invalid', 'd@box.localhost'] as $to) {
            try {
                EmailSafety::assertDeliverable($to);
                self::fail("$to must stay blocked.");
            } catch (DeliveryException $e) {
                self::assertTrue($e->permanent);
            }
        }
        // A non-empty list still narrows it (staging use).
        Env::override(['EMAIL_ALLOWED_RECIPIENTS' => ['only@corp.org']]);
        $this->expectException(DeliveryException::class);
        EmailSafety::assertDeliverable('new.convenor@gmail.com');
    }

    public function test_open_recipients_are_ignored_in_test_mode_and_on_test_databases(): void
    {
        foreach ([['test', 'conference_cms_local'], ['development', 'conference_cms_scale'], ['development', 'conference_cms_php_verify'],
            ['development', 'conference_cms_restore_x']] as [$env, $db]) {
            Env::override(['NODE_ENV' => $env, 'DB_NAME' => $db, 'EMAIL_MODE' => 'smtp', 'SMTP_HOST' => 'mail-catcher',
                'EMAIL_RECIPIENTS' => 'open', 'EMAIL_ALLOWED_RECIPIENTS' => ['@example.com']]);
            self::assertFalse(EmailSafety::openDelivery(), "$env/$db");
            try {
                EmailSafety::assertDeliverable('real.person@gmail.com');
                self::fail("$env/$db must keep its allow-list.");
            } catch (DeliveryException $e) {
                self::assertStringStartsWith('Not delivered:', $e->getMessage());
            }
        }
    }

    public function test_allow_list_parser_rejects_wildcards_and_malformed_entries(): void
    {
        foreach (['*', '@*', '*@gmail.com', '@', 'not-an-email', '@bad_domain'] as $raw) {
            [, $error] = EmailSafety::parseAllowList($raw);
            self::assertNotNull($error, "\"$raw\" should be rejected.");
        }
        self::assertSame([['qa@corp.test', '@mail.localhost'], null], EmailSafety::parseAllowList(' QA@corp.test , @Mail.localhost ,'));
    }

    public function test_worker_is_disabled_outside_production_by_default(): void
    {
        Env::override(['NODE_ENV' => 'development', 'EMAIL_WORKER_ENABLED' => null, 'EMAIL_WORKER_NOT_BEFORE' => null]);
        self::assertFalse(EmailSafety::workerEnabled());
        self::assertFalse(EmailWorker::run());
        self::assertFalse(EmailWorker::recover());
    }

    public function test_enabled_worker_without_a_cutoff_stays_disabled_outside_production(): void
    {
        foreach (['development', 'test'] as $env) {
            Env::override(['NODE_ENV' => $env, 'EMAIL_WORKER_ENABLED' => 'true', 'EMAIL_WORKER_NOT_BEFORE' => null]);
            self::assertFalse(EmailSafety::workerEnabled());
            self::assertFalse(EmailWorker::run());
        }
    }

    public function test_worker_cutoff_is_required_and_normalised_to_utc(): void
    {
        Env::override(['NODE_ENV' => 'development', 'EMAIL_WORKER_ENABLED' => 'true',
            'EMAIL_WORKER_NOT_BEFORE' => EmailSafety::parseNotBefore('2026-12-01T05:45:00+05:45')]);
        self::assertTrue(EmailSafety::workerEnabled());
        self::assertSame('2026-12-01 00:00:00.000', EmailSafety::workerNotBefore());
        self::assertNull(EmailSafety::parseNotBefore('2026-12-01'));
        self::assertNull(EmailSafety::parseNotBefore('yesterday'));
    }

    public function test_production_worker_runs_unless_explicitly_disabled(): void
    {
        Env::override(['NODE_ENV' => 'production', 'EMAIL_WORKER_ENABLED' => null]);
        self::assertTrue(EmailSafety::workerEnabled());
        self::assertNull(EmailSafety::workerNotBefore());
        Env::override(['EMAIL_WORKER_ENABLED' => 'false']);
        self::assertFalse(EmailSafety::workerEnabled());
    }

    public function test_tick_reports_gated_email_jobs_as_skipped(): void
    {
        Env::override(['NODE_ENV' => 'development', 'EMAIL_WORKER_ENABLED' => null]);
        self::assertSame(
            ['email_recover' => 'skipped', 'email' => 'skipped'],
            TickRoutes::run(['email_recover' => EmailWorker::recover(...), 'email' => EmailWorker::run(...)]),
        );
    }

    public function test_artisan_worker_exits_cleanly_without_processing_when_disabled(): void
    {
        Env::override(['NODE_ENV' => 'development', 'EMAIL_WORKER_ENABLED' => null]);
        $this->artisan('emails:work')
            ->expectsOutputToContain('Email worker is disabled')
            ->assertExitCode(0);
    }

    public function test_production_refuses_a_test_database(): void
    {
        $saved = [$_SERVER['NODE_ENV'] ?? null, $_SERVER['DB_NAME'] ?? null];
        try {
            $_SERVER['NODE_ENV'] = 'production';
            $_SERVER['DB_NAME'] = 'conference_cms_php_test';
            [, $issues] = Env::parse();
            self::assertContains('DB_NAME', array_column($issues, 0));
        } finally {
            [$_SERVER['NODE_ENV'], $_SERVER['DB_NAME']] = $saved;
        }
    }
}
