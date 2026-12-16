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
        $this->schema()->table(config('pbac.table_names.role_has_permissions'), function (Blueprint $table): void {
            $table->string('condition')->nullable();
        });
    }

    public function down(): void
    {
        $grants = config('pbac.table_names.role_has_permissions');
        if ($this->database()->table($grants)->whereNotNull('condition')->exists()) {
            throw new RuntimeException('Revoke conditional grants before rolling back their condition column.');
        }

        $this->schema()->table($grants, function (Blueprint $table): void {
            $table->dropColumn('condition');
        });
    }
};
