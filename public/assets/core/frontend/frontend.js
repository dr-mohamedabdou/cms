// Core frontend behaviour (ADR-027): disclosure menus. Without script every
// submenu stays visible, so nothing depends on this file.
document.documentElement.classList.replace('no-js', 'js');

const closeAll = (except) => {
    document.querySelectorAll('.menu-toggle[aria-expanded="true"]').forEach((button) => {
        if (button !== except && !button.parentElement.contains(except)) {
            button.setAttribute('aria-expanded', 'false');
        }
    });
};

document.querySelectorAll('.menu .menu-toggle').forEach((button) => {
    button.hidden = false;
    button.addEventListener('click', () => {
        const open = button.getAttribute('aria-expanded') === 'true';
        closeAll(button);
        button.setAttribute('aria-expanded', open ? 'false' : 'true');
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') {
        return;
    }
    const open = event.target instanceof Element ? event.target.closest('.has-children')?.querySelector(':scope > .menu-toggle[aria-expanded="true"]') : null;
    closeAll(null);
    open?.focus();
});

document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element) || !event.target.closest('.menu')) {
        closeAll(null);
    }
});
