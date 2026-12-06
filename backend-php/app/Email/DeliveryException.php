<?php

declare(strict_types=1);

namespace App\Email;

/**
 * A delivery attempt that did not succeed.
 *  - uncertain: the provider may have accepted the message; never retried automatically.
 *  - permanent: retrying cannot help (blocked recipient, rejected address); never retried.
 *  - neither: transient; retried with backoff up to InlineEmail::MAX_ATTEMPTS.
 *  - providerWide: the provider refused the whole account or could not be reached (IP not authorised,
 *    key rejected, no credits, rate limit, outage). The message itself is fine: it goes back to the
 *    queue without using up an attempt, and the worker pauses before asking the provider again.
 */
final class DeliveryException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $uncertain = false,
        public readonly bool $permanent = false,
        public readonly bool $providerWide = false,
    ) {
        parent::__construct($message);
    }

    public function isFinal(): bool
    {
        return $this->uncertain || $this->permanent;
    }
}
