<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo\Events;

/**
 * Convertroo refused the contact (invalid email, unknown custom field, quota, ...).
 */
class ContactRejected
{
    /**
     * @param  array<string, mixed>  $errors  Validation errors keyed by field.
     */
    public function __construct(
        public readonly string $email,
        public readonly array $errors = [],
    ) {
    }
}
