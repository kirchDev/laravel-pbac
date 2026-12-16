<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Models\RoleAssignment;
use KirchDev\Pbac\Support\PbacConnection;

/**
 * @internal
 *
 * @template TRelated of Role
 * @template TParent of Model
 * @template TPivot of RoleAssignment
 *
 * @extends MorphToMany<TRelated, TParent, TPivot, 'pivot'>
 */
class RoleAssignmentRelation extends MorphToMany
{
    /** @return array<array-key, mixed> */
    protected function parseIds($value)
    {
        PbacConnection::assertModelArguments($value);

        return parent::parseIds($value);
    }

    protected function parseId($value)
    {
        PbacConnection::assertModelArguments($value);

        return parent::parseId($value);
    }
}
