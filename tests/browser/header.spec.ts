import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Locator, type Page } from '@playwright/test';
import { HEADER_LANDING, serve } from './fixture';

/**
 * The BUILT header enhancer (asset/dist/iwac-search-header.{js,css}) in a real
 * browser: the masthead typeahead Module.php injects on every public page of
 * the site, against the stubbed page and Typesense of ./fixture.ts. The unit
 * suite (tests/client/header.test.ts) pins its logic under jsdom; this pins
 * what jsdom cannot: the bundle mounting from the page's config, real
 * keyboard focus, the stylesheet it loads itself, and what axe makes of it.
 */

const PAGE = '/s/westafrica/page/about';

const searchBox = (page: Page): Locator => page.getByRole('combobox', { name: 'Search the site' });
const listbox = (page: Page): Locator => page.getByRole('listbox', { name: 'Suggestions' });
/** The persistent "No matches." live region, outside the listbox. */
const status = (page: Page): Locator => page.locator('.iwac-header-suggest [role="status"]');

/** Open the page and wait for the enhancer to have taken the form over. */
async function open(page: Page): Promise<void> {
  await page.goto(PAGE);
  await expect(page.locator('form[data-iwac-header-search]')).toHaveAttribute(
    'data-iwac-header-enhanced',
    '1',
  );
}

/** Type a prefix and wait for its suggestions to be on screen. */
async function suggest(page: Page, text: string, firstHit: string): Promise<void> {
  await searchBox(page).pressSequentially(text);
  await expect(listbox(page).getByRole('option', { name: firstHit })).toBeVisible();
}

test.describe('the header typeahead', () => {
  test('typing shows suggestions: the search action, articles, then entities', async ({ page }) => {
    const stub = await serve(page, 'header');
    await open(page);
    await suggest(page, 'Ouag', 'Le Ramadan à Ouagadougou');

    const options = listbox(page).getByRole('option');
    await expect(options).toHaveCount(3);
    await expect(options.nth(0)).toHaveAccessibleName('Search for “Ouag”');
    await expect(options.nth(1)).toHaveAccessibleName('Le Ramadan à Ouagadougou');
    await expect(options.nth(2)).toHaveAccessibleName(/^Ouagadougou/);
    await expect(searchBox(page)).toHaveAttribute('aria-expanded', 'true');
    // The enhancer loaded its own stylesheet, once.
    await expect(page.locator('link[data-iwac-header-css]')).toHaveCount(1);
    expect(stub.requests.filter((r) => r.kind === 'suggest').at(-1)?.body.searches?.[0]?.q).toBe(
      'Ouag',
    );
  });

  test('the arrow keys move the active option, and focus stays in the box', async ({ page }) => {
    await serve(page, 'header');
    await open(page);
    await suggest(page, 'Ouag', 'Le Ramadan à Ouagadougou');
    const box = searchBox(page);
    const options = listbox(page).getByRole('option');

    // The search action is armed first.
    await expect(options.nth(0)).toHaveAttribute('aria-selected', 'true');
    await box.press('ArrowDown');
    await expect(options.nth(1)).toHaveAttribute('aria-selected', 'true');
    await expect(options.nth(0)).toHaveAttribute('aria-selected', 'false');
    const id = await options.nth(1).getAttribute('id');
    await expect(box).toHaveAttribute('aria-activedescendant', id ?? '');
    // Up from the first option wraps to the last.
    await box.press('ArrowUp');
    await box.press('ArrowUp');
    await expect(options.nth(2)).toHaveAttribute('aria-selected', 'true');
    await expect(box).toBeFocused();
  });

  test('Enter on the search action searches the landing page for the text', async ({ page }) => {
    await serve(page, 'header');
    await open(page);
    await suggest(page, 'Ouag', 'Le Ramadan à Ouagadougou');
    await searchBox(page).press('Enter');
    await expect(page).toHaveURL(`${HEADER_LANDING}?q=Ouag`);
  });

  test('Enter on an article opens its record on the site being read', async ({ page }) => {
    await serve(page, 'header');
    await open(page);
    await suggest(page, 'Ouag', 'Le Ramadan à Ouagadougou');
    await searchBox(page).press('ArrowDown');
    await searchBox(page).press('Enter');
    await expect(page).toHaveURL('http://iwac.test/westafrica/item/iwac-article-0000101');
  });

  test('a click on an entity searches the landing page for its name', async ({ page }) => {
    await serve(page, 'header');
    await open(page);
    await suggest(page, 'Ouag', 'Le Ramadan à Ouagadougou');
    await listbox(page)
      .getByRole('option', { name: /^Ouagadougou/ })
      .click();
    await expect(page).toHaveURL(`${HEADER_LANDING}?q=Ouagadougou`);
  });

  test('Escape closes the panel and announces nothing', async ({ page }) => {
    await serve(page, 'header');
    await open(page);
    await suggest(page, 'Ouag', 'Le Ramadan à Ouagadougou');
    const box = searchBox(page);
    await box.press('ArrowDown');
    await box.press('Escape');

    await expect(listbox(page)).toBeHidden();
    await expect(box).toHaveAttribute('aria-expanded', 'false');
    await expect(box).not.toHaveAttribute('aria-activedescendant');
    await expect(status(page)).toHaveText('');
    // Closing is not an act that navigates.
    await expect(page).toHaveURL(PAGE);
    await expect(box).toHaveValue('Ouag');
  });

  test('says "No matches" only once the answer is in', async ({ page }) => {
    const stub = await serve(page, 'header');
    await open(page);

    let release = (): void => {};
    stub.holdSuggests = new Promise<void>((resolve) => {
      release = resolve;
    });
    await searchBox(page).pressSequentially('zzzz');
    // The search action shows at once; the request is out but unanswered.
    await expect(listbox(page).getByRole('option', { name: 'Search for “zzzz”' })).toBeVisible();
    await expect.poll(() => stub.requests.filter((r) => r.kind === 'suggest').length).toBe(1);
    await expect(status(page)).toHaveText('');

    release();
    await expect(status(page)).toHaveText('No matches.');
  });

  test('no serious accessibility violations with the panel open', async ({ page }) => {
    await serve(page, 'header');
    await open(page);
    await suggest(page, 'Ouag', 'Le Ramadan à Ouagadougou');
    await searchBox(page).press('ArrowDown');
    // The panel's stylesheet arrives after the form is enhanced, and the
    // panel eases in: scan the settled, styled panel, not its first frame.
    await page.waitForFunction(() =>
      [...document.styleSheets].some((sheet) => sheet.href?.endsWith('iwac-search-header.css')),
    );
    await page.waitForFunction(() =>
      document.getAnimations().every((animation) => animation.playState !== 'running'),
    );
    const results = await new AxeBuilder({ page }).analyze();
    const serious = results.violations
      .filter((v) => v.impact === 'serious' || v.impact === 'critical')
      .map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`);
    expect(serious).toEqual([]);
  });
});
