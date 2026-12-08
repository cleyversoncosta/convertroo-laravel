<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo;

use Cleyverson\Convertroo\Exceptions\ContactRejectedException;
use Cleyverson\Convertroo\Exceptions\ConvertrooException;
use Cleyverson\Convertroo\Jobs\AddContactJob;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

class ConvertrooClient
{
    /** Convertroo accepts at most this many contacts per request. */
    public const BATCH_SIZE = 100;

    /** @var array<string, string>|null lower-cased list name => list id */
    private ?array $listIds = null;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly Factory $http,
        private readonly array $config,
        private readonly ?ContactTracker $tracker = null,
        private readonly ?\Illuminate\Contracts\Cache\Repository $cache = null,
        private readonly ?\Illuminate\Contracts\Events\Dispatcher $events = null,
        private readonly ?\Psr\Log\LoggerInterface $logger = null,
    ) {
    }

    private bool $force = false;

    /**
     * Add (or update) one contact.
     *
     * @param  string|null  $list  List UUID or list name. Null uses the configured default.
     * @param  array<int, string>  $tags
     * @param  array<string, mixed>  $extra  Other contact fields: first_name, last_name, phone,
     *                                       company, attributes, confirmed.
     * @return string The Convertroo contact id.
     *
     * @throws ContactRejectedException When Convertroo refuses the contact (e.g. invalid email).
     * @throws ConvertrooException On configuration, authentication or transport failures.
     */
    public function addContact(string $email, ?string $name = null, ?string $list = null, array $tags = [], array $extra = []): string
    {
        $contact = ['email' => $email] + $extra;

        if ($name !== null && $name !== '') {
            $contact['name'] = $name;
        }

        $result = $this->addContacts([$contact], $list, $tags);

        if ($result->hasFailures()) {
            throw new ContactRejectedException($email, $result->failures()[0]['errors'] ?? []);
        }

        return (string) $result->succeeded()[0]['id'];
    }

    /**
     * Add (or update) many contacts. The list and tags apply to all of them.
     * Batches larger than 100 are split into several requests.
     *
     * Rejected rows do not throw: inspect the returned ImportResult.
     * With tracking enabled, contacts that have not changed since they were
     * last sent are not sent again (status `skipped`).
     *
     * @param  iterable<int, array<string, mixed>|string>  $contacts  Contact arrays (with at least `email`) or plain emails.
     * @param  array<int, string>  $tags
     */
    public function addContacts(iterable $contacts, ?string $list = null, array $tags = []): ImportResult
    {
        $rows = [];

        foreach ($contacts as $contact) {
            $row = is_array($contact) ? $contact : ['email' => (string) $contact];
            $rows[] = $row + ['confirmed' => (bool) ($this->config['confirmed'] ?? false)];
        }

        if ($rows === []) {
            return new ImportResult();
        }

        $payload = [];
        $listId = null;
        $list ??= $this->config['list'] ?? null;

        if ($list !== null && $list !== '') {
            $payload['list_id'] = $listId = $this->resolveListId((string) $list);
        }

        $tags = $this->normalizeTags(array_merge((array) ($this->config['tags'] ?? []), $tags));

        if ($tags !== []) {
            $payload['tags'] = $tags;
        }

        $keys = array_map(fn (array $row) => ContactTracker::key($row['email'] ?? ''), $rows);
        $hashes = array_map(ContactTracker::hash(...), $rows);
        $result = new ImportResult();
        $pending = $rows;

        // Leave out contacts Convertroo already has in exactly this state.
        if ($this->tracker !== null && ! $this->force) {
            $known = $this->tracker->find($keys);
            $skipped = [];

            foreach ($rows as $index => $row) {
                $record = $known[$keys[$index]] ?? null;

                if ($this->tracker->isSynced($record, $hashes[$index], $listId, $tags)) {
                    $skipped[] = ['index' => $index, 'status' => 'skipped', 'id' => $record['id']];
                    unset($pending[$index]);
                }
            }

            $result = new ImportResult($skipped);
            $this->report($result, $rows, $listId, $tags);
        }

        foreach (array_chunk($pending, self::BATCH_SIZE, true) as $batch) {
            $response = $this->send('post', 'contacts/import', $payload + ['contacts' => array_values($batch)]);
            $sent = ImportResult::fromResponse((array) $response->json(), array_keys($batch));

            if ($this->tracker !== null) {
                $synced = [];

                foreach ($sent->succeeded() as $row) {
                    if ($keys[$row['index']] !== '') {
                        $synced[$keys[$row['index']]] = ['hash' => $hashes[$row['index']], 'id' => $row['id'] ?? null];
                    }
                }

                $this->tracker->record($synced, $listId, $tags);
            }

            $this->report($sent, $rows, $listId, $tags);
            $result = $result->merge($sent);
        }

        return $result;
    }

    /**
     * Fire an event per contact and log what happened.
     *
     * @param  array<int, array<string, mixed>>  $rows  The input contacts, by index.
     * @param  array<int, string>  $tags
     */
    private function report(ImportResult $part, array $rows, ?string $listId, array $tags): void
    {
        if ($part->rows === []) {
            return;
        }

        foreach ($part->rows as $row) {
            $email = (string) ($rows[$row['index']]['email'] ?? '');
            $id = isset($row['id']) ? (string) $row['id'] : null;

            $this->events?->dispatch(match ($row['status']) {
                'failed' => new Events\ContactRejected($email, (array) ($row['errors'] ?? [])),
                'skipped' => new Events\ContactSkipped($email, $id),
                default => new Events\ContactSynced($email, $id, $row['status'] === 'created', $listId, $tags),
            });

            if ($row['status'] === 'failed') {
                $this->logger?->warning('Convertroo rejected a contact.', [
                    'email' => $email,
                    'errors' => $row['errors'] ?? [],
                ]);
            }
        }

        // Skips are routine, so they only show up at debug level.
        $sent = $part->skippedCount() < count($part->rows);

        $this->logger?->log($sent ? 'info' : 'debug', $sent ? 'Convertroo contacts sent.' : 'Convertroo contacts unchanged, not sent.', array_filter([
            'created' => $part->createdCount(),
            'updated' => $part->updatedCount(),
            'skipped' => $part->skippedCount(),
            'failed' => $part->failedCount(),
        ]) + array_filter(['list_id' => $listId, 'tags' => $tags, 'import_id' => $part->importIds[0] ?? null]));
    }

    /**
     * A client that sends contacts even when they have not changed.
     */
    public function force(): static
    {
        $client = clone $this;
        $client->force = true;

        return $client;
    }

    /**
     * Forget what was sent for one email (or, with no argument, for all of
     * them), so the next call sends it again.
     */
    public function forget(?string $email = null): void
    {
        $this->tracker?->forget($email);
    }

    /**
     * Queue a contact to be added in the background.
     *
     * @param  array<int, string>  $tags
     * @param  array<string, mixed>  $extra
     */
    public function queue(string $email, ?string $name = null, ?string $list = null, array $tags = [], array $extra = []): PendingDispatch
    {
        return AddContactJob::dispatch($email, $name, $list, $tags, $extra)
            ->onConnection($this->config['queue']['connection'] ?? null)
            ->onQueue($this->config['queue']['name'] ?? null);
    }

    /**
     * The workspace's lists, segments, custom fields and existing tags.
     *
     * @return array{lists: array<int, array{id: string, name: string}>, segments: array<int, mixed>, fields: array<int, mixed>, tags: array<int, string>}
     */
    public function options(): array
    {
        return (array) $this->send('get', 'contacts/import-options')->json();
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    public function lists(): array
    {
        return array_values((array) ($this->options()['lists'] ?? []));
    }

    /**
     * Turn a list UUID or a list name into a list id.
     */
    public function resolveListId(string $list): string
    {
        $list = trim($list);

        if (Str::isUuid($list)) {
            return $list;
        }

        $key = mb_strtolower($list);

        $this->listIds ??= $this->cache?->get($this->listCacheKey());

        // Refetch once on a miss: the list may have been created after the
        // names were cached.
        if (! isset($this->listIds[$key])) {
            $this->listIds = [];

            foreach ($this->lists() as $item) {
                $this->listIds[mb_strtolower(trim((string) $item['name']))] ??= (string) $item['id'];
            }

            $this->cache?->put($this->listCacheKey(), $this->listIds, 86400);
        }

        return $this->listIds[$key]
            ?? throw new ConvertrooException("Convertroo list [{$list}] was not found in this workspace.");
    }

    /**
     * @param  array<int, mixed>  $tags
     * @return array<int, string>
     */
    private function normalizeTags(array $tags): array
    {
        $tags = array_map(fn ($tag) => mb_strtolower(trim((string) $tag)), $tags);

        return array_values(array_unique(array_filter($tags, fn ($tag) => $tag !== '')));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function send(string $method, string $path, array $data = []): Response
    {
        try {
            $response = $this->request()->{$method}($path, $data);
        } catch (ConnectionException $exception) {
            $this->logger?->error('Could not reach Convertroo.', ['path' => $path, 'error' => $exception->getMessage()]);

            throw new ConvertrooException('Could not reach Convertroo: ' . $exception->getMessage(), previous: $exception);
        }

        if ($response->successful()) {
            return $response;
        }

        if ($response->status() === 404) {
            // A cached list name may point at a list that no longer exists.
            $this->listIds = null;
            $this->cache?->forget($this->listCacheKey());
        }

        $message = match ($response->status()) {
            401 => 'Convertroo rejected the API key.',
            403 => 'The Convertroo API key is missing the contacts:write scope.',
            404 => 'The Convertroo list or segment was not found in this workspace.',
            422 => 'Convertroo rejected the request: ' . ($response->json('message') ?? 'validation failed') . '.',
            429 => 'Convertroo rate limit exceeded.',
            default => "Convertroo request failed with HTTP {$response->status()}.",
        };

        $this->logger?->error($message, ['status' => $response->status(), 'path' => $path]);

        throw new ConvertrooException($message, $response->status(), (array) ($response->json('errors') ?? []));
    }

    private function listCacheKey(): string
    {
        return 'convertroo:lists:' . sha1(($this->config['url'] ?? '') . '|' . ($this->config['key'] ?? ''));
    }

    private function request(): PendingRequest
    {
        $key = (string) ($this->config['key'] ?? '');
        $url = rtrim((string) ($this->config['url'] ?? ''), '/');

        if ($key === '' || $url === '') {
            throw new ConvertrooException('Convertroo is not configured: set CONVERTROO_API_KEY (and CONVERTROO_URL).');
        }

        return $this->http
            ->baseUrl($url . '/api/v1')
            ->withToken($key)
            ->acceptJson()
            ->asJson()
            ->timeout((int) ($this->config['timeout'] ?? 30))
            ->retry(
                max(1, (int) ($this->config['retries'] ?? 3)),
                (int) ($this->config['retry_delay_ms'] ?? 500),
                fn ($exception) => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException
                        && ($exception->response->serverError() || $exception->response->status() === 429)),
                throw: false,
            );
    }
}
