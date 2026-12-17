<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use KirchDev\Pbac\PbacServiceProvider;
use KirchDev\Pbac\Tests\Fixtures\Project;

function packageMigrationPath(): string
{
    $path = __DIR__.'/../../database/migrations';

    return realpath($path) ?: $path;
}

/**
 * The package's source migrations, in the order their filenames prescribe.
 *
 * @return list<string>
 */
function packageMigrationSources(): array
{
    $sources = glob(packageMigrationPath().'/*.php') ?: [];
    sort($sources);

    return array_values($sources);
}

/**
 * The tables the package's own migrations create.
 *
 * @return list<string>
 */
function packageTables(): array
{
    /** @var array<string, string> $tables */
    $tables = config('pbac.table_names');

    return array_values($tables);
}

/**
 * What the provider offers for publishing: source path => published path.
 *
 * @return array<string, string>
 */
function publishedMigrations(): array
{
    return ServiceProvider::pathsToPublish(PbacServiceProvider::class, 'pbac-migrations');
}

/**
 * laravel-package-tools builds its target as `migrations/` . dirname($name) . `/`, and
 * dirname() of a bare filename is '.' — so every published path carries a literal '/./'.
 * The copy resolves it away; an assertion should not have to.
 */
function normalisePath(string $path): string
{
    return str_replace('/./', '/', $path);
}

/**
 * The publish map keyed by the source migration's filename, since the provider keys it by
 * its own unnormalised source paths.
 *
 * @return array<string, string>
 */
function publishedBySource(): array
{
    $map = [];

    foreach (publishedMigrations() as $source => $target) {
        $map[basename($source)] = normalisePath($target);
    }

    return $map;
}

/**
 * Strip the timestamp a published migration carries, leaving the part that identifies
 * which table it creates.
 */
function publishedMigrationName(string $file): string
{
    return (string) preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($file));
}

/**
 * Point the application at a throwaway database path holding the migrations a consumer has
 * already published, then boot a fresh provider against it. Returns the temporary path; the
 * publish map it produced is read back through publishedMigrations().
 */
function publishAgainst(Application $app, string ...$alreadyPublished): string
{
    $database = sys_get_temp_dir().'/package-migrations-'.bin2hex(random_bytes(6));
    mkdir($database.'/migrations', 0o777, true);

    foreach ($alreadyPublished as $file) {
        touch($database.'/migrations/'.$file);
    }

    $app->useDatabasePath($database);
    (new PbacServiceProvider($app))->register()->boot();

    return $database;
}

function removeTemporaryDirectory(string $directory): void
{
    foreach (glob($directory.'/*') ?: [] as $entry) {
        is_dir($entry) ? removeTemporaryDirectory($entry) : unlink($entry);
    }

    rmdir($directory);
}

it('registers no migration path with the migrator', function () {
    $registered = array_map(
        static fn (string $path): string => realpath($path) ?: $path,
        app('migrator')->paths(),
    );

    // Neither the directory nor any single source file: runsMigrations() registers the files
    // one by one, which a directory-only check would sail straight past.
    expect($registered)->not->toContain(packageMigrationPath());

    foreach (packageMigrationSources() as $source) {
        expect($registered)->not->toContain($source);
    }
});

it('creates no package tables for an application that has not published the migrations', function () {
    $this->artisan('migrate:fresh')->run();

    foreach (packageTables() as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }

    // migrate:fresh dropped the suite's whole baseline, the host tables included — and the
    // package migrations carry foreign keys into those. Rebuild all of it, not just the
    // package path, or a persistent driver hands the wreckage to the next test.
    $this->restoreBaselineSchema();
});

it('migrates the package tables from the package migration path in the test suite', function () {
    foreach (packageTables() as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }
});

it('offers every package migration under the publish tag', function () {
    $published = publishedMigrations();

    expect($published)->toHaveCount(count(packageMigrationSources()));

    $sources = array_map(static fn (string $path): string => basename($path), array_keys($published));
    sort($sources);

    expect($sources)->toBe([
        '0001_01_01_000001_create_roles_table.php',
        '0001_01_01_000002_create_permissions_table.php',
        '0001_01_01_000003_create_role_has_permissions_table.php',
        '0001_01_01_000004_create_model_has_roles_table.php',
        '0001_01_01_000005_scope_role_assignments_to_contexts.php',
        '0001_01_01_000006_add_role_inheritance.php',
        '0001_01_01_000007_add_condition_to_role_permissions.php',
        '0001_01_01_000008_preserve_exact_model_identities.php',
        '0001_01_01_000009_create_assignment_locks.php',
        '0001_01_01_000010_create_policies.php',
    ]);

    foreach ($published as $source => $target) {
        expect(is_file($source))->toBeTrue()
            ->and(dirname(normalisePath($target)))->toBe(database_path('migrations'))
            ->and(basename($target))->toMatch('/^\d{4}_\d{2}_\d{2}_\d{6}_\w+\.php$/');
    }
});

it('publishes the migrations in dependency order', function () {
    // The pivot tables carry foreign keys to roles and permissions. Publishing them all under
    // one timestamp would leave the migrator sorting them alphabetically, which puts
    // create_model_has_roles_table first and breaks the foreign key. The stamps must differ.
    $targets = array_map(static fn (string $path): string => basename($path), array_values(publishedMigrations()));

    sort($targets);

    expect(array_map('publishedMigrationName', $targets))->toBe([
        'create_roles_table.php',
        'create_permissions_table.php',
        'create_role_has_permissions_table.php',
        'create_model_has_roles_table.php',
        'scope_role_assignments_to_contexts.php',
        'add_role_inheritance.php',
        'add_condition_to_role_permissions.php',
        'preserve_exact_model_identities.php',
        'create_assignment_locks.php',
        'create_policies.php',
    ]);
});

it('names every source migration with a timestamp prefix the publish strips', function () {
    // Two things ride on the prefix. The publish strips exactly this shape before stamping its
    // own, and until then it is what sorts the sources — the suite migrates them straight from
    // the package path, where an unprefixed name would run before create_roles_table exists.
    // The date is Laravel's own sentinel: it orders, it does not claim a day.
    foreach (packageMigrationSources() as $source) {
        expect(basename($source))->toMatch('/^0001_01_01_\d{6}_\w+\.php$/');
    }
});

it('stamps a newly added migration behind the ones already published', function () {
    // The common real change: a consumer published the earlier migrations long ago and the
    // package adds one. The published ones keep their filenames, and the new one has to land
    // behind them — that ordering is what the consumer's foreign keys depend on.
    $sources = packageMigrationSources();
    $added = array_pop($sources);

    $alreadyPublished = [];
    foreach ($sources as $offset => $source) {
        $alreadyPublished[basename($source)] = '2020_01_01_'.str_pad((string) $offset, 6, '0', STR_PAD_LEFT)
            .'_'.publishedMigrationName($source);
    }

    $database = publishAgainst($this->app, ...array_values($alreadyPublished));
    $map = publishedBySource();

    foreach ($alreadyPublished as $source => $name) {
        expect($map[$source])->toBe($database.'/migrations/'.$name);
    }

    $addedTarget = $map[basename($added)];

    expect(publishedMigrationName($addedTarget))->toBe(publishedMigrationName($added))
        ->and(basename($addedTarget))->not->toBe(basename($added));

    $targets = array_map(static fn (string $path): string => basename($path), array_values($map));
    $sorted = $targets;
    sort($sorted);

    expect($sorted)->toBe($targets)
        ->and(end($sorted))->toBe(basename($addedTarget));

    removeTemporaryDirectory($database);
});

it('hands the consumer a second migration when a source migration is renamed', function () {
    // The lookup matches on the published filename, so a source renamed since the consumer
    // published stops matching what they hold: they receive a second migration creating the
    // same table. Renaming a released migration is a breaking change; this pins why.
    $stale = '2020_01_01_000000_create_pbac_roles_table.php';
    $database = publishAgainst($this->app, $stale);

    $roles = publishedBySource()['0001_01_01_000001_create_roles_table.php'];

    expect(basename($roles))->not->toBe($stale);

    touch($roles);

    expect(glob($database.'/migrations/*_create_*roles_table.php'))->toHaveCount(2);

    removeTemporaryDirectory($database);
});

it('reuses an already published migration instead of stamping a second copy', function () {
    $existing = '2020_01_01_000000_create_roles_table.php';
    $database = publishAgainst($this->app, $existing);

    expect(publishedBySource()['0001_01_01_000001_create_roles_table.php'])
        ->toBe($database.'/migrations/'.$existing);

    removeTemporaryDirectory($database);
});

it('does no per-migration work outside the console', function () {
    // Upstream computes each published name — and that globs the consumer's database/migrations
    // — before its own console check, so a request-time boot would pay a directory scan per
    // migration. Only vendor:publish needs those names. Count the work rather than the map:
    // the map is guarded upstream and looks identical either way.
    $spy = function () {
        return new class($this->app) extends PbacServiceProvider
        {
            public int $namesGenerated = 0;

            // The base dir is reflected off the class file, which for an anonymous subclass is
            // this test — point it back at the real provider's directory.
            protected function getPackageBaseDir(): string
            {
                return dirname((string) (new ReflectionClass(parent::class))->getFileName());
            }

            protected function generateMigrationName(string $migrationFileName, Carbon|CarbonImmutable $now): string
            {
                $this->namesGenerated++;

                return parent::generateMigrationName($migrationFileName, $now);
            }
        };
    };

    $console = $spy();
    $console->register()->boot();

    expect($console->namesGenerated)->toBe(count(packageMigrationSources()));

    (new ReflectionProperty($this->app, 'isRunningInConsole'))->setValue($this->app, false);

    $request = $spy();
    $request->register()->boot();

    expect($request->namesGenerated)->toBe(0);
});

it('publishes the organisation conversion separately before its dependent schema in either order', function (bool $upgradeFirst) {
    $old = array_map(basename(...), glob(__DIR__.'/../Fixtures/migrations-0.7/*.php'));
    $database = publishAgainst($this->app, ...$old);
    try {
        $publish = fn (string $tag) => $this->artisan('vendor:publish', ['--tag' => $tag])->assertSuccessful();
        $tags = ['pbac-migrations', 'pbac-organisation-upgrade'];
        if ($upgradeFirst) {
            $tags = array_reverse($tags);
        }
        $publish($tags[0]);
        $files = glob($database.'/migrations/*.php');
        expect($files)->toHaveCount($upgradeFirst ? 5 : count(packageMigrationSources()));
        $this->travel(2)->days();
        (new PbacServiceProvider($this->app))->register()->boot();
        $publish($tags[1]);
        (new PbacServiceProvider($this->app))->register()->boot();
        $publish('pbac-organisation-upgrade');

        $names = array_map('publishedMigrationName', glob($database.'/migrations/*.php'));
        $expected = array_map('publishedMigrationName', packageMigrationSources());
        array_splice($expected, 4, 0, 'convert_organisation_roles_to_contexts.php');
        expect($names)->toBe($expected);
    } finally {
        $this->travelBack();
        removeTemporaryDirectory($database);
    }
})->with([true, false]);

function interruptLegacyContextMigration(): void
{
    // The previous dev migration committed these DDL changes before resolving the model.
    foreach (Schema::getIndexes('roles') as $index) {
        if (! $index['primary']) {
            Schema::table('roles', fn (Blueprint $table) => $table->dropIndex($index['name']));
        }
    }
    if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        Schema::table('model_has_roles', fn (Blueprint $table) => $table->index('role_id', 'model_has_roles_role_index'));
    }
    Schema::table('model_has_roles', function (Blueprint $table) {
        $table->dropUnique('model_has_roles_role_model_unique');
        $table->string('context_type')->nullable();
        $table->string('context_id', 191)->nullable();
    });
    if (! Schema::hasColumn('roles', 'context_type')) {
        Schema::table('roles', fn (Blueprint $table) => $table->string('context_type')->nullable());
    }
}

function interruptAfterMigrationQuery(Closure $matches): void
{
    $armed = true;
    DB::listen(static function (QueryExecuted $query) use ($matches, &$armed): void {
        if ($armed && $matches(strtolower($query->sql))) {
            $armed = false;

            throw new RuntimeException('Migration interrupted');
        }
    });
}

function configurePublishedOrganisationUpgrade(string $file, string $key): void
{
    file_put_contents($file, str_replace(
        ['public ?string $legacyContextModel = null;', "public string \$legacyScopeColumn = 'organisation_id';"],
        ['public ?string $legacyContextModel = \\'.Project::class.'::class;', "public string \$legacyScopeColumn = '{$key}';"],
        file_get_contents($file),
    ));
}

function copyRoleMigrationFixtures(array $sources, string $database, bool $applicationColumn): void
{
    foreach ($sources as $path) {
        $source = file_get_contents($path);
        if ($applicationColumn && str_ends_with($path, '_create_roles_table.php')) {
            $source = str_replace("\$table->string('name');", "\$table->string('label')->nullable();\n            \$table->string('name');", $source);
        }
        file_put_contents($database.'/migrations/'.basename($path), $source);
    }
}

it('runs previously published context migrations against existing roles', function (string $file) {
    config([
        'database.connections.published_pbac' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'pbac.organisation.enabled' => true,
    ]);
    $options = ['--database' => 'published_pbac', '--realpath' => true];
    $this->artisan('migrate', [...$options, '--path' => [__DIR__.'/../Fixtures/migrations-0.7']])->assertSuccessful();
    $roles = DB::connection('published_pbac')->table('roles');
    $role = $roles->insertGetId(['name' => 'editor']);

    $this->artisan('migrate', [...$options, '--path' => [__DIR__.'/../Fixtures/migrations-0.8.1/'.$file]])->assertSuccessful();

    expect(Schema::connection('published_pbac')->hasColumn('roles', 'organisation_id'))->toBeFalse()
        ->and($roles->where('id', $role)->whereNull('context_type')->whereNull('context_id')->value('name'))->toBe('editor');
})->with([
    'context schema' => '0001_01_01_000005_scope_role_assignments_to_contexts.php',
    'organisation upgrade' => '0001_01_01_000011_convert_organisation_roles_to_contexts.php',
]);

it('preserves an application column between id and name on an unscoped installation', function (bool $legacy, bool $publishUpgrade) {
    $originalDatabase = $this->app->databasePath();
    $database = publishAgainst($this->app);
    try {
        config(['pbac.organisation.enabled' => false]);
        $sources = $legacy ? glob(__DIR__.'/../Fixtures/migrations-0.7/*.php') : array_slice(packageMigrationSources(), 0, 4);
        copyRoleMigrationFixtures($sources, $database, true);
        $this->artisan('migrate:fresh')->assertSuccessful();
        $role = DB::table('roles')->insertGetId(['name' => 'editor', 'label' => 'Editorial staff']);
        DB::table('model_has_roles')->insert(['role_id' => $role, 'model_type' => 'user', 'model_id' => 30]);

        (new PbacServiceProvider($this->app))->register()->boot();
        $this->artisan('vendor:publish', ['--tag' => 'pbac-migrations'])->assertSuccessful();
        if ($publishUpgrade) {
            $this->artisan('vendor:publish', ['--tag' => 'pbac-organisation-upgrade'])->assertSuccessful();
            [$file] = glob($database.'/migrations/*_convert_organisation_roles_to_contexts.php');
            configurePublishedOrganisationUpgrade($file, 'label');
        } elseif ($legacy) {
            interruptAfterMigrationQuery(fn (string $sql) => str_contains($sql, 'drop') && str_contains($sql, 'roles_name_unique'));
            expect(fn () => $this->artisan('migrate')->run())->toThrow(RuntimeException::class, 'Migration interrupted');
        }
        $this->artisan('migrate')->assertSuccessful();
        expect(DB::table('roles')->where('id', $role)->whereNull('context_type')->value('label'))->toBe('Editorial staff')
            ->and(DB::table('model_has_roles')->where('role_id', $role)->count())->toBe(1);
    } finally {
        removeTemporaryDirectory($database);
        $this->app->useDatabasePath($originalDatabase);
        $this->restoreBaselineSchema();
    }
})->with(['fresh' => false, '0.7' => true])->with(['normal tag' => false, 'both tags' => true]);

it('reaches the fresh schema through the published migrations and preserves legacy assignments', function (string $installation, string $key = 'tenant_key', bool $applicationColumn = false) {
    $schema = static function (): array {
        $tables = [];
        foreach (packageTables() as $table) {
            $tables[$table] = [Schema::getColumns($table), Schema::getIndexes($table), Schema::getForeignKeys($table)];
        }

        return $tables;
    };
    $expected = $schema();
    $originalDatabase = $this->app->databasePath();
    $database = publishAgainst($this->app);
    try {
        $legacy = $installation !== 'fresh';
        $interrupted = $installation === 'interrupted 005';
        $retryRename = $installation === 'interrupted key rename';
        $hasScopes = $installation === 'organisation roles' || $interrupted || $retryRename;
        if ($legacy) {
            config([
                'pbac.organisation.enabled' => $installation !== 'organisations disabled',
                'pbac.column_names.organisation_foreign_key' => $key,
            ]);
            copyRoleMigrationFixtures(glob(__DIR__.'/../Fixtures/migrations-0.7/*.php'), $database, $applicationColumn);
        }
        $this->artisan('migrate:fresh')->assertSuccessful();
        if ($legacy) {
            DB::table('roles')->insert(['id' => 9, 'name' => $interrupted ? 'reader' : 'editor']);
            DB::table('model_has_roles')->insert(['role_id' => 9, 'model_type' => 'user', 'model_id' => 30]);
        }
        if ($hasScopes) {
            foreach (($interrupted ? [4 => 41] : [4 => 41, 5 => 42]) as $role => $tenant) {
                DB::table('roles')->insert(['id' => $role, 'name' => 'editor', $key => $tenant]);
                DB::table('model_has_roles')->insert(['role_id' => $role, 'model_type' => 'user', 'model_id' => 30]);
            }
        }
        if ($applicationColumn) {
            DB::table('roles')->where('id', 9)->update(['label' => 'Editorial staff']);
        }

        if ($retryRename) {
            Schema::table('roles', fn (Blueprint $table) => $table->string('pbac_legacy_context_type')->nullable());
            DB::table('roles')->where('id', 9)->update(['pbac_legacy_context_type' => 'application value']);
        }
        if ($interrupted) {
            interruptLegacyContextMigration();
        }

        config(['pbac.column_names.organisation_foreign_key' => null]);
        (new PbacServiceProvider($this->app))->register()->boot();
        $this->artisan('vendor:publish', ['--tag' => 'pbac-migrations'])->assertSuccessful();
        if ($hasScopes) {
            $before = pbacDatabaseSnapshot();
            expect(fn () => $this->artisan('migrate')->run())->toThrow(RuntimeException::class, 'pbac-organisation-upgrade');
            expect(pbacDatabaseSnapshot())->toBe($before);

            $this->travel(2)->days();
            (new PbacServiceProvider($this->app))->register()->boot();
            $this->artisan('vendor:publish', ['--tag' => 'pbac-organisation-upgrade'])->assertSuccessful();
            [$file] = glob($database.'/migrations/*_convert_organisation_roles_to_contexts.php');
            if ($interrupted) {
                $wrong = require $file;
                $wrong->legacyScopeColumn = $key === 'Context_Type' && DB::getDriverName() === 'pgsql' ? 'context_type' : 'wrong_key';
                expect(fn () => $wrong->up())->toThrow(fn (RuntimeException $error) => expect($error->getMessage())
                    ->toBe('Set legacyScopeColumn to the original organisation foreign key name in the published migration.'));
                expect(pbacDatabaseSnapshot())->toBe($before);
            }
            // SQLite and InnoDB resolve either spelling to the same stored column.
            $configuredKey = $interrupted && DB::getDriverName() !== 'pgsql' ? strtolower($key) : $key;
            configurePublishedOrganisationUpgrade($file, $configuredKey);
        }
        if ($retryRename) {
            interruptAfterMigrationQuery(fn (string $sql) => str_contains($sql, 'rename column'));
            expect(fn () => $this->artisan('migrate')->run())->toThrow(RuntimeException::class, 'Migration interrupted');
        } elseif ($applicationColumn && $key === 'tenant_key') {
            $quoted = DB::connection()->getQueryGrammar()->wrap($key);
            interruptAfterMigrationQuery(fn (string $sql) => str_contains($sql, 'drop '.$quoted) || str_contains($sql, 'drop column '.$quoted));
            expect(fn () => $this->artisan('migrate')->run())->toThrow(RuntimeException::class, 'Migration interrupted');
        }
        if ($installation === 'empty organisation column' && $key === 'tenant_key' && DB::getDriverName() === 'sqlite') {
            $before = pbacDatabaseSnapshot();
            interruptAfterMigrationQuery(fn (string $sql) => str_starts_with($sql, 'drop index') && str_contains($sql, 'roles_organisation_foreign_key_index'));
            expect(fn () => $this->artisan('migrate')->run())->toThrow(RuntimeException::class, 'Migration interrupted');
            expect(pbacDatabaseSnapshot())->toBe($before);
        }
        $this->artisan('migrate')->assertSuccessful();
        if ($hasScopes && in_array(strtolower($key), ['context_type', 'context_id', 'pbac_global'], true)) {
            // A crash after the last DDL statement may leave the conversion pending.
            DB::table('migrations')->where('migration', basename($file, '.php'))->delete();
            $this->artisan('migrate')->assertSuccessful();
        }
        if ($retryRename) {
            expect(DB::table('roles')->where('id', 9)->value('pbac_legacy_context_type'))->toBe('application value');
            Schema::table('roles', fn (Blueprint $table) => $table->dropColumn('pbac_legacy_context_type'));
        }
        if ($applicationColumn) {
            expect(DB::table('roles')->where('id', 9)->whereNull('context_type')->value('label'))->toBe('Editorial staff');
            Schema::table('roles', fn (Blueprint $table) => $table->dropColumn('label'));
        }
        expect($schema())->toBe($expected);
        if ($legacy) {
            expect(DB::table('model_has_roles')->where('role_id', 9)->count())->toBe(1);
        }
        if ($hasScopes) {
            expect(DB::table('roles')->orderBy('id')->pluck('context_type', 'id')->all())->toBe($interrupted ? [4 => Project::class, 9 => null] : [4 => Project::class, 5 => Project::class, 9 => null])
                ->and(DB::table('roles')->where('context_type', Project::class)->orderBy('context_id')->pluck('context_id')->all())->toBe($interrupted ? ['41'] : ['41', '42']);
        }
    } finally {
        $this->travelBack();
        removeTemporaryDirectory($database);
        $this->app->useDatabasePath($originalDatabase);
        $this->restoreBaselineSchema();
    }
})->with(function () {
    yield 'fresh' => ['fresh'];
    foreach (['organisations disabled', 'empty organisation column', 'organisation roles', 'interrupted 005'] as $installation) {
        foreach (['organisation_id', 'tenant_key', 'context_type', 'Context_Type', 'context_id', 'Context_Id'] as $key) {
            yield "{$installation} with {$key}" => [$installation, $key];
        }
    }
    yield 'interrupted colliding key rename' => ['interrupted key rename', 'context_type'];
    yield 'generated index column name used as a legacy key' => ['organisation roles', 'pbac_global'];
    yield 'temporary name used as a legacy key' => ['organisation roles', 'pbac_legacy_context_type'];
    yield 'organisation roles beside an application column' => ['organisation roles', 'tenant_key', true];
    yield 'interrupted 005 beside an application column' => ['interrupted 005', 'Context_Type', true];
});
