<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use KirchDev\Pbac\Traits\HasRoles;

final class SoftDeletingTeam extends Model
{
    use HasRoles, SoftDeletes;

    protected $table = 'teams';

    public $timestamps = false;

    protected $fillable = ['name'];
}
