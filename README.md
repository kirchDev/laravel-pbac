<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/_assets/brand/wordmark-dark.svg">
  <img src="docs/_assets/brand/wordmark.svg" alt="laravel-pbac" width="320">
</picture>

**Policy-based access control for Laravel — roles, permissions, multi-tenant scoping, decision tracing, and native `Gate` integration.**

[![Latest Version on Packagist](https://img.shields.io/packagist/v/kirchdev/laravel-pbac.svg?style=flat-square&color=4f46e5)](https://packagist.org/packages/kirchdev/laravel-pbac)
[![Total Downloads](https://img.shields.io/packagist/dt/kirchdev/laravel-pbac.svg?style=flat-square&color=4f46e5)](https://packagist.org/packages/kirchdev/laravel-pbac)
[![Tests](https://img.shields.io/github/actions/workflow/status/kirchDev/laravel-pbac/ci.yml?branch=main&style=flat-square&label=tests)](https://github.com/kirchDev/laravel-pbac/actions/workflows/ci.yml)
[![PHP Version](https://img.shields.io/packagist/dependency-v/kirchdev/laravel-pbac/php?style=flat-square&color=8993be)](https://packagist.org/packages/kirchdev/laravel-pbac)
[![Laravel Version](https://img.shields.io/packagist/dependency-v/kirchdev/laravel-pbac/illuminate%2Fsupport?style=flat-square&label=laravel&color=ff2d20)](https://packagist.org/packages/kirchdev/laravel-pbac)
[![License: MIT](https://img.shields.io/packagist/l/kirchdev/laravel-pbac.svg?style=flat-square&color=10b981)](LICENSE)

**[📚 Documentation](https://laravel-pbac.duxt.page/php)**

Also for [Laravel for Go](https://github.com/kirchDev/laravel-go-pbac) and [Laravel for Rust](https://github.com/kirchDev/laravel-rust-pbac)

</div>

---

```php
Role::findOrCreate('member', $team)->givePermissionTo('repositories.write');
$dana->assignRole('member', context: $team);

Pbac::inContext([$team, $organisation], fn () => $dana->can('repositories.write', $repository)); // ✅
```

That's it. Roles that belong to a team, an organisation or any other model, checked with Laravel's own `can()`.

## 📦 Install & run

```bash
composer require kirchdev/laravel-pbac
php artisan vendor:publish --tag=pbac-migrations
php artisan migrate
```

> [!IMPORTANT]
> Choose the key types in `pbac.keys.*` **before** you run `migrate`: the migrations bake them into the schema. Then add the `HasRoles` trait to your user model. The [installation guide](https://laravel-pbac.duxt.page/php/getting-started/installation) covers both, and the [first run](https://laravel-pbac.duxt.page/php/getting-started/first-run) takes it from there.

## 🤝 Contributing

PRs welcome. Target `dev`; setup and checks are in [CONTRIBUTING.md](CONTRIBUTING.md).

## 🎨 Assets & Branding

The [wordmark](docs/_assets/brand/wordmark.svg) pairs an [AI-generated image mark](docs/_assets/brand/mark.svg) (placeholder artwork) with lettering set in Geist Bold. See the [Branding page](https://laravel-pbac.duxt.page/php/contributing/branding) for details.

## 🛣️ Versioning

[Semantic Versioning](https://semver.org/) via [release-please](https://github.com/googleapis/release-please) — see [CHANGELOG.md](CHANGELOG.md).

## 📄 License

[MIT](LICENSE) © [Titus Kirch](https://github.com/TitusKirch/) / [IT-Dienstleistungen Titus Kirch](https://kirch.dev)
