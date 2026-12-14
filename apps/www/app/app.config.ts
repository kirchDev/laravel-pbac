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
        },
        {
          title: 'Access policies',
          description:
            'Override role grants with a denial and lift it from the console when access can resume.',
          icon: 'lucide:shield-ban'
        },
        {
          title: 'Laravel Gate integration',
          description:
            'Check PHP permissions through the Laravel Gate, including model checks and Blade directives.',
          icon: 'lucide:plug'
        },
        {
          title: 'Shared database schema',
          description:
            'Use the same roles, assignments, and permissions from PHP, Go, and Rust applications.',
          icon: 'lucide:database'
        },
        {
          title: 'Request-scoped cache',
          description:
            'Reuse matching decisions within a PHP request and evaluate access again on the next request.',
          icon: 'lucide:timer'
        }
      ]
    }
  }
});
