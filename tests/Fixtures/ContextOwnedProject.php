<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Contracts\HasPbacContext;

final class ContextOwnedProject extends Model implements HasPbacContext
{
    protected $table = 'projects';

    public ?Model $ownerContext = null;

    public function pbacContext(): ?Model
    {
        return $this->ownerContext;
    }
}
