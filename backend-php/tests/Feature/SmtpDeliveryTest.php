<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Env;
use App\Email\DeliveryException;
use App\Email\EmailDelivery;
use Tests\TestCase;

/**
 * Real SMTP conversations against the local sink (scripts/dev/smtp-sink.php) on loopback:
 * proves delivery works and that each failure is classified so the queue retries only when safe.
 */
final class SmtpDeliveryTest extends TestCase
{
    private const BODY = ['html' => '<p>Hello</p>', 'text' => 'Hello'];

    /** @var resource|null */
    private $process = null;
    private string $dir = '';

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        if ($this->dir !== '' && is_dir($this->dir)) {
            array_map('unlink', glob($this->dir . '/*') ?: []);
            rmdir($this->dir);
        }
        Env::reset();
        parent::tearDown();
    }

    private static function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        return $port;
    }

    private function sink(string $mode): int
    {
        $port = self::freePort();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cms-sink-' . bin2hex(random_bytes(4));
        $script = dirname(__DIR__, 2) . '/scripts/dev/smtp-sink.php';
        $this->process = proc_open(
            [PHP_BINARY, $script, "--port=$port", "--dir={$this->dir}", "--mode=$mode"],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($this->process);
        self::assertStringContainsString('listening', (string) fgets($pipes[1]));
        $this->smtp($port);
        return $port;
    }

    private function smtp(int $port): void
    {
        Env::override([
            'NODE_ENV' => 'test', 'EMAIL_MODE' => 'smtp', 'SMTP_HOST' => '127.0.0.1', 'SMTP_PORT' => $port,
            'SMTP_SECURE' => false, 'SMTP_REQUIRE_TLS' => false, 'SMTP_USER' => null, 'SMTP_PASS' => null,
            'MAIL_FROM' => 'Conference CMS <cms@mail.localhost>', 'EMAIL_ALLOWED_RECIPIENTS' => ['@mail.localhost'],
        ]);
    }

    private function failure(): DeliveryException
    {
        try {
            EmailDelivery::send('qa@mail.localhost', 'Hi', self::BODY, '42');
        } catch (DeliveryException $e) {
            return $e;
        }
        self::fail('Expected a delivery failure.');
    }

    public function test_message_reaches_the_catcher_with_a_stable_message_id(): void
    {
        $this->sink('accept');
        EmailDelivery::send('qa@mail.localhost', 'Welcome', self::BODY, '42');
        $files = glob($this->dir . '/*.eml');
        self::assertCount(1, $files);
        $eml = (string) file_get_contents($files[0]);
        self::assertStringContainsString('X-Sink-To: <qa@mail.localhost>', $eml);
        self::assertStringContainsString('Message-ID: <cms-email-42@mail.localhost>', $eml);
        self::assertStringContainsString('Subject: Welcome', $eml);
    }

    public function test_blocked_recipient_never_reaches_the_server(): void
    {
        $this->sink('accept');
        try {
            EmailDelivery::send('someone@gmail.com', 'Hi', self::BODY, '1');
            self::fail('Expected the recipient guard to block this.');
        } catch (DeliveryException $e) {
            self::assertTrue($e->permanent);
        }
        self::assertSame([], glob($this->dir . '/*.eml'));
    }

    public function test_temporary_refusal_is_retried(): void
    {
        $this->sink('tempfail-rcpt');
        $e = $this->failure();
        self::assertFalse($e->isFinal(), $e->getMessage());
        self::assertStringContainsString('451', $e->getMessage());
    }

    public function test_temporary_refusal_after_data_is_retried(): void
    {
        $this->sink('tempfail-data');
        self::assertFalse($this->failure()->isFinal());
    }

    public function test_permanent_refusal_is_not_retried(): void
    {
        $this->sink('reject-rcpt');
        $e = $this->failure();
        self::assertTrue($e->permanent, $e->getMessage());
        self::assertFalse($e->uncertain);
    }

    public function test_unreachable_server_is_retried_because_nothing_was_sent(): void
    {
        $this->smtp(self::freePort());
        $e = $this->failure();
        self::assertFalse($e->isFinal(), $e->getMessage());
    }

    public function test_link_lost_after_handover_is_uncertain_and_never_retried(): void
    {
        $this->sink('drop-after-data');
        $e = $this->failure();
        self::assertTrue($e->uncertain, $e->getMessage());
    }

    public function test_required_tls_refuses_a_plaintext_server(): void
    {
        $port = $this->sink('accept');
        Env::override(['SMTP_REQUIRE_TLS' => true, 'SMTP_PORT' => $port]);
        $this->failure();
        self::assertSame([], glob($this->dir . '/*.eml'), 'Nothing may be sent without TLS when it is required.');
    }

    public function test_brevo_status_classification(): void
    {
        Env::override(['BREVO_API_KEY' => 'xkeysib-synthetic']);
        foreach ([429, 500, 503, 401, 403] as $status) {
            self::assertFalse(EmailDelivery::brevoError($status, '{}')->isFinal(), "HTTP $status should be retried");
        }
        foreach ([400, 404, 422] as $status) {
            self::assertTrue(EmailDelivery::brevoError($status, '{}')->permanent, "HTTP $status should be final");
        }
        self::assertStringNotContainsString('xkeysib-synthetic', EmailDelivery::brevoError(400, 'bad key xkeysib-synthetic')->getMessage());
    }
}
