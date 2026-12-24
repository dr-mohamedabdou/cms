// The advanced SEO module (ADR-041): a page of questions with its FAQPage
// structured data, in both directions and at a phone's width, checked with
// axe-core. The admin side runs in signed-in sessions that other specs
// already open, since every sign-in counts towards the login limit of one
// address: the report, canonical addresses and redirect import in
// admin.spec.js, the Arabic report in editor.spec.js. The pages come from
// seed.php.
import { test, expect } from '@playwright/test';
import { expectAccessible } from './helpers.js';

test.describe.configure({ timeout: 120_000 });

const QUESTIONS_AR = '/ar/' + encodeURIComponent('الأسئلة-الشائعة');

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
