<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Traits\HasRoles;

final class StringKeyModel extends Model
{
    use HasRoles;

    public $incrementing = false;

    protected $keyType = 'string';
}
