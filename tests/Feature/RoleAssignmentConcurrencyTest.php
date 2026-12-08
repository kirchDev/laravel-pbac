<?php

declare(strict_types=1);

use Illuminate\Database\DeadlockException;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\Team;

it('serializes competing replacements for the same holder even when their restrictions differ', function () {
    $driver = DB::connection()->getDriverName();
    if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Requires concurrent database sessions with a lock timeout.');
    }

    $team = Team::create(['name' => 'Team']);
    $project = Project::create(['name' => 'Project']);
    $viewer = Role::findOrCreate('viewer', Project::class);
    $lead = Role::findOrCreate('lead', Team::class);
    $auditor = Role::findOrCreate('auditor', Team::class);
    config(['database.connections.competitor' => array_diff_key(DB::connection()->getConfig(), ['name' => true])]);
    $competingTeam = Team::on('competitor')->findOrFail($team->getKey());
    expect($competingTeam->getConnection()->getPdo())->not->toBe($team->getConnection()->getPdo());
    $competingTeam->getConnection()->statement($driver === 'pgsql' ? "SET lock_timeout = '100ms'" : 'SET innodb_lock_wait_timeout = 1');
    $replacement = fn () => $competingTeam->syncRoles([['role' => $viewer, 'onlyForRole' => $auditor]], context: $project);

    DB::beginTransaction();
    try {
        $team->syncRoles([['role' => $viewer, 'onlyForRole' => $lead]], context: $project);
        try {
            $replacement();
            $this->fail('The second replacement completed while the first still held its transaction.');
        } catch (QueryException $e) {
            expect($driver === 'pgsql' ? $e->getCode() : $e->errorInfo[1])->toBe($driver === 'pgsql' ? '55P03' : 1205);
        }
    } finally {
        DB::commit();
    }

    $replacement();
    $competingTeam->assignRole($viewer, context: $project, onlyForRole: $auditor);
    expect($team->roles()->pluck('only_for_role_id')->all())->toBe([$auditor->getKey()]);
});

it('applies the whole assignment change or retries the outer transaction on an older snapshot', function (bool $replace) {
    $driver = DB::getDriverName();
    if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Exercises repeatable-read snapshots on independent database sessions.');
    }

    $team = Team::create(['name' => 'Team']);
    $project = Project::create(['name' => 'Project']);
    $viewer = Role::findOrCreate('viewer', Project::class);
    $lead = Role::findOrCreate('lead', Team::class);
    $auditor = Role::findOrCreate('auditor', Team::class);
    config(['database.connections.competitor' => array_diff_key(DB::connection()->getConfig(), ['name' => true])]);
    $competingTeam = Team::on('competitor')->findOrFail($team->getKey());
    $other = $competingTeam->getConnection();
    $other->statement($driver === 'pgsql' ? 'SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL REPEATABLE READ' : 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');

    $change = function () use ($replace, $other, $competingTeam, $project, $viewer, $lead, $auditor) {
        $other->table('projects')->insert(['name' => 'Other outer work']);
        if ($replace) {
            $competingTeam->syncRoles([['role' => $viewer, 'onlyForRole' => $auditor]], context: $project);
        } else {
            $competingTeam->assignRole($viewer, context: $project, onlyForRole: $lead);
        }
    };
    try {
        $other->transaction(function () use ($change, $competingTeam, $team, $project, $viewer, $lead) {
            expect($competingTeam->roles()->count())->toBe(0);
            $team->assignRole($viewer, context: $project, onlyForRole: $lead);
            $change();
        });
    } catch (DeadlockException $e) {
        if ($driver === 'pgsql') {
            expect($e->getPrevious()->getCode())->toEqual('40001');
        } else {
            expect($other->isMaria())->toBeTrue()
                ->and($e->getPrevious()->errorInfo[1])->toBe(1020);
        }
        expect($team->roles()->pluck('only_for_role_id')->all())->toBe([$lead->getKey()])
            ->and(Project::where('name', 'Other outer work')->exists())->toBeFalse();
        $other->transaction($change);
    }
    expect($team->roles()->pluck('only_for_role_id')->all())->toBe([($replace ? $auditor : $lead)->getKey()])
        ->and(Project::where('name', 'Other outer work')->count())->toBe(1);
})->with(['sync' => true, 'assign' => false]);

it('prevents a competing assignment while a role changes its context type', function (bool $restricted) {
    $driver = DB::getDriverName();
    if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Requires two row-locking database sessions.');
    }
    $team = Team::create(['name' => 'Team']);
    $project = Project::create(['name' => 'Project']);
    $viewer = Role::findOrCreate('viewer', Project::class);
    $lead = Role::findOrCreate('lead', Team::class);
    $changing = $restricted ? $lead : $viewer;
    config(['database.connections.competitor' => array_diff_key(DB::connection()->getConfig(), ['name' => true])]);
    $other = Team::on('competitor')->findOrFail($team->getKey());
    $other->getConnection()->statement($driver === 'pgsql' ? "SET lock_timeout = '100ms'" : 'SET innodb_lock_wait_timeout = 1');
    $blocked = false;
    Role::updating(function () use ($other, $viewer, $lead, $project, $restricted, $driver, &$blocked) {
        try {
            if ($restricted) {
                $other->syncRoles([['role' => $viewer, 'onlyForRole' => $lead]], context: $project);
            } else {
                $other->assignRole($viewer, context: $project);
            }
        } catch (QueryException $e) {
            expect($driver === 'pgsql' ? $e->getCode() : $e->errorInfo[1])->toBe($driver === 'pgsql' ? '55P03' : 1205);
            $blocked = true;
        }
    });
    $changing->update(['context_type' => null]);
    expect($blocked)->toBeTrue();
    $team->assignRole($changing, global: true);
    expect($team->roles()->count())->toBe(1);
})->with([false, true]);

it('sees newly committed references before changing a role type in an older read snapshot', function (bool $restricted) {
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Exercises InnoDB repeatable-read snapshots.');
    }
    $team = Team::create(['name' => 'Team']);
    $project = Project::create(['name' => 'Project']);
    $viewer = Role::findOrCreate('viewer', Project::class);
    $lead = Role::findOrCreate('lead', Team::class);
    config(['database.connections.competitor' => array_diff_key(DB::connection()->getConfig(), ['name' => true])]);
    $other = DB::connection('competitor');
    $other->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $roleKey = ($restricted ? $lead : $viewer)->getKey();
    try {
        $other->transaction(function () use ($other, $team, $project, $viewer, $lead, $restricted, $roleKey) {
            expect($other->table('model_has_roles')->count())->toBe(0);
            $role = Role::on('competitor')->findOrFail($roleKey);
            $team->assignRole($viewer, context: $project, onlyForRole: $restricted ? $lead : null);
            $role->update(['context_type' => null]);
            $this->fail('The stale snapshot allowed a referenced role to change type.');
        });
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('Remove the role');
    } catch (DeadlockException $e) {
        // MariaDB can reject the entire stale snapshot instead of returning a newer row from its locking read.
        expect($other)->toBeInstanceOf(MySqlConnection::class)
            ->and($other->isMaria())->toBeTrue()
            ->and($e->getPrevious()->errorInfo[1])->toBe(1020);
    }
    expect(fn () => Role::findOrFail($roleKey)->update(['context_type' => null]))->toThrow(InvalidArgumentException::class, 'Remove the role');
})->with([false, true]);
