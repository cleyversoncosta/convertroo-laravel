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

    /** How many input contacts are read and looked up in the tracking table at a time. */
    private const LOOKUP_SIZE = 500;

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
     * @param  string|null  $list  List UUID or list name. Null leaves list membership untouched.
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

        return (string) ($result->succeeded()[0]['id'] ?? '');
    }

    /**
     * Add (or update) many contacts. The list and tags apply to all of them.
     * Batches larger than 100 are split into several requests.
     *
     * Rejected rows do not throw: inspect the returned ImportResult. When a
     * request fails, the exception's `partial` holds the result so far.
     * With tracking enabled, contacts that have not changed since they were
     * last sent are not sent again (status `skipped`).
     *
     * @param  iterable<int, array<string, mixed>|string>  $contacts  Contact arrays (with at least `email`) or plain emails.
     * @param  array<int, string>  $tags
     */
    public function addContacts(iterable $contacts, ?string $list = null, array $tags = []): ImportResult
    {
        $tags = $this->normalizeTags($tags);
        $payload = $tags === [] ? [] : ['tags' => $tags];
        $listId = null;
        $first = true;

        /** @var array<int, ImportResult> $parts */
        $parts = [];
        $pending = []; // input index => contact, waiting to fill a request
        $meta = [];    // input index => ['key' => normalised email, 'hash' => fields fingerprint]

        $flush = function (array $batch) use (&$parts, &$meta, &$payload, &$listId, $tags): void {
            $parts[] = $this->sendBatch($batch, $meta, $payload, $listId, $tags);

            foreach (array_keys($batch) as $index) {
                unset($meta[$index]);
            }
        };

        try {
            // The input is read a slice at a time, so a lazy collection or a
            // cursor is never held in memory as a whole.
            foreach ($this->slices($contacts) as $rows) {
                if ($first) {
                    $first = false;

                    if ($list !== null && $list !== '') {
                        $listId = $this->resolveListId((string) $list);
                        $payload = ['list_id' => $listId] + $payload;
                    }
                }

                foreach ($rows as $index => $row) {
                    $meta[$index] = ['key' => ContactTracker::key($row['email'] ?? ''), 'hash' => ContactTracker::hash($row)];
                }

                // Leave out contacts Convertroo already has in exactly this state.
                if ($this->tracker !== null && ! $this->force) {
                    $known = $this->known(array_column(array_intersect_key($meta, $rows), 'key'));
                    $skipped = [];
                    $all = $rows;

                    foreach ($all as $index => $row) {
                        $record = $known[$meta[$index]['key']] ?? null;

                        if ($this->tracker->isSynced($record, $meta[$index]['hash'], $listId, $tags)) {
                            $skipped[] = ['index' => $index, 'status' => 'skipped', 'id' => $record['id']];
                            unset($rows[$index], $meta[$index]);
                        }
                    }

                    if ($skipped !== []) {
                        $parts[] = $part = new ImportResult($skipped);
                        $this->report($part, $all, $listId, $tags);
                    }
                }

                $pending += $rows;

                while (count($pending) >= self::BATCH_SIZE) {
                    $flush(array_slice($pending, 0, self::BATCH_SIZE, true));
                    $pending = array_slice($pending, self::BATCH_SIZE, null, true);
                }
            }

            if ($pending !== []) {
                $flush($pending);
            }
        } catch (ConvertrooException $exception) {
            // Earlier requests of this call may have gone through.
            $exception->partial = ImportResult::combine($parts);

            throw $exception;
        }

        return ImportResult::combine($parts);
    }

    /**
     * Normalise the input and cut it into slices, keeping each contact's
     * position in the input as its key.
     *
     * @param  iterable<int, array<string, mixed>|string>  $contacts
     * @return \Generator<int, array<int, array<string, mixed>>>
     */
    private function slices(iterable $contacts): \Generator
    {
        $confirmed = (bool) ($this->config['confirmed'] ?? false);
        $slice = [];
        $index = 0;

        foreach ($contacts as $contact) {
            $row = is_array($contact) ? $contact : ['email' => (string) $contact];
            $slice[$index++] = $row + ['confirmed' => $confirmed];

            if (count($slice) === self::LOOKUP_SIZE) {
                yield $slice;
                $slice = [];
            }
        }

        if ($slice !== []) {
            yield $slice;
        }
    }

    /**
     * Send one request and remember what Convertroo accepted.
     *
     * @param  array<int, array<string, mixed>>  $batch  Contacts by input index.
     * @param  array<int, array{key: string, hash: string}>  $meta
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $tags
     */
    private function sendBatch(array $batch, array $meta, array $payload, ?string $listId, array $tags): ImportResult
    {
        $response = $this->send('post', 'contacts/import', $payload + ['contacts' => array_values($batch)]);
        $results = $response->json('results');

        $valid = is_array($results) && count($results) === count($batch);

        foreach ($valid ? $results : [] as $row) {
            $valid = $valid && is_array($row) && isset($row['index'], $row['status']);
        }

        if (! $valid) {
            $message = 'Convertroo returned an unexpected response: expected one result per contact.';
            $this->logger?->error($message, ['status' => $response->status(), 'path' => 'contacts/import']);

            throw new ConvertrooException($message, $response->status());
        }

        $sent = ImportResult::fromResponse((array) $response->json(), array_keys($batch));

        if ($this->tracker !== null) {
            $synced = [];

            foreach ($sent->succeeded() as $row) {
                $key = $meta[$row['index']]['key'] ?? '';

                if ($key !== '') {
                    $synced[$key] = ['hash' => $meta[$row['index']]['hash'], 'id' => isset($row['id']) ? (string) $row['id'] : null];
                }
            }

            $this->remember($synced, $listId, $tags);
        }

        $this->report($sent, $batch, $listId, $tags);

        return $sent;
    }

    /**
     * What the tracker knows about these emails. Tracking is an optimisation:
     * when its table cannot be read, every contact is simply sent.
     *
     * @param  array<int, string>  $keys
     * @return array<string, array<string, mixed>>
     */
    private function known(array $keys): array
    {
        try {
            return $this->tracker?->find($keys) ?? [];
        } catch (\Throwable $exception) {
            $this->trackingFailed($exception);

            return [];
        }
    }

    /**
     * @param  array<string, array{hash: string, id: ?string}>  $synced
     * @param  array<int, string>  $tags
     */
    private function remember(array $synced, ?string $listId, array $tags): void
    {
        try {
            $this->tracker?->record($synced, $listId, $tags);
        } catch (\Throwable $exception) {
            // The contacts are already in Convertroo: failing here would make
            // the caller (or a queued job) send them again.
            $this->trackingFailed($exception);
        }
    }

    private function trackingFailed(\Throwable $exception): void
    {
        $this->logger?->warning('Convertroo contact tracking is unavailable (has `php artisan migrate` been run?). Contacts are sent without it.', [
            'error' => $exception->getMessage(),
        ]);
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
        return AddContactJob::dispatch($email, $name, $list, $tags, $extra, $this->force)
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
                fn (int $attempt, ?\Throwable $exception = null) => $this->retryDelay($attempt, $exception),
                fn ($exception) => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException
                        && ($exception->response->serverError() || $exception->response->status() === 429)),
                throw: false,
            );
    }

    /**
     * Milliseconds to wait before the next attempt: the configured delay,
     * doubled on each attempt, or the server's Retry-After when that is
     * longer. Never more than `retry_max_delay_ms`.
     *
     * @internal
     */
    public function retryDelay(int $attempt, ?\Throwable $exception = null): int
    {
        $delay = max(0, (int) ($this->config['retry_delay_ms'] ?? 500)) * 2 ** min(10, max(0, $attempt - 1));

        if ($exception instanceof RequestException) {
            $after = trim((string) $exception->response->header('Retry-After'));

            if (is_numeric($after)) {
                $delay = max($delay, (int) round((float) $after * 1000));
            } elseif ($after !== '' && ($date = strtotime($after)) !== false) {
                $delay = max($delay, ($date - time()) * 1000);
            }
        }

        return (int) min($delay, max(0, (int) ($this->config['retry_max_delay_ms'] ?? 5000)));
    }
}
