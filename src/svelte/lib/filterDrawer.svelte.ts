/**
 * Mobile filter-drawer composable — extracted from App.svelte.
 *
 * On wide screens the FacetPanel sits in a sticky left column. On narrow
 * screens it hides behind a "Filters" trigger and slides in from the right
 * inside the shared <Drawer>. matchMedia gives a reactive boolean for
 * "narrow viewport" so the conditional render picks the right shell.
 * FacetPanel re-mounts on a resize across the breakpoint; acceptable
 * because the only state worth preserving is FacetGroup's expand memory,
 * and resizing across breakpoints mid-session is rare.
 *
 * THE BOUNDARY IS DUPLICATED. `max-width: 767px` here (md 768 − 1, the
 * theme's published breakpoint scale) must equal the `@media` in
 * App.svelte that collapses `.iwac-search__layout` to one column: this
 * decides which SHELL renders, that decides the grid it renders into, and
 * a disagreement puts the facet panel in the drawer while the page still
 * reserves a sidebar column for it (or the reverse). Both halves name the
 * same literal, and both are held to the theme's breakpoint contract by the
 * token guard — the `@media` by its media rule, this string by its
 * media-string rule (since IWAC-theme 2.22; before that it was checked by
 * eye). The guard proves each is ON the contract, not that they match each
 * other: keep them the same number.
 */
export interface FilterDrawerState {
  readonly open: boolean;
  readonly isNarrow: boolean;
  show(): void;
  close(): void;
  /** Run inside an $effect — attaches the matchMedia listener, returns its cleanup. */
  attach(breakpoint?: string): (() => void) | undefined;
}

const NARROW = '(max-width: 767px)';

/**
 * The viewport's answer now, so a phone's first render is already the drawer
 * shell: starting at false mounted the desktop FacetPanel, and the effect
 * then swapped it out. False where there is no matchMedia (SSR, jsdom).
 */
function matchesNow(query: string): boolean {
  return typeof window !== 'undefined' && typeof window.matchMedia === 'function'
    ? window.matchMedia(query).matches
    : false;
}

export function createFilterDrawer(): FilterDrawerState {
  let open = $state(false);
  let isNarrow = $state(matchesNow(NARROW));

  return {
    get open() {
      return open;
    },
    get isNarrow() {
      return isNarrow;
    },
    show(): void {
      open = true;
    },
    close(): void {
      open = false;
    },
    attach(breakpoint = NARROW): (() => void) | undefined {
      if (typeof window === 'undefined') return undefined;
      const mq = window.matchMedia(breakpoint);
      const update = (): void => {
        isNarrow = mq.matches;
        // Desktop should never have the drawer "open" — close it
        // proactively on resize so the next narrow→wide→narrow cycle
        // doesn't snap an already-open overlay back into view.
        if (!mq.matches) open = false;
      };
      update();
      mq.addEventListener('change', update);
      return () => mq.removeEventListener('change', update);
    },
  };
}
