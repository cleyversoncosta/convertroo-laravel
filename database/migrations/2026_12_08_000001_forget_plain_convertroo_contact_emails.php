<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * From 0.3.0 the `email` column holds a hash of the address instead of the
 * address. Rows written by earlier versions can no longer be matched, so
 * they are removed; those contacts are sent once more on their next call.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('convertroo.track.connection');
    }

    public function up(): void
    {
        $table = (string) config('convertroo.track.table', 'convertroo_contacts');

        if (Schema::connection($this->getConnection())->hasTable($table)) {
            // A hash is hexadecimal: only a plain address contains "@".
            DB::connection($this->getConnection())->table($table)->where('email', 'like', '%@%')->delete();
        }
    }

    public function down(): void
    {
        // Nothing to restore: the removed rows were only a cache.
    }
};
