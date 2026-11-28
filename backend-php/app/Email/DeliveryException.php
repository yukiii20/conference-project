<?php

declare(strict_types=1);

namespace App\Email;

final class DeliveryException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $uncertain = false)
    {
        parent::__construct($message);
    }
}
