// "Website images" in the admin "Website design" panel. The server side is
// app/Domain/Website/WebsiteImages.php and Media/WebsiteDesignRaster.php; the
// crop below follows the same arithmetic, so the frames the owner sees match the
// pictures the server makes.

export type WebsiteImageVariant = 'detail' | 'card';

export type WebsiteImageSlot = {
    key: string;
    fit: 'cover' | 'contain';
    phone: boolean;
    custom: boolean;
    focus: [number, number] | null;
    uploadedAt: string | null;
    variants: Partial<
        Record<
            WebsiteImageVariant,
            { width: number; height: number; default: string; url: string }
        >
    >;
};

export type WebsiteImagesConfig = {
    slots: WebsiteImageSlot[];
    footer: Record<string, 'road' | 'viewpoint'>;
    footerDefaults: Record<string, 'road' | 'viewpoint'>;
    maxBytes: number;
    minSide: number;
};

export const ACCEPTED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

const ACCEPTED_EXTENSIONS = /\.(?:jpe?g|png|webp)$/i;

export type FileProblem = 'type' | 'size' | null;

/** A first check in the browser; the server checks the real bytes again. */
export function fileProblem(
    file: { name: string; type: string; size: number },
    maxBytes: number,
): FileProblem {
    const typeOk =
        ACCEPTED_TYPES.includes(file.type) ||
        (file.type === '' && ACCEPTED_EXTENSIONS.test(file.name));

    if (!typeOk) {
        return 'type';
    }

    return file.size > maxBytes || file.size === 0 ? 'size' : null;
}

/** Focus point in whole percent from a click inside the picture. */
export function focusFromPoint(
    rect: { left: number; top: number; width: number; height: number },
    x: number,
    y: number,
): [number, number] {
    const clamp = (value: number) =>
        Math.max(0, Math.min(100, Math.round(value)));

    if (rect.width <= 0 || rect.height <= 0) {
        return [50, 50];
    }

    return [
        clamp(((x - rect.left) / rect.width) * 100),
        clamp(((y - rect.top) / rect.height) * 100),
    ];
}

/**
 * The part of the picture a "cover" frame keeps, in percent of the picture:
 * the frame is filled, and the cut is centred on the focus point as far as the
 * picture allows.
 */
export function coverCrop(
    image: { width: number; height: number },
    target: { width: number; height: number },
    focus: [number, number],
): { left: number; top: number; width: number; height: number } {
    if (image.width <= 0 || image.height <= 0) {
        return { left: 0, top: 0, width: 100, height: 100 };
    }

    const scale = Math.max(
        target.width / image.width,
        target.height / image.height,
    );
    const cropWidth = Math.min(image.width, target.width / scale);
    const cropHeight = Math.min(image.height, target.height / scale);
    const left = Math.max(
        0,
        Math.min(
            image.width - cropWidth,
            (focus[0] / 100) * image.width - cropWidth / 2,
        ),
    );
    const top = Math.max(
        0,
        Math.min(
            image.height - cropHeight,
            (focus[1] / 100) * image.height - cropHeight / 2,
        ),
    );

    return {
        left: (left / image.width) * 100,
        top: (top / image.height) * 100,
        width: (cropWidth / image.width) * 100,
        height: (cropHeight / image.height) * 100,
    };
}

export const SLOT_LABELS: Record<string, [string, string]> = {
    hero: ['Home: top picture', 'Главная: большая картинка вверху'],
    footerRoad: [
        'Footer “Time to ride”: road',
        'Подвал «Пора в дорогу»: дорога',
    ],
    footerViewpoint: [
        'Footer “Time to ride”: viewpoint',
        'Подвал «Пора в дорогу»: смотровая',
    ],
    termsHero: ['Rental terms: top picture', 'Условия аренды: картинка вверху'],
    contactBg: ['Contact page background', 'Контакты: фон страницы'],
    ridesCircle: [
        'Home: scooters and cars circle',
        'Главная: круг «скутеры и авто»',
    ],
    maskScooters: ['Circle: scooters glow', 'Круг: подсветка скутеров'],
    maskCars: ['Circle: cars glow', 'Круг: подсветка авто'],
    logo: ['Logo', 'Логотип'],
    share: ['Link preview picture', 'Картинка для превью ссылки'],
};

export const SLOT_HINTS: Record<string, [string, string]> = {
    hero: [
        'Wide photo. A separate tall cut is made for phones.',
        'Широкое фото. Для телефонов отдельно вырезается вертикальная часть.',
    ],
    footerRoad: [
        'Behind the “Time to ride” block at the bottom of the pages that use the road.',
        'Фон блока «Пора в дорогу» внизу страниц, где выбрана дорога.',
    ],
    footerViewpoint: [
        'Behind the “Time to ride” block on pages that use the viewpoint.',
        'Фон блока «Пора в дорогу» на страницах, где выбрана смотровая.',
    ],
    termsHero: [
        'Wide picture behind the rental terms heading.',
        'Широкая картинка за заголовком условий аренды.',
    ],
    contactBg: [
        'Background of the contact page. As designed it is the home picture.',
        'Фон страницы контактов. По умолчанию та же картинка, что на главной.',
    ],
    ridesCircle: [
        'Square picture with a scooter on the left and a car on the right.',
        'Квадратная картинка: скутер слева, машина справа.',
    ],
    maskScooters: [
        'Transparent PNG of the same square as the circle; it glows over the scooter.',
        'Прозрачный PNG того же квадрата, что и круг: светится поверх скутера.',
    ],
    maskCars: [
        'Transparent PNG of the same square as the circle; it glows over the car.',
        'Прозрачный PNG того же квадрата, что и круг: светится поверх машины.',
    ],
    logo: [
        'Wide PNG with a transparent background, in the header and footer.',
        'Горизонтальный PNG с прозрачным фоном: в шапке и подвале сайта.',
    ],
    share: [
        'Shown in WhatsApp, Telegram and other apps when someone sends a link to the site. 1200×630. Vehicle pages with their own cover use the cover. Apps keep an old preview for a while.',
        'Показывается в WhatsApp, Telegram и других приложениях, когда кто-то отправляет ссылку на сайт. Размер 1200×630. У страниц байков со своей обложкой в превью идёт обложка. Мессенджеры какое-то время могут показывать старое превью.',
    ],
};

export const FOOTER_PAGE_LABELS: Record<string, [string, string]> = {
    home: ['Home', 'Главная'],
    scooters: ['Scooters', 'Скутеры'],
    cars: ['Cars', 'Авто'],
    vehicle: ['Vehicle page', 'Страница транспорта'],
    'island-guide': ['Island guide', 'Гид по острову'],
    'how-it-works': ['How it works', 'Как это работает'],
    terms: ['Rental terms', 'Условия аренды'],
    contact: ['Contact', 'Контакты'],
    other: ['Other pages', 'Остальные страницы'],
};
