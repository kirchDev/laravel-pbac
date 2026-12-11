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

How laravel-pbac compares with spatie/laravel-permission and Bouncer, and when one of
them fits better, is on [its own page](/getting-started/comparison).

## Next steps

[Install it](/getting-started/installation), then go through the
[first run](/getting-started/first-run).

::page-cards
::
