// Reporting (ADR-036): the reports index and a report's filters by keyboard,
// the chart beside its table, a CSV export, an audit export whose entries
// carry their hashes, and an editor's Arabic report screen without
// JavaScript, checked with axe-core. The report screens are also in the
// admin sweep (admin.spec.js).
import { test, expect } from '@playwright/test';
import { PASSWORD, expectAccessible, signInWithKeyboard, tabTo } from './helpers.js';

/** Playwright's click waits for animation frames, which a page without script does not run: press buttons instead. */
async function press(page, button) {
    await button.focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
}

test('an administrator filters a report and exports it with the keyboard', async ({ page }) => {
    await signInWithKeyboard(page, 'admin@example.test', '/admin/reports');
    await expect(page.locator('h1')).toHaveText('Reports');
    const main = page.locator('#main');
    await expect(main.getByRole('link', { name: 'Review times' })).toBeVisible();
    await expectAccessible(page, 'en reports index');

    await tabTo(page, main.getByRole('link', { name: 'Content activity' }));
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/admin\/reports\/content_activity$/);
    const group = page.getByLabel('Group by', { exact: true });
    await tabTo(page, group);
    await group.selectOption('week');
    await tabTo(page, page.getByRole('button', { name: 'Show report' }));
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/group=week/);
    await expect(page.getByLabel('Group by', { exact: true })).toHaveValue('week');
    await expect(page.locator('figure svg[role="img"]')).toBeVisible();
    await expect(page.getByRole('heading', { name: 'By period' })).toBeVisible();
    await expect(page.locator('table').first().locator('th[scope="col"]').first()).toBeVisible();
    await expectAccessible(page, 'en content activity by week');

    // A CSV export: a download with a byte order mark.
    await page.goto('/admin/reports/content_overview');
    const link = page.getByRole('region', { name: 'By content type' }).getByRole('link', { name: 'Export CSV' });
    const [download] = await Promise.all([page.waitForEvent('download'), link.click()]);
    expect(download.suggestedFilename()).toMatch(/^content_overview-by_type-\d{8}-\d{6}\.csv$/);
    const csv = await (await download.createReadStream()).toArray();
    expect(Buffer.concat(csv).subarray(0, 3)).toEqual(Buffer.from([0xef, 0xbb, 0xbf]));

    // The audit export asks for the password when sudo mode has lapsed, and every entry carries its hashes.
    await page.goto('/admin/reports/audit');
    await expect(page.getByText('asks for your password').first()).toBeVisible();
    const href = await page.getByRole('region', { name: 'Entries' }).getByRole('link', { name: 'Export JSON Lines' }).getAttribute('href');
    let response = await page.request.get(href, { maxRedirects: 0 });
    if (response.status() === 303) {
        expect(response.headers().location).toContain('/sudo');
        await page.goto(response.headers().location);
        await page.locator('#password').fill(PASSWORD);
        await press(page, page.locator('main button[type="submit"]').first());
        response = await page.request.get(href, { maxRedirects: 0 });
    }
    expect(response.status()).toBe(200);
    expect(response.headers()['content-type']).toContain('application/x-ndjson');
    const first = JSON.parse((await response.text()).split('\n')[0]);
    expect(first.hash).toMatch(/^[0-9a-f]{64}$/);
    expect(first.prev_hash).toMatch(/^[0-9a-f]{64}$/);
    expect(first.uuid).toMatch(/^[0-9a-f-]{36}$/);
});

test('an editor reads a report in Arabic without JavaScript', async ({ browser }) => {
    const context = await browser.newContext({ javaScriptEnabled: false });
    const page = await context.newPage();
    await signInWithKeyboard(page, 'editor@example.test', '/admin/reports/content_overview');
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.locator('h1')).toHaveText('نظرة عامة على المحتوى');
    await page.getByLabel('نوع المحتوى', { exact: true }).selectOption('page');
    await press(page, page.getByRole('button', { name: 'عرض التقرير' }));
    await expect(page).toHaveURL(/type=page/);
    await expect(page.getByRole('heading', { name: 'حسب نوع المحتوى' })).toBeVisible();

    expect((await page.request.get('/admin/reports/audit')).status()).toBe(403);
    await context.close();

    // axe-core needs script: the same screen, checked with JavaScript on.
    const checked = await browser.newContext();
    const checker = await checked.newPage();
    await signInWithKeyboard(checker, 'editor@example.test', '/admin/reports/content_overview?type=page');
    await expect(checker.locator('h1')).toHaveText('نظرة عامة على المحتوى');
    await expectAccessible(checker, 'ar content overview');
    await checked.close();
});
