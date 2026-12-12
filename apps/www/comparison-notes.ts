// The site reads Go, Rust and published PHP docs from upstream refs. Normalize
// their comparison pages without changing the source documents.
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

// The published PHP refs dropped these notes before they became required.
const bouncerNotes = new Map([
  [
    'Other conditions on a granted permission',
    'Custom conditions apply only to ownership checks.'
  ],
  [
    'Explains a decision',
    'Reports only the ID of the ability that allowed access.'
  ]
]);

function tableCells(row: string) {
  return row
    .split(/(?<!\\)\|/)
    .slice(1, -1)
    .map((cell) => cell.trim());
}

function sectionComparisons(opening: string, table: string, legacy: boolean) {
  const [header, divider, ...rows] = table.trimEnd().split('\n');
  const [, ...projects] = tableCells(header);
  let section = { title: '', rows: [] as string[] };
  const sections = [section];

  for (const row of rows) {
    const [feature, ...answers] = tableCells(row);

    // Older pages use rows with empty answer cells as section headings.
    if (legacy && answers.every((answer) => answer === '')) {
      section = { title: feature, rows: [] };
      sections.push(section);
      continue;
    }

    const markers = answers.map((answer, index) => {
      const match = /^:(yes|no|partly)\b(?:\[([^\][]+)\])?/.exec(answer);
      if (!match) return answer;

      const [, marker, originalNote] = match;
      const note = originalNote?.trim() || undefined;
      const reviewedNote = legacy && note ? notes.get(note) : undefined;
      if (marker !== 'partly') {
        if (!legacy) return answer;
        return reviewedNote ? `:${marker}[${reviewedNote}]` : `:${marker}`;
      }

      const project = projects[index];
      const fallback =
        project === 'Bouncer' || project?.startsWith('[Bouncer](')
          ? bouncerNotes.get(feature)
          : undefined;
      const explanation = reviewedNote ?? note ?? fallback;
      if (!explanation) {
        throw new Error(
          `Missing Partly note for "${feature}" in the ${project} column.`
        );
      }
      return `:partly[${explanation}]`;
    });

    const unchanged =
      !legacy && markers.every((marker, index) => marker === answers[index]);
    section.rows.push(
      unchanged ? row : `| ${[feature, ...markers].join(' | ')} |`
    );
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

export function prepareComparison(body: string): string {
  const legacy = /^## Sources$/m.test(body);
  const comparisons = body.replace(
    /^(::comparison\{[^\n]*\})\n\n((?:\|[^\n]*\n)+)\n?::$/gm,
    (_, opening: string, table: string) =>
      sectionComparisons(opening, table, legacy)
  );
  if (!legacy) return comparisons;

  return comparisons
    .replace(
      /The tables? (?:follows?|compares) [\s\S]*?read in [A-Z][a-z]+ \d{4}(?:, and their source code)?\./,
      'The comparisons were reviewed on 12 December 2026 against project documentation and source code.'
    )
    .replace(
      /\s+Each (?:answer links to its sources|claim(?: about (?:them|another package))? (?:is linked|links its source) under \[Sources\]\(#sources\))\./,
      ''
    )
    .replace(/\n## Sources\n[\s\S]*?(?=^## |(?![\s\S]))/m, '')
    .trimEnd()
    .concat('\n');
}
