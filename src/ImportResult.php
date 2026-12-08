<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo;

class ImportResult
{
    /**
     * @param  array<int, array{index: int, status: string, id?: ?string, errors?: array<string, mixed>}>  $rows
     *         One row per input contact; `index` is its zero-based position in the input and
     *         `status` is created, updated, skipped (unchanged, not sent) or failed.
     * @param  array<int, string>  $importIds  Convertroo import run ids (one per request).
     */
    public function __construct(
        public readonly array $rows = [],
        public readonly array $importIds = [],
    ) {
    }

    /**
     * @param  array<string, mixed>  $response
     * @param  array<int, int>  $indexes  Position in the full input of each contact in this batch.
     */
    public static function fromResponse(array $response, array $indexes): self
    {
        $rows = array_map(
            fn (array $row) => ['index' => $indexes[(int) $row['index']] ?? (int) $row['index']] + $row,
            array_values((array) ($response['results'] ?? [])),
        );

        return new self($rows, isset($response['import_id']) ? [(string) $response['import_id']] : []);
    }

    /**
     * One result out of several, ordered by position in the input.
     *
     * @param  array<int, self>  $parts
     */
    public static function combine(array $parts): self
    {
        $rows = array_merge([], ...array_map(fn (self $part) => $part->rows, $parts));
        usort($rows, fn (array $a, array $b) => $a['index'] <=> $b['index']);

        return new self($rows, array_merge([], ...array_map(fn (self $part) => $part->importIds, $parts)));
    }

    public function merge(self $other): self
    {
        $rows = array_merge($this->rows, $other->rows);
        usort($rows, fn (array $a, array $b) => $a['index'] <=> $b['index']);

        return new self($rows, array_merge($this->importIds, $other->importIds));
    }

    /** Contacts not sent because nothing changed since the last sync. */
    public function skippedCount(): int
    {
        return $this->count('skipped');
    }

    /** @return array<int, array<string, mixed>> */
    public function succeeded(): array
    {
        return array_values(array_filter($this->rows, fn (array $row) => $row['status'] !== 'failed'));
    }

    /** @return array<int, array<string, mixed>> */
    public function failures(): array
    {
        return array_values(array_filter($this->rows, fn (array $row) => $row['status'] === 'failed'));
    }

    public function hasFailures(): bool
    {
        return $this->failures() !== [];
    }

    public function createdCount(): int
    {
        return $this->count('created');
    }

    public function updatedCount(): int
    {
        return $this->count('updated');
    }

    public function failedCount(): int
    {
        return $this->count('failed');
    }

    private function count(string $status): int
    {
        return count(array_filter($this->rows, fn (array $row) => $row['status'] === $status));
    }
}
