const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const {runInNewContext} = require('node:vm');

const bot = process.env.C06_PREPAYMENT_BOT_SOURCE_ROOT || path.resolve(__dirname, '..');
const file = process.env.C06_PREPAYMENT_BOT_DETAILS || path.join(bot, 'handlers/laravel_rent_details.js');
const source = fs.readFileSync(file, 'utf8');
const start = source.indexOf('function buildDetailsPayload(');
const end = source.indexOf('\nasync function handleLaravelRentDetailsWithDeps', start);
assert.ok(start >= 0 && end > start);
const {t} = require(path.join(bot, 'utils/i18n'));
const {escapeHtml, tHtml} = require(path.join(bot, 'utils/html'));
// Execute the actual complete payload builder, with actual translations/HTML
// escaping. Unrelated date/category/screen helpers are pure boundary doubles;
// no gateway, bot SDK, .env, Telegram or network is loaded or called.
const build = runInNewContext(`(${source.slice(start, end)})`, {
  t, tHtml, escapeHtml,
  displayPeriod: () => ({start: '2026-08-10', end: '2026-08-13'}),
  rentalDays: () => 3,
  createdLabel: () => '',
  cancellationReason: () => '',
  localizedStatus: () => 'Pending',
  rentalVehicleName: () => 'Synthetic vehicle',
  localizedCategory: () => 'Scooter',
  rentalDailyAverageLine: () => '',
  preview: value => value,
});
function paymentLine(text, lang, key) {
  return text.split('\n').find(line => line.startsWith(`${escapeHtml(t(lang, `rent_payment_${key}`))}: `));
}
for (const lang of ['en', 'ru', 'ua']) {
  test(`${lang}: unknown payments show existing TBD without implying due or received`, () => {
    const rental = {total_price: 850, payments: {
      prepayment: {amount: null, currency: 'THB', received: false},
      deposit: {amount: null, currency: null, received: false},
    }};
    const original = JSON.stringify(rental);
    const result = build(rental, lang);
    for (const key of ['prepayment', 'deposit']) {
      assert.equal(paymentLine(result.text, lang, key), `${escapeHtml(t(lang, `rent_payment_${key}`))}: ${escapeHtml(t(lang, 'booking_price_tbd'))}`);
    }
    assert.equal(JSON.stringify(rental), original);
  });
  test(`${lang}: explicit existing amounts/currencies and independent receipt statuses remain visible`, () => {
    const result = build({total_price: 850, payments: {
      prepayment: {amount: '1500.00', currency: 'THB', received: true},
      deposit: {amount: '200.00', currency: 'USD', received: false},
    }}, lang);
    assert.equal(paymentLine(result.text, lang, 'prepayment'), tHtml(lang, 'rent_payment_line', {label: t(lang, 'rent_payment_prepayment'), amount: '1500.00 THB', status: t(lang, 'rent_payment_received')}));
    assert.equal(paymentLine(result.text, lang, 'deposit'), tHtml(lang, 'rent_payment_line', {label: t(lang, 'rent_payment_deposit'), amount: '200.00 USD', status: t(lang, 'rent_payment_due')}));
  });
  test(`${lang}: explicitly entered zero is still a known amount`, () => {
    const result = build({total_price: 850, payments: {prepayment: {amount: '0.00', currency: 'THB', received: false}}}, lang);
    assert.equal(paymentLine(result.text, lang, 'prepayment'), tHtml(lang, 'rent_payment_line', {label: t(lang, 'rent_payment_prepayment'), amount: '0.00 THB', status: t(lang, 'rent_payment_due')}));
  });
}
