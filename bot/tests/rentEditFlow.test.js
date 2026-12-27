const test = require("node:test");
const assert = require("node:assert/strict");
const {createRentEditHandler, handleRentEditAddress} = require("../handlers/laravel_rent_edit");
const {buildDetailsPayload} = require("../handlers/laravel_rent_details");

const ID = "11111111-2222-3333-4444-555555555555";

function rental(overrides = {}) {
  return {
    booking_public_id: ID, bike_name: "Honda PCX", start_date: "2027-03-10", end_date: "2027-03-16",
    pickup_time: "12:00", return_time: "12:00", helmets_qty: 1, delivery_required: false, delivery_address: null,
    changes: {can_change_dates: true, can_change_options: true, cutoff_days: 17},
    cancellation: {cutoff_days: 17, manager_telegram: "@drive_manager"},
    ...overrides,
  };
}

function harness(current = rental(), calls = []) {
  const screens = [];
  const ctx = {from: {id: 7}, session: {}, callbackQuery: {data: ""}, answerCallbackQuery: async () => {}};
  const handler = createRentEditHandler({
    getBooking: async () => current,
    changeDates: async (_ctx, id, body) => {
      calls.push(["dates", body]);
      if (body.preview) return {total_days: 6, final_total: 1800, currency: "THB"};
      current = rental({start_date: body.starts_on, end_date: body.ends_on, pickup_time: body.time, return_time: body.time});
      return current;
    },
    updateOptions: async (_ctx, id, body) => {
      calls.push(["options", body]);
      current = rental({helmets_qty: body.helmets_quantity, delivery_required: body.delivery_required, delivery_address: body.delivery_address});
      return current;
    },
    renderer: {renderText: async (_ctx, screen) => { screens.push(screen); }},
  });
  const tap = async (data) => { ctx.callbackQuery.data = data; await handler(ctx); return screens.at(-1); };
  return {ctx, tap, screens, calls};
}

const buttons = (screen) => screen.replyMarkup.inline_keyboard.flat().map((b) => b.callback_data);

test("booking details offer «Change booking» when the customer may change it", () => {
  const ru = buildDetailsPayload({...rental(), id: ID, status: "approved", total_price: 1800, currency: "THB"}, "ru");
  assert.ok(ru.replyMarkup.inline_keyboard.flat().some((b) => b.callback_data === `rent:edit:${ID}` && /Изменить бронь/.test(b.text)));
  const closed = buildDetailsPayload({...rental({changes: {can_change_dates: false, can_change_options: false}}), id: ID, status: "completed"}, "ru");
  assert.ok(!closed.replyMarkup.inline_keyboard.flat().some((b) => b.callback_data.startsWith("rent:edit:")));
});

test("options are collected and saved once, with the address asked when delivery is turned on", async () => {
  const {ctx, tap, calls} = harness();
  let screen = await tap(`rent:edit:${ID}`);
  assert.match(screen.text, /не позднее чем за 17 дней/);
  assert.match(screen.text, /Шлемы и доставку можно менять в любое время/);
  assert.ok(!buttons(screen).includes("redit:save"));
  await tap("redit:helm:+");
  screen = await tap("redit:delivery");
  assert.match(screen.text, /адрес доставки/i);
  assert.equal(ctx.session.step, "waiting_for_rent_edit_address");
  ctx.message = {text: "Haad Rin resort"};
  const rendered = [];
  await handleRentEditAddress(ctx, {getBooking: async () => rental(), renderer: {renderText: async (_c, s) => rendered.push(s)}});
  assert.match(rendered[0].text, /Haad Rin resort/);
  assert.match(rendered[0].text, /несохранённые изменения/);
  assert.equal(calls.length, 0);
  screen = await tap("redit:save");
  assert.deepEqual(calls, [["options", {helmets_quantity: 2, delivery_required: true, delivery_address: "Haad Rin resort"}]]);
  assert.match(screen.text, /Изменения сохранены/);
});

test("dates: start, end, one time, price preview, then confirm", async () => {
  const {tap, calls} = harness();
  await tap(`rent:edit:${ID}`);
  let screen = await tap("redit:dates");
  assert.match(screen.text, /новую дату начала/);
  assert.ok(buttons(screen).some((d) => d.startsWith("redit:d:")));
  assert.ok(buttons(screen).includes("redit:menu"));
  screen = await tap("redit:d:2027-04-01");
  assert.match(screen.text, /минимум 5 суток/);
  screen = await tap("redit:d:2027-04-07");
  assert.match(screen.text, /одно для обеих дат/);
  screen = await tap("redit:t:10:00");
  assert.match(screen.text, /Было: 10\.03\.2027 12:00 → 16\.03\.2027 12:00/);
  assert.match(screen.text, /Стало: 01\.04\.2027 10:00 → 07\.04\.2027 10:00/);
  assert.match(screen.text, /Новая сумма: 1800 THB/);
  screen = await tap("redit:confirm");
  assert.deepEqual(calls.map((c) => c[1].preview === true), [true, false]);
  assert.match(screen.text, /Даты изменены/);
});

test("less than 17 days: no date button, the manager is named", async () => {
  const {tap} = harness(rental({changes: {can_change_dates: false, can_change_options: true, cutoff_days: 17}}));
  const screen = await tap(`rent:edit:${ID}`);
  assert.ok(!buttons(screen).includes("redit:dates"));
  assert.match(screen.text, /меньше 17 дней.*@drive_manager/);
});
