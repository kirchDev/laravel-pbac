<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use KirchDev\Pbac\Migrations\PreparesRoleContexts;
use KirchDev\Pbac\Migrations\UsesPbacConnection;

return new class extends Migration
{
    use PreparesRoleContexts;
    use UsesPbacConnection;

    /** @var class-string<Model>|null Set in the published migration before upgrading scoped roles. */
    public ?string $legacyContextModel = null;

    public string $legacyScopeColumn = 'organisation_id';

    private function migrateRoleContexts(): void
    {
        $roles = config('pbac.table_names.roles', 'roles');
        $scope = $this->legacyColumn($roles);
        if ($scope === null) {
            return;
        }
        $this->ensureLegacyColumnCanBeRemoved($scope);
        $scoped = $this->database()->table($roles)->useWritePdo()->whereNotNull($scope);
        $hasScopedRoles = $scoped->exists();
        if ($hasScopedRoles && ! is_subclass_of($this->legacyContextModel ?? '', Model::class)) {
            throw new RuntimeException('Set legacyContextModel to the organisation model in the published migration.');
        }
        $conflicts = $this->conflictingGlobalNames($roles, $scope);
        if ($conflicts !== []) {
            throw new RuntimeException('Conflicting roles: '.implode(', ', $conflicts));
        }
        $columnToDrop = $this->prepareLegacyRoleScope($roles, $scope);
        $this->addRoleContext($roles);
        if ($hasScopedRoles && $this->legacyContextModel !== null) {
            /** @var literal-string $original Grammar-quoted legacy column verified against the schema. */
            $original = $this->database()->getQueryGrammar()->wrap($columnToDrop);
            $this->database()->table($roles)->whereNotNull($columnToDrop)->update([
                'context_type' => (new $this->legacyContextModel)->getMorphClass(),
                'context_id' => $this->database()->raw($original),
            ]);
        }
        $this->finishRoleScope($roles, $columnToDrop);
    }

    private function legacyColumn(string $roles): ?string
    {
        $indexed = $this->indexedOrganisationColumn($roles);
        $relocated = null;
        foreach (['context_type', 'context_id'] as $name) {
            $relocated = $this->relocatedScope($roles, $name);
            if ($relocated !== null) {
                $indexed = $name;
                break;
            }
        }
        $candidates = $indexed === null ? $this->unindexedLegacyColumns($roles) : [$indexed];
        foreach ($candidates as $candidate) {
            if ($this->sameColumn($candidate, $this->legacyScopeColumn)) {
                return $relocated ?? $candidate;
            }
        }
        if ($candidates !== []) {
            throw new RuntimeException('Set legacyScopeColumn to the original organisation foreign key name in the published migration.');
        }

        return null;
    }

    public function down(): void
    {
        throw new RuntimeException('Restoring organisation-specific roles and their original identifiers requires a backup.');
    }
};
