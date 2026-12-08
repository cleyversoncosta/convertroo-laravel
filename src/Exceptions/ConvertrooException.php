<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo\Exceptions;

use Cleyverson\Convertroo\ImportResult;
use RuntimeException;
use Throwable;

class ConvertrooException extends RuntimeException
{
    /**
     * What addContacts() had done before a later request failed: contacts
     * already created, updated or skipped. Null outside addContacts().
     */
    public ?ImportResult $partial = null;

    /**
     * Whether trying again later can succeed: network failures, rate limits
     * and server errors. A bad key, a missing scope or an unknown list cannot.
     */
    public function retryable(): bool
    {
        return $this->status === 429
            || $this->status >= 500
            || ($this->status === 0 && $this->getPrevious() !== null);
    }

    /**
     * @param  int  $status  HTTP status returned by Convertroo, or 0 when there was no response.
     * @param  array<string, mixed>  $errors  Validation errors returned by Convertroo, keyed by field.
     */
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly array $errors = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }
}
