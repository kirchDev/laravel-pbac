<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(config('pbac.table_names.role_has_permissions'), function (Blueprint $table): void {
            $table->string('condition')->nullable();
        });
    }

    public function down(): void
    {
        $grants = config('pbac.table_names.role_has_permissions');
        if (DB::table($grants)->whereNotNull('condition')->exists()) {
            throw new RuntimeException('Revoke conditional grants before rolling back their condition column.');
        }

        Schema::table($grants, function (Blueprint $table): void {
            $table->dropColumn('condition');
        });
    }
};
