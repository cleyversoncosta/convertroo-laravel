<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo\Events;

/**
 * The contact was not sent because nothing changed since the last sync.
 */
class ContactSkipped
{
    public function __construct(
        public readonly string $email,
        public readonly ?string $contactId,
    ) {
    }
}
