/**
 * Svelte context plumbing for i18n: the app provides the locale once per
 * mount, and descendants read it during init.
 *
 * Kept apart from i18n.ts because it imports from 'svelte'. The site-wide
 * header bundle imports i18n.ts, and since Svelte 5.61 any import of the
 * runtime keeps the whole runtime in that bundle (~7 KB gzipped on every
 * public page). `npm run check:size` fails if the header's import graph
 * reaches 'svelte' again.
 */

import { getContext, setContext } from 'svelte';
import { createI18n, type CardKind, type I18n, type Locale } from './i18n';

interface I18nContext extends I18n {
  card: CardKind;
}

const I18N_KEY = Symbol('iwac-i18n');

/** Call once in App.svelte during init. */
export function provideI18n(locale: Locale, card: CardKind = 'content'): I18nContext {
  const ctx: I18nContext = { ...createI18n(locale), card };
  setContext(I18N_KEY, ctx);
  return ctx;
}

/** Read in any descendant component during init. Falls back to French content. */
export function useI18n(): I18nContext {
  return getContext<I18nContext | undefined>(I18N_KEY) ?? { ...createI18n('fr'), card: 'content' };
}
