import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
// @ts-expect-error — a plain-JS Node script with no type declarations.
import * as checkI18nScript from '../../scripts/check-i18n.js';

type Result = { errors: string[]; exempt: string[]; tables: number; pairs: number };
const { checkI18n, tokens } = checkI18nScript as {
  checkI18n(text: string, minTables?: number): Result;
  tokens(s: string): string[];
};

/**
 * scripts/check-i18n.js — the parity guard over src/svelte/lib/i18n.ts's
 * locale tables (`npm run lint:i18n`): the same keys in every locale, and
 * for each key the same `{var}` tokens interpolate() fills.
 */

const source = (body: string): string => `export type Locale = 'fr' | 'en';\n${body}`;

describe('tokens', () => {
  it('lists the distinct {var} names, sorted', () => {
    expect(tokens('{n} sur {total} — {n}')).toEqual(['n', 'total']);
    expect(tokens('Aucun')).toEqual([]);
    // Not a token: interpolate() replaces `{name}` with word characters only.
    expect(tokens('{ n } {a-b}')).toEqual([]);
  });
});

describe('checkI18n', () => {
  it('passes tables with the same keys and tokens, in any order', () => {
    const { errors, pairs } = checkI18n(
      source(`const T: Record<Locale, Record<string, string>> = {
  fr: { shown: '{shown} sur {total}', none: 'Aucun' },
  en: { none: 'None', shown: '{total} total, {shown} shown' },
};`),
      1,
    );
    expect(errors).toEqual([]);
    expect(pairs).toBe(2);
  });

  it('names a key whose tokens differ, with both sides', () => {
    const { errors } = checkI18n(
      source(`const T: Record<Locale, Record<string, string>> = {
  fr: { results: '{n} résultats', range: 'De {from} à {to}' },
  en: { results: '{count} results', range: 'From {from}' },
};`),
      1,
    );
    expect(errors).toEqual([
      'T.results: {var} tokens differ (fr {n} vs en {count})',
      'T.range: {var} tokens differ (fr {from} {to} vs en {from})',
    ]);
  });

  it('reports a missing key once, not again as a token mismatch', () => {
    const { errors } = checkI18n(
      source(`const T: Record<Locale, Record<string, string>> = {
  fr: { a: '{n}', b: 'B' },
  en: { b: 'B' },
};`),
      1,
    );
    expect(errors).toEqual(['T.en is missing 1 key(s) present in fr: a']);
  });

  it('exempts a Partial<Record<Locale, …>> table from both checks, and says so', () => {
    const { errors, exempt } = checkI18n(
      source(`const C: Partial<Record<Locale, Record<string, string>>> = {
  fr: { x: '{n}' },
};`),
      1,
    );
    expect(errors).toEqual([]);
    expect(exempt).toEqual(['C (fr only)']);
  });

  it('fails when it finds fewer tables than the floor', () => {
    expect(checkI18n(source(''), 1).errors[0]).toMatch(/found only 0 locale tables/);
  });

  it('passes on the real i18n.ts', () => {
    const text = readFileSync(
      join(import.meta.dirname, '..', '..', 'src', 'svelte', 'lib', 'i18n.ts'),
      'utf8',
    );
    expect(checkI18n(text).errors).toEqual([]);
  });
});
