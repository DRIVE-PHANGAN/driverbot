import assert from 'node:assert/strict';
import test from 'node:test';
import {
    OFFICE_QR_URL,
    plural,
    sameOriginPath,
    shareCardData,
    shareDate,
    shareMoney,
    whatsappLink,
    shareText,
} from '../../resources/js/lib/bookingShareCard.ts';

const booking = {
    public_id: 'DP-1284',
    customer: { name: 'Anna Petrova' },
    vehicle: { name: 'Honda PCX 160' },
    starts_on: '2026-12-20',
    ends_on: '2026-12-27',
    pickup_time: '10:00:00',
    return_time: '10:00',
    total_days: 7,
    price: { final_total: 2450, currency: 'THB' },
    deposit_note: 'Return with a full tank',
    passport_held_as_deposit: false,
    payments: {
        prepayment: { amount: '500.00', currency: 'THB', received: true },
        deposit: { amount: '3000.00', currency: 'THB', received: false },
    },
    options: {
        helmets_quantity: 2,
        delivery_required: true,
        delivery_address: 'Haad Rin, Sunrise resort',
    },
};

test('dates, money and day counts read naturally in both languages', () => {
    assert.equal(shareDate('2026-12-20', '10:00:00', 'en'), '20 Dec, 10:00');
    assert.equal(shareDate('2026-05-03', null, 'ru'), '3 мая');
    assert.equal(shareMoney(2450, 'THB'), '2 450 ฿');
    assert.equal(shareMoney('120.40', 'usd'), '120 USD');
    assert.equal(shareMoney(null, 'THB'), null);
    assert.equal(plural(1, ['день', 'дня', 'дней'], 'ru'), 'день');
    assert.equal(plural(3, ['день', 'дня', 'дней'], 'ru'), 'дня');
    assert.equal(plural(12, ['день', 'дня', 'дней'], 'ru'), 'дней');
    assert.equal(plural(1, ['day', 'days', 'days'], 'en'), 'day');
});

test('the card shows price, deposit and the noted details', () => {
    const data = shareCardData(booking, 'en', 'https://wa.me/66971819946');

    assert.equal(data.vehicle, 'Honda PCX 160');
    assert.equal(data.customer, 'Anna Petrova');
    assert.equal(data.start, '20 Dec, 10:00');
    assert.equal(data.end, '27 Dec, 10:00');
    assert.equal(data.days, '7 days');
    assert.equal(data.total, '2 450 ฿');
    assert.equal(data.perDay, '350 ฿/day');
    assert.deepEqual(
        data.rows.map((row) => row.label),
        ['Deposit', 'Prepaid', 'Helmets', 'Delivery', 'Note'],
    );
    assert.equal(data.rows[0].value, '3 000 ฿');
    assert.equal(data.rows[1].value, '500 ฿ · received');
    assert.equal(data.rows[3].value, 'Haad Rin, Sunrise resort');
});

test('a passport deposit and missing extras stay tidy', () => {
    const data = shareCardData(
        {
            ...booking,
            deposit_note: null,
            passport_held_as_deposit: true,
            payments: {},
            options: {
                helmets_quantity: 0,
                delivery_required: false,
                delivery_address: null,
            },
        },
        'ru',
        null,
    );

    assert.deepEqual(data.rows, [
        { label: 'Депозит', value: 'Паспорт' },
        { label: 'Предоплата', value: '—' },
    ]);
    assert.equal(data.qrUrl, OFFICE_QR_URL);
    assert.equal(data.qrPlace, 'DRIVE PHANGAN - Baan Tai');
    assert.match(
        data.qrOld,
        /^Старый офис: Mobikes and cars rental \(DRIVE PHANGAN\)$/,
    );
    assert.equal(data.days, '7 дней');
});

test('the QR opens WhatsApp with the booking number typed in', () => {
    assert.equal(
        whatsappLink('https://wa.me/66971819946', 'DP-1284', 'en'),
        'https://wa.me/66971819946?text=Hi!%20My%20booking%20%23DP-1284',
    );
    assert.equal(
        whatsappLink('https://example.com/66971819946', 'X', 'en'),
        null,
    );
    assert.equal(whatsappLink(null, 'X', 'en'), null);
});

test('stored photos are loaded from the admin host itself', () => {
    const origin = 'https://admin.drivephangan.com';

    assert.equal(
        sameOriginPath(
            'https://drivephangan.com/storage/vehicles/4/a.jpg',
            origin,
        ),
        '/storage/vehicles/4/a.jpg',
    );
    assert.equal(
        sameOriginPath('/storage/vehicles/4/a.jpg', origin),
        '/storage/vehicles/4/a.jpg',
    );
    assert.equal(sameOriginPath('https://cdn.example.com/x.jpg', origin), null);
    assert.equal(sameOriginPath(null, origin), null);
});

test('contacts: WhatsApp with the booking typed, Telegram handle, office map; unsafe links dropped', () => {
    const data = shareCardData(booking, 'en', 'https://wa.me/66971819946', {
        telegram: 'https://t.me/KohPhanganDrive',
        maps: 'https://maps.google.com/?q=9.7010743,100.0317646',
    });

    assert.deepEqual(
        data.contacts.map((contact) => [contact.kind, contact.value]),
        [
            ['whatsapp', '+66971819946'],
            ['telegram', '@KohPhanganDrive'],
            ['maps', 'DRIVE PHANGAN - Baan Tai'],
        ],
    );
    assert.match(
        shareText(data),
        /WhatsApp: https:\/\/wa\.me\/66971819946\?text=/,
    );
    assert.match(shareText(data), /Telegram: https:\/\/t\.me\/KohPhanganDrive/);
    assert.match(
        shareText(data),
        /Our office: https:\/\/maps\.google\.com\/\?q=9\.7010743,100\.0317646/,
    );

    const unsafe = shareCardData(booking, 'ru', null, {
        telegram: 'https://evil.example/x',
        maps: 'javascript:alert(1)',
    });
    assert.deepEqual(unsafe.contacts, []);
});

test('a rental with a bike swap shows each bike with its own dates and one number', () => {
    const swap = {
        ...booking,
        public_id: 'second-piece',
        vehicle: { name: 'PCX Red → PCX Silver' },
        swap_chain: {
            bookings: [
                {
                    public_id: '01a2b560-0000-4000-8000-000000000001',
                    vehicle_name: 'PCX 160cc, ABS, Red, 2023',
                    starts_on: '2026-12-30',
                    ends_on: '2027-01-05',
                    pickup_time: '12:00',
                    return_time: '12:00',
                    removed: false,
                },
                {
                    public_id: 'a5ad9dc3-0000-4000-8000-000000000002',
                    vehicle_name: 'PCX 150cc, Silver, 2018',
                    starts_on: '2027-01-05',
                    ends_on: '2027-01-07',
                    pickup_time: '12:00',
                    return_time: '12:00',
                    removed: false,
                },
                {
                    public_id: 'cancelled',
                    vehicle_name: 'Old',
                    starts_on: '2027-01-01',
                    ends_on: '2027-01-02',
                    pickup_time: null,
                    return_time: null,
                    removed: true,
                },
            ],
        },
    };
    const en = shareCardData(swap, 'en', null);
    assert.equal(en.vehicle, '2 bikes · with a swap');
    assert.equal(en.reference, '01a2b560-0000-4000-8000-000000000001');
    assert.deepEqual(en.segments, [
        {
            vehicle: 'PCX 160cc, ABS, Red, 2023',
            start: '30 Dec, 12:00',
            end: '5 Jan, 12:00',
        },
        {
            vehicle: 'PCX 150cc, Silver, 2018',
            start: '5 Jan, 12:00',
            end: '7 Jan, 12:00',
        },
    ]);
    assert.match(
        shareText(en),
        /2\. PCX 150cc, Silver, 2018: 5 Jan, 12:00 → 7 Jan, 12:00/,
    );
    assert.equal(
        shareCardData(swap, 'ru', null).vehicle,
        '2 байка · со сменой',
    );
    assert.deepEqual(shareCardData(booking, 'en', null).segments, []);
});

test('deposit and prepayment rows are always there, so cards keep one size', () => {
    const data = shareCardData(
        {
            ...booking,
            deposit_note: null,
            passport_held_as_deposit: false,
            payments: {},
            options: {
                helmets_quantity: 0,
                delivery_required: false,
                delivery_address: null,
            },
        },
        'en',
        null,
    );

    assert.deepEqual(data.rows, [
        { label: 'Deposit', value: '—' },
        { label: 'Prepaid', value: '—' },
    ]);
});

test('a lower agreed price shows the list price struck out and the discount', () => {
    const data = shareCardData(
        {
            ...booking,
            price: {
                final_total: 2400,
                currency: 'THB',
                calculated_total: '2899.5',
                rounded_total: 2900,
            },
        },
        'en',
        null,
    );

    assert.equal(data.total, shareMoney(2400, 'THB'));
    assert.equal(data.originalTotal, shareMoney(2900, 'THB'));
    assert.equal(data.discount, '−17%');
    assert.match(shareText(data), /was .*2.?900.*−17%/);
});

test('no discount line when the price is the list price', () => {
    const data = shareCardData(
        {
            ...booking,
            price: {
                final_total: 2400,
                currency: 'THB',
                calculated_total: '2400.4',
                rounded_total: 2400,
            },
        },
        'ru',
        null,
    );

    assert.equal(data.originalTotal, null);
    assert.equal(data.discount, null);
});

test('the 1-day price for the same days is the price before discount; delivery shows its fee', () => {
    const data = shareCardData(
        {
            ...booking,
            price: {
                final_total: 5700,
                currency: 'THB',
                calculated_total: '5700',
                rounded_total: 5700,
                list_total: 6400,
            },
            options: {
                helmets_quantity: 0,
                delivery_required: true,
                delivery_address: 'Thong Sala Pier',
                delivery_start_fee_thb: 300,
                delivery_finish_fee_thb: null,
            },
        },
        'en',
        null,
        { maps: 'https://maps.google.com/?q=9.7010743,100.0317646' },
    );

    assert.equal(data.originalTotal, shareMoney(6400, 'THB'));
    assert.equal(data.discount, '−11%');
    assert.deepEqual(
        data.rows.find((row) => row.label === 'Delivery'),
        {
            label: 'Delivery',
            value: `Thong Sala Pier · ${shareMoney(300, 'THB')}`,
        },
    );
    assert.equal(data.qrUrl, OFFICE_QR_URL);
    // cid 15262540543724696255 = 0xd3cf6fc296b532bf, the Baan Tai office.
    assert.equal(
        BigInt(new URL(data.qrUrl).searchParams.get('cid')),
        0xd3cf6fc296b532bfn,
    );
});
