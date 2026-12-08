<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Contracts;

use Illuminate\Database\Eloquent\Model;

interface HasPbacContext
{
    public function pbacContext(): ?Model;
}
