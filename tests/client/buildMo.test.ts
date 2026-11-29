import { execFileSync } from 'node:child_process';
import { copyFileSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
// @ts-expect-error — a plain-JS Node script with no type declarations.
import * as buildMo from '../../scripts/build-mo.js';

const { compileMo, parseMo, parsePo } = buildMo as {
  compileMo(entries: Map<string, string>): Buffer;
  parseMo(buf: Buffer): Map<string, string>;
  parsePo(text: string): Map<string, string>;
};

/**
 * scripts/build-mo.js — the hand-written compiler behind language/fr.mo, the
 * catalogue Omeka's translator actually loads. Its own parseMo() is no
 * witness to its compileMo(): a mistake shared by both would read back fine.
 * So the bytes are read here by an independent reader written from the GNU
 * gettext manual ("The Format of GNU MO Files"), the way Laminas' Gettext
 * loader reads them.
 *
 * The compiler supports plain entries only — no msgctxt, no msgid_plural (the
 * client owns every plural on the page) — and must refuse those rather than
 * drop them, so that refusal is pinned too.
 */

const MAGIC = 0x950412de;

interface MoFile {
  revision: number;
  count: number;
  hashSize: number;
  entries: Array<[string, string]>;
}

/** Read GNU .mo bytes per the manual: header, two descriptor tables, NUL-terminated strings. */
function readMo(buf: Buffer): MoFile {
  expect(buf.readUInt32LE(0)).toBe(MAGIC);
  const count = buf.readUInt32LE(8);
  const originals = buf.readUInt32LE(12);
  const translations = buf.readUInt32LE(16);
  const string = (table: number, i: number): string => {
    const length = buf.readUInt32LE(table + i * 8);
    const offset = buf.readUInt32LE(table + i * 8 + 4);
    // Every string is followed by a NUL the length does not count.
    expect(buf[offset + length]).toBe(0);
    return buf.toString('utf8', offset, offset + length);
  };
  const entries: Array<[string, string]> = [];
  for (let i = 0; i < count; i++) entries.push([string(originals, i), string(translations, i)]);
  return { revision: buf.readUInt32LE(4), count, hashSize: buf.readUInt32LE(20), entries };
}

const PO = `# A translator comment
#: src/A.php
msgid ""
msgstr ""
"Content-Type: text/plain; charset=UTF-8\\n"
"Plural-Forms: nplurals=2; plural=(n > 1);\\n"

#, php-format
msgid "%d items"
msgstr "%d éléments"

msgid "Say \\"hi\\"\\tthen\\\\leave"
msgstr "Dis \\"salut\\"\\tpuis\\\\pars"

msgid ""
"Two "
"lines"
msgstr ""
"Deux "
"lignes\\n"

msgid "Zebra"
msgstr "Zèbre"

msgid "Éditer"
msgstr "Edit"

msgid "apostrophe"
msgstr "l\\'apostrophe"
`;

describe('parsePo', () => {
  it('reads the header, escapes and continued strings', () => {
    const catalogue = parsePo(PO);
    expect(catalogue.get('')).toBe(
      'Content-Type: text/plain; charset=UTF-8\nPlural-Forms: nplurals=2; plural=(n > 1);\n',
    );
    expect(catalogue.get('%d items')).toBe('%d éléments');
    expect(catalogue.get('Say "hi"\tthen\\leave')).toBe('Dis "salut"\tpuis\\pars');
    expect(catalogue.get('Two lines')).toBe('Deux lignes\n');
    expect(catalogue.get('apostrophe')).toBe("l'apostrophe");
    expect(catalogue.size).toBe(7);
  });

  it.each([
    ['a context', 'msgctxt "menu"\nmsgid "Open"\nmsgstr "Ouvrir"\n'],
    ['a plural entry', 'msgid "%d item"\nmsgid_plural "%d items"\nmsgstr[0] "a"\nmsgstr[1] "b"\n'],
  ])('refuses %s rather than dropping it', (_name, text) => {
    expect(() => parsePo(text)).toThrow(/unsupported PO syntax/);
  });

  it('refuses a duplicate msgid and a msgid with no msgstr', () => {
    expect(() => parsePo('msgid "a"\nmsgstr "1"\nmsgid "a"\nmsgstr "2"\n')).toThrow(/duplicate/);
    expect(() => parsePo('msgid "a"\nmsgid "b"\nmsgstr "2"\n')).toThrow(/no msgstr/);
    expect(() => parsePo('msgstr "orphan"\n')).toThrow(/msgstr without msgid/);
  });
});

describe('compileMo', () => {
  it('writes a GNU .mo an independent reader takes back to the same catalogue', () => {
    const catalogue = parsePo(PO);
    const mo = readMo(compileMo(catalogue));
    expect(mo.revision).toBe(0);
    expect(mo.count).toBe(catalogue.size);
    expect(mo.hashSize).toBe(0);
    expect(new Map(mo.entries)).toEqual(catalogue);
  });

  it('sorts the originals by their UTF-8 bytes, as the lookup by bisection needs', () => {
    const mo = readMo(compileMo(parsePo(PO)));
    const ids = mo.entries.map(([id]) => id);
    // The header (empty msgid) first; "É" (0xC3 0x89) after every ASCII key.
    expect(ids).toEqual([
      '',
      '%d items',
      'Say "hi"\tthen\\leave',
      'Two lines',
      'Zebra',
      'apostrophe',
      'Éditer',
    ]);
  });

  it('reads back through its own parser too', () => {
    const catalogue = parsePo(PO);
    expect(parseMo(compileMo(catalogue))).toEqual(catalogue);
  });

  it('compiles an empty catalogue to a bare header', () => {
    const bytes = compileMo(new Map());
    expect(bytes.length).toBe(28);
    expect(readMo(bytes).entries).toEqual([]);
  });
});

describe('the command line', () => {
  // The script resolves language/ next to its own folder, so it runs from a
  // copy laid out the same way over a catalogue of the test's own.
  let dir: string;
  let script: string;
  const po = (): string => join(dir, 'language', 'fr.po');
  const mo = (): string => join(dir, 'language', 'fr.mo');
  const run = (...args: string[]): { status: number; output: string } => {
    try {
      const output = execFileSync(process.execPath, [script, ...args], {
        encoding: 'utf8',
        stdio: ['ignore', 'pipe', 'pipe'],
      });
      return { status: 0, output };
    } catch (e) {
      const error = e as { status: number; stderr: string };
      return { status: error.status, output: error.stderr };
    }
  };

  beforeEach(() => {
    dir = mkdtempSync(join(tmpdir(), 'iwac-build-mo-'));
    mkdirSync(join(dir, 'scripts'));
    mkdirSync(join(dir, 'language'));
    script = join(dir, 'scripts', 'build-mo.js');
    copyFileSync(join(import.meta.dirname, '..', '..', 'scripts', 'build-mo.js'), script);
    writeFileSync(po(), PO);
  });

  afterEach(() => {
    rmSync(dir, { recursive: true, force: true });
  });

  it('writes fr.mo, which --check then accepts', () => {
    const build = run();
    expect(build.status).toBe(0);
    expect(build.output).toContain('6 strings');
    expect(new Map(readMo(readFileSync(mo())).entries)).toEqual(parsePo(PO));
    expect(run('--check').status).toBe(0);
  });

  it('--check fails when fr.mo is missing', () => {
    const check = run('--check');
    expect(check.status).toBe(1);
    expect(check.output).toContain('missing or unreadable');
  });

  it('--check fails when fr.po changed after fr.mo was built', () => {
    expect(run().status).toBe(0);
    writeFileSync(po(), PO.replace('"Zèbre"', '"Âne"'));
    const check = run('--check');
    expect(check.status).toBe(1);
    expect(check.output).toContain('does not match');
  });

  it('--check compares catalogues, not bytes: a fr.mo laid out otherwise passes', () => {
    // msgfmt writes a hash table this compiler leaves out; any valid layout
    // of the same catalogue is the same catalogue.
    const catalogue = parsePo(PO);
    const bytes = compileMo(catalogue);
    const padded = Buffer.concat([bytes, Buffer.alloc(16)]);
    writeFileSync(mo(), padded);
    expect(run('--check').status).toBe(0);
  });

  it('refuses a catalogue without its header entry', () => {
    writeFileSync(po(), 'msgid "a"\nmsgstr "b"\n');
    const build = run();
    expect(build.status).toBe(1);
    expect(build.output).toContain('no header entry');
  });
});
