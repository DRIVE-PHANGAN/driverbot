export type DialogViewport = { height: number; offsetTop: number };

/** Geometry only: no body unlock or changes to the modal focus trap. */
export function dialogViewportStyle(
    viewport: DialogViewport,
): Record<string, string> {
    return {
        top: `${viewport.offsetTop + viewport.height / 2}px`,
        maxHeight: `${Math.max(0, viewport.height - 32)}px`,
    };
}

export function focusedFieldScrollDelta(
    viewportTop: number,
    viewportBottom: number,
    fieldTop: number,
    fieldBottom: number,
): number {
    if (fieldTop < viewportTop + 16) {
        return fieldTop - viewportTop - 16;
    }

    if (fieldBottom > viewportBottom - 16) {
        return fieldBottom - viewportBottom + 16;
    }

    return 0;
}
