import assert from 'node:assert/strict';
import { test } from 'node:test';
import { refineLegacyComparison } from './comparison-notes.ts';

test('splits older comparisons into sections and strips sources and extra notes', () => {
  const page = `The table follows the Casbin and Laravel for Go documentation,
read in December 2026, and their source code. Each claim is linked under [Sources](#sources).

::comparison{highlight="laravel-go-pbac"}

| Feature | laravel-go-pbac | [Casbin](/casbin) | Laravel for Go |
| :--- | :--- | :--- | :--- |
| Where roles apply | | | |
| Roles per tenant | :yes | :yes[With domains.] | :no |
| What can be granted | | | |
| Permission directly to a user | :no | :yes | :partly[Nothing is stored. An ability can decide per user.] |

::

## When another package fits better

See [Authorize in policies](/integration/authorize-in-policies).

## Sources

Each row of the table rests on these pages.

| Row | laravel-go-pbac |
| :--- | :--- |
| Roles per tenant | [Roles and contexts](/roles) |
`;

  assert.equal(
    refineLegacyComparison(page),
    `The comparisons were reviewed on 12 December 2026 against project documentation and source code.

## Where roles apply

::comparison{highlight="laravel-go-pbac"}

| Feature | laravel-go-pbac | [Casbin](/casbin) | Laravel for Go |
| :--- | :--- | :--- | :--- |
| Roles per tenant | :yes | :yes | :no |

::

## What can be granted

::comparison{highlight="laravel-go-pbac"}

| Feature | laravel-go-pbac | [Casbin](/casbin) | Laravel for Go |
| :--- | :--- | :--- | :--- |
| Permission directly to a user | :no | :yes | :partly[Decided in code, with no stored grant.] |

::

## When another package fits better

See [Authorize in policies](/integration/authorize-in-policies).
`
  );
});

test('removes inline citations from all tables on an already sectioned page', () => {
  const page = `## What can be granted

::comparison{highlight="laravel-pbac"}

| Feature | laravel-pbac | Bouncer |
| :--- | :--- | :--- |
| Wildcards | :no [Source](/permissions) | :yes[Everything, or everything on a model.] [Source](/bouncer), [Code](/bouncer/code) |

::

## Rules beyond roles

::comparison{highlight="laravel-pbac"}

| Feature | laravel-pbac | Bouncer |
| :--- | :--- | :--- |
| Other conditions | :yes [Source](/conditions) | :partly[See [ownership rules](/ownership).] |

::

## Sources

Each answer links to its sources.
`;

  const revised = refineLegacyComparison(page);
  assert.match(
    revised,
    /\| Wildcards \| :no \| :yes\[Matches all abilities, optionally scoped to a model\.\] \|/
  );
  assert.match(revised, /\| Other conditions \| :yes \| :partly \|/);
  assert.doesNotMatch(revised, /# Sources|\]\(/);
  assert.equal(refineLegacyComparison(revised), revised);
});
