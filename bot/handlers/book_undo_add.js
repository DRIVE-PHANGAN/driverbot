const {getCtxLang, t} = require("../utils/i18n");
const {isLaravelMode} = require("../config/runtime");
const gateway = require("../services/laravelGateway");
const sessionCart = require("../services/sessionCartService");

/**
 * «Back» on the request right after «Continue»: take the bike just added out
 * of the draft and show its card again with the same dates, so the customer
 * can change options, dates or the bike.
 */
module.exports = async (ctx, deps = {}) => {
  const booking = ctx.session?.booking;
  const lang = getCtxLang(ctx);
  const api = deps.gateway || gateway;
  if (!isLaravelMode() || !booking?.selectedBikeId) {
    return require("./book_draft").showBookingDraft(ctx, {navigationMode: "replace"});
  }

  const item = sessionCart.getCart(ctx).find((entry) => Number(entry.bike_id) === Number(booking.selectedBikeId));
  if (item) sessionCart.remove(ctx, item.id);

  try {
    const bike = item?.vehicle || await api.getVehicle(booking.selectedBikeId);
    const {showBikeSummary} = require("./book_select_bike");
    return showBikeSummary(ctx, bike, booking, {navigationMode: "replace", renderer: deps.renderer});
  } catch (error) {
    if (error.code === "BOT_API_UNAVAILABLE") throw error;
    await ctx.answerCallbackQuery?.(t(lang, "booking_add_error")).catch(() => {});
    return require("./book_draft").showBookingDraft(ctx, {navigationMode: "replace"});
  }
};
