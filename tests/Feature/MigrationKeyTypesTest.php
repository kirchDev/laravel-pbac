<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\StringKeyProject;
use KirchDev\Pbac\Tests\Fixtures\StringKeyTeam;
use KirchDev\Pbac\Tests\Fixtures\StringKeyUser;
use KirchDev\Pbac\Tests\Fixtures\Team;
use KirchDev\Pbac\Tests\Fixtures\UlidPermission;
use KirchDev\Pbac\Tests\Fixtures\UlidRole;
use KirchDev\Pbac\Tests\Fixtures\User;
use KirchDev\Pbac\Tests\Fixtures\UuidPermission;
use KirchDev\Pbac\Tests\Fixtures\UuidRole;

// The last row gives every column its own type, so a migration reading the wrong setting fails.
dataset('key types', [
    'integer keys' => ['id', 'id', 'id'],
    'UUID keys' => ['uuid', 'uuid', 'uuid'],
    'ULID keys' => ['ulid', 'ulid', 'ulid'],
    'mixed keys' => ['id', 'uuid', 'ulid'],
]);

function configureKeyTypes(string $primary, string $model, string $target): void
{
    config([
        'pbac.keys.primary_key_type' => $primary,
        'pbac.keys.model_morph_key_type' => $model,
        'pbac.keys.target_morph_key_type' => $target,
        'pbac.models.role' => ['id' => Role::class, 'uuid' => UuidRole::class, 'ulid' => UlidRole::class][$primary],
        'pbac.models.permission' => ['id' => Permission::class, 'uuid' => UuidPermission::class, 'ulid' => UlidPermission::class][$primary],
    ]);
}

/**
 * A fixed key that sorts by its number. Integers start at 100 to stay clear of PostgreSQL's
 * sequences, which explicit ids do not advance.
 */
function keyOfType(string $type, int $number): int|string
{
    return match ($type) {
        'uuid' => sprintf('0190a000-0000-7000-8000-%012d', $number),
        'ulid' => sprintf('01ARZ3NDEKTSV4RRFFQ%07d', $number),
        default => 100 + $number,
    };
}

/**
 * Create the host tables with keys of the given types. The suite's own fixture tables only
 * have integer keys.
 */
function createHostTables(string $modelType, string $targetType): void
{
    foreach (['users' => $modelType, 'teams' => $modelType, 'projects' => $targetType] as $name => $type) {
        Schema::create($name, function (Blueprint $table) use ($type) {
            match ($type) {
                'uuid' => $table->uuid('id')->primary(),
                'ulid' => $table->ulid('id')->primary(),
                default => $table->id(),
            };
        });
    }
}

/**
 * @template TModel of Model
 *
 * @param  class-string<TModel>  $class
 * @return TModel
 */
function createWithKey(string $class, string $type, int $number): Model
{
    $model = new $class;
    $model->forceFill(['id' => keyOfType($type, $number)])->save();

    return $model;
}

/**
 * Create the shipped 0.7 schema with the requested organisation configuration.
 */
function installSchemaFrom07(string $organisationKeyType = 'id', bool $organisations = true): void
{
    config([
        'pbac.organisation.enabled' => $organisations,
        'pbac.keys.organisation_key_type' => $organisationKeyType,
    ]);
    foreach (glob(__DIR__.'/../Fixtures/migrations-0.7/*.php') as $path) {
        (require $path)->up();
    }
}

/**
 * Run every migration added since 0.7, with the model set as the upgrade guide asks.
 */
function upgradeFrom07(): void
{
    $conversion = require __DIR__.'/../../database/organisation-upgrade/0001_01_01_000011_convert_organisation_roles_to_contexts.php';
    $conversion->legacyContextModel = Project::class;
    $conversion->up();

    foreach (glob(__DIR__.'/../../database/migrations/*.php') as $path) {
        if (is_file(__DIR__.'/../Fixtures/migrations-0.7/'.basename($path))) {
            continue;
        }
        (require $path)->up();
    }
}

function expectKeysToAuthorize(string $modelType, string $targetType): void
{
    createHostTables($modelType, $targetType);
    [$users, $teams] = $modelType === 'id' ? [User::class, Team::class] : [StringKeyUser::class, StringKeyTeam::class];
    $projects = $targetType === 'id' ? Project::class : StringKeyProject::class;
    $user = createWithKey($users, $modelType, 51);
    $team = createWithKey($teams, $modelType, 52);
    $project = createWithKey($projects, $targetType, 53);
    $otherProject = createWithKey($projects, $targetType, 54);

    $roles = config('pbac.models.role');
    $member = $roles::findOrCreate('key-member', $teams);
    $lead = $roles::findOrCreate('key-lead', $teams);
    $viewer = $roles::findOrCreate('key-viewer', $projects)->givePermissionTo('key.view', $project);
    $auditor = $roles::findOrCreate('key-auditor', $projects)->givePermissionTo('key.audit');
    $support = $roles::findOrCreate('key-support')->givePermissionTo('key.support');

    $user->assignRole($support, global: true)->assignRole($member, context: $team);
    $team->assignRole($viewer, context: $project)->assignRole($auditor, context: $project, onlyForRole: $lead);

    expect($user->can('key.support'))->toBeTrue()
        ->and($user->can('key.view', $project))->toBeFalse();
    Pbac::setContext($project);
    expect($user->can('key.view', $project))->toBeTrue()
        ->and($user->can('key.view', $otherProject))->toBeFalse()
        ->and($user->can('key.audit'))->toBeFalse();
    $user->assignRole($lead, context: $team);
    expect($user->can('key.audit'))->toBeTrue();
    Pbac::setContext($otherProject);
    expect($user->can('key.view', $project))->toBeFalse();
}

beforeEach(function () {
    $this->artisan('migrate:fresh')->run();
    // On in Laravel's default SQLite config, and the merge relies on the cascades.
    Schema::enableForeignKeyConstraints();
});

it('migrates a fresh database', function (string $primary, string $model, string $target) {
    configureKeyTypes($primary, $model, $target);
    $this->migratePackageMigrations();

    expectKeysToAuthorize($model, $target);
})->with('key types');

it('upgrades a 0.7 database', function (string $primary, string $model, string $target) {
    configureKeyTypes($primary, $model, $target);
    installSchemaFrom07($model);

    [$kept, $merged, $global, $permission] = array_map(fn (int $number) => keyOfType($primary, $number), [1, 2, 3, 4]);
    $user = keyOfType($model, 5);
    $record = keyOfType($target, 6);
    $organisations = [keyOfType($model, 7), keyOfType($model, 8)];
    DB::table('permissions')->insert(['id' => $permission, 'name' => 'posts.update']);
    foreach ([[$kept, $organisations[0]], [$merged, $organisations[1]], [$global, null]] as [$role, $organisation]) {
        DB::table('roles')->insert(['id' => $role, 'name' => 'editor', 'organisation_id' => $organisation]);
        DB::table('model_has_roles')->insert(['role_id' => $role, 'model_type' => User::class, 'model_id' => $user]);
        DB::table('role_has_permissions')->insert([
            'role_id' => $role, 'permission_id' => $permission, 'target_type' => Project::class, 'target_id' => $record,
        ]);
    }

    upgradeFrom07();

    $assignments = DB::table('model_has_roles')->where(['model_type' => User::class, 'model_id' => $user]);
    expect(DB::table('roles')->orderBy('id')->pluck('context_type', 'id')->all())->toBe([$kept => Project::class, $global => null])
        ->and((clone $assignments)->where(['role_id' => $kept, 'context_type' => Project::class])->orderBy('context_id')->pluck('context_id')->all())
        ->toBe(array_map(strval(...), $organisations))
        ->and((clone $assignments)->where('role_id', $global)->whereNull('context_type')->whereNull('context_id')->count())->toBe(1)
        ->and($assignments->count())->toBe(3)
        ->and(DB::table('role_has_permissions')->where(['permission_id' => $permission, 'target_id' => $record])->orderBy('role_id')->pluck('role_id')->all())
        ->toBe([$kept, $global])
        ->and(Schema::hasColumn('roles', 'organisation_id'))->toBeFalse();
    expectKeysToAuthorize($model, $target);
})->with('key types');

/**
 * Two organisations, each with a role of its own. The first role may update, the second holds
 * the given permission.
 */
function seedOrganisationRoles(string $first, string $second, int $secondPermission): void
{
    installSchemaFrom07();
    DB::table('permissions')->insert([['id' => 1, 'name' => 'posts.update'], ['id' => 2, 'name' => 'posts.delete']]);
    DB::table('roles')->insert([
        ['id' => 4, 'name' => $first, 'organisation_id' => 1],
        ['id' => 5, 'name' => $second, 'organisation_id' => 2],
    ]);
    DB::table('model_has_roles')->insert([
        ['role_id' => 4, 'model_type' => User::class, 'model_id' => 10],
        ['role_id' => 5, 'model_type' => User::class, 'model_id' => 20],
    ]);
    DB::table('role_has_permissions')->insert([
        ['role_id' => 4, 'permission_id' => 1],
        ['role_id' => 5, 'permission_id' => $secondPermission],
    ]);
}

function databaseIgnoresCase(): bool
{
    return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
}

it('requires SQLite 3.35 only when removing an organisation column', function (bool $organisations, bool $convert) {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('Exercises the SQLite version requirement.');
    }

    if (version_compare(DB::connection()->getServerVersion(), '3.35', '>=')) {
        DB::connection()->setPdo(new class('sqlite::memory:') extends PDO
        {
            public function getAttribute(int $attribute): mixed
            {
                return $attribute === PDO::ATTR_SERVER_VERSION ? '3.34.1' : parent::getAttribute($attribute);
            }
        });
    }
    Schema::enableForeignKeyConstraints();
    installSchemaFrom07(organisations: $organisations);
    $role = DB::table('roles')->insertGetId(['name' => 'editor'] + ($organisations && $convert ? ['organisation_id' => 42] : []));
    DB::table('model_has_roles')->insert(['role_id' => $role, 'model_type' => User::class, 'model_id' => 10]);

    if ($convert) {
        $migration = require __DIR__.'/../../database/organisation-upgrade/0001_01_01_000011_convert_organisation_roles_to_contexts.php';
        $migration->legacyContextModel = Project::class;
    } else {
        $migration = require __DIR__.'/../../database/migrations/0001_01_01_000005_scope_role_assignments_to_contexts.php';
    }
    if ($organisations) {
        $before = pbacDatabaseSnapshot();
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Upgrade SQLite to 3.35');
        expect(pbacDatabaseSnapshot())->toBe($before);
    } else {
        $migration->up();
        expect(DB::table('model_has_roles')->where('role_id', $role)->count())->toBe(1)
            ->and(Schema::hasColumn('roles', 'context_type'))->toBe(! $convert);
    }
})->with(['legacy column' => true, 'without organisations' => false])->with(['optional conversion' => true, 'normal migration' => false]);

it('uses the writer for organisation migration schema checks and data reads', function () {
    seedOrganisationRoles('editor', 'editor', 1);
    $connection = DB::connection();
    $replica = DB::build(['name' => 'replica'] + $connection->getConfig());
    $replica->statement('CREATE TEMPORARY TABLE roles (id INTEGER, name VARCHAR(100), organisation_id INTEGER)');
    expect($replica->table('roles')->count())->toBe(0)
        ->and($connection->table('roles')->count())->toBe(2);

    $original = $connection->getRawReadPdo();
    $replicaReads = 0;
    $connection->setReadPdo(function () use ($replica, &$replicaReads) {
        $replicaReads++;

        return $replica->getPdo();
    });
    try {
        $normal = require __DIR__.'/../../database/migrations/0001_01_01_000005_scope_role_assignments_to_contexts.php';
        expect(fn () => $normal->up())->toThrow(RuntimeException::class, 'pbac-organisation-upgrade');
        $conversion = require __DIR__.'/../../database/organisation-upgrade/0001_01_01_000011_convert_organisation_roles_to_contexts.php';
        $conversion->legacyContextModel = Project::class;
        $conversion->up();
        $normal->up();
    } finally {
        $connection->setReadPdo($original);
    }
    expect($replicaReads)->toBe(0)
        ->and(DB::table('model_has_roles')->where('role_id', 4)->orderBy('context_id')->pluck('context_id')->all())->toBe(['1', '2'])
        ->and(DB::table('role_has_permissions')->where('role_id', 4)->value('permission_id'))->toBe(1);
});

it('merges organisation roles whose names the database treats as equal', function () {
    seedOrganisationRoles('Editor', 'editor', 1);

    upgradeFrom07();

    $second = databaseIgnoresCase() ? 4 : 5;
    expect(DB::table('roles')->orderBy('id')->pluck('name', 'id')->all())
        ->toBe(databaseIgnoresCase() ? [4 => 'Editor'] : [4 => 'Editor', 5 => 'editor'])
        ->and(DB::table('roles')->where('context_type', '!=', Project::class)->orWhereNull('context_type')->exists())->toBeFalse()
        ->and(DB::table('model_has_roles')->orderBy('model_id')->get(['role_id', 'model_id', 'context_type', 'context_id'])->map(fn (object $row) => (array) $row)->all())
        ->toBe([
            ['role_id' => 4, 'model_id' => 10, 'context_type' => Project::class, 'context_id' => '1'],
            ['role_id' => $second, 'model_id' => 20, 'context_type' => Project::class, 'context_id' => '2'],
        ])
        ->and(DB::table('role_has_permissions')->orderBy('role_id')->pluck('permission_id', 'role_id')->all())
        ->toBe(databaseIgnoresCase() ? [4 => 1] : [4 => 1, 5 => 1]);
});

it('changes nothing when organisation roles the database treats as equal hold different permissions', function (string $first, string $second) {
    seedOrganisationRoles($first, $second, 2);
    $before = pbacDatabaseSnapshot();

    if ($first !== $second && ! databaseIgnoresCase()) {
        upgradeFrom07();
        expect(DB::table('roles')->orderBy('id')->pluck('name', 'id')->all())->toBe([4 => $first, 5 => $second])
            ->and(DB::table('role_has_permissions')->orderBy('role_id')->pluck('permission_id', 'role_id')->all())->toBe([4 => 1, 5 => 2]);

        return;
    }

    expect(fn () => upgradeFrom07())->toThrow(RuntimeException::class, 'Conflicting roles: '.$first);
    expect(pbacDatabaseSnapshot())->toBe($before)
        ->and(Schema::hasColumn('roles', 'organisation_id'))->toBeTrue();
})->with([
    'same spelling' => ['editor', 'editor'],
    'different case' => ['Editor', 'editor'],
]);
