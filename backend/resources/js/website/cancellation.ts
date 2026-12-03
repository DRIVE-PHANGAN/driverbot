export function setupCustomerCancellation() {
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    document
        .querySelectorAll<HTMLDetailsElement>('[data-cancellation-confirm]')
        .forEach((details) => {
            const summary = details.querySelector('summary');
            const panel = details.querySelector<HTMLElement>(
                '[data-cancellation-panel]',
            );

            if (!summary || !panel || !('HTMLDialogElement' in window)) {
                return;
            }

            const heading = panel.querySelector('h3');
            const trigger = document.createElement('button');
            trigger.type = 'button';
            trigger.className = summary.className;
            trigger.textContent = summary.textContent;
            trigger.setAttribute('data-cancel-booking', '');
            trigger.setAttribute('aria-haspopup', 'dialog');
            const dialog = document.createElement('dialog');
            dialog.className = 'customer-cancel-dialog';
            dialog.setAttribute('data-cancel-confirmation', '');

            if (heading?.id) {
                dialog.setAttribute('aria-labelledby', heading.id);
            }

            dialog.append(panel);
            const dismiss = dialog.querySelector<HTMLButtonElement>(
                '[data-cancellation-dismiss]',
            );

            if (dismiss) {
                dismiss.hidden = false;
            }

            details.replaceWith(trigger, dialog);
            let closeTimer: ReturnType<typeof setTimeout> | undefined;
            let overflow = '';
            const close = () => {
                dialog.classList.remove('is-visible');
                clearTimeout(closeTimer);
                closeTimer = setTimeout(
                    () => dialog.close(),
                    reduced.matches ? 0 : 350,
                );
            };
            trigger.addEventListener('click', () => {
                clearTimeout(closeTimer);
                overflow = document.body.style.overflow;
                dialog.showModal();
                document.body.style.overflow = 'hidden';
                dismiss?.focus();
                requestAnimationFrame(() => dialog.classList.add('is-visible'));
            });
            dismiss?.addEventListener('click', close);
            dialog.addEventListener('cancel', (event) => {
                event.preventDefault();
                close();
            });
            dialog.addEventListener('click', (event) => {
                if (event.target !== dialog) {
                    return;
                }

                const box = dialog.getBoundingClientRect();

                if (
                    event.clientX < box.left ||
                    event.clientX > box.right ||
                    event.clientY < box.top ||
                    event.clientY > box.bottom
                ) {
                    close();
                }
            });
            dialog.addEventListener('close', () => {
                clearTimeout(closeTimer);
                dialog.classList.remove('is-visible');
                document.body.style.overflow = overflow;
                trigger.focus({ preventScroll: true });
            });
            dialog.querySelector('form')?.addEventListener('submit', () => {
                dialog
                    .querySelectorAll<HTMLButtonElement>(
                        'button[type="submit"]',
                    )
                    .forEach((button) => {
                        button.disabled = true;
                    });
            });
        });
}
