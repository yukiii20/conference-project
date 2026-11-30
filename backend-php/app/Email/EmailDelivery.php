<?php

declare(strict_types=1);

namespace App\Email;

use App\Core\Env;
use GuzzleHttp\Client;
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

    public static function send(string $to, string $subject, array $body): ?string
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
            'smtp' => self::smtp($to, $subject, $body),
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

    private static function smtp(string $to, string $subject, array $body): ?string
    {
        $transport = new EsmtpTransport(Env::get('SMTP_HOST'), Env::get('SMTP_PORT') ?? 465, Env::get('SMTP_SECURE'));
        $transport->getStream()->setTimeout(8);
        $transport->setUsername(Env::get('SMTP_USER'));
        $transport->setPassword(Env::get('SMTP_PASS'));
        $email = (new Email())->from(Address::create(Env::get('MAIL_FROM')))->to($to)
            ->subject($subject)->text($body['text'])->html($body['html']);
        try {
            return $transport->send($email)?->getMessageId();
        } catch (UnexpectedResponseException) {
            throw new DeliveryException('SMTP rejected the email.');
        } catch (TransportExceptionInterface) {
            throw new DeliveryException('SMTP delivery outcome unknown; automatic retry suppressed.', true);
        }
    }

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
        } catch (TransferException) {
            throw new DeliveryException('Brevo delivery outcome unknown; automatic retry suppressed.', true);
        }
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            $details = (string) $response->getBody();
            $details = str_replace(Env::get('BREVO_API_KEY'), '[redacted]', $details);
            $details = preg_replace('/(?<=token=)[A-Za-z0-9_-]+/i', '[redacted]', $details);
            throw new DeliveryException("Brevo API error $status: " . mb_substr($details, 0, 500));
        }
        $data = json_decode((string) $response->getBody(), true);
        return is_string($data['messageId'] ?? null) ? $data['messageId'] : null;
    }
}
