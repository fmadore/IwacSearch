<script lang="ts">
  /**
   * Loading placeholder — a galley proof before the ink lands (design review
   * §03A). Replaces the old "dim the list to 0.65 opacity + 'Searching…'" cue
   * with shimmering ledger rows (or gallery tiles) that hold the same geometry
   * as real results, so the page doesn't jump when results arrive.
   *
   * Shape follows the active view. Respects prefers-reduced-motion: the shimmer
   * drops to a static tint (see the media query).
   *
   * Hidden from assistive tech: it used to be a role="status" region, torn
   * down and re-created populated on every search — one more polite region
   * competing with App's persistent one, which owns announcements, while the
   * results section's aria-busy already says "loading".
   */
  import type { ViewMode } from '../lib/types';

  interface Props {
    view: ViewMode;
    /** How many placeholder rows/tiles to draw. */
    count?: number;
  }

  const { view, count = 6 }: Props = $props();

  const rows = $derived(Array.from({ length: Math.max(1, count) }, (_, i) => i));
</script>

<div class={['iwac-skeleton', { 'iwac-skeleton--gallery': view === 'gallery' }]} aria-hidden="true">
  {#each rows as i (i)}
    {#if view === 'gallery'}
      <div class="iwac-skeleton__tile">
        <div class="iwac-skeleton__plate iwac-skeleton__shimmer"></div>
        <div
          class="iwac-skeleton__bar iwac-skeleton__shimmer"
          style="width:55%;height:0.6875rem"
        ></div>
        <div
          class="iwac-skeleton__bar iwac-skeleton__shimmer"
          style="width:92%;height:0.875rem"
        ></div>
        <div
          class="iwac-skeleton__bar iwac-skeleton__shimmer"
          style="width:40%;height:0.625rem"
        ></div>
      </div>
    {:else}
      <div class="iwac-skeleton__row">
        <div class="iwac-skeleton__lead">
          <div
            class="iwac-skeleton__bar iwac-skeleton__shimmer"
            style="width:38%;height:0.75rem"
          ></div>
          <div
            class="iwac-skeleton__bar iwac-skeleton__shimmer"
            style="width:85%;height:1.125rem"
          ></div>
        </div>
        <div class="iwac-skeleton__thumb iwac-skeleton__shimmer"></div>
        <div class="iwac-skeleton__details">
          <div
            class="iwac-skeleton__bar iwac-skeleton__shimmer"
            style="width:96%;height:0.75rem"
          ></div>
          <div
            class="iwac-skeleton__bar iwac-skeleton__shimmer"
            style="width:72%;height:0.75rem"
          ></div>
          <div
            class="iwac-skeleton__bar iwac-skeleton__shimmer"
            style="width:36%;height:0.6875rem"
          ></div>
        </div>
      </div>
    {/if}
  {/each}
</div>

<style>
  @keyframes iwac-skeleton-shimmer {
    0% {
      background-position: -180% 0;
    }
    100% {
      background-position: 180% 0;
    }
  }

  /* ── List: ruled ledger, closed bottom, matching ResultsList geometry ── */
  .iwac-skeleton {
    display: flex;
    flex-direction: column;
    border-block-end: 1px solid var(--border-light, #e2e5e8);
  }
  .iwac-skeleton__row {
    display: grid;
    grid-template-columns: 7rem minmax(0, 1fr);
    grid-template-rows: auto 1fr;
    grid-template-areas:
      'thumb lead'
      'thumb details';
    column-gap: var(--space-4, 1rem);
    row-gap: var(--space-2, 0.5rem);
    padding: var(--space-4, 1rem) var(--space-2, 0.5rem);
    border-block-start: 1px solid var(--border-light, #e2e5e8);
  }
  .iwac-skeleton__thumb {
    grid-area: thumb;
    align-self: start;
    width: 7rem;
    height: 7rem;
    border-radius: var(--radius-sm, 0);
  }
  .iwac-skeleton__lead {
    grid-area: lead;
    display: flex;
    flex-direction: column;
    gap: var(--space-1, 0.25rem);
  }
  .iwac-skeleton__details {
    grid-area: details;
    display: flex;
    flex-direction: column;
    gap: var(--space-2, 0.5rem);
  }
  .iwac-skeleton__bar {
    border-radius: var(--radius-sm, 0);
  }

  /* ── Gallery: tile grid, matching ResultGallery geometry ── */
  .iwac-skeleton--gallery {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(11rem, 1fr));
    gap: var(--space-6, 1.5rem);
    border-block-end: none;
  }
  .iwac-skeleton__tile {
    display: flex;
    flex-direction: column;
    gap: var(--space-2, 0.5rem);
  }
  .iwac-skeleton__plate {
    width: 100%;
    aspect-ratio: 4 / 3;
    border-radius: var(--radius-sm, 0);
  }

  /* Shimmer sweep — surface→border→surface gradient slid across. */
  .iwac-skeleton__shimmer {
    background: linear-gradient(
      90deg,
      var(--surface-sunken, #f4f1ef) 25%,
      var(--border-light, #e2e5e8) 50%,
      var(--surface-sunken, #f4f1ef) 75%
    );
    background-size: 200% 100%;
    animation: iwac-skeleton-shimmer 1.4s ease-in-out infinite;
  }

  @media (prefers-reduced-motion: reduce) {
    .iwac-skeleton__shimmer {
      /* Static tint — no sweep. */
      animation: none;
      background: var(--surface-sunken, #f4f1ef);
    }
  }

  /* Mirror ResultItem's narrow-viewport broadsheet layout (full-width lead +
     72px side thumbnail beside excerpt) so the galley proof matches. */
  @media (max-width: 599px) {
    .iwac-skeleton__row {
      grid-template-columns: minmax(0, 1fr) 4.5rem;
      grid-template-rows: auto auto;
      grid-template-areas:
        'lead lead'
        'details thumb';
      column-gap: var(--space-3, 0.75rem);
      row-gap: var(--space-2, 0.5rem);
      padding: var(--space-3, 0.75rem) var(--space-1, 0.25rem);
    }
    .iwac-skeleton__thumb {
      width: 4.5rem;
      height: 4.5rem;
    }
  }
</style>
