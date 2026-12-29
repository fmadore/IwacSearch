import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import type { Locale } from '../../src/svelte/lib/i18n';
import { searchPlaceholder } from '../../src/svelte/lib/searchPlaceholder';
import type { IwacBootstrap } from '../../src/svelte/lib/types';

type Scope = Pick<IwacBootstrap, 'block_id' | 'card' | 'preset' | 'locked_filters'>;

function ph(overrides: Partial<Scope>, locale: Locale): string {
  return searchPlaceholder(
    {
      block_id: 'standalone',
      card: 'content',
      locked_filters: '',
      ...overrides,
    },
    locale,
  );
}

describe('searchPlaceholder', () => {
  it('uses the collection placeholder for unscoped surfaces', () => {
    expect(ph({}, 'fr')).toBe('Rechercher dans la collection…');
    expect(ph({}, 'en')).toBe('Search the collection…');
    expect(ph({ preset: 'all' }, 'fr')).toBe('Rechercher dans la collection…');
    expect(ph({ preset: 'all' }, 'en')).toBe('Search the collection…');
  });

  it('uses the entity-index placeholder from either card=entity or preset=index', () => {
    expect(ph({ card: 'entity' }, 'fr')).toBe("Rechercher dans l'index des entités…");
    expect(ph({ card: 'entity' }, 'en')).toBe('Search the entity index…');
    expect(ph({ preset: 'index' }, 'fr')).toBe("Rechercher dans l'index des entités…");
    expect(ph({ preset: 'index' }, 'en')).toBe('Search the entity index…');
  });

  it('uses the item-set placeholder for item-set surfaces and item_set_ids locks', () => {
    expect(ph({ block_id: 'set' }, 'fr')).toBe('Rechercher dans cet ensemble…');
    expect(ph({ block_id: 'set' }, 'en')).toBe('Search this set…');
    expect(ph({ block_id: 9, locked_filters: 'item_set_ids:=42' }, 'fr')).toBe(
      'Rechercher dans cet ensemble…',
    );
    expect(ph({ block_id: 9, locked_filters: 'item_set_ids:=[42]' }, 'en')).toBe(
      'Search this set…',
    );
  });

  it('specialises references and audiovisual presets and type locks', () => {
    expect(ph({ preset: 'references' }, 'fr')).toBe('Rechercher dans les références…');
    expect(ph({ preset: 'references' }, 'en')).toBe('Search the references…');
    expect(ph({ locked_filters: 'type_s:=reference' }, 'fr')).toBe(
      'Rechercher dans les références…',
    );
    expect(ph({ preset: 'audiovisual' }, 'fr')).toBe("Rechercher dans l'audiovisuel…");
    expect(ph({ preset: 'audiovisual' }, 'en')).toBe('Search audiovisual records…');
    expect(ph({ locked_filters: 'type_s:=[`audiovisual`]' }, 'en')).toBe(
      'Search audiovisual records…',
    );
  });

  it('formats all six corpus countries idiomatically in French and English', () => {
    const cases: Array<[string, string, string]> = [
      ['benin', 'Rechercher dans les sources du Bénin…', 'Search Benin sources…'],
      [
        'burkina-faso',
        'Rechercher dans les sources du Burkina Faso…',
        'Search Burkina Faso sources…',
      ],
      [
        'cote-divoire',
        "Rechercher dans les sources de Côte d'Ivoire…",
        "Search Côte d'Ivoire sources…",
      ],
      ['niger', 'Rechercher dans les sources du Niger…', 'Search Niger sources…'],
      ['nigeria', 'Rechercher dans les sources du Nigéria…', 'Search Nigeria sources…'],
      ['togo', 'Rechercher dans les sources du Togo…', 'Search Togo sources…'],
    ];
    for (const [preset, fr, en] of cases) {
      expect(ph({ preset }, 'fr')).toBe(fr);
      expect(ph({ preset }, 'en')).toBe(en);
    }
  });

  it('infers country and content-type scopes from unambiguous locked_filters', () => {
    expect(ph({ locked_filters: 'country_ss:=`Bénin` && type_s:!=reference' }, 'fr')).toBe(
      'Rechercher dans les sources du Bénin…',
    );
    expect(
      ph({ locked_filters: "country_ss:=[`Côte d'Ivoire`] && type_s:!=reference" }, 'en'),
    ).toBe("Search Côte d'Ivoire sources…");
    expect(ph({ locked_filters: 'country_ss:=Benin' }, 'fr')).toBe(
      'Rechercher dans les sources du Bénin…',
    );
    expect(ph({ locked_filters: 'country_ss:=Bénin' }, 'en')).toBe('Search Benin sources…');
    expect(ph({ locked_filters: 'type_s:=[`article`]' }, 'fr')).toBe(
      'Rechercher dans les articles de presse…',
    );
    expect(ph({ locked_filters: 'type_s:=[`photograph`]' }, 'en')).toBe('Search photographs…');
  });

  it('falls back to the collection placeholder for multi-value or disjunctive locks', () => {
    for (const locked_filters of [
      'country_ss:=[`Bénin`,`Togo`]',
      'country_ss:=`Bénin` || country_ss:=`Togo`',
      'country_ss:=`Bénin` && country_ss:=`Togo`',
      'type_s:=[`article`,`publication`]',
    ]) {
      expect(ph({ locked_filters }, 'fr')).toBe('Rechercher dans la collection…');
      expect(ph({ locked_filters }, 'en')).toBe('Search the collection…');
    }
  });

  it('never emits the English acronym IWAC in French placeholders or UI strings', () => {
    const presets = [
      undefined,
      'all',
      'index',
      'references',
      'audiovisual',
      'benin',
      'burkina-faso',
      'cote-divoire',
      'niger',
      'nigeria',
      'togo',
    ];
    for (const preset of presets) {
      expect(ph({ preset }, 'fr')).not.toMatch(/\bIWAC\b/i);
    }
    const i18nSource = readFileSync('src/svelte/lib/i18n.ts', 'utf8');
    const frBlock = /const STRINGS[\s\S]*?\bfr:\s*\{([\s\S]*?)\n {2}\},\n {2}en:/.exec(
      i18nSource,
    )?.[1];
    expect(frBlock).toBeTruthy();
    expect(frBlock?.replace(/^\s*\/\/.*$/gm, '')).not.toMatch(/\bIWAC\b/i);
  });
});
