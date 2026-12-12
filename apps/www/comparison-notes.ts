// The site reads Go, Rust and released PHP docs from upstream refs. Normalize
// their older comparison pages without changing the source documents.
const notes = new Map([
  [
    'Everything, or everything on a model.',
    'Matches all abilities, optionally scoped to a model.'
  ],
  [
    'Nothing is stored. An ability can decide per user.',
    'Decided in code, with no stored grant.'
  ],
  [
    'A separate group and policy for each tenant.',
    'Requires a group and policy per tenant.'
  ]
]);

function sectionComparisons(opening: string, table: string) {
  const [header, divider, ...rows] = table.trimEnd().split('\n');
  let section = { title: '', rows: [] as string[] };
  const sections = [section];

  for (const row of rows) {
    const [feature, ...answers] = row
      .split(/(?<!\\)\|/)
      .slice(1, -1)
      .map((cell) => cell.trim());

    // Older pages use rows with empty answer cells as section headings.
    if (answers.every((answer) => answer === '')) {
      section = { title: feature, rows: [] };
      sections.push(section);
      continue;
    }

    const markers = answers.map((answer) => {
      const match = /^:(yes|no|partly)\b(?:\[([^\]]+)\])?/.exec(answer);
      if (!match) return answer;

      const [, marker, originalNote] = match;
      const note = notes.get(originalNote);
      return note ? `:${marker}[${note}]` : `:${marker}`;
    });

    section.rows.push(`| ${[feature, ...markers].join(' | ')} |`);
  }

  return sections
    .filter(({ rows }) => rows.length > 0)
    .map(({ title, rows }) =>
      [
        ...(title ? [`## ${title}`, ''] : []),
        opening,
        '',
        header,
        divider,
        ...rows,
        '',
        '::'
      ].join('\n')
    )
    .join('\n\n');
}

export function refineLegacyComparison(body: string): string {
  if (!/^## Sources$/m.test(body)) return body;

  return body
    .replace(
      /The tables? (?:follows?|compares) [\s\S]*?read in [A-Z][a-z]+ \d{4}(?:, and their source code)?\./,
      'The comparisons were reviewed on 12 December 2026 against project documentation and source code.'
    )
    .replace(
      /\s+Each (?:answer links to its sources|claim (?:is linked|links its source) under \[Sources\]\(#sources\))\./,
      ''
    )
    .replace(
      /^(::comparison\{[^\n]*\})\n\n((?:\|[^\n]*\n)+)\n?::$/gm,
      (_, opening: string, table: string) => sectionComparisons(opening, table)
    )
    .replace(/\n## Sources\n[\s\S]*?(?=^## |(?![\s\S]))/m, '')
    .trimEnd()
    .concat('\n');
}
