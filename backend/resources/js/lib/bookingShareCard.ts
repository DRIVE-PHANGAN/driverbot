// Booking share card: a picture of one booking that an administrator can save or
// send to the customer (or anyone else). Pure helpers first, canvas drawing last.

export type ShareCardLocale = 'en' | 'ru';

export type ShareCardBooking = {
    public_id: string;
    customer: { name: string };
    vehicle: { name: string };
    starts_on: string;
    ends_on: string;
    pickup_time: string | null;
    return_time: string | null;
    total_days: number;
    price?: {
        final_total: number;
        currency: string;
        calculated_total?: string | null;
        rounded_total?: number | null;
        /** The same days at the 1-day price: the price before any discount. */
        list_total?: number | null;
    } | null;
    deposit_note?: string | null;
    passport_held_as_deposit?: boolean;
    payments?: Partial<
        Record<
            'prepayment' | 'deposit',
            {
                amount: string | null;
                currency: string | null;
                received: boolean;
            }
        >
    >;
    options?: {
        helmets_quantity: number;
        delivery_required: boolean;
        delivery_address: string | null;
        delivery_start_fee_thb?: number | null;
        delivery_finish_fee_thb?: number | null;
    };
    /** A rental with a bike swap: each bike with its own dates. */
    swap_chain?: {
        bookings: Array<{
            public_id: string;
            vehicle_name: string;
            starts_on: string;
            ends_on: string;
            pickup_time: string | null;
            return_time: string | null;
            removed: boolean;
        }>;
    } | null;
};

export type ShareCardSegment = { vehicle: string; start: string; end: string };

export type ShareCardRow = { label: string; value: string };

export type ShareCardContact = {
    kind: 'whatsapp' | 'telegram' | 'maps';
    label: string;
    value: string;
    url: string;
};

export type ShareCardLinks = {
    telegram?: string | null;
    maps?: string | null;
};

export type ShareCardData = {
    locale: ShareCardLocale;
    reference: string;
    vehicle: string;
    customer: string;
    start: string;
    end: string;
    days: string;
    total: string | null;
    perDay: string | null;
    /** Price before the discount, set only when the final price is lower. */
    originalTotal: string | null;
    /** "−17%" next to the struck-out price. */
    discount: string | null;
    rows: ShareCardRow[];
    /** Two or more when the rental has a bike swap; empty otherwise. */
    segments: ShareCardSegment[];
    qrUrl: string | null;
    qrCaption: string;
    /** Address under the QR caption. */
    qrPlace: string;
    qrOld: string;
    contacts: ShareCardContact[];
    footer: string;
    labels: {
        badge: string;
        start: string;
        end: string;
        total: string;
        discount: string;
    };
};

/** The names the two offices have in Google Maps, so a customer can search them. */
const OFFICE_NAME = 'DRIVE PHANGAN - Baan Tai';
const OLD_OFFICE_NAME = 'Mobikes and cars rental (DRIVE PHANGAN)';
/** The new office (60/1 Moo 2, Ban Tai) in Google Maps: the card QR always opens it. */
export const NEW_OFFICE_MAPS_URL =
    'https://www.google.com/maps/place/DRIVE+PHANGAN+-+Baan+Tai/@9.7010844,100.0317664,17z/data=!4m6!3m5!1s0x3054fd1b329acb59:0xd3cf6fc296b532bf!8m2!3d9.7010844!4d100.0317664!16s%2Fg%2F11nb703k2c';
/**
 * The same place by its short Google Maps id (cid of 0xd3cf6fc296b532bf; checked
 * to open "DRIVE PHANGAN - Baan Tai"). A short link makes a QR of 41×41 squares
 * instead of 61×61, big enough to scan from a phone screen.
 */
export const OFFICE_QR_URL =
    'https://maps.google.com/?cid=15262540543724696255';
/** Error correction for the card QR: high, so the dinosaur in the middle is safe. */
export const OFFICE_QR_ECC = 'H';

/** A little pixel dinosaur drawn in the middle of the QR, as on the office sign. */
const DINO = [
    '.........######.',
    '........##.#####',
    '........########',
    '........########',
    '........#####...',
    '........#######.',
    '#......#####....',
    '#.....#######...',
    '##...#########..',
    '###.#######.#...',
    '##########......',
    '.#########......',
    '..#######.......',
    '...######.......',
    '....##.##.......',
    '....#...#.......',
];

const TEXT = {
    en: {
        badge: 'Booking',
        start: 'Pick-up',
        end: 'Return',
        total: 'Total',
        perDay: '/day',
        discount: 'Discount',
        was: 'was',
        day: ['day', 'days', 'days'],
        deposit: 'Deposit',
        depositPassport: 'Passport',
        prepayment: 'Prepaid',
        helmets: 'Helmets',
        delivery: 'Delivery',
        note: 'Note',
        received: 'received',
        qr: 'Scan the code or search Google Maps for:',
        qrPlace: OFFICE_NAME,
        qrOld: `Old office: ${OLD_OFFICE_NAME}`,
        maps: 'Our office',
        mapsValue: OFFICE_NAME,
        shareIntro: 'Your booking with Drive Phangan',
        greeting: 'Hi! My booking',
        bike: ['bike', 'bikes', 'bikes'],
        withSwap: 'with a swap',
    },
    ru: {
        badge: 'Бронь',
        start: 'Начало',
        end: 'Возврат',
        total: 'Итого',
        perDay: '/день',
        discount: 'Скидка',
        was: 'было',
        day: ['день', 'дня', 'дней'],
        deposit: 'Депозит',
        depositPassport: 'Паспорт',
        prepayment: 'Предоплата',
        helmets: 'Шлемы',
        delivery: 'Доставка',
        note: 'Заметка',
        received: 'получено',
        qr: 'Наведите камеру или найдите в Google Maps:',
        qrPlace: OFFICE_NAME,
        qrOld: `Старый офис: ${OLD_OFFICE_NAME}`,
        maps: 'Наш офис',
        mapsValue: OFFICE_NAME,
        shareIntro: 'Ваша бронь в Drive Phangan',
        greeting: 'Здравствуйте! Моя бронь',
        bike: ['байк', 'байка', 'байков'],
        withSwap: 'со сменой',
    },
} as const;

const MONTHS: Record<ShareCardLocale, string[]> = {
    en: [
        'Jan',
        'Feb',
        'Mar',
        'Apr',
        'May',
        'Jun',
        'Jul',
        'Aug',
        'Sep',
        'Oct',
        'Nov',
        'Dec',
    ],
    ru: [
        'янв',
        'фев',
        'мар',
        'апр',
        'мая',
        'июн',
        'июл',
        'авг',
        'сен',
        'окт',
        'ноя',
        'дек',
    ],
};

export function plural(
    count: number,
    forms: readonly [string, string, string],
    locale: ShareCardLocale,
): string {
    if (locale === 'en') {
        return count === 1 ? forms[0] : forms[1];
    }

    const tens = count % 100;
    const units = count % 10;

    if (tens >= 11 && tens <= 14) {
        return forms[2];
    }

    return units === 1
        ? forms[0]
        : units >= 2 && units <= 4
          ? forms[1]
          : forms[2];
}

/** "2026-12-20" + "10:00:00" → "20 Dec, 10:00". */
export function shareDate(
    date: string,
    time: string | null,
    locale: ShareCardLocale,
): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(date);

    if (!match) {
        return date;
    }

    const label = `${Number(match[3])} ${MONTHS[locale][Number(match[2]) - 1] ?? match[2]}`;
    const clock = time ? /^(\d{1,2}):(\d{2})/.exec(time) : null;

    return clock ? `${label}, ${clock[1].padStart(2, '0')}:${clock[2]}` : label;
}

/** 2450 → "2 450 ฿"; other currencies keep their code. */
export function shareMoney(
    value: number | string | null | undefined,
    currency: string | null | undefined,
): string | null {
    const amount = typeof value === 'string' ? Number(value) : value;

    if (amount === null || amount === undefined || !Number.isFinite(amount)) {
        return null;
    }

    const digits = Math.round(amount)
        .toString()
        .replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
    const code = (currency || 'THB').toUpperCase();

    return code === 'THB' ? `${digits} ฿` : `${digits} ${code}`;
}

/** WhatsApp chat with the office, with the booking number already typed. */
export function whatsappLink(
    base: string | null | undefined,
    reference: string,
    locale: ShareCardLocale,
): string | null {
    const match = base
        ? /^https:\/\/wa\.me\/([1-9][0-9]{6,14})/.exec(base)
        : null;

    if (!match) {
        return null;
    }

    return `https://wa.me/${match[1]}?text=${encodeURIComponent(`${TEXT[locale].greeting} #${reference}`)}`;
}

export function shareCardData(
    booking: ShareCardBooking,
    locale: ShareCardLocale,
    whatsappUrl: string | null | undefined,
    links: ShareCardLinks = {},
    footer = 'Ban Tai, Koh Phangan · drivephangan.com',
): ShareCardData {
    const text = TEXT[locale];
    const contacts: ShareCardContact[] = [];
    const chat = whatsappLink(whatsappUrl, booking.public_id, locale);
    const phone = chat ? /wa\.me\/(\d+)/.exec(chat)?.[1] : undefined;

    if (chat && phone) {
        contacts.push({
            kind: 'whatsapp',
            label: 'WhatsApp',
            value: `+${phone}`,
            url: chat,
        });
    }

    const telegram = links.telegram
        ? /^https:\/\/t\.me\/([A-Za-z0-9_]{5,32})$/.exec(links.telegram)
        : null;

    if (telegram) {
        contacts.push({
            kind: 'telegram',
            label: 'Telegram',
            value: `@${telegram[1]}`,
            url: links.telegram!,
        });
    }

    if (links.maps && /^https:\/\//.test(links.maps)) {
        contacts.push({
            kind: 'maps',
            label: text.maps,
            value: text.mapsValue,
            url: links.maps,
        });
    }

    const days = Math.max(1, Number(booking.total_days) || 1);
    const currency = booking.price?.currency ?? 'THB';
    const totalValue = booking.price?.final_total ?? null;
    // The price before any discount: the same days at the 1-day price, or the
    // price list total when the agreed price was lowered by hand. Struck out.
    const listCandidates = [
        booking.price?.list_total,
        booking.price?.rounded_total ??
            (booking.price?.calculated_total != null
                ? Math.round(Number(booking.price.calculated_total))
                : null),
    ].filter(
        (value): value is number =>
            typeof value === 'number' && Number.isFinite(value),
    );
    const listValue = listCandidates.length
        ? Math.max(...listCandidates)
        : null;
    const discounted =
        totalValue !== null &&
        listValue !== null &&
        Number.isFinite(listValue) &&
        listValue - totalValue >= 1;
    const rows: ShareCardRow[] = [];
    const deposit = booking.payments?.deposit;
    const depositAmount = shareMoney(
        deposit?.amount,
        deposit?.currency ?? currency,
    );

    // Deposit and prepayment rows are always drawn ("—" when not set), so
    // every card has the same shape.
    rows.push({
        label: text.deposit,
        value:
            [
                depositAmount,
                booking.passport_held_as_deposit ? text.depositPassport : null,
            ]
                .filter(Boolean)
                .join(' + ') || '—',
    });

    const prepayment = booking.payments?.prepayment;
    const prepaid = shareMoney(
        prepayment?.amount,
        prepayment?.currency ?? currency,
    );

    rows.push({
        label: text.prepayment,
        value: !prepaid
            ? '—'
            : prepayment?.received
              ? `${prepaid} · ${text.received}`
              : prepaid,
    });

    if ((booking.options?.helmets_quantity ?? 0) > 0) {
        rows.push({
            label: text.helmets,
            value: String(booking.options?.helmets_quantity),
        });
    }

    const deliveryFee =
        (Number(booking.options?.delivery_start_fee_thb) || 0) +
        (Number(booking.options?.delivery_finish_fee_thb) || 0);

    if (booking.options?.delivery_required || deliveryFee > 0) {
        rows.push({
            label: text.delivery,
            value:
                [
                    booking.options?.delivery_address?.trim() || null,
                    deliveryFee > 0 ? shareMoney(deliveryFee, 'THB') : null,
                ]
                    .filter(Boolean)
                    .join(' · ') || '✓',
        });
    }

    if (booking.deposit_note?.trim()) {
        rows.push({ label: text.note, value: booking.deposit_note.trim() });
    }

    const pieces = (booking.swap_chain?.bookings ?? []).filter(
        (piece) => !piece.removed,
    );
    const segments: ShareCardSegment[] =
        pieces.length > 1
            ? pieces.map((piece) => ({
                  vehicle: piece.vehicle_name,
                  start: shareDate(piece.starts_on, piece.pickup_time, locale),
                  end: shareDate(piece.ends_on, piece.return_time, locale),
              }))
            : [];

    return {
        locale,
        // One rental, one number: the first bike's booking.
        reference: segments.length ? pieces[0].public_id : booking.public_id,
        vehicle: segments.length
            ? `${segments.length} ${plural(segments.length, text.bike, locale)} · ${text.withSwap}`
            : booking.vehicle.name,
        customer: booking.customer.name,
        start: shareDate(booking.starts_on, booking.pickup_time, locale),
        end: shareDate(booking.ends_on, booking.return_time, locale),
        days: `${days} ${plural(days, text.day, locale)}`,
        total: shareMoney(totalValue, currency),
        perDay:
            totalValue === null
                ? null
                : `${shareMoney(totalValue / days, currency)}${text.perDay}`,
        originalTotal: discounted ? shareMoney(listValue, currency) : null,
        discount: discounted
            ? `−${Math.max(1, Math.round((1 - totalValue! / listValue!) * 100))}%`
            : null,
        rows,
        segments,
        // The QR always opens the new Ban Tai office in Google Maps.
        qrUrl: OFFICE_QR_URL,
        qrCaption: text.qr,
        qrPlace: text.qrPlace,
        qrOld: text.qrOld,
        contacts,
        footer,
        labels: {
            badge: text.badge,
            start: text.start,
            end: text.end,
            total: text.total,
            discount: text.discount,
        },
    };
}

/** Message sent together with the picture: the links stay clickable in chats. */
export function shareText(data: ShareCardData): string {
    const text = TEXT[data.locale];

    return [
        `${text.shareIntro}: ${data.vehicle}`,
        `${data.start} → ${data.end} (${data.days})${data.total ? ` · ${data.total}` : ''}${data.originalTotal ? ` (${text.was} ${data.originalTotal}, ${data.discount})` : ''}`,
        ...data.segments.map(
            (segment, index) =>
                `${index + 1}. ${segment.vehicle}: ${segment.start} → ${segment.end}`,
        ),
        '',
        ...data.contacts.map((contact) => `${contact.label}: ${contact.url}`),
    ].join('\n');
}

/** Same-origin path for a stored photo, so the canvas can still be saved. */
export function sameOriginPath(
    url: string | null | undefined,
    origin: string,
): string | null {
    if (!url) {
        return null;
    }

    try {
        const parsed = new URL(url, origin);

        return parsed.pathname.startsWith('/storage/') ||
            parsed.origin === new URL(origin).origin
            ? parsed.pathname + parsed.search
            : null;
    } catch {
        return null;
    }
}

// ---------------------------------------------------------------- drawing

export type ShareCardImages = {
    photo: CanvasImageSource | null;
    logo: CanvasImageSource | null;
};

export type QrMatrix = boolean[][];

const WIDTH = 360;
const PHOTO_HEIGHT = 240;
const PAD = 18;
const INNER = WIDTH - PAD * 2;
const FONT = "Inter, 'Segoe UI', system-ui, -apple-system, sans-serif";
const ORANGE = '#ff7a1a';
const ORANGE_HI = '#ff9440';
const TEXT_MAIN = '#f4f1ea';
const TEXT_SOFT = 'rgba(232, 236, 246, 0.72)';
const TEXT_DIM = 'rgba(214, 220, 236, 0.55)';

type Ctx = CanvasRenderingContext2D;

function imageSize(image: CanvasImageSource): {
    width: number;
    height: number;
} {
    const source = image as {
        naturalWidth?: number;
        naturalHeight?: number;
        width?: number;
        height?: number;
    };

    return {
        width: Number(source.naturalWidth || source.width || 1),
        height: Number(source.naturalHeight || source.height || 1),
    };
}

function roundRect(
    ctx: Ctx,
    x: number,
    y: number,
    w: number,
    h: number,
    r: number,
): void {
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.arcTo(x + w, y, x + w, y + h, r);
    ctx.arcTo(x + w, y + h, x, y + h, r);
    ctx.arcTo(x, y + h, x, y, r);
    ctx.arcTo(x, y, x + w, y, r);
    ctx.closePath();
}

function drawCover(
    ctx: Ctx,
    image: CanvasImageSource,
    x: number,
    y: number,
    w: number,
    h: number,
    focusY = 0.45,
): void {
    const size = imageSize(image);
    const scale = Math.max(w / size.width, h / size.height);
    const sw = w / scale;
    const sh = h / scale;
    const sx = (size.width - sw) / 2;
    const sy = Math.max(
        0,
        Math.min(size.height - sh, (size.height - sh) * focusY),
    );
    ctx.drawImage(image, sx, sy, sw, sh, x, y, w, h);
}

/** Liquid glass: translucent fill, bright rim on top-left, soft sheen. */
function glass(
    ctx: Ctx,
    x: number,
    y: number,
    w: number,
    h: number,
    r: number,
    tint = 'rgba(255,255,255,0.09)',
): void {
    ctx.save();
    ctx.shadowColor = 'rgba(0, 0, 0, 0.35)';
    ctx.shadowBlur = 18;
    ctx.shadowOffsetY = 6;
    roundRect(ctx, x, y, w, h, r);
    ctx.fillStyle = tint;
    ctx.fill();
    ctx.restore();

    ctx.save();
    roundRect(ctx, x, y, w, h, r);
    ctx.clip();
    const sheen = ctx.createLinearGradient(x, y, x, y + h);
    sheen.addColorStop(0, 'rgba(255,255,255,0.16)');
    sheen.addColorStop(0.45, 'rgba(255,255,255,0.03)');
    sheen.addColorStop(1, 'rgba(255,255,255,0.06)');
    ctx.fillStyle = sheen;
    ctx.fillRect(x, y, w, h);
    const glow = ctx.createRadialGradient(
        x + w * 0.15,
        y,
        0,
        x + w * 0.15,
        y,
        w * 0.7,
    );
    glow.addColorStop(0, 'rgba(255,255,255,0.14)');
    glow.addColorStop(1, 'rgba(255,255,255,0)');
    ctx.fillStyle = glow;
    ctx.fillRect(x, y, w, h);
    ctx.restore();

    ctx.save();
    roundRect(ctx, x + 0.5, y + 0.5, w - 1, h - 1, r);
    const rim = ctx.createLinearGradient(x, y, x + w, y + h);
    rim.addColorStop(0, 'rgba(255,255,255,0.55)');
    rim.addColorStop(0.35, 'rgba(255,255,255,0.12)');
    rim.addColorStop(0.7, 'rgba(255,255,255,0.06)');
    rim.addColorStop(1, 'rgba(255,255,255,0.28)');
    ctx.strokeStyle = rim;
    ctx.lineWidth = 1;
    ctx.stroke();
    ctx.restore();
}

function wrap(
    ctx: Ctx,
    text: string,
    width: number,
    maxLines: number,
): string[] {
    const words = text.replace(/\s+/g, ' ').trim().split(' ');
    const lines: string[] = [];
    let line = '';

    for (const word of words) {
        const next = line ? `${line} ${word}` : word;

        if (ctx.measureText(next).width <= width || !line) {
            line = next;
        } else {
            lines.push(line);
            line = word;
        }
    }

    if (line) {
        lines.push(line);
    }

    if (lines.length > maxLines) {
        const kept = lines.slice(0, maxLines);
        let last = kept[maxLines - 1];

        while (last.length > 1 && ctx.measureText(`${last}…`).width > width) {
            last = last.slice(0, -1);
        }

        kept[maxLines - 1] = `${last}…`;

        return kept;
    }

    return lines;
}

/**
 * Draws text whose right edge sits at `right`. iPhone Safari misplaces
 * right-aligned canvas text and mis-measures the baht sign (no glyph in the
 * card font, so it falls back to another font). So text is drawn
 * left-aligned from a measured start, and a trailing "฿" is drawn on its
 * own with a fixed width, so only plain digits are ever measured.
 */
function fillRight(
    ctx: Ctx,
    text: string,
    right: number,
    y: number,
    maxWidth = INNER,
): number {
    const plain = text.replace(/[\u00a0\u2009\u202f]/g, ' ');
    const baht = /\s*\u0e3f$/.test(plain);
    const body = baht
        ? plain.replace(/\s*\u0e3f$/, '')
        : plain.replace(/\u0e3f/g, 'THB');
    const px = Number(/(\d+(?:\.\d+)?)px/.exec(ctx.font)?.[1] ?? 14);
    const symbol = baht ? px * 0.62 : 0;
    const gap = baht ? px * 0.28 : 0;
    const natural = ctx.measureText(body).width;
    const bodyWidth = Math.min(natural, Math.max(0, maxWidth - symbol - gap));
    const align = ctx.textAlign;
    ctx.textAlign = 'left';
    const start = right - symbol - gap - bodyWidth;

    if (natural > bodyWidth) {
        ctx.fillText(body, start, y, bodyWidth);
    } else {
        ctx.fillText(body, start, y);
    }

    if (baht) {
        ctx.fillText('\u0e3f', right - symbol, y, symbol);
    }

    ctx.textAlign = align;

    return symbol + gap + bodyWidth;
}

function fitText(ctx: Ctx, text: string, width: number): string {
    if (ctx.measureText(text).width <= width) {
        return text;
    }

    let cut = text;

    while (cut.length > 1 && ctx.measureText(`${cut}…`).width > width) {
        cut = cut.slice(0, -1);
    }

    return `${cut}…`;
}

/** Blurred, darkened photo behind everything, so the glass has colour to show. */
function backdrop(
    ctx: Ctx,
    photo: CanvasImageSource | null,
    height: number,
): void {
    ctx.fillStyle = '#0a0e18';
    ctx.fillRect(0, 0, WIDTH, height);

    if (photo && typeof document !== 'undefined') {
        const small = document.createElement('canvas');
        small.width = 18;
        small.height = Math.max(18, Math.round((18 * height) / WIDTH));
        const sctx = small.getContext('2d');

        if (sctx) {
            drawCover(sctx, photo, 0, 0, small.width, small.height, 0.4);
            ctx.save();
            ctx.globalAlpha = 0.85;
            ctx.imageSmoothingEnabled = true;
            ctx.imageSmoothingQuality = 'high';
            ctx.drawImage(small, -20, -20, WIDTH + 40, height + 40);
            ctx.restore();
        }
    }

    const shade = ctx.createLinearGradient(0, 0, 0, height);
    shade.addColorStop(0, 'rgba(10,14,24,0.55)');
    shade.addColorStop(0.5, 'rgba(10,14,24,0.72)');
    shade.addColorStop(1, 'rgba(10,14,24,0.88)');
    ctx.fillStyle = shade;
    ctx.fillRect(0, 0, WIDTH, height);

    const warm = ctx.createRadialGradient(
        WIDTH,
        height * 0.25,
        0,
        WIDTH,
        height * 0.25,
        WIDTH,
    );
    warm.addColorStop(0, 'rgba(255,122,26,0.22)');
    warm.addColorStop(1, 'rgba(255,122,26,0)');
    ctx.fillStyle = warm;
    ctx.fillRect(0, 0, WIDTH, height);
}

function drawQr(
    ctx: Ctx,
    matrix: QrMatrix,
    x: number,
    y: number,
    size: number,
): void {
    roundRect(ctx, x, y, size, size, 12);
    ctx.fillStyle = '#ffffff';
    ctx.fill();
    const quiet = 8;
    const n = matrix.length;
    const cell = (size - quiet * 2) / n;
    // Squares overlap by a hair so no seams show between them when scaled.
    const pad = 0.04;
    ctx.fillStyle = '#0a0e18';
    // The middle 9×9 squares stay white for the dinosaur (high error
    // correction restores them when scanning).
    const hole = n >= 25 ? 9 : 0;
    const from = Math.floor((n - hole) / 2);
    const inHole = (r: number, c: number) =>
        hole > 0 &&
        r >= from &&
        r < from + hole &&
        c >= from &&
        c < from + hole;

    matrix.forEach((row, r) =>
        row.forEach((on, c) => {
            if (on && !inHole(r, c)) {
                ctx.fillRect(
                    x + quiet + c * cell - pad,
                    y + quiet + r * cell - pad,
                    cell + pad * 2,
                    cell + pad * 2,
                );
            }
        }),
    );

    if (hole > 0) {
        const box = hole * cell;
        const px = (box * 0.78) / DINO.length;
        const ox = x + quiet + from * cell + (box - px * DINO[0].length) / 2;
        const oy = y + quiet + from * cell + (box - px * DINO.length) / 2;
        DINO.forEach((line, r) =>
            [...line].forEach((ch, c) => {
                if (ch === '#') {
                    ctx.fillRect(
                        ox + c * px - pad,
                        oy + r * px - pad,
                        px + pad * 2,
                        px + pad * 2,
                    );
                }
            }),
        );
    }
}

/** Small round badge per contact: WhatsApp green, Telegram blue, map pin red. */
function contactIcon(
    ctx: Ctx,
    kind: ShareCardContact['kind'],
    x: number,
    y: number,
): void {
    const colors = {
        whatsapp: '#25d366',
        telegram: '#2aabee',
        maps: '#ea4335',
    };
    ctx.save();
    ctx.beginPath();
    ctx.arc(x, y, 9, 0, Math.PI * 2);
    ctx.fillStyle = colors[kind];
    ctx.fill();
    ctx.fillStyle = '#fff';
    ctx.strokeStyle = '#fff';
    ctx.lineWidth = 1.6;
    ctx.lineJoin = 'round';
    ctx.lineCap = 'round';

    if (kind === 'telegram') {
        // paper plane
        ctx.beginPath();
        ctx.moveTo(x - 4.5, y - 0.5);
        ctx.lineTo(x + 4.5, y - 4);
        ctx.lineTo(x + 2.5, y + 4.5);
        ctx.lineTo(x - 0.5, y + 1.5);
        ctx.closePath();
        ctx.fill();
    } else if (kind === 'maps') {
        // pin
        ctx.beginPath();
        ctx.arc(x, y - 1.5, 3.6, Math.PI, 0);
        ctx.lineTo(x, y + 5);
        ctx.closePath();
        ctx.fill();
        ctx.beginPath();
        ctx.arc(x, y - 1.6, 1.4, 0, Math.PI * 2);
        ctx.fillStyle = '#ea4335';
        ctx.fill();
    } else {
        // phone handset in a bubble
        ctx.beginPath();
        ctx.arc(x, y, 4.6, 0.75 * Math.PI, 2.75 * Math.PI);
        ctx.stroke();
        ctx.beginPath();
        ctx.moveTo(x - 3.3, y + 3.3);
        ctx.lineTo(x - 5, y + 5);
        ctx.stroke();
    }

    ctx.restore();
}

/**
 * Draws the card and returns its logical height. Call once with a 2D context of
 * any size to measure, then again on a canvas of `WIDTH × height` (times scale).
 */
export function drawShareCard(
    ctx: Ctx,
    data: ShareCardData,
    images: ShareCardImages,
    qr: QrMatrix | null,
    height: number,
): number {
    ctx.save();
    roundRect(ctx, 0, 0, WIDTH, height, 24);
    ctx.clip();
    backdrop(ctx, images.photo, height);
    let y = PAD;

    // Header: logo and booking number on a glass pill.
    if (images.logo) {
        const logo = imageSize(images.logo);
        const h = 26;
        ctx.drawImage(
            images.logo,
            PAD,
            y + 2,
            (logo.width / logo.height) * h,
            h,
        );
    } else {
        ctx.font = `800 18px ${FONT}`;
        ctx.fillStyle = ORANGE;
        ctx.textBaseline = 'middle';
        ctx.fillText('DRIVE PHANGAN', PAD, y + 15);
    }

    ctx.font = `700 11px ${FONT}`;
    // A UUID is too long for the pill: its first block is enough to find the booking.
    const shortRef = /^[0-9a-f]{8}-/i.test(data.reference)
        ? data.reference.slice(0, 8).toUpperCase()
        : data.reference;
    const badge = `${data.labels.badge.toUpperCase()} #${shortRef}`;
    const badgeW = Math.min(INNER * 0.62, ctx.measureText(badge).width + 22);
    const badgeX = WIDTH - PAD - badgeW;
    glass(ctx, badgeX, y + 2, badgeW, 26, 13, 'rgba(255,122,26,0.78)');
    ctx.fillStyle = '#0a0e18';
    ctx.textBaseline = 'middle';
    ctx.textAlign = 'center';
    ctx.fillText(
        fitText(ctx, badge, badgeW - 16),
        badgeX + badgeW / 2,
        y + 15.5,
    );
    ctx.textAlign = 'left';
    y += 30 + 14;

    // Photo with a glass rim.
    // One photo height for every card, so shared cards line up.
    const photoH = PHOTO_HEIGHT;
    ctx.save();
    ctx.shadowColor = 'rgba(0,0,0,0.45)';
    ctx.shadowBlur = 22;
    ctx.shadowOffsetY = 10;
    roundRect(ctx, PAD, y, INNER, photoH, 18);
    ctx.fillStyle = '#111622';
    ctx.fill();
    ctx.restore();
    ctx.save();
    roundRect(ctx, PAD, y, INNER, photoH, 18);
    ctx.clip();

    if (images.photo) {
        drawCover(ctx, images.photo, PAD, y, INNER, photoH, 0.5);
    }

    const shine = ctx.createLinearGradient(0, y, 0, y + photoH);
    shine.addColorStop(0, 'rgba(255,255,255,0.10)');
    shine.addColorStop(0.3, 'rgba(255,255,255,0)');
    ctx.fillStyle = shine;
    ctx.fillRect(PAD, y, INNER, photoH);
    ctx.restore();
    ctx.save();
    roundRect(ctx, PAD + 0.5, y + 0.5, INNER - 1, photoH - 1, 18);
    ctx.strokeStyle = 'rgba(255,255,255,0.22)';
    ctx.stroke();
    ctx.restore();
    y += photoH + 16;

    // Vehicle and customer.
    ctx.textBaseline = 'alphabetic';
    ctx.fillStyle = TEXT_MAIN;
    // Long names wrap onto a second line instead of being cut.
    let titleSize = 22;
    ctx.font = `800 ${titleSize}px ${FONT}`;

    if (wrap(ctx, data.vehicle, INNER, 9).length > 1) {
        titleSize = 20;
        ctx.font = `800 ${titleSize}px ${FONT}`;
    }

    const titleLines = wrap(ctx, data.vehicle, INNER, 2);
    titleLines.forEach((line, index) =>
        ctx.fillText(line, PAD, y + 20 + index * (titleSize + 5)),
    );
    y += 28 + (titleLines.length - 1) * (titleSize + 5);
    ctx.fillStyle = TEXT_SOFT;
    ctx.font = `500 14px ${FONT}`;
    ctx.fillText(fitText(ctx, data.customer, INNER), PAD, y + 14);
    y += 14 + 14;

    // Dates on glass.
    const datesH = 58;
    glass(ctx, PAD, y, INNER, datesH, 16);
    ctx.font = `600 10px ${FONT}`;
    ctx.fillStyle = TEXT_DIM;
    ctx.fillText(data.labels.start.toUpperCase(), PAD + 14, y + 21);
    fillRight(ctx, data.labels.end.toUpperCase(), WIDTH - PAD - 14, y + 21);
    ctx.font = `700 14px ${FONT}`;
    ctx.fillStyle = TEXT_MAIN;
    fillRight(ctx, data.end, WIDTH - PAD - 14, y + 41);
    ctx.fillText(data.start, PAD + 14, y + 41);
    ctx.textAlign = 'center';
    ctx.font = `800 12.5px ${FONT}`;
    ctx.fillStyle = ORANGE_HI;
    ctx.fillText(data.days, WIDTH / 2, y + 33);
    ctx.textAlign = 'left';
    y += datesH + 12;

    // Bike swap: which bike from when to when.
    if (data.segments.length) {
        const segmentH = 40;
        const blockH = 8 + data.segments.length * segmentH + 4;
        glass(ctx, PAD, y, INNER, blockH, 16);
        data.segments.forEach((segment, index) => {
            const sy = y + 8 + index * segmentH;

            if (index > 0) {
                ctx.fillStyle = 'rgba(255,255,255,0.08)';
                ctx.fillRect(PAD + 14, sy, INNER - 28, 1);
            }

            ctx.font = `800 12.5px ${FONT}`;
            ctx.fillStyle = ORANGE_HI;
            ctx.fillText(`${index + 1}`, PAD + 14, sy + 17);
            ctx.font = `700 13px ${FONT}`;
            ctx.fillStyle = TEXT_MAIN;
            ctx.fillText(
                fitText(ctx, segment.vehicle, INNER - 50),
                PAD + 32,
                sy + 17,
            );
            ctx.font = `500 12px ${FONT}`;
            ctx.fillStyle = TEXT_SOFT;
            ctx.fillText(
                fitText(ctx, `${segment.start} → ${segment.end}`, INNER - 50),
                PAD + 32,
                sy + 33,
            );
        });
        y += blockH + 12;
    }

    // Extra details (deposit, prepayment, helmets, delivery, note).
    if (data.rows.length) {
        ctx.font = `600 13px ${FONT}`;
        const valueW = INNER - 28 - 96;
        const layout = data.rows.map((row) => ({
            row,
            lines: wrap(ctx, row.value, valueW, 3),
        }));
        const rowsH =
            12 +
            layout.reduce((sum, item) => sum + 12 + item.lines.length * 17, 0) +
            2;
        glass(ctx, PAD, y, INNER, rowsH, 16);
        let ry = y + 12;
        layout.forEach((item, index) => {
            if (index > 0) {
                ctx.fillStyle = 'rgba(255,255,255,0.08)';
                ctx.fillRect(PAD + 14, ry - 6, INNER - 28, 1);
            }

            ctx.font = `500 12.5px ${FONT}`;
            ctx.fillStyle = TEXT_SOFT;
            ctx.fillText(item.row.label, PAD + 14, ry + 13);
            ctx.font = `600 13px ${FONT}`;
            ctx.fillStyle = TEXT_MAIN;
            item.lines.forEach((line, i) =>
                fillRight(
                    ctx,
                    line,
                    WIDTH - PAD - 14,
                    ry + 13 + i * 17,
                    valueW,
                ),
            );
            ry += 12 + item.lines.length * 17;
        });
        y += rowsH + 12;
    }

    // Total.
    if (data.total) {
        ctx.fillStyle = 'rgba(255,255,255,0.14)';

        for (let x = PAD; x < WIDTH - PAD; x += 7) {
            ctx.fillRect(x, y, 4, 1);
        }

        y += 12;

        // Discount: "Discount −17%" on the left, the list price struck out on the right.
        if (data.originalTotal) {
            const tag = `${data.labels.discount} ${data.discount ?? ''}`.trim();
            ctx.font = `700 12.5px ${FONT}`;
            const tagW = ctx.measureText(tag).width + 18;
            roundRect(ctx, PAD, y + 2, tagW, 22, 11);
            ctx.fillStyle = 'rgba(52, 199, 89, 0.22)';
            ctx.fill();
            ctx.fillStyle = '#5fe08a';
            ctx.fillText(tag, PAD + 9, y + 17.5);

            ctx.font = `600 16px ${FONT}`;
            ctx.fillStyle = TEXT_SOFT;
            const oldW = Math.min(
                ctx.measureText(data.originalTotal).width,
                INNER - tagW - 14,
            );
            // Anchored at the right edge, so it can never leave the card.
            fillRight(ctx, data.originalTotal, WIDTH - PAD, y + 19, oldW);
            ctx.fillStyle = 'rgba(255, 120, 100, 0.9)';
            ctx.fillRect(WIDTH - PAD - oldW - 2, y + 13, oldW + 4, 1.6);
            y += 30;
        }

        const label = data.perDay
            ? `${data.labels.total} (${data.perDay})`
            : data.labels.total;
        // Shrink the price (never cut it) until it fits the card.
        let priceSize = 28;
        ctx.font = `800 ${priceSize}px ${FONT}`;

        while (priceSize > 16 && ctx.measureText(data.total).width > INNER) {
            priceSize -= 1;
            ctx.font = `800 ${priceSize}px ${FONT}`;
        }

        const priceW = Math.min(ctx.measureText(data.total).width, INNER);
        ctx.font = `500 13px ${FONT}`;
        ctx.fillStyle = TEXT_SOFT;
        // Phones draw wider glyphs: when the label would touch the price, put it on its own line.
        const stacked = ctx.measureText(label).width > INNER - priceW - 14;

        if (stacked) {
            ctx.fillText(fitText(ctx, label, INNER), PAD, y + 12);
            y += 22;
        } else {
            ctx.fillText(label, PAD, y + 26);
        }

        // One solid colour (Safari shifts gradient text), anchored at the right
        // edge so a different measured width on iPhone can't push it off the card.
        ctx.font = `800 ${priceSize}px ${FONT}`;
        ctx.fillStyle = ORANGE_HI;
        fillRight(ctx, data.total, WIDTH - PAD, y + 28, priceW);
        y += 40;
    }

    // Contacts: WhatsApp, Telegram and the office.
    if (data.contacts.length) {
        y += 4;
        const rowH = 28;
        const boxH = data.contacts.length * rowH + 12;
        glass(ctx, PAD, y, INNER, boxH, 16);
        data.contacts.forEach((contact, index) => {
            const cy = y + 6 + index * rowH + rowH / 2;

            if (index > 0) {
                ctx.fillStyle = 'rgba(255,255,255,0.08)';
                ctx.fillRect(PAD + 14, cy - rowH / 2, INNER - 28, 1);
            }

            contactIcon(ctx, contact.kind, PAD + 24, cy);
            ctx.textBaseline = 'middle';
            ctx.font = `500 12.5px ${FONT}`;
            ctx.fillStyle = TEXT_SOFT;
            ctx.fillText(contact.label, PAD + 42, cy);
            ctx.font = `700 13px ${FONT}`;
            ctx.fillStyle = contact.kind === 'maps' ? TEXT_MAIN : ORANGE_HI;
            fillRight(
                ctx,
                fitText(ctx, contact.value, INNER - 140),
                WIDTH - PAD - 14,
                cy,
            );
            ctx.textBaseline = 'alphabetic';
        });
        y += boxH + 10;
    } else {
        y += 4;
    }

    // QR that opens the new office in Google Maps.
    if (qr && data.qrUrl) {
        const qrSize = 124;
        const tx = PAD + 10 + qrSize + 14;
        const tw = WIDTH - PAD - 14 - tx;
        ctx.font = `600 13px ${FONT}`;
        const caption = wrap(ctx, data.qrCaption, tw, 3);
        ctx.font = `700 13px ${FONT}`;
        const place = wrap(ctx, data.qrPlace, tw, 2);
        ctx.font = `500 11.5px ${FONT}`;
        const old = wrap(ctx, data.qrOld, tw, 3);
        const blockH =
            caption.length * 17 + 6 + place.length * 17 + 6 + old.length * 15;
        const boxH = Math.max(qrSize + 20, blockH + 22);
        glass(ctx, PAD, y, INNER, boxH, 18);

        drawQr(ctx, qr, PAD + 10, y + (boxH - qrSize) / 2, qrSize);

        let ty = y + (boxH - blockH) / 2 + 12;
        ctx.font = `600 13px ${FONT}`;
        ctx.fillStyle = TEXT_MAIN;
        caption.forEach((line) => {
            ctx.fillText(line, tx, ty);
            ty += 17;
        });
        ty += 6;
        ctx.font = `700 13px ${FONT}`;
        ctx.fillStyle = ORANGE_HI;
        place.forEach((line) => {
            ctx.fillText(line, tx, ty);
            ty += 17;
        });
        ty += 6;
        ctx.font = `500 11.5px ${FONT}`;
        ctx.fillStyle = TEXT_DIM;
        old.forEach((line) => {
            ctx.fillText(line, tx, ty);
            ty += 15;
        });
        y += boxH + 12;
    }

    ctx.font = `500 11.5px ${FONT}`;
    ctx.fillStyle = TEXT_DIM;
    ctx.textAlign = 'center';
    ctx.fillText(fitText(ctx, data.footer, INNER), WIDTH / 2, y + 12);
    ctx.textAlign = 'left';
    ctx.restore();

    return y + 12 + PAD;
}

export const SHARE_CARD_WIDTH = WIDTH;
