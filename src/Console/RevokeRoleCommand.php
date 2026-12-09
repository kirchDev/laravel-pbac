<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Console;

use Illuminate\Database\Eloquent\Model;

final class RevokeRoleCommand extends RoleCommand
{
    protected $signature = 'pbac:role:revoke
        {identifier : Identifier of the target model}
        {role : Name of the role}
        {--global : Target the global role}
        {--context-type= : Context model class or morph alias}
        {--context-id= : Context model primary key}
        {--only-for-role= : Remove only the assignment restricted to this membership role}
        {--model= : Fully qualified target model class (overrides pbac.models.default_model and the auth provider model)}
        {--column= : Column to look the identifier up on (defaults to the primary key)}
    ';

    protected $description = 'Revoke a role from a model.';

    protected function apply(Model $target, string $role, bool $global): void
    {
        // resolveTarget() rejects targets without the HasRoles trait; method_exists
        // carries that guarantee into static analysis.
        if (! method_exists($target, 'removeRole')) {
            return;
        }

        $onlyForRole = $this->onlyForRole();
        if ($onlyForRole === null) {
            $target->removeRole($role, $global);
        } else {
            $target->removeRole($role, $global, onlyForRole: $onlyForRole);
        }
    }
}
