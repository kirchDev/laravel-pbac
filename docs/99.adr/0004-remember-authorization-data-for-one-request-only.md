---
title: Remember authorization data for one request only
description: Role decisions and stored policies are reused within a request and never shared between requests, so no cache has to be invalidated across processes.
status: accepted
date: 2026-12-08
---

# ADR-0004 — Remember authorization data for one request only

## Context

A page can run hundreds of checks, so reading roles and policies every time is
expensive. A cache shared between requests is faster still, but a missed
invalidation leaves access in place after it was revoked. Long-running workers
add the risk of carrying one user's result into the next request.

## Decision

Role decisions and the list of stored policies are kept for one request or job
and then dropped, also in long-running workers. Within it, changes made through
the package take effect immediately. Nothing is remembered inside a database
transaction. Conditions and policy classes run on every check that needs them.

## Consequences

- Revoked access ends with the next request at the latest, without a shared
  cache to clear.
- Repeated checks in one request do not repeat their queries.
- A request that is already running can use a result another process has just
  changed.
- The first checks of every request read from the database.
- Transactions pay for extra queries, and a rollback cannot leave an outdated
  result behind.

## Alternatives considered

- **A cache shared between requests.** It saves more queries, but every write
  path, including direct database writes and other applications on the same
  database, would have to invalidate it reliably.
- **No cache.** Always up to date, but the cost grows with every check on a page.
