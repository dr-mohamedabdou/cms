import { createHmac } from 'node:crypto';
import { expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

export const PASSWORD = 'quiet lantern orchard 42';

/** WCAG 2.0, 2.1 and 2.2 A and AA rules. */
const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22a', 'wcag22aa'];

/**
 * Runs axe-core on the current page and fails on any serious or critical
 * violation (the Phase 5 exit criterion), listing each one.
 */
export async function expectAccessible(page, label, include = null) {
    const blocking = await seriousViolations(page, label, include);
    expect(blocking, blocking.join('\n')).toEqual([]);
}

/**
 * The serious and critical axe-core violations on the page (or only inside
 * the include selector, e.g. an open modal panel), described.
 */
export async function seriousViolations(page, label, include = null) {
    // Colours read mid-transition (a button fading after focus returns to it)
    // are neither the start nor the end state: wait for animations to finish.
    await page.waitForFunction(() => document.getAnimations().every((a) => a.playState !== 'running'));
    const builder = new AxeBuilder({ page }).withTags(TAGS);
    if (include !== null) {
        builder.include(include);
    }
    const results = await builder.analyze();
    return results.violations
        .filter((v) => v.impact === 'serious' || v.impact === 'critical')
        .map((v) => `${label}: [${v.impact}] ${v.id}: ${v.help}\n    ${v.nodes.slice(0, 5).map((n) => `${n.target.join(' ')} ${n.any[0]?.message ?? ''}`).join('\n    ')}`);
}

/**
 * Presses Tab (or Shift+Tab) until the element matching the locator has
 * focus, as a keyboard user would. Fails if it is not reachable.
 */
export async function tabTo(page, locator, { backwards = false, max = 80 } = {}) {
    const target = await locator.elementHandle();
    for (let i = 0; i < max; i++) {
        await page.keyboard.press(backwards ? 'Shift+Tab' : 'Tab');
        if (await target.evaluate((el) => el === document.activeElement)) {
            await expect(locator).toBeFocused();
            return;
        }
    }
    throw new Error(`Not reachable with the keyboard: ${locator}`);
}

/** RFC 6238 code (SHA-1, 6 digits, 30 s) for a base32 secret, possibly spaced. */
export function totp(secret, time = Date.now()) {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    let bits = '';
    for (const char of secret.replace(/[\s=]/g, '').toUpperCase()) {
        bits += alphabet.indexOf(char).toString(2).padStart(5, '0');
    }
    const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(time / 1000 / 30)));
    const hmac = createHmac('sha1', key).update(counter).digest();
    const offset = hmac[hmac.length - 1] & 0x0f;
    const value = (hmac.readUInt32BE(offset) & 0x7fffffff) % 1_000_000;
    return String(value).padStart(6, '0');
}

/** Signs in with the keyboard only: the email field has focus on load. */
export async function signInWithKeyboard(page, email, next = '/admin') {
    await page.goto(next);
    await expect(page).toHaveURL(/\/login/);
    await expect(page.locator('#email')).toBeFocused();
    await page.keyboard.type(email);
    await page.keyboard.press('Tab');
    await expect(page.locator('#password')).toBeFocused();
    await page.keyboard.type(PASSWORD);
    await page.keyboard.press('Enter');
}
