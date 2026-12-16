<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Contracts;

use Illuminate\Database\Eloquent\Model;

interface HasPbacContext
{
    /** @return Model|list<Model|null>|null */
    public function pbacContext(): Model|array|null;
}
