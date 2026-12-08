<?php

declare(strict_types=1);

namespace Cleyverson\Convertroo\Jobs;

use Cleyverson\Convertroo\ConvertrooClient;
use Cleyverson\Convertroo\Exceptions\ConvertrooException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class AddContactJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [30, 120];

    /**
     * @param  array<int, string>  $tags
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public readonly string $email,
        public readonly ?string $name = null,
        public readonly ?string $list = null,
        public readonly array $tags = [],
        public readonly array $extra = [],
        public readonly bool $force = false,
    ) {
    }

    public function handle(ConvertrooClient $convertroo): void
    {
        try {
            ($this->force ? $convertroo->force() : $convertroo)
                ->addContact($this->email, $this->name, $this->list, $this->tags, $this->extra);
        } catch (ConvertrooException $exception) {
            if ($exception->retryable()) {
                throw $exception;
            }

            // Retrying will not fix an invalid contact, a bad key or an unknown list.
            $this->fail($exception);
        }
    }
}
