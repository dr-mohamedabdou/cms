import { test, expect } from '@playwright/test';
import { expectAccessible, signInWithKeyboard } from './helpers.js';

test('an editor sees an Arabic admin limited to their permissions', async ({ page }) => {
    await signInWithKeyboard(page, 'editor@example.test');
    await expect(page).toHaveURL(/\/admin$/);
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    // The dashboard, the content screens, the media library, menus and widgets;
    // no user, settings, theme or content-model screens.
    await expect(page.locator('#admin-nav a')).toHaveCount(10);
    await expect(page.locator('#admin-nav a[href="/admin/menus"]')).toHaveCount(1);
    await expect(page.locator('#admin-nav a[href="/admin/redirects"]')).toHaveCount(1);
    await expect(page.locator('#admin-nav a[href="/admin/settings/seo"]')).toHaveCount(0);
    await expect(page.locator('#admin-nav a[href="/admin/themes"]')).toHaveCount(0);
    await expect(page.locator('#admin-nav a[href="/admin/schema/types"]')).toHaveCount(0);
    await expect(page.locator('#admin-nav a[href="/admin/media"]')).toHaveCount(1);
    await expectAccessible(page, 'ar editor dashboard');

    await page.goto('/admin/users');
    expect(page.url()).toMatch(/\/admin\/users$/);
    await expect(page.locator('h1')).toHaveCount(1);
    await expectAccessible(page, 'ar 403 page');

    for (const path of ['/account', '/account/notifications', '/account/2fa']) {
        await page.goto(path);
        await expectAccessible(page, `ar editor ${path}`);
    }
});
