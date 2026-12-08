<div align="center">

# 🛡️ laravel-pbac

**Policy-based access control for Laravel — roles, permissions, multi-tenant scoping, decision tracing, and native `Gate` integration.**

[![Latest Version on Packagist](https://img.shields.io/packagist/v/kirchdev/laravel-pbac.svg?style=flat-square&color=4f46e5)](https://packagist.org/packages/kirchdev/laravel-pbac)
[![Total Downloads](https://img.shields.io/packagist/dt/kirchdev/laravel-pbac.svg?style=flat-square&color=4f46e5)](https://packagist.org/packages/kirchdev/laravel-pbac)
[![Tests](https://img.shields.io/github/actions/workflow/status/kirchDev/laravel-pbac/ci.yml?branch=main&style=flat-square&label=tests)](https://github.com/kirchDev/laravel-pbac/actions/workflows/ci.yml)
[![PHP Version](https://img.shields.io/packagist/dependency-v/kirchdev/laravel-pbac/php?style=flat-square&color=8993be)](https://packagist.org/packages/kirchdev/laravel-pbac)
[![Laravel Version](https://img.shields.io/packagist/dependency-v/kirchdev/laravel-pbac/illuminate%2Fsupport?style=flat-square&label=laravel&color=ff2d20)](https://packagist.org/packages/kirchdev/laravel-pbac)
[![License: MIT](https://img.shields.io/packagist/l/kirchdev/laravel-pbac.svg?style=flat-square&color=10b981)](LICENSE)

**Looking for Laravel for Rust or Laravel for Go?** → [laravel-rust-pbac](https://github.com/kirchDev/laravel-rust-pbac) · [laravel-go-pbac](https://github.com/kirchDev/laravel-go-pbac)

</div>

---

```php
Pbac::inContext($org, fn () => $user->can('members.invite')); // ✅
```

That's it. Tenant-aware authorization in one line, native Laravel `Gate` semantics, no manual scope plumbing.

## 📦 Installation

Supported databases are SQLite, PostgreSQL, MySQL and MariaDB.

```bash
composer require kirchdev/laravel-pbac
```

Optionally publish the config:

```bash
php artisan vendor:publish --tag=pbac-config
```

Publish and run the migrations. This one-time publish is **required** — the package ships the
migrations but never loads them, so nothing reaches your schema until you have a copy of your own:

```bash
php artisan vendor:publish --tag=pbac-migrations
php artisan migrate
```

> [!IMPORTANT]
> Set `pbac.keys.*` in the published config **before** you run `migrate` — the migrations read that
> config at run time and bake the key types into the schema.

## 🚀 Quick start

Add the `HasRoles` trait to whichever model should be authorizable:

```php
use Illuminate\Foundation\Auth\User as Authenticatable;
use KirchDev\Pbac\Traits\HasRoles;

class User extends Authenticatable
{
    use HasRoles;
}
```

Create roles, attach permissions, assign, check:

```php
use KirchDev\Pbac\Models\{Permission, Role};

$role = Role::create(['name' => 'editor']);
$role->permissions()->attach(
    Permission::create(['name' => 'posts.update'])
);

$user->assignRole($role, global: true);

$user->can('posts.update');     // ✅ true
Gate::allows('posts.update');   // ✅ true (same plumbing)
Gate::inspect('posts.update');  // ✅ Response with trace (if enabled)
```

## ✨ Features

- **🎭 Roles & permissions** — plain Eloquent models you can swap out for your own (UUID / ULID / int keys).
- **🏢 Model contexts** — scope assignments to a project, team or another Eloquent model.
- **🚪 Native `Gate` integration** — `$user->can()`, `Gate::allows()`, `Gate::inspect()` all Just Work, with fallback to native Laravel gates.
- **⚡ Per-request decision cache** — direct, unconditional decisions are reused within a request. Permission lookups and role checks bypass the request cache during a database transaction. Inherited access rechecks the holder on each call.
- **🔍 Decision trace** — opt-in audit trail of _why_ a check returned what it did. Redacted in production by default.
- **🚀 Octane-aware** — optional reset listeners on `RequestTerminated`, `TaskTerminated`, `TickTerminated`. No stale state across requests.
- **🧰 Heavy configuration** — model / table / column / key types all overridable. UUID setups supported out of the box.
- **🧪 Library-grade** — Pest 5 + Testbench, no host app needed.

## 🏢 Multi-tenant authorization

A role is global or belongs to one persisted context model. The same role name can have different permissions in different projects. Each scoped role stores the model’s morph type and ID. Both are fixed at creation. Direct writes through `Role::query()->update()`, `upsert()` or `DB::table()` bypass the model check and can change the scope of every assignment of that role. Create a new role for another context.

```php
use App\Models\Project;
use KirchDev\Pbac\Facades\Pbac;

$roles = config('pbac.models.role');
$roles::findOrCreate('editor', $project)->givePermissionTo('posts.update');
$user->assignRole('editor', context: $project);

Pbac::inContext($project, fn () => $user->can('posts.update', $post));
Pbac::inContext([$team, $organisation], fn () => $user->can('posts.update', $post));
Pbac::setContext($project); // until the context changes or the request ends
$user->syncRoles(['editor']); // replaces assignments in this project
Pbac::setContext(null);
```

An authorization check can use a role from any active context. Global roles count in every check. Pass a model, a list of models, or `null` to `inContext()` or `setContext()`. `Pbac::currentContexts()` returns the active models in a consistent order with duplicates removed. Entering and leaving `inContext()` resets the decision cache and restores the previous set even when a callback throws.

Pass each context once. Copies of the same context count as one when their current raw attribute keys, values and types match, regardless of key order. The comparison includes unsaved edits and treats a missing column from a partial select as a difference. PBAC uses the supplied attributes without reloading the model and ignores loaded relations when comparing copies. Policies and conditions should load any relations they need explicitly, regardless of which relations are already loaded.

If copies differ, `setContext()` and `inContext()` throw an `InvalidArgumentException` and leave the previous contexts active. The `inContext()` callback runs only after the new contexts pass validation.

Role assignment, removal, syncing and `hasRole()` use one scope. When multiple contexts are active, pass `context: $project` to select a scope explicitly or `global: true` to select global roles. Omitting both in that case makes a mutation throw and `hasRole()` return false.

A target model can implement `KirchDev\Pbac\Contracts\HasPbacContext` and return its owning models from `pbacContext(): Model|array|null`. Only roles in the intersection of the active and record contexts can grant scoped access. Returning `null` or an empty list leaves global grants available. Models without the interface accept grants from any active context.

### Conditional permissions

Register application condition classes by name in the `conditions` array of `config/pbac.php`. Each class implements `KirchDev\Pbac\Contracts\PermissionCondition`. Laravel resolves it from the container for each check.

```php
namespace App\Authorization;

use App\Models\Post;
use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Contracts\PermissionCondition;

final class OwnsRecord implements PermissionCondition
{
    public function allows(Model $user, Model $permission, array $contexts, Model $record): bool
    {
        return $record instanceof Post && $record->author()->is($user);
    }
}
```

```php
// config/pbac.php
'conditions' => ['owns-record' => App\Authorization\OwnsRecord::class],
```

```php
$editor->givePermissionTo('posts.update', when: 'owns-record');
$user->can('posts.update', $post);
```

Each matching role can grant access independently. A missing record, unavailable condition or exception makes that grant inapplicable. Conditions receive the full active context list, including contexts outside the record's scopes. `permissionNames()` reports role grants that apply without a record across all active contexts and globally.

Use `givePermissionTo()` and `revokePermissionTo()`, or `attach()`, `sync()`, `toggle()` and `detach()` on `Role::permissions()` or `Permission::roles()`. Repeating the same grant and condition leaves it unchanged. To change a grant’s role, permission, target or condition, revoke the original grant and grant it again. Other custom pivot attributes can be updated through the relationship.

Call `sync()`, its variants, and `toggle()` on an unfiltered relationship. A pivot filter makes these methods throw before any write. Filtered reads and detaches are supported with `wherePivot()`. Using `detach()` with `orWherePivot()` is unsupported because Laravel leaves the alternatives ungrouped and can remove grants belonging to other roles.

Direct pivot-model changes (including `increment()` and `saveOrIgnore()`) and observers that modify a grant during a save are unsupported and only partially checked. Direct query writes such as `RolePermission::query()->update()`, `upsert()` and `DB::table()` bypass the grant checks.

### Policies independent of roles

An application policy implements `KirchDev\Pbac\Contracts\AccessPolicy`. Return `false` to deny, `true` to allow, or `null` to leave the decision to other policies and role grants. The actor is null for guests. Policies receive the full active context list. The final parameter carries the original Gate arguments, including a class name for a check such as `Gate::allows('create', Project::class)`.

```php
namespace App\Authorization;

use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Contracts\AccessPolicy;

final class ArchivedProject implements AccessPolicy
{
    public function decide(mixed $user, string $permission, array $contexts, ?Model $record, array $arguments): ?bool
    {
        return false; // The stored entry scopes this deny to an archived project and its write permissions.
    }
}
```

Register the class under a short name in `config/pbac.php`, then configure an entry using existing permission names.

```php
'policies' => ['archived-project' => App\Authorization\ArchivedProject::class],
```

```php
use KirchDev\Pbac\Facades\Pbac;

$id = Pbac::policies()->save(
    'archived-project',
    appliesTo: 'all',
    permissions: ['projects.update', 'projects.delete'],
    context: $project,
);
```

Choose `users`, `guests` or `all` for the audience. Omit the context for an entry that applies everywhere. Use `allPermissions: true` for every permission. An empty permission list on a selective entry matches nothing, including after its last linked permission is deleted. Calling `save()` creates a separate entry each time. Pass `id: $id` to replace an entry’s settings and permission links in one transaction. Its enabled state is preserved.

PBAC loads enabled policies and their permission links from the write connection once per request or queue job. It runs each applicable policy on every check before using a cached role decision. Policy changes through the package and permission renames or deletions through normal model writes take effect immediately in the same request. Concurrent changes to stored policies, roles or permissions may take effect on the next request. Inside a database transaction, each check reads the current policy list and bypasses the request caches.

Extend `KirchDev\Pbac\Models\Permission` when defining a custom permission model so quiet writes also take effect immediately. With a different base model, PBAC may see a change made with `saveQuietly()` or `deleteQuietly()` only on the next request.

Any matching denial takes precedence, including for administrators. A failure loading or running an applicable policy counts as a denial. A policy can grant a database permission to a guest or an Eloquent model, including a model with no roles. For an unknown ability, only denials from all-permission entries apply. The configured Laravel fallback handles the rest. With `manage_existing_permissions_only` disabled, an unknown ability stays denied.

A scoped denial applies when its context is active, when the record belongs to that context through `HasPbacContext`, or when the record is the context itself. A scoped allowance requires an active context. When a record implements `HasPbacContext`, it must also name that context. If a record without the interface shares the policy context's morph type, it must be that context. Context type and ID are case-sensitive. A policy can deny a permission listed by `permissionNames()` or allow one absent from the list. The decision trace records the scope of the policy that granted access.

Use `php artisan pbac:policy` to list entry IDs. Pass `--enable=ID` or `--disable=ID` to switch an entry, or `--delete=ID` to delete it and its permission links. Deletion asks for confirmation. Use `--force` in scripts. Each action works even if the policy class is missing. In PHP, use `Pbac::policies()->setEnabled($id, $enabled)` or `Pbac::policies()->delete($id)`.

Laravel runs `Gate::before` callbacks in registration order. A callback registered earlier can decide before PBAC runs. Code that performs no permission check is outside policy enforcement.

### Roles inherited through membership

Any role a user holds directly in a team makes them a member. A team using `HasRoles` can hold roles in another context and pass them to its members.

```php
$lead = $roles::findOrCreate('lead', $team);
$viewer = $roles::findOrCreate('viewer', $project)->givePermissionTo('projects.view');
$editor = $roles::findOrCreate('editor', $project)->givePermissionTo('projects.edit');

$user->assignRole($lead, context: $team);
$team->assignRole($viewer, context: $project);
$team->assignRole($editor, context: $project, onlyForRole: $lead);

Pbac::inContext($project, fn () => $user->can('projects.edit'));
```

All direct members inherit `viewer`. Only direct leads inherit this `editor` assignment. Inheritance stops after one level and applies only to roles held in a context. The decision trace records the granting role, its scope and its holder.

A role can have several assignments in one context. Pass `onlyForRole` to remove one restriction. Omitting it from `removeRole()` removes every assignment of that role in the selected context. To replace the complete set, pass plain roles and restricted entries to `syncRoles()`:

```php
$team->syncRoles([$viewer, ['role' => $editor, 'onlyForRole' => $lead]], context: $project);
```

Concurrent role changes serialize per holder. PostgreSQL repeatable-read transactions and MariaDB transactions using snapshot isolation can reject a change when their snapshot predates another assignment. Catch Laravel's `DeadlockException` outside the transaction and retry the entire callback with a bounded number of attempts so all its work sees a fresh snapshot.

## 🧰 Console commands

Bootstrapping the first administrator is a data operation, not a migration. Two always-registered commands cover it:

```bash
# Grant a global role
php artisan pbac:role:assign 1 superadmin --global

# Grant an organisation-bound role, looking the target up by email
php artisan pbac:role:assign ops@example.com owner --context-type='App\Models\Organisation' --context-id=42 --column=email

# Take it away again
php artisan pbac:role:revoke 1 superadmin --global
```

<details>
<summary>All command options</summary>

| Option                           | What it does                                                                                                     |
| :------------------------------- | :--------------------------------------------------------------------------------------------------------------- |
| `--global`                       | Target a global role.                                                                                            |
| `--context-type`, `--context-id` | Select a context by model class or morph alias and primary key.                                                  |
| `--only-for-role=ROLE`           | Restrict inheritance to this membership role. On revoke, remove just that restriction.                           |
| `--model`                        | Fully qualified target model class. Overrides `pbac.models.default_model` and the default guard's auth provider. |
| `--column`                       | Column to look the identifier up on. Defaults to the primary key.                                                |

</details>

> [!IMPORTANT]
> Supply `--global` or both context options.

Both commands write through the `HasRoles` trait, so they inherit its strict scope resolution and decision-cache reset; a target model that does not use the trait is rejected rather than written at pivot level. After the change they print the target's resulting role set, which is the verification a bootstrap call needs. An ambiguous `--column` lookup is refused rather than resolved to the first match.

## 🔍 Decision trace

Wondering _why_ a permission check returned what it did? Turn on tracing:

```php
// config/pbac.php
'trace' => [
    'enabled' => true,
    // null → auto: redact when APP_ENV=production AND APP_DEBUG=false
    // true|false → forced
    'redact' => null,
],
```

<details>
<summary>Structured logging of decisions</summary>

```php
// config/pbac.php
'trace' => [
    'log' => [
        'enabled' => false,           // structured logging via Laravel's logger
        'channel' => null,            // null = default channel
        'level' => 'info',
        'on' => 'deny',               // or 'all'
    ],
],
```

</details>

`Gate::inspect()` carries a denial's reason code via `Response::message()`; an allow carries none:

```php
$response = Gate::inspect('posts.update', $post);

$response->allowed();  // bool
$response->message();  // null on allow | 'pbac.no_matching_role_permission' | …
```

For the reason of every decision, allows included, and the human-readable trace, reach for the last decision through the `Pbac` facade:

```php
use KirchDev\Pbac\Facades\Pbac;

$user->can('posts.update', $post);

Pbac::lastDecision()?->reason();             // 'pbac.role_permission_allowed' | …
Pbac::lastDecision()?->trace()->visible();   // structured entries
Pbac::lastDecision()?->trace()->formatted();
// With the 'team' morph alias and an inherited grant:
// role_permission_grant(role_id=3, role=editor, holder_type=team, holder_id=7) → role_permission_query(allowed=1, targeted=1) → role_permission_allowed
```

<details>
<summary>Production redaction and the unredacted escape hatch</summary>

Production redacts trace context arrays by default (step names stay; values are stripped). Opt in to the full trace per request when you need it — e.g. for an admin debug route:

```php
Pbac::withUnredactedTrace(function () use ($user, $post) {
    $user->can('posts.update', $post);

    return Pbac::lastDecision()?->trace()->formatted(); // unredacted
});
```

</details>

## 🧹 Cascade behaviour on delete

| When you delete…                    | These rows go away automatically                                                            |
| :---------------------------------- | :------------------------------------------------------------------------------------------ |
| A `Role`                            | Permission grants, role assignments and assignments limited to it.                          |
| A `Permission`                      | Role grants and policy links referencing it.                                                |
| A `HasRoles` model through Eloquent | On hard deletion, its held assignments and the roles and policies belonging to its context. |

Inherited access requires a live holder on each check, including after a soft or bulk deletion. Restoring a soft-deleted team restores access through its retained assignments. Policies scoped to a soft-deleted context are also retained for restoration.

Bulk deletes, quiet deletes and raw SQL bypass Eloquent’s deletion callbacks. When hard-deleting holders this way, remove its `model_has_roles` rows by `model_type` and the configured model key in the same transaction. Delete rows in the configured `roles` and `policies` tables with its persisted `context_type` and `context_id` before reusing its ID. Foreign keys remove their assignments and permission links. Apply the same cleanup to context models that do not use `HasRoles`. Capture audit records before deletion.

In that transaction, also delete the holder’s row from `pbac_assignment_locks` (configurable via `pbac.table_names.assignment_locks`). Match its `holder` column to `hash('sha256', $morphType . "\0" . (string) $id)` using the holder’s morph class and persisted primary key.

## ⚙️ Configuration highlights

`config/pbac.php` is heavily parameterised — see the file for inline docs. Most common knobs:

| Key                              | What it controls                                                                                                            |
| :------------------------------- | :-------------------------------------------------------------------------------------------------------------------------- |
| `models.*`                       | Swap any of the 4 Eloquent models (Role / Permission / RoleAssignment / RolePermission).                                    |
| `table_names.*`                  | Override defaults if they collide with existing tables.                                                                     |
| `keys.*`                         | `id` / `uuid` / `ulid` for primary keys, model morphs, target morphs. Set **before** migrations.                            |
| `column_names.*`                 | Pivot and morph key column names (handy for UUID setups).                                                                   |
| `gate.fallback_to_laravel_gates` | Allow native gates to handle an unknown ability after applicable all-permission policies have had a chance to deny it.      |
| `trace.enabled`                  | Capture per-decision explanations. Redacted in prod by default.                                                             |
| `cache.*`                        | Reserved. Direct, unconditional role decisions use the request cache. Policies and conditions run on each applicable check. |
| `register_octane_reset_listener` | Reset scoped state at Octane worker boundaries.                                                                             |

## 🔁 Migrating from `spatie/laravel-permission`

Coming from `spatie/laravel-permission`? See the dedicated guide for schema, API,
and multi-tenancy differences and the built-in import command:
[docs/1.guides/1.migrate-from-spatie-laravel-permission.md](docs/1.guides/1.migrate-from-spatie-laravel-permission.md).

## ⬆️ Upgrading

### Upgrading from organisation roles

Fresh installations and 0.7 databases without organisation roles need only `php artisan vendor:publish --tag=pbac-migrations` and `php artisan migrate`. The normal migrations remove an empty legacy organisation column, including one with a custom name. On SQLite, removing a legacy organisation column requires version 3.35 or later.

A 0.7 database with organisation roles requires both publish tags.

1. Back up the database, put role and permission writes on hold, and keep the existing table names and key configuration until the upgrade completes. Keep the four migrations already published by 0.7.
2. Run `php artisan vendor:publish --tag=pbac-migrations` and `php artisan vendor:publish --tag=pbac-organisation-upgrade`. In the published `convert_organisation_roles_to_contexts` migration, set `$legacyContextModel` to your organisation model class. If you used a custom organisation foreign key, set `$legacyScopeColumn` to its name.
3. Run `php artisan migrate`. If a previous attempt stopped and named `pbac-organisation-upgrade`, publish and configure that tag and rerun `migrate`. The conversion sorts before the pending context schema migration in either publication order.
4. Each organisation role keeps its original ID, grants and assignments. The conversion stores its organisation on the role. For example, two organisations’ `editor` roles with IDs 4 and 5 keep their distinct IDs and permissions, alongside the global `editor` with ID 9.
5. Replace organisation resolver calls with `Pbac::setContext($model)` or `Pbac::inContext($model, $callback)`, update CLI invocations to use the context options above, and remove the old organisation configuration.

On MySQL and MariaDB, the identity migration makes morph aliases, string keys and condition names case-sensitive. Role names retain their column collation. If your application has foreign keys into PBAC’s string role or permission IDs, coordinate their conversion with the published migration. Package-owned references are converted together.

Version 0.7.2 shipped migrations 001–004. If you also published migrations from an intermediate `dev` build, check `php artisan migrate:status` before migrating or retrying a failed upgrade. For a pending `scope_role_assignments_to_contexts` (005), `add_role_inheritance` (006), `preserve_exact_model_identities` (008) or optional `convert_organisation_roles_to_contexts`, compare the published file with the current package source and apply its revisions under the existing filename, preserving your local customizations. If a stopped 005 already removed the organisation index, publish the organisation upgrade, set its original column name and model as described above, and rerun `migrate`.

<details>
<summary>Migrations are publish-only (breaking)</summary>

The service provider no longer calls `loadMigrationsFrom()`. The migrations reach your application
through publish tags, so you can review schema changes in your repository before deploying them.

Publish them once before your next deploy:

```bash
php artisan vendor:publish --tag=pbac-migrations
```

Published schema migrations receive application timestamps on their first publication. The
optional organisation conversion is ordered before the context schema migration, even when published later.

**If you already published migrations**, publishing keeps the existing copies under their original
filenames and adds newly shipped migrations.

**If you relied on the auto-load and never published**, this is a breaking change and needs a hand.
Your database already has the pbac tables, but recorded them under the package's own filenames —
the published copies carry generated ones, which Laravel reads as unrun. The next `migrate` would
try to create tables that already exist. Reconcile your `migrations` table with the published
filenames before that run.

</details>

## 🤝 Contributing

PRs welcome — branch off and target `dev`. Conventional Commits required (enforced via commitlint); husky lints and formats on `git commit`. `composer test` runs the suite via Testbench + in-memory SQLite — no host app required. Setup and the full set of checks: [CONTRIBUTING.md](CONTRIBUTING.md).

> [!TIP]
> Run `pnpm check:fix` (Node tooling) and `composer pint:fix` (PHP) before pushing — CI will catch what husky missed.

## 🛣️ Versioning

[Semantic Versioning](https://semver.org/) via [release-please](https://github.com/googleapis/release-please) — see [CHANGELOG.md](CHANGELOG.md).

## 📄 License

[MIT](LICENSE) © [Titus Kirch](https://github.com/TitusKirch/) / [IT-Dienstleistungen Titus Kirch](https://kirch.dev)
