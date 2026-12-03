export function galleryIndex(index: number, count: number): number {
    return count > 0 ? ((index % count) + count) % count : 0;
}

export function gallerySwipe(
    startX: number,
    startY: number,
    endX: number,
    endY: number,
): number {
    const horizontal = endX - startX;

    return Math.abs(horizontal) >= 45 &&
        Math.abs(horizontal) > Math.abs(endY - startY) * 1.4
        ? horizontal < 0
            ? 1
            : -1
        : 0;
}

export function setupVehicleGalleries() {
    document
        .querySelectorAll<HTMLElement>('[data-vehicle-gallery]')
        .forEach((gallery) => {
            const opener = gallery.querySelector<HTMLAnchorElement>(
                '[data-gallery-open]',
            );
            const hero = gallery.querySelector<HTMLImageElement>(
                '[data-gallery-hero]',
            );
            const viewer = gallery.querySelector<HTMLDialogElement>(
                '[data-gallery-viewer]',
            );
            const full = gallery.querySelector<HTMLImageElement>(
                '[data-gallery-full]',
            );

            if (!opener || !hero || !viewer || !full) {
                return;
            }

            const thumbnails = [
                ...gallery.querySelectorAll<HTMLAnchorElement>(
                    '[data-gallery-thumbnail]',
                ),
            ];
            const photos = thumbnails.length
                ? thumbnails.map((thumb) => ({
                      url: thumb.href,
                      alt: thumb.dataset.galleryAlt || '',
                  }))
                : [{ url: opener.href, alt: hero.alt }];
            const position = gallery.querySelector<HTMLElement>(
                '[data-gallery-position]',
            );
            const error = gallery.querySelector<HTMLElement>(
                '[data-gallery-error]',
            );
            const fullError = gallery.querySelector<HTMLElement>(
                '[data-gallery-full-error]',
            );
            const reducedMotion = window.matchMedia(
                '(prefers-reduced-motion: reduce)',
            );
            let selected = 0;
            let restoreFocus: HTMLElement = opener;
            let previousOverflow = '';
            let closing = false;
            let lastSwipe = 0;
            let closeTimer: ReturnType<typeof setTimeout> | undefined;

            const show = (index: number) => {
                selected = galleryIndex(index, photos.length);
                const photo = photos[selected];
                hero.hidden = false;
                full.hidden = false;

                if (fullError) {
                    fullError.hidden = true;
                }

                if (error) {
                    error.hidden = true;
                }

                hero.src = full.src = opener.href = photo.url;
                hero.alt = full.alt = photo.alt;
                // Keep the action name while synchronising its image description.
                const action =
                    opener.getAttribute('aria-label')?.split(':')[0] || '';
                opener.setAttribute('aria-label', `${action}: ${photo.alt}`);
                thumbnails.forEach((thumb, index) => {
                    if (index === selected) {
                        thumb.setAttribute('aria-current', 'true');
                    } else {
                        thumb.removeAttribute('aria-current');
                    }
                });

                if (position) {
                    position.textContent =
                        photos.length > 1
                            ? `${selected + 1} / ${photos.length}`
                            : '';
                }

                if (!reducedMotion.matches) {
                    (viewer.open ? full : hero).animate(
                        [{ opacity: 0.35 }, { opacity: 1 }],
                        { duration: 350, easing: 'cubic-bezier(.2,.75,.25,1)' },
                    );
                }
            };
            const close = () => {
                if (closing || !viewer.open) {
                    return;
                }

                closing = true;
                viewer.classList.remove('is-visible');
                clearTimeout(closeTimer);
                closeTimer = setTimeout(
                    () => viewer.close(),
                    reducedMotion.matches ? 0 : 350,
                );
            };
            viewer.addEventListener('close', () => {
                clearTimeout(closeTimer);
                closing = false;
                viewer.classList.remove('is-visible');
                document.body.style.overflow = previousOverflow;
                restoreFocus.focus({ preventScroll: true });
            });
            opener.addEventListener('click', (event) => {
                event.preventDefault();

                if (
                    event instanceof PointerEvent &&
                    event.pointerType === 'touch' &&
                    Date.now() - lastSwipe < 500
                ) {
                    return;
                }

                restoreFocus =
                    document.activeElement instanceof HTMLElement
                        ? document.activeElement
                        : opener;
                previousOverflow = document.body.style.overflow;
                show(selected);
                viewer.showModal();
                document.body.style.overflow = 'hidden';
                requestAnimationFrame(() => viewer.classList.add('is-visible'));
            });
            thumbnails.forEach((thumb, index) =>
                thumb.addEventListener('click', (event) => {
                    event.preventDefault();
                    show(index);
                }),
            );
            gallery
                .querySelector('[data-gallery-close]')
                ?.addEventListener('click', close);
            gallery
                .querySelector('[data-gallery-previous]')
                ?.addEventListener('click', () => show(selected - 1));
            gallery
                .querySelector('[data-gallery-next]')
                ?.addEventListener('click', () => show(selected + 1));
            viewer.addEventListener('cancel', (event) => {
                event.preventDefault();
                close();
            });
            viewer.addEventListener('keydown', (event) => {
                if (event.key !== 'Tab') {
                    return;
                }

                const controls = [
                    ...viewer.querySelectorAll<HTMLButtonElement>(
                        'button:not(:disabled)',
                    ),
                ];
                const first = controls[0];
                const last = controls[controls.length - 1];

                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last?.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first?.focus();
                }
            });
            viewer.addEventListener('click', (event) => {
                if (event.target === viewer) {
                    close();
                }
            });
            gallery.addEventListener('keydown', (event) => {
                if (
                    photos.length > 1 &&
                    ['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(
                        event.key,
                    )
                ) {
                    event.preventDefault();
                    show(
                        event.key === 'Home'
                            ? 0
                            : event.key === 'End'
                              ? photos.length - 1
                              : selected +
                                (event.key === 'ArrowRight' ? 1 : -1),
                    );
                }
            });

            // Track touch only inside the image stage; vertical page scroll remains native.
            for (const stage of [
                opener,
                gallery.querySelector<HTMLElement>('.gallery-viewer-stage'),
            ]) {
                let start: { x: number; y: number } | undefined;
                stage?.addEventListener(
                    'touchstart',
                    (event) => {
                        if (event.touches.length === 1) {
                            start = {
                                x: event.touches[0].clientX,
                                y: event.touches[0].clientY,
                            };
                        } else {
                            start = undefined;
                        }
                    },
                    { passive: true },
                );
                stage?.addEventListener(
                    'touchend',
                    (event) => {
                        if (!start || photos.length < 2) {
                            return;
                        }

                        const touch = event.changedTouches[0];
                        const step = touch
                            ? gallerySwipe(
                                  start.x,
                                  start.y,
                                  touch.clientX,
                                  touch.clientY,
                              )
                            : 0;
                        start = undefined;

                        if (step) {
                            lastSwipe = Date.now();
                            show(selected + step);
                        }
                    },
                    { passive: true },
                );
                stage?.addEventListener(
                    'touchcancel',
                    () => {
                        start = undefined;
                    },
                    { passive: true },
                );
            }

            hero.addEventListener('error', () => {
                hero.hidden = true;

                if (error) {
                    error.hidden = false;
                }
            });
            full.addEventListener('error', () => {
                full.hidden = true;

                if (fullError) {
                    fullError.hidden = false;
                }
            });
            show(0);
        });
}
