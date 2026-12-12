import { readdirSync, readFileSync } from 'node:fs';
import { defineNuxtConfig } from 'nuxt/config';
import { prepareComparison } from './comparison-notes';

// release-please keeps this number. Without one, duxt hides the version switcher.
const { version } = JSON.parse(
  readFileSync(new URL('../../package.json', import.meta.url), 'utf8')
) as { version: string };

// What the site publishes: the released docs when DOCS_SOURCE=releases, the
// pages of this checkout otherwise. A layer each, because Content reads the
// sources at build time and the browser reads the same file without `process`.
const released = process.env.DOCS_SOURCE === 'releases';
const sources = released ? './sources/releases' : './sources/checkout';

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
    const text = readFileSync(new URL(file, base), 'utf8');
    for (const [icon] of text.matchAll(
      /\b(?:lucide|simple-icons|vscode-icons):[a-z0-9-]+/g
    ))
      icons.add(icon);
  }
}

export default defineNuxtConfig({
  extends: ['@kirchdev/duxt', sources],
  compatibilityDate: '2026-09-02',
  css: ['~/assets/css/site.css'],
  appConfig: { duxt: { version: released ? `v${version}` : 'dev' } },
  i18n: { baseUrl: 'https://laravel-pbac.duxt.page' },
  icon: { provider: 'none', clientBundle: { icons: [...icons] } },
  app: {
    head: {
      link: [{ rel: 'icon', type: 'image/svg+xml', href: '/favicon.svg' }]
    }
  },
  hooks: {
    'content:file:beforeParse': ({ file }) => {
      if (
        typeof file.body === 'string' &&
        /(?:^|[/.])comparison\.md$/.test(file.path ?? '')
      ) {
        file.body = prepareComparison(file.body);
      }
    },
    'content:file:afterParse': ({ content }) => {
      if (content.path !== '/php' && content.path !== '/php/main') return;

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
