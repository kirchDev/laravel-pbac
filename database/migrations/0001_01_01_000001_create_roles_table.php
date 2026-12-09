<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('pbac.table_names.roles', 'roles'), function (Blueprint $table) {
            match (config('pbac.keys.primary_key_type', 'id')) {
                'uuid' => $table->uuid('id')->primary(),
                'ulid' => $table->ulid('id')->primary(),
                default => $table->id(),
            };
            $table->string('name');
            $table->timestamps();
            $table->unique('name', 'roles_name_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('pbac.table_names.roles', 'roles'));
    }
};
