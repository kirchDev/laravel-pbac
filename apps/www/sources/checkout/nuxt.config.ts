import { readFileSync } from 'node:fs';

// Release Please updates this version alongside the checkout's changelog.
const { version } = JSON.parse(
  readFileSync(new URL('../../../../package.json', import.meta.url), 'utf8')
) as { version: string };

export default defineNuxtConfig({
  appConfig: { duxt: { version: `v${version}` } },
  // Only the version switcher leads to these pages, and the crawler that writes
  // the static files does not open it.
  nitro: { prerender: { routes: ['/go/main', '/rust/main'] } }
});
