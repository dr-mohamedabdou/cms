// The forms module (ADR-033): the builder without JavaScript and by keyboard,
// the block on a page, the public form with and without errors, and the
// submissions screens, in English and Arabic, checked with axe-core.
import { test, expect } from '@playwright/test';
import { expectAccessible, signInWithKeyboard, tabTo } from './helpers.js';

const TYPES = ['text', 'email', 'tel', 'url', 'number', 'date', 'textarea', 'select', 'radio', 'checkboxes', 'consent', 'paragraph'];

/** Playwright's click waits for animation frames, which a page without script does not run: press buttons instead. */
async function press(page, button) {
    await button.focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
}

/** The form refuses submissions sent sooner than three seconds after it was shown. */
const human = (page) => page.waitForTimeout(3200);

/** check() also waits for animation frames: tick a box with the space bar. */
async function tick(locator) {
    await locator.focus();
    await locator.press('Space');
    await expect(locator).toBeChecked();
}

test.describe.configure({ timeout: 120_000 });

test('an administrator builds a form with every field type without JavaScript, and a visitor sends it', async ({ browser }) => {
    const context = await browser.newContext({ javaScriptEnabled: false });
    const page = await context.newPage();
    await signInWithKeyboard(page, 'admin@example.test', '/admin/ext/forms/new');
    await expect(page).toHaveURL(/\/admin\/ext\/forms\/new$/);
    await page.locator('#title').focus();
    await page.keyboard.type('Service request');
    await page.keyboard.press('Enter');
    await expect(page.getByText('The form was created. Add its fields.')).toBeVisible();
    const builder = page.url();

    for (const [i, type] of TYPES.entries()) {
        await page.locator('#add_type').selectOption(type);
        await press(page, page.getByRole('button', { name: 'Add field', exact: true }));
        await expect(page.getByRole('status')).toHaveText('A field was added at the end. Save to keep it.');
        await expect(page.locator(`#f-${i}-key`)).toBeFocused();
        if (type === 'paragraph') {
            await page.locator(`#f-${i}-text`).fill('We reply within two working days.');
        } else {
            await page.locator(`#f-${i}-label`).fill(`Field ${type}`);
        }
        if (['select', 'radio', 'checkboxes'].includes(type)) {
            await page.locator(`#f-${i}-options`).fill('First\nSecond');
        }
    }
    await page.locator('#f-0-key').fill('name');
    await tick(page.locator('#f-0-required'));
    await tick(page.locator('#f-10-required'));
    await page.locator('#f-0-autocomplete').selectOption('name');
    await page.locator('#f-1-key').fill('email');
    // Move the paragraph to the top, by keyboard.
    for (let i = 11; i > 0; i--) {
        await press(page, page.locator(`button[name="op"][value="up:${i}"]`));
        await expect(page.getByRole('status')).toHaveText('The field was moved. Save to keep the new order.');
    }
    await expect(page.locator('#f-0-text')).toHaveValue('We reply within two working days.');
    await press(page, page.getByRole('button', { name: 'Save form' }).first());
    await expect(page.getByText('The form was saved.')).toBeVisible();
    expect(page.url()).toBe(builder);

    // Placed on a page with the Form block, still without JavaScript.
    await page.goto('/admin/content/page/new?language=en');
    await page.locator('#f-title').fill('Service request');
    await page.locator('#f-slug').fill('service-request');
    await page.locator('#add-type-root').selectOption('forms/form');
    await press(page, page.locator('button[name="op"][value="add:root"]'));
    await page.locator('#f-blocks-0-attrs-form').selectOption({ label: 'Service request (en)' });
    await press(page, page.locator('button.btn-primary[name="op"][value="save"]'));
    await press(page, page.locator('button[name="op"][value="save-transition:publish"]'));
    await expect(page.getByRole('status').filter({ hasText: 'is published' })).toBeVisible();

    // A visitor without JavaScript: the browser's own checks are off (novalidate), the server's apply.
    const visitor = await (await browser.newContext({ javaScriptEnabled: false })).newPage();
    await visitor.goto('/service-request');
    const form = visitor.getByRole('form', { name: 'Service request' });
    await expect(form).toBeVisible();
    await human(visitor);
    await press(visitor, form.getByRole('button', { name: 'Send' }));
    await expect(visitor).toHaveURL(/#form-[0-9a-f]{8}-errors$/);
    await expect(visitor.getByText('There are 2 problems with what you entered:')).toBeVisible();
    await expect(visitor.getByLabel(/^Field text( \(|$)/)).toHaveAttribute('aria-invalid', 'true');
    await expect(visitor.getByLabel(/Field consent/)).toHaveAttribute('aria-invalid', 'true');

    await visitor.getByLabel(/^Field text( \(|$)/).fill('Hala');
    await visitor.getByLabel(/Field email/).fill('hala@example.com');
    await visitor.getByLabel(/Field tel/).fill('+966 50 123 4567');
    await visitor.getByLabel(/Field number/).fill('٣');
    await visitor.getByLabel(/Field date/).fill('2026-12-30');
    await visitor.getByLabel(/Field select/).selectOption('Second');
    await tick(visitor.getByRole('radio', { name: 'First' }));
    await tick(visitor.getByRole('checkbox', { name: 'Second' }));
    await tick(visitor.getByLabel(/Field consent/));
    await human(visitor);
    await press(visitor, form.getByRole('button', { name: 'Send' }));
    await expect(visitor).toHaveURL(/#form-[0-9a-f]{8}-status$/);
    await expect(visitor.getByRole('status')).toHaveText('Thank you. Your message was sent.');
    await visitor.context().close();

    // The submission is listed, read, exported and deleted.
    await page.goto(builder + '/submissions');
    await expect(page.getByRole('status').filter({ hasText: '1 submission' })).toBeVisible();
    await press(page, page.getByRole('table').getByRole('link').first());
    await expect(page.getByText('+966 50 123 4567')).toBeVisible();
    await expect(page.locator('dd').filter({ hasText: /^3$/ })).toHaveCount(1);
    await expect(page.locator('dd').filter({ hasText: /^Hala$/ })).toHaveCount(1);
    await press(page, page.getByRole('button', { name: 'Delete submission' }));
    await expect(page.getByText('The submission was deleted.')).toBeVisible();
    await expect(page.getByRole('status').filter({ hasText: 'No submissions' })).toBeVisible();
    await context.close();
});

test('the builder, the public form and the submissions are accessible in English', async ({ page }) => {
    await signInWithKeyboard(page, 'admin@example.test', '/admin/ext/forms');
    await expect(page).toHaveURL(/\/admin\/ext\/forms$/);
    await expect(page.locator('h1')).toBeVisible();
    await expectAccessible(page, 'en forms list');
    await tabTo(page, page.getByRole('link', { name: 'New form' }));
    await page.keyboard.press('Enter');
    await expectAccessible(page, 'en new form');
    await tabTo(page, page.locator('#title'));
    await page.keyboard.type('Feedback');
    await page.keyboard.press('Enter');
    await expect(page.locator('#f-0-key')).toHaveCount(0);
    for (const type of ['text', 'textarea', 'radio', 'consent']) {
        await page.locator('#add_type').selectOption(type);
        await tabTo(page, page.getByRole('button', { name: 'Add field', exact: true }));
        await page.keyboard.press('Enter');
    }
    // Saving with empty labels: the error summary takes focus and links to each field.
    await page.locator('#s-recipients').fill('not an address');
    await tabTo(page, page.getByRole('button', { name: 'Save form' }).first());
    await page.keyboard.press('Enter');
    await expect(page.locator('#error-summary')).toBeFocused();
    await expectAccessible(page, 'en builder with errors');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Enter');
    await expect(page.locator('#f-0-label')).toBeFocused();
    await page.keyboard.type('Your name');
    await tick(page.locator('#f-0-required'));
    await tick(page.locator('#f-2-required'));
    await tick(page.locator('#f-3-required'));
    await page.locator('#f-1-label').fill('Comments');
    await page.locator('#f-2-label').fill('Rating');
    await page.locator('#f-2-options').fill('Good\nPoor');
    await page.locator('#f-3-label').fill('I agree to be contacted');
    await page.locator('#s-recipients').fill('');
    await tabTo(page, page.getByRole('button', { name: 'Save form' }).first());
    await page.keyboard.press('Enter');
    await expect(page.getByText('The form was saved.')).toBeVisible();
    await expectAccessible(page, 'en builder');
    const builder = page.url();
    const uuid = builder.split('/').pop();

    await page.goto('/admin/content/page/new?language=en');
    await page.locator('#f-title').fill('Feedback');
    await page.locator('#f-slug').fill('feedback');
    await page.locator('#add-type-root').selectOption('forms/form');
    await tabTo(page, page.getByRole('button', { name: 'Add block', exact: true }));
    await page.keyboard.press('Enter');
    await page.locator('#f-blocks-0-attrs-form').selectOption(uuid);
    await tabTo(page, page.getByRole('button', { name: 'Save draft' }).last());
    await page.keyboard.press('Enter');
    await tabTo(page, page.getByRole('button', { name: 'Save and publish' }));
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: 'is published' })).toBeVisible();

    const visitor = await (await page.context().browser().newContext()).newPage();
    await visitor.goto('/feedback');
    await expectAccessible(visitor, 'en public form', 'main');
    await human(visitor);
    await tabTo(visitor, visitor.getByRole('button', { name: 'Send' }));
    await visitor.keyboard.press('Enter');
    await expect(visitor.getByText('There are 3 problems with what you entered:')).toBeVisible();
    await expectAccessible(visitor, 'en public form with errors', 'main');
    await visitor.getByLabel(/Your name/).fill('Sam');
    await tick(visitor.getByRole('radio', { name: 'Good' }));
    await tick(visitor.getByLabel(/I agree to be contacted/));
    await human(visitor);
    await tabTo(visitor, visitor.getByRole('button', { name: 'Send' }));
    await visitor.keyboard.press('Enter');
    await expect(visitor.getByRole('status')).toHaveText('Thank you. Your message was sent.');
    await expectAccessible(visitor, 'en public form sent', 'main');
    await visitor.context().close();

    await page.goto(builder + '/submissions');
    await expectAccessible(page, 'en submissions');
    const download = page.waitForEvent('download');
    await page.getByRole('link', { name: 'Export CSV' }).click();
    expect((await download).suggestedFilename()).toMatch(/^form-[0-9a-f]{8}-\d{4}-\d{2}-\d{2}\.csv$/);
    await page.getByRole('table').getByRole('link').first().click();
    await expect(page.locator('dd').filter({ hasText: 'Sam' })).toHaveCount(1);
    await expectAccessible(page, 'en submission');
});

test('an Arabic editor builds a right-to-left form and cannot read submissions', async ({ page }) => {
    await signInWithKeyboard(page, 'editor@example.test', '/admin/ext/forms/new');
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await tabTo(page, page.locator('#title'));
    await page.keyboard.type('اتصل بنا');
    await page.locator('#language').selectOption('ar');
    await tabTo(page, page.getByRole('button', { name: 'إنشاء النموذج' }));
    await page.keyboard.press('Enter');
    await expect(page.getByText('أُنشئ النموذج. أضف حقوله.')).toBeVisible();
    for (const type of ['text', 'email', 'textarea']) {
        await page.locator('#add_type').selectOption(type);
        await tabTo(page, page.getByRole('button', { name: 'إضافة حقل', exact: true }));
        await page.keyboard.press('Enter');
    }
    await page.locator('#f-0-label').fill('الاسم');
    await tick(page.locator('#f-0-required'));
    await page.locator('#f-1-label').fill('البريد الإلكتروني');
    await page.locator('#f-2-label').fill('الرسالة');
    await tabTo(page, page.getByRole('button', { name: 'حفظ النموذج' }).first());
    await page.keyboard.press('Enter');
    await expect(page.getByText('حُفظ النموذج.')).toBeVisible();
    await expectAccessible(page, 'ar builder');
    await expect(page.getByRole('link', { name: /الإرسالات/ })).toHaveCount(0);
    const uuid = page.url().split('/').pop();

    await page.goto('/admin/ext/forms');
    await expectAccessible(page, 'ar forms list');
    const refused = await page.goto(`/admin/ext/forms/${uuid}/submissions`);
    expect(refused?.status()).toBe(403);

    await page.goto('/admin/content/page/new?language=ar');
    await page.locator('#f-title').fill('اتصل بنا');
    await page.locator('#f-slug').fill('contact-form');
    await page.locator('#add-type-root').selectOption('forms/form');
    await tabTo(page, page.locator('button[name="op"][value="add:root"]'));
    await page.keyboard.press('Enter');
    await page.locator('#f-blocks-0-attrs-form').selectOption(uuid);
    await tabTo(page, page.locator('button.btn-primary[name="op"][value="save"]'));
    await page.keyboard.press('Enter');
    await tabTo(page, page.locator('button[name="op"][value="save-transition:publish"]'));
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/admin\/content\/page\/[0-9a-f-]{36}/);

    const visitor = await (await page.context().browser().newContext()).newPage();
    await visitor.goto('/ar/contact-form');
    await expect(visitor.locator('html')).toHaveAttribute('dir', 'rtl');
    await expectAccessible(visitor, 'ar public form', 'main');
    await visitor.getByLabel(/البريد الإلكتروني/).fill('خطأ');
    await human(visitor);
    await tabTo(visitor, visitor.getByRole('button', { name: 'إرسال' }));
    await visitor.keyboard.press('Enter');
    await expect(visitor.getByText('توجد مشكلتان فيما أدخلته:')).toBeVisible();
    await expect(visitor.getByLabel(/البريد الإلكتروني/)).toHaveValue('خطأ');
    await expectAccessible(visitor, 'ar public form with errors', 'main');
    await visitor.context().close();
});
