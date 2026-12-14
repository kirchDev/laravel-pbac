import { readdirSync, readFileSync } from 'node:fs';
import { readContentCache } from '@kirchdev/duxt/integration';
import { defineNuxtConfig } from 'nuxt/config';
import { prepareComparison } from './comparison-notes';

// What the site publishes: the released docs when DOCS_SOURCE=releases, the
// pages of this checkout otherwise. A layer each, because Content reads the
// sources at build time and the browser reads the same file without `process`.
const released = process.env.DOCS_SOURCE === 'releases';
const sources = released ? './sources/releases' : './sources/checkout';

function addIcons(icons: Set<string>, text: string) {
  for (const [icon] of text.matchAll(
    /\b(?:lucide|simple-icons|vscode-icons):[a-z0-9-]+/g
  ))
    icons.add(icon);
}

// Every icon is put into the site, and `provider: 'none'` below forbids asking for
// more. A static site has no server for them, so readers would load the missing
// ones from api.iconify.design. See also app/plugins/icons.server.ts.
const icons = new Set<string>();
for (const folder of [
  '../../docs/',
  './app/',
  './sources/',
  './node_modules/@kirchdev/duxt/app/'
]) {
  const base = new URL(folder, import.meta.url);
  for (const file of readdirSync(base, { recursive: true, encoding: 'utf8' })) {
    if (!/\.(md|yml|ts|vue)$/.test(file)) continue;
    addIcons(icons, readFileSync(new URL(file, base), 'utf8'));
  }
}

export default defineNuxtConfig({
  extends: ['@kirchdev/duxt', sources],
  compatibilityDate: '2026-09-02',
  css: ['~/assets/css/site.css'],
  i18n: { baseUrl: 'https://laravel-pbac.duxt.page' },
  icon: { provider: 'none', clientBundle: { icons: [...icons] } },
  modules: [
    (_options, nuxt) => {
      nuxt.hook('icon:clientBundleIcons', (bundle) => {
        // Remote and historical pages are available after Content parses them.
        const collections = nuxt.options.appConfig.duxt?.resolvedSources?.map(
          (source) => source.collection
        );
        for (const { content } of readContentCache(
          nuxt,
          collections ?? [],
          true
        ) ?? []) {
          addIcons(bundle, `${content.icon ?? ''}\n${content.rawbody ?? ''}`);
        }
      });
    }
  ],
  app: {
    head: {
      link: [{ rel: 'icon', type: 'image/svg+xml', href: '/favicon.svg' }]
    }
  },
  hooks: {
    'nitro:init': (nitro) => {
      if (!nitro.options.static) return;

      nitro.hooks.hook('prerender:routes', (routes) => {
        // The crawler follows links to Development and never visits its previous URL.
        // Include the redirects Duxt resolved for the versions in this build.
        for (const [path, rule] of Object.entries(nitro.options.routeRules)) {
          if (path.endsWith('/contributing/code-boundaries') && rule.redirect) {
            routes.add(path);
          }
        }
      });
    },
    'content:file:beforeParse': ({ file, collection }) => {
      if (typeof file.body !== 'string') return;

      if (/(?:^|[/.])comparison\.md$/.test(file.path ?? '')) {
        file.body = prepareComparison(file.body);
      }

      if (collection.name === 'docs_go_0_1_x') {
        file.body = file.body.replace(
          '/guides/share-a-database-with-laravel-pbac#3-map-the-morph-types',
          '/guides/share-a-database-with-laravel-pbac#_3-map-the-morph-types'
        );
      }
    },
    'content:file:afterParse': ({ content }) => {
      if (!/^\/php(?:\/(?:main|\d+(?:\.\d+)?\.x))?$/.test(content.path ?? '')) {
        return;
      }

      // Released PHP landing pages name the old guide indexes, which Duxt now
      // redirects. Edition counterparts need the page that readers reach.
      for (const edition of ['go', 'rust']) {
        if (content.editions?.[edition] === 'guides') {
          content.editions[edition] = 'guides/roles-and-contexts';
        }
      }
    }
  },
  nitro: {
    // The SQLite WASM code used during prerendering contains BigInt literals.
    esbuild: { options: { target: 'es2020' } },
    prerender: {
      // The social images time out when too many pages render at once.
      concurrency: 4,
      // The crawler finds neither the section pages, which only redirects lead to,
      // nor the releases, which are in a closed menu.
      routes: [
        '/llms.txt',
        '/llms-full.txt',
        '/rss.xml',
        '/php',
        '/php/guides',
        '/php/concepts',
        '/php/upgrading',
        '/php/reference',
        '/php/contributing',
        '/php/releases',
        '/go/releases',
        '/rust/releases'
      ]
    }
  }
});
