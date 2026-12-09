// One edition per language, the first one being the main one. Go and Rust keep their
// pages in their own repositories.
export const editions = {
  label: 'Language',
  items: [
    { source: 'php', label: 'PHP', icon: 'vscode-icons:file-type-php' },
    // With a single section, duxt draws no sidebar on an edition's start page, and the
    // language switcher goes with it. So pages missing there lead to the guides.
    {
      source: 'go',
      label: 'Go',
      icon: 'vscode-icons:file-type-go',
      fallback: 'guides'
    },
    {
      source: 'rust',
      label: 'Rust',
      icon: 'vscode-icons:file-type-rust',
      fallback: 'guides'
    }
  ]
};

const changelog = {
  type: 'changelog' as const,
  path: 'CHANGELOG.md',
  label: 'Releases',
  navigation: 'navigation' as const
};

const refs = [
  { tag: 'latest', default: true },
  { branch: 'main', status: 'upcoming' as const }
];

export const ports = [
  {
    repo: 'kirchDev/laravel-go-pbac',
    path: 'docs',
    slug: 'go',
    generated: [changelog],
    refs
  },
  {
    repo: 'kirchDev/laravel-rust-pbac',
    path: 'docs',
    slug: 'rust',
    generated: [changelog],
    refs
  }
];
