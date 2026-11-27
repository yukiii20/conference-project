<?php

declare(strict_types=1);

namespace App\Http;

use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Laravel response adapter that preserves the compatibility kernel's raw
 * header lines. Symfony normalizes some values (notably Cache-Control), so
 * sending through its normal header bag would change the established contract.
 */
final class LegacyApiResponse extends Response
{
    public function __construct(private readonly Output $output)
    {
        $headers = [];
        foreach ($output->headers as [$name, $value]) {
            $headers[$name] = $value;
        }
        // Keep a normal Symfony response representation for Laravel's test client and
        // middleware. Production send() still emits Output's raw header lines unchanged.
        $body = $output->response instanceof StreamedResponse ? '' : $output->body();
        parent::__construct($body, $output->status, $headers);
    }

    public function send(bool $flush = true): static
    {
        $this->output->send();

        return $this;
    }
}
