// The staff directory module (ADR-039): the people block's search form and
// letter index without JavaScript, the organization chart, a profile with
// its contact card, and a department's page, in English and Arabic, at a
// phone's width, checked with axe-core. The departments and people come
// from seed.php; the settings screen is in admin.spec.js's sweep.
import { test, expect } from '@playwright/test';
import { expectAccessible } from './helpers.js';

test.describe.configure({ timeout: 120_000 });

/** Names in the people list, in order. */
function names(page) {
    return page.locator('.directory-person a.fw-semibold');
}

test('a visitor searches the directory and browses by letter without JavaScript', async ({ browser }) => {
    const page = await (await browser.newContext({ javaScriptEnabled: false })).newPage();
    await page.goto('/our-staff');
    await expect(names(page)).toHaveText(['Omar Fathy', 'Huda Mansour', 'Adel Nasr', 'Lina Saeed']);
    await expect(page.getByRole('status').filter({ hasText: '4 people' })).toBeVisible();

    // The form is a plain GET form: type a name and press Enter.
    const name = page.getByLabel('Name', { exact: true });
    await name.fill('lina');
    await name.focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
    await expect(page).toHaveURL(/\/our-staff\?q=lina/);
    await expect(names(page)).toHaveText(['Lina Saeed']);
    await expect(name).toHaveValue('lina');

    // A department includes its sections; choose it and search again.
    await page.getByRole('link', { name: 'Clear' }).focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
    await page.getByLabel('Department', { exact: true }).selectOption({ label: '— Public works' });
    await page.getByRole('search', { name: 'Search the directory' }).getByRole('button', { name: 'Search' }).focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
    await expect(names(page)).toHaveText(['Omar Fathy', 'Adel Nasr']);

    // The letter index keeps the department and marks the current letter.
    const letters = page.getByRole('navigation', { name: 'Names by first letter' });
    await letters.getByRole('link', { name: 'N', exact: true }).focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
    await expect(names(page)).toHaveText(['Adel Nasr']);
    await expect(letters.getByRole('link', { name: 'N', exact: true })).toHaveAttribute('aria-current', 'true');

    // The Arabic letter alef includes names that begin with hamza on alef.
    await page.goto('/ar/' + encodeURIComponent('فريق-العمل') + '?letter=' + encodeURIComponent('ا'));
    await expect(names(page)).toHaveText(['عادل نصر']);
});

test('the organization chart, the directory page and a profile, in English and Arabic', async ({ page }) => {
    await page.goto('/our-staff');
    const chart = page.getByRole('navigation', { name: 'Organization chart' });
    await expect(chart.locator('.directory-chart-box > a')).toHaveText(['City administration', 'Public works', 'Libraries']);
    await expect(chart).toContainText('Huda Mansour, City manager');
    await expectAccessible(page, 'directory page (en)');

    await page.goto('/ar/' + encodeURIComponent('فريق-العمل'));
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.getByRole('navigation', { name: 'الهيكل التنظيمي' }).locator('.directory-chart-box > a')).toHaveText(['الإدارة العامة', 'الأشغال العامة', 'المكتبات']);
    await expect(names(page)).toHaveCount(4);
    await expectAccessible(page, 'directory page (ar)');

    await page.goto('/people/huda-mansour');
    const profile = page.locator('.directory-profile');
    await expect(profile.getByText('City manager')).toBeVisible();
    await expect(profile.getByRole('link', { name: 'huda.mansour@example.test' })).toHaveAttribute('href', 'mailto:huda.mansour@example.test');
    await expect(profile.getByRole('link', { name: '+966 11 555 0101' })).toHaveAttribute('href', 'tel:+966115550101');
    const card = profile.getByRole('link', { name: 'Download contact card' });
    const response = await page.request.get(await card.getAttribute('href'));
    expect(response.status()).toBe(200);
    expect(response.headers()['content-type']).toMatch(/^text\/vcard/);
    expect(await response.text()).toContain('FN:Huda Mansour');
    const structured = JSON.parse(await page.locator('script[type="application/ld+json"]').first().textContent());
    expect(structured['@graph'].some((node) => node['@type'] === 'Person' && node.jobTitle === 'City manager')).toBe(true);
    await expectAccessible(page, 'profile (en)');

    await page.goto('/units/city-administration/public-works');
    await expect(page.locator('.directory-unit')).toContainText('Omar Fathy');
    await expectAccessible(page, 'department (en)');

    await page.goto('/ar/afrad/' + encodeURIComponent('عمر-فتحي'));
    await expect(page.locator('.directory-profile')).toContainText('مدير الأشغال العامة');
    await expectAccessible(page, 'profile (ar)');
});

test('the directory fits a 320 pixel screen in both directions', async ({ browser }) => {
    const page = await (await browser.newContext({ viewport: { width: 320, height: 640 } })).newPage();
    for (const path of ['/our-staff', '/ar/' + encodeURIComponent('فريق-العمل'), '/people/huda-mansour']) {
        await page.goto(path);
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        expect(overflow, path).toBeLessThanOrEqual(0);
    }
    await expectAccessible(page, 'directory page at 320 px');
});
