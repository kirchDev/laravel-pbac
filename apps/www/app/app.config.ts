import { editions } from '../sources/editions';
import { showcase } from './showcase';
import { phpTerminal } from './terminals';

export default defineAppConfig({
  duxt: {
    title: 'laravel-pbac',
    logo: {
      src: '/wordmark.svg',
      srcDark: '/wordmark-dark.svg',
      alt: 'laravel-pbac'
    },
    ogImage: { accent: '#e879f9', theme: 'dark' },
    since: { hideOlder: false },
    locales: ['en-GB'],
    // The answer would go nowhere: the site is static and collects nothing.
    feedback: false,
    // No single docs page here: it would become a section of its own and lose its
    // sidebar.
    navigation: [
      { label: 'Docs', icon: 'lucide:shield-check' },
      // Built from each CHANGELOG.md, see `generated` in `sources/`.
      {
        label: 'Releases',
        icon: 'lucide:tag',
        children: [
          {
            label: 'PHP',
            to: '/php/releases',
            icon: 'vscode-icons:file-type-php'
          },
          {
            label: 'Go',
            to: '/go/releases',
            icon: 'vscode-icons:file-type-go'
          },
          {
            label: 'Rust',
            to: '/rust/releases',
            icon: 'vscode-icons:file-type-rust'
          }
        ]
      }
    ],
    feed: { path: '/php/releases', title: 'laravel-pbac releases' },
    sidebar: { pageIcons: false },
    // Nobody needs the decisions to use the package, so they stand with the other
    // pages about the project.
    decisionLog: { section: 'contributing' },
    sections: [
      {
        label: 'Getting started',
        to: '/getting-started',
        icon: 'lucide:rocket'
      },
      { label: 'Guides', to: '/guides', icon: 'lucide:book-open' },
      { label: 'Concepts', to: '/concepts', icon: 'lucide:compass' },
      {
        label: 'Upgrading',
        to: '/upgrading',
        icon: 'lucide:circle-arrow-up'
      },
      { label: 'Reference', to: '/reference', icon: 'lucide:list' },
      {
        label: 'Contributing',
        to: '/contributing',
        icon: 'lucide:git-pull-request'
      }
    ],
    links: [
      {
        icon: 'simple-icons:github',
        to: 'https://github.com/kirchDev/laravel-pbac',
        label: 'GitHub'
      }
    ],
    legal: {
      imprint: 'https://kirch.dev/impressum',
      privacyPolicy: 'https://kirch.dev/datenschutz'
    },
    footer: {
      copyright: `© ${new Date().getFullYear()} IT-Dienstleistungen Titus Kirch`
    },
    landing: {
      badge: {
        label: '{version} released',
        icon: 'lucide:rocket',
        variant: 'default',
        to: '/php/releases'
      },
      headline: 'Who may do what, and where',
      description:
        'Roles and permissions for Laravel in PHP, Go and Rust. A role can belong to an organisation, a team or any other model.',
      command: {
        sync: 'language',
        choices: [
          {
            label: 'PHP',
            icon: 'vscode-icons:file-type-php',
            command: 'composer require kirchdev/laravel-pbac'
          },
          {
            label: 'Go',
            icon: 'vscode-icons:file-type-go',
            command: 'go get github.com/kirchDev/laravel-go-pbac'
          },
          {
            label: 'Rust',
            icon: 'vscode-icons:file-type-rust',
            command: 'cargo add laravel-rust-pbac'
          }
        ]
      },
      actions: [
        {
          label: 'Get started',
          to: '/getting-started',
          icon: 'lucide:arrow-right'
        },
        {
          label: 'Compare tools',
          to: '/getting-started/comparison',
          icon: 'lucide:scale',
          variant: 'outline'
        }
      ],
      stats: [
        {
          value: String(editions.items.length),
          label: 'programming languages',
          icon: 'lucide:code'
        }
      ],
      demo: {
        tabs: [phpTerminal]
      },
      showcase,
      featuresTitle: 'Access control features',
      features: [
        {
          title: 'Global roles',
          description:
            'Grant access across organisations with a role that applies in every context.',
          icon: 'lucide:globe'
        },
        {
          title: 'Record-level grants',
          description:
            'Grant a role access to specific repositories within its organisation.',
          icon: 'lucide:target'
        },
        {
          title: 'Conditional grants',
          description:
            'Limit a grant with an application rule, such as letting authors edit their own posts.',
          icon: 'lucide:filter'
        },
        {
          title: 'Roles through teams',
          description:
            'Grant a role to a team and choose which members inherit it, such as only team leads.',
          icon: 'lucide:users'
        }
      ],
      highlightsTitle: 'Working with PBAC',
      highlights: [
        {
          title: 'Check permissions with Laravel Gate and Blade',
          icon: 'lucide:plug'
        },
        {
          title: 'Share roles and permissions across PHP, Go, and Rust',
          icon: 'lucide:database'
        },
        {
          title: 'Reuse matching decisions within a PHP request',
          icon: 'lucide:timer'
        },
        {
          title: 'Enable or disable policies from the console',
          icon: 'lucide:toggle-left'
        },
        {
          title: 'Use integer, UUID, or ULID model keys',
          icon: 'lucide:key-round'
        },
        {
          title: 'Install package guidance through Laravel Boost',
          icon: 'lucide:book-open'
        }
      ]
    }
  }
});
