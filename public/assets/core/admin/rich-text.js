// Rich-text editing (ADR-032). Without this script a rich-text field is a
// textarea of inline markup. With it, the textarea is hidden and kept as the
// submitted value, and an editable region with a formatting toolbar edits the
// same markup: bold (Ctrl/⌘+B), italic (Ctrl/⌘+I), link (Ctrl/⌘+K) and
// "Edit as text", which shows the textarea again. Paste inserts plain text.
// Every change is written back as markup and read back (markup.js): a format
// the markup cannot hold is refused, so the region always shows what is saved.

import { isAllowedTarget, parse, serializeLossy } from './markup.js';

const BLOCK = new Set(['DIV', 'P', 'LI', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'BLOCKQUOTE', 'PRE']);
const isMac = /Mac|iP(hone|ad|od)/.test(navigator.platform ?? '');
let counter = 0;

/** The runs shown in the region ({ text, bold, italic, href }, "\n" for a line break). */
function domRuns(root) {
    const runs = [];
    const walk = (node, format) => {
        for (const child of node.childNodes) {
            if (child.nodeType === Node.TEXT_NODE) {
                runs.push({ text: child.data, ...format });
                continue;
            }
            if (!(child instanceof HTMLElement)) {
                continue;
            }
            if (child.tagName === 'BR') {
                // The last line break of the region only holds the caret on an empty line.
                if (!child.hasAttribute('data-filler') && child !== root.lastChild) {
                    runs.push({ text: '\n', bold: false, italic: false, href: null });
                }
                continue;
            }
            if (BLOCK.has(child.tagName) && runs.length > 0 && runs[runs.length - 1].text !== '\n') {
                runs.push({ text: '\n', bold: false, italic: false, href: null });
            }
            const next = { ...format };
            const weight = child.style.fontWeight;
            if (child.tagName === 'B' || child.tagName === 'STRONG' || weight === 'bold' || Number(weight) >= 600) {
                next.bold = true;
            } else if (weight === 'normal' || (weight !== '' && Number(weight) < 600)) {
                next.bold = false;
            }
            if (child.tagName === 'I' || child.tagName === 'EM' || child.style.fontStyle === 'italic') {
                next.italic = true;
            } else if (child.style.fontStyle === 'normal') {
                next.italic = false;
            }
            if (child.tagName === 'A') {
                next.href = child.getAttribute('href');
            }
            walk(child, next);
        }
    };
    walk(root, { bold: false, italic: false, href: null });

    return runs;
}

/** Shows runs in the region. */
function render(root, runs) {
    const nodes = [];
    for (const run of runs) {
        if (run.text === '\n') {
            nodes.push(document.createElement('br'));
            continue;
        }
        let node = document.createTextNode(run.text);
        if (run.href) {
            const a = document.createElement('a');
            a.setAttribute('href', run.href);
            a.append(node);
            node = a;
        }
        if (run.italic) {
            const em = document.createElement('em');
            em.append(node);
            node = em;
        }
        if (run.bold) {
            const strong = document.createElement('strong');
            strong.append(node);
            node = strong;
        }
        nodes.push(node);
    }
    // A trailing line break needs a second one to show the empty last line.
    if (runs.length > 0 && runs[runs.length - 1].text === '\n') {
        const filler = document.createElement('br');
        filler.setAttribute('data-filler', '');
        nodes.push(filler);
    }
    root.replaceChildren(...nodes);
}

function button(label, shortcut) {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'btn btn-sm btn-outline-secondary';
    b.textContent = label;
    if (shortcut) {
        const keys = (isMac ? '⌘' : 'Ctrl+') + shortcut;
        b.title = `${label} (${keys})`;
        b.setAttribute('aria-keyshortcuts', (isMac ? 'Meta+' : 'Control+') + shortcut);
    }
    b.tabIndex = -1;
    return b;
}

function enhance(wrapper) {
    const textarea = wrapper.querySelector('textarea');
    const labelEl = wrapper.querySelector('label');
    if (!textarea || textarea.readOnly || textarea.disabled) {
        return;
    }
    let t;
    try {
        t = JSON.parse(wrapper.dataset.richText ?? '{}');
    } catch {
        return;
    }
    const id = textarea.id || `rich-text-${++counter}`;
    if (labelEl && !labelEl.id) {
        labelEl.id = `${id}-label`;
    }

    const region = document.createElement('div');
    region.id = `${id}-editor`;
    region.className = 'form-control rich-text-area';
    region.contentEditable = 'true';
    region.setAttribute('role', 'textbox');
    region.setAttribute('aria-multiline', 'true');
    region.dir = textarea.getAttribute('dir') ?? 'auto';
    for (const attr of ['aria-describedby', 'aria-invalid', 'aria-required']) {
        if (textarea.hasAttribute(attr)) {
            region.setAttribute(attr, textarea.getAttribute(attr));
        }
    }
    if (labelEl) {
        region.setAttribute('aria-labelledby', labelEl.id);
        labelEl.addEventListener('click', (event) => {
            if (!region.hidden) {
                event.preventDefault();
                region.focus();
            }
        });
    }
    if (textarea.classList.contains('is-invalid')) {
        region.classList.add('is-invalid');
    }

    const toolbar = document.createElement('div');
    toolbar.className = 'rich-text-toolbar d-flex flex-wrap gap-1 mb-1';
    toolbar.setAttribute('role', 'toolbar');
    toolbar.setAttribute('aria-label', `${t.toolbar}: ${labelEl?.textContent?.replace(/\s*\*\s*$/, '').trim() ?? ''}`);
    toolbar.setAttribute('aria-controls', region.id);
    const bold = button(t.bold, 'B');
    bold.classList.add('fw-bold');
    bold.setAttribute('aria-pressed', 'false');
    const italic = button(t.italic, 'I');
    italic.classList.add('fst-italic');
    italic.setAttribute('aria-pressed', 'false');
    const link = button(t.link, 'K');
    const unlink = button(t.unlink);
    const asText = button(t.text);
    asText.setAttribute('aria-pressed', 'false');
    asText.classList.add('ms-auto');
    const formatButtons = [bold, italic, link, unlink];
    toolbar.append(...formatButtons, asText);
    bold.tabIndex = 0;

    const status = document.createElement('div');
    status.className = 'visually-hidden';
    status.setAttribute('role', 'status');

    textarea.before(toolbar);
    textarea.after(region, status);
    textarea.hidden = true;
    textarea.dataset.richEditor = region.id;
    render(region, parse(textarea.value));

    let savedRange = null;
    let lossy = false;
    const announce = (message) => {
        status.textContent = '';
        window.setTimeout(() => { status.textContent = message; }, 50);
    };
    const sync = () => {
        const result = serializeLossy(domRuns(region));
        lossy = !result.exact;
        if (textarea.value !== result.markup) {
            textarea.value = result.markup;
        }
    };
    const restoreSelection = () => {
        region.focus();
        if (savedRange) {
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(savedRange);
        }
    };
    const anchorAtSelection = () => {
        const selection = window.getSelection();
        const node = selection && selection.rangeCount > 0 ? selection.getRangeAt(0).commonAncestorContainer : null;
        const element = node instanceof Element ? node : node?.parentElement;
        const a = element?.closest('a');
        return a && region.contains(a) ? a : null;
    };
    const updateState = () => {
        bold.setAttribute('aria-pressed', String(document.queryCommandState('bold')));
        italic.setAttribute('aria-pressed', String(document.queryCommandState('italic')));
        unlink.setAttribute('aria-disabled', String(anchorAtSelection() === null));
    };

    // Runs a change, then keeps it only if the markup holds it exactly.
    const change = (action) => {
        const before = textarea.value;
        restoreSelection();
        action();
        const result = serializeLossy(domRuns(region));
        if (!result.exact) {
            render(region, parse(before));
            textarea.value = before;
            announce(t.refused);
            return;
        }
        textarea.value = result.markup;
        lossy = false;
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
        updateState();
    };
    const format = (command) => change(() => {
        document.execCommand('styleWithCSS', false, false);
        document.execCommand(command);
    });
    const removeLink = () => {
        restoreSelection();
        const a = anchorAtSelection();
        if (!a) {
            announce(t.no_link);
            return;
        }
        change(() => {
            a.replaceWith(...a.childNodes);
        });
    };

    const openLinkDialog = () => {
        restoreSelection();
        const selection = window.getSelection();
        const range = selection.rangeCount > 0 ? selection.getRangeAt(0).cloneRange() : null;
        if (!range || !region.contains(range.commonAncestorContainer)) {
            return;
        }
        const existing = anchorAtSelection();
        const needsText = !existing && range.collapsed;

        const dialog = document.createElement('dialog');
        dialog.className = 'rich-text-dialog border rounded p-0';
        dialog.setAttribute('aria-labelledby', `${id}-link-title`);
        const form = document.createElement('form');
        form.className = 'p-3';
        form.noValidate = true;
        const heading = document.createElement('h2');
        heading.className = 'h5 mb-3';
        heading.id = `${id}-link-title`;
        heading.textContent = t.dialog;
        form.append(heading);

        const field = (name, labelText, value, hint) => {
            const group = document.createElement('div');
            group.className = 'mb-3';
            const fieldLabel = document.createElement('label');
            fieldLabel.className = 'form-label';
            fieldLabel.htmlFor = `${id}-link-${name}`;
            fieldLabel.textContent = labelText;
            const input = document.createElement('input');
            input.type = 'text';
            input.className = 'form-control';
            input.id = `${id}-link-${name}`;
            input.value = value;
            input.autocomplete = 'off';
            const error = document.createElement('div');
            error.className = 'invalid-feedback';
            error.id = `${input.id}-error`;
            const described = [error.id];
            group.append(fieldLabel, input);
            if (hint) {
                const help = document.createElement('div');
                help.className = 'form-text';
                help.id = `${input.id}-hint`;
                help.textContent = hint;
                described.unshift(help.id);
                group.append(help);
            }
            input.setAttribute('aria-describedby', described.join(' '));
            group.append(error);
            form.append(group);
            const invalid = (message) => {
                error.textContent = message;
                input.classList.toggle('is-invalid', message !== '');
                if (message) {
                    input.setAttribute('aria-invalid', 'true');
                } else {
                    input.removeAttribute('aria-invalid');
                }
            };
            return { input, invalid };
        };
        const target = field('target', t.target, existing?.getAttribute('href') ?? '', t.target_hint);
        target.input.dir = 'ltr';
        target.input.inputMode = 'url';
        target.input.spellcheck = false;
        const text = needsText ? field('text', t.label, '', '') : null;

        const actions = document.createElement('div');
        actions.className = 'd-flex flex-wrap gap-2';
        const apply = document.createElement('button');
        apply.type = 'submit';
        apply.className = 'btn btn-primary';
        apply.textContent = t.apply;
        actions.append(apply);
        if (existing) {
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-outline-danger';
            remove.textContent = t.remove;
            remove.addEventListener('click', () => {
                dialog.close();
                change(() => existing.replaceWith(...existing.childNodes));
            });
            actions.append(remove);
        }
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'btn btn-outline-secondary';
        cancel.textContent = t.cancel;
        cancel.addEventListener('click', () => dialog.close());
        actions.append(cancel);
        form.append(actions);
        dialog.append(form);
        document.body.append(dialog);

        form.addEventListener('submit', (event) => {
            event.preventDefault();
            const href = target.input.value.trim();
            const label = text ? text.input.value.replace(/\s+/g, ' ').trim() : '';
            target.invalid(isAllowedTarget(href) ? '' : t.invalid);
            text?.invalid(label !== '' ? '' : t.label_missing);
            const firstInvalid = form.querySelector('[aria-invalid="true"]');
            if (firstInvalid) {
                firstInvalid.focus();
                return;
            }
            dialog.close();
            savedRange = range;
            change(() => {
                if (existing) {
                    existing.setAttribute('href', href);
                } else if (text) {
                    const a = document.createElement('a');
                    a.setAttribute('href', href);
                    a.textContent = label;
                    range.insertNode(a);
                    const after = document.createRange();
                    after.setStartAfter(a);
                    after.collapse(true);
                    window.getSelection().removeAllRanges();
                    window.getSelection().addRange(after);
                } else {
                    document.execCommand('createLink', false, href);
                }
            });
        });
        dialog.addEventListener('close', () => {
            dialog.remove();
            // "close" comes after the change has already put the caret back,
            // and perhaps after more typing: only restore if focus is elsewhere.
            if (!region.contains(document.activeElement)) {
                restoreSelection();
            }
        });
        dialog.showModal();
        target.input.focus();
    };

    const setTextMode = (on) => {
        asText.setAttribute('aria-pressed', String(on));
        formatButtons.forEach((b) => { b.hidden = on; });
        if (on) {
            sync();
            region.hidden = true;
            textarea.hidden = false;
            asText.tabIndex = 0;
            textarea.focus();
        } else {
            render(region, parse(textarea.value));
            textarea.hidden = true;
            region.hidden = false;
            asText.tabIndex = -1;
            bold.tabIndex = 0;
            region.focus();
        }
    };

    // Toolbar: one tab stop; arrow keys move between buttons (ARIA toolbar pattern).
    toolbar.addEventListener('mousedown', (event) => {
        if (event.target instanceof HTMLButtonElement && event.target !== asText) {
            event.preventDefault(); // keep the selection in the region
        }
    });
    toolbar.addEventListener('keydown', (event) => {
        const buttons = [...toolbar.querySelectorAll('button')].filter((b) => !b.hidden);
        const index = buttons.indexOf(document.activeElement);
        if (index < 0) {
            return;
        }
        const rtl = getComputedStyle(toolbar).direction === 'rtl';
        const step = { ArrowRight: rtl ? -1 : 1, ArrowLeft: rtl ? 1 : -1 }[event.key];
        let next = null;
        if (step) {
            next = buttons[(index + step + buttons.length) % buttons.length];
        } else if (event.key === 'Home') {
            next = buttons[0];
        } else if (event.key === 'End') {
            next = buttons[buttons.length - 1];
        }
        if (next) {
            event.preventDefault();
            buttons.forEach((b) => { b.tabIndex = -1; });
            next.tabIndex = 0;
            next.focus();
        }
    });
    toolbar.addEventListener('click', (event) => {
        const b = event.target instanceof Element ? event.target.closest('button') : null;
        if (!b) {
            return;
        }
        if (b === bold) {
            format('bold');
        } else if (b === italic) {
            format('italic');
        } else if (b === link) {
            openLinkDialog();
        } else if (b === unlink) {
            removeLink();
        } else if (b === asText) {
            setTextMode(asText.getAttribute('aria-pressed') !== 'true');
        }
    });

    region.addEventListener('keydown', (event) => {
        if (!(isMac ? event.metaKey : event.ctrlKey) || event.altKey || event.shiftKey) {
            return;
        }
        const key = event.key.toLowerCase();
        const actions = { b: () => format('bold'), i: () => format('italic'), k: openLinkDialog };
        if (actions[key]) {
            event.preventDefault();
            savedRange = window.getSelection().rangeCount > 0 ? window.getSelection().getRangeAt(0).cloneRange() : null;
            actions[key]();
        }
    });
    region.addEventListener('beforeinput', (event) => {
        if (event.inputType === 'insertParagraph') {
            event.preventDefault();
            if (!document.execCommand('insertLineBreak')) {
                document.execCommand('insertHTML', false, '<br>');
            }
        } else if (event.inputType === 'formatBold' || event.inputType === 'formatItalic') {
            event.preventDefault();
            format(event.inputType === 'formatBold' ? 'bold' : 'italic');
        } else if (event.inputType.startsWith('format') || event.inputType === 'insertFromDrop') {
            event.preventDefault();
        }
    });
    region.addEventListener('paste', (event) => {
        event.preventDefault();
        const text = (event.clipboardData?.getData('text/plain') ?? '').replace(/\r\n?/g, '\n');
        text.split('\n').forEach((line, i) => {
            if (i > 0) {
                document.execCommand('insertLineBreak');
            }
            if (line !== '') {
                document.execCommand('insertText', false, line);
            }
        });
    });
    region.addEventListener('drop', (event) => event.preventDefault());
    region.addEventListener('input', sync);
    region.addEventListener('focusout', () => {
        // Show what will be saved if typing left formatting the markup cannot hold.
        if (lossy) {
            render(region, parse(textarea.value));
            lossy = false;
            announce(t.simplified);
        }
    });
    document.addEventListener('selectionchange', () => {
        const selection = window.getSelection();
        if (selection && selection.rangeCount > 0 && region.contains(selection.anchorNode)) {
            savedRange = selection.getRangeAt(0).cloneRange();
            updateState();
        }
    });
    // A link in the region is text to edit, not a way off the page.
    region.addEventListener('click', (event) => {
        if (event.target instanceof Element && event.target.closest('a')) {
            event.preventDefault();
        }
    });
}

document.querySelectorAll('[data-rich-text]').forEach(enhance);
