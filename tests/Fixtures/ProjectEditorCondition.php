<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Contracts\PermissionCondition;

final class ProjectEditorCondition implements PermissionCondition
{
    public function allows(Model $user, Model $permission, ?Model $context, Model $record): bool
    {
        return $user instanceof User && $permission->getAttribute('name') === 'projects.update'
            && $context instanceof Project && $record instanceof Project
            && $user->getAttribute('name') === $record->getAttribute('name');
    }
}
