const assert = require('node:assert/strict');
const test = require('node:test');
const Module = require('node:module');

test('legacy details handler renders actual rental days and mean, excluding deposit', async () => {
  const connectPath = require.resolve('../connect');
  const detailsPath = require.resolve('../handlers/rent_details');
  const previousConnect = require.cache[connectPath];
  const previousDetails = require.cache[detailsPath];
  const previousMode = process.env.BOT_DATA_MODE;
  const queried = [];
  const rental = {id: 41, user_id: 77, bike_name: 'Synthetic legacy vehicle', status: 'approved', start_date: '2026-11-10', end_date: '2026-11-15', total_price: 1650, deposit_required: 5000};
  const fakeDb = (table) => {
    const chain = {};
    for (const method of ['join', 'where', 'andWhere', 'select']) chain[method] = (...args) => { queried.push({table, method, args}); return chain; };
    chain.first = async () => table === 'users' ? {id: 77} : {...rental};
    return chain;
  };
  const stub = new Module(connectPath, module);
  stub.filename = connectPath; stub.loaded = true; stub.exports = fakeDb;
  require.cache[connectPath] = stub;
  delete require.cache[detailsPath];
  process.env.BOT_DATA_MODE = 'legacy';
  let rendered;
  try {
    const handler = require('../handlers/rent_details');
    await handler({from: {id: 100500}, callbackQuery: {data: 'rent:details:41'}, session: {lang: 'en'}, editMessageText: async (text, options) => { rendered = {text, options}; }});
    assert.match(rendered.text, /Rental days: 5.*Average per rental day: 330 THB/);
    assert.doesNotMatch(rendered.text, /Average per rental day: (?:1000|1330|1650)/);
    assert.equal(rendered.options.parse_mode, 'HTML');
    assert.ok(queried.some(item => item.table === 'rentals' && item.method === 'andWhere' && item.args[0] === 'rentals.user_id' && item.args[1] === 77));
    assert.equal(rental.total_price, 1650);
  } finally {
    if (previousMode === undefined) delete process.env.BOT_DATA_MODE; else process.env.BOT_DATA_MODE = previousMode;
    if (previousConnect) require.cache[connectPath] = previousConnect; else delete require.cache[connectPath];
    if (previousDetails) require.cache[detailsPath] = previousDetails; else delete require.cache[detailsPath];
  }
});
