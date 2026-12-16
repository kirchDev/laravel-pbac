<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use KirchDev\Pbac\Console\MigrateFromSpatieCommand;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\UlidPermission;
use KirchDev\Pbac\Tests\Fixtures\UlidRole;
use KirchDev\Pbac\Tests\Fixtures\UuidPermission;
use KirchDev\Pbac\Tests\Fixtures\UuidRole;

beforeEach(function () {
    // Move the PBAC tables aside so the source defaults (`roles`, `permissions`, …) are free for Spatie fixtures.
    config()->set('pbac.table_names', [
        'roles' => 'pbac_roles',
        'permissions' => 'pbac_permissions',
        'role_has_permissions' => 'pbac_role_has_permissions',
        'model_has_roles' => 'pbac_model_has_roles',
    ]);

    // The command is gated behind config('pbac.commands.migrate_from_spatie'). The package
    // service provider has already booted by this point, so register the command directly
    // here to simulate an environment where the flag was on at boot time.
    config()->set('pbac.commands.migrate_from_spatie', true);
    Artisan::registerCommand(app(MigrateFromSpatieCommand::class));

    // Rerun the package migrations under the renamed targets.
    $this->artisan('migrate:fresh')->run();
    $this->migratePackageMigrations();

    createSpatieFixtureTables();
});

function createSpatieFixtureTables(string $keyType = 'id', ?string $collation = null): void
{
    $addKey = function (Blueprint $table, string $column) use ($keyType, $collation): void {
        if ($keyType === 'id') {
            $column === 'id' ? $table->id() : $table->unsignedBigInteger($column);

            return;
        }
        $definition = $keyType === 'uuid' ? $table->uuid($column) : $table->ulid($column);
        if ($collation !== null) {
            $definition->collation($collation);
        }
        if ($column === 'id') {
            $definition->primary();
        }
    };
    Schema::create('permissions', function (Blueprint $table) use ($addKey) {
        $addKey($table, 'id');
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();

        $table->unique(['name', 'guard_name']);
    });

    Schema::create('roles', function (Blueprint $table) use ($addKey) {
        $addKey($table, 'id');
        $table->unsignedBigInteger('team_id')->nullable()->index();
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();

        $table->unique(['team_id', 'name', 'guard_name']);
    });

    Schema::create('role_has_permissions', function (Blueprint $table) use ($addKey) {
        $addKey($table, 'permission_id');
        $addKey($table, 'role_id');

        $table->primary(['permission_id', 'role_id']);
    });

    // Note: real spatie/laravel-permission tables include team_id in the composite
    // primary key. We drop that here because PostgreSQL refuses NULL in PK columns
    // while SQLite tolerates it. The migration logic under test is agnostic to the
    // source-side primary-key shape — only column presence/values matter.
    Schema::create('model_has_roles', function (Blueprint $table) use ($addKey) {
        $addKey($table, 'role_id');
        $table->unsignedBigInteger('team_id')->nullable()->index();
        $table->string('model_type');
        $table->unsignedBigInteger('model_id');

        $table->index(['model_id', 'model_type'], 'spatie_model_roles_model_index');
        $table->unique(['team_id', 'role_id', 'model_id', 'model_type'], 'spatie_model_roles_unique');
    });

    Schema::create('model_has_permissions', function (Blueprint $table) use ($addKey) {
        $addKey($table, 'permission_id');
        $table->unsignedBigInteger('team_id')->nullable()->index();
        $table->string('model_type');
        $table->unsignedBigInteger('model_id');

        $table->index(['model_id', 'model_type'], 'spatie_model_permissions_model_index');
        $table->unique(['team_id', 'permission_id', 'model_id', 'model_type'], 'spatie_model_permissions_unique');
    });
}

function seedSpatieFixture(): void
{
    DB::table('permissions')->insert([
        ['id' => 1, 'name' => 'posts.update', 'guard_name' => 'web', 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00'],
        ['id' => 2, 'name' => 'posts.delete', 'guard_name' => 'web', 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00'],
        ['id' => 3, 'name' => 'billing.view', 'guard_name' => 'api', 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00'],
    ]);

    DB::table('roles')->insert([
        ['id' => 1, 'team_id' => null, 'name' => 'admin', 'guard_name' => 'web', 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00'],
        ['id' => 2, 'team_id' => 1, 'name' => 'editor', 'guard_name' => 'web', 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00'],
        ['id' => 3, 'team_id' => 2, 'name' => 'editor', 'guard_name' => 'web', 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00'],
    ]);

    DB::table('role_has_permissions')->insert([
        ['role_id' => 1, 'permission_id' => 1],
        ['role_id' => 1, 'permission_id' => 2],
        ['role_id' => 2, 'permission_id' => 1],
        ['role_id' => 3, 'permission_id' => 1],
    ]);

    DB::table('model_has_roles')->insert([
        ['role_id' => 1, 'team_id' => null, 'model_type' => 'App\\Models\\User', 'model_id' => 10],
        ['role_id' => 2, 'team_id' => 1, 'model_type' => 'App\\Models\\User', 'model_id' => 20],
    ]);

    DB::table('model_has_permissions')->insert([
        ['permission_id' => 2, 'team_id' => 1, 'model_type' => 'App\\Models\\User', 'model_id' => 30],
    ]);
}

it('imports every grant and membership across page boundaries with tied role or holder keys', function () {
    DB::table('roles')->insert(['id' => 1, 'name' => 'editor', 'guard_name' => 'web']);
    DB::table('roles')->insert(['id' => 2, 'name' => 'observer', 'guard_name' => 'web']);
    DB::table('model_has_roles')->insert(['role_id' => 1, 'model_type' => 'User', 'model_id' => 7, 'team_id' => 1]);
    $ids = range(1, 1003);
    $name = static fn (int $id): string => sprintf('ability.%04d', $id);
    foreach (array_chunk(array_reverse($ids), 150) as $chunk) {
        DB::table('permissions')->insert(array_map(fn ($id) => ['id' => $id, 'name' => $name($id), 'guard_name' => 'web'], $chunk));
        DB::table('role_has_permissions')->insert(array_map(fn ($id) => ['role_id' => 1, 'permission_id' => $id], $chunk));
        DB::table('model_has_roles')->insert(array_map(fn ($id) => ['role_id' => 2, 'model_type' => 'User', 'model_id' => 7, 'team_id' => $id], $chunk));
        DB::table('model_has_permissions')->insert(array_map(fn ($id) => ['permission_id' => $id, 'model_type' => 'User', 'model_id' => 8, 'team_id' => 1], $chunk));
    }

    if (DB::getDriverName() === 'sqlite') {
        // Switch between two valid scan orders across pages without changing any source row.
        DB::statement('CREATE INDEX source_grant_scan ON role_has_permissions(role_id, permission_id DESC)');
        DB::listen(function ($query) {
            if (str_contains($query->sql, '"role_has_permissions" as "pivot"') && str_contains($query->sql, 'limit 1000 offset 0')) {
                DB::statement('DROP INDEX source_grant_scan');
                DB::statement('CREATE INDEX source_grant_scan ON role_has_permissions(role_id, permission_id ASC)');
            }
        });
    }

    $this->artisan('pbac:migrate-from-spatie', [
        '--with-teams' => true, '--team-model' => Project::class, '--collapse-direct-permissions' => true, '--commit' => true,
    ])->assertSuccessful();

    $grants = fn ($roleId) => DB::table('pbac_role_has_permissions as grants')
        ->join('pbac_permissions as p', 'p.id', '=', 'grants.permission_id')
        ->where('grants.role_id', $roleId)->orderBy('p.name')->pluck('p.name')->all();
    $typed = DB::table('pbac_roles')->where('name', 'editor')->where('context_type', Project::class)->sole();
    $synthetic = DB::table('pbac_roles')->where('name', 'user:8:team:1')->sole();
    $abilities = array_map($name, $ids);
    expect($grants(1))->toBe($abilities)
        ->and($grants($typed->id))->toBe($abilities)
        ->and($grants($synthetic->id))->toBe($abilities)
        ->and(DB::table('pbac_model_has_roles')->join('pbac_roles', 'pbac_roles.id', '=', 'role_id')->where('name', 'observer')->where('model_id', 7)->pluck('context_id')
            ->map(fn ($id) => (int) $id)->sort()->values()->all())->toBe($ids)
        ->and(DB::table('pbac_model_has_roles')->where('role_id', $synthetic->id)->where('model_id', 8)->exists())->toBeTrue()
        ->and($synthetic->context_id)->toBe('1');
});

it('dry-runs the migration without persisting anything', function () {
    seedSpatieFixture();

    $this->artisan('pbac:migrate-from-spatie', ['--with-teams' => true, '--team-model' => Project::class])
        ->assertSuccessful();

    expect(DB::table('pbac_permissions')->count())->toBe(0)
        ->and(DB::table('pbac_roles')->count())->toBe(0)
        ->and(DB::table('pbac_role_has_permissions')->count())->toBe(0)
        ->and(DB::table('pbac_model_has_roles')->count())->toBe(0);
});

it('rejects all flat role name collisions across guards before writing', function (bool $commit) {
    DB::table('roles')->insert([
        ['id' => 1, 'name' => 'editor', 'guard_name' => 'web'],
        ['id' => 2, 'name' => 'editor', 'guard_name' => 'api'],
        ['id' => 3, 'name' => 'reader', 'guard_name' => 'web'],
        ['id' => 4, 'name' => 'reader', 'guard_name' => 'internal'],
    ]);
    DB::table('permissions')->insert(['id' => 1, 'name' => 'posts.read', 'guard_name' => 'web']);
    DB::table('pbac_roles')->insert(['name' => 'reader']);

    expect(Artisan::call('pbac:migrate-from-spatie', ['--commit' => $commit]))->toBe(1)
        ->and(Artisan::output())->toContain('editor (guards: api, web)', 'reader (guards: internal, web)', '--guard', '--guard-prefix', '--merge-guards')
        ->and(DB::table('pbac_roles')->pluck('name')->all())->toBe(['reader'])
        ->and(DB::table('pbac_permissions')->count())->toBe(0);
})->with(['dry run' => [false], 'commit' => [true]]);

it('checks flat guard collisions using the destination name collation', function () {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('This fixture uses SQLite NOCASE.');
    }
    Schema::table('pbac_roles', fn (Blueprint $table) => $table->string('name')->collation('NOCASE')->change());
    DB::table('roles')->insert([
        ['id' => 1, 'name' => 'editor', 'guard_name' => 'web'],
        ['id' => 2, 'name' => 'EDITOR', 'guard_name' => 'api'],
    ]);

    expect(Artisan::call('pbac:migrate-from-spatie'))->toBe(1)
        ->and(strtolower(Artisan::output()))->toContain('editor (guards: api, web)');
});

it('resolves flat guard collisions with the selected import option', function (array $options, array $expectedRoles) {
    DB::table('roles')->insert([
        ['id' => 1, 'name' => 'editor', 'guard_name' => 'web'],
        ['id' => 2, 'name' => 'editor', 'guard_name' => 'api'],
    ]);
    DB::table('permissions')->insert([
        ['id' => 1, 'name' => 'posts.update', 'guard_name' => 'web'],
        ['id' => 2, 'name' => 'posts.read', 'guard_name' => 'api'],
    ]);
    DB::table('role_has_permissions')->insert([
        ['role_id' => 1, 'permission_id' => 1],
        ['role_id' => 2, 'permission_id' => 2],
    ]);
    DB::table('model_has_roles')->insert([
        ['role_id' => 1, 'model_type' => 'user', 'model_id' => 10],
        ['role_id' => 2, 'model_type' => 'user', 'model_id' => 20],
    ]);

    $options['--commit'] = true;
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();

    expect(DB::table('pbac_roles')->orderBy('name')->pluck('name')->all())->toBe(array_keys($expectedRoles));
    foreach ($expectedRoles as $name => [$permissions, $holders]) {
        $roleId = DB::table('pbac_roles')->where('name', $name)->value('id');
        expect(DB::table('pbac_role_has_permissions')->where('role_id', $roleId)
            ->join('pbac_permissions', 'pbac_permissions.id', '=', 'permission_id')->orderBy('name')->pluck('name')->all())->toBe($permissions)
            ->and(DB::table('pbac_model_has_roles')->where('role_id', $roleId)->orderBy('model_id')->pluck('model_id')->all())->toBe($holders);
    }
})->with([
    'single guard' => [['--guard' => 'api'], ['editor' => [['posts.read'], [20]]]],
    'prefix guards' => [['--guard-prefix' => true], ['api:editor' => [['api:posts.read'], [20]], 'web:editor' => [['web:posts.update'], [10]]]],
    'explicit merge' => [['--merge-guards' => true], ['editor' => [['posts.read', 'posts.update'], [10, 20]]]],
]);

it('still rejects duplicate global roles in a team import with merge guards enabled', function () {
    DB::table('roles')->insert([
        ['id' => 1, 'name' => 'editor', 'guard_name' => 'web'],
        ['id' => 2, 'name' => 'editor', 'guard_name' => 'api'],
    ]);

    $this->artisan('pbac:migrate-from-spatie', ['--with-teams' => true, '--team-model' => Project::class, '--merge-guards' => true])
        ->expectsOutputToContain('Conflicting roles: editor')
        ->assertFailed();
});

it('migrates permissions, roles, grants, and assignments when --commit is set', function () {
    seedSpatieFixture();

    $this->artisan('pbac:migrate-from-spatie', ['--with-teams' => true, '--team-model' => Project::class, '--commit' => true])
        ->assertSuccessful();

    expect(DB::table('pbac_permissions')->count())->toBe(3)
        ->and(DB::table('pbac_roles')->count())->toBe(3)
        ->and(DB::table('pbac_role_has_permissions')->count())->toBe(4)
        ->and(DB::table('pbac_model_has_roles')->count())->toBe(2);

    expect(DB::table('pbac_roles')->where('name', 'editor')->where('context_type', Project::class)->value('id'))->toBe(2)
        ->and(DB::table('pbac_roles')->where('name', 'editor')->orderBy('id')->pluck('context_id', 'id')->all())->toBe([2 => '1', 3 => '2'])
        ->and(DB::table('pbac_roles')->where('name', 'admin')->whereNull('context_type')->value('id'))->toBe(1);
});

it('is idempotent — running --commit twice produces the same end state', function () {
    seedSpatieFixture();

    $this->artisan('pbac:migrate-from-spatie', ['--with-teams' => true, '--team-model' => Project::class, '--commit' => true])->assertSuccessful();
    $this->artisan('pbac:migrate-from-spatie', ['--with-teams' => true, '--team-model' => Project::class, '--commit' => true])->assertSuccessful();

    expect(DB::table('pbac_permissions')->count())->toBe(3)
        ->and(DB::table('pbac_roles')->count())->toBe(3)
        ->and(DB::table('pbac_role_has_permissions')->count())->toBe(4)
        ->and(DB::table('pbac_model_has_roles')->count())->toBe(2);
});

it('filters to a single guard when --guard is provided', function () {
    seedSpatieFixture();

    $this->artisan('pbac:migrate-from-spatie', ['--guard' => 'api', '--commit' => true])->assertSuccessful();

    expect(DB::table('pbac_permissions')->count())->toBe(1)
        ->and(DB::table('pbac_permissions')->where('name', 'billing.view')->exists())->toBeTrue();
});

it('namespaces ability names by guard when --guard-prefix is set', function () {
    seedSpatieFixture();

    $this->artisan('pbac:migrate-from-spatie', [
        '--guard-prefix' => true, '--with-teams' => true, '--team-model' => Project::class, '--commit' => true,
    ])->assertSuccessful();

    expect(DB::table('pbac_permissions')->where('name', 'web:posts.update')->exists())->toBeTrue()
        ->and(DB::table('pbac_permissions')->where('name', 'api:billing.view')->exists())->toBeTrue()
        ->and(DB::table('pbac_roles')->where('name', 'web:admin')->exists())->toBeTrue();
});

it('collapses direct user permissions into per-user roles when requested', function () {
    seedSpatieFixture();

    DB::table('model_has_permissions')->insert([
        ['permission_id' => 1, 'team_id' => 2, 'model_type' => 'App\\Models\\User', 'model_id' => 30],
        ['permission_id' => 1, 'team_id' => null, 'model_type' => 'App\\Models\\User', 'model_id' => 30],
    ]);

    $this->artisan('pbac:migrate-from-spatie', [
        '--with-teams' => true, '--team-model' => Project::class,
        '--collapse-direct-permissions' => true,
        '--commit' => true,
    ])->assertSuccessful();

    $userRole = DB::table('pbac_roles')->where('name', 'user:30:team:1')->first();

    expect($userRole)->not->toBeNull()
        ->and($userRole->context_type)->toBe(Project::class);

    expect(DB::table('pbac_roles')->where('name', 'user:30:team:2')->where('context_type', Project::class)->exists())->toBeTrue()
        ->and(DB::table('pbac_roles')->where('name', 'user:30')->whereNull('context_type')->exists())->toBeTrue();

    expect(DB::table('pbac_role_has_permissions')->where('role_id', $userRole->id)->count())->toBe(1)
        ->and(DB::table('pbac_model_has_roles')->where('role_id', $userRole->id)->count())->toBe(1);
});

it('refuses to run when source and target tables overlap', function () {
    seedSpatieFixture();

    config()->set('pbac.table_names.roles', 'roles');

    $this->artisan('pbac:migrate-from-spatie', ['--commit' => true])
        ->expectsOutputToContain('Source and target tables overlap')
        ->assertFailed();
});

it('refuses to run when a required source table is missing', function () {
    seedSpatieFixture();

    Schema::drop('model_has_roles');

    $this->artisan('pbac:migrate-from-spatie', ['--commit' => true])
        ->expectsOutputToContain('does not exist')
        ->assertFailed();
});

it('preserves independent permissions for same-named source roles in different teams', function () {
    seedSpatieFixture();
    DB::table('role_has_permissions')->where('role_id', 3)->update(['permission_id' => 2]);
    $this->artisan('pbac:migrate-from-spatie', ['--with-teams' => true, '--team-model' => Project::class, '--commit' => true])->assertSuccessful();

    expect(DB::table('pbac_roles')->where('name', 'editor')->orderBy('id')->pluck('context_id', 'id')->all())->toBe([2 => '1', 3 => '2'])
        ->and(DB::table('pbac_role_has_permissions as g')->join('pbac_permissions as p', 'p.id', '=', 'g.permission_id')
            ->whereIn('g.role_id', [2, 3])->orderBy('g.role_id')->pluck('p.name', 'g.role_id')->all())->toBe([2 => 'posts.update', 3 => 'posts.delete']);
});

it('requires a team model for a team import', function () {
    $this->artisan('pbac:migrate-from-spatie', ['--with-teams' => true])->expectsOutputToContain('--team-model')->assertFailed();
});

it('copies a global definition into each team that holds it, retaining its original id and reach', function (bool $teamless) {
    seedSpatieFixture();
    if (! $teamless) {
        DB::table('model_has_roles')->where('role_id', 1)->delete();
    }
    foreach ([7, 9] as $team) {
        DB::table('model_has_roles')->insert(['role_id' => 1, 'team_id' => $team, 'model_type' => 'user', 'model_id' => 99]);
    }

    $options = ['--with-teams' => true, '--team-model' => Project::class, '--commit' => true];
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();

    $entries = DB::table('pbac_roles')->where('name', 'admin')->where('context_type', Project::class)->orderBy('context_id')->get();
    expect($entries->pluck('context_id')->all())->toBe(['7', '9'])
        ->and(DB::table('pbac_roles')->where('id', 1)->whereNull('context_id')->exists())->toBeTrue()
        ->and(DB::table('pbac_model_has_roles')->where('role_id', 1)->pluck('model_id')->all())->toBe($teamless ? [10] : []);
    foreach ($entries as $entry) {
        expect(DB::table('pbac_model_has_roles')->where('role_id', $entry->id)->pluck('model_id')->all())->toBe([99])
            ->and(DB::table('pbac_role_has_permissions')->where('role_id', $entry->id)->orderBy('permission_id')->pluck('permission_id')->all())
            ->toBe(DB::table('pbac_role_has_permissions')->where('role_id', 1)->orderBy('permission_id')->pluck('permission_id')->all());
    }
})->with([true, false]);

it('uses the destination name collation when comparing a team role with a global copy', function () {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('This fixture uses SQLite NOCASE.');
    }
    $this->artisan('migrate:fresh')->run();
    $migrations = glob(__DIR__.'/../../database/migrations/*.php');
    (require array_shift($migrations))->up();
    Schema::table('pbac_roles', fn (Blueprint $table) => $table->string('name')->collation('NOCASE')->change());
    foreach ($migrations as $path) {
        (require $path)->up();
    }
    createSpatieFixtureTables();
    seedSpatieFixture();
    DB::table('roles')->where('id', 3)->update(['name' => 'ADMIN']);
    DB::table('model_has_roles')->insert(['role_id' => 1, 'model_type' => 'User', 'model_id' => 7, 'team_id' => 2]);
    $options = ['--with-teams' => true, '--team-model' => Project::class, '--commit' => true];

    $this->artisan('pbac:migrate-from-spatie', $options)->expectsOutputToContain('Conflicting roles: admin')->assertFailed();
    expect(DB::table('pbac_roles')->count())->toBe(0);
    DB::table('role_has_permissions')->insert(['role_id' => 3, 'permission_id' => 2]);
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();
    expect(DB::table('pbac_roles')->where('name', 'admin')->orderBy('id')->pluck('id')->all())->toBe([1, 3]);
});

it('reports generated role name collisions before importing source grants', function () {
    seedSpatieFixture();
    DB::table('model_has_permissions')->insert([
        ['model_type' => 'App\\Models\\Bot', 'model_id' => 30, 'permission_id' => 1, 'team_id' => 1],
        ['model_type' => 'App\\Models\\User', 'model_id' => 31, 'permission_id' => 1, 'team_id' => 1],
        ['model_type' => 'App\\Models\\User', 'model_id' => 32, 'permission_id' => 1, 'team_id' => 1],
    ]);
    DB::table('roles')->insert(['id' => 5, 'name' => 'user:31:team:1', 'team_id' => 1, 'guard_name' => 'web']);
    DB::table('pbac_roles')->insert(['id' => 10, 'name' => 'user:32:team:1', 'context_type' => Project::class, 'context_id' => '1']);
    DB::table('pbac_model_has_roles')->insert([
        'role_id' => 10, 'model_type' => 'App\\Models\\Another', 'model_id' => 32,
    ]);

    $status = Artisan::call('pbac:migrate-from-spatie', [
        '--with-teams' => true, '--team-model' => Project::class, '--collapse-direct-permissions' => true, '--commit' => true,
    ]);
    expect($status)->toBe(1)
        ->and(Artisan::output())->toContain('user:30:team:1', 'user:31:team:1', 'user:32:team:1')
        ->and(DB::table('pbac_roles')->count())->toBe(1)
        ->and(DB::table('pbac_permissions')->count())->toBe(0);
});

it('generates destination keys for imported permissions, team copies and collapsed roles', function (string $type, string $roleModel, string $permissionModel) {
    config(['pbac.keys.primary_key_type' => $type, 'pbac.models.role' => $roleModel, 'pbac.models.permission' => $permissionModel]);
    $this->restoreBaselineSchema();
    createSpatieFixtureTables($type);
    $makeId = fn () => $type === 'uuid' ? (string) Str::uuid7() : (string) Str::ulid();
    $role = $makeId();
    $permission = $makeId();
    DB::table('roles')->insert(['id' => $role, 'team_id' => null, 'name' => 'editor', 'guard_name' => 'web']);
    DB::table('permissions')->insert(['id' => $permission, 'name' => 'edit', 'guard_name' => 'web']);
    DB::table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
    $member = ['team_id' => 3, 'model_type' => 'App\\Models\\User', 'model_id' => 7];
    DB::table('model_has_roles')->insert(['role_id' => $role, ...$member]);
    DB::table('model_has_permissions')->insert(['permission_id' => $permission, ...$member]);

    $options = ['--with-teams' => true, '--team-model' => Project::class, '--collapse-direct-permissions' => true, '--commit' => true];
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();
    $ids = DB::table('pbac_roles')->pluck('id')->merge(DB::table('pbac_permissions')->pluck('id'));
    expect($ids)->toHaveCount(4)->toContain($role);
    foreach ($ids as $id) {
        expect($type === 'uuid' ? Str::isUuid($id) : Str::isUlid($id))->toBeTrue();
    }
    expect(DB::table('pbac_model_has_roles')->join('pbac_roles', 'pbac_roles.id', '=', 'role_id')->where('context_id', '3')->count())->toBe(2);
})->with([
    ['uuid', UuidRole::class, UuidPermission::class],
    ['ulid', UlidRole::class, UlidPermission::class],
]);

it('aligns the PostgreSQL role allocator only when a team import commits successfully', function () {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL sequence semantics.');
    }
    seedSpatieFixture();
    DB::table('roles')->insert(['id' => 9000, 'team_id' => 7, 'name' => 'high', 'guard_name' => 'web']);
    $sequence = DB::scalar("SELECT pg_get_serial_sequence('pbac_roles', 'id')");
    $state = fn () => DB::scalar('SELECT pg_sequence_last_value(?::regclass)', [$sequence]);
    $before = $state();
    $options = ['--with-teams' => true, '--team-model' => Project::class, '--collapse-direct-permissions' => true];
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();
    expect($state())->toBe($before);

    DB::table('model_has_roles')->insert(['role_id' => 9000, 'team_id' => 6, 'model_type' => 'user', 'model_id' => 1]);
    $this->artisan('pbac:migrate-from-spatie', [...$options, '--commit' => true])->assertFailed();
    expect($state())->toBe($before);
    DB::table('model_has_roles')->where('role_id', 9000)->delete();
    $this->artisan('pbac:migrate-from-spatie', [...$options, '--commit' => true])->assertSuccessful();
    $max = DB::table('pbac_roles')->max('id');
    expect(DB::table('pbac_roles')->insertGetId(['name' => 'next']))->toBeGreaterThan($max);
});

it('matches a global team membership to an existing team definition only for identical grants', function () {
    seedSpatieFixture();
    DB::table('roles')->insert(['id' => 6, 'name' => 'admin', 'team_id' => 7, 'guard_name' => 'web']);
    DB::table('model_has_roles')->insert(['role_id' => 1, 'team_id' => 7, 'model_type' => 'user', 'model_id' => 99]);
    $options = ['--with-teams' => true, '--team-model' => Project::class, '--commit' => true];
    $this->artisan('pbac:migrate-from-spatie', $options)->expectsOutputToContain('Conflicting roles: admin')->assertFailed();
    expect(DB::table('pbac_roles')->count())->toBe(0);
    DB::table('role_has_permissions')->insert([
        ['role_id' => 6, 'permission_id' => 1],
        ['role_id' => 6, 'permission_id' => 2],
    ]);
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();
    expect(DB::table('pbac_model_has_roles')->where('model_id', 99)->pluck('role_id')->all())->toBe([6]);
});

it('imports an unrestricted assignment alongside a restricted one for the same role', function () {
    seedSpatieFixture();
    $options = ['--commit' => true, '--with-teams' => true, '--team-model' => Project::class];
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();
    $assignments = DB::table('pbac_model_has_roles')->where('role_id', 2);
    $limiter = DB::table('pbac_roles')->insertGetId(['name' => 'lead', 'context_type' => 'App\\Models\\User', 'context_id' => '20']);
    $assignments->update(['only_for_role_id' => $limiter]);

    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();
    expect((clone $assignments)->whereNull('only_for_role_id')->count())->toBe(1)
        ->and((clone $assignments)->where('only_for_role_id', $limiter)->count())->toBe(1);
});

it('refuses to regrant an unconditional Spatie permission over an existing conditional grant', function () {
    seedSpatieFixture();
    $options = ['--with-teams' => true, '--team-model' => Project::class, '--commit' => true];
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();
    DB::table('pbac_role_has_permissions')->where('role_id', 2)->update(['condition' => 'owns-record']);

    $this->artisan('pbac:migrate-from-spatie', $options)->assertFailed();
    expect(DB::table('pbac_role_has_permissions')->where('role_id', 2)->value('condition'))->toBe('owns-record');
});

it('reports all conflicting existing grants on ordinary team and global definitions before importing', function () {
    seedSpatieFixture();
    DB::table('pbac_roles')->insert([
        ['id' => 1, 'name' => 'admin', 'context_type' => null, 'context_id' => null],
        ['id' => 2, 'name' => 'editor', 'context_type' => Project::class, 'context_id' => '1'],
    ]);
    $extra = DB::table('pbac_permissions')->insertGetId(['name' => 'extra']);
    DB::table('pbac_role_has_permissions')->insert([
        ['role_id' => 1, 'permission_id' => $extra, 'target_type' => null, 'target_id' => null],
        ['role_id' => 2, 'permission_id' => $extra, 'target_type' => 'record', 'target_id' => 4],
    ]);
    $options = ['--commit' => true, '--with-teams' => true, '--team-model' => Project::class];
    expect(Artisan::call('pbac:migrate-from-spatie', $options))->toBe(1)
        ->and(Artisan::output())->toContain('admin', 'editor')
        ->and(DB::table('pbac_permissions')->count())->toBe(1)
        ->and(DB::table('pbac_model_has_roles')->count())->toBe(0);
});

it('lists every team whose global copy conflicts, including numeric-looking permission names', function () {
    seedSpatieFixture();
    DB::table('permissions')->where('id', 1)->update(['name' => '1']);
    DB::table('permissions')->where('id', 2)->update(['name' => '01']);
    DB::table('roles')->whereIn('id', [2, 3])->update(['name' => 'admin']);
    foreach ([1, 2] as $team) {
        DB::table('model_has_roles')->insert(['role_id' => 1, 'team_id' => $team, 'model_type' => 'User', 'model_id' => 10]);
    }
    $options = ['--commit' => true, '--with-teams' => true, '--team-model' => Project::class];
    $this->artisan('pbac:migrate-from-spatie', $options)->expectsOutputToContain('admin (team 1), admin (team 2)')->assertFailed();
    expect(DB::table('pbac_roles')->count())->toBe(0);
});

it('preserves the exact source morph type when checking synthetic role ownership', function () {
    seedSpatieFixture();
    DB::table('model_has_permissions')->insert([
        'permission_id' => 1, 'team_id' => 1, 'model_type' => 'app\\models\\user', 'model_id' => 30,
    ]);
    $options = ['--commit' => true, '--with-teams' => true, '--team-model' => Project::class, '--collapse-direct-permissions' => true];
    $this->artisan('pbac:migrate-from-spatie', $options)->expectsOutputToContain('user:30:team:1')->assertFailed();
    expect(DB::table('pbac_roles')->count())->toBe(0);
});

it('rejects team role definitions before a flat import', function () {
    seedSpatieFixture();
    DB::table('model_has_roles')->whereNotNull('team_id')->delete();
    DB::table('role_has_permissions')->insert(['role_id' => 3, 'permission_id' => 2]);

    $this->artisan('pbac:migrate-from-spatie', ['--commit' => true])
        ->expectsOutputToContain('--with-teams --team-model')
        ->assertFailed();

    expect(DB::table('pbac_roles')->count())->toBe(0)
        ->and(DB::table('pbac_permissions')->count())->toBe(0)
        ->and(DB::table('pbac_role_has_permissions')->count())->toBe(0)
        ->and(DB::table('pbac_model_has_roles')->count())->toBe(0);
});

it('uses the configured team column for every selected kind of scoped row', function (string $table, array $row) {
    config(['permission.column_names.team_foreign_key' => 'organisation_id']);
    foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $source) {
        Schema::table($source, fn (Blueprint $table) => $table->renameColumn('team_id', 'organisation_id'));
    }
    DB::table('roles')->insert(['id' => 1, 'name' => 'global', 'guard_name' => 'web']);
    DB::table('permissions')->insert(['id' => 1, 'name' => 'posts.update', 'guard_name' => 'web']);
    DB::table($table)->insert(['organisation_id' => 7, ...$row]);

    $options = ['--collapse-direct-permissions' => true];
    $this->artisan('pbac:migrate-from-spatie', $options)
        ->expectsOutputToContain("Team-scoped rows in [{$table}]")->assertFailed();
    $this->artisan('pbac:migrate-from-spatie', ['--commit' => true, ...$options])
        ->expectsOutputToContain('--with-teams --team-model')->assertFailed();

    expect(DB::table('pbac_roles')->count())->toBe(0)
        ->and(DB::table('pbac_permissions')->count())->toBe(0)
        ->and(DB::table('pbac_role_has_permissions')->count())->toBe(0)
        ->and(DB::table('pbac_model_has_roles')->count())->toBe(0);

    $this->artisan('pbac:migrate-from-spatie', [
        '--commit' => true, '--with-teams' => true, '--team-model' => Project::class, ...$options,
    ])->assertSuccessful();

    expect(DB::table('pbac_roles')->where('context_type', Project::class)->pluck('context_id')->all())->toBe(['7'])
        ->and(DB::table('pbac_model_has_roles')->count())->toBe($table === 'roles' ? 0 : 1);
})->with([
    'role definitions' => ['roles', ['id' => 2, 'name' => 'editor', 'guard_name' => 'web']],
    'role memberships' => ['model_has_roles', ['role_id' => 1, 'model_type' => 'User', 'model_id' => 20]],
    'direct grants' => ['model_has_permissions', ['permission_id' => 1, 'model_type' => 'User', 'model_id' => 20]],
]);

it('rejects a mistyped explicit team column before importing', function (bool $withTeams) {
    seedSpatieFixture();
    $this->artisan('pbac:migrate-from-spatie', [
        '--team-column' => 'teams_id', '--with-teams' => $withTeams, '--team-model' => Project::class, '--commit' => true,
    ])->expectsOutputToContain('Team column [teams_id] does not exist on source table [roles]')->assertFailed();

    expect(DB::table('pbac_roles')->count())->toBe(0)
        ->and(DB::table('pbac_permissions')->count())->toBe(0)
        ->and(DB::table('pbac_role_has_permissions')->count())->toBe(0)
        ->and(DB::table('pbac_model_has_roles')->count())->toBe(0);
})->with(['flat import' => false, 'team import' => true]);

it('requires the actual team key when the resolved column points to an ordinary source column', function (?string $configuredColumn, array $options) {
    seedSpatieFixture();
    config(['permission.column_names.team_foreign_key' => $configuredColumn]);
    DB::table('model_has_roles')->insert(['role_id' => 1, 'team_id' => 7, 'model_type' => 'User', 'model_id' => 21]);
    foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $source) {
        Schema::table($source, fn (Blueprint $table) => $table->renameColumn('team_id', 'organisation_id'));
        Schema::table($source, fn (Blueprint $table) => $table->unsignedBigInteger($configuredColumn ?? 'team_id')->nullable());
    }

    $options = ['--collapse-direct-permissions' => true, '--commit' => true, ...$options];
    expect(Artisan::call('pbac:migrate-from-spatie', $options))->toBe(1)
        ->and(Artisan::output())->toMatch('/Unresolved team column on source table \[roles\]\. Key \[[^\]\r\n]+\] includes \[organisation_id\]\. Pass the source team column with --team-column\./')
        ->and(DB::table('pbac_roles')->count())->toBe(0)
        ->and(DB::table('pbac_permissions')->count())->toBe(0)
        ->and(DB::table('pbac_role_has_permissions')->count())->toBe(0)
        ->and(DB::table('pbac_model_has_roles')->count())->toBe(0);

    $this->artisan('pbac:migrate-from-spatie', [
        ...$options, '--team-column' => 'organisation_id', '--with-teams' => true, '--team-model' => Project::class,
    ])->assertSuccessful();

    expect(DB::table('pbac_roles')->where('context_type', Project::class)->orderBy('name')->orderBy('context_id')->pluck('context_id')->all())
        ->toBe(['7', '1', '2', '1'])
        ->and(DB::table('pbac_model_has_roles')->orderBy('model_id')->pluck('model_id')->all())->toBe([10, 20, 21, 30]);
})->with([
    'missing config' => [null, []],
    'stale config' => ['workspace_id', []],
    'wrong explicit column' => [null, ['--team-column' => 'team_id', '--with-teams' => true, '--team-model' => Project::class]],
]);

it('checks the composite primary key of each Spatie pivot for an unresolved team key', function (string $source, string $foreignKey) {
    Schema::drop($source);
    Schema::create($source, function (Blueprint $table) use ($foreignKey) {
        $table->unsignedBigInteger($foreignKey);
        $table->unsignedBigInteger('organisation_id');
        $table->string('model_type');
        $table->unsignedBigInteger('model_id');
        $table->primary(['organisation_id', $foreignKey, 'model_id', 'model_type']);
    });
    DB::table('permissions')->insert(['id' => 1, 'name' => 'posts.update', 'guard_name' => 'web']);

    expect(Artisan::call('pbac:migrate-from-spatie', ['--commit' => true]))->toBe(1)
        ->and(Artisan::output())->toMatch("/Unresolved team column on source table \[{$source}\]\. Key \[[^\]\r\n]+\] includes \[organisation_id\]\. Pass the source team column with --team-column\./")
        ->and(DB::table('pbac_permissions')->count())->toBe(0);
})->with([
    'role memberships' => ['model_has_roles', 'role_id'],
    'direct grants' => ['model_has_permissions', 'permission_id'],
]);

it('rejects team memberships of global roles during a flat import', function () {
    DB::table('roles')->insert(['id' => 1, 'name' => 'editor', 'guard_name' => 'web']);
    DB::table('permissions')->insert(['id' => 1, 'name' => 'posts.update', 'guard_name' => 'web']);
    DB::table('role_has_permissions')->insert(['role_id' => 1, 'permission_id' => 1]);
    DB::table('model_has_roles')->insert(['role_id' => 1, 'team_id' => 7, 'model_type' => 'User', 'model_id' => 20]);

    $this->artisan('pbac:migrate-from-spatie', ['--commit' => true])
        ->expectsOutputToContain('--with-teams --team-model')
        ->assertFailed();

    expect(DB::table('pbac_roles')->count())->toBe(0)
        ->and(DB::table('pbac_permissions')->count())->toBe(0)
        ->and(DB::table('pbac_role_has_permissions')->count())->toBe(0)
        ->and(DB::table('pbac_model_has_roles')->count())->toBe(0);
});

it('rejects selected team direct grants during a flat import', function () {
    DB::table('permissions')->insert(['id' => 1, 'name' => 'posts.update', 'guard_name' => 'web']);
    DB::table('model_has_permissions')->insert(['permission_id' => 1, 'team_id' => 7, 'model_type' => 'User', 'model_id' => 20]);

    $this->artisan('pbac:migrate-from-spatie')->assertSuccessful();
    $this->artisan('pbac:migrate-from-spatie', ['--guard' => 'api', '--collapse-direct-permissions' => true])->assertSuccessful();
    $this->artisan('pbac:migrate-from-spatie', ['--commit' => true, '--collapse-direct-permissions' => true])
        ->expectsOutputToContain('--with-teams --team-model')
        ->assertFailed();

    expect(DB::table('pbac_roles')->count())->toBe(0)
        ->and(DB::table('pbac_permissions')->count())->toBe(0)
        ->and(DB::table('pbac_role_has_permissions')->count())->toBe(0)
        ->and(DB::table('pbac_model_has_roles')->count())->toBe(0);
});

it('preserves unscoped roles and grants in a guard-filtered flat import', function () {
    seedSpatieFixture();
    DB::table('model_has_roles')->insert(['role_id' => 1, 'team_id' => 7, 'model_type' => 'User', 'model_id' => 10]);
    DB::table('roles')->insert(['id' => 4, 'name' => 'reader', 'guard_name' => 'api']);
    DB::table('role_has_permissions')->insert(['role_id' => 4, 'permission_id' => 3]);
    DB::table('model_has_roles')->insert(['role_id' => 4, 'model_type' => 'User', 'model_id' => 40]);
    DB::table('model_has_permissions')->insert(['permission_id' => 3, 'model_type' => 'User', 'model_id' => 50]);

    $options = ['--guard' => 'api', '--collapse-direct-permissions' => true, '--commit' => true];
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();

    expect(DB::table('pbac_roles')->whereNull('context_id')->orderBy('name')->pluck('name')->all())->toBe(['reader', 'user:50'])
        ->and(DB::table('pbac_permissions')->pluck('name')->all())->toBe(['billing.view'])
        ->and(DB::table('pbac_role_has_permissions')->count())->toBe(2)
        ->and(DB::table('pbac_model_has_roles')->orderBy('model_id')->pluck('model_id')->all())->toBe([40, 50]);

    $reader = DB::table('pbac_roles')->where('name', 'reader')->value('id');
    $extra = DB::table('pbac_permissions')->insertGetId(['name' => 'extra']);
    DB::table('pbac_role_has_permissions')->insert(['role_id' => $reader, 'permission_id' => $extra]);
    $this->artisan('pbac:migrate-from-spatie', $options)->expectsOutputToContain('Conflicting roles: reader')->assertFailed();
});

it('imports a teamless Spatie schema with configured pivot and morph keys', function () {
    config([
        'permission.column_names.role_pivot_key' => 'legacy_role',
        'permission.column_names.permission_pivot_key' => 'legacy_grant',
        'permission.column_names.model_morph_key' => 'holder_key',
    ]);
    foreach ([
        'roles' => 'roles_team_id_name_guard_name_unique',
        'model_has_roles' => 'spatie_model_roles_unique',
        'model_has_permissions' => 'spatie_model_permissions_unique',
    ] as $source => $unique) {
        Schema::table($source, function (Blueprint $table) use ($unique) {
            $table->dropUnique($unique);
            $table->dropIndex(['team_id']);
            $table->dropColumn('team_id');
        });
    }
    Schema::table('roles', fn (Blueprint $table) => $table->unique(['name', 'guard_name']));
    Schema::table('role_has_permissions', function (Blueprint $table) {
        $table->renameColumn('role_id', 'legacy_role');
        $table->renameColumn('permission_id', 'legacy_grant');
    });
    foreach (['model_has_roles' => 'role', 'model_has_permissions' => 'grant'] as $source => $key) {
        Schema::table($source, function (Blueprint $table) use ($key) {
            $table->renameColumn($key === 'role' ? 'role_id' : 'permission_id', 'legacy_'.$key);
            $table->renameColumn('model_id', 'holder_key');
            $table->unique(['legacy_'.$key, 'holder_key', 'model_type']);
            $table->timestamps();
        });
    }
    DB::table('roles')->insert(['id' => 1, 'name' => 'editor', 'guard_name' => 'web']);
    DB::table('permissions')->insert(['id' => 1, 'name' => 'posts.update', 'guard_name' => 'web']);
    DB::table('role_has_permissions')->insert(['legacy_role' => 1, 'legacy_grant' => 1]);
    DB::table('model_has_roles')->insert(['legacy_role' => 1, 'model_type' => 'User', 'holder_key' => 20]);
    DB::table('model_has_permissions')->insert(['legacy_grant' => 1, 'model_type' => 'User', 'holder_key' => 30]);

    $this->artisan('pbac:migrate-from-spatie', ['--collapse-direct-permissions' => true, '--commit' => true])->assertSuccessful();

    expect(DB::table('pbac_roles')->whereNull('context_id')->orderBy('name')->pluck('name')->all())->toBe(['editor', 'user:30'])
        ->and(DB::table('pbac_model_has_roles')->orderBy('model_id')->pluck('model_id')->all())->toBe([20, 30])
        ->and(DB::table('pbac_role_has_permissions')->count())->toBe(2);
});

it('resolves case-insensitive foreign keys to their source role and permission IDs', function (string $type, string $roleModel, string $permissionModel) {
    if (! in_array(DB::getDriverName(), ['mysql', 'sqlite', 'mariadb'], true)) {
        $this->markTestSkipped('Exercises a case-insensitive Spatie source schema.');
    }
    config(['pbac.keys.primary_key_type' => $type, 'pbac.models.role' => $roleModel, 'pbac.models.permission' => $permissionModel]);
    $this->restoreBaselineSchema();
    createSpatieFixtureTables($type, DB::getDriverName() === 'sqlite' ? 'NOCASE' : null);
    $ids = $type === 'uuid'
        ? ['aaaa0000-0000-4000-8000-000000000001', 'aaaa0000-0000-4000-8000-000000000002', 'aaaa0000-0000-4000-8000-000000000003', 'aaaa0000-0000-4000-8000-000000000004']
        : ['01arz3ndektsv4rrffq69g5fav', '01arz3ndektsv4rrffq69g5faw', '01arz3ndektsv4rrffq69g5fax', '01arz3ndektsv4rrffq69g5fay'];
    [$editor, $first, $duplicate, $ability] = $ids;
    DB::table('permissions')->insert(['id' => $ability, 'name' => 'edit', 'guard_name' => 'web']);
    foreach ([[$editor, null, 'editor'], [$first, 1, 'reader'], [$duplicate, 2, 'reader']] as [$id, $team, $name]) {
        DB::table('roles')->insert(['id' => $id, 'team_id' => $team, 'name' => $name, 'guard_name' => 'web']);
        DB::table('role_has_permissions')->insert(['role_id' => strtoupper($id), 'permission_id' => $id === $first ? $ability : strtoupper($ability)]);
        DB::table('model_has_roles')->insert(['role_id' => strtoupper($id), 'team_id' => $team ?? 3, 'model_type' => 'User', 'model_id' => 7]);
    }
    $options = ['--with-teams' => true, '--team-model' => Project::class, '--commit' => true];
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();
    $this->artisan('pbac:migrate-from-spatie', $options)->assertSuccessful();
    $copy = DB::table('pbac_roles')->where('name', 'editor')->whereNotNull('context_type')->sole();
    expect(DB::table('pbac_model_has_roles')->join('pbac_roles', 'pbac_roles.id', '=', 'role_id')->orderBy('context_id')->pluck('role_id')->all())->toBe([$first, $duplicate, $copy->id])
        ->and(DB::table('pbac_role_has_permissions')->pluck('role_id')->all())->toEqualCanonicalizing([$editor, $first, $duplicate, $copy->id]);
})->with([
    ['uuid', UuidRole::class, UuidPermission::class],
    ['ulid', UlidRole::class, UlidPermission::class],
]);
