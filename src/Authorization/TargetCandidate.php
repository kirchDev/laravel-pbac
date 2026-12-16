<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Authorization;

use KirchDev\Pbac\Support\ModelIdentifier;

final readonly class TargetCandidate
{
    public function __construct(public ModelIdentifier $target, public ?ModelIdentifier $context) {}
}
