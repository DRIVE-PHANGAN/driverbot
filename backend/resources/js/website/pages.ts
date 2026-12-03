export function setupInformationPages(
    scope: ParentNode = document,
    clipboard: Pick<Clipboard, 'writeText'> | undefined = navigator.clipboard,
) {
    scope.querySelectorAll<HTMLElement>('[data-guide]').forEach((guide) => {
        const buttons = [
            ...guide.querySelectorAll<HTMLButtonElement>('[data-guide-filter]'),
        ];
        const cards = [
            ...guide.querySelectorAll<HTMLElement>('[data-guide-spot]'),
        ];
        const count = guide.querySelector<HTMLElement>('[data-guide-count]');
        const controls = guide.querySelector<HTMLElement>(
            '[data-guide-controls]',
        );

        if (controls) {
            const motion = window.matchMedia(
                '(prefers-reduced-motion: reduce)',
            );
            let frame: number | null = null;
            let version = 0;
            let destination: number | null = null;
            const clamp = (value: number) =>
                Math.max(
                    0,
                    Math.min(
                        Math.max(
                            0,
                            controls.scrollWidth - controls.clientWidth,
                        ),
                        value,
                    ),
                );
            const cancelReveal = () => {
                version++;

                if (frame !== null) {
                    window.cancelAnimationFrame(frame);
                }

                frame = null;
                destination = null;
            };
            controls.addEventListener('pointerdown', cancelReveal, {
                passive: true,
            });
            controls.addEventListener('wheel', cancelReveal, { passive: true });
            motion.addEventListener('change', () => {
                if (motion.matches && destination !== null) {
                    const target = destination;
                    cancelReveal();
                    controls.scrollLeft = clamp(target);
                }
            });
            buttons.forEach((button) => {
                button.addEventListener('blur', cancelReveal);
                button.addEventListener('focus', () => {
                    cancelReveal();

                    if (controls.scrollWidth <= controls.clientWidth) {
                        return;
                    }

                    const clip = controls.getBoundingClientRect();
                    const bounds = button.getBoundingClientRect();
                    const left = clip.left + controls.clientLeft;
                    const right = left + controls.clientWidth;
                    const offset =
                        bounds.left < left
                            ? bounds.left - left
                            : Math.max(0, bounds.right - right);
                    const start = controls.scrollLeft;
                    const target = clamp(start + offset);

                    if (target === start) {
                        return;
                    }

                    if (motion.matches) {
                        controls.scrollLeft = target;

                        return;
                    }

                    // Use horizontal RAF updates: native smooth scroll can stall
                    // during keyboard focus in Windows WebKit. Never move page Y.
                    destination = target;
                    const token = version;
                    const started = window.performance.now();
                    const step = (now: number) => {
                        if (token !== version) {
                            return;
                        }

                        frame = null;

                        if (!controls.isConnected || !button.isConnected) {
                            cancelReveal();

                            return;
                        }

                        const progress = Math.min(
                            1,
                            Math.max(0, (now - started) / 350),
                        );
                        const eased = 1 - (1 - progress) ** 3;
                        controls.scrollLeft = clamp(
                            start + (clamp(target) - start) * eased,
                        );

                        if (progress < 1) {
                            frame = window.requestAnimationFrame(step);
                        } else {
                            destination = null;
                        }
                    };
                    frame = window.requestAnimationFrame(step);
                });
            });
        }

        buttons.forEach((button) => {
            button.addEventListener('click', () => {
                const selected = button.dataset.guideFilter;
                buttons.forEach((item) =>
                    item.setAttribute('aria-pressed', String(item === button)),
                );
                cards.forEach((card) => {
                    card.hidden =
                        selected !== 'all' &&
                        card.dataset.category !== selected;
                });

                if (count) {
                    count.textContent = (
                        count.dataset.countLabel || ':count'
                    ).replace(
                        ':count',
                        String(cards.filter((card) => !card.hidden).length),
                    );
                }
            });
        });

        if (controls) {
            controls.hidden = false;
        }
    });
    scope
        .querySelectorAll<HTMLElement>('[data-contact-draft]')
        .forEach((draft) => {
            const button = draft.querySelector<HTMLButtonElement>(
                '[data-contact-draft-copy]',
            );
            const text = draft.querySelector<HTMLTextAreaElement>(
                '[data-contact-draft-text]',
            );
            const status = draft.querySelector<HTMLElement>(
                '[data-contact-copy-status]',
            );
            button?.addEventListener('click', async () => {
                if (!text || !status) {
                    return;
                }

                try {
                    if (!clipboard) {
                        throw new Error('Clipboard unavailable');
                    }

                    await clipboard.writeText(text.value);
                    status.textContent = button.dataset.copySuccess || '';
                } catch {
                    text.focus();
                    text.select();
                    status.textContent = button.dataset.copyFailure || '';
                }
            });

            if (button && text && status) {
                button.hidden = false;
            }

            draft.querySelector<HTMLElement>('#contact-draft-title')?.focus();
        });
    scope
        .querySelectorAll<HTMLAnchorElement>('[data-open-detail-booking]')
        .forEach((link) => {
            link.addEventListener('click', (event) => {
                const target =
                    scope.querySelector<HTMLDetailsElement>('#vehicle-booking');
                const summary = target?.querySelector('summary');

                if (!target || !summary) {
                    return;
                }

                event.preventDefault();

                if (!target.open || !target.classList.contains('is-visible')) {
                    summary.click();
                }

                summary.focus({ preventScroll: true });
                target.scrollIntoView({
                    behavior: window.matchMedia(
                        '(prefers-reduced-motion: reduce)',
                    ).matches
                        ? 'instant'
                        : 'smooth',
                    block: 'start',
                });
            });
        });
}
