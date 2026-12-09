import { editions, ports } from '../editions';

export default defineAppConfig({
  duxt: {
    sources: [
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
        // Releases up to v0.7.2 have docs in another layout, so they are not listed.
        refs: [
          { tag: 'latest', default: true },
          { branch: 'main', status: 'upcoming' }
        ]
      },
      ...ports
    ],
    editions,
    sourceOptions: { showRepo: false }
  }
});
