import { test, expect } from '@playwright/test';
import { expectAccessible } from './helpers.js';

for (const [lang, dir] of [['en', 'ltr'], ['ar', 'rtl']]) {
    test(`sign-in screens are accessible in ${lang}`, async ({ page }) => {
        for (const path of ['/login', '/password/forgot']) {
            await page.goto(`${path}?lang=${lang}`);
            await expect(page.locator('html')).toHaveAttribute('dir', dir);
            await expectAccessible(page, `${lang} ${path}`);
        }
        // A failed sign-in shows errors that must be accessible too.
        await page.goto(`/login?lang=${lang}`);
        await page.locator('#email').fill('nobody@example.test');
        await page.locator('#password').fill('wrong password here');
        await page.locator('#password').press('Enter');
        await expect(page.locator('[role="alert"]').first()).toBeVisible();
        await expectAccessible(page, `${lang} /login with errors`);
    });
}
