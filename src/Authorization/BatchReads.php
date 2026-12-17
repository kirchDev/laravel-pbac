<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Authorization;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use KirchDev\Pbac\Queries\RolePermissionQuery;
use KirchDev\Pbac\Support\ModelIdentifier;
use stdClass;
use Throwable;

/** @internal */
final class BatchReads
{
    private bool $permissionResolved = false;

    private ?Model $permission = null;

    /** @var array{array<int|string, stdClass>, bool}|null */
    private ?array $policies = null;

    private ?Throwable $policyFailure = null;

    /** @var Collection<string, Collection<int, stdClass>>|null */
    private ?Collection $grants = null;

    public function __construct(
        private readonly mixed $actor,
        private readonly string $ability,
        private readonly PermissionResolver $permissions,
        private readonly PolicyEvaluator $evaluator,
        private readonly RolePermissionQuery $roles,
    ) {}

    public function permission(): ?Model
    {
        if (! $this->permissionResolved) {
            $this->permission = $this->permissions->resolve($this->ability);
            $this->permissionResolved = true;
        }

        return $this->permission;
    }

    /** @return array{array<int|string, stdClass>, bool} */
    public function policies(): array
    {
        if ($this->policyFailure !== null) {
            throw $this->policyFailure;
        }

        try {
            return $this->policies ??= $this->evaluator->prepare($this->actor, $this->permission(...));
        } catch (Throwable $failure) {
            $this->policyFailure = $failure;

            throw $failure;
        }
    }

    /**
     * @param  array<string, ModelIdentifier>  $activeIds
     * @return iterable<stdClass>
     */
    public function grants(Model $actor, Model $permission, ?ModelIdentifier $target, array $activeIds): iterable
    {
        $this->grants ??= $this->roles->grantsFor($actor, $permission, $activeIds)->groupBy(
            static fn (stdClass $row): string => $row->target_type === null ? '' : ModelIdentifier::keyFor($row->target_type, $row->target_id),
            preserveKeys: true,
        );
        $untargeted = $this->grants->get('') ?? collect();
        $targeted = $target === null ? null : $this->grants->get($target->key());

        return $targeted === null ? $untargeted : $untargeted->union($targeted)->sortKeys();
    }
}
