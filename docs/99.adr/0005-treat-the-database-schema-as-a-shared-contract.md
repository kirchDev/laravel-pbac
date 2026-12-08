---
title: Treat the database schema as a shared contract
description: The PHP, Go and Rust packages work on the same tables, and laravel-pbac defines the schema and the meaning of stored values.
status: accepted
date: 2026-12-08
---

# ADR-0005 — Treat the database schema as a shared contract

## Context

The package has implementations for PHP, Go and Rust. Services written in
different languages can work on the same database, and a role assigned by one
has to mean the same to the others. Nothing at run time would reveal that two
implementations read a row differently. One of them would simply grant more.

## Decision

The database is the contract between the implementations. laravel-pbac is the
reference: it defines tables, columns, stored values, migration names and what
they mean. The other packages follow it. Their programming interfaces may differ
where the language calls for it.

## Consequences

- Services in different languages can share roles, assignments and policies.
- Each implementation can offer an interface that feels natural in its language.
- A schema change is a change to three packages, even if only PHP needs it.
- The other packages can only follow once a change has settled here, so they can
  lag behind. Until then, a database has to stay on a schema all its services
  understand.
- Stored names for models and rules have to be chosen so that every language can
  resolve them.

## Alternatives considered

- **A separate schema per implementation.** Each package could move on its own,
  but shared databases would need synchronisation.
- **A central service that answers checks.** One implementation of the rules, but
  every check would depend on the network and another system to operate.
