import { test, expect } from '@playwright/test';
import { expectAccessible, signInWithKeyboard, tabTo } from './helpers.js';

test('an editor sees an Arabic admin limited to their permissions', async ({ page }) => {
    await signInWithKeyboard(page, 'editor@example.test');
    await expect(page).toHaveURL(/\/admin$/);
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    // The dashboard, the content screens, the media library, menus, widgets,
    // forms, the review queue, the SEO audit and redirect import (ADR-041),
    // the service feedback report (ADR-042); no user, settings, theme,
    // content-model or review-plan screens.
    await expect(page.locator('#admin-nav a')).toHaveCount(18);
    await expect(page.locator('#admin-nav a[href="/admin/reports/government-feedback"]')).toHaveCount(1);
    await expect(page.locator('#admin-nav a[href="/admin/ext/government"]')).toHaveCount(0);
    await expect(page.locator('#admin-nav a[href="/admin/ext/university"]')).toHaveCount(0);
    await expect(page.locator('#admin-nav a[href="/admin/reports/advanced_seo-seo_audit"]')).toHaveCount(1);
    await expect(page.locator('#admin-nav a[href="/admin/ext/advanced-seo/redirects"]')).toHaveCount(1);
    await expect(page.locator('#admin-nav a[href="/admin/ext/advanced-seo/canonicals"]')).toHaveCount(0);
    await expect(page.locator('#admin-nav a[href="/admin/reports/content_overview"]')).toHaveCount(1);
    await expect(page.locator('#admin-nav a[href="/admin/reports/audit"]')).toHaveCount(0);
    await expect(page.locator('#admin-nav a[href="/admin/ext/forms"]')).toHaveCount(1);
    await expect(page.locator('#admin-nav a[href="/admin/ext/workflows/queue"]')).toHaveCount(1);
    await expect(page.locator('#admin-nav a[href="/admin/ext/workflows"]')).toHaveCount(0);
    await expect(page.locator('#admin-nav a[href="/admin/menus"]')).toHaveCount(1);
    await expect(page.locator('#admin-nav a[href="/admin/redirects"]')).toHaveCount(1);
    await expect(page.locator('#admin-nav a[href="/admin/settings/seo"]')).toHaveCount(0);
    await expect(page.locator('#admin-nav a[href="/admin/themes"]')).toHaveCount(0);
    await expect(page.locator('#admin-nav a[href="/admin/schema/types"]')).toHaveCount(0);
    await expect(page.locator('#admin-nav a[href="/admin/media"]')).toHaveCount(1);
    await expectAccessible(page, 'ar editor dashboard');

    // The SEO audit in Arabic (ADR-041).
    // Pages only: the government module's sample services and tenders (ADR-042) fill the first page otherwise.
    await page.goto('/admin/reports/advanced_seo-seo_audit?type=page');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('تدقيق تحسين محركات البحث');
    await expect(page.getByRole('table', { name: 'المشكلات' })).toContainText('العنوان أقصر من 10 أحرف');
    await expectAccessible(page, 'ar SEO audit');

    await page.goto('/admin/users');
    expect(page.url()).toMatch(/\/admin\/users$/);
    await expect(page.locator('h1')).toHaveCount(1);
    await expectAccessible(page, 'ar 403 page');

    for (const path of ['/account', '/account/notifications', '/account/2fa']) {
        await page.goto(path);
        await expectAccessible(page, `ar editor ${path}`);
    }
});

test('an editor formats Arabic text with the keyboard in a right-to-left editor (ADR-032)', async ({ page }) => {
    await signInWithKeyboard(page, 'editor@example.test', '/admin/content/page/new?language=ar');
    await page.locator('#f-title').fill('ساعات العمل');
    await page.locator('#add-type-root').selectOption('paragraph');
    await page.locator('#add-type-root').focus();
    await page.keyboard.press('Tab');
    await page.keyboard.press('Enter');
    await expect(page.locator('#block-0')).toBeFocused();

    const region = page.locator('#f-blocks-0-attrs-text-editor');
    const markup = page.locator('#f-blocks-0-attrs-text');
    const toolbar = page.getByRole('toolbar', { name: /التنسيق/ });
    await tabTo(page, toolbar.getByRole('button', { name: 'غامق' }));
    // In right-to-left, the next button is to the left.
    await page.keyboard.press('ArrowLeft');
    await expect(toolbar.getByRole('button', { name: 'مائل' })).toBeFocused();
    await page.keyboard.press('ArrowRight');
    await expect(toolbar.getByRole('button', { name: 'غامق' })).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(region).toBeFocused();

    await page.keyboard.type('نعمل ');
    await page.keyboard.press('ControlOrMeta+b');
    await page.keyboard.type('كل يوم');
    await page.keyboard.press('ControlOrMeta+b');
    await page.keyboard.type(' ما عدا الجمعة');
    await page.keyboard.press('Shift+End');
    await page.keyboard.press('ControlOrMeta+k');
    const dialog = page.getByRole('dialog', { name: 'رابط' });
    await expect(dialog.getByLabel('العنوان')).toBeFocused();
    // Nothing selected: the dialog also asks for the link's text.
    await page.keyboard.type('/ar/contact');
    await page.keyboard.press('Tab');
    await expect(dialog.getByLabel('نص الرابط')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(dialog.getByLabel('نص الرابط')).toHaveAttribute('aria-invalid', 'true');
    await page.keyboard.type(' (اتصل بنا)');
    await expectAccessible(page, 'ar link dialog', '.rich-text-dialog');
    await page.keyboard.press('Enter');
    await expect(region).toBeFocused();
    await expect(markup).toHaveValue('نعمل **كل يوم** ما عدا الجمعة[(اتصل بنا)](/ar/contact)');
    await expectAccessible(page, 'ar rich-text editor');
    // Escape closes the dialog without a change.
    await page.keyboard.press('ControlOrMeta+k');
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(region).toBeFocused();
    await expect(markup).toHaveValue('نعمل **كل يوم** ما عدا الجمعة[(اتصل بنا)](/ar/contact)');

    // A theme pattern, in Arabic, inserted after the paragraph with the keyboard.
    const patterns = page.locator('#add-pattern-root');
    await tabTo(page, patterns);
    await patterns.selectOption({ label: 'عمودان من النص' });
    await page.keyboard.press('Tab');
    await expect(page.getByRole('button', { name: 'إدراج النمط', exact: true })).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('#block-1')).toBeFocused();
    await expect(page.locator('#f-blocks-1-children-0-children-0-attrs-text')).toHaveValue('رسالتنا');
    await expect(page.locator('#f-blocks-0-attrs-text')).toHaveValue('نعمل **كل يوم** ما عدا الجمعة[(اتصل بنا)](/ar/contact)');
    await expectAccessible(page, 'ar editor after inserting a pattern');

    // The pattern is moved above the paragraph with the keyboard, and the page saved.
    await tabTo(page, page.getByRole('button', { name: 'نقل كتلة أعمدة رقم 2 لأعلى', exact: true }));
    await page.keyboard.press('Enter');
    await expect(page.locator('#block-0')).toBeFocused();
    await expect(page.locator('#f-blocks-0-children-0-children-0-attrs-text')).toHaveValue('رسالتنا');
    await tabTo(page, page.getByRole('button', { name: 'حفظ المسودة', exact: true }).last());
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: 'أُنشئ «ساعات العمل»' })).toBeVisible();
    await expect(page.locator('#f-blocks-0-children-0-children-0-attrs-text')).toHaveValue('رسالتنا');
    await expect(page.locator('#f-blocks-1-attrs-text')).toHaveValue('نعمل **كل يوم** ما عدا الجمعة[(اتصل بنا)](/ar/contact)');
});

test('without JavaScript the editor adds, moves and inserts blocks and saves (ADR-032)', async ({ browser }) => {
    const context = await browser.newContext({ javaScriptEnabled: false });
    const page = await context.newPage();
    // Playwright's click waits for animation frames, which a page without script does not run: press the buttons instead.
    const press = async (button) => {
        await button.focus();
        await page.keyboard.press('Enter');
        await page.waitForLoadState();
    };
    await signInWithKeyboard(page, 'editor@example.test', '/admin/content/page/new?language=ar');
    await page.locator('#f-title').fill('بلا جافاسكربت');
    // The plain textarea is the field: no formatting toolbar, no drag handles.
    await page.locator('#add-type-root').selectOption('paragraph');
    await press(page.locator('button[name="op"][value="add:root"]'));
    await expect(page.getByRole('toolbar')).toHaveCount(0);
    await expect(page.locator('.block-drag-handle')).toHaveCount(0);
    await page.locator('#f-blocks-0-attrs-text').fill('نعمل **كل يوم**');
    await page.locator('#add-pattern-root').selectOption({ label: 'عمودان من النص' });
    await press(page.locator('button[name="op"][value="pattern:root"]'));
    await expect(page.locator('#f-blocks-1-children-0-children-0-attrs-text')).toHaveValue('رسالتنا');
    await press(page.getByRole('button', { name: 'نقل كتلة أعمدة رقم 2 لأعلى', exact: true }));
    await expect(page.locator('#f-blocks-1-attrs-text')).toHaveValue('نعمل **كل يوم**');
    await press(page.getByRole('button', { name: 'حفظ المسودة', exact: true }).last());
    await expect(page.getByRole('status').filter({ hasText: 'أُنشئ «بلا جافاسكربت»' })).toBeVisible();
    await expect(page.locator('#f-blocks-0-children-0-children-0-attrs-text')).toHaveValue('رسالتنا');
    await expect(page.locator('#f-blocks-1-attrs-text')).toHaveValue('نعمل **كل يوم**');
    // axe-core needs script; the same server-rendered editor is checked with it in the tests above.
    await context.close();
});
