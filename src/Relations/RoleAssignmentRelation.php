<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Models\RoleAssignment;

/**
 * @internal
 *
 * @template TRelated of Role
 * @template TParent of Model
 * @template TAssignment of RoleAssignment
 *
 * @extends MorphToMany<TRelated, TParent, TAssignment, 'pivot'>
 */
class RoleAssignmentRelation extends MorphToMany
{
    use RejectsOrPivotWrites;
}
