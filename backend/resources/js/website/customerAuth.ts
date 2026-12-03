export function setupCustomerBotLogin(
    doc: Document = document,
    win: Window = window,
) {
    const root = doc.querySelector<HTMLElement>('[data-customer-bot-login]');

    if (!root) {
        return;
    }

    const status = root.querySelector<HTMLElement>('[data-bot-status]')!;
    const form = root.querySelector<HTMLFormElement>('[data-bot-consume]')!;
    const button = form.querySelector<HTMLButtonElement>('button')!;
    const deadline = Date.now() + Number(root.dataset.expiresIn) * 1000;
    let busy = false,
        finished = false,
        submitting = false,
        errors = 0;
    let next: ReturnType<typeof setTimeout> | undefined;
    let active: AbortController | undefined;
    button.disabled = true;
    form.hidden = true;
    const stop = () => {
        finished = true;
        clearTimeout(next);
        active?.abort();
    };
    const expired = () => {
        stop();
        root.dataset.state = 'expired';
        status.textContent = root.dataset.expiredMessage || '';
    };
    const schedule = (delay: number) => {
        clearTimeout(next);

        if (!finished) {
            next = setTimeout(
                poll,
                Math.min(delay, Math.max(0, deadline - Date.now())),
            );
        }
    };
    form.addEventListener('submit', (event) => {
        if (submitting || root.dataset.state !== 'ready') {
            event.preventDefault();

            return;
        }

        submitting = true;
        button.disabled = true;
        form.setAttribute('aria-busy', 'true');
    });
    const confirm = () => {
        stop();
        root.dataset.state = 'ready';
        status.textContent = root.dataset.readyMessage || '';
        form.hidden = false;
        button.disabled = false;

        try {
            form.requestSubmit();
        } catch {
            // A blocked navigation leaves a real, keyboard-accessible POST fallback.
            submitting = false;
            button.disabled = false;
            form.removeAttribute('aria-busy');
            button.focus();
        }
    };
    const poll = async () => {
        if (finished || busy) {
            return;
        }

        if (Date.now() >= deadline) {
            expired();

            return;
        }

        if (doc.hidden) {
            schedule(2000);

            return;
        }

        busy = true;
        let delay = 2000;
        active = new AbortController();
        const timeout = setTimeout(() => active?.abort(), 8000);

        try {
            const response = await win.fetch(root.dataset.pollUrl!, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                cache: 'no-store',
                signal: active.signal,
            });

            if (finished) {
                return;
            }

            if (response.status === 429 || response.status >= 500) {
                errors += 1;
                const retry = Number(response.headers.get('Retry-After'));
                delay = Math.min(
                    15000,
                    Math.max(
                        2000,
                        retry > 0
                            ? retry * 1000
                            : 2000 * 2 ** Math.min(errors, 3),
                    ),
                );

                return;
            }

            if (!response.ok) {
                expired();

                return;
            }

            errors = 0;
            const data = await response.json();

            if (finished) {
                return;
            }

            // Never consume while hidden; check again immediately on return.
            if (data.data?.status === 'ready' && !doc.hidden) {
                confirm();
            }
        } catch {
            errors += 1;
            delay = Math.min(15000, 2000 * 2 ** Math.min(errors, 3));
        } finally {
            clearTimeout(timeout);
            busy = false;
            active = undefined;
            schedule(delay);
        }
    };
    doc.addEventListener('visibilitychange', () => {
        if (!doc.hidden && !finished) {
            clearTimeout(next);
            void poll();
        }
    });
    win.addEventListener('pagehide', stop);
    // BFCache can restore the page after the browser has already consumed it.
    win.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            win.location.reload();
        }
    });
    schedule(2000);
}

export function setupAuthDisclosures(
    doc: Document = document,
    win: Window = window,
) {
    const reduced = win.matchMedia('(prefers-reduced-motion: reduce)');
    doc.querySelectorAll<HTMLDetailsElement>('[data-auth-disclosure]').forEach(
        (details) => {
            const summary = details.querySelector<HTMLElement>('summary')!;
            const content = details.querySelector<HTMLElement>(
                '.contact-optional-fields',
            )!;
            let closing: ReturnType<typeof setTimeout> | undefined;
            const setOpen = (open: boolean) => {
                clearTimeout(closing);
                summary.setAttribute('aria-expanded', String(open));
                content.inert = !open;

                if (open) {
                    details.open = true;
                    details.style.setProperty(
                        '--auth-height',
                        `${content.scrollHeight}px`,
                    );

                    if (reduced.matches) {
                        details.classList.add('is-visible');
                    } else {
                        win.requestAnimationFrame(() =>
                            win.requestAnimationFrame(() => {
                                if (
                                    summary.getAttribute('aria-expanded') ===
                                    'true'
                                ) {
                                    details.classList.add('is-visible');
                                }
                            }),
                        );
                    }
                } else {
                    details.classList.remove('is-visible');

                    if (details.contains(doc.activeElement)) {
                        summary.focus();
                    }

                    if (reduced.matches) {
                        details.open = false;
                    } else {
                        closing = setTimeout(() => {
                            details.open = false;
                        }, 350);
                    }
                }
            };
            content.inert = !details.open;
            summary.setAttribute('aria-expanded', String(details.open));
            win.addEventListener('resize', () => {
                if (summary.getAttribute('aria-expanded') === 'true') {
                    details.style.setProperty(
                        '--auth-height',
                        `${content.scrollHeight}px`,
                    );
                }
            });
            summary.addEventListener('click', (event) => {
                event.preventDefault();
                setOpen(summary.getAttribute('aria-expanded') !== 'true');
            });
            details.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') {
                    setOpen(false);
                    summary.focus();
                }
            });
            details.addEventListener('invalid', () => setOpen(true), true);
        },
    );
}
