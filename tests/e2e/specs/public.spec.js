import { readFileSync } from 'node:fs';
import { test, expect } from '@playwright/test';
import { expectAccessible } from './helpers.js';

/** The invitation and reset links seed.php issued (they normally arrive by e-mail). */
const tokens = () => JSON.parse(readFileSync(new URL('../.tokens.json', import.meta.url), 'utf8'));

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

for (const [lang, dir] of [['en', 'ltr'], ['ar', 'rtl']]) {
    test(`the invitation and password-reset pages are accessible in ${lang}`, async ({ page }) => {
        const { invite, reset } = tokens();
        for (const [path, label] of [[invite, '/invite/{token}'], [reset, '/password/reset/{token}']]) {
            await page.goto(`${path}?lang=${lang}`);
            await expect(page.locator('html')).toHaveAttribute('dir', dir);
            await expect(page.locator('h1')).toHaveCount(1);
            await expect(page.locator('input[type="password"]').first()).toBeVisible();
            await expectAccessible(page, `${lang} ${label}`);
        }
        // A password that is too short shows errors that must be accessible too.
        await page.goto(`${reset}?lang=${lang}`);
        const fields = page.locator('input[type="password"]');
        for (let i = 0; i < await fields.count(); i++) {
            await fields.nth(i).fill('short');
        }
        await fields.first().press('Enter');
        await expect(page.locator('[aria-invalid="true"]').first()).toBeVisible();
        await expectAccessible(page, `${lang} /password/reset/{token} with errors`);
    });
}
