import { test, expect } from '@playwright/test';
import { PASSWORD, expectAccessible, reflowProblem, seriousViolations, signInWithKeyboard, tabTo, totp } from './helpers.js';

/*
 * The super administrator's journey, keyboard only: sign in, enrol in
 * two-step verification, then every admin screen is checked with axe-core
 * in English and in Arabic (RTL).
 */
test.describe.configure({ mode: 'serial' });

/** @type {import('@playwright/test').Page} */
let page;

const SCREENS = [
    '/admin',
    '/admin/users',
    '/admin/users/invite',
    '/admin/roles',
    '/admin/roles/new',
    '/admin/roles/editor',
    '/admin/languages',
    '/admin/languages/new',
    '/admin/languages/ar',
    '/admin/settings',
    '/admin/audit',
    '/admin/audit/verify',
    '/admin/system/health',
    '/admin/system/search',
    '/admin/system/backups',
    '/admin/system/updates',
    '/admin/system/management',
    '/account',
    '/account/notifications',
    '/account/2fa',
    '/admin/content',
    '/admin/content/page',
    '/admin/content/post?status=trash',
    '/admin/content/post/new',
    '/admin/taxonomies',
    '/admin/taxonomies/category',
    '/admin/schema/types',
    '/admin/schema/types/new',
    '/admin/schema/types/page',
    '/admin/schema/field-groups',
    '/admin/schema/field-groups/new',
    '/admin/schema/taxonomies',
    '/admin/schema/taxonomies/new',
    '/admin/schema/taxonomies/tag',
    '/admin/media',
    '/admin/media/upload',
    '/admin/media/folders',
    '/admin/media/picker?kind=image',
    '/admin/themes',
    '/admin/themes/default/settings',
    '/admin/menus',
    '/admin/menus?language=ar',
    '/admin/widgets',
    '/admin/widgets/sidebar?language=ar',
    '/admin/settings/reading',
    '/admin/settings/seo',
    '/admin/redirects',
    '/admin/redirects/new',
    '/admin/redirects?q=old',
    '/admin/extensions',
    '/admin/extensions/upload',
    '/admin/extensions/marketplace',
    '/admin/extensions/marketplace/registries',
    '/admin/extensions/marketplace/plugin/sample-notes',
    '/admin/ext/events',
    '/admin/ext/directory',
    '/admin/ext/documents',
    '/admin/ext/government',
    '/admin/ext/university',
    '/admin/ext/advanced-seo',
    '/admin/ext/advanced-seo/canonicals',
    '/admin/ext/advanced-seo/redirects',
    '/admin/ext/workflows',
    '/admin/ext/workflows/new',
    '/admin/ext/workflows/queue',
    '/admin/starter-packs',
    '/admin/reports',
    '/admin/reports/content_overview',
    '/admin/reports/content_activity?group=week',
    '/admin/reports/user_activity',
    '/admin/reports/audit',
    '/admin/reports/media',
    '/admin/reports/workflows-review_times',
    '/admin/reports/advanced_seo-seo_audit',
    '/admin/reports/government-feedback',
    '/admin/settings/api',
    '/account/tokens',
    '/sudo',
];

// A 4 × 3 PNG.
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAQAAAADCAIAAAA7ljmRAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFElEQVQImWMUydvHAANMDEgAhQMALjIBRn9VSGoAAAAASUVORK5CYII=', 'base64');

test.beforeAll(async ({ browser }) => {
    const context = await browser.newContext();
    page = await context.newPage();
    page.on('dialog', (dialog) => dialog.accept());
});

test.afterAll(async () => {
    await page.context().close();
});

test('signs in and enrols in two-step verification with the keyboard', async () => {
    await expectAccessibleAfter(() => page.goto('/login'), 'en /login');
    await signInWithKeyboard(page, 'root@example.test');

    // Super administrators must enrol before reaching the admin.
    await expect(page).toHaveURL(/\/account\/2fa$/);
    await expect(page.locator('img.qr-code')).toHaveAttribute('alt', /.+/);
    await expect(page.locator('#admin-nav')).toHaveCount(0);
    await expectAccessible(page, 'en /account/2fa (enrolment)');

    const secret = (await page.locator('#secret').textContent()) ?? '';
    await tabTo(page, page.locator('#code'));
    await page.keyboard.type(totp(secret));
    await page.keyboard.press('Enter');

    await expect(page.locator('h1')).toHaveText('Your recovery codes');
    await expect(page.locator('ul[dir="ltr"] li')).toHaveCount(10);
    await expectAccessible(page, 'en recovery codes');
    const recoveryCode = ((await page.locator('ul[dir="ltr"] li').first().textContent()) ?? '').trim();
    await tabTo(page, page.getByRole('link', { name: 'I have stored my codes' }));
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/admin$/);

    // Signing in again, elsewhere, asks for a code: the challenge page, with
    // and without an error, then a recovery code instead of the app's code.
    const other = await page.context().browser().newContext({ baseURL: new URL(page.url()).origin });
    const second = await other.newPage();
    await signInWithKeyboard(second, 'root@example.test');
    await expect(second).toHaveURL(/\/login\/2fa/);
    await expect(second.locator('#code')).toBeFocused();
    await expectAccessible(second, 'en /login/2fa');
    await second.keyboard.type('000000');
    await second.keyboard.press('Enter');
    await expect(second.locator('#code')).toHaveAttribute('aria-invalid', 'true');
    await expectAccessible(second, 'en /login/2fa with errors');
    await second.locator('#code').fill(recoveryCode);
    await second.keyboard.press('Enter');
    await expect(second).toHaveURL(/\/admin$/);
    await other.close();
});

test('the skip link is the first stop and moves focus to the main content', async () => {
    await page.goto('/admin');
    await page.keyboard.press('Tab');
    const skip = page.getByRole('link', { name: 'Skip to main content' });
    await expect(skip).toBeFocused();
    await expect(skip).toBeVisible();
    await page.keyboard.press('Enter');
    await expect(page.locator('#main')).toBeFocused();
});

test('a page is written in the block editor with the keyboard alone', async () => {
    await page.goto('/admin/taxonomies/category');
    await tabTo(page, page.locator('#name'));
    await page.keyboard.type('Announcements');
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: 'Announcements' })).toBeVisible();

    await page.goto('/admin/content/page/new?language=en');
    await tabTo(page, page.locator('#f-title'));
    await page.keyboard.type('About the ministry');
    // Add a heading: the form is re-rendered and focus moves to the new block.
    await tabTo(page, page.locator('#add-type-root'));
    await page.keyboard.press('h'); // Heading
    await tabTo(page, page.getByRole('button', { name: 'Add block', exact: true }));
    await page.keyboard.press('Enter');
    await expect(page.locator('#block-0')).toBeFocused();
    await expect(page.getByRole('status').filter({ hasText: 'not saved' })).toBeVisible();
    await tabTo(page, page.locator('#f-blocks-0-attrs-text'));
    await page.keyboard.type('Our mission');
    // Then a paragraph, left empty: saving reports the error and links to it.
    await page.locator('#add-type-root').selectOption('paragraph');
    await tabTo(page, page.getByRole('button', { name: 'Add block', exact: true }));
    await page.keyboard.press('Enter');
    await expect(page.locator('#block-1')).toBeFocused();
    await expectAccessible(page, 'en editor with blocks');
    await tabTo(page, page.getByRole('button', { name: 'Save draft' }).last());
    await page.keyboard.press('Enter');
    await expect(page.locator('#error-summary')).toBeFocused();
    await expectAccessible(page, 'en editor with errors');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Enter');
    // The paragraph's textarea is behind the rich-text editor, which takes focus instead.
    await expect(page.locator('#f-blocks-1-attrs-text-editor')).toBeFocused();
    await page.keyboard.type('We serve the public.');
    await expect(page.locator('#f-blocks-1-attrs-text')).toHaveValue('We serve the public.');
    await tabTo(page, page.getByRole('button', { name: 'Save draft' }).last());
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: 'was created' })).toBeVisible();
    await tabTo(page, page.getByRole('button', { name: 'Save and publish' }));
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: 'is published' })).toBeVisible();
    await expectAccessible(page, 'en editor of a published page');
});

test('text is formatted and linked in the rich-text editor with the keyboard (ADR-032)', async () => {
    await page.goto('/admin/content/page/new?language=en');
    await tabTo(page, page.locator('#f-title'));
    await page.keyboard.type('Visiting us');
    await page.locator('#add-type-root').selectOption('paragraph');
    await tabTo(page, page.getByRole('button', { name: 'Add block', exact: true }));
    await page.keyboard.press('Enter');
    await expect(page.locator('#block-0')).toBeFocused();

    const region = page.locator('#f-blocks-0-attrs-text-editor');
    const markup = page.locator('#f-blocks-0-attrs-text');
    await expect(markup).toBeHidden();
    await expect(region).toHaveAttribute('role', 'textbox');
    await expect(region).toHaveAccessibleName(/Text/);
    // The toolbar is one tab stop; then the text.
    const toolbar = page.getByRole('toolbar', { name: /Formatting/ });
    await tabTo(page, toolbar.getByRole('button', { name: 'Bold' }));
    await page.keyboard.press('ArrowRight');
    await expect(toolbar.getByRole('button', { name: 'Italic' })).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(region).toBeFocused();

    await page.keyboard.type('Visit ');
    await page.keyboard.press('ControlOrMeta+b');
    await page.keyboard.type('our office');
    await page.keyboard.press('ControlOrMeta+b');
    await page.keyboard.type(' or the map');
    for (let i = 0; i < 7; i++) {
        await page.keyboard.press('Shift+ArrowLeft');
    }
    // A link: a target that is not allowed is refused in the dialog.
    await page.keyboard.press('ControlOrMeta+k');
    const dialog = page.getByRole('dialog', { name: 'Link' });
    await expect(dialog.getByLabel('Address')).toBeFocused();
    await page.keyboard.type('javascript:alert(1)');
    await page.keyboard.press('Enter');
    await expect(dialog.getByLabel('Address')).toHaveAttribute('aria-invalid', 'true');
    await expectAccessible(page, 'en link dialog with an error', '.rich-text-dialog');
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.type('/map');
    await page.keyboard.press('Enter');
    await expect(dialog).toHaveCount(0);
    await expect(region).toBeFocused();
    await page.keyboard.press('End');
    await page.keyboard.press('Enter');
    await page.keyboard.type('2 * 3 and *stars*');
    await expect(markup).toHaveValue('Visit **our office** or [the map](/map)\n2 \\* 3 and \\*stars\\*');

    // Italic on the bold words: stored as ***…***.
    const select = (from, to) => region.evaluate((el, [a, b]) => {
        const text = el.querySelector('b, strong').firstChild;
        const range = document.createRange();
        range.setStart(text, a);
        range.setEnd(text, b);
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
    }, [from, to]);
    await select(0, 10);
    await page.keyboard.press('ControlOrMeta+i');
    await expect(markup).toHaveValue('Visit ***our office*** or [the map](/map)\n2 \\* 3 and \\*stars\\*');
    await page.keyboard.press('ControlOrMeta+i');
    await expect(markup).toHaveValue('Visit **our office** or [the map](/map)\n2 \\* 3 and \\*stars\\*');
    // Italic inside a word cannot be written in the markup: refused and announced.
    await select(5, 7);
    await page.keyboard.press('ControlOrMeta+i');
    await expect(page.getByRole('status').filter({ hasText: 'cannot be applied' })).toBeAttached();
    await expect(markup).toHaveValue('Visit **our office** or [the map](/map)\n2 \\* 3 and \\*stars\\*');
    await expect(region.locator('em, i')).toHaveCount(0);
    await expectAccessible(page, 'en rich-text editor');

    // "Edit as text" shows the markup itself; switching back shows it formatted again.
    // The toolbar remembers the button last focused in it (Italic).
    await tabTo(page, toolbar.getByRole('button', { name: 'Italic' }), { backwards: true });
    await page.keyboard.press('End');
    await expect(toolbar.getByRole('button', { name: 'Edit as text' })).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(markup).toBeVisible();
    await expect(markup).toBeFocused();
    await page.keyboard.press('ControlOrMeta+End');
    await page.keyboard.type(' *done*');
    await page.keyboard.press('Shift+Tab');
    await page.keyboard.press('Enter');
    await expect(markup).toBeHidden();
    await expect(region.locator('em, i')).toHaveText('done');

    await tabTo(page, page.getByRole('button', { name: 'Save draft' }).last());
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: 'was created' })).toBeVisible();
    await expect(page.locator('#f-blocks-0-attrs-text')).toHaveValue('Visit **our office** or [the map](/map)\n2 \\* 3 and \\*stars\\* *done*');
    await expect(page.locator('#f-blocks-0-attrs-text-editor strong')).toHaveText('our office');
    await expect(page.locator('#f-blocks-0-attrs-text-editor a[href="/map"]')).toHaveText('the map');

    // An existing link is edited, then removed, from the dialog opened inside it.
    const saved = page.locator('#f-blocks-0-attrs-text-editor');
    const caretInLink = () => saved.evaluate((el) => {
        const range = document.createRange();
        range.setStart(el.querySelector('a').firstChild, 2);
        range.collapse(true);
        el.focus();
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
    });
    await caretInLink();
    await page.keyboard.press('ControlOrMeta+k');
    const linkDialog = page.getByRole('dialog', { name: 'Link' });
    await expect(linkDialog.getByLabel('Address')).toHaveValue('/map');
    await expect(linkDialog.getByLabel('Link text')).toHaveCount(0);
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.type('/contact');
    await page.keyboard.press('Enter');
    await expect(saved).toBeFocused();
    const stored = page.locator('#f-blocks-0-attrs-text');
    await expect(stored).toHaveValue('Visit **our office** or [the map](/contact)\n2 \\* 3 and \\*stars\\* *done*');
    await caretInLink();
    await page.keyboard.press('ControlOrMeta+k');
    await tabTo(page, linkDialog.getByRole('button', { name: 'Remove link' }));
    await page.keyboard.press('Enter');
    await expect(linkDialog).toHaveCount(0);
    await expect(stored).toHaveValue('Visit **our office** or the map\n2 \\* 3 and \\*stars\\* *done*');
    await tabTo(page, page.getByRole('button', { name: 'Save', exact: true }).last());
    await page.keyboard.press('Enter');
    await expect(page.locator('#f-blocks-0-attrs-text')).toHaveValue('Visit **our office** or the map\n2 \\* 3 and \\*stars\\* *done*');
    await expect(page.locator('#f-blocks-0-attrs-text-editor a')).toHaveCount(0);
});

test('blocks are reordered by dragging, and the buttons do the same from the keyboard (ADR-032)', async () => {
    await page.goto('/admin/content/page/new?language=en');
    await page.locator('#f-title').fill('Order of blocks');
    for (const text of ['First', 'Second', 'Third']) {
        await page.locator('#add-type-root').selectOption('paragraph');
        await page.getByRole('button', { name: 'Add block', exact: true }).click();
        const index = ['First', 'Second', 'Third'].indexOf(text);
        await page.locator(`#f-blocks-${index}-attrs-text-editor`).fill(text);
    }
    const texts = () => page.locator('textarea[name$="[attrs][text]"]').evaluateAll((list) => list.map((t) => t.value));
    await expect.poll(texts).toEqual(['First', 'Second', 'Third']);

    // The handle is for pointers only: hidden from assistive technology and not a tab stop.
    await expect(page.locator('#block-0 .block-drag-handle')).toHaveAttribute('aria-hidden', 'true');
    // Playwright drags only inside the window: the edge between the two (adjacent) blocks is centred first.
    const drag = async (from, to, where) => {
        await page.locator(`#block-${Math.max(from, to)}`).evaluate((el) => window.scrollBy(0, el.getBoundingClientRect().top - window.innerHeight / 2));
        const box = await page.locator(`#block-${to}`).boundingBox();
        const reloaded = page.waitForEvent('framenavigated');
        await page.locator(`#block-${from} .block-drag-handle`).dragTo(page.locator(`#block-${to}`), { targetPosition: { x: 40, y: box.height / 2 + (where === 'after' ? 20 : -20) } });
        await reloaded;
        await page.waitForLoadState();
    };
    // Dropped on the lower half of a block, the dragged one goes after it.
    await drag(0, 1, 'after');
    await expect.poll(texts).toEqual(['Second', 'First', 'Third']);
    await expect(page.locator('#block-1')).toBeFocused();
    await expect(page.getByRole('status').filter({ hasText: 'not saved' })).toBeVisible();
    // On the upper half, before it.
    await drag(2, 1, 'before');
    await expect.poll(texts).toEqual(['Second', 'Third', 'First']);
    await expect(page.locator('#block-1')).toBeFocused();

    await tabTo(page, page.getByRole('button', { name: 'Move Paragraph block 3 up' }));
    await page.keyboard.press('Enter');
    await expect(page.locator('#block-1')).toBeFocused();
    await expect.poll(texts).toEqual(['Second', 'First', 'Third']);
});

test('a theme pattern is inserted as a copy with the keyboard (ADR-032)', async () => {
    await page.goto('/admin/content/page/new?language=en');
    await tabTo(page, page.locator('#f-title'));
    await page.keyboard.type('Contact page');
    const select = page.locator('#add-pattern-root');
    await expect(select).toHaveAccessibleName('Pattern');
    await expect(select).toHaveAccessibleDescription(/copy of the pattern/);
    await tabTo(page, select);
    await select.selectOption({ label: 'Call to action' });
    await page.keyboard.press('Tab');
    await expect(page.getByRole('button', { name: 'Insert pattern', exact: true })).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('#block-0')).toBeFocused();
    await expect(page.locator('#block-0 legend')).toContainText('Heading');
    await expect(page.locator('#f-blocks-0-attrs-text')).toHaveValue('Get in touch');
    await expect(page.locator('#f-blocks-2-attrs-text')).toHaveValue('Contact us');
    await expectAccessible(page, 'en editor after inserting a pattern');
    // The copy is edited like any block.
    await page.locator('#f-blocks-0-attrs-text').fill('Write to us');
    await tabTo(page, page.getByRole('button', { name: 'Save draft' }).last());
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: 'was created' })).toBeVisible();
    await expect(page.locator('#f-blocks-0-attrs-text')).toHaveValue('Write to us');
});

test('an image is uploaded, described and placed on a page with the keyboard', async () => {
    await page.goto('/admin/media/upload');
    await page.locator('#files').setInputFiles({ name: 'harbour.png', mimeType: 'image/png', buffer: PNG });
    await tabTo(page, page.getByRole('button', { name: 'Upload files' }));
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: '1 file uploaded' })).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/media\/[0-9a-f-]{36}$/);
    const uuid = page.url().split('/').pop();
    await tabTo(page, page.locator('[id="texts.en.alt"]'));
    await page.keyboard.type('Boats in the harbour at dawn');
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: 'saved' })).toBeVisible();
    await expectAccessible(page, 'en media item');

    await page.goto('/admin/content/page/new?language=en');
    await tabTo(page, page.locator('#f-title'));
    await page.keyboard.type('Our harbour');
    await page.locator('#add-type-root').selectOption('image');
    await tabTo(page, page.getByRole('button', { name: 'Add block', exact: true }));
    await page.keyboard.press('Enter');
    await expect(page.locator('#block-0')).toBeFocused();
    const choose = page.locator('[data-media-choose="f-blocks-0-attrs-image"]');
    await tabTo(page, choose);
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog', { name: 'Choose from the media library' });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Choose', exact: true }).first()).toBeVisible();
    await expectAccessible(page, 'en media picker', 'dialog');
    await tabTo(page, dialog.getByRole('button', { name: 'Choose', exact: true }).first());
    await page.keyboard.press('Enter');
    await expect(dialog).toHaveCount(0);
    await expect(choose).toBeFocused();
    await expect(page.locator('#f-blocks-0-attrs-image')).toHaveValue(uuid);
    await tabTo(page, page.getByRole('button', { name: 'Save draft' }).last());
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: 'was created' })).toBeVisible();
    await expect(page.locator('[data-media-preview]').first()).toContainText('harbour.png');
});

test('a menu is built with the keyboard alone', async () => {
    await page.goto('/admin/menus');
    await tabTo(page, page.locator('#name'));
    await page.keyboard.type('Utility links');
    await tabTo(page, page.locator('#key'));
    await page.keyboard.type('utility');
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: 'Utility links' })).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/menus\/[0-9a-f-]{36}$/);

    // A web address, then a page placed under it.
    await tabTo(page, page.locator('#type'));
    await page.locator('#type').selectOption('url');
    await tabTo(page, page.locator('#url'));
    await page.keyboard.type('/');
    await tabTo(page, page.locator('#label'));
    await page.keyboard.type('Start');
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: 'The item was added.' })).toBeVisible();
    await page.locator('#type').selectOption('content');
    await page.locator('#target_content').selectOption({ label: 'About us (Page)' });
    await tabTo(page, page.getByRole('button', { name: 'Add item' }).last());
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: 'The item was added.' })).toBeVisible();
    await tabTo(page, page.getByRole('button', { name: /^Indent\s*: About us$/ }));
    await page.keyboard.press('Enter');
    await expect(page.locator('li[data-depth="1"]')).toContainText('About us');
    await expectAccessible(page, 'en menu with items');

    // An error is reported in the summary and on the field.
    await page.locator('#type').selectOption('url');
    await page.locator('#url').fill('javascript:alert(1)');
    await page.locator('#label').fill('Bad');
    await tabTo(page, page.getByRole('button', { name: 'Add item' }).last());
    await page.keyboard.press('Enter');
    await expect(page.locator('#error-summary')).toBeFocused();
    await expect(page.locator('#url')).toHaveAttribute('aria-invalid', 'true');
    await expectAccessible(page, 'en menu item with errors');
});

test('every admin screen is accessible in English', async () => {
    await sweep('en', 'ltr');
});

test('the menu, forms and confirmations work with the keyboard', async () => {
    await page.goto('/admin');
    await tabTo(page, page.locator('#admin-nav').getByRole('link', { name: 'Languages' }));
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/admin\/languages$/);
    await expect(page.locator('#admin-nav').getByRole('link', { name: 'Languages' })).toHaveAttribute('aria-current', 'page');

    // A form with an error: the summary receives focus and links to the field.
    await page.goto('/admin/settings');
    await tabTo(page, page.locator('#name'));
    await page.keyboard.press('Control+A');
    await page.keyboard.press('Delete');
    await tabTo(page, page.getByRole('button', { name: 'Save changes' }));
    await page.keyboard.press('Enter');
    await expect(page.locator('#error-summary')).toBeFocused();
    await expect(page.locator('#name')).toHaveAttribute('aria-invalid', 'true');
    await expectAccessible(page, 'en /admin/settings with errors');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Enter');
    await expect(page.locator('#name')).toBeFocused();
    await page.keyboard.type('Test Portal');
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: 'The settings were saved.' })).toBeVisible();

    // Invite a user without the mouse.
    await page.goto('/admin/users/invite');
    await tabTo(page, page.locator('#email'));
    await page.keyboard.type('invitee@example.test');
    await tabTo(page, page.locator('#display_name'));
    await page.keyboard.type('Invited Person');
    await tabTo(page, page.getByRole('checkbox', { name: 'Author' }));
    await page.keyboard.press('Space');
    await tabTo(page, page.getByRole('button', { name: 'Send invitation' }));
    await page.keyboard.press('Enter');
    await expect(page.locator('h1')).toHaveText('Invited Person');
    await expectAccessible(page, 'en invited user');

    // A confirmed action (the dialog is accepted) with the keyboard.
    await page.goto('/admin/languages');
    await tabTo(page, page.getByRole('button', { name: 'Make default' }));
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status').filter({ hasText: 'is now the default language' })).toBeVisible();
    await tabTo(page, page.getByRole('button', { name: 'Make default' }));
    await page.keyboard.press('Enter');
    await expect(page.locator('tbody tr').filter({ hasText: 'English' })).toContainText('default');
});

test('on a small screen the menu opens and closes from the keyboard', async () => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/admin/users');
    const toggle = page.getByRole('button', { name: 'Menu' });
    await tabTo(page, toggle);
    await page.keyboard.press('Enter');
    const panel = page.locator('#admin-nav');
    await expect(panel).toBeVisible();
    // Once open, Bootstrap moves focus into the panel.
    await expect(panel).toHaveClass(/(^|\s)show(\s|$)/);
    await expect(panel).toBeFocused();
    await expect(panel.getByRole('link', { name: 'Users' })).toHaveAttribute('aria-current', 'page');
    // The page behind the open panel is covered by the backdrop and focus is
    // trapped in the panel, so the panel itself is what must pass.
    await expectAccessible(page, 'en mobile menu open', '#admin-nav');
    await page.keyboard.press('Escape');
    await expect(panel).toBeHidden();
    await expect(toggle).toBeFocused();
    await expectAccessible(page, 'en mobile /admin/users');
    await page.setViewportSize({ width: 1280, height: 720 });
});

test('every admin screen reflows at 320 px (no sideways page scrolling)', async () => {
    test.setTimeout(120_000);
    await page.setViewportSize({ width: 320, height: 640 });
    const problems = [];
    for (const path of SCREENS) {
        await page.goto(path);
        const problem = await reflowProblem(page, `en ${path}`);
        if (problem !== null) {
            problems.push(problem);
        }
    }
    await page.setViewportSize({ width: 1280, height: 720 });
    expect(problems, problems.join('\n')).toEqual([]);
});

/** Moves to a control with the keyboard and presses Enter. */
async function pressOn(control) {
    await tabTo(page, control);
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
}

// The plugin marketplace (ADR-044): server/prepare.php builds a registry with
// the operator tools and throwaway keys, listing sample-notes 1.0.0 and 1.1.0.
// The super administrator finds it, installs 1.0.0 and updates it to 1.1.0,
// and refreshes the registry. The Arabic pass is the RTL sweep below.
/** Moves focus to a control and presses Enter, as a keyboard user does. */
async function pressFocused(control) {
    await control.focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
}

/** Submits a form that needs sudo mode, confirming the password if asked. */
async function withSudo(submit) {
    await submit();
    if (page.url().includes('/sudo')) {
        await page.locator('#password').fill(PASSWORD);
        await pressFocused(page.locator('main button[type="submit"]').first());
        await submit();
    }
}

test('a listed plugin is found and its versions are shown (ADR-044)', async () => {
    await page.goto('/admin/extensions');
    await pressFocused(page.getByRole('navigation', { name: 'Extension sections' }).getByRole('link', { name: 'Browse' }));
    await expect(page).toHaveURL(/\/admin\/extensions\/marketplace$/);
    await expectAccessible(page, 'marketplace');

    const search = page.getByRole('search');
    await search.getByLabel('Search').fill('notes');
    await search.getByLabel('Type').selectOption('plugin');
    await pressFocused(search.getByRole('button', { name: 'Filter' }));
    await expect(page).toHaveURL(/q=notes/);
    const card = page.locator('section.card', { hasText: 'Sample notes' });
    await expect(card).toBeVisible();
    await search.getByLabel('Search').fill('no such package');
    await pressFocused(search.getByRole('button', { name: 'Filter' }));
    await expect(page.getByText('No packages match.')).toBeVisible();

    await page.goto('/admin/extensions/marketplace/plugin/sample-notes');
    await expect(page.locator('h1')).toHaveText('Sample notes');
    await expect(page.locator('tbody th[scope="row"]')).toHaveText(['1.1.0', '1.0.0']);
    await expectAccessible(page, 'marketplace package');
});

test('a plugin is installed and then updated from a registry, with the keyboard (ADR-044)', async () => {
    await page.goto('/admin/extensions/marketplace/plugin/sample-notes');
    const install = async () => {
        await page.locator('#version').selectOption('1.0.0');
        await pressFocused(page.getByRole('button', { name: 'Install Sample notes' }));
    };
    await withSudo(install);
    await expect(page).toHaveURL(/\/admin\/extensions$/);
    await expect(page.getByRole('status').filter({ hasText: 'sample-notes 1.0.0 was installed.' })).toBeVisible();
    await expectAccessible(page, 'extensions after install');

    // The update is offered on the browse screen and on the package's page.
    await page.goto('/admin/extensions/marketplace');
    await expect(page.getByRole('heading', { name: 'Updates available' })).toBeVisible();
    await pressFocused(page.getByRole('link', { name: 'Review the update of Sample notes' }));
    await expect(page.getByRole('heading', { name: 'Update', exact: true })).toBeVisible();
    await expect(page.getByLabel('Back up the database first')).toBeChecked();
    await expectAccessible(page, 'marketplace update');
    await withSudo(async () => {
        await pressFocused(page.getByRole('button', { name: 'Update Sample notes' }));
    });
    await expect(page.getByRole('status').filter({ hasText: 'sample-notes was updated from 1.0.0 to 1.1.0.' })).toBeVisible();

    await page.goto('/admin/extensions/marketplace/plugin/sample-notes');
    await expect(page.getByText('The installed version is the newest one this site can use.')).toBeVisible();
});

test('the registries screen refreshes the index (ADR-044)', async () => {
    await page.goto('/admin/extensions/marketplace/registries');
    await expect(page.locator('main')).toContainText('e2e');
    await expectAccessible(page, 'registries');
    await withSudo(async () => {
        await pressFocused(page.getByRole('button', { name: 'Refresh all registries' }));
    });
    await expect(page.getByRole('status').filter({ hasText: 'The registry index was refreshed.' })).toBeVisible();
});

test('the marketplace screens reflow at 320 px (ADR-044)', async () => {
    await page.setViewportSize({ width: 320, height: 640 });
    const problems = [];
    for (const path of ['/admin/extensions/marketplace', '/admin/extensions/marketplace/plugin/sample-notes', '/admin/extensions/marketplace/registries']) {
        await page.goto(path);
        const problem = await reflowProblem(page, path);
        if (problem !== null) {
            problems.push(problem);
        }
    }
    await page.setViewportSize({ width: 1280, height: 720 });
    expect(problems, problems.join('\n')).toEqual([]);
});

test('the SEO audit lists problems, and a canonical address is added and removed with the keyboard (ADR-041)', async () => {
    // Pages only: the government module's sample services and tenders (ADR-042) fill the first page otherwise.
    await page.goto('/admin/reports/advanced_seo-seo_audit?type=page');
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

    await pressOn(page.getByRole('row').filter({ hasText: '/seo-sample' }).getByRole('button', { name: 'Remove' }));
    await expect(page.getByText('No page has another canonical address.')).toBeVisible();
});

test('redirects are imported all or none and exported (ADR-041)', async () => {
    await page.goto('/admin/ext/advanced-seo/redirects');
    const upload = async (csv) => {
        await page.getByLabel('CSV file').setInputFiles({ name: 'redirects.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) });
        await pressOn(page.getByRole('button', { name: 'Import' }));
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

test('switching to Arabic from the header and every screen in RTL', async () => {
    await page.goto('/admin');
    await tabTo(page, page.getByRole('button', { name: 'العربية' }));
    await page.keyboard.press('Enter');
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.locator('h1')).toHaveText('لوحة التحكم');
    await sweep('ar', 'rtl');
});

async function sweep(lang, dir) {
    // About 45 screens, each checked by axe-core: slower than one test's default 30 s on CI.
    test.setTimeout(180_000);
    const userLink = async () => {
        await page.goto('/admin/users');
        return page.locator('tbody a').first().getAttribute('href');
    };
    const itemLink = async () => {
        await page.goto('/admin/content/page');
        return page.locator('tbody a').first().getAttribute('href');
    };
    const termLink = async () => {
        await page.goto('/admin/taxonomies/category');
        return page.locator('tbody a').first().getAttribute('href');
    };
    const mediaLink = async () => {
        await page.goto('/admin/media');
        return page.locator('main li a').first().getAttribute('href');
    };
    const item = await itemLink();
    const menuLink = async () => {
        await page.goto('/admin/menus');
        return page.locator('tbody a').first().getAttribute('href');
    };
    const menuItemLink = async (menu) => {
        await page.goto(menu);
        return page.locator('#menu-items + ul a').first().getAttribute('href');
    };
    const menu = await menuLink();
    const screens = [...SCREENS, await userLink(), item, `${item}/revisions`, `${item}/preview`, await termLink(), await mediaLink(), menu, await menuItemLink(menu)];
    const problems = [];
    for (const path of screens) {
        await page.goto(path);
        await expect(page.locator('html')).toHaveAttribute('lang', lang);
        await expect(page.locator('html')).toHaveAttribute('dir', dir);
        await expect(page.locator('h1')).toHaveCount(1);
        problems.push(...(await seriousViolations(page, `${lang} ${path}`)));
    }
    // Every screen is checked before failing, so one run lists every problem.
    expect(problems, problems.join('\n')).toEqual([]);
}

async function expectAccessibleAfter(action, label) {
    await action();
    await expectAccessible(page, label);
}

test('a redirect is edited with the keyboard, a loop is refused, and the site follows it', async () => {
    await page.goto('/admin/redirects');
    await page.getByRole('link', { name: '/old-about' }).click();
    await expect(page.locator('#source')).toHaveValue('/old-about');
    await expectAccessible(page, 'en /admin/redirects/{uuid}');

    // Pointing the redirect at itself would make a loop.
    await tabTo(page, page.locator('#target'));
    await page.keyboard.press('Control+A');
    await page.keyboard.type('/old-about');
    await page.keyboard.press('Enter');
    await expect(page.locator('#target')).toHaveAttribute('aria-invalid', 'true');
    await expectAccessible(page, 'en /admin/redirects/{uuid} with errors');

    await page.locator('#target').fill('/about');
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/admin\/redirects$/);

    await page.goto('/old-about');
    await expect(page).toHaveURL(/\/about$/);
    const gone = await page.goto('/old-notices');
    expect(gone?.status()).toBe(410);
});
