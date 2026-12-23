// The document management module (ADR-040): the library's search form
// without JavaScript (text, reference, category, year and status), a
// document's page with its download, details and the document it replaced,
// the superseded document's notice, in English and Arabic, at a phone's
// width, checked with axe-core. The documents come from seed.php; the
// settings screen is in admin.spec.js's sweep.
import { test, expect } from '@playwright/test';
import { expectAccessible } from './helpers.js';

test.describe.configure({ timeout: 120_000 });

/** Titles in the document list, in order. */
function titles(page) {
    return page.locator('.documents-entry > a.fw-semibold');
}

/** Presses Enter on a control, as a keyboard user submits the form. */
async function submit(page, control) {
    await control.focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
}

test('a visitor searches the library without JavaScript', async ({ browser }) => {
    const page = await (await browser.newContext({ javaScriptEnabled: false })).newPage();
    await page.goto('/document-library');
    await expect(titles(page)).toHaveText(['Leave policy', 'Building permit form', 'Code of conduct', 'Leave policy (2022)']);
    await expect(page.getByRole('status').filter({ hasText: '4 documents' })).toBeVisible();
    await expect(page.locator('.documents-entry').first().getByRole('link', { name: /Download Leave policy/ })).toContainText('PDF');

    // A whole reference finds every document that carries it.
    const search = page.getByRole('search', { name: 'Search the documents' });
    const text = search.getByLabel('Title or reference', { exact: true });
    await text.fill('hr-pol-012');
    await submit(page, text);
    await expect(page).toHaveURL(/\/document-library\?q=hr-pol-012/);
    await expect(titles(page)).toHaveText(['Leave policy', 'Leave policy (2022)']);

    // Only the documents in force.
    await search.getByLabel('Status', { exact: true }).selectOption({ label: 'In force' });
    await submit(page, search.getByRole('button', { name: 'Search' }));
    await expect(titles(page)).toHaveText(['Leave policy']);

    // A category includes its subcategories; a year is typed in.
    await submit(page, page.getByRole('link', { name: 'Clear the search' }));
    await search.getByLabel('Category', { exact: true }).selectOption({ label: 'Policies' });
    await submit(page, search.getByRole('button', { name: 'Search' }));
    await expect(titles(page)).toHaveText(['Leave policy', 'Code of conduct', 'Leave policy (2022)']);
    const year = search.getByLabel('Year issued', { exact: true });
    await year.fill('2025');
    await submit(page, year);
    await expect(titles(page)).toHaveText(['Code of conduct']);
    await expect(year).toHaveValue('2025');
});

test('the library, a document and the one it replaced, in English and Arabic', async ({ page }) => {
    await page.goto('/document-library');
    await expectAccessible(page, 'document library (en)');

    await page.goto('/documents/leave-policy');
    const details = page.getByRole('region', { name: 'Document details' });
    await expect(details.getByRole('link', { name: /^Download/ })).toContainText('PDF');
    const download = await page.request.get(await details.getByRole('link', { name: /^Download/ }).getAttribute('href'));
    expect(download.status()).toBe(200);
    expect(download.headers()['content-type']).toMatch(/^application\/pdf/);
    await expect(details).toContainText('HR-POL-012');
    await expect(details).toContainText('In force');
    await expect(details.getByRole('link', { name: 'Leave policy (2022)' })).toBeVisible();
    const structured = JSON.parse(await page.locator('script[type="application/ld+json"]').first().textContent());
    expect(structured['@graph'].some((node) => node['@type'] === 'DigitalDocument' && node.identifier === 'HR-POL-012' && node.encodingFormat === 'application/pdf')).toBe(true);
    await expectAccessible(page, 'document (en)');

    await page.goto('/documents/leave-policy-2022');
    const notice = page.getByRole('note');
    await expect(notice).toContainText('This document has been superseded');
    await notice.getByRole('link', { name: 'Leave policy' }).click();
    await expect(page).toHaveURL(/\/documents\/leave-policy$/);

    await page.goto('/ar/' + encodeURIComponent('مكتبة-الوثائق'));
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(titles(page)).toHaveText(['سياسة الإجازات']);
    await expect(page.getByRole('search', { name: 'البحث في الوثائق' })).toBeVisible();
    await expectAccessible(page, 'document library (ar)');

    await page.goto('/ar/wathaiq/' + encodeURIComponent('سياسة-الاجازات'));
    await expect(page.locator('.documents-details')).toContainText('HR-POL-012');
    await expectAccessible(page, 'document (ar)');
});

test('the library fits a 320 pixel screen in both directions', async ({ browser }) => {
    const page = await (await browser.newContext({ viewport: { width: 320, height: 640 } })).newPage();
    for (const path of ['/document-library', '/ar/' + encodeURIComponent('مكتبة-الوثائق'), '/documents/leave-policy']) {
        await page.goto(path);
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        expect(overflow, path).toBeLessThanOrEqual(0);
    }
    await expectAccessible(page, 'document page at 320 px');
});
