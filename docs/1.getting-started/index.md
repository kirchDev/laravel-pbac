---
title: Introduction
description: What laravel-pbac adds to Laravel's authorization, what it leaves to your application, and how it compares with spatie/laravel-permission and Bouncer.
icon: lucide:rocket
---

laravel-pbac stores who may do what, and where, in your database. You keep asking with
Laravel's own `$user->can()`.

Here, Dana is a member of team dev, and members may write to the team's repositories:

```php
Role::findOrCreate('member', $dev)->givePermissionTo('repositories.write');

$dana->assignRole('member', context: $dev);
```

The same check then gives a different answer for each repository:

```php
$canWrite = fn (Repository $repository) => Pbac::inContext(
    $repository->pbacContext(),
    fn () => $dana->can('repositories.write', $repository),
);

$canWrite($api);     // true
$canWrite($landing); // false
```

`api` belongs to team dev and `landing` to another team. Each repository names its teams
and its organisation itself, in `pbacContext()`. If Dana later becomes an administrator of
the whole organisation, both checks return `true` and the code stays as it is.

## The words used here

| Word           | Meaning                                          | In the example       |
| :------------- | :----------------------------------------------- | :------------------- |
| **Permission** | The name of something a user can do              | `repositories.write` |
| **Role**       | Permissions, for everywhere or one context       | `member` of team dev |
| **Context**    | The model a role belongs to                      | team dev             |
| **Target**     | A single record a permission is limited to       | not used             |
| **Policy**     | A rule that denies or allows regardless of roles | not used             |

## What it does not do

- **It does not know your hierarchy.** That a team is part of an organisation is in your
  own tables. Your code says which contexts count for a check.
- **It does not grant permissions to users directly.** Every permission comes through a
  role or a policy.
- **It does not replace your own gates.** An ability without a permission in the database
  still goes to Laravel's gates and policies.

## Compare it with other packages

laravel-pbac, spatie/laravel-permission and Bouncer all store roles and permissions in
your database and answer through Laravel's `Gate`. They differ in where a role can apply
and in which rules go beyond roles. The table follows the documentation and source code
of laravel-permission 8.6 and Bouncer 1.0.4, read in December 2026.

::comparison{highlight="laravel-pbac"}

| Feature                                  | laravel-pbac                                               | [laravel-permission](https://github.com/spatie/laravel-permission) | [Bouncer](https://github.com/JosephSilber/bouncer)                                                        |
| :--------------------------------------- | :--------------------------------------------------------- | :----------------------------------------------------------------- | :-------------------------------------------------------------------------------------------------------- |
| Where roles apply                        |                                                            |                                                                    |                                                                                                           |
| Roles per tenant                         | :yes                                                       | :yes[With the teams feature.]                                      | :yes[With a scope.]                                                                                       |
| Different kinds of tenants               | :yes[Any Eloquent model, such as organisations and teams.] | :no[One team key.]                                                 | :no[One scope ID.]                                                                                        |
| Several tenants in one check             | :yes                                                       | :no[One team is active at a time.]                                 | :partly[One scope is active at a time. You can write your own scope class.]                               |
| Roles inherited through a team           | :yes[One level.]                                           | :no                                                                | :no                                                                                                       |
| What can be granted                      |                                                            |                                                                    |                                                                                                           |
| Permission for a single record           | :yes                                                       | :no[Its documentation recommends Laravel policies.]                | :yes                                                                                                      |
| Permission for a model class             | :no[Use one permission name per kind of record.]           | :no                                                                | :yes                                                                                                      |
| Permission directly to a user            | :no[Only through roles.]                                   | :yes                                                               | :yes                                                                                                      |
| Wildcards                                | :no                                                        | :yes[Has to be enabled.]                                           | :yes[Everything, or everything on a model.]                                                               |
| Rules beyond roles                       |                                                            |                                                                    |                                                                                                           |
| Only your own records                    | :yes[With a condition class.]                              | :no[Write a Laravel policy.]                                       | :yes[Built in.]                                                                                           |
| Other conditions on a granted permission | :yes                                                       | :no[Write a Laravel policy.]                                       | :no[Write a Laravel policy.]                                                                              |
| Denials that beat every role             | :yes[With a policy, also for guests.]                      | :no                                                                | :partly[You forbid an ability for a user, a role or everyone. Your own gates are asked first by default.] |
| Operation                                |                                                            |                                                                    |                                                                                                           |
| Explains a decision                      | :yes[Reason and trace for allowed and denied checks.]      | :no                                                                | :partly[Names the ability that allowed the check.]                                                        |
| Cache shared between requests            | :no[On purpose.]                                           | :yes                                                               | :yes[Has to be enabled.]                                                                                  |
| Several authentication guards            | :no                                                        | :yes                                                               | :no                                                                                                       |
| Own middleware and Blade directives      | :no[Use `can` and `@can`.]                                 | :yes                                                               | :no[Use `can` and `@can`.]                                                                                |
| Laravel                                  | 13                                                         | 12, 13                                                             | 11, 12, 13                                                                                                |

::

What laravel-pbac does differently:

- **A role belongs to one place.** It is global or belongs to exactly one
  organisation, team or other model. Two teams can each have a `member` role with
  different permissions. See [Roles and contexts](/guides/roles-and-contexts).
- **One check covers several places.** A repository can belong to a team and an
  organisation, and a role in either can grant access.
- **A denial always wins.** A [policy](/guides/deny-or-allow-with-policies) can block
  a permission even for administrators.
- **You can see why.** Every decision has a reason and a
  [trace](/guides/find-out-why-access-was-decided).

## When another package fits better

- **You have one set of roles and no tenants.** laravel-permission does that with less
  to learn, and many tutorials and admin panels support it.
- **You grant permissions to individual users.** Both other packages support it.
  laravel-pbac needs a role for it.
- **You want a fluent API with ownership built in.** Bouncer's `toOwn()` needs no class
  of your own.
- **You use an older Laravel version** than the ones listed for laravel-pbac.
- **You run very many checks on rarely changing roles.** A cache shared between
  requests saves the first queries of each request. laravel-pbac
  [does without one](/concepts/caching-and-changes) so that revoked access ends with
  the next request at the latest.

Moving over? There is a guide and an import command for
[laravel-permission](/upgrading/migrate-from-spatie-laravel-permission). For Bouncer there
is none.

## Next steps

[Install it](/getting-started/installation), then go through the
[first check](/getting-started/first-check).

::page-cards
::
