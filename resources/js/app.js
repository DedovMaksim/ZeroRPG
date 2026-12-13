document.addEventListener('submit', (event) => {
    const form = event.target;
    const status = form.querySelector('[data-game-status]');
    if (!status || event.defaultPrevented) return;

    if (form.dataset.gamePending) {
        event.preventDefault();
        return;
    }

    form.dataset.gamePending = 'true';
    form.setAttribute('aria-busy', 'true');
    status.hidden = false;

    if (event.submitter) {
        event.submitter.dataset.gamePendingButton = 'true';
        event.submitter.disabled = true;
    }
});

window.addEventListener('pageshow', () => {
    document.querySelectorAll('form[data-game-pending]').forEach((form) => {
        delete form.dataset.gamePending;
        form.removeAttribute('aria-busy');
        form.querySelector('[data-game-status]').hidden = true;
        form.querySelectorAll('[data-game-pending-button]').forEach((button) => {
            delete button.dataset.gamePendingButton;
            button.disabled = false;
        });
    });
});
