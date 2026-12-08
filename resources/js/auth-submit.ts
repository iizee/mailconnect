for (const form of document.querySelectorAll<HTMLFormElement>('form[data-pending-submit]')) {
    const button = form.querySelector<HTMLButtonElement>('[data-submit-button]');
    const idleLabel = form.querySelector<HTMLElement>('[data-submit-idle]');
    const pendingLabel = form.querySelector<HTMLElement>('[data-submit-pending]');
    const status = form.querySelector<HTMLElement>('[data-submit-status]');

    if (!button || !idleLabel || !pendingLabel || !status) {
        continue;
    }

    const setPending = (pending: boolean) => {
        button.disabled = pending;
        idleLabel.hidden = pending;
        pendingLabel.hidden = !pending;
        status.textContent = pending ? pendingLabel.textContent?.trim() ?? '' : '';
    };

    setPending(false);

    form.addEventListener('submit', (event) => {
        if (button.disabled) {
            event.preventDefault();
            return;
        }

        if (!event.defaultPrevented) {
            setPending(true);
        }
    });

    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            setPending(false);
        }
    });
}
