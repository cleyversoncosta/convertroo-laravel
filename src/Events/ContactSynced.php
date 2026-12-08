<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo\Events;

/**
 * Convertroo accepted the contact.
 */
class ContactSynced
{
    /**
     * @param  bool  $created  True when the contact is new in Convertroo, false when it was updated.
     * @param  string|null  $listId  The list it was added to, if any.
     * @param  array<int, string>  $tags  The tags that were sent.
     */
    public function __construct(
        public readonly string $email,
        public readonly ?string $contactId,
        public readonly bool $created,
        public readonly ?string $listId = null,
        public readonly array $tags = [],
    ) {
    }
}
