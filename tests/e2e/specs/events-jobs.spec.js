// The events and jobs modules (ADR-038): an event written and published
// without JavaScript, the dates guard, the archives and their views, an
// event's and a vacancy's page, the blocks, the calendar file and the
// settings screen, in English and Arabic, checked with axe-core. The other
// events and vacancies come from seed.php.
import { test, expect } from '@playwright/test';
import { expectAccessible, signInWithKeyboard } from './helpers.js';

/** Playwright's click waits for animation frames, which a page without script does not run: press buttons instead. */
async function press(page, button) {
    await button.focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
}

/** A local date and time a number of days from today, as a datetime-local field takes it. */
function local(days, time) {
    const date = new Date(Date.now() + days * 86_400_000);
    const pad = (n) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${time}`;
}

test.describe.configure({ timeout: 120_000 });

test('an administrator publishes an event and changes the settings without JavaScript, and the guard refuses backwards dates', async ({ browser }) => {
    const page = await (await browser.newContext({ javaScriptEnabled: false })).newPage();
    await signInWithKeyboard(page, 'admin@example.test', '/admin/content/event/new?language=en');
    await page.locator('#f-title').fill('Budget hearing');
    await page.locator('#f-slug').fill('budget-hearing');
    await page.getByLabel('Starts').fill(local(9, '10:00'));
    await page.getByLabel('Ends').fill(local(8, '12:00'));
    await page.getByLabel('Venue').fill('Council chamber');
    await press(page, page.locator('button.btn-primary[name="op"][value="save"]'));
    await press(page, page.locator('button[name="op"][value="save-transition:publish"]'));
    await expect(page.getByText('The event ends before it starts.')).toBeVisible();

    await page.getByLabel('Ends').fill(local(9, '12:00'));
    await press(page, page.locator('button[name="op"][value="save-transition:publish"]'));
    await expect(page.getByRole('status').filter({ hasText: '“Budget hearing” is published.' })).toBeVisible();

    const visitor = await (await browser.newContext({ javaScriptEnabled: false })).newPage();
    await visitor.goto('/events');
    const card = visitor.locator('article.card').filter({ hasText: 'Budget hearing' });
    await expect(card.locator('time')).toHaveAttribute('datetime', new RegExp(`^${local(9, '10:00')}:00\\+03:00$`));
    await expect(card).toContainText('Council chamber');

    // The settings screen, by keyboard, in the same session (the suite stays under the sign-in limit).
    await page.goto('/admin/ext/events');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Events settings');
    // axe needs JavaScript: admin.spec.js checks this screen in its sweep.
    const feed = page.getByLabel('Events in the calendar feed');
    await feed.fill('99');
    await feed.focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
    await expect(page.getByRole('alert')).toContainText('Enter a whole number from 1 to 50.');
    await expect(feed).toHaveAttribute('aria-invalid', 'true');
    await feed.fill('50');
    await feed.focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
    await expect(page.getByText('The settings were saved.')).toBeVisible();
});

test('the events archive, an event page and the calendar file', async ({ page }) => {
    await page.goto('/events');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Events');
    const views = page.getByRole('navigation', { name: 'Show' });
    await expect(views.getByRole('link', { name: 'Upcoming' })).toHaveAttribute('aria-current', 'page');
    const titles = page.locator('.card-title a');
    await expect(titles.filter({ hasText: 'Library late opening' })).toBeVisible();
    await expect(titles.filter({ hasText: 'Winter concert' })).toHaveCount(0);
    await expectAccessible(page, 'events archive (en)');

    await views.getByRole('link', { name: 'Past' }).click();
    await expect(page).toHaveURL(/\/events\?view=past$/);
    await expect(titles.filter({ hasText: 'Winter concert' })).toBeVisible();
    await expect(titles.filter({ hasText: 'Library late opening' })).toHaveCount(0);

    await page.goto('/events/library-late-opening');
    const details = page.getByRole('region', { name: 'Event details' });
    await expect(details).toContainText('Central library');
    await expect(details.locator('time')).toHaveAttribute('datetime', /T18:00:00\+03:00$/);
    await expect(details.getByRole('link', { name: 'Register' })).toHaveAttribute('href', 'https://tickets.example.test/library');
    const jsonLd = await page.locator('script[type="application/ld+json"]').textContent();
    expect(JSON.parse(jsonLd)['@graph'].some((node) => node['@type'] === 'Event' && node.name === 'Library late opening')).toBe(true);
    await expectAccessible(page, 'event page (en)');

    const calendar = details.getByRole('link', { name: 'Add to calendar' });
    const response = await page.request.get(await calendar.getAttribute('href'));
    expect(response.headers()['content-type']).toMatch(/^text\/calendar/);
    expect(await response.text()).toContain('SUMMARY:Library late opening');
});

test('Arabic event and vacancy pages are right to left and translated', async ({ page }) => {
    await page.goto('/ar/faaliyat');
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.getByRole('navigation', { name: 'عرض' }).getByRole('link', { name: 'القادمة' })).toHaveAttribute('aria-current', 'page');
    await page.getByRole('link', { name: 'أمسية المكتبة' }).click();
    await expect(page.getByRole('region', { name: 'تفاصيل الفعالية' })).toContainText('المكتبة المركزية');
    await expectAccessible(page, 'event page (ar)');

    await page.goto('/ar/wazaif');
    await page.getByRole('link', { name: 'موظف سجلات' }).click();
    const details = page.getByRole('region', { name: 'عن هذه الوظيفة' });
    await expect(details).toContainText('دوام كامل');
    await expect(details.getByRole('link', { name: 'قدّم الآن' })).toBeVisible();
    await expectAccessible(page, 'vacancy page (ar)');
});

test('the jobs archive shows open vacancies, and a closed one says so', async ({ page }) => {
    await page.goto('/jobs');
    const titles = page.locator('.card-title a');
    await expect(titles).toHaveText(['Records officer', 'Summer intern']);
    await expect(page.locator('article.card').filter({ hasText: 'Records officer' })).toContainText('Full time');
    await expectAccessible(page, 'jobs archive (en)');

    await page.goto('/jobs?view=closed');
    await expect(titles).toHaveText(['Driver']);
    await titles.first().click();
    await expect(page.getByText('This vacancy is closed. Thank you for your interest.')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Apply online' })).toHaveCount(0);
    const jsonLd = await page.locator('script[type="application/ld+json"]').textContent();
    expect(JSON.parse(jsonLd)['@graph'].some((node) => node['@type'] === 'JobPosting')).toBe(false);
    await expectAccessible(page, 'closed vacancy (en)');
});

test('the upcoming events and open vacancies blocks on a page', async ({ page }) => {
    await page.goto('/whats-on');
    const events = page.getByRole('list', { name: 'Upcoming events' });
    await expect(events.getByRole('link', { name: 'Library late opening' })).toBeVisible();
    await expect(events.getByRole('link', { name: 'Winter concert' })).toHaveCount(0);
    const jobs = page.getByRole('list', { name: 'Open vacancies' });
    await expect(jobs.getByRole('link')).toHaveText(['Records officer', 'Summer intern']);
    await expectAccessible(page, 'blocks page (en)');
});
