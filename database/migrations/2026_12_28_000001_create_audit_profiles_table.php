<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('audit_database.connection');
    }

    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            // A profile is only ever read by its id, so nothing else of it needs a column but what pruning reads.
            $table->id();
            $table->string('profile_id', 64)->unique();
            $table->dateTime('occurred_at', precision: 3);
            $table->unsignedSmallInteger('retention_days')->nullable();
            $table->dateTime('expires_at', precision: 3)->nullable();
            // Text, not JSON: MySQL's JSON type re-sorts object keys, and a record must read back exactly as written.
            $table->longText('document');

            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (string) config('audit_database.tables.profiles', 'audit_profiles');
    }
};
