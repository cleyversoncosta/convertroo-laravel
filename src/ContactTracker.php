<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * Remembers what was last sent to Convertroo for each email, so a contact
 * is only sent again when something about it actually changed.
 *
 * Emails are not stored: the `email` column holds a SHA-256 of the workspace
 * scope and the normalised address, which is all a lookup needs.
 */
class ContactTracker
{
    public function __construct(
        private readonly ConnectionResolverInterface $db,
        private readonly ?string $connection,
        private readonly string $table,
        private readonly int $resendAfterDays = 0,
        private readonly string $scope = '',
    ) {
    }

    /**
     * Fingerprint of a contact's own fields (everything except the email).
     *
     * @param  array<string, mixed>  $contact
     */
    public static function hash(array $contact): string
    {
        unset($contact['email']);

        return sha1((string) json_encode(self::sorted($contact)));
    }

    public static function key(mixed $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    /**
     * @param  array<int, string>  $emails
     * @return array<string, array{hash: string, lists: array<int, string>, tags: array<int, string>, id: ?string, synced_at: string}>
     */
    public function find(array $emails): array
    {
        $found = [];
        $ids = [];

        foreach (array_filter($emails) as $email) {
            $ids[$this->id($email)] = $email;
        }

        foreach (array_chunk(array_map('strval', array_keys($ids)), 500) as $chunk) {
            foreach ($this->table()->whereIn('email', $chunk)->get() as $row) {
                $found[$ids[$row->email]] = [
                    'hash' => (string) $row->fields_hash,
                    'lists' => (array) json_decode((string) $row->lists, true),
                    'tags' => (array) json_decode((string) $row->tags, true),
                    'id' => $row->contact_id,
                    'synced_at' => (string) $row->synced_at,
                ];
            }
        }

        return $found;
    }

    /**
     * Whether Convertroo already has exactly this: same fields, already on
     * the list, already carrying every tag. Lists and tags are additive in
     * Convertroo, so everything sent before still counts.
     *
     * @param  array<string, mixed>|null  $record  A row from find().
     * @param  array<int, string>  $tags
     */
    public function isSynced(?array $record, string $hash, ?string $listId, array $tags): bool
    {
        if ($record === null || $record['hash'] !== $hash) {
            return false;
        }

        if ($listId !== null && ! in_array($listId, $record['lists'], true)) {
            return false;
        }

        if (array_diff($tags, $record['tags']) !== []) {
            return false;
        }

        return $this->resendAfterDays <= 0
            || Carbon::parse($record['synced_at'])->gt(Carbon::now()->subDays($this->resendAfterDays));
    }

    /**
     * @param  array<string, array{hash: string, id: ?string}>  $contacts  Keyed by email.
     * @param  array<int, string>  $tags
     */
    public function record(array $contacts, ?string $listId, array $tags): void
    {
        if ($contacts === []) {
            return;
        }

        $known = $this->find(array_map('strval', array_keys($contacts)));
        $now = Carbon::now()->toDateTimeString();
        $rows = [];

        foreach ($contacts as $email => $contact) {
            $lists = $known[$email]['lists'] ?? [];
            $rows[] = [
                'email' => $this->id((string) $email),
                'fields_hash' => $contact['hash'],
                'lists' => json_encode(array_values(array_unique($listId === null ? $lists : [...$lists, $listId]))),
                'tags' => json_encode(array_values(array_unique([...($known[$email]['tags'] ?? []), ...$tags]))),
                'contact_id' => $contact['id'],
                'synced_at' => $now,
            ];
        }

        $this->table()->upsert($rows, ['email'], ['fields_hash', 'lists', 'tags', 'contact_id', 'synced_at']);
    }

    /**
     * Forget one email (or everything) so the next call sends it again.
     */
    public function forget(?string $email = null): void
    {
        $email === null
            ? $this->table()->delete()
            : $this->table()->where('email', $this->id(self::key($email)))->delete();
    }

    /**
     * What stands in for an email in the table. Scoped, so that pointing the
     * app at another workspace does not make its contacts look synced.
     */
    public function id(string $key): string
    {
        return hash('sha256', $this->scope . '|' . $key);
    }

    private function table(): Builder
    {
        return $this->db->connection($this->connection)->table($this->table);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sorted(...), $value);
    }
}
