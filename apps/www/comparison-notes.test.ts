import assert from 'node:assert/strict';
import { test } from 'node:test';
import { prepareComparison } from './comparison-notes.ts';

test('splits legacy tables, keeping Partly notes and dropping optional notes', () => {
  const page = `The table follows the Casbin and Laravel for Go documentation,
read in December 2026, and their source code. Each claim about them is linked under [Sources](#sources).

::comparison{highlight="laravel-go-pbac"}

| Feature | laravel-go-pbac | [Casbin](/casbin) | Laravel for Go |
| :--- | :--- | :--- | :--- |
| Where roles apply | | | |
| Roles per tenant | :yes | :yes[With domains.] | :no |
| What can be granted | | | |
| Permission directly to a user | :no | :yes | :partly[Nothing is stored. An ability can decide per user.] |
| Denials that beat every role | :yes | :yes | :partly[A wrapper can deny before the ability runs.] [Source](/abilities) |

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
    prepareComparison(page),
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
| Denials that beat every role | :yes | :yes | :partly[A wrapper can deny before the ability runs.] |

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
| Other conditions on a granted permission | :yes [Source](/conditions) | :partly[See [ownership rules](/ownership).] |

::

## Sources

Each answer links to its sources.
`;

  const revised = prepareComparison(page);
  assert.match(
    revised,
    /\| Wildcards \| :no \| :yes\[Matches all abilities, optionally scoped to a model\.\] \|/
  );
  assert.match(
    revised,
    /\| Other conditions on a granted permission \| :yes \| :partly\[Custom conditions apply only to ownership checks\.\] \|/
  );
  assert.doesNotMatch(revised, /# Sources|\]\(/);
  assert.equal(prepareComparison(revised), revised);
});

test('fills missing notes in published PHP tables and preserves an existing note', () => {
  const page = `## Operation

::comparison{highlight="laravel-pbac"}

| Feature | laravel-pbac | [Bouncer](/bouncer) | [Other](/other) |
| :--- | :--- | :--- | :--- |
| Explains a decision | :yes | :partly | :partly[Only reports denials.] |

::
`;

  const revised = prepareComparison(page);
  assert.equal(
    revised,
    page.replace(
      ':partly |',
      ':partly[Reports only the ID of the ability that allowed access.] |'
    )
  );
  assert.equal(prepareComparison(revised), revised);
});

test('requires a note for any other Partly mark', () => {
  const page = `::comparison{highlight="laravel-pbac"}

| Feature | laravel-pbac | Other |
| :--- | :--- | :--- |
| Explains a decision | :yes | :partly |

::
`;

  assert.throws(
    () => prepareComparison(page),
    /Missing Partly note for "Explains a decision" in the Other column\./
  );
});
