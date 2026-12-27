const assert = require("node:assert/strict");
const {after, test} = require("node:test");

const previousMode = process.env.BOT_DATA_MODE;
process.env.BOT_DATA_MODE = "laravel";
const gateway = require("../services/laravelGateway");
const originals = {...gateway};
const pcx = {id: 9, name: "Honda PCX", is_active: true, minimum_rental_days: 5};
let available;
let createCalls;

gateway.getVehicle = async () => pcx;
gateway.getProfile = async () => ({id: 1, terms: {current: true, version: "2026-09-02"}});
gateway.unavailableDates = async () => [];
gateway.listCategories = async () => [];
gateway.listAvailableVehicles = async () => [];
gateway.quote = async (id, startDate, endDate, options) => ({
  vehicle_id: id, final_total: 1250, total_days: 5, currency: "THB", available, provisional_times: options.mode === "provisional",
});
gateway.createBookings = async (_ctx, items, key) => {
  createCalls.push({items, key});
  return items.map(item => ({booking: {public_id: item.client_reference, delivery_required: item.delivery_required}}));
};

const selectBike = require("../handlers/book_select_bike");
const retry = require("../handlers/book_retry");
const confirmBooking = require("../handlers/book_confirm");
const optionsHandler = require("../handlers/book_options");
const showAvailable = require("../handlers/book_show_available_bikes");
const cart = require("../services/sessionCartService");
const {createEmptyBooking} = require("../services/bookingService");
const {botScreenRenderer} = require("../services/botScreenRenderer");
const originalRenderText = botScreenRenderer.renderText;
const originalRenderGallery = botScreenRenderer.renderGallery;
botScreenRenderer.renderText = botScreenRenderer.renderGallery = async (ctx, payload) => { ctx.screens.push(payload); return payload; };

after(() => {
  Object.assign(gateway, originals);
  botScreenRenderer.renderText = originalRenderText;
  botScreenRenderer.renderGallery = originalRenderGallery;
  if (previousMode === undefined) delete process.env.BOT_DATA_MODE;
  else process.env.BOT_DATA_MODE = previousMode;
});

function context(overrides = {}) {
  available = true; createCalls = [];
  return {
    from: {id: 100501}, chat: {id: 100501}, screens: [], receipts: [], answers: [],
    session: {lang: "ru", acceptTerms: true, acceptedTermsVersion: "2026-09-02",
      booking: {...createEmptyBooking(), startDate: "2027-02-10", endDate: "2027-02-15", startTime: "12:00", endTime: "12:00", ...overrides}},
    api: {},
    async answerCallbackQuery(value) { this.answers.push(value); },
    async reply(text, options) { this.receipts.push({text, options}); return {message_id: 77}; },
  };
}
const last = ctx => ctx.screens.at(-1);
const buttons = ctx => last(ctx).replyMarkup.inline_keyboard.flat().map(b => b.callback_data);
async function click(ctx, data, handler) { ctx.callbackQuery = {data, message: {chat: ctx.chat}}; return handler(ctx); }

test("a taken bike never opens its card: other dates or another bike, no two-bike offer", async () => {
  const ctx = context({scenario: "bike_first", selectedBikeId: 9});
  available = false;
  await selectBike.finalizeBikeSelection(ctx, ctx.session.booking, 9, "ru");
  assert.equal(last(ctx).screen, "booking_bike_unavailable");
  assert.match(last(ctx).text, /Honda PCX/);
  assert.deepEqual(buttons(ctx), ["book:calendar_back_start", "book:back_to_bikes"]);
});

test("the bike card explains what Options are for", async () => {
  const ctx = context({scenario: "bike_first", selectedBikeId: 9, startTime: null, endTime: null});
  await selectBike.finalizeBikeSelection(ctx, ctx.session.booking, 9, "ru");
  assert.match(last(ctx).text, /В «Опциях»: время выдачи и возврата \(сейчас 12:00/);
  assert.doesNotMatch(last(ctx).text, /предварительные/);
  assert.doesNotMatch(last(ctx).text, /\n\n\n/, "no empty gap above the Options line");
});

test("the delivery screen closes with «Готово»", async () => {
  const ctx = context();
  await click(ctx, "book:options:delivery", optionsHandler);
  const labels = last(ctx).replyMarkup.inline_keyboard.flat().map(b => b.text);
  assert.equal(labels.at(-1), "✅ Готово");
  assert.ok(!labels.includes("⬅️ Назад"));
});

test("no free bike shows no two-bike offer to customers", async () => {
  const ctx = context({scenario: "date_first"});
  await showAvailable(ctx);
  assert.equal(last(ctx).screen, "booking_no_availability");
  assert.ok(!buttons(ctx).some(b => String(b).includes("two_bikes")));
  assert.match(last(ctx).text, /другие даты или напишите менеджеру/);
  assert.ok(buttons(ctx).includes("book:calendar_back_start"), "offers other dates");
  assert.ok(buttons(ctx).includes("rent:support"), "offers the manager");
});

test("delivery is shown as not included in the draft and in the sent receipt", async () => {
  const ctx = context({deliveryRequired: true, deliveryAddress: "Haad Rin"});
  cart.add(ctx, ctx.session.booking, pcx, {final_total: 1250, total_days: 5, currency: "THB"});
  await click(ctx, "book:confirm_rental", confirmBooking);
  assert.equal(createCalls.length, 1);
  assert.match(ctx.receipts.at(-1).text, /Доставка не включена в сумму; стоимость уточнит администратор/);
});

test("notification buttons reopen the bike's calendar or the bikes for the same dates", async () => {
  const ctx = context();
  await click(ctx, "book:retry_dates:9", retry);
  assert.equal(ctx.session.booking.selectedBikeId, 9);
  assert.equal(ctx.session.booking.step, "select_start_date");
  const other = context();
  await click(other, "book:retry_bike:2027-02-10:2027-02-15:15:00", retry);
  assert.deepEqual([other.session.booking.startDate, other.session.booking.endDate, other.session.booking.startTime, other.session.booking.endTime],
    ["2027-02-10", "2027-02-15", "15:00", "15:00"]);
});

test("a rental with a bike swap shows the bikes in order in the booking details", () => {
  const {buildDetailsPayload} = require("../handlers/laravel_rent_details");
  const payload = buildDetailsPayload({
    id: "b1", booking_public_id: "b1", status: "approved", bike_name: "Honda Click → Honda PCX",
    start_date: "2026-08-10", end_date: "2026-08-20", total_price: 3000, currency: "THB",
    swap: {parts: [
      {vehicle_name: "Honda Click", starts_on: "2026-08-10", ends_on: "2026-08-14", pickup_time: "12:00", return_time: "12:00"},
      {vehicle_name: "Honda PCX", starts_on: "2026-08-14", ends_on: "2026-08-20", pickup_time: "12:00", return_time: "12:00"},
    ]},
  }, "ru");
  assert.match(payload.text, /Аренда со сменой байка/);
  assert.match(payload.text, /• Honda Click: 10\.08 12:00 → 14\.08 12:00/);
  assert.match(payload.text, /• Honda PCX: 14\.08 12:00 → 20\.08 12:00/);
});

test("«Continue» keeps the bike photos and «Back» returns to the bike card", async () => {
  const addRental = require("../handlers/book_add_rental");
  const undoAdd = require("../handlers/book_undo_add");
  const ctx = context({scenario: "bike_first", selectedBikeId: 9});
  await click(ctx, "book:add_rental", addRental);
  assert.equal(last(ctx).screen, "booking_confirmation");
  assert.equal(last(ctx).keepAttachments, true, "photos of the chosen bike stay above the request");
  assert.ok(buttons(ctx).includes("book:undo_add"));
  assert.equal(cart.getCart(ctx).length, 1);

  await click(ctx, "book:undo_add", undoAdd);
  assert.equal(last(ctx).screen, "booking_bike_summary");
  assert.match(last(ctx).text, /Honda PCX/);
  assert.equal(cart.getCart(ctx).length, 0, "the bike is taken out of the draft");
  assert.equal(ctx.session.booking.startDate, "2027-02-10", "dates are kept");
});

test("the draft opened later has no step-back button", async () => {
  const {showBookingDraft} = require("../handlers/book_draft");
  const addRental = require("../handlers/book_add_rental");
  const ctx = context({scenario: "bike_first", selectedBikeId: 9});
  await click(ctx, "book:add_rental", addRental);
  await showBookingDraft(ctx);
  assert.ok(!buttons(ctx).includes("book:undo_add"));
  assert.equal(last(ctx).keepAttachments, false);
});
