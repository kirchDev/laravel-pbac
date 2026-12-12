import type { DuxtSource } from '@kirchdev/duxt/sources-resolve';
import { defaultRefs, ports } from '../editions';

// Every edition marks its own latest tag as the default. Keep the resolver's
// site-wide fallback from also making the first discovered ref a default.
export const sourceOptions = { showRepo: false, defaultRef: 'latest' };

const sources: DuxtSource[] = [
  {
    repo: 'kirchDev/laravel-pbac',
    path: 'docs',
    slug: 'php',
    generated: [
      {
        type: 'changelog',
        path: 'CHANGELOG.md',
        label: 'Releases',
        navigation: 'navigation'
      }
    ],
    refs: defaultRefs
  },
  ...ports
];

export const releaseSources: DuxtSource[] = sources.map((source) => ({
  ...source,
  releases: { select: 'line' }
}));
