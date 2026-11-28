import { tick } from 'svelte';

/** An element, or a thunk evaluated after the update. */
export type FocusCandidate =
  HTMLElement | null | undefined | (() => HTMLElement | null | undefined);

/**
 * After a page change: focus the results region (the pager button pressed is
 * about to be re-rendered, which would drop focus to <body>) and bring its top
 * into view — smoothly unless the reader asked for reduced motion. Focus does
 * not scroll (`preventScroll`), so the smooth scroll is not cancelled by it.
 */
export function landOnResults(
  region: HTMLElement | null,
  anchor: HTMLElement | null = region,
): void {
  region?.focus({ preventScroll: true });
  const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
  anchor?.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'start' });
}

/**
 * Put focus back somewhere sensible after a control removed itself.
 *
 * A button that a click makes disappear — a chip that removes its filter, a
 * "clear" ×, "Clear all", the slider's Reset — takes the keyboard focus down with it: focus falls to <body>, and
 * the next Tab restarts at the top of a page whose facet column alone is ~100
 * stops long. ResultSummary solved it for its chips first; this is that fix
 * made reusable.
 *
 * Waits for the DOM update the removal caused, then — only if focus really
 * was lost — focuses the first candidate that is still in the document.
 * Candidates are elements or thunks (evaluated after the update, so a thunk
 * can find the chip that took the removed one's place). Any focus the update
 * itself placed somewhere real is left alone. A control replaced only once
 * a response arrives needs {@link refocusAfterResponse} instead.
 */
export async function refocus(...candidates: FocusCandidate[]): Promise<void> {
  await tick();
  const active = document.activeElement;
  if (active && active !== document.body && active.isConnected) return;
  for (const candidate of candidates) {
    const el = typeof candidate === 'function' ? candidate() : candidate;
    if (el?.isConnected) {
      el.focus();
      return;
    }
  }
}

/** {@link refocusAfterResponse}'s handle: armed by the click, settled by an effect. */
export interface ResponseRefocus {
  /**
   * The control was pressed and the request it starts is about to run.
   * `busy` is the loading flag as it reads now: a request already in flight
   * is superseded by the new one, so the flag will not rise again first.
   */
  arm(busy: boolean): void;
  /** Call from an effect that reads the loading flag, with its value. */
  settle(busy: boolean): void;
}

/**
 * {@link refocus} for a control that is replaced by a RESPONSE rather than by
 * the update its click causes — the related-documents offer, whose banner
 * only exists once the opted-in search has answered.
 *
 * refocus() alone looked one tick after the click: the offer was still in the
 * document (or the skeleton had taken it, with nothing to land on yet), so it
 * returned, and focus fell to <body> when the response arrived. This waits
 * for the loading flag to rise and fall again, then refocuses — only if focus
 * really was lost, as refocus() does. Plain state, not $state: the effect
 * that drives it must depend on the loading flag alone.
 */
export function refocusAfterResponse(...candidates: FocusCandidate[]): ResponseRefocus {
  let armed = false;
  let started = false;
  return {
    arm(busy) {
      armed = true;
      started = busy;
    },
    settle(busy) {
      if (!armed) return;
      if (busy) {
        started = true;
        return;
      }
      if (!started) return;
      armed = false;
      started = false;
      void refocus(...candidates);
    },
  };
}
