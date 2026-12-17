<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use KirchDev\Pbac\Migrations\UsesPbacConnection;

return new class extends Migration
{
    use UsesPbacConnection;

    public function up(): void
    {
        $this->schema()->create(config('pbac.table_names.roles', 'roles'), function (Blueprint $table) {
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
        $this->schema()->dropIfExists(config('pbac.table_names.roles', 'roles'));
    }
};
