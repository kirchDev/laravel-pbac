<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Console;

use Illuminate\Database\Eloquent\Model;

final class AssignRoleCommand extends RoleCommand
{
    protected $signature = 'pbac:role:assign
        {identifier : Identifier of the target model}
        {role : Name of the role}
        {--global : Target the global role}
        {--context-type= : Context model class or morph alias}
        {--context-id= : Context model primary key}
        {--only-for-role= : Restrict inheritance to members with this role}
        {--model= : Fully qualified target model class (overrides pbac.models.default_model and the auth provider model)}
        {--column= : Column to look the identifier up on (defaults to the primary key)}
    ';

    protected $description = 'Assign a role to a model.';

    protected function apply(Model $target, string $role, bool $global): void
    {
        // resolveTarget() rejects targets without the HasRoles trait; method_exists
        // carries that guarantee into static analysis.
        if (! method_exists($target, 'assignRole')) {
            return;
        }

        $onlyForRole = $this->onlyForRole();
        if ($onlyForRole === null) {
            $target->assignRole($role, $global);
        } else {
            $target->assignRole($role, $global, onlyForRole: $onlyForRole);
        }
    }
}
