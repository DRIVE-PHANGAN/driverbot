const assert = require("node:assert/strict");
const {after, test} = require("node:test");

const previousMode = process.env.BOT_DATA_MODE;
process.env.BOT_DATA_MODE = "laravel";
const gateway = require("../services/laravelGateway");
const originals = {...gateway};
const vehicle = {id: 9, name: "Honda Click", is_active: true, minimum_rental_days: 5};
let quoteCalls;
let createCalls;
let finalQuote;
let profile;

gateway.getVehicle = async () => vehicle;
gateway.getProfile = async () => profile;
gateway.unavailableDates = async () => [];
gateway.listCategories = async () => [];
gateway.listAvailableVehicles = async () => [vehicle];
gateway.quote = async (id, startDate, endDate, options) => {
  quoteCalls.push({id, startDate, endDate, ...options});
  if (options.mode === "final" && finalQuote instanceof Error) throw finalQuote;
  return {
    vehicle_id: id, final_total: options.mode === "provisional" ? 100 : 900,
    total_days: 6, average_daily_rate: 150, currency: "THB", available: true,
    provisional_times: options.mode === "provisional",
    ...(options.mode === "final" ? finalQuote : {}),
  };
};
gateway.createBookings = async (_ctx, items, key) => {
  createCalls.push({items, key});
  return items.map(item => ({booking: {public_id: item.client_reference}}));
};

const resetFlow = require("../middlewares/resetFlow");
const selectBike = require("../handlers/book_select_bike");
const selectDate = require("../handlers/book_select_date");
const selectTime = require("../handlers/book_select_time");
const navigation = require("../handlers/navigation");
const optionsHandler = require("../handlers/book_options");
const addRental = require("../handlers/book_add_rental");
const confirmBooking = require("../handlers/book_confirm");
const messageHandler = require("../handlers/message_handler");
const cart = require("../services/sessionCartService");
const {createEmptyBooking} = require("../services/bookingService");
const {botScreenRenderer} = require("../services/botScreenRenderer");
const originalRenderText = botScreenRenderer.renderText;
const originalRenderGallery = botScreenRenderer.renderGallery;
botScreenRenderer.renderText = botScreenRenderer.renderGallery = async (ctx, payload) => {
  ctx.screens.push(payload);
  return payload;
};

after(() => {
  Object.assign(gateway, originals);
  botScreenRenderer.renderText = originalRenderText;
  botScreenRenderer.renderGallery = originalRenderGallery;
  if (previousMode === undefined) delete process.env.BOT_DATA_MODE;
  else process.env.BOT_DATA_MODE = previousMode;
});

function context(overrides = {}) {
  quoteCalls = [];
  createCalls = [];
  finalQuote = {};
  profile = {id: 1, terms: {current: true, version: "2026-09-02"}};
  return {
    from: {id: 100500}, chat: {id: 100500}, screens: [], receipts: [], answers: [],
    session: {lang: "en", booking: {...createEmptyBooking(), ...overrides}},
    api: {},
    async answerCallbackQuery(value) { this.answers.push(value); },
    async reply(text, options) { this.receipts.push({text, options}); return {message_id: 77}; },
  };
}

function lastScreen(ctx) { return ctx.screens.at(-1); }
function callbacks(ctx) { return lastScreen(ctx).replyMarkup.inline_keyboard.flat().map(b => b.callback_data); }

// This is the registered booking router subset, with the real resetFlow middleware.
async function click(ctx, action) {
  delete ctx.message;
  ctx.callbackQuery = {data: action, message: {chat: ctx.chat}};
  return resetFlow(ctx, async () => {
    if (action.startsWith("book:options")) return optionsHandler(ctx);
    if (action.startsWith("book:select_bike:")) return selectBike(ctx);
    if (action.startsWith("book:select_date:")) return selectDate(ctx);
    if (action.startsWith("book:time:")) return selectTime(ctx);
    if (action.startsWith("book:calendar_back_")) return navigation(ctx);
    if (action === "book:add_rental") return addRental(ctx);
    if (action === "book:confirm_rental") return confirmBooking(ctx);
    throw new Error(`Unregistered test callback: ${action}`);
  });
}

async function message(ctx, text) {
  delete ctx.callbackQuery;
  ctx.message = typeof text === "string" ? {text} : text;
  return resetFlow(ctx, () => messageHandler(ctx));
}

function selected(overrides = {}) {
  return {selectedBikeId: 9, startDate: "2027-02-10", endDate: "2027-02-16", totalPrice: 100, ...overrides};
}

test("customer date callbacks reject four days and accept exactly five", async () => {
  const ctx = context({scenario: "bike_first", step: "select_start_date"});
  await click(ctx, "book:select_bike:9");
  await click(ctx, "book:select_date:2027-02-10");
  await click(ctx, "book:select_date:2027-02-14");
  assert.equal(ctx.session.booking.endDate, null);
  assert.match(ctx.answers.at(-1).text, /5 days/);
  await click(ctx, "book:select_date:2027-02-15");
  assert.equal(ctx.session.booking.endDate, "2027-02-15");
  assert.equal(lastScreen(ctx).screen, "booking_bike_summary");
  assert.equal(createCalls.length, 0);
});

for (const scenario of ["bike_first", "date_first"]) {
  test(`${scenario}: dates and bike → summary → options → continue → draft → explicit confirm`, async () => {
    const ctx = context({scenario, step: "select_start_date"});
    if (scenario === "bike_first") await click(ctx, "book:select_bike:9");
    await click(ctx, "book:select_date:2027-02-10");
    await click(ctx, "book:select_date:2027-02-16");
    if (scenario === "date_first") await click(ctx, "book:select_bike:9");
    assert.equal(lastScreen(ctx).screen, "booking_bike_summary");
    assert.equal(callbacks(ctx)[0], "book:add_rental");
    assert.match(lastScreen(ctx).text, /In Options: pickup and return time \(now 12:00/);
    await click(ctx, "book:options");
    assert.match(lastScreen(ctx).text, /12:00 \(default\)/);
    assert(callbacks(ctx).includes("book:options:continue"));
    assert(!callbacks(ctx).includes("book:options:notes"));
    assert(!callbacks(ctx).includes("book:options:address"));
    await click(ctx, "book:options:continue");
    assert.equal(lastScreen(ctx).screen, "booking_confirmation");
    assert.equal(cart.getCart(ctx)[0].total_price, 900);
    assert.equal(cart.getCart(ctx)[0].start_time, "12:00");
    assert.equal(cart.getCart(ctx)[0].end_time, "12:00");
    assert.equal(createCalls.length, 0);
    assert.equal(quoteCalls.at(-1).mode, "final");
    await click(ctx, "book:confirm_rental");
    await click(ctx, "book:confirm_rental");
    assert.equal(createCalls.length, 1);
    assert.equal(ctx.receipts.length, 1);
    assert.equal(cart.getCart(ctx).length, 0);
    await click(ctx, "book:add_rental");
    assert.equal(cart.getCart(ctx).length, 0);
    assert.equal(createCalls.length, 1);
  });
}

for (const times of [
  {startTime: null, endTime: null, expected: ["12:00", "12:00"]},
  {startTime: "10:00", endTime: null, expected: ["10:00", "12:00"]},
  {startTime: null, endTime: "14:00", expected: ["12:00", "14:00"]},
  {startTime: "10:00", endTime: "14:00", expected: ["10:00", "14:00"]},
]) {
  test(`continue preserves explicit times (${times.startTime}/${times.endTime}) and ignores provisional price`, async () => {
    const ctx = context(selected({...times, totalPrice: null}));
    await click(ctx, "book:add_rental");
    await click(ctx, "book:add_rental");
    assert.equal(cart.getCart(ctx).length, 1);
    assert.deepEqual([quoteCalls[0].pickupTime, quoteCalls[0].returnTime], times.expected);
    assert(quoteCalls.every(call => call.mode === "final"));
    assert.equal(cart.getCart(ctx)[0].total_price, 900);
    assert.equal(createCalls.length, 0);
  });
}

test("one time sets pickup and return in current and process options before final confirmation", async () => {
  const ctx = context(selected());
  await click(ctx, "book:options");
  await click(ctx, "book:options:time");
  await click(ctx, "book:time:start:10:00");
  await click(ctx, "book:options:continue");
  // The rental ends at the time it started: whole days only.
  assert.equal(cart.getCart(ctx)[0].start_time, "10:00");
  assert.equal(cart.getCart(ctx)[0].end_time, "10:00");
  await click(ctx, "book:options:process");
  // An old «end time» button from before the change opens the same single choice.
  await click(ctx, "book:options:time_end");
  await click(ctx, "book:time:end:14:00");
  const quoteCount = quoteCalls.length;
  await click(ctx, "book:options:continue");
  assert.equal(lastScreen(ctx).screen, "booking_confirmation");
  assert.equal(cart.getCart(ctx).length, 1);
  assert.equal(cart.getCart(ctx)[0].start_time, "14:00");
  assert.equal(cart.getCart(ctx)[0].end_time, "14:00");
  assert.equal(quoteCalls.length, quoteCount);
  assert.equal(createCalls.length, 0);
});

for (const processScope of [false, true]) {
  test(`delivery input, cancel/back, edit and pickup preserve values (${processScope ? "process" : "current"})`, async () => {
    const ctx = context(selected({notes: "Existing comment", helmets: 2}));
    if (processScope) await click(ctx, "book:add_rental");
    await click(ctx, processScope ? "book:options:process" : "book:options");
    await click(ctx, "book:options:delivery");
    assert.equal(ctx.session.booking.deliveryRequired, false);
    await click(ctx, "book:options:delivery:required");
    assert.equal(ctx.session.step, "waiting_for_delivery_address");
    await message(ctx, {photo: []});
    assert.equal(ctx.session.step, "waiting_for_delivery_address");
    await click(ctx, "book:options:delivery");
    assert.equal(ctx.session.step, null);
    const screens = ctx.screens.length;
    await message(ctx, "Unrelated text after cancelling");
    assert.equal(ctx.screens.length, screens);
    assert.equal(ctx.session.booking.deliveryAddress, null);
    await click(ctx, "book:options:address");
    await message(ctx, "Thong Sala Pier");
    assert.equal(lastScreen(ctx).screen, "booking_options_delivery");
    await click(ctx, "book:options:address");
    await click(ctx, "book:options:delivery");
    assert.equal(ctx.session.booking.deliveryAddress, "Thong Sala Pier");
    await click(ctx, "book:options:address");
    await message(ctx, "Hotel entrance");
    await click(ctx, "book:options:delivery:pickup");
    assert.equal(ctx.session.booking.deliveryAddress, "Hotel entrance");
    assert.equal(ctx.session.booking.deliveryRequired, false);
    await click(ctx, "book:options:delivery:required");
    assert.equal(lastScreen(ctx).screen, "booking_options_delivery");
    await click(ctx, "book:options:delivery:back");
    assert.equal(ctx.session.optionsScope, processScope ? "process" : null);
    await click(ctx, "book:options:continue");
    const item = cart.getCart(ctx)[0];
    assert.equal(item.delivery_address, "Hotel entrance");
    assert.equal(item.delivery_required, true);
    assert.equal(item.comment, "Existing comment");
    assert.equal(item.helmets_qty, 2);
    assert.equal(createCalls.length, 0);
  });
}

test("legacy notes callback still saves comments without exposing it in the main menu", async () => {
  const ctx = context(selected());
  await click(ctx, "book:options:notes");
  await message(ctx, "Call first");
  await click(ctx, "book:options:continue");
  assert.equal(cart.getCart(ctx)[0].comment, "Call first");
});

for (const failure of [
  {available: false},
  Object.assign(new Error("unavailable"), {code: "VEHICLE_UNAVAILABLE"}),
  Object.assign(new Error("minimum"), {code: "MINIMUM_RENTAL_DAYS", details: {minimum_days: 5}}),
]) {
  test(`fresh final quote failure preserves the selection (${failure.code || "available=false"})`, async () => {
    const ctx = context(selected({helmets: 2, deliveryRequired: true, deliveryAddress: "Hotel", notes: "Keep"}));
    finalQuote = failure;
    await click(ctx, "book:add_rental");
    assert.equal(cart.getCart(ctx).length, 0);
    assert.equal(createCalls.length, 0);
    assert.deepEqual({
      bike: ctx.session.booking.selectedBikeId,
      start: ctx.session.booking.startDate, end: ctx.session.booking.endDate,
      helmets: ctx.session.booking.helmets, address: ctx.session.booking.deliveryAddress,
      delivery: ctx.session.booking.deliveryRequired, notes: ctx.session.booking.notes,
    }, {bike: 9, start: "2027-02-10", end: "2027-02-16", helmets: 2, address: "Hotel", delivery: true, notes: "Keep"});
    if (failure.code === "MINIMUM_RENTAL_DAYS") {
      assert(callbacks(ctx).includes("book:calendar_back_end"));
    } else {
      assert(callbacks(ctx).includes("book:options"));
      assert(callbacks(ctx).includes("book:calendar_back_start"));
      assert(callbacks(ctx).includes("book:back_to_bikes"));
    }
  });
}

test("continue keeps existing terms and delivery-address checks on final confirmation", async () => {
  const ctx = context(selected({deliveryRequired: true}));
  await click(ctx, "book:options:continue");
  await click(ctx, "book:confirm_rental");
  assert.equal(lastScreen(ctx).screen, "booking_delivery_address_required");
  assert.equal(createCalls.length, 0);
  await click(ctx, "book:options:address");
  await message(ctx, "Hotel");
  await click(ctx, "book:options:continue");
  profile = {id: 1, terms: {current: false}};
  await click(ctx, "book:confirm_rental");
  assert.equal(lastScreen(ctx).screen, "conditions");
  assert.equal(createCalls.length, 0);
});

test("an unavailable default interval recovers by editing time without losing dates or options", async () => {
  const ctx = context(selected({helmets: 2, deliveryAddress: "Hotel", notes: "Keep"}));
  finalQuote = {available: false};
  await click(ctx, "book:add_rental");
  assert.equal(lastScreen(ctx).screen, "booking_bike_unavailable");
  await click(ctx, callbacks(ctx)[0]);
  await click(ctx, "book:options:time_start");
  await click(ctx, "book:time:start:10:00");
  await click(ctx, "book:options:time_end");
  await click(ctx, "book:time:end:10:00");
  finalQuote = {available: true};
  await click(ctx, "book:options:continue");
  assert.equal(lastScreen(ctx).screen, "booking_confirmation");
  const item = cart.getCart(ctx)[0];
  assert.deepEqual([item.start_date, item.end_date, item.start_time, item.end_time], ["2027-02-10", "2027-02-16", "10:00", "10:00"]);
  assert.equal(item.helmets_qty, 2);
  assert.equal(item.delivery_address, "Hotel");
  assert.equal(item.comment, "Keep");
  assert.equal(createCalls.length, 0);
});

test("an unavailable default interval recovers by selecting new dates and retaining the bike and options", async () => {
  const ctx = context(selected({helmets: 2, deliveryAddress: "Hotel", notes: "Keep"}));
  finalQuote = {available: false};
  await click(ctx, "book:add_rental");
  await click(ctx, callbacks(ctx)[1]);
  assert.equal(lastScreen(ctx).screen, "booking_start_date");
  assert.equal(ctx.session.booking.selectedBikeId, 9);
  await click(ctx, "book:select_date:2027-02-17");
  await click(ctx, "book:select_date:2027-02-23");
  assert.equal(lastScreen(ctx).screen, "booking_bike_summary");
  finalQuote = {available: true};
  await click(ctx, "book:add_rental");
  assert.equal(lastScreen(ctx).screen, "booking_confirmation");
  const item = cart.getCart(ctx)[0];
  assert.deepEqual([item.bike_id, item.start_date, item.end_date], [9, "2027-02-17", "2027-02-23"]);
  assert.equal(item.helmets_qty, 2);
  assert.equal(item.delivery_address, "Hotel");
  assert.equal(item.comment, "Keep");
  assert.equal(createCalls.length, 0);
});
