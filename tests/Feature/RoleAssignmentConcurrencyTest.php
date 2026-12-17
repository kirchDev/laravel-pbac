<?php

declare(strict_types=1);

use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\Team;

function withCompetingPbacConnection(Closure $callback): void
{
    $connection = config('pbac.connection');
    config(['pbac.connection' => 'competitor']);

    try {
        $callback();
    } finally {
        config(['pbac.connection' => $connection]);
    }
}

it('serializes competing replacements for the same holder even when their restrictions differ', function () {
    $driver = DB::connection()->getDriverName();
    if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Requires concurrent database sessions with a lock timeout.');
    }

    $team = Team::create(['name' => 'Team']);
    $project = Project::create(['name' => 'Project']);
    $viewer = Role::findOrCreate('viewer', $project);
    $lead = Role::findOrCreate('lead', $team);
    $auditor = Role::findOrCreate('auditor', $team);
    config(['database.connections.competitor' => array_diff_key(DB::connection()->getConfig(), ['name' => true])]);
    $competingTeam = Team::on('competitor')->findOrFail($team->getKey());
    $competingProject = Project::on('competitor')->findOrFail($project->getKey());
    expect($competingTeam->getConnection()->getPdo())->not->toBe($team->getConnection()->getPdo());
    $competingTeam->getConnection()->statement($driver === 'pgsql' ? "SET lock_timeout = '100ms'" : 'SET innodb_lock_wait_timeout = 1');
    $replacement = fn () => withCompetingPbacConnection(fn () => $competingTeam->syncRoles([
        ['role' => $viewer->getKey(), 'onlyForRole' => $auditor->getKey()],
    ], context: $competingProject));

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
    withCompetingPbacConnection(fn () => $competingTeam->assignRole($viewer->getKey(), context: $competingProject, onlyForRole: $auditor->getKey()));
    expect($team->roles()->pluck('only_for_role_id')->all())->toBe([$auditor->getKey()]);
});

it('applies the whole assignment change or retries the outer transaction on an older snapshot', function (bool $replace) {
    $driver = DB::getDriverName();
    if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Exercises repeatable-read snapshots on independent database sessions.');
    }

    $team = Team::create(['name' => 'Team']);
    $project = Project::create(['name' => 'Project']);
    $viewer = Role::findOrCreate('viewer', $project);
    $lead = Role::findOrCreate('lead', $team);
    $auditor = Role::findOrCreate('auditor', $team);
    config(['database.connections.competitor' => array_diff_key(DB::connection()->getConfig(), ['name' => true])]);
    $competingTeam = Team::on('competitor')->findOrFail($team->getKey());
    $competingProject = Project::on('competitor')->findOrFail($project->getKey());
    $other = $competingTeam->getConnection();
    $other->statement($driver === 'pgsql' ? 'SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL REPEATABLE READ' : 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');

    $change = function () use ($replace, $other, $competingTeam, $competingProject, $viewer, $lead, $auditor) {
        $other->table('projects')->insert(['name' => 'Other outer work']);
        withCompetingPbacConnection(function () use ($replace, $competingTeam, $competingProject, $viewer, $lead, $auditor): void {
            if ($replace) {
                $competingTeam->syncRoles([['role' => $viewer->getKey(), 'onlyForRole' => $auditor->getKey()]], context: $competingProject);
            } else {
                $competingTeam->assignRole($viewer->getKey(), context: $competingProject, onlyForRole: $lead->getKey());
            }
        });
    };
    try {
        $other->transaction(function () use ($change, $competingTeam, $team, $project, $viewer, $lead) {
            withCompetingPbacConnection(fn () => expect($competingTeam->roles()->count())->toBe(0));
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
