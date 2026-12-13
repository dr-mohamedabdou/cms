// Inline markup of rich-text fields (ADR-025, ADR-032), shared by the rich-text
// editor and its tests. A port of Cms\Content\Markup\InlineMarkup: `**bold**`,
// `*italic*`, `[text](target)` and line breaks; a backslash escapes `*`, `[`,
// `]` and itself. tests/Fixtures/inline-markup-corpus.json keeps both in step.
//
// The editor works on "runs": [{ text, bold, italic, href }], where a line
// break is a run of its own ("\n", no formatting). serialize() writes runs as
// markup and returns null when no markup gives back exactly those runs.

const MAX_TARGET_BYTES = 2048;
// PHP's /u patterns use Unicode classes (PCRE2 UCP): \w is a letter, a number or "_".
const WORD = '[\\p{L}\\p{N}_]';
const LINK = /\[([^\[\]\n]{1,500})\]\(([^()\s]{1,2048})\)/gu;
const BOLD = /\*\*(?=\S)([^\n]+?)(?<=\S)\*\*/gu;
const ITALIC = new RegExp(`(?<![\\*${WORD.slice(1, -1)}])\\*(?=[^\\s\\*])([^\\n]+?)(?<=[^\\s\\*])\\*(?![\\*${WORD.slice(1, -1)}])`, 'gu');
const ESCAPES = { '\\\\': '\u{E010}', '\\*': '\u{E011}', '\\[': '\u{E012}', '\\]': '\u{E013}' };
const UNESCAPES = { '\u{E010}': '\\', '\u{E011}': '*', '\u{E012}': '[', '\u{E013}': ']' };
const ENTITIES = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&apos;' };
const DECODE = { '&amp;': '&', '&lt;': '<', '&gt;': '>', '&quot;': '"', '&apos;': "'" };

const escapeHtml = (text) => text.replace(/[&<>"']/g, (c) => ENTITIES[c]);
const decodeHtml = (html) => html.replace(/&(?:amp|lt|gt|quot|apos);/g, (e) => DECODE[e]);

/** Whether a link target is allowed (InlineMarkup::isAllowedTarget). */
export function isAllowedTarget(target) {
    if (target === '' || new TextEncoder().encode(target).length > MAX_TARGET_BYTES || /[\x00-\x20\x7F]/.test(target)) {
        return false;
    }
    if (target[0] === '#') {
        return true;
    }
    if (target[0] === '/') {
        return !target.startsWith('//') && !target.includes('\\');
    }
    if (/^https?:\/\//i.test(target)) {
        return /^https?:\/\/[\p{L}\p{N}](?:[\p{L}\p{N}.\-]*[\p{L}\p{N}])?(?::\p{Nd}{1,5})?(?:[\/?#]\S*)?$/iu.test(target);
    }
    if (/^mailto:[^\t\n\v\f\r @]+@[^\t\n\v\f\r @]+$/i.test(target)) {
        return true;
    }

    return /^tel:\+?[0-9().\- ]{3,32}$/i.test(target);
}

// Nests strong and em properly (InlineMarkup::balance): a tag closed out of
// order closes the tags opened inside it and opens them again after it.
function balance(html) {
    const open = [];
    html = html.replace(/<(\/?)(strong|em)>/g, (whole, slash, tag) => {
        if (slash === '') {
            open.push(tag);
            return whole;
        }
        const reopen = [];
        let out = '';
        while (open.length > 0 && open[open.length - 1] !== tag) {
            const inner = open.pop();
            out += `</${inner}>`;
            reopen.push(inner);
        }
        open.pop();
        out += whole;
        for (const inner of reopen.reverse()) {
            out += `<${inner}>`;
            open.push(inner);
        }
        return out;
    });

    return html.replace(/<(strong|em)><\/\1>/g, '');
}

const emphasis = (html) => html.replace(BOLD, '<strong>$1</strong>').replace(ITALIC, '<em>$1</em>');

/** The HTML of a markup text (InlineMarkup::toHtml). */
export function toHtml(text) {
    text = text.replace(/\r\n?/g, '\n').replace(/[\u{E000}-\u{E01F}]/gu, '');
    text = text.replace(/\\[\\*\[\]]/g, (pair) => ESCAPES[pair]);
    let html = escapeHtml(text);
    const links = [];
    html = html.replace(LINK, (whole, label, rawTarget) => {
        const target = decodeHtml(rawTarget);
        if (!isAllowedTarget(target)) {
            return whole;
        }
        links.push(`<a href="${escapeHtml(target)}">${emphasis(label)}</a>`);

        return `\u{E000}${links.length - 1}\u{E001}`;
    });
    html = emphasis(html);
    html = html.replace(/\u{E000}(\d+)\u{E001}/gu, (m, i) => links[Number(i)] ?? '');
    html = balance(html);
    html = html.replace(/\n/g, '<br>\n');

    return html.replace(/[\u{E010}-\u{E013}]/gu, (c) => UNESCAPES[c]);
}

/** Runs from the HTML that toHtml() writes. Tags may be badly nested; each only switches its format. */
export function htmlToRuns(html) {
    const runs = [];
    const state = { bold: 0, italic: 0, href: null };
    for (const [token] of html.matchAll(/<br>\n|<\/?(?:strong|em)>|<a href="[^"]*">|<\/a>|[^<]+/g)) {
        if (token === '<br>\n') {
            runs.push({ text: '\n', bold: false, italic: false, href: null });
        } else if (token === '<strong>' || token === '</strong>') {
            state.bold += token[1] === '/' ? -1 : 1;
        } else if (token === '<em>' || token === '</em>') {
            state.italic += token[1] === '/' ? -1 : 1;
        } else if (token.startsWith('<a ')) {
            state.href = decodeHtml(token.slice(9, -2));
        } else if (token === '</a>') {
            state.href = null;
        } else {
            runs.push({ text: decodeHtml(token), bold: state.bold > 0, italic: state.italic > 0, href: state.href });
        }
    }

    return normalize(runs);
}

/** The runs of a markup text. */
export const parse = (text) => htmlToRuns(toHtml(text));

const isSpace = (c) => /\s/u.test(c);

/**
 * The canonical form of runs: line breaks unformatted, no formatting on the
 * white space at the edges of a bold or italic stretch (markup cannot hold
 * it), characters the markup drops removed, and equal neighbours merged.
 */
export function normalize(runs) {
    const chars = [];
    for (const run of runs) {
        for (const c of run.text.replace(/\r\n?/g, '\n').replace(/[\u{E000}-\u{E01F}]/gu, '')) {
            chars.push(c === '\n' ? { c, bold: false, italic: false, href: null } : { c, bold: !!run.bold, italic: !!run.italic, href: run.href || null });
        }
    }
    for (const key of ['bold', 'italic']) {
        let start = 0;
        while (start < chars.length) {
            if (!chars[start][key]) {
                start++;
                continue;
            }
            let end = start;
            while (end < chars.length && chars[end][key]) {
                end++;
            }
            for (let i = start; i < end && isSpace(chars[i].c); i++) {
                chars[i][key] = false;
            }
            for (let i = end - 1; i >= start && isSpace(chars[i].c); i--) {
                chars[i][key] = false;
            }
            start = end;
        }
    }
    const merged = [];
    for (const { c, bold, italic, href } of chars) {
        const last = merged[merged.length - 1];
        if (last && c !== '\n' && last.text !== '\n' && last.bold === bold && last.italic === italic && last.href === href) {
            last.text += c;
        } else {
            merged.push({ text: c, bold, italic, href });
        }
    }

    return merged;
}

const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const fullEscape = (text) => text.replace(/[\\*\[\]]/g, '\\$&');

function write(runs, escape, open = {}) {
    let out = '';
    let i = 0;
    while (i < runs.length) {
        const run = runs[i];
        const candidates = ['href', 'bold', 'italic'].filter((key) => run[key] && !open[key]);
        if (candidates.length === 0) {
            out += escape(run.text);
            i++;
            continue;
        }
        // Open the format that lasts longest here, so it encloses the others.
        let best = candidates[0];
        let bestEnd = i;
        for (const key of candidates) {
            let j = i;
            while (j < runs.length && (key === 'href' ? runs[j].href === run.href : runs[j][key])) {
                j++;
            }
            if (j > bestEnd) {
                best = key;
                bestEnd = j;
            }
        }
        const inner = write(runs.slice(i, bestEnd), escape, { ...open, [best]: true });
        out += best === 'bold' ? `**${inner}**` : best === 'italic' ? `*${inner}*` : `[${inner}](${run.href})`;
        i = bestEnd;
    }

    return out;
}

/**
 * Markup for runs, or null when none gives them back exactly (for example
 * bold and italic over the same words, or a link with an invalid target).
 * Text is escaped only where it has to be.
 */
export function serialize(runs) {
    const target = normalize(runs);
    for (const escape of [(text) => text, fullEscape]) {
        const markup = write(target, escape);
        if (same(parse(markup), target)) {
            return markup;
        }
    }

    return null;
}

/** The plain text of runs, with escapes everywhere: always valid markup, used when serialize() fails. */
export const plainMarkup = (runs) => normalize(runs).map((run) => fullEscape(run.text)).join('');

/**
 * Markup for runs that keeps as much formatting as it can: exact if possible,
 * then without italic where bold covers it too, then without links, then
 * plain text. `exact` says whether nothing was lost.
 */
export function serializeLossy(runs) {
    const exact = serialize(runs);
    if (exact !== null) {
        return { markup: exact, exact: true };
    }
    const steps = [
        (r) => ({ ...r, italic: r.italic && !r.bold }),
        (r) => ({ ...r, italic: false }),
        (r) => ({ ...r, italic: false, href: null }),
    ];
    for (const step of steps) {
        const markup = serialize(runs.map(step));
        if (markup !== null) {
            return { markup, exact: false };
        }
    }

    return { markup: plainMarkup(runs), exact: false };
}
