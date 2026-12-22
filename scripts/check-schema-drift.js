#!/usr/bin/env node
/**
 * Schema ↔ catalog ↔ labels drift guard.
 *
 * "Schema is the contract" (CLAUDE.md) — but three hand-maintained maps
 * mirror it and have drifted before: creator_ss was facet:true in
 * data/schema.yaml yet missing from FacetCatalog::FACETABLE_FIELDS, so the
 * admin block form silently couldn't offer it (fixed in 3.2.x, documented
 * in FacetCatalog.php). This check makes that class of bug a CI failure:
 *
 *   1. Every FacetCatalog::FACETABLE_FIELDS key must be declared in
 *      data/schema.yaml or data/schema-index.yaml with `facet: true`.
 *   2. Every FacetCatalog key must have a label in BOTH locales of
 *      i18n.ts FACET_LABELS (otherwise the UI silently falls back to
 *      humanise()).
 *   3. The two legacy-field rename maps — FacetCatalog::LEGACY_FIELD_ALIASES
 *      (saved page-block configs) and urlState.ts LEGACY_FILTER_FIELDS
 *      (share links) — must agree with each other, and every target must be
 *      a field data/schema.yaml actually declares. Added with the v4
 *      sentiment rename; a rename that lands in only one map resolves on one
 *      surface and silently drops the filter on the other.
 *   4. The AI-sentiment roster: AbstractMapper::SENTIMENT_MODELS (the one
 *      map of which annotators are indexed) must match data/schema.yaml's
 *      sentiment fields exactly — three per model, facetable — and the
 *      client's SENTIMENT_FIELDS / NUMERIC_FACET_FIELDS / FACET_LABELS must
 *      carry every one. Added when Gemma and Qwen joined (v9): a model row
 *      without its schema fields is stored but never indexed (no facet, and a
 *      filter on it fails the search), and a subjectivité field missing from
 *      NUMERIC_FACET_FIELDS 400s any search filtered on it.
 *   5. Filter quoting by schema type: every numeric facet field in either
 *      schema must be in i18n.ts NUMERIC_FACET_FIELDS and every boolean one
 *      in BOOLEAN_FACET_FIELDS (a backticked number or boolean 400s the
 *      search), each member of those sets must be a facet of that type, and
 *      ScopeFilters::NUMERIC_FIELDS must be exactly the numeric pickers of
 *      ScopeFilters::FIELDS (the block form's compiler of the same rule).
 *   6. The public projection: PublicSearchPolicy's exclude_fields names
 *      content fields, every client `exclude_fields` literal restates it,
 *      its highlight_full_fields is declared, and the export / map /
 *      typeahead include lists name only fields their collection declares
 *      and the key does not strip: an unknown or excluded field there is
 *      silently missing from every exported row or marker.
 *   7. The linked server sets: the collections' `synonym_sets` and
 *      `curation_sets` name SynonymsSync::SET_NAME and CurationSync::SET_NAME,
 *      the sets the rebuild provisions.
 *   8. The searched, highlighted and sorted fields: every name in
 *      SearchDefaults' query_by and highlight lists, and every sort order of
 *      FacetCatalog's two sort sets, is a field its collection declares (and
 *      can sort on). Typesense refuses a whole search over one unknown field,
 *      so a rename in a schema alone broke every query on that collection.
 *
 * It also prints (informational, non-fatal) the schema facet fields NOT in
 * the catalog, so deliberate exclusions stay visible.
 *
 * Zero-dependency by design: the schema files stick to the two field
 * styles below, and the PHP/TS maps are pure data literals. If parsing
 * finds implausibly few fields (format drift), the check FAILS rather
 * than passing on an empty set.
 *
 * Run: node scripts/check-schema-drift.js  (wired into `npm run lint`)
 */

import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const read = (rel) => readFileSync(join(root, rel), 'utf8');

/**
 * Extract field names + facet flags from one of the module's schema YAMLs.
 * Handles the two styles in use:
 *   - `- { name: country_ss, type: "string[]", facet: true, ... }`
 *   - `- name: embedding` followed by indented attribute lines
 */
function parseSchemaFields(yamlText, label) {
  const fields = new Map(); // name → { facet: boolean, sort: boolean, type: string }
  const lines = yamlText.split(/\r?\n/);
  let block = null; // { name, facet, sort, type } for the multi-line style

  const commit = () => {
    if (block) {
      fields.set(block.name, { facet: block.facet, sort: block.sort, type: block.type });
      block = null;
    }
  };

  for (const line of lines) {
    const inline = line.match(/^\s*-\s*\{\s*name:\s*([A-Za-z0-9_]+)\s*,(.*)\}\s*(#.*)?$/);
    if (inline) {
      commit();
      fields.set(inline[1], {
        facet: /facet:\s*true/.test(inline[2]),
        sort: /sort:\s*true/.test(inline[2]),
        type: inline[2].match(/type:\s*"?([a-z0-9[\]]+)"?/)?.[1] ?? '',
      });
      continue;
    }
    const blockStart = line.match(/^\s*-\s*name:\s*([A-Za-z0-9_]+)\s*(#.*)?$/);
    if (blockStart) {
      commit();
      block = { name: blockStart[1], facet: false, sort: false, type: '' };
      continue;
    }
    if (block) {
      if (/^\s*-\s/.test(line) || /^[A-Za-z]/.test(line)) {
        // Next list item or top-level key ends the block.
        commit();
      } else if (/^\s+facet:\s*true\s*(#.*)?$/.test(line)) {
        block.facet = true;
      } else if (/^\s+sort:\s*true\s*(#.*)?$/.test(line)) {
        block.sort = true;
      } else {
        const type = line.match(/^\s+type:\s*"?([a-z0-9[\]]+)"?\s*(#.*)?$/);
        if (type) block.type = type[1];
      }
    }
  }
  commit();

  if (fields.size < 5) {
    throw new Error(
      `${label}: parsed only ${fields.size} fields — the schema format has ` +
        'probably changed; update scripts/check-schema-drift.js.',
    );
  }
  return fields;
}

/**
 * The items of a top-level YAML list (`key:` then `  - item` lines), or null
 * when the key is absent.
 */
function parseYamlList(yamlText, key) {
  const lines = yamlText.split(/\r?\n/);
  const start = lines.findIndex((line) => line.startsWith(`${key}:`));
  if (start === -1) return null;
  const items = [];
  for (const line of lines.slice(start + 1)) {
    const item = line.match(/^\s+-\s*"?([A-Za-z0-9_]+)"?\s*(#.*)?$/);
    if (!item) break;
    items.push(item[1]);
  }
  return items;
}

/** Keys of FacetCatalog::FACETABLE_FIELDS (a pure-data PHP const). */
function parseFacetCatalog(phpText) {
  const start = phpText.indexOf('FACETABLE_FIELDS = [');
  if (start === -1) {
    throw new Error('FacetCatalog.php: FACETABLE_FIELDS not found — update the drift check.');
  }
  const end = phpText.indexOf('];', start);
  const body = phpText.slice(start, end);
  const keys = [...body.matchAll(/^\s*'([A-Za-z0-9_]+)'\s*=>/gm)].map((m) => m[1]);
  if (keys.length < 5) {
    throw new Error(
      `FacetCatalog.php: parsed only ${keys.length} FACETABLE_FIELDS keys — format drift?`,
    );
  }
  return keys;
}

/** field → set of locales that label it, from i18n.ts FACET_LABELS. */
function parseFacetLabels(tsText) {
  const start = tsText.indexOf('const FACET_LABELS');
  if (start === -1) {
    throw new Error('i18n.ts: FACET_LABELS not found — update the drift check.');
  }
  // The literal ends at the first `};` at column 0 after the declaration.
  const end = tsText.indexOf('\n};', start);
  const body = tsText.slice(start, end);

  const byLocale = new Map();
  let locale = null;
  for (const line of body.split(/\r?\n/)) {
    const loc = line.match(/^\s{2}([a-z]{2}):\s*\{\s*$/);
    if (loc) {
      locale = loc[1];
      continue;
    }
    const entry = line.match(/^\s{4}([A-Za-z0-9_]+):\s*'/);
    if (entry && locale) {
      if (!byLocale.has(entry[1])) byLocale.set(entry[1], new Set());
      byLocale.get(entry[1]).add(locale);
    }
  }
  if (byLocale.size < 5) {
    throw new Error(`i18n.ts: parsed only ${byLocale.size} FACET_LABELS keys — format drift?`);
  }
  return byLocale;
}

/**
 * Value of a PHP `public const NAME = '…'` string constant, with adjacent
 * `.`-concatenated parts joined. Used for the query_by / highlight field
 * lists in SearchDefaults.
 */
function parsePhpStringConst(phpText, name, label) {
  const re = new RegExp(`const\\s+${name}\\s*=\\s*([^;]+);`, 'm');
  const m = phpText.match(re);
  if (!m) {
    throw new Error(`${label}: const ${name} not found — update the drift check.`);
  }
  return [...m[1].matchAll(/'([^']*)'/g)].map((x) => x[1]).join('');
}

/**
 * Value of a TS `export const NAME = '…' + '…';` string constant.
 */
function parseTsStringConst(tsText, name, label) {
  const re = new RegExp(`const\\s+${name}\\s*=\\s*([^;]+);`, 'm');
  const m = tsText.match(re);
  if (!m) {
    throw new Error(`${label}: const ${name} not found — update the drift check.`);
  }
  return [...m[1].matchAll(/'([^']*)'/g)].map((x) => x[1]).join('');
}

/** Value of a PHP `const NAME = 123;` integer constant. */
function parsePhpIntConst(phpText, name, label) {
  const m = phpText.match(new RegExp(`const\\s+${name}\\s*=\\s*(\\d+)\\s*;`, 'm'));
  if (!m) {
    throw new Error(`${label}: const ${name} not found — update the drift check.`);
  }
  return Number(m[1]);
}

/** Value of a TS `export const NAME = 123;` integer constant. */
function parseTsIntConst(tsText, name, label) {
  const m = tsText.match(new RegExp(`const\\s+${name}\\s*=\\s*(\\d+)\\s*;`, 'm'));
  if (!m) {
    throw new Error(`${label}: const ${name} not found — update the drift check.`);
  }
  return Number(m[1]);
}

/**
 * A PHP `const NAME = [ 'key' => 'value', … ];` map, as a Map. Unlike
 * parsePhpSortConst this keeps the VALUES, which is what a rename map is.
 */
function parsePhpStringMap(phpText, name, label) {
  const start = phpText.indexOf(`${name} = [`);
  if (start === -1) {
    throw new Error(`${label}: const ${name} not found — update the drift check.`);
  }
  const body = phpText.slice(start, phpText.indexOf('];', start));
  const pairs = [...body.matchAll(/^\s*'([A-Za-z0-9_]+)'\s*=>\s*'([A-Za-z0-9_]+)'/gm)];
  return new Map(pairs.map((m) => [m[1], m[2]]));
}

/** A TS `const NAME: … = { key: 'value', … };` map, as a Map. */
function parseTsStringMap(tsText, name, label) {
  const start = tsText.indexOf(`const ${name}`);
  if (start === -1) {
    throw new Error(`${label}: const ${name} not found — update the drift check.`);
  }
  const body = tsText.slice(start, tsText.indexOf('\n};', start));
  const pairs = [...body.matchAll(/^\s*([A-Za-z0-9_]+):\s*'([A-Za-z0-9_]+)'/gm)];
  return new Map(pairs.map((m) => [m[1], m[2]]));
}

/** The quoted members of a TS `const NAME… = new Set([ '…', … ]);` literal. */
function parseTsStringSet(tsText, name, label) {
  const start = tsText.indexOf(`const ${name}`);
  if (start === -1) {
    throw new Error(`${label}: const ${name} not found — update the drift check.`);
  }
  const body = tsText.slice(start, tsText.indexOf(']);', start));
  return new Set([...body.matchAll(/'([A-Za-z0-9_]+)'/g)].map((m) => m[1]));
}

/** The members of a PHP `const NAME = [ 'a', 'b', … ];` list. */
function parsePhpStringList(phpText, name, label) {
  const start = phpText.indexOf(`const ${name} = [`);
  if (start === -1) {
    throw new Error(`${label}: const ${name} not found — update the drift check.`);
  }
  const body = phpText.slice(start, phpText.indexOf('];', start));
  return [...body.matchAll(/^\s*'([A-Za-z0-9_]+)'\s*,/gm)].map((m) => m[1]);
}

/** The value of a `'key' => '…'` entry in a PHP array literal. */
function parsePhpArrayString(phpText, key, label) {
  const m = phpText.match(new RegExp(`'${key}'\\s*=>\\s*'([^']*)'`));
  if (!m) {
    throw new Error(`${label}: '${key}' not found — update the drift check.`);
  }
  return m[1];
}

/** The members of a TS `const NAME = [ '…', … ].join(',');` field list. */
function parseTsJoinedList(tsText, name, label) {
  const start = tsText.indexOf(`const ${name} = [`);
  if (start === -1) {
    throw new Error(`${label}: const ${name} not found — update the drift check.`);
  }
  const body = tsText.slice(start, tsText.indexOf("].join(',')", start));
  const fields = [...body.matchAll(/^\s*'([A-Za-z0-9_]+)'\s*,/gm)].map((m) => m[1]);
  if (fields.length < 2) {
    throw new Error(`${label}: parsed only ${fields.length} ${name} entries — format drift?`);
  }
  return fields;
}

/** Sort values from a PHP `const NAME = [ 'value' => 'Label', … ];` map. */
function parsePhpSortConst(phpText, name, label) {
  const start = phpText.indexOf(`${name} = [`);
  if (start === -1) {
    throw new Error(`${label}: const ${name} not found — update the drift check.`);
  }
  const body = phpText.slice(start, phpText.indexOf('];', start));
  const values = [...body.matchAll(/^\s*'([^']+)'\s*=>/gm)].map((m) => m[1]);
  if (values.length === 0) {
    throw new Error(`${label}: parsed no ${name} entries — format drift?`);
  }
  return values;
}

/**
 * Sort values the client offers per card, from i18n.ts `sortOptions()`. The
 * entity branch is the `if (card === 'entity')` block; content is the rest.
 */
function parseTsSortOptions(tsText, label) {
  const start = tsText.indexOf('export function sortOptions');
  if (start === -1) {
    throw new Error(`${label}: sortOptions() not found — update the drift check.`);
  }
  const body = tsText.slice(start, tsText.indexOf('\n}', start));
  const split = body.indexOf('return [', body.indexOf("card === 'entity'"));
  const entityEnd = body.indexOf('];', split);
  const grab = (text) => [...text.matchAll(/value:\s*'([^']+)'/g)].map((m) => m[1]);
  const entity = grab(body.slice(split, entityEnd));
  const content = grab(body.slice(entityEnd));
  if (entity.length === 0 || content.length === 0) {
    throw new Error(`${label}: parsed no sortOptions values — format drift?`);
  }
  return { entity, content };
}

let failed = false;
const fail = (msg) => {
  failed = true;
  console.error(`❌ ${msg}`);
};

const sameList = (a, b) => a.length === b.length && a.every((v, i) => v === b[i]);

try {
  const contentFields = parseSchemaFields(read('data/schema.yaml'), 'data/schema.yaml');
  const indexFields = parseSchemaFields(read('data/schema-index.yaml'), 'data/schema-index.yaml');
  const catalogKeys = parseFacetCatalog(read('src/Browse/FacetCatalog.php'));
  const labels = parseFacetLabels(read('src/svelte/lib/i18n.ts'));

  // PER-SCHEMA, not OR-ed across the two. A key is checked against every
  // schema that DECLARES it: `country_ss` and `pub_year` exist in both
  // collections, and OR-ing meant losing `facet: true` in one of them stayed
  // green while that surface's facet panel quietly broke. A key declared in
  // only one schema is only checked there — that is the normal case, not a
  // problem (ocr_text is content-only, entity_type_s is index-only).
  const schemas = [
    { label: 'data/schema.yaml', fields: contentFields },
    { label: 'data/schema-index.yaml', fields: indexFields },
  ];

  for (const key of catalogKeys) {
    const declaredIn = schemas.filter((s) => s.fields.has(key));

    if (declaredIn.length === 0) {
      fail(`FacetCatalog key '${key}' is not declared in either schema YAML.`);
    }
    for (const schema of declaredIn) {
      if (!schema.fields.get(key).facet) {
        fail(
          `FacetCatalog key '${key}' is declared in ${schema.label} but not facet: true there` +
            (declaredIn.length > 1
              ? ` (it IS a facet in the other schema — the panel on this collection's surface will break).`
              : '.'),
        );
      }
    }

    const locales = labels.get(key);
    for (const locale of ['fr', 'en']) {
      if (!locales || !locales.has(locale)) {
        fail(`FacetCatalog key '${key}' has no '${locale}' label in i18n.ts FACET_LABELS.`);
      }
    }
  }

  // The per-collection lists the block form and normaliseFacets() read:
  // a field in the wrong one makes Typesense refuse a surface's whole search
  // (an entity-only facet on a Custom block), or hides a real facet.
  const entityFacetable = parsePhpStringList(
    read('src/Browse/FacetCatalog.php'),
    'ENTITY_FACETABLE_FIELDS',
    'FacetCatalog.php',
  );
  const entityOnly = parsePhpStringList(
    read('src/Browse/FacetCatalog.php'),
    'ENTITY_ONLY_FIELDS',
    'FacetCatalog.php',
  );
  for (const key of catalogKeys) {
    const inIndex = indexFields.has(key);
    const inContent = contentFields.has(key);
    if (inIndex !== entityFacetable.includes(key)) {
      fail(
        `FacetCatalog key '${key}' is ${inIndex ? '' : 'not '}declared in data/schema-index.yaml but ` +
          `${inIndex ? 'missing from' : 'listed in'} FacetCatalog::ENTITY_FACETABLE_FIELDS.`,
      );
    }
    if (inContent === entityOnly.includes(key)) {
      fail(
        `FacetCatalog key '${key}' is ${inContent ? '' : 'not '}declared in data/schema.yaml but ` +
          `${inContent ? 'listed in' : 'missing from'} FacetCatalog::ENTITY_ONLY_FIELDS.`,
      );
    }
  }
  for (const key of [...entityFacetable, ...entityOnly]) {
    if (!catalogKeys.includes(key)) {
      fail(
        `FacetCatalog per-collection list names '${key}', which FACETABLE_FIELDS does not offer.`,
      );
    }
  }

  // Informational: which catalog keys live in both collections. These are the
  // ones the per-schema check above earns its keep on.
  const shared = catalogKeys.filter((k) => contentFields.has(k) && indexFields.has(k));
  if (shared.length > 0) {
    console.log(`ℹ catalog keys declared in BOTH schemas (checked per file): ${shared.join(', ')}`);
  }

  // Informational: facet fields the admin picker deliberately doesn't offer.
  const offered = new Set(catalogKeys);
  const unoffered = [];
  for (const [name, meta] of [...contentFields, ...indexFields]) {
    if (meta.facet && !offered.has(name) && !unoffered.includes(name)) {
      unoffered.push(name);
    }
  }
  if (unoffered.length > 0) {
    console.log(
      `ℹ facet-enabled schema fields not offered in the admin catalog (deliberate): ${unoffered.join(', ')}`,
    );
  }

  // ── PHP ↔ TS search constants ────────────────────────────────────────
  // Same failure class as the facet catalog: two hand-maintained copies of
  // one contract.
  //
  //   query_by / highlight_fields — the PHP list drives the SSR search and
  //     (via the bootstrap) the client; the TS list is the fallback the
  //     client uses when a bootstrap omits them. Divergence means the
  //     server-rendered first page and the client's own searches read
  //     different fields on the same surface.
  //
  //   sort options — the block form offers the PHP list; SortSelect renders
  //     the TS one. Divergence means an admin can pick an order the client
  //     can't display (the <select> silently shows a different option than
  //     the one actually applied).
  const defaults = read('src/Search/SearchDefaults.php');
  const builders = read('src/svelte/lib/queryBuilders.ts');
  const fieldPairs = [
    ['CONTENT_QUERY_BY', 'CONTENT_QUERY_BY_FALLBACK'],
    ['CONTENT_HIGHLIGHT_FIELDS', 'CONTENT_HIGHLIGHT_FALLBACK'],
  ];
  for (const [phpName, tsName] of fieldPairs) {
    const php = parsePhpStringConst(defaults, phpName, 'SearchDefaults.php');
    const ts = parseTsStringConst(builders, tsName, 'queryBuilders.ts');
    if (php !== ts) {
      fail(
        `SearchDefaults::${phpName} and queryBuilders.ts ${tsName} have drifted.\n` +
          `      PHP: ${php}\n       TS: ${ts}`,
      );
    }
  }

  // The same lists against the collection they run on.
  for (const [phpName, schema] of [
    ['CONTENT_QUERY_BY', schemas[0]],
    ['CONTENT_HIGHLIGHT_FIELDS', schemas[0]],
    ['ENTITY_QUERY_BY', schemas[1]],
    ['ENTITY_HIGHLIGHT_FIELDS', schemas[1]],
  ]) {
    for (const field of parsePhpStringConst(defaults, phpName, 'SearchDefaults.php').split(',')) {
      if (!schema.fields.has(field)) {
        fail(
          `SearchDefaults::${phpName} names '${field}', which ${schema.label} does not declare.`,
        );
      }
    }
  }

  // ── Server contracts the client must agree with ────────────────────
  // The multi_search cap is embedded in every public scoped key; a client
  // request above it fails on the server. The stopword set is provisioned
  // under one name and requested under another literal.
  const keyProvider = read('src/Search/TypesenseSearchKeyProvider.php');
  const transport = read('src/svelte/lib/transport.ts');
  const phpLimit = parsePhpIntConst(
    keyProvider,
    'MAX_MULTI_SEARCHES',
    'TypesenseSearchKeyProvider.php',
  );
  const tsLimit = parseTsIntConst(transport, 'MULTI_SEARCH_LIMIT', 'transport.ts');
  if (phpLimit !== tsLimit) {
    fail(
      `TypesenseSearchKeyProvider::MAX_MULTI_SEARCHES (${phpLimit}) and transport.ts ` +
        `MULTI_SEARCH_LIMIT (${tsLimit}) have drifted.`,
    );
  }
  const phpStopwords = parsePhpStringConst(
    read('src/Indexer/StopwordsSync.php'),
    'SET_NAME',
    'StopwordsSync.php',
  );
  const tsStopwords = parseTsStringConst(
    read('src/svelte/lib/queryPolicy.ts'),
    'STOPWORD_SET',
    'queryPolicy.ts',
  );
  if (phpStopwords !== tsStopwords) {
    fail(
      `StopwordsSync::SET_NAME ('${phpStopwords}') and queryPolicy.ts STOPWORD_SET ` +
        `('${tsStopwords}') have drifted.`,
    );
  }

  const facetCatalogPhp = read('src/Browse/FacetCatalog.php');
  const i18n = read('src/svelte/lib/i18n.ts');
  const tsSorts = parseTsSortOptions(i18n, 'i18n.ts');
  const sortPairs = [
    ['SORT_OPTIONS', tsSorts.content, 'content', schemas[0]],
    ['SORT_OPTIONS_ENTITY', tsSorts.entity, 'entity', schemas[1]],
  ];
  for (const [phpName, tsValues, card, schema] of sortPairs) {
    const php = parsePhpSortConst(facetCatalogPhp, phpName, 'FacetCatalog.php');
    for (const field of php.map((order) => order.split(':')[0])) {
      // `_text_match` and its like are Typesense's own, not schema fields.
      if (!field.startsWith('_') && !schema.fields.get(field)?.sort) {
        fail(
          `FacetCatalog::${phpName} sorts by '${field}', which ${schema.label} does not ` +
            'declare with sort: true.',
        );
      }
    }
    if (!sameList(php, tsValues)) {
      fail(
        `FacetCatalog::${phpName} and i18n.ts sortOptions(card='${card}') have drifted.\n` +
          `      PHP: ${php.join(', ')}\n       TS: ${tsValues.join(', ')}`,
      );
    }
  }

  // ── Legacy field aliases (PHP ↔ TS ↔ schema) ─────────────────────────
  // A field rename leaves two rename maps behind: FacetCatalog's (saved
  // page-block configs) and urlState's (share links). They encode the same
  // contract, are edited by hand, and a divergence is invisible — an alias
  // present in only one of them means the same retired name resolves on one
  // surface and silently vanishes on the other.
  //
  // Also checked against the schema, because a typo'd TARGET is worse than
  // no alias at all: it survives both maps, then Typesense 400s the whole
  // search on an unknown filter field.
  const phpAliases = parsePhpStringMap(facetCatalogPhp, 'LEGACY_FIELD_ALIASES', 'FacetCatalog.php');
  const urlStateTs = read('src/svelte/lib/urlState.ts');
  const tsAliases = parseTsStringMap(urlStateTs, 'LEGACY_FILTER_FIELDS', 'urlState.ts');

  for (const [old, current] of phpAliases) {
    if (tsAliases.get(old) !== current) {
      fail(
        `Legacy alias '${old}' → '${current}' is in FacetCatalog::LEGACY_FIELD_ALIASES but ` +
          `urlState.ts LEGACY_FILTER_FIELDS maps it to '${tsAliases.get(old) ?? '(nothing)'}'.`,
      );
    }
    if (!contentFields.has(current)) {
      fail(
        `Legacy alias '${old}' points at '${current}', which data/schema.yaml does not declare.`,
      );
    }
    if (contentFields.has(old)) {
      fail(`Legacy alias '${old}' is still declared in data/schema.yaml — it is not retired.`);
    }
  }
  for (const old of tsAliases.keys()) {
    if (!phpAliases.has(old)) {
      fail(
        `Legacy alias '${old}' is in urlState.ts LEGACY_FILTER_FIELDS but not in ` +
          'FacetCatalog::LEGACY_FIELD_ALIASES — a page block saved with it would lose the facet.',
      );
    }
  }

  // ── AI-sentiment roster (PHP ↔ schema ↔ client) ───────────────────────
  // One row in AbstractMapper::SENTIMENT_MODELS is one annotating model; its
  // value is the field prefix. Everything else that names a sentiment field
  // is restated by hand, so each is held to that map here.
  const mapperPhp = read('src/Indexer/Mapper/AbstractMapper.php');
  const models = parsePhpStringMap(mapperPhp, 'SENTIMENT_MODELS', 'AbstractMapper.php');
  if (models.size < 3) {
    throw new Error(
      `AbstractMapper.php: parsed only ${models.size} SENTIMENT_MODELS rows — format drift?`,
    );
  }
  const readings = ['centralite_ss', 'polarite_ss', 'subjectivite'];
  const expected = [...models.values()].flatMap((prefix) => readings.map((r) => `${prefix}_${r}`));
  const sentimentShaped = /_(centralite_ss|polarite_ss|subjectivite)$/;
  const declared = [...contentFields.keys()].filter((f) => sentimentShaped.test(f));
  const sentimentSet = parseTsStringSet(i18n, 'SENTIMENT_FIELDS', 'i18n.ts');
  const numericSet = parseTsStringSet(i18n, 'NUMERIC_FACET_FIELDS', 'i18n.ts');

  for (const field of expected) {
    const model = [...models].find(([, prefix]) => field.startsWith(`${prefix}_`))?.[0];
    if (!contentFields.has(field)) {
      fail(
        `SENTIMENT_MODELS maps iwac:${model}* to '${field}', which data/schema.yaml does not ` +
          'declare — Typesense would store it unindexed: no facet, and a filter on it fails.',
      );
    } else if (!contentFields.get(field).facet) {
      fail(`Sentiment field '${field}' is declared in data/schema.yaml without facet: true.`);
    }
    if (!sentimentSet.has(field)) {
      fail(`Sentiment field '${field}' is missing from i18n.ts SENTIMENT_FIELDS.`);
    }
    if (field.endsWith('_subjectivite') && !numericSet.has(field)) {
      fail(
        `'${field}' is missing from i18n.ts NUMERIC_FACET_FIELDS — a filter on it would be ` +
          'backtick-quoted and Typesense rejects the whole search.',
      );
    }
    for (const locale of ['fr', 'en']) {
      if (!labels.get(field)?.has(locale)) {
        fail(`Sentiment field '${field}' has no '${locale}' label in i18n.ts FACET_LABELS.`);
      }
    }
  }
  for (const field of declared) {
    if (!expected.includes(field)) {
      fail(
        `data/schema.yaml declares '${field}', but no AbstractMapper::SENTIMENT_MODELS row ` +
          'produces it — a retired model left in the schema, or a row missing from the map.',
      );
    }
  }
  for (const field of sentimentSet) {
    if (!expected.includes(field)) {
      fail(`i18n.ts SENTIMENT_FIELDS names '${field}', which no SENTIMENT_MODELS row produces.`);
    }
  }

  // ── Filter quoting by schema type (schema ↔ client ↔ ScopeFilters) ──
  // Numbers and booleans go into filter_by bare, strings backticked; the
  // client decides by set membership, so a numeric or boolean facet missing
  // from its set is quoted and Typesense rejects the whole search. Only the
  // sentiment `_subjectivite` fields were held to this before; pub_year and
  // has_fulltext were not.
  const numericType = /^(int32|int64|float)(\[\])?$/;
  const boolType = /^bool(\[\])?$/;
  const booleanSet = parseTsStringSet(i18n, 'BOOLEAN_FACET_FIELDS', 'i18n.ts');
  const facetsOfType = (re) => {
    const names = new Set();
    for (const { fields } of schemas) {
      for (const [name, meta] of fields) {
        if (meta.facet && re.test(meta.type)) names.add(name);
      }
    }
    return names;
  };
  const typeChecks = [
    { kind: 'numeric', re: numericType, set: numericSet, name: 'NUMERIC_FACET_FIELDS' },
    { kind: 'boolean', re: boolType, set: booleanSet, name: 'BOOLEAN_FACET_FIELDS' },
  ];
  for (const { kind, re, set, name } of typeChecks) {
    const schemaFields = facetsOfType(re);
    for (const field of schemaFields) {
      if (!set.has(field)) {
        fail(
          `'${field}' is a ${kind} facet in the schema but missing from i18n.ts ${name}: ` +
            'a filter on it would be backtick-quoted and Typesense rejects the whole search.',
        );
      }
    }
    for (const field of set) {
      if (!schemaFields.has(field)) {
        fail(`i18n.ts ${name} names '${field}', which no schema declares as a ${kind} facet.`);
      }
    }
  }
  const scopeFiltersPhp = read('src/Search/ScopeFilters.php');
  const pickers = parsePhpStringList(scopeFiltersPhp, 'FIELDS', 'ScopeFilters.php');
  const pickerNumeric = parsePhpStringList(scopeFiltersPhp, 'NUMERIC_FIELDS', 'ScopeFilters.php');
  const numericFacets = facetsOfType(numericType);
  const expectedPickerNumeric = pickers.filter((f) => numericFacets.has(f));
  if (
    pickers.length < 3 ||
    !sameList([...pickerNumeric].sort(), [...expectedPickerNumeric].sort())
  ) {
    fail(
      'ScopeFilters::NUMERIC_FIELDS must be exactly the numeric facets among ScopeFilters::FIELDS.\n' +
        `      NUMERIC_FIELDS: ${pickerNumeric.join(', ') || '(none)'}\n` +
        `      expected:       ${expectedPickerNumeric.join(', ') || '(none)'}`,
    );
  }

  // ── The public projection (PublicSearchPolicy ↔ client ↔ schema) ────
  // The scoped key embeds PublicSearchPolicy, so the server enforces it
  // whatever the client sends; the client restates exclude_fields on its
  // own requests. The include lists are checked against the collection
  // they read: Typesense drops an unknown field from include_fields
  // without an error, as the key's exclude_fields drops an excluded one.
  const policyPhp = read('src/Search/PublicSearchPolicy.php');
  const excluded = parsePhpArrayString(policyPhp, 'exclude_fields', 'PublicSearchPolicy.php');
  const excludedSet = new Set(excluded.split(','));
  for (const field of excludedSet) {
    if (!contentFields.has(field)) {
      fail(`PublicSearchPolicy excludes '${field}', which data/schema.yaml does not declare.`);
    }
  }
  const fullHighlight = parsePhpArrayString(
    policyPhp,
    'highlight_full_fields',
    'PublicSearchPolicy.php',
  );
  for (const field of fullHighlight.split(',')) {
    if (!contentFields.has(field)) {
      fail(
        `PublicSearchPolicy highlight_full_fields names '${field}', which data/schema.yaml ` +
          'does not declare.',
      );
    }
  }
  for (const rel of ['src/svelte/lib/queryPolicy.ts', 'src/svelte/lib/suggestQuery.ts']) {
    const literals = [...read(rel).matchAll(/exclude_fields:\s*'([^']*)'/g)].map((m) => m[1]);
    if (literals.length === 0) {
      fail(`${rel}: no exclude_fields literal found — update the drift check.`);
    }
    for (const literal of literals) {
      if (literal !== excluded) {
        fail(
          `${rel} sends exclude_fields '${literal}', but PublicSearchPolicy embeds '${excluded}'.`,
        );
      }
    }
  }
  const typesenseTs = read('src/svelte/lib/typesense.ts');
  const includeLists = [
    {
      label: 'typesense.ts EXPORT_INCLUDE_FIELDS',
      fields: parseTsJoinedList(typesenseTs, 'EXPORT_INCLUDE_FIELDS', 'typesense.ts'),
      schema: schemas[0],
    },
    {
      label: 'typesense.ts MAP_INCLUDE_FIELDS',
      fields: parseTsJoinedList(typesenseTs, 'MAP_INCLUDE_FIELDS', 'typesense.ts'),
      schema: schemas[1],
    },
  ];
  const suggestInclude = read('src/svelte/lib/suggestQuery.ts').match(
    /include_fields:\s*'([^']*)'/,
  );
  if (!suggestInclude) {
    fail('suggestQuery.ts: no entity include_fields literal found — update the drift check.');
  } else {
    includeLists.push({
      label: 'suggestQuery.ts include_fields',
      fields: suggestInclude[1].split(','),
      schema: schemas[1],
    });
  }
  for (const { label, fields, schema } of includeLists) {
    for (const field of fields) {
      // `id` is every document's key, never declared as a schema field.
      if (field !== 'id' && !schema.fields.has(field)) {
        fail(`${label} names '${field}', which ${schema.label} does not declare.`);
      }
      if (excludedSet.has(field)) {
        fail(`${label} names '${field}', which the public key's exclude_fields strips.`);
      }
    }
  }

  // ── Linked server sets (schema ↔ the sync that provisions them) ──────
  const synonymSet = parsePhpStringConst(
    read('src/Indexer/SynonymsSync.php'),
    'SET_NAME',
    'SynonymsSync.php',
  );
  const curationSet = parsePhpStringConst(
    read('src/Indexer/CurationSync.php'),
    'SET_NAME',
    'CurationSync.php',
  );
  const linkedSets = [
    ['data/schema.yaml', 'synonym_sets', synonymSet, 'SynonymsSync::SET_NAME'],
    ['data/schema-index.yaml', 'synonym_sets', synonymSet, 'SynonymsSync::SET_NAME'],
    ['data/schema.yaml', 'curation_sets', curationSet, 'CurationSync::SET_NAME'],
  ];
  for (const [file, key, want, source] of linkedSets) {
    const got = parseYamlList(read(file), key);
    if (got === null || !sameList(got, [want])) {
      fail(
        `${file} ${key} is [${(got ?? []).join(', ')}], but the rebuild provisions ` +
          `${source} ('${want}').`,
      );
    }
  }

  // ── IWAC record key (indexer ↔ client) ──────────────────────────────
  // The mappers index the dcterms:identifier value matching the PHP
  // pattern; the client builds identifier URLs only from a value matching
  // its own. Two copies of one rule, so they are held equal here.
  const phpKey = parsePhpStringConst(
    read('src/IwacInstance.php'),
    'IDENTIFIER_PATTERN',
    'IwacInstance.php',
  );
  const tsKey = read('src/svelte/lib/siteUrl.ts').match(
    /export const IWAC_IDENTIFIER_RE\s*=\s*\/(.+)\/([a-z]*);/,
  );
  if (!tsKey) {
    fail('siteUrl.ts: IWAC_IDENTIFIER_RE not found — update the drift check.');
  } else if (`/${tsKey[1]}/${tsKey[2]}` !== phpKey) {
    fail(
      `siteUrl.ts IWAC_IDENTIFIER_RE is /${tsKey[1]}/${tsKey[2]}, but ` +
        `IwacInstance::IDENTIFIER_PATTERN is ${phpKey}.`,
    );
  }

  if (!failed) {
    console.log(
      `✅ filter quoting: ${numericSet.size} numeric and ${booleanSet.size} boolean facets ` +
        'match the schema types (i18n.ts / ScopeFilters.php); exclude_fields and the export, ' +
        'map and typeahead include lists match PublicSearchPolicy and the schemas; synonym ' +
        'and curation sets match their syncs; the IWAC identifier pattern matches siteUrl.ts',
    );
    console.log(
      `✅ legacy field aliases: ${phpAliases.size} consistent across FacetCatalog.php / ` +
        'urlState.ts / schema.yaml',
    );
    console.log(
      `✅ schema drift check: ${catalogKeys.length} catalog keys consistent across ` +
        'schema.yaml / schema-index.yaml / FacetCatalog.php / i18n.ts; ' +
        'query_by, highlight and sort fields declared in their schema and consistent across PHP / TS; ' +
        'multi-search limit and stopword set consistent across PHP / TS',
    );
    console.log(
      `✅ sentiment roster: ${models.size} models (${[...models.values()].join(', ')}), ` +
        `${expected.length} fields consistent across AbstractMapper.php / schema.yaml / i18n.ts`,
    );
  }
} catch (err) {
  fail(err instanceof Error ? err.message : String(err));
}

process.exit(failed ? 1 : 0);
