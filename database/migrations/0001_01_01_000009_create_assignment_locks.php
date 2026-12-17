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
        $this->schema()->create(config('pbac.table_names.assignment_locks', 'pbac_assignment_locks'), function (Blueprint $table): void {
            $table->char('holder', 64)->primary();
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists(config('pbac.table_names.assignment_locks', 'pbac_assignment_locks'));
    }
};
