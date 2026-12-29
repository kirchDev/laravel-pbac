import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { once } from 'node:events';
import { createWriteStream } from 'node:fs';
import { mkdir, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';

// After installing the site dependencies, run node --test apps/www/tests/compatibility.test.mjs.
const site = createRequire(import.meta.url);
const child = (parent, name) =>
  createRequire(parent.resolve(name + '/package.json'));
const nuxt = child(site, 'nuxt');
const nitro = child(child(nuxt, '@nuxt/nitro-server'), 'nitropack');
const nft = child(nitro, '@vercel/nft');
const gyp = child(nft, '@mapbox/node-pre-gyp');

test('Nuxt Content validates input and retains both editor APIs', async () => {
  const duxt = createRequire(site.resolve('@kirchdev/duxt'));
  const dir = dirname(duxt.resolve('@nuxt/content'));
  const { z, property } = await import(pathToFileURL(join(dir, 'module.mjs')));
  const editor = { input: 'icon' };
  const schema = z.object({
    icon: z.string().editor(editor),
    search: z.boolean().default(true),
    toc: z.union([z.boolean(), z.object({ maxDepth: z.number() })]),
    labels: z.array(z.object({ text: property(z.string()).editor(editor) }))
  });
  const page = {
    icon: 'lucide:route',
    toc: { maxDepth: 3 },
    labels: [{ text: 'PHP' }]
  };
  assert.equal(schema.parse(page).search, true);
  assert.equal(
    schema.safeParse({ ...page, toc: { maxDepth: '3' } }).success,
    false
  );
  assert.equal(
    schema.safeParse({ ...page, labels: [{ text: 0 }] }).success,
    false
  );
  for (const ext of ['mjs', 'cjs']) {
    const file = join(dir, 'chunks', 'zod4.' + ext);
    const converter =
      ext === 'mjs' ? await import(pathToFileURL(file)) : site(file);
    const {
      definitions: { Page }
    } = converter.toJSONSchema(schema, 'Page');
    assert.ok(Page.required.includes('icon'));
    assert.ok(!Page.required.includes('search'));
    assert.equal(Page.properties.search.default, true);
    assert.deepEqual(Page.properties.icon.$content.editor, editor);
    assert.deepEqual(
      Page.properties.labels.items.properties.text.$content.editor,
      editor
    );
  }
});

test('node-pre-gyp packages and reinstalls a staged file', async (t) => {
  const cwd = await mkdtemp(join(tmpdir(), 'site-install-'));
  t.after(() => rm(cwd, { force: true, recursive: true }));
  const bin = gyp.resolve('./bin/node-pre-gyp');
  const binary = {
    host: pathToFileURL(join(cwd, 'build/stage')).href + '/',
    module_name: 'example',
    module_path: 'binding'
  };
  const info = { name: 'example', version: '1.0.0', main: 'index.cjs', binary };
  const manifest = join(cwd, 'package.json');
  await writeFile(manifest, JSON.stringify(info));
  const file = join(cwd, 'binding', 'example.node');
  assert.equal(nft('@mapbox/node-pre-gyp').find(manifest, {}), file);
  await mkdir(dirname(file));
  await writeFile(file, 'fixture');
  const run = (cmd) =>
    execFileSync(process.execPath, [bin, cmd], { cwd, timeout: 10000 });
  run('package');
  await rm(dirname(file), { recursive: true });
  run('install');
  assert.equal(await readFile(file, 'utf8'), 'fixture');
});

test('Archiver includes directories and filters globs', async (t) => {
  const { TarArchive } = await import(pathToFileURL(nitro.resolve('archiver')));
  const cwd = await mkdtemp(join(tmpdir(), 'site-archive-'));
  t.after(() => rm(cwd, { force: true, recursive: true }));
  const docs = join(cwd, 'docs');
  await mkdir(docs);
  await writeFile(join(docs, 'index.md'), 'Page');
  await writeFile(join(docs, 'note.txt'), 'Note');
  const file = join(cwd, 'pages.tar');
  const out = createWriteStream(file);
  const closed = once(out, 'close');
  const archive = new TarArchive();
  archive.on('error', (err) => out.destroy(err));
  archive.pipe(out);
  archive.directory(docs, 'all');
  archive.glob('*.md', { cwd: docs }, { prefix: 'selected' });
  await archive.finalize();
  await closed;
  const names = [];
  await gyp('tar').list({ file, onEntry: (entry) => names.push(entry.path) });
  assert.deepEqual(names.sort(), [
    'all/index.md',
    'all/note.txt',
    'selected/index.md'
  ]);
});
