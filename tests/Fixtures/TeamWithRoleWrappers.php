<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Traits\HasRoles;

final class TeamWithRoleWrappers extends Model
{
    use HasRoles {
        assignRole as private assignPbacRole;
        removeRole as private removePbacRole;
    }

    protected $table = 'teams';

    public function assignRole(string $role, bool $global): static
    {
        return $this->assignPbacRole($role, $global);
    }

    public function removeRole(string $role, bool $global): static
    {
        return $this->removePbacRole($role, $global);
    }
}
