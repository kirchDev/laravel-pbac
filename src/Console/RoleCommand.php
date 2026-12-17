<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use KirchDev\Pbac\PbacManager;
use KirchDev\Pbac\Support\PbacConnection;
use KirchDev\Pbac\Traits\HasRoles;

abstract class RoleCommand extends Command
{
    abstract protected function apply(Model $target, string $role, bool $global): void;

    protected function onlyForRole(): ?string
    {
        if (! $this->input->hasParameterOption('--only-for-role', true)) {
            return null;
        }
        $role = $this->option('only-for-role');
        if (! is_string($role) || $role === '') {
            throw new InvalidArgumentException('Pass a membership role name to --only-for-role.');
        }

        return $role;
    }

    public function handle(): int
    {
        $role = $this->stringArgument('role');
        $global = (bool) $this->option('global');
        $type = $this->option('context-type');
        $id = $this->option('context-id');
        $context = null;
        if ($global && ($type !== null || $id !== null) || ! $global && (! is_string($type) || ! is_string($id))) {
            $this->components->error('Pass --global or both --context-type and --context-id.');

            return self::FAILURE;
        }
        if (is_string($type) && is_string($id)) {
            $class = Relation::getMorphedModel($type) ?? $type;
            if (is_subclass_of($class, Model::class)) {
                $model = new $class;
                $context = $this->exactMatches($model, $model->getKeyName(), $id)->first();
            }
            if ($context === null) {
                $this->components->error("Context [{$type}:{$id}] could not be found.");

                return self::FAILURE;
            }
        }

        $target = $this->resolveTarget($this->stringArgument('identifier'));

        if ($target === null) {
            return self::FAILURE;
        }

        try {
            app(PbacManager::class)->inContext($context, fn () => $this->apply($target, $role, $global));
        } catch (InvalidArgumentException $exception) {
            // HasRoles refuses to resolve a role across scopes; surface that as an
            // exit code rather than a stack trace.
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->renderRoles($target);

        return self::SUCCESS;
    }

    /**
     * Print the target's role set as it stands after the change — the verification
     * a bootstrap invocation needs without a separate list command.
     */
    private function renderRoles(Model $target): void
    {
        $roles = $this->currentRoles($target);

        if ($roles === []) {
            $this->components->info('No roles assigned.');

            return;
        }

        $rows = [];

        foreach ($roles as $role) {
            $name = (string) $role->getAttribute('name');

            $type = $role->getAttribute('context_type');
            $rows[] = [$name, $type === null ? 'global' : $type.':'.$role->getAttribute('context_id')];
        }

        $this->table(['Role', 'Scope'], $rows);
    }

    /**
     * resolveTarget() has already rejected targets without the HasRoles trait; the
     * method_exists guard is what carries that guarantee across the call boundary.
     *
     * @return list<Model>
     */
    private function currentRoles(Model $target): array
    {
        if (! method_exists($target, 'roles')) {
            return [];
        }

        $relation = $target->roles();

        if (! $relation instanceof MorphToMany) {
            return [];
        }

        $relation->getQuery()->useWritePdo();

        return array_values($relation->get()->all());
    }

    private function stringArgument(string $key): string
    {
        $value = $this->argument($key);

        return is_string($value) ? $value : '';
    }

    private function resolveTarget(string $identifier): ?Model
    {
        $class = $this->resolveTargetModelClass();

        if ($class === null) {
            return null;
        }

        $instance = PbacConnection::bindImplicit(new $class);
        if (! PbacConnection::matches($instance)) {
            $this->components->error("Target model [{$class}] must use the PBAC connection.");

            return null;
        }

        $column = $this->option('column');
        $column = is_string($column) && $column !== '' ? $column : $instance->getKeyName();

        $matches = $this->exactMatches($instance, $column, $identifier);

        if ($matches->count() > 1) {
            $this->components->error("Identifier [{$identifier}] is ambiguous on column [{$column}] of [{$class}]. Narrow it down.");

            return null;
        }

        $target = $matches->first();

        if ($target === null) {
            $this->components->error("No [{$class}] found with [{$column}] = [{$identifier}].");

            return null;
        }

        return $target;
    }

    /** @return Collection<int, Model> */
    private function exactMatches(Model $model, string $column, string $identifier): Collection
    {
        $attribute = Str::afterLast($column, '.');

        try {
            // The database can return equivalent spellings before an exact match.
            return $model->newQuery()->useWritePdo()->where($column, $identifier)->cursor()
                ->filter(function (Model $candidate) use ($attribute, $identifier): bool {
                    $value = $candidate->getRawOriginal($attribute);

                    return is_scalar($value) && (string) $value === $identifier;
                })
                ->take(2)
                ->values()
                ->collect();
        } catch (QueryException $exception) {
            // Strict drivers can reject a value before returning candidates.
            if (! str_starts_with((string) $exception->getCode(), '22')) {
                throw $exception;
            }

            return collect();
        }
    }

    /**
     * Resolution order: --model, then pbac.models.default_model, then the default
     * guard's auth provider model. The auth binding is deliberately the fallback,
     * not the primary path.
     *
     * @return class-string<Model>|null
     */
    private function resolveTargetModelClass(): ?string
    {
        $candidate = $this->targetModelCandidate();

        if ($candidate === null) {
            $this->components->error('Unable to determine the target model. Set pbac.models.default_model, configure an auth provider model, or pass --model=\\App\\Models\\User.');

            return null;
        }

        if (! class_exists($candidate) || ! is_subclass_of($candidate, Model::class)) {
            $this->components->error("Target model [{$candidate}] is not an Eloquent model class.");

            return null;
        }

        if (! in_array(HasRoles::class, class_uses_recursive($candidate), true)) {
            $this->components->error("Target model [{$candidate}] does not use the ".HasRoles::class.' trait, so roles cannot be assigned to it.');

            return null;
        }

        return $candidate;
    }

    private function targetModelCandidate(): ?string
    {
        $explicit = $this->option('model');

        if (is_string($explicit) && $explicit !== '') {
            return $explicit;
        }

        $configured = config('pbac.models.default_model');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $guard = config('auth.defaults.guard');
        $provider = config('auth.guards.'.$guard.'.provider');
        $model = config('auth.providers.'.$provider.'.model');

        return is_string($model) && $model !== '' ? $model : null;
    }
}
