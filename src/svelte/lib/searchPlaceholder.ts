import type { IwacBootstrap } from './types';
import { countryLabel, translate, type Locale } from './i18n';

/** Country presets from PresetCatalog.php → canonical `country_ss` value. */
const PRESET_COUNTRIES: Record<string, string> = {
  benin: 'Bénin',
  'burkina-faso': 'Burkina Faso',
  'cote-divoire': "Côte d'Ivoire",
  niger: 'Niger',
  nigeria: 'Nigeria',
  togo: 'Togo',
};

/** Idiomatic French "de + article" forms for the six corpus countries. */
const FR_COUNTRY_OF: Record<string, string> = {
  Bénin: 'du Bénin',
  'Burkina Faso': 'du Burkina Faso',
  "Côte d'Ivoire": "de Côte d'Ivoire",
  Niger: 'du Niger',
  Nigéria: 'du Nigéria',
  Togo: 'du Togo',
};

/** English display spellings where the indexed value carries a French accent. */
const EN_COUNTRY: Record<string, string> = {
  Bénin: 'Benin',
  Nigéria: 'Nigeria',
};

const TYPES = ['article', 'publication', 'document', 'photograph'] as const;

// Recognise only the simple equality locks used by the search forms.
// Ambiguous, multi-value or disjunctive expressions retain the generic hint.
function parseLockedScope(filters = '') {
  const clauses = filters.includes('||') ? [] : filters.split('&&').map((s) => s.trim());
  function value(field: string) {
    const prefix = field + ':=';
    const matches = clauses.filter((s) => s.startsWith(prefix));
    if (matches.length !== 1) return null;
    const raw = matches[0]?.slice(prefix.length).trim() ?? '';
    const single = raw.startsWith('[') && raw.endsWith(']') ? raw.slice(1, -1).trim() : raw;
    return /^`?([\p{L} '’-]+)`?$/u.exec(single)?.[1] ?? null;
  }
  return {
    country: value('country_ss'),
    type: value('type_s'),
    isItemSet: clauses.some((s) => s.startsWith('item_set_ids:=')),
  };
}

function formatCountryScope(country: string, locale: Locale): string {
  if (locale === 'fr') {
    const canonical = countryLabel(country, 'fr');
    return FR_COUNTRY_OF[canonical] ?? `(${canonical})`;
  }
  return EN_COUNTRY[country] ?? countryLabel(country, 'en');
}

/**
 * Contextual placeholder (and accessible name) for a search box, derived from
 * the surface's actual scope — entity index, item set, references, audiovisual,
 * single country, preset, or single content type — in FR or EN.
 */
export function searchPlaceholder(
  bootstrap: Pick<IwacBootstrap, 'block_id' | 'card' | 'preset' | 'locked_filters'>,
  locale: Locale,
): string {
  const preset = (bootstrap.preset ?? '').trim().toLowerCase();
  if (bootstrap.card === 'entity' || preset === 'index') {
    return translate(locale, 'search_placeholder_index');
  }

  const locked = parseLockedScope(bootstrap.locked_filters);
  if (String(bootstrap.block_id) === 'set' || locked.isItemSet) {
    return translate(locale, 'search_placeholder_set');
  }

  if (preset === 'references' || locked.type === 'reference') {
    return translate(locale, 'search_placeholder_references');
  }
  if (preset === 'audiovisual' || locked.type === 'audiovisual') {
    return translate(locale, 'search_placeholder_audiovisual');
  }

  const country = PRESET_COUNTRIES[preset] ?? locked.country;
  if (country) {
    return translate(locale, 'search_placeholder_country', {
      country: formatCountryScope(country, locale),
    });
  }

  const type = TYPES.find((name) => name === locked.type);
  return translate(locale, type ? `search_placeholder_${type}` : 'search_placeholder');
}
