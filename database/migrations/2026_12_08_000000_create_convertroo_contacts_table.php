<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('convertroo.track.connection');
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create($this->table(), function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('fields_hash', 40);
            $table->text('lists');
            $table->text('tags');
            $table->string('contact_id')->nullable();
            $table->timestamp('synced_at');
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists($this->table());
    }

    private function table(): string
    {
        return (string) config('convertroo.track.table', 'convertroo_contacts');
    }
};
