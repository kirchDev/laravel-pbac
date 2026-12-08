---
title: Bind each role to one context or none
description: A role is either global or belongs to exactly one model, so no role can apply to every organisation or team by accident.
status: accepted
date: 2026-12-08
---

# ADR-0001 — Bind each role to one context or none

## Context

Applications limit roles to organisations, teams or projects. Two places can
hold that limit: the role or its assignment. Sharing one role across all
organisations means maintaining it once, but two teams can then never give the
same role name different permissions. A shared role also reaches every
organisation at once, which is hard to notice in a list of roles.

## Decision

A role is global or belongs to exactly one context model. The role alone
carries its context, and an assignment only says who holds it. The context is
fixed when the role is created. A context type without a concrete model is
invalid in the package and, where possible, in the database.

## Consequences

- Two teams can each have a role of the same name with their own permissions.
- A role and its assignments cannot disagree about where access applies.
- Access to everything needs a deliberately global role.
- Every new organisation or team needs its own roles. The application creates
  them, and a change meant for all of them has to be repeated in each.

## Alternatives considered

- **One role per context type, with the context on the assignment.** This was
  built first and replaced before a release. It kept one definition per role
  name, but ruled out different permissions per team and made every scoped role
  available in all contexts of its type.
- **Shared roles next to roles for one context.** This needs a rule for which
  role wins when both have the same name, and still allows a role that covers
  every organisation by accident.
- **A setting that allows or forbids shared roles.** Every check, upgrade and
  import would have to support both models.
