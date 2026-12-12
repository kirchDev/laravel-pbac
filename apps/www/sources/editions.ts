// One edition per language, the first one being the main one. Go and Rust keep their
// pages in their own repositories.
export const editions = {
  label: 'Language',
  items: [
    { source: 'php', label: 'PHP', icon: 'vscode-icons:file-type-php' },
    // No `fallback`: a page missing in an edition leads to its start page, which keeps
    // the sidebar and the language switcher. A fallback naming a section would fail the
    // build while a released edition lacks that section.
    { source: 'go', label: 'Go', icon: 'vscode-icons:file-type-go' },
    { source: 'rust', label: 'Rust', icon: 'vscode-icons:file-type-rust' }
  ]
};

const changelog = {
  type: 'changelog' as const,
  path: 'CHANGELOG.md',
  label: 'Releases',
  navigation: 'navigation' as const
};

export const defaultRefs = [
  { tag: 'latest', default: true },
  { branch: 'main', status: 'upcoming' as const }
];

export const ports = [
  {
    repo: 'kirchDev/laravel-go-pbac',
    path: 'docs',
    slug: 'go',
    generated: [changelog],
    refs: defaultRefs
  },
  {
    repo: 'kirchDev/laravel-rust-pbac',
    path: 'docs',
    slug: 'rust',
    generated: [changelog],
    refs: defaultRefs
  }
];
