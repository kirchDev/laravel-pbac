---
name: pbac-development
description: 'Work with kirchdev/laravel-pbac: define roles and permissions, run context-scoped authorization checks, understand the Gate fallback, and test all of it.'
---

# PBAC development

Use this when defining roles or permissions, wiring authorization checks, adding multi-tenant
scoping, or debugging why a check returned what it did in an application that uses
`kirchdev/laravel-pbac`. Skip this skill when formatting a date in a Blade view.

## Defining roles and permissions

Roles and permissions are plain Eloquent models. Resolve the classes through config so a host
application that swapped them keeps working — that rule is about resolution (`new`, `::query()`,
`::find()`), not about type declarations, which construct nothing and need no change. Where the
sharper type is worth having, name your own classes in the generics: `@use HasRoles<Role,
RoleAssignment>` on the authorizable and `@extends Role<Permission, RolePermission>` on a model
override, and `roles()` and `permissions()` keep them.

Test a project-scoped grant in Pest. In both Pest examples, put the `use` statement at
the top of the file and run the remaining lines inside a test.

```php
use KirchDev\Pbac\Facades\Pbac;

// Use a persisted $user and $project with no other grants or policies for posts.update.
expect(Pbac::currentContexts())->toBe([]);

$roleClass = config('pbac.models.role');
$role = $roleClass::findOrCreate('editor', $project);
$role->givePermissionTo('posts.update');
$user->assignRole($role, context: $project);

expect(Pbac::inContext($project, fn () => $user->can('posts.update')))->toBeTrue();
expect($user->can('posts.update'))->toBeFalse();
```

- `Role::givePermissionTo()` / `revokePermissionTo()` / `hasPermissionTo()` take a `Permission` or a
  permission name, plus an optional `?Model $target` for a grant that only applies to one record.
  Only `givePermissionTo()` creates a missing permission by name. `hasPermissionTo()` returns
  `false` for a missing name, and `revokePermissionTo()` leaves the role as it is.
- Role and permission names can be PHP enums, for example `givePermissionTo(Ability::UpdatePosts)` and
  `assignRole(RoleName::Editor, context: $project)`. A backed enum stands for its value, another enum for its case name.
- Assignment happens on the authorizable side, through `HasRoles`: `assignRole`, `assignRoles`,
  `removeRole`, `removeRoles`, `syncRoles`, `hasRole`, `roles()`, `permissionNames()`.
- Bootstrapping the first administrator is a data operation, not a migration. The package ships
  `pbac:role:assign` and `pbac:role:revoke` for it:

```bash
php artisan pbac:role:assign 1 superadmin --global
php artisan pbac:role:assign ops@example.com owner --context-type='App\Models\Organisation' --context-id=42 --column=email
php artisan pbac:role:revoke 1 superadmin --global
```

Pass `--global` or both context options.

## Checking abilities

Always go through Laravel's authorization layer:

```php
$user->can('posts.update');
Gate::allows('posts.update');
Gate::allows('posts.update', $post);   // target-scoped grant
Gate::inspect('posts.update');         // Response, with the reason of a denial as message()
```

For applications that keep roles on a `Person`, implement
`KirchDev\Pbac\Contracts\HasPbacActor` on the login. Return the persisted person from
`pbacActor(): Model`. PBAC resolves one model per Gate check and uses it for role grants,
policies, conditions, cache keys and decision logs. Laravel's own checks keep the login.
Direct authorizer calls and `HasRoles` methods use the actor they were called with or on.
Laravel reports a resolution failure and PBAC denies with `pbac.actor_resolution_failed`
when it must decide. An unknown ability still follows the configured fallback when no
enabled all-permissions policy applies.

PBAC evaluates applicable access policies on every Gate check, including for guests. Any denial
wins. A policy can allow a managed permission for a guest or an Eloquent model, even without a role.
If policies leave the decision open, PBAC checks roles through `RolePermissionQuery`. Permission
lookups and direct, unconditional decisions can be cached outside database transactions.
Use `permissionNames()` to report untargeted role grants across active contexts and globally. An access policy can deny a listed ability or allow an unlisted one.

## The Gate fallback (the part that surprises people)

An all-permission policy can deny an ability with no matching `Permission` row. Otherwise the
configured fallback determines whether Laravel continues to its own gates and policies.

| Config                                       | Effect                                                                                                      |
| :------------------------------------------- | :---------------------------------------------------------------------------------------------------------- |
| `pbac.gate.enabled`                          | `false` disables the Gate integration.                                                                      |
| `pbac.gate.before_hook_enabled`              | `false` skips registration of the `Gate::before` hook.                                                      |
| `pbac.gate.manage_existing_permissions_only` | `true` leaves unknown abilities unmanaged unless an all-permission policy denies them. `false` denies them. |
| `pbac.gate.fallback_to_laravel_gates`        | `true` passes unmanaged abilities to Laravel. `false` denies them.                                          |

Check the same ability before and after creating its permission. Once PBAC manages it,
a denial is final even for a user the native gate would allow.

```php
use Illuminate\Support\Facades\Gate;

// Use two persisted users ($user and $other) with no applicable PBAC policies.
$permissionClass = config('pbac.models.permission');
expect($permissionClass::query()->where('name', 'reports.export')->exists())->toBeFalse();

config([
    'pbac.gate.manage_existing_permissions_only' => true,
    'pbac.gate.fallback_to_laravel_gates' => true,
]);

Gate::define('reports.export', fn ($actor) => $actor->is($user));
expect($user->can('reports.export'))->toBeTrue();
expect($other->can('reports.export'))->toBeFalse();

$permissionClass::findOrCreate('reports.export');
expect($user->can('reports.export'))->toBeFalse();
```

If a Laravel policy stops firing, check for a `Permission` row with the same ability name.
When a Laravel policy delegates to PBAC, keep its outer ability out of the permissions table.
Have the Laravel policy activate the record's own contexts with `Pbac::inContext()` and check
a separate PBAC permission with the record as the target.

## Context-scoped checks

```php
Pbac::inContext([$team, $project], fn () => $user->can('posts.update', $post));
$user->assignRole('editor', context: $project);
$user->assignRole('support', global: true);
```

- Create a scoped role with `$roleModel::findOrCreate('editor', $project)`. It belongs to that project. Other projects may give their own editor roles different permissions. Global roles count in every context.
- `Pbac::setContext()` and `Pbac::inContext()` accept one model, a list of models or `null`. `Pbac::currentContexts()` returns a deduplicated list. `inContext()` clears the decision cache on entry and exit and restores the previous list when the callback completes or throws.
- With multiple active contexts, pass an explicit `context:` to assign, remove, sync or check a role with `hasRole()`. Use `global: true` to select global roles.
- A record implementing `KirchDev\Pbac\Contracts\HasPbacContext` can return one persisted model, a list of persisted models and optional `null` entries, or `null` from `pbacContext()`. Scoped role grants and policy allowances must match both an active context and one of the record's contexts. PBAC skips `null` entries and leaves global grants available when the record has no owners.
- Return all applicable persisted owners in one flat list. PBAC reads the record's `pbacContext()` once per check and does not follow owners' contexts. Include `$this` and make it active when roles bound to the record should count.
- Eager-load all owner relations before authorization, especially for lists.
- A scoped policy denial can apply when its context is active, when the record names the context or when the record is the context itself. Conditions and policies receive the full active context list as `array $contexts`.

## Debugging a decision

Every decision has a reason and a trace. Read them right after the check:

```php
$response = Gate::inspect('posts.update', $post);
$response->message();                        // 'pbac.no_matching_role_permission' | …

Pbac::lastDecision()?->trace()->formatted(); // 'role_permission_query(allowed=1, targeted=1) → …'
Pbac::lastDecision()?->trace()->visible();   // structured entries
```

The `Response` carries the reason only for a denial. The unredacted trace
shows the granting context's morph type and ID. In production the trace
context is redacted by default; `Pbac::withUnredactedTrace(fn () => ...)` lifts that for one block.
`pbac.trace.log.enabled` writes decisions to the logger instead; `trace.log.on` picks `deny`
(default) or `all`.

`pbac.context_resolution_failed` and the `context_resolution_failed` trace step indicate a
failure identifying an active context or resolving the target's owning contexts. Laravel
receives the original exception. Eager-load the relations used by `pbacContext()` before
checking a collection with strict lazy loading enabled. Checks skip active instances
whose Eloquent `exists` flag is false. Unsaved targets still reach callbacks and can
match untargeted grants.

## Testing

- Write feature tests against the real `Gate`, not against the query object — the `Gate::before`
  hook is part of the behaviour under test.
- Create the roles and permissions the test needs, assign, then assert `$user->can(...)`.
- For a context-scoped assertion, wrap it in `Pbac::inContext()` and assert the
  negative case outside the scope too — that is where cache bleed would show up.
- `assignRole`, `removeRole`, `syncRoles`, `givePermissionTo` and `revokePermissionTo` clear the
  decision cache even when Eloquent events are muted. The `saved` and `deleted` events on roles,
  permissions and role-permission pivots also clear it. A relationship attachment that saves a new
  pivot fires its model events. Raw pivot writes bypass these events and can leave cached decisions
  stale. Conditional grants are evaluated on every check.
- Deleting a `Role` or `Permission` cascades to the pivot tables. Deleting a `HasRoles` model through
  Eloquent removes its assignments and the roles and policies of its context. Bulk deletes, quiet
  deletes and raw SQL do **not** (the morph side has no foreign key), so clean up in the same transaction.
