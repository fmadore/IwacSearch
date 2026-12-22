#!/usr/bin/env node
/**
 * Bundle-size budget — `npm run check:size`, the last step of `npm run build`.
 *
 * The sizes of these bundles used to live in prose: Module.php described the
 * site-wide header typeahead as "~34 KB raw / ~13 KB gzipped" and header.ts
 * called the search app "~90 KB", while the real figures were 25 KB and
 * 177 KB. A number in a comment is right only on the day it is written, so
 * the budget is asserted here instead, and the comments point at this file.
 *
 * The header bundle matters most: it loads on EVERY public page. Beyond its
 * byte budget it is held to one structural rule — the app's STRINGS table
 * must not be in it. It was, for three strings, until 3.21 (a top-level
 * `SORT_VALUES` computed by calling `sortOptions()` kept `translate()` and
 * every key of both locales alive), which cost ~9 KB raw on every page.
 *
 * A second rule: nothing the header imports may import 'svelte'. The header
 * is framework-free, and since Svelte 5.61 a single runtime import (i18n.ts
 * read getContext/setContext) keeps the whole runtime in the bundle: 6 770 B
 * gzipped on 5.60.2, ~13 600 B on 5.61.1. The byte budget caught it, but
 * only after the fact, so the source graph is walked here and the importing
 * file is named.
 */
import { existsSync, readFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const DIST = join(ROOT, 'asset', 'dist');
const HEADER_ENTRY = join(ROOT, 'src', 'svelte', 'header.ts');

/**
 * Gzipped budgets in bytes, with headroom above the current size. The app's
 * went from 64 000 to 65 000 in November 2026, when the audit fixes (a sixth
 * sentiment model's labels, mounted live regions, the tab hand-off and the
 * SSR tab counts) took it to ~64 050 B, then to 70 000 days later for
 * Svelte 5.59.0: its custom renderer API routes the runtime's DOM operations
 * through a layer tree-shaking cannot drop, ~4 000 B gzipped (64 058 B on
 * 5.58.0, 68 068 B on 5.59.0, same source). Svelte 5.60 gave about 1 500 B
 * back (69 923 B on 5.59.1, 68 423 B on 5.60.2, December 2026). The December
 * review's fixes (combining facets, English type names, focus and slider
 * handling) then took it to ~69 900 B, and the budget to 71 000. Lower it
 * again if a later Svelte gives the rest back.
 */
const BUDGETS = {
  'iwac-search-header.js': 7_000,
  'iwac-search-header.css': 1_500,
  'iwac-search.js': 71_000,
  'iwac-search.css': 10_000,
};

/** Strings that prove the app's STRINGS table leaked into the header bundle. */
const HEADER_MUST_NOT_CONTAIN = ['search_unavailable', 'clear_all_filters', 'announce_page'];

let failed = false;
for (const [file, budget] of Object.entries(BUDGETS)) {
  const bytes = readFileSync(join(DIST, file));
  const gz = gzipSync(bytes, { level: 9 }).length;
  const ok = gz <= budget;
  failed ||= !ok;
  console.log(
    `${ok ? '✓' : '✗'} ${file.padEnd(24)} ${String(bytes.length).padStart(7)} B raw  ${String(gz).padStart(6)} B gz  (budget ${budget} B gz)`,
  );
}

const header = readFileSync(join(DIST, 'iwac-search-header.js'), 'utf8');
const leaked = HEADER_MUST_NOT_CONTAIN.filter((key) => header.includes(key));
if (leaked.length) {
  failed = true;
  console.error(
    `✗ iwac-search-header.js carries the app's string table (${leaked.join(', ')}): something the header imports reads STRINGS. ` +
      'Import translateSuggest(), not translate(), and keep module-level code free of calls into i18n.',
  );
} else {
  console.log("✓ iwac-search-header.js carries none of the app's string table");
}

/**
 * Every source file the header entry reaches through value imports (type-only
 * imports are erased), and the ones among them that import 'svelte'.
 */
function svelteImportersOf(entry) {
  const seen = new Set();
  const offenders = [];
  const queue = [entry];
  const importRe = /^\s*(?:import|export)\s+(type\s+)?(?:[^'";]*?\sfrom\s+)?['"]([^'"]+)['"]/gm;
  while (queue.length) {
    const file = queue.pop();
    if (seen.has(file)) continue;
    seen.add(file);
    const source = readFileSync(file, 'utf8');
    for (const [, typeOnly, spec] of source.matchAll(importRe)) {
      if (typeOnly) continue;
      if (spec === 'svelte' || spec.startsWith('svelte/')) {
        offenders.push(`${file.slice(ROOT.length + 1).replaceAll('\\', '/')} → '${spec}'`);
      } else if (spec.startsWith('.')) {
        const base = resolve(dirname(file), spec);
        const target = [base, `${base}.ts`, `${base}.js`, join(base, 'index.ts')].find(
          (candidate) => existsSync(candidate) && /\.[jt]s$/.test(candidate),
        );
        if (target) queue.push(target);
      }
    }
  }
  return offenders;
}

const svelteImports = svelteImportersOf(HEADER_ENTRY);
if (svelteImports.length) {
  failed = true;
  console.error(
    `✗ iwac-search-header.js reaches the Svelte runtime: ${svelteImports.join(', ')}. ` +
      'The header is framework-free; move the Svelte-dependent code to a module the header does not import.',
  );
} else {
  console.log("✓ iwac-search-header.js imports nothing from 'svelte'");
}

if (failed) process.exit(1);
