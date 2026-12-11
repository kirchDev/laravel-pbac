// The site reads Go, Rust and older PHP docs from their upstream refs. Move
// citations into cells with the original two-table layout when parsing them.
const legacyNotes: Record<string, ReadonlyMap<string, string>> = {
  'laravel-pbac': new Map([
    ['With the teams feature.', 'Requires the teams feature.'],
    ['One team key.', 'One team key.'],
    ['One scope ID.', 'One scope ID.'],
    ['One level.', 'One level.'],
    ['Has to be enabled.', 'Has to be enabled.'],
    [
      'Everything, or everything on a model.',
      'Everything, or everything on a model.'
    ],
    ['With a policy, also for guests.', 'Also applies to guests.']
  ]),
  'laravel-go-pbac': new Map([
    [
      'Through an adapter, such as GORM or SQL.',
      'Requires a database adapter.'
    ],
    ['With domains.', 'Requires a domain-aware model.'],
    ['One level.', 'One level.'],
    ['Roles can inherit roles.', 'Through role-to-role inheritance.'],
    ['With an access policy, also for guests.', 'Also applies to guests.'],
    ['With the deny-override effect.', 'Requires the deny-override effect.'],
    [
      'A cached enforcer, per process. Role changes need `InvalidateCache()`.',
      'Per process. Role changes require cache invalidation.'
    ]
  ]),
  'laravel-rust-pbac': new Map([
    [
      'Through a database adapter, such as Diesel or SQLx.',
      'Requires a database adapter.'
    ],
    [
      'You pass policies and entities with every request.',
      'Pass policies and entities with every request.'
    ],
    ['With domains.', 'Requires a domain-aware model.'],
    ['One level, through a team.', 'One level, through a team.'],
    ['With an access policy, also for guests.', 'Also applies to guests.'],
    [
      'With a deny-override effect in the model.',
      'Requires the deny-override effect.'
    ],
    [
      'With the `explain` feature, `enforce_ex` returns the matching rules.',
      'Requires the `explain` feature.'
    ]
  ])
};

const tableCells = (row: string) =>
  row
    .split(/(?<!\\)\|/)
    .slice(1, -1)
    .map((cell) => cell.trim());

export function refineLegacyComparison(body: string): string {
  const block =
    /^::comparison\{highlight="(laravel(?:-go|-rust)?-pbac)"\}\n\n((?:\|[^\n]*\n)+)\n?::$/m.exec(
      body
    );
  if (!block) return body;

  const sources = /^## Sources\n\n[^\n]+\n\n((?:\|[^\n]*\n)+)/m.exec(
    body.slice(block.index + block[0].length)
  );
  if (!sources) return body;

  const notes = legacyNotes[block[1]];
  const citations = new Map(
    sources[1]
      .trimEnd()
      .split('\n')
      .slice(2)
      .map((row) => {
        const [feature, ...links] = tableCells(row);
        return [feature, links];
      })
  );
  const rows = block[2].trimEnd().split('\n');
  const table = rows.map((row, index) => {
    if (index < 2) return row;
    const [feature, ...answers] = tableCells(row);
    const links = citations.get(feature);
    if (!links || links.length !== answers.length) return row;

    const cells = answers.map((cell, column) => {
      const match = /^:(yes|no|partly)(?:\[(.+)\])?$/.exec(cell);
      const citation = links[column].replace(/^\[[^\]]+\](?=\()/, '[Source]');
      if (!match || !citation.startsWith('[Source](')) return cell;

      const [, mark, original] = match;
      const note = mark === 'partly' ? original : notes.get(original);
      return `:${mark}${note ? `[${note}]` : ''} ${citation}`;
    });
    return `| ${[feature, ...cells].join(' | ')} |`;
  });
  return body.replace(block[2], `${table.join('\n')}\n`);
}
