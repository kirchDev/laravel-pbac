import { writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { resolveLatestRefs } from '@kirchdev/duxt/sources-git';
import {
  resolveSources,
  slugify,
  versionTagName
} from '@kirchdev/duxt/sources-resolve';
import { releaseSources, sourceOptions } from './sources';

const discovered = resolveLatestRefs(releaseSources);
const versions = resolveSources(discovered, sourceOptions);
const current = versions.find((version) => version.prefix === '/php')?.ref;

const migrationGuide = '/migration-from-spatie-laravel-permission';

// Some pages moved between patches of a PHP release line.
const archiveMoves: Record<string, Record<string, string>> = {
  '/php/0.7.x': {
    [migrationGuide]: '/guides/migrate-from-spatie-laravel-permission'
  },
  '/php/0.8.x': {
    '/concepts/permissions-and-targets': '/guides/permissions-and-targets',
    '/concepts/roles-and-contexts': '/guides/roles-and-contexts',
    '/getting-started/first-check': '/getting-started/first-run',
    '/guides/migrate-from-spatie-laravel-permission':
      '/upgrading/migrate-from-spatie-laravel-permission',
    '/guides/organisations-teams-and-repositories':
      '/getting-started/organisations-teams-and-repositories',
    '/guides/upgrade-from-0-7': '/upgrading/upgrade-from-0-7',
    '/reference/console-commands': '/guides/roles-and-contexts'
  }
};

const archiveRedirects = versions.flatMap(({ prefix }) => {
  // PHP 0.1–0.6 shipped a migration guide and no documentation index.
  if (/^\/php\/0\.[1-6]\.x$/.test(prefix)) {
    return [{ from: prefix, to: `${prefix}${migrationGuide}` }];
  }

  const moves = archiveMoves[prefix] ?? {};
  return Object.entries(moves).map(([from, to]) => ({
    from: `${prefix}${from}`,
    to: `${prefix}${to}`
  }));
});

// duxt's release redirects run in Nitro middleware. Cloudflare serves only the
// generated files, so give it the same tag aliases as HTTP redirects.
const versionRedirects = discovered.flatMap((source) =>
  Object.entries(source.releaseAliases ?? {}).flatMap(([ref, tags]) => {
    const version = versions.find(
      (entry) => entry.repository === source.repo && entry.ref === ref
    );
    if (!version) return [];

    return tags.flatMap((tag) => {
      const from = `/${source.slug}/${slugify(versionTagName(tag))}`;
      const to = version.prefix;
      if (versions.some((entry) => entry.prefix === from)) return [];

      return [{ from, to }];
    });
  })
);

export default defineNuxtConfig({
  appConfig: {
    duxt: { version: current ? versionTagName(current) : undefined }
  },
  routeRules: Object.fromEntries(
    archiveRedirects.map(({ from, to }) => [
      from,
      { redirect: { to, statusCode: 301 } }
    ])
  ),
  nitro: {
    // The crawler does not open the version switcher.
    prerender: {
      routes: [
        ...versions.map((version) => version.prefix),
        ...archiveRedirects.map(({ to }) => to)
      ]
    }
  },
  hooks: {
    'nitro:init': (nitro) => {
      if (!nitro.options.static) return;

      nitro.hooks.hook('prerender:done', () => {
        const redirects = [
          ...[...archiveRedirects, ...versionRedirects].map(
            ({ from, to }) => `${from} ${to} 301`
          ),
          ...versionRedirects.map(
            ({ from, to }) => `${from}/* ${to}/:splat 301`
          )
        ];
        return writeFile(
          join(nitro.options.output.publicDir, '_redirects'),
          `${redirects.join('\n')}\n`
        );
      });
    }
  }
});
