# Laravel PBAC

`kirchdev/laravel-pbac` adds policy-based access control: roles, permissions, model contexts,
native `Gate` integration and a request-scoped decision cache. Everything is configured in
`config/pbac.php`.

Use the `pbac-development` skill for role grants, context-scoped checks and Gate fallback.

## Setup order (do not reorder)
- Publish the config first: `{{ $assist->artisanCommand('vendor:publish --tag=pbac-config') }}`.
- Set `pbac.keys.*` (`id` / `uuid` / `ulid`) in it now — the migrations read the config at run time
  and bake the key types into the schema, so this has to happen before the `migrate` below.
  Changing them afterwards needs an application-owned migration.
- The package ships migrations but never loads them. Publish them once, then migrate:
  `{{ $assist->artisanCommand('vendor:publish --tag=pbac-migrations') }}` and
  `{{ $assist->artisanCommand('migrate') }}`.
- Add the `KirchDev\Pbac\Traits\HasRoles` trait to the authorizable model (usually `User`).

## Checking abilities
- Check through Laravel: `$user->can('posts.update')`, `Gate::allows(...)`, `Gate::inspect(...)`.
  PBAC answers via a `Gate::before` hook. Never read `model_has_roles` / `role_has_permissions`
  directly to decide access. Use `permissionNames()` to report role grants.
- A login can implement `KirchDev\Pbac\Contracts\HasPbacActor` and return a persisted Eloquent
  model from `pbacActor()`. PBAC resolves it once per Gate check and uses it for roles,
  policies and conditions. Native Laravel checks keep the login user. Resolution failures
  are reported to Laravel and appear as `pbac.actor_resolution_failed` when PBAC must decide.
- Registered access policies run on every check, including for guests. A denial takes priority over
  any policy allowance or role grant, including denials scoped to a context that is only active
  or only named by the record. For an ability without a `Permission` row, only denials from
  all-permission entries apply. If none denies, Laravel handles the unknown ability when both
  `manage_existing_permissions_only` and `fallback_to_laravel_gates` are enabled.

## Model contexts
- Use `Pbac::inContext([$team, $project], fn () => $user->can('posts.update', $post))` for one block. Both `inContext()` and `setContext()` accept a model, a list of models or `null`. Each change resets the decision cache.
- Create scoped roles with the persisted context model, for example `$roleModel::findOrCreate('editor', $project)`. When several contexts are active, pass one explicitly for changes to assignments and for `hasRole()`. Pass `global: true` to select global roles.
- Implement `KirchDev\Pbac\Contracts\HasPbacContext` on records that have owning contexts. Return one persisted model, a list of persisted models and optional `null` entries, or `null` from `pbacContext()`. Scoped role grants and policy allowances require a matching active and record context. PBAC skips `null` entries and leaves global grants available when the record has no owners.
- A failure identifying an active context or resolving a target's owners denies a managed check with `pbac.context_resolution_failed` and goes through Laravel's exception reporting. Eager-load owner relations before checking a collection with strict lazy loading enabled.
- Policies, conditions and `permissionNames()` use active contexts whose Eloquent `exists` flag is true. `Pbac::currentContexts()` returns the original list. An unsaved target has no identity for targeted grants and still reaches policies, conditions and `pbacContext()`.

## Extending it
- Resolve the models through `config('pbac.models.role')`, `...permission`, `...role_assignment`,
  `...role_permission` — all four are swappable. Never `new`, `::query()` or `::find()` on
  `KirchDev\Pbac\Models\*`: the application's own subclass carries its key generation, casts and
  model events, and an application without a morph map stores the class it resolved, so a role
  assignment written through the packaged class names a different class than every row beside it
  and quietly stops resolving — with nothing raised anywhere.
- That rule is about resolution, not about type declarations. A type-hint or a `@param`/`@return`
  constructs nothing, and an application's subclass satisfies a hint on the packaged class, so
  neither needs changing. Narrow one where the generics carry the type: declare
  `{{ '@'.'use' }} HasRoles<Role, RoleAssignment>` on the authorizable, and
  `{{ '@'.'extends' }} Role<Permission, RolePermission>` on a model override, naming your own
  classes — `roles()` and `permissions()` then keep them. Never add an annotation purely
  to narrow a type.
- Bind any PBAC-adjacent service as `scoped`, not `singleton` (Octane keeps workers alive), and let
  it implement `KirchDev\Pbac\Contracts\Resettable` when it caches anything per request.
