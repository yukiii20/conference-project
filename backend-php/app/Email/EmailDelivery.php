<?php

declare(strict_types=1);

namespace App\Email;

use App\Core\Env;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TransferException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class EmailDelivery
{
    /** @var list<array{to: string, subject: string, body: array}>|null Test-only capture (see fake()). */
    private static ?array $captured = null;

    /** @param ?string $reference the email_logs id, used for a stable Message-ID */
    public static function send(string $to, string $subject, array $body, ?string $reference = null): ?string
    {
        $mode = Env::get('EMAIL_MODE');
        if ($mode !== 'console') {
            // Every outbound transport passes the recipient guard first; it never connects otherwise.
            EmailSafety::assertDeliverable($to);
        }
        if (self::$captured !== null) {
            self::$captured[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
            return 'captured-' . count(self::$captured);
        }
        return match ($mode) {
            'smtp' => self::smtp($to, $subject, $body, $reference),
            'brevo' => self::brevo($to, $subject, $body),
            'console' => self::console(),
        };
    }

    /** Tests only: replaces the network transports with an in-memory capture (guards still run). */
    public static function fake(): void
    {
        if (!Env::isTest()) {
            throw new \LogicException('EmailDelivery::fake() is only available when NODE_ENV=test.');
        }
        self::$captured = [];
    }

    /** @return list<array{to: string, subject: string, body: array}> */
    public static function captured(): array
    {
        return self::$captured ?? [];
    }

    public static function stopFaking(): void
    {
        self::$captured = null;
    }

    private static function console(): ?string
    {
        if (!Env::isTest()) {
            error_log('Console email acknowledged. No external email was sent.');
        }
        return null;
    }

    /**
     * SMTP delivery, classified so the queue only retries when retrying is safe:
     *  - connection, TLS or login failure (nothing was handed over): transient, retried with backoff;
     *  - an explicit 4xx reply: transient; an explicit 5xx reply: permanent (address or content refused);
     *  - the link failing after the message was handed over: uncertain, never retried (no duplicates).
     * The Message-ID is derived from the queue row, so a resent copy is recognisable as the same message.
     */
    private static function smtp(string $to, string $subject, array $body, ?string $reference): ?string
    {
        $transport = new EsmtpTransport(Env::get('SMTP_HOST'), Env::get('SMTP_PORT') ?? 465, Env::get('SMTP_SECURE'));
        $transport->getStream()->setTimeout(8);
        $transport->setRequireTls((bool) Env::get('SMTP_REQUIRE_TLS'));
        if (Env::get('SMTP_USER') !== null && Env::get('SMTP_USER') !== '') {
            $transport->setUsername(Env::get('SMTP_USER'));
            $transport->setPassword((string) Env::get('SMTP_PASS'));
        }
        $email = (new Email())->from(Address::create(Env::get('MAIL_FROM')))->to($to)
            ->subject($subject)->text($body['text'])->html($body['html']);
        if ($reference !== null) {
            $email->getHeaders()->addIdHeader('Message-ID', self::messageId($reference));
        }
        try {
            try {
                $transport->start();
            } catch (UnexpectedResponseException $e) {
                throw self::smtpReply($e);
            } catch (TransportExceptionInterface) {
                throw new DeliveryException('SMTP server could not be reached or refused the login; will retry.');
            }
            try {
                return $transport->send($email)?->getMessageId();
            } catch (UnexpectedResponseException $e) {
                throw self::smtpReply($e);
            } catch (TransportExceptionInterface) {
                throw new DeliveryException('SMTP delivery outcome unknown; automatic retry suppressed.', uncertain: true);
            }
        } finally {
            try {
                $transport->stop();
            } catch (\Throwable) {
            }
        }
    }

    /** An explicit SMTP refusal: 4xx is temporary, 5xx is final. */
    public static function smtpReply(UnexpectedResponseException $e): DeliveryException
    {
        $code = (int) $e->getCode();
        if ($code >= 400 && $code < 500) {
            return new DeliveryException("SMTP server temporarily refused the email ($code); will retry.");
        }
        return new DeliveryException('SMTP server rejected the email' . ($code > 0 ? " ($code)" : '') . '.', permanent: true);
    }

    /** Stable per queue row: <cms-email-REF@sender-domain>. */
    public static function messageId(string $reference): string
    {
        $from = Address::create((string) Env::get('MAIL_FROM'))->getAddress();
        $domain = substr($from, (int) strrpos($from, '@') + 1) ?: 'localhost';
        return 'cms-email-' . preg_replace('/[^A-Za-z0-9.-]/', '', $reference) . '@' . $domain;
    }

    /**
     * Brevo HTTP API, classified like SMTP: no connection is transient; a timeout after the
     * request was sent is uncertain; 429/5xx and auth/config errors (401/403) are transient;
     * other 4xx (bad address or payload) are permanent.
     */
    private static function brevo(string $to, string $subject, array $body): ?string
    {
        $from = Address::create(Env::get('MAIL_FROM'));
        $sender = ['email' => $from->getAddress()];
        if ($from->getName() !== '') {
            $sender['name'] = $from->getName();
        }
        try {
            $response = (new Client())->post('https://api.brevo.com/v3/smtp/email', [
                'headers' => ['Accept' => 'application/json', 'api-key' => Env::get('BREVO_API_KEY')],
                'json' => ['sender' => $sender, 'to' => [['email' => $to]], 'subject' => $subject,
                    'htmlContent' => $body['html'], 'textContent' => $body['text']],
                'timeout' => 8,
                'connect_timeout' => 8,
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
        } catch (ConnectException) {
            throw new DeliveryException('Brevo could not be reached; will retry.');
        } catch (TransferException) {
            throw new DeliveryException('Brevo delivery outcome unknown; automatic retry suppressed.', uncertain: true);
        }
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw self::brevoError($status, (string) $response->getBody());
        }
        $data = json_decode((string) $response->getBody(), true);
        return is_string($data['messageId'] ?? null) ? $data['messageId'] : null;
    }

    public static function brevoError(int $status, string $details): DeliveryException
    {
        $key = (string) Env::get('BREVO_API_KEY');
        if ($key !== '') {
            $details = str_replace($key, '[redacted]', $details);
        }
        $details = (string) preg_replace('/(?<=token=)[A-Za-z0-9_-]+/i', '[redacted]', $details);
        $message = "Brevo API error $status: " . mb_substr($details, 0, 500);
        $transient = $status === 429 || $status >= 500 || $status === 401 || $status === 403;
        return new DeliveryException($message, permanent: !$transient);
    }
}
