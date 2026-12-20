import assert from 'node:assert/strict';
import test from 'node:test';
import {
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
    assert.equal(shareMoney(2450, 'THB'), '2 450 ฿');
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
    assert.equal(data.total, '2 450 ฿');
    assert.equal(data.perDay, '350 ฿/day');
    assert.deepEqual(
        data.rows.map((row) => row.label),
        ['Deposit', 'Prepaid', 'Helmets', 'Delivery', 'Note'],
    );
    assert.equal(data.rows[0].value, '3 000 ฿');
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

    assert.deepEqual(data.rows, [{ label: 'Депозит', value: 'Паспорт' }]);
    assert.equal(data.qrUrl, null);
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
            ['maps', 'Ban Tai · Google Maps'],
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
