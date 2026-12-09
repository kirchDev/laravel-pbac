<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\TestCase;
use KirchDev\Pbac\Tests\UlidKeysTestCase;
use KirchDev\Pbac\Tests\UuidKeysTestCase;

pest()->extend(TestCase::class)->in('Feature');
pest()->extend(UuidKeysTestCase::class)->in('UuidKeys');
pest()->extend(UlidKeysTestCase::class)->in('UlidKeys');

function projectContext(int $id): Project
{
    return Project::query()->find($id)
        ?? Project::unguarded(fn () => Project::create(['id' => $id, 'name' => "Project {$id}"]));
}

/**
 * Everything a stopped upgrade has to leave alone.
 *
 * @return array<string, array<string, mixed>|null> null for a table that does not exist
 */
function pbacDatabaseSnapshot(): array
{
    $snapshot = [];
    foreach (config('pbac.table_names') as $table) {
        $snapshot[$table] = ! Schema::hasTable($table) ? null : [
            'columns' => Schema::getColumns($table),
            'indexes' => Schema::getIndexes($table),
            'rows' => DB::table($table)->get()->map(fn (object $row) => json_encode($row))->sort()->values()->all(),
        ];
    }

    return $snapshot;
}
