<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Contracts\HasPbacContext;
use Throwable;

final class ContextOwnedProject extends Model implements HasPbacContext
{
    protected $table = 'projects';

    /** @var Model|list<Model|null>|null */
    public Model|array|null $ownerContext = null;

    public ?Throwable $contextFailure = null;

    public function pbacContext(): Model|array|null
    {
        if ($this->contextFailure !== null) {
            throw $this->contextFailure;
        }

        return $this->ownerContext;
    }
}
