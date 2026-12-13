// Admin shell enhancements (ADR-024). Every action also works without this script.
import './media-picker.js';
import './rich-text.js';
import './block-drag.js';

document.documentElement.classList.remove('no-js');

// Forms with data-confirm ask before submitting (e.g. suspending a user).
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (form instanceof HTMLFormElement && form.dataset.confirm && !window.confirm(form.dataset.confirm)) {
        event.preventDefault();
    }
});

// Move focus to the error summary so screen-reader and keyboard users hear it first.
const summary = document.getElementById('error-summary');
if (summary) {
    summary.focus();
    // Links in the summary move focus to the field they name, not just scroll to it.
    summary.addEventListener('click', (event) => {
        const link = event.target instanceof Element ? event.target.closest('a[href^="#"]') : null;
        let field = link ? document.getElementById(decodeURIComponent(link.getAttribute('href').slice(1))) : null;
        // A rich-text field's textarea is hidden behind its editor (rich-text.js).
        if (field?.hidden && field.dataset.richEditor) {
            field = document.getElementById(field.dataset.richEditor) ?? field;
        }
        if (field) {
            event.preventDefault();
            if (!field.matches('input, select, textarea, button, [tabindex]')) {
                field.setAttribute('tabindex', '-1');
            }
            field.focus();
            field.scrollIntoView({ block: 'center' });
        }
    });
}

// Editors (content, field groups): buttons that add, move or remove blocks
// re-render the page; move focus to the element the server names, and warn
// before leaving a form with changes that are not saved.
const editor = document.querySelector('form[data-editor]');
if (editor) {
    const target = editor.dataset.focus ? document.getElementById(editor.dataset.focus) : null;
    if (target && !summary) {
        target.focus();
        target.scrollIntoView({ block: 'center' });
    }
    let dirty = editor.hasAttribute('data-unsaved');
    let submitting = false;
    editor.addEventListener('input', () => { dirty = true; });
    editor.addEventListener('change', () => { dirty = true; });
    editor.addEventListener('submit', () => { submitting = true; });
    window.addEventListener('beforeunload', (event) => {
        if (dirty && !submitting) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
}
