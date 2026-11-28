import { afterEach, describe, expect, it } from 'vitest';
import { refocus, refocusAfterResponse } from '../../src/svelte/lib/refocus';

/**
 * S-07: a control that removes itself must not drop focus to <body>.
 */
describe('refocus', () => {
  afterEach(() => {
    document.body.innerHTML = '';
  });

  function setup(): { gone: HTMLButtonElement; a: HTMLButtonElement; b: HTMLButtonElement } {
    document.body.innerHTML =
      '<button id="gone">×</button><button id="a">a</button><button id="b">b</button>';
    const byId = (id: string) => document.getElementById(id) as HTMLButtonElement;
    return { gone: byId('gone'), a: byId('a'), b: byId('b') };
  }

  it('focuses the first candidate still in the document once focus was lost', async () => {
    const { gone, a, b } = setup();
    gone.focus();
    gone.remove(); // what a removed chip does
    a.remove();
    await refocus(a, () => b);
    expect(document.activeElement).toBe(b);
  });

  it('leaves focus alone when the update put it somewhere real', async () => {
    const { a, b } = setup();
    a.focus();
    await refocus(b);
    expect(document.activeElement).toBe(a);
  });

  it('evaluates thunks after the update, so they can find the replacement', async () => {
    const { gone } = setup();
    gone.focus();
    gone.remove();
    const pending = refocus(() => document.getElementById('late'));
    document.body.insertAdjacentHTML('beforeend', '<button id="late">late</button>');
    await pending;
    expect(document.activeElement?.id).toBe('late');
  });
});

/**
 * #137: opting into related documents replaces the offer with a banner only
 * when the opted-in search answers. refocus() alone looked one tick after the
 * click, found the offer still there and returned; focus then fell to <body>.
 */
describe('refocusAfterResponse', () => {
  afterEach(() => {
    document.body.innerHTML = '';
  });

  /** The offer, focused (it was just pressed). */
  function offer(): HTMLButtonElement {
    document.body.innerHTML = '<div id="slot"><button class="toggle">offer</button></div>';
    const button = document.querySelector<HTMLButtonElement>('.toggle');
    if (!button) throw new Error('no offer');
    button.focus();
    return button;
  }

  /** What the response does: the banner's button takes the offer's place. */
  function answer(): HTMLButtonElement {
    const slot = document.getElementById('slot');
    if (!slot) throw new Error('no slot');
    slot.innerHTML = '<button class="toggle">banner</button>';
    return slot.querySelector<HTMLButtonElement>('.toggle') as HTMLButtonElement;
  }

  const toggle = () => document.querySelector<HTMLElement>('.toggle');
  const settled = () => new Promise((resolve) => setTimeout(resolve, 0));

  it('waits for the response, then lands on the control that replaced the pressed one', async () => {
    offer();
    const focus = refocusAfterResponse(toggle);
    focus.arm(false);
    focus.settle(true); // the search starts: the offer is still on screen
    await settled();
    expect(document.activeElement?.textContent).toBe('offer');
    const banner = answer();
    expect(document.activeElement).toBe(document.body);
    focus.settle(false); // the response arrived
    await settled();
    expect(document.activeElement).toBe(banner);
  });

  it('does nothing before the request has started', async () => {
    offer();
    const focus = refocusAfterResponse(toggle);
    focus.arm(false);
    focus.settle(false); // an effect that ran before the loading flag rose
    answer();
    await settled();
    expect(document.activeElement).toBe(document.body);
    focus.settle(true);
    focus.settle(false);
    await settled();
    expect(document.activeElement?.textContent).toBe('banner');
  });

  it('armed while a request is in flight, settles when the flag falls', async () => {
    offer();
    const focus = refocusAfterResponse(toggle);
    focus.arm(true); // the flag will not rise again: it never fell
    const banner = answer();
    focus.settle(false);
    await settled();
    expect(document.activeElement).toBe(banner);
  });

  it('settles once: a later search does not move focus again', async () => {
    offer();
    const focus = refocusAfterResponse(toggle);
    focus.arm(false);
    focus.settle(true);
    const banner = answer();
    focus.settle(false);
    await settled();
    expect(document.activeElement).toBe(banner);
    banner.blur();
    focus.settle(true);
    focus.settle(false);
    await settled();
    expect(document.activeElement).toBe(document.body);
  });

  it('falls back to the next candidate when the response brought no control', async () => {
    offer();
    document.body.insertAdjacentHTML('beforeend', '<div id="results" tabindex="-1"></div>');
    const focus = refocusAfterResponse(toggle, () => document.getElementById('results'));
    focus.arm(false);
    focus.settle(true);
    document.getElementById('slot')?.remove(); // the opted-in search failed
    focus.settle(false);
    await settled();
    expect(document.activeElement?.id).toBe('results');
  });
});
