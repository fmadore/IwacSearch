import { readFileSync } from 'node:fs';
import { expect, test, type Locator, type Page } from '@playwright/test';
import { serve } from './fixture';

/**
 * A result set longer than one page (32 articles, ten to a page), in a real
 * browser: paging and what resets it, Back and Forward, facets that combine,
 * the export, and the pointer behaviours jsdom cannot show — a mouse at rest
 * under the box, a click and a swipe on the year slider.
 */

const SEARCH = '/s/westafrica/search';

const cards = (page: Page): Locator => page.getByRole('article');
const searchBox = (page: Page): Locator =>
  page.getByRole('combobox', { name: 'Search the collection…' });
const pager = (page: Page): Locator => page.getByRole('navigation', { name: 'Results pagination' });
const results = (page: Page): Locator => page.locator('.iwac-search__results');
const summary = (page: Page): Locator => page.locator('.iwac-summary');
const param = (page: Page, name: string): string | null =>
  new URL(page.url()).searchParams.get(name);

async function open(page: Page, query = '') {
  const stub = await serve(page, 'archive');
  await page.goto(`${SEARCH}${query}`);
  await expect(cards(page).first()).toBeVisible();
  return stub;
}

async function goToPage(page: Page, n: number): Promise<void> {
  await pager(page)
    .getByRole('button', { name: `Page ${n}`, exact: true })
    .click();
  await expect.poll(() => param(page, 'page')).toBe(String(n));
}

test.describe('paging', () => {
  test('page 2 shows the next ten and takes focus to the results', async ({ page }) => {
    await open(page);
    await expect(cards(page).first()).toContainText('Hadj 2021'); // newest first
    await goToPage(page, 2);
    await expect(cards(page).first()).toContainText('Hadj 2011');
    await expect(cards(page)).toHaveCount(10);
    await expect(results(page)).toBeFocused();
  });

  test('a filter, a sort and a new query each start again at page 1', async ({ page }) => {
    const stub = await open(page);
    const last = () => stub.searches().at(-1);

    await goToPage(page, 2);
    await page.getByRole('checkbox', { name: /^Sidwaya/ }).check();
    await expect(summary(page)).toContainText('16');
    expect(param(page, 'page')).toBeNull();
    expect(last()?.page).toBe(1);

    await goToPage(page, 2);
    await page.getByRole('combobox', { name: 'Sort by' }).selectOption('date:asc');
    await expect(cards(page).first()).toContainText('Hadj 1990');
    expect(param(page, 'page')).toBeNull();
    expect(last()?.page).toBe(1);

    await goToPage(page, 2);
    await searchBox(page).fill('pèlerins');
    await expect.poll(() => last()?.q).toBe('pèlerins');
    expect(last()?.page).toBe(1);
    expect(param(page, 'page')).toBeNull();
  });

  test('a space after the query is not a new search', async ({ page }) => {
    const stub = await open(page, '?q=Hadj&page=2&sort=date:desc');
    const before = stub.searches().length;
    await searchBox(page).press('End');
    await searchBox(page).pressSequentially(' ');
    await page.waitForTimeout(500); // past the 250 ms debounce
    expect(stub.searches()).toHaveLength(before);
    expect(param(page, 'page')).toBe('2');
  });

  test('Back returns to the list as it was before a filter', async ({ page }) => {
    await open(page);
    await goToPage(page, 2);
    await page.getByRole('checkbox', { name: /^Togo/ }).check();
    await expect(cards(page)).toHaveCount(8);
    await page.goBack();
    await expect(cards(page).first()).toContainText('Hadj 2011');
    await expect(page.getByRole('checkbox', { name: /^Togo/ })).not.toBeChecked();
    await page.goForward();
    await expect(cards(page)).toHaveCount(8);
    await expect(page.getByRole('checkbox', { name: /^Togo/ })).toBeChecked();
  });

  test('a page past the end opens the last one', async ({ page }) => {
    await open(page, '?page=99');
    await expect(cards(page)).toHaveCount(2);
    await expect(cards(page).last()).toContainText('Hadj 1990');
    expect(param(page, 'page')).toBe('4');
  });
});

test.describe('facets', () => {
  test('a second country can be ticked after the first, and the two add up', async ({ page }) => {
    await open(page);
    await page.getByRole('checkbox', { name: /^Togo/ }).check();
    await expect(cards(page)).toHaveCount(8);
    // The others are still offered, with what each would add.
    await expect(page.getByRole('checkbox', { name: 'Bénin 8' })).toBeVisible();
    await page.getByRole('checkbox', { name: /^Bénin/ }).check();
    await expect(summary(page)).toContainText('16');
    expect(new URL(page.url()).searchParams.getAll('f.country_ss').sort()).toEqual([
      'Bénin',
      'Togo',
    ]);
    // Another facet does narrow the countries' counts.
    await page.getByRole('checkbox', { name: /^Sidwaya/ }).check();
    await expect(page.getByRole('checkbox', { name: 'Niger 4' })).toBeVisible();
  });

  test('the active filters stand on screen once', async ({ page }) => {
    await open(page, '?f.country_ss=Togo');
    await expect(page.getByRole('button', { name: /^Remove filter Country: Togo$/ })).toHaveCount(
      // The summary's chip, and each of the eight cards' own country toggle.
      9,
    );
    await expect(summary(page).locator('.iwac-chip')).toHaveCount(1);
    await expect(page.locator('.iwac-facets .iwac-chip')).toHaveCount(0);
  });

  test('a search that finds nothing leaves no empty facets behind', async ({ page }) => {
    await open(page);
    await searchBox(page).fill('introuvable');
    await expect(page.getByText('No results.', { exact: true })).toBeVisible();
    await expect(page.getByText('No values for this filter.')).toHaveCount(0);
  });

  test('an old link’s retired facet or foreign sort is dropped, not an error', async ({ page }) => {
    await open(page, '?f.gemini_polarite_ss=Neutre&f.country_ss=Togo&sort=frequency:desc');
    await expect(cards(page)).toHaveCount(8);
    await expect(page.getByRole('alert')).toHaveCount(0);
  });

  test('a chip on a card moves focus to the results it changed', async ({ page }) => {
    await open(page);
    const chip = cards(page)
      .first()
      .getByRole('button', { name: /^Filter by .*: Bénin$/ });
    await chip.focus();
    await page.keyboard.press('Enter');
    await expect(cards(page)).toHaveCount(8);
    await expect(results(page)).toBeFocused();
  });

  test('Retry moves focus to the results it brought back', async ({ page }) => {
    const stub = await open(page);
    stub.failSearches = 1;
    await searchBox(page).fill('pèlerins');
    const retry = page.getByRole('alert').getByRole('button', { name: 'Retry' });
    await retry.focus();
    await page.keyboard.press('Enter');
    await expect(cards(page)).toHaveCount(10);
    await expect(results(page)).toBeFocused();
  });
});

test('exports the whole filtered set, not the page on screen', async ({ page }) => {
  await open(page, '?f.newspaper_ss=Sidwaya&date.from=1996');
  await page.getByRole('button', { name: 'Export the results' }).click();
  const [download] = await Promise.all([
    page.waitForEvent('download'),
    page.getByRole('button', { name: /JSON/ }).click(),
  ]);
  const file = JSON.parse(readFileSync(await download.path(), 'utf8')) as unknown;
  const text = JSON.stringify(file);
  const titles = [...text.matchAll(/"title":"(Hadj \d+)"/g)].map((m) => m[1]);
  expect(titles).toHaveLength(13); // the even years, 1996 to 2020
  expect(titles).toContain('Hadj 1996');
  expect(titles).not.toContain('Hadj 1997');
  await expect(page.getByRole('button', { name: 'Export the results' })).toBeFocused();
});

test.describe('pointer', () => {
  test('a mouse at rest under the box does not choose a suggestion for Enter', async ({ page }) => {
    await open(page);
    const box = searchBox(page);
    const at = (await box.boundingBox())!;
    // Where the second row will appear.
    await box.focus();
    await page.mouse.move(at.x + 60, at.y + at.height + 70);
    await box.pressSequentially('Hadj 199');
    const options = page.getByRole('listbox', { name: 'Suggestions' }).getByRole('option');
    await expect(options.nth(1)).toBeVisible();
    await page.waitForTimeout(200); // the browser's own hover update after layout
    await expect(options.first()).toHaveAttribute('aria-selected', 'true');
    await box.press('Enter');
    await expect(page).toHaveURL(/q=Hadj\+199/);
    await expect(cards(page).first()).toBeVisible();

    // A mouse that moves still chooses.
    await box.pressSequentially('0');
    await expect(options.nth(1)).toBeVisible();
    await page.mouse.move(at.x + 64, at.y + at.height + 72);
    await expect(options.nth(1)).toHaveAttribute('aria-selected', 'true');
  });

  test('typing after moving down the list arms the search again', async ({ page }) => {
    const stub = await open(page);
    const box = searchBox(page);
    await box.pressSequentially('Hadj 199');
    const options = page.getByRole('listbox', { name: 'Suggestions' }).getByRole('option');
    await expect(options.nth(1)).toBeVisible();
    await box.press('ArrowDown');
    // Answered only after Enter: the rows on screen are the old text's.
    let release!: () => void;
    stub.holdSuggests = new Promise((resolve) => (release = resolve));
    await box.pressSequentially('5');
    await box.press('Enter');
    release();
    await expect(page).toHaveURL(/q=Hadj\+1995/);
  });

  test('a click on a year handle sets no year; a drag sets the one it reaches', async ({
    page,
  }) => {
    await open(page);
    const from = page.getByRole('slider', { name: 'From year' });
    const box = (await from.boundingBox())!;
    const y = box.y + box.height / 2;
    await page.mouse.click(box.x + box.width - 3, y); // off its centre
    await page.waitForTimeout(500);
    expect(param(page, 'date.from')).toBeNull();
    await expect(from).toBeFocused();

    await page.mouse.move(box.x + box.width / 2, y);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width / 2 + 60, y, { steps: 5 });
    await page.mouse.up();
    await expect.poll(() => param(page, 'date.from')).not.toBeNull();
    expect(Number(param(page, 'date.from'))).toBeGreaterThan(1992);
  });
});

test.describe('on a phone', () => {
  test.use({ viewport: { width: 390, height: 700 }, hasTouch: true });

  test('a swipe that starts on the year slider scrolls the drawer and sets no year', async ({
    page,
  }) => {
    await open(page);
    await page.getByRole('button', { name: /filters/i }).click();
    const track = page.locator('.iwac-daterange__track');
    await expect(track).toBeVisible();
    // The drawer slides in: measure it where it stops.
    await page.waitForFunction(() =>
      document.getAnimations().every((animation) => animation.playState !== 'running'),
    );
    const box = (await track.boundingBox())!;
    const cdp = await page.context().newCDPSession(page);
    for (const x of [box.x + box.width / 2, box.x + 2]) {
      await cdp.send('Input.synthesizeScrollGesture', {
        x,
        y: box.y + box.height / 2,
        yDistance: -120,
        gestureSourceType: 'touch',
      });
    }
    await page.waitForTimeout(300);
    expect(param(page, 'date.from')).toBeNull();
    expect(param(page, 'date.to')).toBeNull();
  });
});

test('at 768px the toolbar is one row', async ({ page }) => {
  await page.setViewportSize({ width: 768, height: 900 });
  await open(page);
  const bar = (await page.locator('.iwac-search__controls').boundingBox())!;
  expect(bar.height).toBeLessThan(64);
});
