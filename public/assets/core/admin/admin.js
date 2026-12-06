// Admin shell enhancements (ADR-024). Every action also works without this script.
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
}
