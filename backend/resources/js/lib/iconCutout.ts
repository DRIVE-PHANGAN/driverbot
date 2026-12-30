// Turns a vehicle icon on a plain studio background into "just the bike":
// flood-fills the background from the edges (small colour steps only, so the
// bike's own dark parts stay) and makes it transparent. Results are cached.

const cache = new Map<string, Promise<string>>();

function distance(data: Uint8ClampedArray, i: number, j: number): number {
    return Math.max(
        Math.abs(data[i * 4] - data[j * 4]),
        Math.abs(data[i * 4 + 1] - data[j * 4 + 1]),
        Math.abs(data[i * 4 + 2] - data[j * 4 + 2]),
    );
}

export function cutoutPixels(
    data: Uint8ClampedArray,
    width: number,
    height: number,
    maxFromCorner = 70,
    maxStep = 7,
): void {
    if (data[3] < 250) {
        return; // Already transparent: nothing to remove.
    }

    const seen = new Uint8Array(width * height);
    const stack: number[] = [];

    for (let x = 0; x < width; x++) {
        stack.push(x, x, (height - 1) * width + x, (height - 1) * width + x);
    }

    for (let y = 0; y < height; y++) {
        stack.push(
            y * width,
            y * width,
            y * width + width - 1,
            y * width + width - 1,
        );
    }

    while (stack.length) {
        const from = stack.pop()!;
        const point = stack.pop()!;

        if (
            seen[point] ||
            distance(data, point, 0) > maxFromCorner ||
            distance(data, point, from) > maxStep
        ) {
            continue;
        }

        seen[point] = 1;
        data[point * 4 + 3] = 0;
        const x = point % width;
        const y = (point - x) / width;

        if (x > 0) {
            stack.push(point - 1, point);
        }

        if (x < width - 1) {
            stack.push(point + 1, point);
        }

        if (y > 0) {
            stack.push(point - width, point);
        }

        if (y < height - 1) {
            stack.push(point + width, point);
        }
    }
}

export function iconCutout(url: string): Promise<string> {
    const known = cache.get(url);

    if (known) {
        return known;
    }

    const job = new Promise<string>((resolve) => {
        const image = new Image();
        image.onload = () => {
            try {
                const canvas = document.createElement('canvas');
                canvas.width = image.naturalWidth;
                canvas.height = image.naturalHeight;
                const context = canvas.getContext('2d');

                if (!context) {
                    resolve(url);

                    return;
                }

                context.drawImage(image, 0, 0);
                const pixels = context.getImageData(
                    0,
                    0,
                    canvas.width,
                    canvas.height,
                );
                cutoutPixels(pixels.data, canvas.width, canvas.height);
                context.putImageData(pixels, 0, 0);
                resolve(canvas.toDataURL('image/png'));
            } catch {
                resolve(url); // A picture the page may not read: show it as it is.
            }
        };
        image.onerror = () => resolve(url);
        image.src = url;
    });
    cache.set(url, job);

    return job;
}
