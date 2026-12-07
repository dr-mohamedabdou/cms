// Media picker (ADR-026). Media and gallery fields work without this script:
// they take UUIDs typed or pasted from the library. With it, a "Choose"
// button opens a dialog that searches the library and fills the field.

const base = document.documentElement.dataset.basePath ?? '';

function chip(title, thumb, tag) {
    const item = document.createElement(tag);
    item.className = 'media-chip d-inline-flex align-items-center gap-2 border rounded p-1';
    if (thumb) {
        const img = document.createElement('img');
        img.src = thumb;
        img.alt = '';
        img.className = 'media-chip-thumb';
        item.append(img);
    }
    const label = document.createElement('span');
    label.className = 'small text-break';
    label.dir = 'auto';
    label.textContent = title;
    item.append(label);
    return item;
}

function openPicker(button) {
    const field = button.closest('[data-media-field]');
    const input = document.getElementById(button.dataset.mediaChoose);
    if (!field || !input) {
        return;
    }
    const multiple = field.dataset.multiple === '1';
    const dialog = document.createElement('dialog');
    dialog.className = 'media-picker-dialog border rounded p-0';
    dialog.setAttribute('aria-labelledby', 'media-picker-title');
    const header = document.createElement('div');
    header.className = 'd-flex justify-content-between align-items-center border-bottom p-3';
    const heading = document.createElement('h2');
    heading.className = 'h5 m-0';
    heading.id = 'media-picker-title';
    heading.textContent = button.dataset.dialogTitle ?? button.textContent;
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'btn-close';
    close.setAttribute('aria-label', button.dataset.closeLabel ?? 'Close');
    close.addEventListener('click', () => dialog.close());
    header.append(heading, close);
    const body = document.createElement('div');
    body.className = 'p-3';
    body.setAttribute('aria-live', 'polite');
    dialog.append(header, body);
    document.body.append(dialog);
    dialog.addEventListener('close', () => {
        dialog.remove();
        button.focus();
    });

    const load = async (url) => {
        body.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, { credentials: 'same-origin' });
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const results = page.getElementById('media-picker-results');
            body.replaceChildren(results ? document.importNode(results, true) : document.createTextNode(String(response.status)));
            body.querySelectorAll('[data-pick]').forEach((pick) => { pick.hidden = false; });
            body.querySelector('input[type="search"]')?.focus();
        } finally {
            body.removeAttribute('aria-busy');
        }
    };

    body.addEventListener('submit', (event) => {
        const form = event.target;
        if (form instanceof HTMLFormElement && form.hasAttribute('data-picker-search')) {
            event.preventDefault();
            load(form.action + '?' + new URLSearchParams(new FormData(form)).toString());
        }
    });
    body.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const link = target?.closest('a.page-link');
        if (link) {
            event.preventDefault();
            load(link.href);
            return;
        }
        const pick = target?.closest('[data-pick]');
        if (!pick) {
            return;
        }
        const uuid = pick.dataset.pick;
        const preview = field.querySelector('[data-media-preview]');
        if (multiple) {
            const lines = input.value.split(/[\s,]+/).filter((line) => line !== '');
            if (!lines.includes(uuid)) {
                lines.push(uuid);
                preview?.append(chip(pick.dataset.pickTitle ?? uuid, pick.dataset.pickThumb, 'li'));
            }
            input.value = lines.join('\n');
        } else {
            input.value = uuid;
            preview?.replaceChildren(chip(pick.dataset.pickTitle ?? uuid, pick.dataset.pickThumb, 'span'));
        }
        input.dispatchEvent(new Event('input', { bubbles: true }));
        dialog.close();
    });

    dialog.showModal();
    const query = new URLSearchParams({ kind: button.dataset.kind ?? '', field: input.id });
    load(base + '/admin/media/picker?' + query.toString());
}

document.querySelectorAll('[data-media-choose]').forEach((button) => {
    button.hidden = false;
    button.addEventListener('click', () => openPicker(button));
});
