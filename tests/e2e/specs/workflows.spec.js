// The approval workflows module (ADR-035): a review plan built without
// JavaScript and by keyboard, a page that passes two levels of review, the
// "Waiting for my review" queue in Arabic and English, and the bulk transfer
// of a contributor's content, checked with axe-core. The plan covers only the draft
// "Reviewed section" (seed.php), so other specs are not affected, and it is
// deleted at the end.
import { test, expect } from '@playwright/test';
import { PASSWORD, expectAccessible, signInWithKeyboard } from './helpers.js';

/** Playwright's click waits for animation frames, which a page without script does not run: press buttons instead. */
async function press(page, button) {
    await button.focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
}

/** check() also waits for animation frames: tick a box with the space bar. */
async function tick(locator) {
    await locator.focus();
    await locator.press('Space');
    await expect(locator).toBeChecked();
}

test.describe.configure({ timeout: 120_000 });

test('a page passes a two-level review plan before it is published', async ({ browser }) => {
    // 1. An administrator builds the plan without JavaScript.
    const admin = await (await browser.newContext({ javaScriptEnabled: false })).newPage();
    await signInWithKeyboard(admin, 'admin@example.test', '/admin/ext/workflows/new');
    await expect(admin).toHaveURL(/\/admin\/ext\/workflows\/new$/);
    await expect(admin.locator('#type option[value="reusable_block"]')).toBeDisabled();
    await admin.locator('#type').selectOption('page');
    await press(admin, admin.getByRole('button', { name: 'Show the sections of this type and language' }));
    await expect(admin.getByRole('status')).toHaveText('The sections were updated. Save the plan to keep your choices.');
    await admin.locator('#section').selectOption({ label: 'Reviewed section' });
    await admin.locator('#l-0-name-en').fill('Section head');
    await admin.locator('#l-0-name-ar').fill('رئيس القسم');
    await tick(admin.locator('#l-0-reviewers').getByRole('checkbox', { name: 'Nadia Editor' }));
    await press(admin, admin.getByRole('button', { name: 'Add a level' }));
    await expect(admin.getByRole('status')).toHaveText('A level was added. Save the plan to keep it.');
    await expect(admin.locator('#l-1-name-en')).toBeFocused();
    await admin.locator('#l-1-name-en').fill('Communications');
    await tick(admin.locator('#l-1-reviewers').getByRole('checkbox', { name: 'Lina Reviewer' }));
    await press(admin, admin.getByRole('button', { name: 'Save plan' }).first());
    await expect(admin.getByText('The review plan was saved.')).toBeVisible();
    const plan = admin.url();
    await admin.goto('/admin/ext/workflows');
    await expect(admin.getByRole('row', { name: /^Page .*Reviewed section All languages 2$/ })).toBeVisible();

    // 2. A contributor writes a page in the section and submits it, without JavaScript.
    const writer = await (await browser.newContext({ javaScriptEnabled: false })).newPage();
    await signInWithKeyboard(writer, 'writer@example.test', '/admin/content/page/new?language=en');
    await writer.locator('#f-title').fill('Holiday opening hours');
    await writer.locator('#f-slug').fill('holiday-opening-hours');
    await writer.locator('#f-parent').selectOption({ label: 'Reviewed section' });
    await press(writer, writer.locator('button.btn-primary[name="op"][value="save"]'));
    await press(writer, writer.locator('button[name="op"][value="save-transition:submit"]'));
    await expect(writer.getByRole('status').filter({ hasText: 'was submitted for review' })).toBeVisible();
    await expect(writer.locator('button[name="op"][value="save-transition:publish"]')).toHaveCount(0);

    // 3. The first level, in Arabic: the queue, then the approval holds the page.
    const first = await (await browser.newContext()).newPage();
    await signInWithKeyboard(first, 'editor@example.test', '/admin/ext/workflows/queue');
    await expect(first.locator('html')).toHaveAttribute('dir', 'rtl');
    const mine = first.locator('#queue-mine');
    await expect(mine.getByRole('link', { name: 'Holiday opening hours' })).toBeVisible();
    await expect(mine).toContainText('رئيس القسم');
    await expectAccessible(first, 'workflows queue (ar)');
    await mine.getByRole('link', { name: 'Holiday opening hours' }).click();
    await first.locator('button[name="transition"][value="approve"]').click();
    await expect(first.getByRole('status').filter({ hasText: 'Holiday opening hours' })).toContainText('اعتُمد المستوى');
    await first.goto('/admin/ext/workflows/queue');
    await expect(first.getByText('لا شيء بانتظار مراجعتك.')).toBeVisible();

    // 4. The second level, in English, with the keyboard: "Save and approve" publishes it.
    const second = await (await browser.newContext()).newPage();
    await signInWithKeyboard(second, 'reviewer@example.test', '/admin/ext/workflows/queue');
    await expect(second.locator('#queue-mine')).toContainText('Level 2 of 2');
    await expect(second.locator('#queue-mine')).toContainText('Communications');
    await expectAccessible(second, 'workflows queue (en)');
    await second.locator('#queue-mine').getByRole('link', { name: 'Holiday opening hours' }).click();
    await second.locator('button[name="op"][value="save-transition:approve"]').focus();
    await second.keyboard.press('Enter');
    await expect(second.getByRole('status').filter({ hasText: '“Holiday opening hours” is published.' })).toBeVisible();
    await expect(second.getByText(/level 1 of 2 approved/)).toBeVisible();

    // 5. The contributor leaves: an administrator transfers their content, without JavaScript.
    await admin.goto('/admin/users');
    await admin.getByRole('link', { name: 'Rami Writer' }).click();
    await admin.getByRole('link', { name: 'Content owned' }).click();
    await expect(admin.getByRole('heading', { name: '1 item' })).toBeVisible();
    const transfer = async () => {
        await admin.locator('#owner').selectOption({ label: 'Lina Reviewer' });
        await press(admin, admin.getByRole('button', { name: 'Transfer content' }));
    };
    await transfer();
    if (admin.url().includes('/sudo')) {
        await admin.locator('#password').fill(PASSWORD);
        await press(admin, admin.locator('button[type="submit"]').first());
        await transfer();
    }
    await expect(admin.getByText('1 item was transferred.')).toBeVisible();
    await expect(admin.getByText('This user owns no content.')).toBeVisible();

    // 6. Nothing is left to review; the plan is deleted.
    await admin.goto('/admin/ext/workflows/queue');
    await expect(admin.getByText('No review is in progress.')).toBeVisible();
    await admin.goto(plan + '/delete');
    await press(admin, admin.getByRole('button', { name: 'Delete plan' }));
    await expect(admin.getByText('The review plan was deleted.')).toBeVisible();
    await expect(admin.getByText('There are no review plans yet.')).toBeVisible();
});

test('the plan screens are accessible, and the form reports its errors and links to each field', async ({ page }) => {
    await signInWithKeyboard(page, 'admin@example.test', '/admin/ext/workflows/new');
    await expect(page).toHaveURL(/\/admin\/ext\/workflows\/new$/);
    await expect(page.locator('#type')).toBeVisible();
    await expectAccessible(page, 'workflows plan form (en)');
    await page.locator('#type').selectOption('post');
    await page.getByRole('button', { name: 'Save plan' }).first().click();
    const summary = page.locator('#error-summary');
    await expect(summary).toContainText('Choose at least one reviewer.');
    await expect(page.locator('#l-0-reviewers-error')).toBeVisible();
    await expectAccessible(page, 'workflows plan errors (en)');
    await summary.getByRole('link', { name: /Choose at least one reviewer/ }).click();
    await expect(page.locator('#l-0-reviewers')).toBeFocused();

    await page.locator('#l-0-reviewers').getByRole('checkbox', { name: 'Rami Writer' }).check();
    await page.getByRole('button', { name: 'Save plan' }).first().click();
    await expect(page.getByText('The review plan was saved.')).toBeVisible();
    await expect(page.getByText('These reviewers cannot publish items of this type')).toContainText('Rami Writer');
    await expectAccessible(page, 'workflows plan saved (en)');
    const plan = page.url();
    await page.goto('/admin/ext/workflows');
    await expectAccessible(page, 'workflows plans (en)');
    await page.goto(plan + '/delete');
    await expectAccessible(page, 'workflows delete (en)');
    await page.getByRole('button', { name: 'Delete plan' }).click();
    await expect(page.getByText('The review plan was deleted.')).toBeVisible();

    // The ownership screen of a user, in its JavaScript-on form.
    await page.goto('/admin/users');
    await page.getByRole('link', { name: 'Lina Reviewer' }).click();
    await page.getByRole('link', { name: 'Content owned' }).click();
    await expectAccessible(page, 'ownership transfer (en)');
});
