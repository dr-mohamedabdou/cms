// The advanced SEO module (ADR-041): the SEO audit report in English and
// Arabic, a canonical address added and removed with the keyboard, a
// refused and an accepted redirect import, and a page of questions with
// its FAQPage structured data, in both directions and at a phone's width,
// checked with axe-core. The pages come from seed.php; the settings screen
// is in admin.spec.js's sweep.
import { test, expect } from '@playwright/test';
import { expectAccessible, signInWithKeyboard, tabTo } from './helpers.js';

test.describe.configure({ timeout: 120_000 });

const QUESTIONS_AR = '/ar/' + encodeURIComponent('الأسئلة-الشائعة');

/** Moves to a control with the keyboard and presses Enter. */
async function press(page, control) {
    await tabTo(page, control);
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
}

test('an administrator reads the audit and maps a canonical address', async ({ page }) => {
    page.on('dialog', (dialog) => dialog.accept());
    await signInWithKeyboard(page, 'admin@example.test', '/admin/reports/advanced_seo-seo_audit');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('SEO audit');
    const problems = page.getByRole('table', { name: 'Problems' });
    const sample = problems.getByRole('row').filter({ hasText: '/seo-sample' });
    await expect(sample.filter({ hasText: 'Title shorter than 10 characters' })).toHaveCount(1);
    await expect(sample.filter({ hasText: 'Link to an address that does not exist' })).toContainText('/retired-guide');
    await expectAccessible(page, 'SEO audit (en)');

    await page.goto('/admin/ext/advanced-seo/canonicals');
    await page.getByLabel('Page', { exact: true }).focus();
    await page.keyboard.type('/no-such-page');
    await page.keyboard.press('Tab');
    await page.keyboard.type('/questions');
    await page.keyboard.press('Enter');
    await expect(page.getByLabel('Page', { exact: true })).toHaveAttribute('aria-invalid', 'true');
    await expectAccessible(page, 'canonical addresses with errors');

    await page.getByLabel('Page', { exact: true }).fill('/seo-sample');
    await page.getByLabel('Page', { exact: true }).focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').or(page.getByRole('alert')).filter({ hasText: 'The canonical address was added.' })).toBeVisible();
    await expect(page.getByRole('row').filter({ hasText: '/seo-sample' })).toContainText('Applied');
    await expectAccessible(page, 'canonical addresses');

    const visitor = await page.context().browser().newPage();
    await visitor.goto('/seo-sample');
    await expect(visitor.locator('link[rel="canonical"]')).toHaveAttribute('href', /\/questions$/);
    await visitor.close();

    await press(page, page.getByRole('row').filter({ hasText: '/seo-sample' }).getByRole('button', { name: 'Remove' }));
    await expect(page.getByText('No page has another canonical address.')).toBeVisible();
});

test('an administrator imports redirects, all or none', async ({ page }) => {
    await signInWithKeyboard(page, 'admin@example.test', '/admin/ext/advanced-seo/redirects');
    const upload = async (csv) => {
        await page.getByLabel('CSV file').setInputFiles({ name: 'redirects.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) });
        await press(page, page.getByRole('button', { name: 'Import' }));
    };

    // The file is read first: a bad status is refused before any redirect is checked.
    await upload('source,target,status\n/e2e-moved,/contact,301\n/e2e-gone,,200\n');
    const refused = page.getByRole('alert');
    await expect(refused).toContainText('Nothing was imported');
    await expect(refused).toContainText('Line 3: Choose a redirect type.');
    // Then every row as the redirects manager checks it: a source that already has a redirect.
    await upload('source,target,status\n/e2e-moved,/contact,301\n/old-about,/contact,301\n');
    await expect(refused).toContainText('Line 3:');
    await expect(refused).not.toContainText('Line 2:');
    await expectAccessible(page, 'redirect import with errors');
    expect((await page.request.get('/e2e-moved', { maxRedirects: 0 })).status()).toBe(404);

    await upload('source,target,status\n/e2e-moved,/contact,301\n/e2e-gone,,410\n');
    await expect(page.getByText('The redirects were imported.')).toBeVisible();
    await expectAccessible(page, 'redirect import');
    const moved = await page.request.get('/e2e-moved', { maxRedirects: 0 });
    expect(moved.status()).toBe(301);
    expect(moved.headers().location).toMatch(/\/contact$/);
    expect((await page.request.get('/e2e-gone', { maxRedirects: 0 })).status()).toBe(410);
    const exported = await page.request.get('/admin/ext/advanced-seo/redirects/export');
    expect(await exported.text()).toContain('/e2e-gone,,410');
});

test('an Arabic-speaking editor reads the audit', async ({ page }) => {
    await signInWithKeyboard(page, 'editor@example.test', '/admin/reports/advanced_seo-seo_audit');
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('تدقيق تحسين محركات البحث');
    await expect(page.getByRole('table', { name: 'المشكلات' })).toContainText('العنوان أقصر من 10 أحرف');
    await expectAccessible(page, 'SEO audit (ar)');
});

test('questions are described as an FAQ page, in English and Arabic, at 320 pixels', async ({ browser }) => {
    const page = await (await browser.newContext({ viewport: { width: 320, height: 640 } })).newPage();
    await page.goto('/questions');
    await expect(page.getByRole('heading', { level: 3, name: 'How long does a permit take?' })).toBeVisible();
    await expect(page.getByRole('main')).toContainText('Usually ten working days.');
    const graph = JSON.parse(await page.locator('script[type="application/ld+json"]').first().textContent())['@graph'];
    const faq = graph.find((node) => node['@type'] === 'FAQPage');
    expect(faq.mainEntity.map((question) => question.name)).toEqual(['How long does a permit take?', 'Can I apply online?']);
    await expectAccessible(page, 'questions (en, 320 px)');

    await page.goto(QUESTIONS_AR);
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.getByRole('heading', { level: 3, name: 'كم يستغرق إصدار التصريح؟' })).toBeVisible();
    for (const path of ['/questions', QUESTIONS_AR]) {
        await page.goto(path);
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        expect(overflow, path).toBeLessThanOrEqual(0);
    }
    await expectAccessible(page, 'questions (ar, 320 px)');
});
