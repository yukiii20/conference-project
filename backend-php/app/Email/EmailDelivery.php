<?php

declare(strict_types=1);

namespace App\Email;

use App\Core\Env;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class EmailDelivery
{
    private const CURLE_PEER_FAILED_VERIFICATION = 60;

    /** @var list<array{to: string, subject: string, body: array}>|null Test-only capture (see fake()). */
    private static ?array $captured = null;
    /** Test-only Guzzle handler for the Brevo client (see fakeBrevo()). */
    private static mixed $brevoHandler = null;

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

    /** Tests only: answers Brevo API calls from a Guzzle handler instead of the network. Null restores it. */
    public static function fakeBrevo(?callable $handler): void
    {
        if ($handler !== null && !Env::isTest()) {
            throw new \LogicException('EmailDelivery::fakeBrevo() is only available when NODE_ENV=test.');
        }
        self::$brevoHandler = $handler;
    }

    /**
     * Client for https://api.brevo.com. Certificate verification always stays on. PHP for Windows ships
     * without a CA list, so unless php.ini names one, the Windows certificate store is used.
     */
    public static function brevoClient(): Client
    {
        $options = ['base_uri' => 'https://api.brevo.com/v3/', 'timeout' => 8, 'connect_timeout' => 8,
            'http_errors' => false, 'allow_redirects' => false,
            'headers' => ['Accept' => 'application/json', 'api-key' => (string) Env::get('BREVO_API_KEY')]];
        $curl = [];
        if (PHP_OS_FAMILY === 'Windows' && !ini_get('curl.cainfo') && !ini_get('openssl.cafile')) {
            $curl[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        // BREVO_IP_VERSION=4: always reach Brevo over IPv4. Brevo's IP protection then sees one address
        // (the router's public IPv4) instead of Windows' temporary IPv6 addresses, which change often.
        $ipVersion = Env::get('BREVO_IP_VERSION');
        if ($ipVersion === '4' || $ipVersion === '6') {
            $curl[CURLOPT_IPRESOLVE] = $ipVersion === '4' ? CURL_IPRESOLVE_V4 : CURL_IPRESOLVE_V6;
        }
        if ($curl !== []) {
            $options['curl'] = $curl;
        }
        if (self::$brevoHandler !== null) {
            $options['handler'] = self::$brevoHandler;
        }
        return new Client($options);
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
                // Refused before any message was handed over (greeting, TLS or login): the server, not this message.
                $code = (int) $e->getCode();
                throw new DeliveryException('SMTP server refused the connection or the login' . ($code > 0 ? " ($code)" : '') . '; waiting, will try again.', providerWide: true);
            } catch (TransportExceptionInterface) {
                throw new DeliveryException('SMTP server could not be reached or refused the login; waiting, will try again.', providerWide: true);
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
     * Brevo HTTP API, classified like SMTP: a timeout after the request was sent is uncertain; no
     * connection, 429/5xx, exhausted credits (402), auth/IP/permission errors (401/403) and sender
     * errors refuse the whole account (provider-wide: the message waits, the worker pauses); other
     * 4xx (bad recipient address or payload) are permanent for that message.
     */
    private static function brevo(string $to, string $subject, array $body): ?string
    {
        $from = Address::create(Env::get('MAIL_FROM'));
        $sender = ['email' => $from->getAddress()];
        if ($from->getName() !== '') {
            $sender['name'] = $from->getName();
        }
        try {
            $response = self::brevoClient()->post('smtp/email', [
                'json' => ['sender' => $sender, 'to' => [['email' => $to]], 'subject' => $subject,
                    'htmlContent' => $body['html'], 'textContent' => $body['text']],
            ]);
        } catch (TransferException $e) {
            if (self::requestMayHaveArrived($e)) {
                throw new DeliveryException('Brevo delivery outcome unknown; automatic retry suppressed.', uncertain: true);
            }
            throw new DeliveryException('Brevo could not be reached' . self::certificateHint($e) . ' (network, DNS or firewall); waiting, will try again.', providerWide: true);
        }
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw self::brevoError($status, (string) $response->getBody());
        }
        $data = json_decode((string) $response->getBody(), true);
        return is_string($data['messageId'] ?? null) ? $data['messageId'] : null;
    }

    /**
     * Guzzle also reports a timeout or dropped connection AFTER the request was sent as a
     * ConnectException. Brevo may have accepted that message, so it must not be retried.
     */
    private static function requestMayHaveArrived(TransferException $e): bool
    {
        $context = $e instanceof ConnectException || $e instanceof RequestException ? $e->getHandlerContext() : [];
        return match ($context['errno'] ?? null) {
            null => !$e instanceof ConnectException,
            CURLE_COULDNT_RESOLVE_PROXY, CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_SSL_CONNECT_ERROR,
            self::CURLE_PEER_FAILED_VERIFICATION, CURLE_SSL_CACERT_BADFILE => false,
            CURLE_OPERATION_TIMEOUTED => (float) ($context['pretransfer_time'] ?? 1) > 0,
            default => true,
        };
    }

    public static function certificateHint(TransferException $e): string
    {
        $context = $e instanceof ConnectException || $e instanceof RequestException ? $e->getHandlerContext() : [];
        return in_array($context['errno'] ?? null, [self::CURLE_PEER_FAILED_VERIFICATION, CURLE_SSL_CACERT_BADFILE], true)
            ? ' (its HTTPS certificate could not be verified)' : '';
    }

    public static function brevoError(int $status, string $details): DeliveryException
    {
        $key = (string) Env::get('BREVO_API_KEY');
        if ($key !== '') {
            $details = str_replace($key, '[redacted]', $details);
        }
        $details = (string) preg_replace('/(?<=token=)[A-Za-z0-9_-]+/i', '[redacted]', $details);
        $reply = json_decode($details, true);
        $said = is_array($reply) && is_string($reply['message'] ?? null) ? $reply['message'] : $details;
        $diagnosis = self::brevoDiagnosis($status, $said);
        $message = "Brevo API error $status" . ($diagnosis !== null ? " ($diagnosis)" : '') . ': ' . mb_substr($details, 0, 500);
        // Refusals of the whole account (address, key, permission, credits, rate, outage, sender) are not this
        // message's fault: it waits in the queue. Only a refusal of this message (bad address or content) is final.
        $accountWide = $status === 429 || $status === 402 || $status >= 500 || $status === 401 || $status === 403
            || ($status === 400 && preg_match('/\bsender\b/i', $said) === 1);
        return new DeliveryException($message, permanent: !$accountWide, providerWide: $accountWide);
    }

    /** A short, human explanation of a Brevo refusal, or null when the status says it all. */
    public static function brevoDiagnosis(int $status, string $said): ?string
    {
        if ($status === 401 && preg_match('/unrecogni[sz]ed IP address ([0-9A-Fa-f:.]+)/', $said, $m) === 1) {
            $ip = rtrim($m[1], '.');
            $kind = str_contains($ip, ':') ? 'IPv6' : 'IPv4';
            return "this computer's $kind address $ip is not authorised in Brevo > Security > Authorised IPs";
        }
        return match (true) {
            $status === 401 => 'the API key was rejected: wrong, deleted or deactivated key',
            $status === 403 => 'the key lacks permission or the account is not activated for transactional email',
            $status === 402 => 'the Brevo account has no email credits left',
            $status === 429 => 'Brevo rate limit reached; slowing down',
            $status >= 500 => 'Brevo is having a problem; will try again',
            $status === 400 && preg_match('/\bsender\b/i', $said) === 1 => 'the sender (MAIL_FROM) is not valid or not verified in Brevo',
            default => null,
        };
    }
}
