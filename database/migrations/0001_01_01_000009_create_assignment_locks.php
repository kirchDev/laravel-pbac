<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('pbac.table_names.assignment_locks', 'pbac_assignment_locks'), function (Blueprint $table): void {
            $table->char('holder', 64)->primary();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('pbac.table_names.assignment_locks', 'pbac_assignment_locks'));
    }
};
