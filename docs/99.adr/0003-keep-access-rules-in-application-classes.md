---
title: Keep access rules in application classes
description: Conditions and policies are classes the application registers by name. The database stores only names and where they apply, never rule logic.
status: accepted
date: 2026-12-08
---

# ADR-0003 — Keep access rules in application classes

## Context

Roles alone cannot express rules such as "only your own posts" or "nobody may
change an archived project". Such rules need application data. Administrators
should still be able to decide where a rule applies without a deployment.

## Decision

Rule logic lives in classes of the application, registered under short names.
The database stores a name and where it applies. It never stores expressions,
operators or values to evaluate. A rule that cannot be evaluated never grants
access: a condition does not match, and a policy denies.

## Consequences

- Rules use the application's own models, are tested like other code and are
  reviewed with it.
- Renaming or removing a registered name can take access away, but never widens
  it. A broken policy can lock everyone out, which is why stored policies can be
  switched off from the console.
- A new kind of rule needs a deployment. Only its use can be changed at run time.
- Applications in different languages that share a database each need their own
  implementation under the same name.

## Alternatives considered

- **A rule language in the database.** Rules could change without a deployment,
  but the package would have to own a language, its evaluation and its security,
  in every implementation.
- **Calling Laravel policies after a role matched.** Such a policy applies to
  every role and cannot limit a single grant.
