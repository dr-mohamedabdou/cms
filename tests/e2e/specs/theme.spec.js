import { test, expect } from '@playwright/test';
import { expectAccessible, reflowProblem, seriousViolations, tabTo } from './helpers.js';

/*
 * The default theme (ADR-027, Phase 8 exit criteria): every public page type
 * passes axe-core (WCAG 2.2 A and AA) in English and Arabic, the header menu
 * and the skip link work with the keyboard, and screenshots of the main page
 * types are compared with the stored baselines in both directions. The
 * content comes from server/seed.php.
 */

const PAGES = {
    en: {
        dir: 'ltr',
        paths: ['/', '/about', '/contact', '/news', '/news/opening-hours', '/search?q=hours', '/search?q=zzzz', '/staff', '/no-such-page'],
    },
    ar: {
        dir: 'rtl',
        paths: ['/ar', '/ar/من-نحن', '/ar/akhbar', '/ar/search?q=العمل', '/ar/no-such-page'],
    },
};

// Pages whose look is compared with a stored screenshot.
const SNAPSHOTS = {
    en: { home: '/', page: '/about', archive: '/news', 'not-found': '/no-such-page', password: '/staff' },
    ar: { home: '/ar', page: '/ar/من-نحن', 'not-found': '/ar/no-such-page' },
};

// The copyright year changes every January, so it is masked.
const SHOT_OPTIONS = (page) => ({ fullPage: true, animations: 'disabled', caret: 'hide', maxDiffPixelRatio: 0.01, mask: [page.locator('.site-footer p.small')] });

for (const [lang, { dir, paths }] of Object.entries(PAGES)) {
    test(`every public page type is accessible in ${lang}`, async ({ page }) => {
        const problems = [];
        for (const path of paths) {
            const response = await page.goto(path);
            expect(response?.status(), path).toBe(path.includes('no-such-page') ? 404 : 200);
            await expect(page.locator('html')).toHaveAttribute('lang', lang);
            await expect(page.locator('html')).toHaveAttribute('dir', dir);
            await expect(page.locator('h1')).toHaveCount(1);
            await expect(page.locator('main#main')).toHaveCount(1);
            problems.push(...(await seriousViolations(page, `${lang} ${path}`)));
        }
        expect(problems, problems.join('\n')).toEqual([]);
    });

    test(`every public page type reflows at 320 px in ${lang}`, async ({ page }) => {
        await page.setViewportSize({ width: 320, height: 640 });
        const problems = [];
        for (const path of paths) {
            await page.goto(path);
            await page.evaluate(() => document.fonts.ready);
            const problem = await reflowProblem(page, `${lang} ${path}`);
            if (problem !== null) {
                problems.push(problem);
            }
        }
        expect(problems, problems.join('\n')).toEqual([]);
    });

    test(`the theme looks as approved in ${lang}`, async ({ page }) => {
        await page.setViewportSize({ width: 1280, height: 800 });
        for (const [name, path] of Object.entries(SNAPSHOTS[lang])) {
            await page.goto(path);
            await page.evaluate(() => document.fonts.ready);
            await expect(page).toHaveScreenshot(`${lang}-${name}.png`, SHOT_OPTIONS(page));
        }
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto(SNAPSHOTS[lang].page);
        await page.evaluate(() => document.fonts.ready);
        await expect(page).toHaveScreenshot(`${lang}-page-mobile.png`, SHOT_OPTIONS(page));
    });
}

test('the skip link is the first stop and moves focus to the main content', async ({ page }) => {
    await page.goto('/about');
    await page.keyboard.press('Tab');
    const skip = page.getByRole('link', { name: 'Skip to main content' });
    await expect(skip).toBeFocused();
    await expect(skip).toBeVisible();
    await page.keyboard.press('Enter');
    await expect(page.locator('#main')).toBeFocused();
});

test('a submenu opens and closes from the keyboard', async ({ page }) => {
    await page.goto('/');
    const toggle = page.getByRole('button', { name: 'Show the submenu of About us' });
    const submenu = page.locator('.menu-level-2').first();
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(submenu).toBeHidden();
    await tabTo(page, toggle);
    await page.keyboard.press('Enter');
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(submenu).toBeVisible();
    await expectAccessible(page, 'en submenu open');
    await page.keyboard.press('Tab');
    await expect(submenu.getByRole('link', { name: 'Contact' })).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect(toggle).toBeFocused();
    await expect(submenu).toBeHidden();
});

test('without script every submenu link is reachable', async ({ browser }) => {
    const context = await browser.newContext({ javaScriptEnabled: false });
    const page = await context.newPage();
    await page.goto('/');
    await expect(page.locator('.menu-level-2').getByRole('link', { name: 'Contact' })).toBeVisible();
    await context.close();
});

test('the language switcher leads to the translation', async ({ page }) => {
    await page.goto('/about');
    await tabTo(page, page.getByRole('link', { name: 'العربية' }));
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/ar\/%D9%85%D9%86-%D9%86%D8%AD%D9%86$/);
    await expect(page.locator('h1')).toHaveText('من نحن');
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
});

test('searching and unlocking a protected page work with the keyboard', async ({ page }) => {
    await page.goto('/');
    const search = page.getByRole('searchbox').first();
    await tabTo(page, search);
    await page.keyboard.type('opening');
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/search\?q=opening/);
    await expect(page.getByRole('link', { name: 'New opening hours' })).toBeVisible();
    await expectAccessible(page, 'en search results');

    await page.goto('/staff');
    const password = page.getByLabel('Password');
    await tabTo(page, password);
    await page.keyboard.type('wrong guess');
    await page.keyboard.press('Enter');
    // The page reloads with focus on the field, which describes the error.
    await expect(password).toBeFocused();
    await expect(password).toHaveAttribute('aria-invalid', 'true');
    await expect(password).toHaveAccessibleDescription('The password is not correct.');
    await expectAccessible(page, 'en wrong password');
    await page.getByLabel('Password').fill('harbour lights');
    await page.getByLabel('Password').press('Enter');
    await expect(page.locator('main')).toContainText('Internal notices.');
});
