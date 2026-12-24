// The university module (ADR-043): the programme finder without JavaScript
// (text, code, a faculty with its departments, level, study mode and
// language), the deadlines block, a programme's page with its details,
// study plan and structured data, a course with its prerequisites, in
// English and Arabic, at a phone's width, checked with axe-core. The
// programmes come from seed.php; the settings screen is in admin.spec.js's
// sweep.
import { test, expect } from '@playwright/test';
import { expectAccessible, reflowProblem } from './helpers.js';

test.describe.configure({ timeout: 120_000 });

/** Titles in the finder's results, in order. */
function titles(page) {
    return page.locator('.university-finder-entry > a.fw-semibold');
}

/** Presses Enter on a control, as a keyboard user submits the form. */
async function submit(page, control) {
    await control.focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState();
}

test('a visitor finds a programme without JavaScript', async ({ browser }) => {
    const page = await (await browser.newContext({ javaScriptEnabled: false })).newPage();
    await page.goto('/study');
    await expect(titles(page)).toHaveText(['BSc Civil Engineering', 'BSc Surveying', 'Master of Business Administration']);
    await expect(page.getByRole('status').filter({ hasText: '3 programmes found.' })).toBeVisible();

    // The deadlines block lists open deadlines only, soonest first.
    const deadlines = page.locator('.university-deadlines');
    await expect(deadlines.locator('a.fw-semibold')).toHaveText(['Master of Business Administration', 'BSc Civil Engineering']);

    // A programme code finds that programme.
    const search = page.getByRole('search', { name: 'Find a programme' });
    const text = search.getByLabel('Programme name or code', { exact: true });
    await text.fill('bsc-ce');
    await submit(page, text);
    await expect(page).toHaveURL(/\/study\?q=bsc-ce/);
    await expect(titles(page)).toHaveText(['BSc Civil Engineering']);

    // A faculty includes its departments; a level, a mode and a language narrow it.
    await submit(page, page.getByRole('link', { name: 'Clear the search' }));
    await search.getByLabel('Faculty or department', { exact: true }).selectOption({ label: 'Faculty of Engineering' });
    await submit(page, search.getByRole('button', { name: 'Search' }));
    await expect(titles(page)).toHaveText(['BSc Civil Engineering', 'BSc Surveying']);
    await search.getByLabel('Language of instruction', { exact: true }).selectOption({ label: 'Arabic' });
    await submit(page, search.getByRole('button', { name: 'Search' }));
    await expect(titles(page)).toHaveText(['BSc Surveying']);
    await search.getByLabel('Faculty or department', { exact: true }).selectOption({ index: 0 });
    await search.getByLabel('Language of instruction', { exact: true }).selectOption({ index: 0 });
    await search.getByLabel('Study mode', { exact: true }).selectOption({ label: 'Evening' });
    await submit(page, search.getByRole('button', { name: 'Search' }));
    await expect(titles(page)).toHaveText(['Master of Business Administration']);
    await search.getByLabel('Study mode', { exact: true }).selectOption({ index: 0 });
    await search.getByLabel('Level', { exact: true }).selectOption({ label: 'Bachelor' });
    await submit(page, search.getByRole('button', { name: 'Search' }));
    await expect(titles(page)).toHaveText(['BSc Civil Engineering', 'BSc Surveying']);
});

test('a programme, its study plan and a course, in English and Arabic', async ({ browser }) => {
    const page = await (await browser.newContext()).newPage();
    await page.goto('/study');
    await expectAccessible(page, 'programme finder (en)');

    await page.goto('/programme/civil-engineering');
    const details = page.getByRole('region', { name: 'About this programme' });
    await expect(details).toContainText('BSC-CE');
    await expect(details).toContainText('4 years');
    await expect(details).toContainText('136 credit hours');
    await expect(details).toContainText('Science stream');
    await expect(page.getByRole('link', { name: /Apply now/ })).toHaveAttribute('href', 'https://apply.example.edu/civil');
    const plan = page.getByRole('region', { name: 'Study plan' });
    await expect(plan.getByRole('table', { name: 'Year 2' })).toContainText('CE 201');
    const structured = JSON.parse(await page.locator('script[type="application/ld+json"]').first().textContent());
    expect(structured['@graph'].some((node) => node['@type'] === 'EducationalOccupationalProgram' && node.identifier === 'BSC-CE' && node.timeToComplete === 'P4Y')).toBe(true);
    await expectAccessible(page, 'programme (en)');

    // A course from the plan, and its prerequisite.
    await plan.getByRole('link', { name: 'Statics' }).click();
    await expect(page).toHaveURL(/\/courses\/statics$/);
    const course = page.getByRole('region', { name: 'About this course' });
    await expect(course).toContainText('CE 201');
    await course.getByRole('link', { name: /Calculus I/ }).click();
    await expect(page).toHaveURL(/\/courses\/calculus-1$/);
    await expectAccessible(page, 'course (en)');

    // A passed deadline: a note and no apply link.
    await page.goto('/programme/surveying');
    await expect(page.getByText('The application deadline for this programme has passed.')).toBeVisible();
    await expect(page.getByRole('link', { name: /Apply now/ })).toHaveCount(0);

    await page.goto('/ar/' + encodeURIComponent('الدراسة'));
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(titles(page)).toHaveText(['بكالوريوس الهندسة المدنية']);
    await expect(page.getByRole('search', { name: 'البحث عن برنامج' })).toBeVisible();
    await expectAccessible(page, 'programme finder (ar)');
    await titles(page).first().click();
    await expect(page.getByRole('region', { name: 'عن هذا البرنامج' })).toContainText('BSC-CE');
    await expect(page.getByRole('region', { name: 'الخطة الدراسية' })).toContainText('MATH 101');
    await expectAccessible(page, 'programme (ar)');
});

test('programmes and courses fit a 320 pixel screen in both directions', async ({ browser }) => {
    const page = await (await browser.newContext({ viewport: { width: 320, height: 640 } })).newPage();
    for (const path of ['/study', '/ar/' + encodeURIComponent('الدراسة'), '/programme/civil-engineering', '/programme/mba', '/courses/statics', '/programme']) {
        await page.goto(path);
        expect(await reflowProblem(page, path), path).toBeNull();
    }
    await expectAccessible(page, 'programmes at 320 px');
});
