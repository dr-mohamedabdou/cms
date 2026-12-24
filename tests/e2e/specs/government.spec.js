// The government module (ADR-042): the service finder without JavaScript
// (text, code, category with its subcategories, audience and channel), a
// service's page with its steps, documents, fees and structured data, the
// two-step "Was this page helpful?" question, the tenders list, in English
// and Arabic, at a phone's width, checked with axe-core. The services come
// from seed.php; the settings screen and the feedback report are in
// admin.spec.js's sweep.
import { test, expect } from '@playwright/test';
import { expectAccessible, reflowProblem } from './helpers.js';

test.describe.configure({ timeout: 120_000 });

/** Titles in the finder's results, in order. */
function titles(page) {
    return page.locator('.government-finder-entry > a.fw-semibold');
}

/** Presses Enter on a control, as a keyboard user submits the form. */
async function submit(page, control) {
    await control.focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
}

test('a visitor finds a service without JavaScript', async ({ browser }) => {
    const page = await (await browser.newContext({ javaScriptEnabled: false })).newPage();
    await page.goto('/services');
    await expect(titles(page)).toHaveText(['Apply for a building permit', 'Register a business', 'Renew an identity card']);
    await expect(page.getByRole('status').filter({ hasText: '3 services found.' })).toBeVisible();

    // A service code finds that service.
    const search = page.getByRole('search', { name: 'Find a service' });
    const text = search.getByLabel('Service name or code', { exact: true });
    await text.fill('civ-001');
    await submit(page, text);
    await expect(page).toHaveURL(/\/services\?q=civ-001/);
    await expect(titles(page)).toHaveText(['Renew an identity card']);

    // A category includes its subcategories; an audience and a channel narrow it.
    await submit(page, page.getByRole('link', { name: 'Clear the search' }));
    await search.getByLabel('Category', { exact: true }).selectOption({ label: 'Licences' });
    await submit(page, search.getByRole('button', { name: 'Search' }));
    await expect(titles(page)).toHaveText(['Apply for a building permit', 'Register a business']);
    await search.getByLabel('Where to apply', { exact: true }).selectOption({ label: 'Online' });
    await submit(page, search.getByRole('button', { name: 'Search' }));
    await expect(titles(page)).toHaveText(['Register a business']);
    await search.getByLabel('Where to apply', { exact: true }).selectOption({ index: 0 });
    await search.getByLabel('For', { exact: true }).selectOption({ label: 'Residents' });
    await submit(page, search.getByRole('button', { name: 'Search' }));
    await expect(titles(page)).toHaveText(['Apply for a building permit']);
});

test('a service page, its feedback question and the tenders, in English and Arabic', async ({ browser }) => {
    const page = await (await browser.newContext()).newPage();
    await page.goto('/services');
    await expectAccessible(page, 'service finder (en)');

    await page.goto('/service/renew-identity-card');
    const details = page.getByRole('region', { name: 'About this service' });
    await expect(details).toContainText('CIV-001');
    await expect(details).toContainText('3 working days');
    await expect(page.getByRole('heading', { name: 'Steps' })).toBeVisible();
    await expect(page.getByText('Only if the card was lost')).toBeVisible();
    await expect(page.getByRole('link', { name: /Apply online/ })).toHaveAttribute('href', 'https://services.example.gov/id');
    const structured = JSON.parse(await page.locator('script[type="application/ld+json"]').first().textContent());
    expect(structured['@graph'].some((node) => node['@type'] === 'GovernmentService' && node.identifier === 'CIV-001')).toBe(true);
    await expectAccessible(page, 'service (en)');

    // The question is two steps: a link-like GET first, then the answer with a reason.
    const feedback = page.getByRole('region', { name: 'Was this page helpful?' });
    await feedback.getByRole('button', { name: 'No' }).click();
    await expect(page).toHaveURL(/helpful=no/);
    await expect(feedback).toContainText('You chose: no, this page was not helpful.');
    await feedback.getByLabel('Information I need is missing').check();
    await expectAccessible(page, 'feedback reasons (en)');
    await feedback.getByRole('button', { name: 'Send my answer' }).click();
    await expect(page).toHaveURL(/\/service\/renew-identity-card#government-feedback/);
    await expect(feedback.getByRole('status')).toHaveText('Thank you for your answer.');

    await page.goto('/tenders-and-bids');
    const lists = page.locator('.government-tenders');
    await expect(lists.nth(0)).toContainText('Road maintenance');
    await expect(lists.nth(0)).not.toContainText('Cleaning of offices');
    await expect(lists.nth(1)).toContainText('Cleaning of offices');
    await expect(lists.nth(1)).toContainText('Awarded');
    await expectAccessible(page, 'tenders (en)');
    await page.goto('/tenders/road-maintenance');
    await expect(page.getByRole('region', { name: 'About this tender' })).toContainText('T-2026-014');

    await page.goto('/ar/' + encodeURIComponent('الخدمات'));
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(titles(page)).toHaveText(['تجديد بطاقة الهوية']);
    await expect(page.getByRole('search', { name: 'البحث عن خدمة' })).toBeVisible();
    await expectAccessible(page, 'service finder (ar)');
    await page.locator('.government-finder-entry > a.fw-semibold').click();
    await expect(page.locator('.government-service')).toContainText('CIV-001');
    await expectAccessible(page, 'service (ar)');
});

test('services and tenders fit a 320 pixel screen in both directions', async ({ browser }) => {
    const page = await (await browser.newContext({ viewport: { width: 320, height: 640 } })).newPage();
    for (const path of ['/services', '/ar/' + encodeURIComponent('الخدمات'), '/service/building-permit', '/service/renew-identity-card?helpful=no', '/tenders-and-bids']) {
        await page.goto(path);
        expect(await reflowProblem(page, path), path).toBeNull();
    }
    await expectAccessible(page, 'tenders at 320 px');
});
