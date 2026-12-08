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
Role::findOrCreate('member', $team)->givePermissionTo('repositories.write');
$dana->assignRole('member', context: $team);

Pbac::inContext([$team, $organisation], fn () => $dana->can('repositories.write', $repository)); // ✅
```

That's it. Roles that belong to a team, an organisation or any other model, checked with Laravel's own `can()`.

## 🤔 Why

Permission packages usually know one kind of tenant, and one of them at a time. As soon as a repository belongs to a team **and** an organisation, you combine several checks by hand.

`laravel-pbac` asks once. Each role belongs to exactly one place, a check covers every place you name, and a denial always wins. Afterwards you can see which role or policy decided.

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
> config at run time and bake the key types into the schema. Details: [Installation](docs/1.getting-started/1.installation.md).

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

Create a role, give it a permission, assign it, check it:

```php
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Role;

// Everywhere
Role::findOrCreate('editor')->givePermissionTo('posts.update');
$user->assignRole('editor', global: true);

$user->can('posts.update'); // ✅ true

// Only in one organisation
Role::findOrCreate('admin', $organisation)->givePermissionTo('members.invite');
$user->assignRole('admin', context: $organisation);

Pbac::inContext($organisation, fn () => $user->can('members.invite')); // ✅ true
```

Organisations, teams and single repositories in one setup, down to the rows in the database: [the full example](docs/3.guides/01.organisations-teams-and-repositories.md).

## ✨ Features

- **🏢 Roles with a place** — a role is global or belongs to exactly one organisation, team or other model.
- **🧭 One check, several places** — access can come from the team, the organisation or a global role.
- **🎯 Single records** — grant a permission for everything, or only for the records you name.
- **🧩 Conditions** — limit a permission with your own class, such as "only your own posts".
- **⛔ Policies** — block or allow a permission regardless of roles. A denial always wins.
- **👥 Roles through teams** — give a team a role and its members inherit it.
- **🔍 Decision trace** — see which role or policy decided. Values are redacted in production.
- **🚪 Native `Gate` integration** — `$user->can()`, `@can` and `Gate::allows()` work as usual, next to your own gates.
- **🧰 Your schema** — int, UUID or ULID keys, and your own models, table and column names.

How it compares with `spatie/laravel-permission` and Bouncer: [Comparison](docs/1.getting-started/3.comparison.md).

## 📚 Documentation

| I want to…                              | Page                                                                                                 |
| :-------------------------------------- | :--------------------------------------------------------------------------------------------------- |
| understand how a check is decided       | [How a check is decided](docs/2.concepts/1.how-a-check-is-decided.md)                                |
| use roles per organisation or team      | [Roles and contexts](docs/2.concepts/2.roles-and-contexts.md)                                        |
| limit a permission to records           | [Permissions and targets](docs/2.concepts/3.permissions-and-targets.md)                              |
| allow only a user's own records         | [Limit a permission with a condition](docs/3.guides/02.limit-a-permission-with-a-condition.md)       |
| block or open something for everyone    | [Deny or allow with policies](docs/3.guides/03.deny-or-allow-with-policies.md)                       |
| give a whole team a role                | [Inherit roles through a team](docs/3.guides/04.inherit-roles-through-a-team.md)                     |
| know why access was denied              | [Find out why access was decided](docs/3.guides/05.find-out-why-access-was-decided.md)               |
| test access rules                       | [Test your access rules](docs/3.guides/06.test-your-access-rules.md)                                 |
| delete users or teams safely            | [Delete users, teams and organisations](docs/3.guides/07.delete-users-teams-and-organisations.md)    |
| assign the first administrator          | [Console commands](docs/4.reference/2.console-commands.md)                                           |
| see the tables                          | [Database schema](docs/4.reference/1.database-schema.md)                                             |
| upgrade from 0.7                        | [Upgrade from 0.7](docs/3.guides/08.upgrade-from-0-7.md)                                             |
| switch from `spatie/laravel-permission` | [Migrate from spatie/laravel-permission](docs/3.guides/09.migrate-from-spatie-laravel-permission.md) |

Every setting is explained in [`config/pbac.php`](config/pbac.php).

## 🤝 Contributing

PRs welcome — branch off and target `dev`. Conventional Commits required (enforced via commitlint); husky lints and formats on `git commit`. `composer test` runs the suite via Testbench + in-memory SQLite — no host app required. Setup and the full set of checks: [CONTRIBUTING.md](CONTRIBUTING.md).

> [!TIP]
> Run `pnpm check:fix` (Node tooling) and `composer pint:fix` (PHP) before pushing — CI will catch what husky missed.

## 🛣️ Versioning

[Semantic Versioning](https://semver.org/) via [release-please](https://github.com/googleapis/release-please) — see [CHANGELOG.md](CHANGELOG.md).

## 📄 License

[MIT](LICENSE) © [Titus Kirch](https://github.com/TitusKirch/) / [IT-Dienstleistungen Titus Kirch](https://kirch.dev)
