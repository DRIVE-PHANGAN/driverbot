const assert = require('node:assert/strict');
const test = require('node:test');
const {rentalDailyAverage, rentalDailyAverageLine} = require('../utils/rentalPresentation');

test('actual snapshot final rental price/day wins over legacy total, deposits and tariff key', () => {
  const rental = {total_price: 9999, price: {final_total: 1650, total_days: 5, currency: 'THB'}, deposit: 5000, prepayment: 1500, tier_key: '1d'};
  assert.equal(rentalDailyAverage(rental), 330);
  assert.match(rentalDailyAverageLine(rental, 'en'), /Rental days: 5.*330 THB/);
  assert.match(rentalDailyAverageLine(rental, 'ru'), /Дней аренды: 5.*330 THB/);
  assert.match(rentalDailyAverageLine(rental, 'ua'), /Днів оренди: 5.*330 THB/);
  assert.equal(rental.total_price, 9999);
});
test('mixed-season or manual prices keep the actual mean; only the display is rounded', () => {
  assert.equal(rentalDailyAverage({total_price: 1000, total_days: 3}), 1000 / 3);
  assert.match(rentalDailyAverageLine({total_price: 1000, total_days: 3}, 'en'), /333 THB/);
  assert.equal(rentalDailyAverage({total_price: 0, total_days: 5}), 0);
  for (const total of [undefined, null, '', 'abc', -1]) assert.equal(rentalDailyAverage({total_price: total, total_days: 5}), null);
  assert.equal(rentalDailyAverageLine({total_price: null, total_days: 5}, 'en'), '');
});

test('saved 37-day rental displays a whole daily average in every language without changing the snapshot', () => {
  const rental = {
    start_date: '2027-02-10',
    end_date: '2027-03-19',
    price: {final_total: 9677, total_days: 37, currency: 'THB'},
  };
  const original = structuredClone(rental);
  assert.equal(rentalDailyAverage(rental), 9677 / 37);
  for (const lang of ['en', 'ru', 'ua']) {
    const line = rentalDailyAverageLine(rental, lang);
    assert.match(line, /262 THB/);
    assert.doesNotMatch(line, /261[.,]54/);
  }
  assert.deepEqual(rental, original);
});
