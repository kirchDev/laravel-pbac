import { terminals } from './terminals';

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
      demo: {
        height: '27rem',
        // One per language of `command`, see app/components/DuxtLiveWindow.vue.
        tabs: terminals
      },
      features: [
        {
          title: 'Roles with a place',
          description:
            'A role is global or belongs to exactly one organisation, team or other model. Two teams can each have their own member role.',
          icon: 'lucide:building-2'
        },
        {
          title: 'One check, several places',
          description:
            'Access can come from the team, the organisation or a global role. Your code asks once.',
          icon: 'lucide:layers'
        },
        {
          title: 'Everything or single records',
          description:
            'Give a role every repository of its organisation, or only the three it looks after.',
          icon: 'lucide:target'
        },
        {
          title: 'Conditions',
          description:
            'Limit a permission with a rule of your own, such as "only your own posts".',
          icon: 'lucide:filter'
        },
        {
          title: 'Denials that always win',
          description:
            'A policy can block a permission for everyone, administrators included, and be switched off without a deployment.',
          icon: 'lucide:shield-ban'
        },
        {
          title: 'Roles through teams',
          description:
            'Give a team a role and its members have it too, or only its leads.',
          icon: 'lucide:users'
        },
        {
          title: 'Explains itself',
          description:
            'Every decision has a reason and a trace that names the role or policy behind it.',
          icon: 'lucide:search-check'
        },
        {
          title: 'No stale access',
          description:
            'Results are remembered for one request only. Revoked access ends with the next one at the latest.',
          icon: 'lucide:timer'
        }
      ]
    }
  }
});
