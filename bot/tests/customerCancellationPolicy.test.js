const test = require("node:test");
const assert = require("node:assert/strict");
const {handleLaravelRentCancelWithDeps, managerMessage} = require("../handlers/laravel_rent_cancel");

test("stale confirmation uses refreshed missing-time/support policy without sending mutation", async () => {
  let rendered;
  let mutations = 0;
  const ctx = {from: {id: 123}, callbackQuery: {data: "rent:cancel_confirm:synthetic"}, session: {lang: "en"}};
  await handleLaravelRentCancelWithDeps(ctx, {
    getBooking: async () => ({booking_public_id: "synthetic", status: "approved", can_cancel: false, cancellation: {requires_manager: true, manager_telegram: null, unavailable_reason: "pickup_time_missing"}}),
    cancelBooking: async () => { mutations++; }, renderer: {renderText: async (_ctx, value) => { rendered = value; }},
  });
  assert.equal(mutations, 0);
  assert.equal(rendered.screen, "rent_cancel_manager");
  assert.match(rendered.text, /Support contact is not set/);
  assert.doesNotMatch(rendered.text, /@|https:\/\/t\.me/);
});

test("expired pending confirmation is unavailable and never pretends cancellation succeeded", async () => {
  let rendered;
  let mutations = 0;
  const ctx = {from: {id: 123}, callbackQuery: {data: "rent:cancel_confirm:synthetic"}, session: {lang: "en"}};
  await handleLaravelRentCancelWithDeps(ctx, {
    getBooking: async () => ({booking_public_id: "synthetic", status: "pending", can_cancel: false, cancellation: {requires_manager: false, unavailable_reason: "request_expired"}}),
    cancelBooking: async () => { mutations++; }, renderer: {renderText: async (_ctx, value) => { rendered = value; }},
  });
  assert.equal(mutations, 0);
  assert.equal(rendered.screen, "rent_cancel_unavailable");
});

test("a cancellation replay follows the idempotent mutation and shows current cancelled status", async () => {
  let rendered;
  let mutations = 0;
  const ctx = {from: {id: 123}, callbackQuery: {data: "rent:cancel_confirm:synthetic"}, session: {lang: "en"}};
  await handleLaravelRentCancelWithDeps(ctx, {
    getBooking: async () => ({booking_public_id: "synthetic", status: "cancelled_by_client", can_cancel: false, cancellation: {}}),
    cancelBooking: async () => { mutations++; }, renderer: {renderText: async (_ctx, value) => { rendered = value; }},
  });
  assert.equal(mutations, 1);
  assert.equal(rendered.screen, "rent_cancelled");
  assert.match(managerMessage("en", {cancellation: {manager_telegram: "@synthetic_support"}}), /@synthetic_support/);
});
