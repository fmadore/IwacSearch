<script lang="ts">
  import type { YearBucket, YearRange } from '../lib/types';
  import { useI18n } from '../lib/i18nContext';
  import { refocus } from '../lib/refocus';
  import { DEFAULT_YEAR_MIN, defaultYearMax } from '../lib/yearBounds';

  /**
   * Single-track dual-thumb year range slider.
   *
   *   Year                                                      Reset
   *   ▁▁▂▃▅▇ (histogram)
   *   ──────────●═══════════════════●──────────
   *   [1989] ─────────────────────────── [2010]
   *
   * Why custom (not stacked native <input type="range">):
   *   The previous implementation stacked two native range inputs on top
   *   of each other and hid their tracks via ::-webkit-slider-runnable-track
   *   { background: transparent }. In practice browsers still rendered
   *   their own track scaffolding (especially Firefox + Chromium with
   *   accent-color enabled), so users saw two parallel lines instead of
   *   one. This component goes fully custom — one CSS-drawn track,
   *   two absolute-positioned thumbs, pointer-event drag handlers,
   *   keyboard accessibility via role="slider" + onkeydown.
   *
   * Accessibility:
   *   - Each thumb has role="slider" + aria-valuemin/max/now and an
   *     aria-label so screen readers announce "From year, 1989 of 1960
   *     to 2025" etc.
   *   - Tab focuses each thumb in order; arrow keys nudge ±1 year;
   *     Page Up/Down jump ±10; Home/End snap to the bound.
   *   - The thumbs cannot cross — moving the From thumb past the To
   *     thumb (or vice versa) clamps to the other thumb's position.
   *
   * Bounds: min/max come from the surface's data span (App resolves them,
   * see lib/yearBounds.ts) — the defaults here are only a fallback for a
   * caller that passes none. Dirty/clean: a range covering the full span is
   * treated as "no filter" — the parent receives null so URL state stays
   * clean.
   */

  interface Props {
    value: YearRange | null;
    min?: number;
    max?: number;
    /**
     * Per-year document counts, drawn as a mini histogram above the track so
     * the user can see where results cluster before picking a range. Optional:
     * an empty list renders the slider exactly as before.
     */
    distribution?: YearBucket[];
    onChange: (next: YearRange | null) => void;
  }

  const {
    value,
    min = DEFAULT_YEAR_MIN,
    max = defaultYearMax(),
    distribution = [],
    onChange,
  }: Props = $props();

  const { t, formatNumber } = useI18n();

  /** A year on the track — a value outside the bounds never draws a thumb off its end. */
  function onTrack(year: number): number {
    return Math.min(max, Math.max(min, year));
  }

  // The thumbs: WRITABLE deriveds. A drag or a key moves them; a new value
  // from the parent (URL pop, "clear all") or bounds arriving from the data
  // re-derives them — no effect mirroring the props a tick late.
  let fromHandle = $derived(onTrack(value?.from ?? min));
  let toHandle = $derived(onTrack(value?.to ?? max));

  /** Reference to the track div for hit-testing pointer coords. */
  let trackEl: HTMLDivElement | null = $state(null);
  /** Which thumb is currently being dragged (null = no drag in flight). */
  let dragging: 'from' | 'to' | null = $state(null);
  /**
   * The press landed on two thumbs at the same year: which one it drags is
   * decided by the first move's direction. The `to` thumb, later in the DOM,
   * always took the press and cannot go below `from`, so at the top of the
   * span the range could not be widened by dragging at all.
   */
  let undecided = false;
  /** Pointer minus thumb centre at the press, so a grab off-centre moves nothing. */
  let grabOffset = 0;
  /** Where the press landed, until the pointer has left the slop around it. */
  let pressX: number | null = null;
  /** A click trembles by a pixel or two, which is a year on a narrow track. */
  const DRAG_SLOP_PX = 3;
  /** A key had moved a thumb and not committed yet when the press came: this gesture does. */
  let keyMovePending = false;
  /** Where the thumbs stood at the press, for a gesture the browser takes over. */
  let beforeDrag = { from: 0, to: 0 };

  function emit(): void {
    // A commit of the current handles: a key commit still waiting is moot.
    cancelKeyCommit();
    const lo = Math.max(min, Math.min(fromHandle, toHandle));
    const hi = Math.min(max, Math.max(fromHandle, toHandle));
    fromHandle = lo;
    toHandle = hi;

    if (lo === min && hi === max) {
      onChange(null);
      return;
    }
    const next: YearRange = {};
    if (lo !== min) next.from = lo;
    if (hi !== max) next.to = hi;
    onChange(next);
  }

  function valueFromClientX(clientX: number): number {
    if (!trackEl) return min;
    const rect = trackEl.getBoundingClientRect();
    // A track with no width (not laid out) would make every ratio NaN.
    if (rect.width <= 0) return min;
    const ratio = Math.max(0, Math.min(1, (clientX - rect.left) / rect.width));
    return Math.round(min + ratio * (max - min));
  }

  /** Where on screen a year's thumb is centred — valueFromClientX, the other way. */
  function clientXOf(year: number): number {
    if (!trackEl) return 0;
    const rect = trackEl.getBoundingClientRect();
    return rect.left + ((year - min) / Math.max(1, max - min)) * rect.width;
  }

  /** Move the dragged thumb to the year that corresponds to the cursor. */
  function moveDraggedThumb(clientX: number): void {
    const v = valueFromClientX(clientX - grabOffset);
    if (undecided) {
      if (v === fromHandle) return; // no direction yet
      dragging = v < fromHandle ? 'from' : 'to';
      undecided = false;
    }
    if (dragging === 'from') {
      fromHandle = Math.min(v, toHandle);
    } else if (dragging === 'to') {
      toHandle = Math.max(v, fromHandle);
    }
  }

  /**
   * A press alone moves nothing: it used to jump the thumb to the pointer and
   * search on release, so clicking a handle to focus it could change the year.
   */
  function startDrag(which: 'from' | 'to', e: PointerEvent): void {
    if (e.button !== 0 || dragging !== null) return;
    keyMovePending = keyTimer !== null;
    cancelKeyCommit();
    const thumb = e.currentTarget as HTMLElement;
    grabOffset = e.clientX - clientXOf(which === 'from' ? fromHandle : toHandle);
    pressX = e.clientX;
    beforeDrag = { from: fromHandle, to: toHandle };
    dragging = which;
    undecided = fromHandle === toHandle;
    thumb.setPointerCapture(e.pointerId);
    e.preventDefault();
    thumb.focus({ preventScroll: true }); // preventDefault stopped the native focus
  }

  function onPointerMove(e: PointerEvent): void {
    if (dragging === null) return;
    if (pressX !== null && Math.abs(e.clientX - pressX) < DRAG_SLOP_PX) return;
    pressX = null;
    moveDraggedThumb(e.clientX);
  }

  function endDrag(e: PointerEvent): void {
    if (dragging === null) return;
    const target = e.currentTarget as HTMLElement;
    if (target.hasPointerCapture(e.pointerId)) {
      target.releasePointerCapture(e.pointerId);
    }
    dragging = null;
    undecided = false;
    if (keyMovePending || fromHandle !== beforeDrag.from || toHandle !== beforeDrag.to) emit();
  }

  /** The browser took the gesture (a scroll that began on a thumb): undo it. */
  function cancelDrag(): void {
    if (dragging === null) return;
    dragging = null;
    undecided = false;
    fromHandle = beforeDrag.from;
    toHandle = beforeDrag.to;
    if (keyMovePending) emit();
  }

  /**
   * Keys move a thumb at once but COMMIT after a pause (or when the thumb
   * loses focus). Each arrow press used to emit — a search and a history
   * entry per year, so walking 1990 → 2000 left ten Back steps behind it.
   */
  const KEY_COMMIT_MS = 400;
  let keyTimer: number | null = null;

  function scheduleKeyCommit(): void {
    if (keyTimer !== null) clearTimeout(keyTimer);
    keyTimer = window.setTimeout(flushKeyCommit, KEY_COMMIT_MS);
  }

  function cancelKeyCommit(): void {
    if (keyTimer !== null) clearTimeout(keyTimer);
    keyTimer = null;
  }

  function flushKeyCommit(): void {
    if (keyTimer === null) return;
    emit(); // cancels the timer
  }

  $effect(() => cancelKeyCommit);

  /**
   * Keyboard controls — match the native <input type="range"> shortcuts
   * so the affordance feels like a real range, even though we're not
   * using one. Arrow ± 1, Page ± 10, Home/End to bounds.
   */
  function handleKeydown(which: 'from' | 'to', e: KeyboardEvent): void {
    // Alt+Left is Back, Ctrl/Cmd+arrow the browser's or the reader's.
    if (e.altKey || e.ctrlKey || e.metaKey) return;
    let delta = 0;
    let absolute: number | null = null;
    switch (e.key) {
      case 'ArrowRight':
      case 'ArrowUp':
        delta = 1;
        break;
      case 'ArrowLeft':
      case 'ArrowDown':
        delta = -1;
        break;
      case 'PageUp':
        delta = 10;
        break;
      case 'PageDown':
        delta = -10;
        break;
      case 'Home':
        absolute = which === 'from' ? min : fromHandle;
        break;
      case 'End':
        absolute = which === 'to' ? max : toHandle;
        break;
      default:
        return;
    }
    e.preventDefault();
    if (which === 'from') {
      const next = absolute ?? fromHandle + delta;
      fromHandle = Math.max(min, Math.min(next, toHandle));
    } else {
      const next = absolute ?? toHandle + delta;
      toHandle = Math.min(max, Math.max(next, fromHandle));
    }
    scheduleKeyCommit();
  }

  let fromThumb: HTMLElement | null = $state(null);

  /**
   * Typed years (#144): on a 240px track a century is about 2px a year, so
   * picking 1987 by drag is luck. Each box commits on change (Enter or
   * leaving it), like the thumbs: out-of-span years clamp to the span, a
   * From past the To swaps (emit orders them), and an empty or non-numeric
   * box resets that end to its bound.
   */
  function commitTyped(which: 'from' | 'to', e: Event): void {
    const input = e.currentTarget as HTMLInputElement;
    const n = Number.parseInt(input.value, 10);
    const bound = which === 'from' ? min : max;
    const year = Number.isFinite(n) ? onTrack(n) : bound;
    if (which === 'from') fromHandle = year;
    else toHandle = year;
    emit();
    // A clamp to the value already held changes no state, so the box would
    // keep showing what was typed.
    input.value = String(which === 'from' ? fromHandle : toHandle);
  }

  function reset(): void {
    fromHandle = min;
    toHandle = max;
    emit();
    // Reset hides itself once the range is clean: land on the first thumb.
    void refocus(fromThumb);
  }

  /**
   * Click on the track (not a thumb) — jump the nearer thumb to the
   * clicked position. Same behaviour as the macOS / iOS native slider.
   * On click, not pointerdown: a finger that lands here to scroll the filter
   * drawer never clicks, and must not set a year.
   */
  function onTrackClick(e: MouseEvent): void {
    if (e.target !== trackEl) return; // already handled by a thumb
    const v = valueFromClientX(e.clientX);
    const distFrom = Math.abs(v - fromHandle);
    const distTo = Math.abs(v - toHandle);
    if (distFrom <= distTo) {
      fromHandle = Math.min(v, toHandle);
    } else {
      toHandle = Math.max(v, fromHandle);
    }
    emit();
  }

  // Max(1, …): a scope whose documents all share one year has a zero-width
  // span, and 0/0 would put both thumbs at NaN%.
  const trackSpan = $derived(Math.max(1, max - min));
  const fillStart = $derived(((fromHandle - min) / trackSpan) * 100);
  const fillEnd = $derived(((toHandle - min) / trackSpan) * 100);
  const isDirty = $derived(fromHandle !== min || toHandle !== max);

  /**
   * Histogram bars — one column per year in [min, max], height ∝ document
   * count. The data comes from a counts-only query that ignores the year
   * range (see App.yearDistribution), so the full span is always shown and
   * dragging the handles only repaints which bars fall inside them.
   *
   * Heights use a sqrt scale: archive years are heavily skewed (a few peak
   * years dwarf the rest), and a linear scale would flatten everything else
   * to a flat line. sqrt lifts the quieter years enough to read as a shape,
   * with an 8% floor so a single-document year still shows a sliver. Years
   * with no documents stay at 0 — the container's baseline carries the axis.
   */
  const histBars = $derived.by(() => {
    const empty: Array<{ year: number; count: number; h: number }> = [];
    if (!distribution || distribution.length === 0) return empty;
    // Plain array indexed by (year - min); a Map here would trip
    // svelte/prefer-svelte-reactivity for no benefit (it's a throwaway local).
    const span = max - min + 1;
    if (span < 1) return empty;
    const counts = new Array<number>(span).fill(0);
    let maxCount = 0;
    for (const b of distribution) {
      if (b.year < min || b.year > max) continue;
      counts[b.year - min] = b.count;
      if (b.count > maxCount) maxCount = b.count;
    }
    if (maxCount === 0) return empty;
    const bars: Array<{ year: number; count: number; h: number }> = [];
    for (let i = 0; i < span; i++) {
      const c = counts[i] ?? 0;
      bars.push({
        year: min + i,
        count: c,
        h: c === 0 ? 0 : Math.max(8, Math.sqrt(c / maxCount) * 100),
      });
    }
    return bars;
  });
</script>

<!-- A group, not a named section: a region landmark per slider crowded the
     landmark list; a group still names the two thumbs together. -->
<div class="iwac-daterange" role="group" aria-label={t('year_range')}>
  <header class="iwac-daterange__header">
    <span class="iwac-daterange__label">{t('year')}</span>
    {#if isDirty}
      <button type="button" class="iwac-daterange__reset" onclick={reset}>{t('reset')}</button>
    {/if}
  </header>

  <!-- Year-distribution histogram. Decorative (the slider conveys the values
       to assistive tech), so aria-hidden; the per-bar title gives sighted
       users the exact count on hover. Rendered only once counts have loaded. -->
  {#if histBars.length > 0}
    <div class="iwac-daterange__hist" aria-hidden="true">
      {#each histBars as bar (bar.year)}
        <span
          class={[
            'iwac-daterange__bar',
            { 'iwac-daterange__bar--in': bar.year >= fromHandle && bar.year <= toHandle },
          ]}
          style="height: {bar.h}%;"
          title="{bar.year} · {formatNumber(bar.count)}"
        ></span>
      {/each}
    </div>
  {/if}

  <!-- One track. Two thumbs. No <input type="range"> in sight. -->
  <div
    bind:this={trackEl}
    class="iwac-daterange__track"
    style="--iwac-fill-start: {fillStart}%; --iwac-fill-end: {fillEnd}%;"
    onclick={onTrackClick}
    role="presentation"
  >
    <div class="iwac-daterange__filled" aria-hidden="true"></div>

    <div
      bind:this={fromThumb}
      class={[
        'iwac-daterange__thumb iwac-daterange__thumb--from',
        { 'iwac-daterange__thumb--dragging': dragging === 'from' },
      ]}
      style="inset-inline-start: {fillStart}%;"
      role="slider"
      tabindex="0"
      aria-label={t('from_year')}
      aria-valuemin={min}
      aria-valuemax={toHandle}
      aria-valuenow={fromHandle}
      onpointerdown={(e) => startDrag('from', e)}
      onpointermove={onPointerMove}
      onpointerup={endDrag}
      onpointercancel={cancelDrag}
      onkeydown={(e) => handleKeydown('from', e)}
      onblur={flushKeyCommit}
    ></div>

    <div
      class={[
        'iwac-daterange__thumb iwac-daterange__thumb--to',
        { 'iwac-daterange__thumb--dragging': dragging === 'to' },
      ]}
      style="inset-inline-start: {fillEnd}%;"
      role="slider"
      tabindex="0"
      aria-label={t('to_year')}
      aria-valuemin={fromHandle}
      aria-valuemax={max}
      aria-valuenow={toHandle}
      onpointerdown={(e) => startDrag('to', e)}
      onpointermove={onPointerMove}
      onpointerup={endDrag}
      onpointercancel={cancelDrag}
      onkeydown={(e) => handleKeydown('to', e)}
      onblur={flushKeyCommit}
    ></div>
  </div>

  <!-- The typed ends sit under the track's ends they set, From at the
       start and To at the end, joined by a rule: the range reads as a span
       rather than as two loose boxes crowding the label. -->
  <div class="iwac-daterange__fields">
    <input
      class={['iwac-daterange__year', { 'iwac-daterange__year--set': fromHandle !== min }]}
      type="number"
      inputmode="numeric"
      {min}
      {max}
      value={fromHandle}
      aria-label={t('year_from_field')}
      onchange={(e) => commitTyped('from', e)}
    />
    <span class="iwac-daterange__rule" aria-hidden="true"></span>
    <input
      class={['iwac-daterange__year', { 'iwac-daterange__year--set': toHandle !== max }]}
      type="number"
      inputmode="numeric"
      {min}
      {max}
      value={toHandle}
      aria-label={t('year_to_field')}
      onchange={(e) => commitTyped('to', e)}
    />
  </div>
</div>

<style>
  .iwac-daterange {
    display: flex;
    flex-direction: column;
    gap: var(--space-2, 0.5rem);
  }
  .iwac-daterange__header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--space-2, 0.5rem);
    color: var(--ink-strong, #05070c);
  }
  /* Same sentence-case label as the facet headings below it. */
  .iwac-daterange__label {
    font-size: var(--text-sm, 0.9375rem);
    font-weight: 600;
  }
  .iwac-daterange__fields {
    display: flex;
    align-items: center;
    gap: var(--space-2, 0.5rem);
  }
  .iwac-daterange__rule {
    flex: 1;
    height: 1px;
    background: var(--border, #ced1d6);
  }
  /* Every declaration the theme's form base sets is restated: it makes
     inputs display:block with a bottom margin and its own height, which
     stacked the two boxes above and below the label. */
  .iwac-daterange__year {
    display: block;
    flex: none;
    box-sizing: border-box;
    width: 4.5em;
    height: var(--size-control-xs, 1.75rem);
    min-height: 0;
    margin: 0;
    padding: 0 var(--space-1, 0.25rem);
    border: 1px solid var(--border, #ced1d6);
    border-radius: 0;
    background: var(--surface, #fdfcfb);
    box-shadow: none;
    color: var(--ink-subtle, #5a5e63);
    font-family: inherit;
    font-size: var(--text-sm, 0.9375rem);
    font-weight: 500;
    line-height: 1;
    font-variant-numeric: tabular-nums;
    text-align: center;
    appearance: textfield;
  }
  /* An end moved off its bound is the filter: it takes ink and the brand
     rule, the untouched end stays quiet. */
  .iwac-daterange__year--set {
    border-color: var(--primary, #18298d);
    color: var(--ink-strong, #05070c);
    font-weight: 600;
  }
  .iwac-daterange__year::-webkit-inner-spin-button,
  .iwac-daterange__year::-webkit-outer-spin-button {
    appearance: none;
    margin: 0;
  }
  .iwac-daterange__year:focus-visible {
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 1px;
  }
  .iwac-daterange__reset {
    background: none;
    border: none;
    color: var(--primary-hover, #132278);
    font-size: var(--text-xs, 0.8125rem);
    font-weight: 500;
    cursor: pointer;
    padding: 0;
    min-height: 0;
    box-shadow: none;
  }
  .iwac-daterange__reset:hover:not(:disabled) {
    background: none;
    color: var(--primary-hover, #132278);
    text-decoration: underline;
    text-underline-offset: 2px;
  }
  .iwac-daterange__reset:focus-visible {
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 2px;
  }
  @media (max-width: 767px) {
    .iwac-daterange__year {
      height: var(--size-control-lg, 2.75rem);
    }
    .iwac-daterange__reset {
      display: inline-flex;
      align-items: center;
      min-height: var(--size-control-lg, 2.75rem);
      padding-inline: var(--space-2, 0.5rem);
    }
  }

  /*
   * Year-distribution histogram, sitting just above the track. The inline
   * margin matches the track so the bars share the thumbs' 0–100% span;
   * the bottom border is the axis line, so empty years (0-height bars) still
   * read as a continuous timeline. align-items:flex-end grows bars upward.
   */
  .iwac-daterange__hist {
    display: flex;
    align-items: flex-end;
    gap: 1px;
    height: 2rem;
    margin-inline: 0.625rem;
    border-bottom: 1px solid var(--border-light, #e2e5e8);
  }
  .iwac-daterange__bar {
    flex: 1 1 0;
    min-width: 0;
    /* A year with documents the user hasn't selected — quiet, present. */
    background: color-mix(in oklab, var(--muted, #66696e) 28%, transparent);
    /* Square, like every other mark on the page (IWAC-theme 2.33). */
    border-radius: 0;
    transition:
      height var(--transition-base, 200ms cubic-bezier(0.25, 1, 0.5, 1)),
      background-color var(--transition-fast, 150ms cubic-bezier(0.25, 1, 0.5, 1));
  }
  /* Years inside the selected range take the brand, echoing the fill bar. */
  .iwac-daterange__bar--in {
    background: color-mix(in oklab, var(--primary, #18298d) 70%, transparent);
  }
  @media (prefers-reduced-motion: reduce) {
    .iwac-daterange__bar {
      transition: none;
    }
  }

  /*
   * Single visible track. The whole row is 1.5rem tall so the thumbs
   * have room to sit on top, but the track itself is just 6px.
   * Click anywhere on the row → jump the nearer thumb (handled by
   * the parent's onclick when the target is the track itself).
   */
  .iwac-daterange__track {
    position: relative;
    height: 1.5rem;
    /* Inset the track by one thumb-radius (0.625rem) so the centred thumbs
       (transform: translateX(-50%)) at the 0% / 100% bounds sit flush INSIDE
       the panel, aligned with the other facet rows, instead of overhanging the
       content edge by half a thumb — that overhang was clipped by the sidebar's
       overflow and read as a missing left gutter. padding-inline keeps the
       drawn line + fill aligned within that inset track. */
    margin-inline: 0.625rem;
    padding-inline: 0.625rem;
    cursor: pointer;
    touch-action: pan-y; /* allow vertical scroll, capture horizontal drags */
  }
  .iwac-daterange__track::before {
    /* Base track — drawn once. */
    content: '';
    position: absolute;
    inset-block: calc(50% - 3px);
    inset-inline: 0.625rem;
    height: 6px;
    /* 3:1 against the page in both themes (WCAG 1.4.11): --surface-sunken
       alone measured 1.1:1, a track nobody could see. */
    background: color-mix(in oklab, var(--muted, #66696e) 80%, var(--surface-sunken, #f4f1ef));
    /* A ruled bar, not a capsule: only the thumbs (dots) stay round. */
    border-radius: 0;
    pointer-events: none;
  }
  .iwac-daterange__filled {
    /* Selected segment, from one thumb's centre to the other's: the same
       percentages of the same padding box the thumbs are placed in. It used
       to add the 0.625rem inset on top, which shifted it one thumb radius
       to the right of both thumbs (hidden under the right one, short of the
       left one's centre). */
    position: absolute;
    inset-block: calc(50% - 3px);
    inset-inline-start: var(--iwac-fill-start);
    width: calc(var(--iwac-fill-end) - var(--iwac-fill-start));
    height: 6px;
    background: var(--primary, #18298d);
    border-radius: 0;
    pointer-events: none;
  }

  /* Forced colours drop backgrounds, and the track, its fill and the
     histogram are nothing else: paint them in system colours. */
  @media (forced-colors: active) {
    .iwac-daterange__track::before,
    .iwac-daterange__bar {
      forced-color-adjust: none;
      background: GrayText;
    }
    .iwac-daterange__filled,
    .iwac-daterange__bar--in {
      forced-color-adjust: none;
      background: Highlight;
    }
  }

  .iwac-daterange__thumb {
    position: absolute;
    inset-block: calc(50% - 0.625rem);
    inset-inline-start: 0;
    /* `transform: translateX(-50%)` centres the thumb on its point. */
    transform: translateX(-50%);
    width: 1.25rem;
    height: 1.25rem;
    background: var(--surface, #fdfcfb);
    border: 2px solid var(--primary, #18298d);
    border-radius: var(--radius-full, 9999px);
    box-shadow: var(--shadow-sm, 0 0 0 0 transparent);
    cursor: grab;
    transition:
      transform 80ms ease,
      box-shadow 80ms ease;
    /* Above the filled segment so it stays interactive. */
    z-index: 1;
  }
  /*
   * WCAG 2.2 SC 2.5.8 target size. The visible thumb is 20×20 — small enough
   * to sit on a 6px track without swallowing it, and no exception applies to a
   * role=slider handle. This pseudo-element extends the POINTER target to
   * 24×24 without touching the geometry the track and the fill are aligned to
   * (both are inset by one visible thumb-radius, 0.625rem).
   *
   * -4px, not -2px: an absolutely-positioned child is inset from its
   * containing block's PADDING box, and the thumb is border-box with a 2px
   * border — so its padding box is 16px, and -2px produced a 20×20 target
   * identical to the visible one. Measured by hit-test, not by arithmetic:
   * elementFromPoint 11px above the thumb's centre returned the track.
   */
  .iwac-daterange__thumb::before {
    content: '';
    position: absolute;
    inset: -4px;
    border-radius: inherit;
  }
  .iwac-daterange__thumb:hover {
    transform: translateX(-50%) scale(1.08);
    box-shadow: var(--shadow-md, 0 0 0 0 transparent);
  }
  .iwac-daterange__thumb:focus-visible {
    /* The translucent halo measured 1.01:1 against the dark track — a slider
       thumb is exactly the control that cannot afford a tint-only indicator.
       The solid outline keeps the thumb's resting shadow underneath it. */
    outline: var(--focus-outline, 2px solid #18298d);
    outline-offset: 2px;
  }
  .iwac-daterange__thumb--dragging {
    cursor: grabbing;
    transform: translateX(-50%) scale(1.12);
    box-shadow: var(--shadow-md, 0 0 0 0 transparent);
  }

  /*
   * The thumbs use `inset-inline-start: NN%` plus `transform: translateX(-50%)`
   * to centre on their value, in the track's padding box. The filled segment
   * uses the same percentages without a transform, so it runs from centre to
   * centre; at 0% and 100% the half-thumbs past the drawn line cover it.
   */
</style>
