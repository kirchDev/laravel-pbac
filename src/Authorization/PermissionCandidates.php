<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Authorization;

use KirchDev\Pbac\Support\ModelIdentifier;

final readonly class PermissionCandidates
{
    /**
     * @param  list<ModelIdentifier>  $contexts
     * @param  list<TargetCandidate>  $targets
     */
    public function __construct(
        public bool $managed,
        public bool $global,
        public array $contexts,
        public array $targets,
        public bool $requiresInspection,
    ) {}
}
