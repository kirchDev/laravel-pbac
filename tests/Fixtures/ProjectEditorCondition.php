<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Contracts\PermissionCondition;

final class ProjectEditorCondition implements PermissionCondition
{
    public function allows(Model $user, Model $permission, array $contexts, Model $record): bool
    {
        return $user instanceof User && $permission->getAttribute('name') === 'projects.update'
            && array_any($contexts, static fn (Model $context): bool => $context instanceof Project) && $record instanceof Project
            && $user->getAttribute('name') === $record->getAttribute('name');
    }
}
