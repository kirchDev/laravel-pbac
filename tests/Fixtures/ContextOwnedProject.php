<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Contracts\HasPbacContext;

final class ContextOwnedProject extends Model implements HasPbacContext
{
    protected $table = 'projects';

    /** @var Model|list<Model>|null */
    public Model|array|null $ownerContext = null;

    public function pbacContext(): Model|array|null
    {
        return $this->ownerContext;
    }
}
