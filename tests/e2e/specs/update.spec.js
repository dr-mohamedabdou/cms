import { test, expect } from '@playwright/test';
import { expectAccessible, signInWithKeyboard, totp } from './helpers.js';

/*
 * Phase 11 exit criterion: a signed core update is applied from the admin,
 * and a failing one is rolled back. Runs against a separate copy of the code
 * (server/prepare-update.php), whose src and database folders are really
 * replaced: 0.1.0-dev → 0.1.1 succeeds; 0.1.1 → 0.1.2 fails in a migration
 * and is rolled back to 0.1.1.
 */
const port = process.env.E2E_UPDATE_PORT ?? '8098';
test.use({ baseURL: `http://127.0.0.1:${port}` });
test.describe.configure({ mode: 'serial' });

/** @type {import('@playwright/test').Page} */
let page;

test.beforeAll(async ({ browser }) => {
    page = await (await browser.newContext({ baseURL: `http://127.0.0.1:${port}` })).newPage();
    await signInWithKeyboard(page, 'root@example.test');
    await expect(page).toHaveURL(/\/account\/2fa$/);
    const secret = (await page.locator('#secret').textContent()) ?? '';
    await page.locator('#code').fill(totp(secret));
    await page.locator('#code').press('Enter');
    await page.getByRole('link', { name: 'I have stored my codes' }).click();
    await expect(page).toHaveURL(/\/admin$/);
});

test.afterAll(async () => {
    await page.context().close();
});

async function apply(version) {
    await page.goto('/admin/system/updates');
    await page.locator('li', { hasText: `cms-${version}.zip` }).getByRole('link', { name: 'Check' }).click();
    await expect(page.getByRole('status').filter({ hasText: 'signed by a trusted key' })).toBeVisible();
    await expectAccessible(page, `update check ${version}`);
    await page.getByLabel('Apply this update now').check();
    await page.getByRole('button', { name: `Update to ${version}` }).click();
    await expect(page).toHaveURL(/\/admin\/system\/updates\?update=/);
}

test('a signed update is applied, migrated and finished', async () => {
    await page.goto('/admin/system/updates');
    await expect(page.locator('p.fs-5 .badge')).toHaveText('0.1.0-dev');
    await expectAccessible(page, 'updates');

    await apply('0.1.1');

    await expect(page.getByRole('status').filter({ hasText: 'Updated from 0.1.0-dev to 0.1.1.' })).toBeVisible();
    await expect(page.locator('p.fs-5 .badge')).toHaveText('0.1.1');
    await expect(page.locator('tbody tr').first()).toContainText('Done');
    // A successful update can be undone by hand.
    await expect(page.getByRole('heading', { name: 'Undo the last update' })).toBeVisible();
    // The site is out of maintenance mode for everyone.
    const visitor = await page.context().browser().newContext();
    const response = await (await visitor.newPage()).goto(`http://127.0.0.1:${port}/`);
    expect(response.status()).toBe(200);
    await visitor.close();
});

test('a failing update is rolled back to the previous version', async () => {
    await apply('0.1.2');

    await expect(page.getByRole('status').filter({ hasText: 'The update to 0.1.2 failed and was rolled back.' })).toBeVisible();
    await expect(page.locator('p.fs-5 .badge')).toHaveText('0.1.1');
    const row = page.locator('tbody tr').first();
    await expect(row).toContainText('Rolled back');
    await row.getByText('Show the log').click();
    await expect(row.locator('pre')).toContainText('This migration fails on purpose.');
    await expect(row.locator('pre')).toContainText('Rolled back to 0.1.1.');
    await expectAccessible(page, 'updates after a rollback');

    const visitor = await page.context().browser().newContext();
    const response = await (await visitor.newPage()).goto(`http://127.0.0.1:${port}/`);
    expect(response.status()).toBe(200);
    await visitor.close();

    // A rolled-back attempt leaves nothing to undo by hand.
    await expect(page.getByRole('heading', { name: 'Undo the last update' })).toHaveCount(0);
});
