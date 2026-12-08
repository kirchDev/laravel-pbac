---
title: Let the application name the contexts of a check
description: Callers pass the active contexts and records name the contexts they belong to. The package stores no hierarchy of organisations, teams or projects.
status: accepted
date: 2026-12-08
---

# ADR-0002 — Let the application name the contexts of a check

## Context

A record can belong to a team and to the organisation around it, and roles from
both can matter for one check. The package does not know how an application
relates these models. Their relations differ between applications and already
exist in the application's own tables.

## Decision

The application passes every context that is active for a check. A record can
name the contexts it belongs to. A role with a context counts only if that
context is active and, for a record that names its contexts, is one of them.
Global roles always count. The package neither stores nor derives relations
between contexts.

## Consequences

- One check covers roles from several places, and the caller does not have to
  combine results.
- For a record that names its contexts, passing an unrelated one grants nothing
  extra.
- Any structure works, including records that belong to several teams.
- A context the caller forgets grants nothing. The application has to pass the
  organisation as well as the team.
- A record that names no contexts relies entirely on what the caller passes.

## Alternatives considered

- **A stored tree of contexts.** It would copy relations the application already
  has, and access would depend on keeping both in step.
- **One check per context.** Each caller would have to combine the results, and
  a denial in one of them could be missed.
