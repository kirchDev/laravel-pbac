---
title: laravel-pbac documentation
description: Roles, permissions, contexts, conditions and policies for Laravel, checked through the Gate you already use.
icon: lucide:book-open-text
navigation: false
editions:
  go: guides/roles-and-contexts
  rust: guides/roles-and-contexts
---

laravel-pbac decides who may do what in a Laravel application. Roles can belong to
an organisation, a team or any other model, and every check runs through Laravel's
own `Gate`.

::page-cards
::

New here? Start with the [first run](/getting-started/first-run), then look at
the [example with organisations, teams and repositories](/getting-started/organisations-teams-and-repositories).

Each guide covers one feature: how to use it, its variations, and why it works the way it
does. The concepts explain the rules that span every feature. The upgrading pages move an
existing application to the current version of laravel-pbac, from an earlier release or
from another package.
