// Advanced search (ADR-034): body text is found and matches are marked, the
// type filter and Arabic letter variants work by keyboard and without
// JavaScript, and System → Search queues a rebuild, checked with axe-core
// (System → Search itself is also in the admin sweep, admin.spec.js).
// The content comes from server/seed.php.
import { test, expect } from '@playwright/test';
import { expectAccessible, signInWithKeyboard, tabTo } from './helpers.js';

/** Playwright's click waits for animation frames, which a page without script does not run: press buttons instead. */
async function press(page, button) {
    await button.focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
}

test('body text is found, marked and filtered by type with the keyboard', async ({ page }) => {
    await page.goto('/');
    await tabTo(page, page.getByRole('searchbox').first());
    await page.keyboard.type('offices six');
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/search\?q=offices%20six|\/search\?q=offices\+six/);
    await expect(page.getByRole('status')).toHaveText('One result.');
    const result = page.locator('.search-results li');
    await expect(result.getByRole('link', { name: 'New opening hours' })).toBeVisible();
    await expect(result.locator('mark')).toHaveText(['Offices', 'six']);
    await expectAccessible(page, 'en search with marks');

    const type = page.getByLabel('Content type');
    await tabTo(page, type);
    await type.selectOption('page');
    const submit = page.locator('main').getByRole('button', { name: 'Search' });
    await tabTo(page, submit);
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/type=page/);
    await expect(page.getByRole('status')).toHaveText('No results.');
    await expect(page.getByLabel('Content type')).toHaveValue('page');
    await expectAccessible(page, 'en search filtered to pages');
});

test('Arabic search matches letter variants without JavaScript', async ({ browser, page: checker }) => {
    const context = await browser.newContext({ javaScriptEnabled: false });
    const page = await context.newPage();
    await page.goto('/ar');
    const box = page.getByRole('searchbox').first();
    await box.focus();
    // "السادسه" with ha for ta marbuta, and "مكاتب" without the article.
    await page.keyboard.type('السادسه مكاتب');
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.getByRole('link', { name: 'ساعات العمل الجديدة' })).toBeVisible();
    await expect(page.locator('.search-results mark')).toHaveText(['المكاتب', 'السادسة']);
    // axe needs script: check the same results page in a normal browser.
    await checker.goto(page.url());
    await expectAccessible(checker, 'ar search results');
    await context.close();
});

test('System → Search queues a rebuild without JavaScript', async ({ browser }) => {
    const context = await browser.newContext({ javaScriptEnabled: false });
    const page = await context.newPage();
    await signInWithKeyboard(page, 'admin@example.test', '/admin/system/search');
    await expect(page.locator('h1')).toHaveText('Search');
    await expect(page.getByRole('status').filter({ hasText: 'in the index' })).toBeVisible();

    await press(page, page.getByRole('button', { name: 'Rebuild the index' }));
    await expect(page.getByText('The rebuild has been queued.')).toBeVisible();
    await context.close();
});
