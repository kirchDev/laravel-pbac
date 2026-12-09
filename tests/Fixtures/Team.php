<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Traits\HasRoles;

final class Team extends Model
{
    use HasRoles;

    public $timestamps = false;

    protected $fillable = ['name'];
}
