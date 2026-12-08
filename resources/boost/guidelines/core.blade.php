# Laravel PBAC

`kirchdev/laravel-pbac` adds policy-based access control: roles, permissions, model contexts,
native `Gate` integration and a request-scoped decision cache. Everything is configured in
`config/pbac.php`.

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
- Registered access policies run on every check, including for guests. A denial takes priority over
  any policy allowance or role grant. For an ability without a `Permission` row, only denials from
  all-permission entries apply. If none denies, Laravel handles the unknown ability when both
  `manage_existing_permissions_only` and `fallback_to_laravel_gates` are enabled.

## Model contexts
- Use `Pbac::inContext($project, fn () => $user->can('posts.update', $post))` for one block, or `Pbac::setContext($project)` for the request. Each change resets the decision cache.
- Create scoped roles with the persisted context model, for example `$roleModel::findOrCreate('editor', $project)`. Pass that context when assigning the role, or make it active. Pass `global: true` to mutate global assignments.
- Implement `KirchDev\Pbac\Contracts\HasPbacContext` on records that have an owning context. Return that model from `pbacContext()`.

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
