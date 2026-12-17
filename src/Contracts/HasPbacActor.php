<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Contracts;

use Illuminate\Database\Eloquent\Model;

interface HasPbacActor
{
    /** Return the persisted model to authorize through Laravel's Gate. */
    public function pbacActor(): Model;
}
