<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo\Exceptions;

/**
 * Convertroo accepted the request but refused this contact
 * (invalid email, unknown custom field, contact quota reached, ...).
 */
class ContactRejectedException extends ConvertrooException
{
    /**
     * @param  array<string, mixed>  $errors
     */
    public function __construct(public readonly string $email, array $errors = [])
    {
        $first = collect($errors)->flatten()->first();

        parent::__construct(
            "Convertroo rejected contact [{$email}]" . ($first ? ": {$first}" : '.'),
            422,
            $errors,
        );
    }
}
