# kirchdev/laravel-pbac

A Composer **library**, not an app: policy-based access control for Laravel 13 on PHP 8.4+ — roles, permissions, model context scoping, `Gate` integration, a per-request decision cache. There is no host app; tests run on `orchestra/testbench`: SQLite by default, PostgreSQL, MySQL or MariaDB through `DB_CONNECTION` and the other `DB_*` variables ([CONTRIBUTING.md](CONTRIBUTING.md#test-databases)). Only ever point them at a throwaway database: they delete all tables.

## Commands

- `composer test` (Pest 5; `-- --filter=X` for one test), `composer pint` / `pint:fix`, `composer larastan`.
- `pnpm check` / `check:fix` — oxlint + oxfmt over JS, JSON, YAML and Markdown.
- `pnpm generate` in `apps/www` builds the website from `docs/` and fails on a broken link. It has its own lockfile ([how](docs/6.contributing/2.website.md)).
- The full local check is `pnpm check && composer pint && composer larastan && composer test`.
- Conventional Commits, enforced by commitlint. Never `--no-verify` unless asked. bumpthis cuts releases on `main` using `bumpthis.toml`.
- `dev` accepts signed commits only. Never turn signing off (`--no-gpg-sign`, `-c commit.gpgsign=false`); if signing fails, stop and report it.

## Comparison pages

- Every `Partly` cell needs a short hover note explaining the limitation or condition. Verify it against the project's documentation or code, and recheck the rating when the evidence is unclear.
- Give `Yes` or `No` a note only when the mark could otherwise mislead. Keep source links out of rating cells and notes. State the review date once in the introduction, give each area a `##` heading and its own table, and omit rows you cannot verify.

## Architecture

- `src/PbacServiceProvider.php` wires everything: `scoped` bindings, the `Gate::before` hook into `PbacGate`, the Octane reset listeners (`pbac.register_octane_reset_listener`).
- A check runs `PbacGate` → `Authorizer` (`PbacAuthorizer`) → policy evaluation → `DecisionCache`, keyed on actor + ability + effective context identities + target → `RolePermissionQuery::actorHasPermission()`.
- `PbacManager` holds a deduplicated list of active contexts. Targets can expose their owning contexts through `Contracts\HasPbacContext`. Role grants and scoped policy allowances use the intersection when a target declares scopes. Scoped policy denials also apply to active-only and target-only contexts.
- Resolve models through `config('pbac.models.*')`, never by class name.
- Each role is global or belongs to one exact persisted context. Store its morph type and ID together on `roles`. Resolve assignment scope through the role. The optional 0.7 conversion preserves role IDs, grants and assignments.
- `HasRoles` stays agnostic to int/uuid/ulid keys: read `pbac.column_names.*` and `pbac.keys.*`.

## Things that are easy to get wrong

- `PbacManager::inContext()` resets the `DecisionCache` on enter **and** exit. That reset is the tenant isolation — keep it.
- A new stateful service is `scoped`, never `singleton`, and implements `Contracts\Resettable` if it caches.
- `PbacAuthorizer::inspect()` returning `null` means "not managed, Laravel decides" (`pbac.gate.manage_existing_permissions_only`) — never deny.
- `pbac.keys.*` must be set before the published migrations run; they read config at run time.
- Migrations are publish-only (`runsMigrations()` off, `vendor:publish --tag=pbac-migrations`). The `bootPackageMigrations()` override skips the work outside the console; keep it.
- Source migrations are named `0001_01_01_<sequence>_<name>.php`; publishing strips the prefix. The sequence is the only carrier of order — pivots must follow `roles`/`permissions` — so a new migration takes the next free number. `MigrationPublishingTest` asserts it.
- Published paths contain a literal `/./`; normalise them in assertions (`normalisePath()`).
- Bindings go in `packageRegistered()`, hooks and listeners in `packageBooted()`. `hasCommands()` registers unconditionally, so a config-gated command belongs in `registerOptionalCommands()`. Booting the provider by hand in a test takes `->register()->boot()`.
- Test setup goes in `tests/TestCase.php` / `tests/Pest.php`. After `migrate:fresh`, call `TestCase::restoreBaselineSchema()`, not the package migrations alone — PostgreSQL enforces the fixture foreign keys.
- `tests/Fixtures/migrations-0.7` is the schema 0.7 shipped; `MigrationKeyTypesTest` upgrades from it. Never change it along with the package migrations.
- `resources/boost/{guidelines,skills}` is consumer-facing and found by path alone: renaming a directory silently drops the package from `boost:install`.
- Boost loads every guideline unversioned and silently blanks one that throws: keep `$assist` calls inside the `GuidelineAssist` allowlist in `BoostResourcesTest`. A `SKILL.md` needs flat `key: value` frontmatter with `name` and `description`, or it is silently dropped.
