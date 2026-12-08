import { editions, ports } from '../editions';

export default defineAppConfig({
  duxt: {
    sources: [
      {
        path: 'docs',
        slug: 'php',
        // Not `main`: duxt would take the ports' `main` for a default version too.
        version: 'dev',
        status: 'upcoming',
        generated: [
          {
            type: 'changelog',
            path: 'CHANGELOG.md',
            label: 'Releases',
            navigation: 'navigation'
          }
        ],
        origin: { repo: 'kirchDev/laravel-pbac', ref: 'dev', path: 'docs' }
      },
      // No released PHP docs beside it: an edition takes a checkout or a repository,
      // not both. So only the published site has a version switcher for PHP.
      ...ports
    ],
    editions,
    sourceOptions: { showRepo: false }
  }
});
