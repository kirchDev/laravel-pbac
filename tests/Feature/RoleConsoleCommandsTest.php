<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\Team;
use KirchDev\Pbac\Tests\Fixtures\TeamWithRoleWrappers;
use KirchDev\Pbac\Tests\Fixtures\User;

function pbacConsoleUser(string $email = 'first@example.test'): User
{
    return User::query()->create([
        'name' => 'First Admin',
        'email' => $email,
    ]);
}

it('assigns a global role to a target resolved by primary key', function () {
    $user = pbacConsoleUser();
    Role::findOrCreate('admin');

    $this->artisan('pbac:role:assign', [
        'identifier' => (string) $user->getKey(),
        'role' => 'admin',
        '--global' => true,
    ])->assertSuccessful();

    expect($user->fresh()->hasRole('admin', global: true))->toBeTrue();
});

it('revokes a global role from a target', function () {
    $user = pbacConsoleUser();
    Role::findOrCreate('admin');
    $user->assignRole('admin', global: true);

    $this->artisan('pbac:role:revoke', [
        'identifier' => (string) $user->getKey(),
        'role' => 'admin',
        '--global' => true,
    ])->assertSuccessful();

    expect($user->fresh()->hasRole('admin', global: true))->toBeFalse();
});

it('assigns and revokes a role through two-argument model wrappers', function () {
    $team = Team::create(['name' => 'Editors']);
    $target = TeamWithRoleWrappers::findOrFail($team->getKey());
    Role::findOrCreate('editor');
    $options = [
        'identifier' => (string) $target->getKey(),
        'role' => 'editor',
        '--global' => true,
        '--model' => TeamWithRoleWrappers::class,
    ];

    $this->artisan('pbac:role:assign', $options)->assertSuccessful();
    expect($target->fresh()->hasRole('editor', global: true))->toBeTrue();

    $this->artisan('pbac:role:revoke', $options)->assertSuccessful();
    expect($target->fresh()->hasRole('editor', global: true))->toBeFalse();
});

it('assigns an context-specific role within the given project', function () {
    $user = pbacConsoleUser();
    Role::findOrCreate('manager', projectContext(7));

    $this->artisan('pbac:role:assign', [
        'identifier' => (string) $user->getKey(),
        'role' => 'manager',
        '--context-type' => Project::class,
        '--context-id' => (string) projectContext(7)->getKey(),
    ])->assertSuccessful();

    $fresh = $user->fresh();

    expect(Pbac::inContext(projectContext(7), fn () => $fresh->hasRole('manager')))->toBeTrue()
        ->and(Pbac::inContext(projectContext(9), fn () => $fresh->hasRole('manager')))->toBeFalse();
});

it('assigns and revokes an inherited role by membership restriction in the selected context', function () {
    $team = Team::create(['name' => 'Editors']);
    $project = Project::create(['name' => 'Workspace']);
    $other = Project::create(['name' => 'Other']);
    $editor = Role::findOrCreate('editor', $project);
    $lead = Role::findOrCreate('lead', $team);
    $member = Role::findOrCreate('member', $team);
    $team->assignRole($editor, context: $project);
    $team->assignRole($editor, context: $project, onlyForRole: $member);
    $team->assignRole(Role::findOrCreate('editor', $other), context: $other, onlyForRole: $lead);
    $options = [
        'identifier' => (string) $team->getKey(),
        'role' => 'editor',
        '--model' => Team::class,
        '--context-type' => Project::class,
        '--context-id' => (string) $project->getKey(),
    ];

    $this->artisan('pbac:role:assign', $options + ['--only-for-role' => 'lead'])->assertSuccessful();
    $assignments = fn () => $team->roles()->where('context_id', (string) $project->getKey());
    expect($assignments()->count())->toBe(3)
        ->and($assignments()->wherePivot('only_for_role_id', $lead->getKey())->exists())->toBeTrue();

    $this->artisan('pbac:role:revoke', $options + ['--only-for-role' => null])->assertFailed();
    $this->artisan('pbac:role:revoke', $options + ['--only-for-role' => 'missing'])->assertFailed();
    expect($assignments()->count())->toBe(3);
    $this->artisan('pbac:role:revoke', $options + ['--only-for-role' => 'lead'])->assertSuccessful();
    expect($assignments()->count())->toBe(2)
        ->and($assignments()->wherePivot('only_for_role_id', $lead->getKey())->exists())->toBeFalse();

    $this->artisan('pbac:role:revoke', $options)->assertSuccessful();
    expect($assignments()->count())->toBe(0)
        ->and($team->roles()->where('context_id', (string) $other->getKey())->count())->toBe(1);
});

it('refuses to act when neither scope flag is given ', function () {
    $user = pbacConsoleUser();
    Role::findOrCreate('admin');

    $this->artisan('pbac:role:assign', [
        'identifier' => (string) $user->getKey(),
        'role' => 'admin',
    ])->assertFailed();

    expect($user->fresh()->roles()->count())->toBe(0);
});

it('refuses to act when both scope flags are given', function () {
    $user = pbacConsoleUser();
    Role::findOrCreate('admin');

    $this->artisan('pbac:role:assign', [
        'identifier' => (string) $user->getKey(),
        'role' => 'admin',
        '--global' => true,
        '--context-type' => Project::class,
        '--context-id' => (string) projectContext(7)->getKey(),
    ])->assertFailed();

    expect($user->fresh()->roles()->count())->toBe(0);
});

it('looks the target up by an explicit column', function () {
    $user = pbacConsoleUser('ops@example.test');
    Role::findOrCreate('admin');

    $this->artisan('pbac:role:assign', [
        'identifier' => 'ops@example.test',
        'role' => 'admin',
        '--global' => true,
        '--column' => 'email',
    ])->assertSuccessful();

    expect($user->fresh()->hasRole('admin', global: true))->toBeTrue();
});

it('counts only exact matches in a custom identifier column', function () {
    if (Schema::getConnection()->getDriverName() === 'sqlite') {
        Schema::table('users', fn (Blueprint $table) => $table->string('name')->collation('NOCASE')->change());
    }

    $other = User::create(['name' => 'ALEX', 'email' => 'upper@example.test']);
    User::create(['name' => 'alex', 'email' => 'lower@example.test']);
    $user = User::create(['name' => 'Alex', 'email' => 'mixed@example.test']);
    Role::findOrCreate('admin');
    $options = ['role' => 'admin', '--global' => true, '--column' => 'name'];

    $this->artisan('pbac:role:assign', $options + ['identifier' => 'aLex'])
        ->expectsOutputToContain('No [')->assertFailed();
    $this->artisan('pbac:role:assign', $options + ['identifier' => 'Alex'])->assertSuccessful();

    expect($user->hasRole('admin', global: true))->toBeTrue()
        ->and($other->hasRole('admin', global: true))->toBeFalse();
});

it('requires the exact string form of integer role-command keys', function (bool $contextKey) {
    $user = pbacConsoleUser();
    $context = projectContext(7);
    $role = Role::findOrCreate('manager', $context);
    $user->assignRole($role, context: $context);
    $options = [
        'identifier' => (string) $user->getKey(),
        'role' => 'manager',
        '--context-type' => Project::class,
        '--context-id' => (string) $context->getKey(),
    ];
    $parameter = $contextKey ? '--context-id' : 'identifier';
    $options[$parameter] = '0'.$options[$parameter];

    $this->artisan('pbac:role:revoke', $options)
        ->expectsOutputToContain($contextKey ? 'could not be found' : 'No [')->assertFailed();

    expect($user->hasRole($role, context: $context))->toBeTrue();
})->with(['target key' => false, 'context key' => true]);

it('prefers the configured default model over the auth provider model', function () {
    config()->set('auth.providers.users.model', Project::class);
    config()->set('pbac.models.default_model', User::class);

    $user = pbacConsoleUser();
    Role::findOrCreate('admin');

    $this->artisan('pbac:role:assign', [
        'identifier' => (string) $user->getKey(),
        'role' => 'admin',
        '--global' => true,
    ])->assertSuccessful();

    expect($user->fresh()->hasRole('admin', global: true))->toBeTrue();
});

it('lets --model override both the configured default and the auth provider model', function () {
    config()->set('auth.providers.users.model', Project::class);
    config()->set('pbac.models.default_model', Project::class);

    $user = pbacConsoleUser();
    Role::findOrCreate('admin');

    $this->artisan('pbac:role:assign', [
        'identifier' => (string) $user->getKey(),
        'role' => 'admin',
        '--global' => true,
        '--model' => User::class,
    ])->assertSuccessful();

    expect($user->fresh()->hasRole('admin', global: true))->toBeTrue();
});

it('fails and asks for --model when no target model can be determined', function () {
    config()->set('pbac.models.default_model', null);
    config()->set('auth.providers.users.model', null);

    $user = pbacConsoleUser();
    Role::findOrCreate('admin');

    $this->artisan('pbac:role:assign', [
        'identifier' => (string) $user->getKey(),
        'role' => 'admin',
        '--global' => true,
    ])->expectsOutputToContain('--model')->assertFailed();

    expect($user->fresh()->roles()->count())->toBe(0);
});

it('rejects a target model that does not use the HasRoles trait', function () {
    Project::query()->create(['name' => 'Apollo']);
    Role::findOrCreate('admin');

    $this->artisan('pbac:role:assign', [
        'identifier' => '1',
        'role' => 'admin',
        '--global' => true,
        '--model' => Project::class,
    ])->expectsOutputToContain('HasRoles')->assertFailed();
});

it('rejects a --model that is not an Eloquent model class', function () {
    Role::findOrCreate('admin');

    $this->artisan('pbac:role:assign', [
        'identifier' => '1',
        'role' => 'admin',
        '--global' => true,
        '--model' => 'App\\Models\\DoesNotExist',
    ])->assertFailed();
});

it('fails with a clear message when the target cannot be found', function () {
    Role::findOrCreate('admin');

    $this->artisan('pbac:role:assign', [
        'identifier' => '404',
        'role' => 'admin',
        '--global' => true,
    ])->expectsOutputToContain('404')->assertFailed();
});

it('refuses an ambiguous identifier lookup rather than picking the first match', function () {
    pbacConsoleUser('one@example.test')->forceFill(['name' => 'Shared'])->save();
    pbacConsoleUser('two@example.test')->forceFill(['name' => 'Shared'])->save();
    Role::findOrCreate('admin');

    $this->artisan('pbac:role:assign', [
        'identifier' => 'Shared',
        'role' => 'admin',
        '--global' => true,
        '--column' => 'name',
    ])->expectsOutputToContain('ambiguous')->assertFailed();

    expect(User::query()->where('name', 'Shared')->get())
        ->each(fn ($user) => expect($user->value->roles()->count())->toBe(0));
});

it('fails cleanly when the role does not exist in the requested scope', function () {
    $user = pbacConsoleUser();
    Role::findOrCreate('admin', projectContext(7));

    $this->artisan('pbac:role:assign', [
        'identifier' => (string) $user->getKey(),
        'role' => 'admin',
        '--global' => true,
    ])->expectsOutputToContain('admin')->assertFailed();

    expect($user->fresh()->roles()->count())->toBe(0);
});

it('prints the resulting role set with each role scope after assigning', function () {
    $user = pbacConsoleUser();
    Role::findOrCreate('admin');
    Role::findOrCreate('manager', projectContext(7));
    Pbac::inContext(projectContext(7), fn () => $user->assignRole('manager'));

    $exitCode = Artisan::call('pbac:role:assign', [
        'identifier' => (string) $user->getKey(),
        'role' => 'admin',
        '--global' => true,
    ]);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())
        ->toMatch('/\|\s*admin\s*\|\s*global\s*\|/')
        ->toMatch('/\|\s*manager\s*\|\s*[^|]*:7\s*\|/');
});

it('prints the resulting role set after revoking', function () {
    $user = pbacConsoleUser();
    Role::findOrCreate('admin');
    Role::findOrCreate('auditor');
    $user->assignRoles('admin', 'auditor', global: true);

    $exitCode = Artisan::call('pbac:role:revoke', [
        'identifier' => (string) $user->getKey(),
        'role' => 'admin',
        '--global' => true,
    ]);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())
        ->toMatch('/\|\s*auditor\s*\|\s*global\s*\|/')
        ->not->toMatch('/\|\s*admin\s*\|/');
});

it('reports an empty role set once the last role is revoked', function () {
    $user = pbacConsoleUser();
    Role::findOrCreate('admin');
    $user->assignRole('admin', global: true);

    $exitCode = Artisan::call('pbac:role:revoke', [
        'identifier' => (string) $user->getKey(),
        'role' => 'admin',
        '--global' => true,
    ]);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('No roles assigned.');
});

it('revokes an context-specific role without touching the global one', function () {
    $user = pbacConsoleUser();
    Role::findOrCreate('manager');
    Role::findOrCreate('manager', projectContext(7));
    $user->assignRole('manager', global: true);
    Pbac::inContext(projectContext(7), fn () => $user->assignRole('manager'));

    $this->artisan('pbac:role:revoke', [
        'identifier' => (string) $user->getKey(),
        'role' => 'manager',
        '--context-type' => Project::class,
        '--context-id' => (string) projectContext(7)->getKey(),
    ])->assertSuccessful();

    $fresh = $user->fresh();

    expect(Pbac::inContext(projectContext(7), fn () => $fresh->hasRole('manager')))->toBeFalse()
        ->and($fresh->hasRole('manager', global: true))->toBeTrue();
});

it('registers both role commands unconditionally', function () {
    $commands = app(Kernel::class)->all();

    expect($commands)->toHaveKey('pbac:role:assign')
        ->and($commands)->toHaveKey('pbac:role:revoke')
        ->and(config('pbac.commands'))->not->toHaveKey('role_assign')
        ->and(config('pbac.commands'))->not->toHaveKey('role_revoke');
});
