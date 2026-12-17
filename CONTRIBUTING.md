# Contributing to laravel-pbac

This page is the short version. How the code is laid out, how the website is built and how a release is made are in the [contributing docs](https://laravel-pbac.duxt.page/php/contributing/development).

## Code of Conduct

This project follows the [Contributor Covenant Code of Conduct](CODE_OF_CONDUCT.md).

## Reporting issues

- **Bugs**: a [Bug report](https://github.com/kirchDev/laravel-pbac/issues/new?template=bug_report.yml), ideally with a failing Pest test.
- **Features**: a [Feature request](https://github.com/kirchDev/laravel-pbac/issues/new?template=feature_request.yml).
- **Questions, ideas, maybe-bugs**: the [Discord forum](https://discord.kirch.dev/).
- **Security vulnerabilities**: never a public issue — see [SECURITY.md](SECURITY.md).

## Development setup

PHP 8.4+, Composer 2, Node 24+ and pnpm 12 — pinned in `composer.json`, `.nvmrc` and `package.json`.

```bash
git clone https://github.com/kirchDev/laravel-pbac.git
cd laravel-pbac
composer install
pnpm install   # wires the husky hooks
```

## Running the suite

The gate is `pnpm check && composer pint && composer larastan && composer test`. Run it before you push.

`composer test`, `composer pint` (`pint:fix`), `composer larastan` and `pnpm check` (`check:fix`). CI runs the same; keep them green.

### Test databases

`composer test` uses in-memory SQLite. Set `DB_CONNECTION` to `pgsql`, `mysql` or `mariadb` to run it on another database:

```bash
DB_CONNECTION=mysql DB_PORT=3306 DB_DATABASE=pbac_test DB_USERNAME=pbac DB_PASSWORD=pbac composer test
```

These are the defaults, with port 5432 for PostgreSQL and `DB_HOST` set to `127.0.0.1`. PostgreSQL needs the PHP extension `pdo_pgsql`, MySQL and MariaDB need `pdo_mysql`.

> [!WARNING]
> Use a throwaway database: the tests delete **all** tables in it. Run only one test run per database at a time.

A run on MySQL or MariaDB can take longer than Composer's limit of 300 seconds. Set `COMPOSER_PROCESS_TIMEOUT=0` to lift it.

## Branching & PRs

1. Branch off `dev` and target `dev`; `main` only receives promotions.
2. Conventional Commits, enforced by commitlint. Breaking changes: `feat!:` or a `BREAKING CHANGE:` footer.
3. One concern per PR.
4. Code changes need tests: a regression test for a fix, the happy path plus an edge case for a feature.
5. Changing a default means updating the page in `docs/`, the config docblock and, where it applies, the migration.

## Style & quality gates

Husky runs lint-staged on every commit — don't `--no-verify` unless the maintainer asks.

Every `Partly` cell on a comparison page needs a short hover note explaining what is missing or when the feature works. Check the project's documentation or code and revisit uncertain ratings. See the [comparison page rules](https://laravel-pbac.duxt.page/php/contributing/website#comparison-pages).

## Releases

bumpthis opens or refreshes the release PR when `dev` is promoted to `main`. Merge that PR on GitHub to publish the version tag and GitHub release. Packagist picks up the tag. See [Releases](https://laravel-pbac.duxt.page/php/contributing/releases).

## Agent instructions

Agent guidance lives in [AGENTS.md](AGENTS.md); Claude Code 2.1.277+ reads it directly, but only while no `CLAUDE.md` or `CLAUDE.local.md` sits in the working directory or above it, so don't commit one.

## License

Contributions are licensed under the [MIT License](LICENSE).
