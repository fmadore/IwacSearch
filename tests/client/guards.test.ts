import { spawnSync } from 'node:child_process';
import { cpSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

/**
 * The guards themselves, run as CI runs them on a copy of the files they
 * read: each must pass as committed and fail on the mistake it exists for.
 * A guard that stopped looking still prints its ✅.
 */

let copy: string;

beforeEach(() => {
  copy = mkdtempSync(join(tmpdir(), 'iwac-guards-'));
});
afterEach(() => {
  rmSync(copy, { recursive: true, force: true });
});

function copyFiles(...paths: string[]): void {
  for (const path of paths) cpSync(path, join(copy, path), { recursive: true });
}

function edit(file: string, from: string | RegExp, to: string): void {
  const path = join(copy, file);
  const before = readFileSync(path, 'utf8');
  const after = before.replace(from, to);
  expect(after, `${file} no longer contains ${from}`).not.toBe(before);
  writeFileSync(path, after);
}

function run(script: string, ...args: string[]): { ok: boolean; output: string } {
  const result = spawnSync(process.execPath, [join(copy, 'scripts', script), ...args], {
    encoding: 'utf8',
  });
  return { ok: result.status === 0, output: result.stdout + result.stderr };
}

describe('check-schema-drift.js', () => {
  beforeEach(() => copyFiles('scripts', 'data', 'src'));

  it('passes as committed', () => {
    const { ok, output } = run('check-schema-drift.js');
    expect(output).not.toContain('❌');
    expect(ok).toBe(true);
  });

  it.each([
    ['data/schema.yaml', 'alt_title_txt', 'CONTENT_QUERY_BY'],
    ['data/schema.yaml', 'creator_sort', 'SORT_OPTIONS'],
    ['data/schema-index.yaml', 'entity_aliases_txt', 'ENTITY_QUERY_BY'],
    ['data/schema-index.yaml', 'authored_count', 'SORT_OPTIONS_ENTITY'],
  ])('fails when %s renames %s', (file, field, list) => {
    edit(file, new RegExp(`name: ${field}\\b`), `name: ${field}_renamed`);
    const { ok, output } = run('check-schema-drift.js');
    expect(ok).toBe(false);
    expect(output).toMatch(new RegExp(`${list}\\b.*'${field}'`));
  });

  it('fails when a sort field loses sort: true', () => {
    edit('data/schema.yaml', /(name: creator_sort, type: string), sort: true/, '$1');
    const { ok, output } = run('check-schema-drift.js');
    expect(ok).toBe(false);
    expect(output).toContain("sorts by 'creator_sort'");
  });
});

describe('check-versions.js', () => {
  const version = (JSON.parse(readFileSync('package.json', 'utf8')) as { version: string }).version;

  beforeEach(() => {
    copyFiles('scripts', 'config/module.ini', 'package.json', 'package-lock.json');
    copyFiles('CITATION.cff', 'CHANGELOG.md');
    // Whatever is unreleased in the working tree right now.
    edit('CHANGELOG.md', /^## \[Unreleased\][^]*?(?=^## \[)/m, '## [Unreleased]\n\n- Not yet.\n\n');
  });

  it('allows unreleased entries between releases', () => {
    expect(run('check-versions.js').ok).toBe(true);
  });

  it('refuses a tag while entries are unreleased', () => {
    const { ok, output } = run('check-versions.js', `v${version}`);
    expect(ok).toBe(false);
    expect(output).toContain('[Unreleased] still has entries');
  });

  it('accepts the tag once nothing is', () => {
    edit('CHANGELOG.md', '- Not yet.\n\n', '');
    expect(run('check-versions.js', `v${version}`).ok).toBe(true);
  });
});
