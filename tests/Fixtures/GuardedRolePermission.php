<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Tests\Fixtures;

use KirchDev\Pbac\Models\RolePermission;

final class GuardedRolePermission extends RolePermission
{
    /** @var list<string> */
    protected $fillable = ['role_id', 'permission_id'];
}
