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
        $tableNames = config('pbac.table_names');
        $rolePivot = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $modelMorphKey = config('pbac.column_names.model_morph_key', 'model_id');
        $primaryKeyType = config('pbac.keys.primary_key_type', 'id');
        $modelMorphKeyType = config('pbac.keys.model_morph_key_type', 'id');

        $this->schema()->create($tableNames['model_has_roles'], function (Blueprint $table) use ($modelMorphKey, $modelMorphKeyType, $primaryKeyType, $rolePivot, $tableNames) {
            $this->addKeyColumn($table, $rolePivot, $primaryKeyType);
            $table->string('model_type');
            $this->addKeyColumn($table, $modelMorphKey, $modelMorphKeyType);

            // Cascade on delete is intentional: an assignment only makes sense while
            // its role exists. Note there is no FK on (model_type, model_id) — that
            // side is polymorphic. HasRoles removes the assignments when a model is
            // hard-deleted through Eloquent. Bulk, quiet and raw SQL deletes bypass
            // that, so the application has to clean up after them.
            $table->foreign($rolePivot)
                ->references('id')
                ->on($tableNames['roles'])
                ->cascadeOnDelete();

            $table->index(['model_type', $modelMorphKey], 'model_has_roles_model_index');
            $table->unique([$rolePivot, 'model_type', $modelMorphKey], 'model_has_roles_role_model_unique');
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists(config('pbac.table_names.model_has_roles', 'model_has_roles'));
    }

    private function addKeyColumn(Blueprint $table, string $column, string $type, bool $nullable = false): void
    {
        $definition = match ($type) {
            'uuid' => $table->uuid($column),
            'ulid' => $table->ulid($column),
            default => $table->unsignedBigInteger($column),
        };

        if ($nullable) {
            $definition->nullable();
        }
    }
};
