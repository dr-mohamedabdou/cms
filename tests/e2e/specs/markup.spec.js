// The editor's markup module (public/assets/core/admin/markup.js, ADR-032)
// against the corpus shared with InlineMarkupTest: the same HTML as the
// server, and markup that comes back from the editor saying the same thing.
import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { isAllowedTarget, parse, serialize, serializeLossy, toHtml } from '../../../public/assets/core/admin/markup.js';

const corpus = JSON.parse(readFileSync(fileURLToPath(new URL('../../Fixtures/markup/inline-markup-corpus.json', import.meta.url)), 'utf8'));

test('markup.js turns the shared corpus into the same HTML as the server', () => {
    expect(corpus.length).toBeGreaterThan(30);
    for (const { markup, html } of corpus) {
        expect(toHtml(markup), markup).toBe(html);
    }
});

test('the editor gives the markup back unchanged, or saying exactly the same', () => {
    for (const { markup, canonical } of corpus) {
        const runs = parse(markup);
        const written = serialize(runs);
        expect(written, markup).not.toBeNull();
        expect(parse(written), markup).toEqual(runs);
        if (canonical) {
            expect(written, markup).toBe(markup);
        }
    }
});

test('formatting the markup cannot hold is reported, and the lossy form keeps the rest', () => {
    const runs = [
        { text: 'ab', bold: false, italic: false, href: null },
        { text: 'c', bold: false, italic: true, href: null },
        { text: 'd and ', bold: false, italic: false, href: null },
        { text: 'kept', bold: true, italic: false, href: null },
    ];
    expect(serialize(runs)).toBeNull();
    expect(serializeLossy(runs)).toEqual({ markup: 'abcd and **kept**', exact: false });
    expect(serialize([{ text: 'x', bold: false, italic: false, href: 'javascript:alert(1)' }])).toBeNull();
    expect(isAllowedTarget('https://مثال.مصر/صفحة')).toBe(true);
    expect(isAllowedTarget('//evil.example')).toBe(false);
    expect(isAllowedTarget('tel:+20-2-1234')).toBe(true);
    expect(isAllowedTarget('tel:+20 2 1234')).toBe(false);
});
