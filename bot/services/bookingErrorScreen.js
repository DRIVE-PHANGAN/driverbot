const {t, getCtxLang} = require("../utils/i18n");
const {botScreenRenderer} = require("./botScreenRenderer");

/**
 * Draft items the API complained about: "items.N.*" field errors point at
 * the N-th item sent (the cart order), a conflict names its vehicle_id.
 */
function problemItems(ctx, error) {
  const cart = Array.isArray(ctx.session?.bookingCart) ? ctx.session.bookingCart : [];
  const picked = new Set();
  for (const field of Object.keys(error.fields || {})) {
    const match = /^items\.(\d+)\./.exec(field);
    if (match && cart[Number(match[1])]) picked.add(cart[Number(match[1])]);
  }
  const vehicleId = Number(error.details?.vehicle_id);
  if (vehicleId) {
    cart.filter((item) => Number(item.bike_id) === vehicleId).forEach((item) => picked.add(item));
  }
  return {cart, items: [...picked]};
}

/**
 * With several bikes in the draft, say which one is the problem and offer
 * to remove just that one, so the rest of the request can still be sent.
 * Returns false when the error cannot be tied to one item of a multi-bike draft.
 */
async function showDraftItemProblem(ctx, error, textKey) {
  const {cart, items} = problemItems(ctx, error);
  if (cart.length < 2 || !items.length || items.length === cart.length) return false;
  const lang = getCtxLang(ctx);
  await botScreenRenderer.renderText(ctx, {
    screen: "booking_draft_item_problem",
    text: t(lang, textKey, {names: items.map((item) => item.name).join(", ")}),
    replyMarkup: {inline_keyboard: [
      ...items.map((item) => [{
        text: t(lang, "booking_delete_bike_item", {name: item.name}),
        callback_data: `book:confirm_remove:${item.id}`,
      }]),
      [{text: t(lang, "btn_back"), callback_data: "book:draft"}],
      [{text: t(lang, "booking_reset_btn"), callback_data: "book:reset_rental"}],
    ]},
    navigationMode: "replace",
  });
  return true;
}

async function showBookingValidationError(ctx, error, backAction = "book:draft") {
  const fields = Object.keys(error.fields || {});
  const dateError = ["BOOKING_REQUEST_EXPIRED", "RENTAL_START_TOO_EARLY"].includes(error.code) || (error.code === "VALIDATION_FAILED" && fields.some(field =>
    /(^|\.)(starts_on|ends_on)$/.test(field)));
  const minimumError = error.code === "MINIMUM_RENTAL_DAYS";
  if (!dateError && !minimumError) return false;
  if (await showDraftItemProblem(ctx, error, "booking_item_dates_invalid")) return true;
  const lang = getCtxLang(ctx);
  await botScreenRenderer.renderText(ctx, {
    screen: "booking_dates_invalid",
    text: t(lang, minimumError ? "booking_minimum_days_error" : "booking_dates_invalid", {
      days: error.details?.minimum_days || "",
    }),
    replyMarkup: {inline_keyboard: [
      [{text: t(lang, "btn_back"), callback_data: backAction}],
      [{text: t(lang, "booking_reset_btn"), callback_data: "book:reset_rental"}],
    ]},
    navigationMode: "replace",
  });
  return true;
}

module.exports = {showBookingValidationError, showDraftItemProblem, problemItems};
