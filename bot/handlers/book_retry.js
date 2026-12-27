const dayjs = require("dayjs");
const {getCtxLang} = require("../utils/i18n");
const sessionCart = require("../services/sessionCartService");
const {createEmptyBooking} = require("../services/bookingService");

/**
 * Buttons under «the bike is taken» notice (a request closed because another booking holds the
 * bike): the same bike on other dates, or another bike on the same dates.
 */
module.exports = async function handleRetry(ctx) {
  const lang = getCtxLang(ctx);
  const data = String(ctx.callbackQuery?.data || "");
  await ctx.answerCallbackQuery().catch(() => {});
  const nav = require("./navigation");
  const booking = createEmptyBooking();
  ctx.session.booking = booking;
  sessionCart.clear(ctx);
  let match = /^book:retry_dates:(\d+)$/.exec(data);
  if (match) {
    booking.scenario = "bike_first";
    booking.selectedBikeId = Number(match[1]);
    return nav.showStartDateCalendar(ctx, booking, lang);
  }
  match = /^book:retry_bike:(\d{4}-\d{2}-\d{2}):(\d{4}-\d{2}-\d{2})(?::(\d{2}:\d{2}))?$/.exec(data);
  if (match && !dayjs(match[1]).isBefore(dayjs(), "day")) {
    booking.scenario = "date_first";
    booking.startDate = match[1];
    booking.endDate = match[2];
    booking.startTime = match[3] || null;
    booking.endTime = match[3] || null;
    return require("./book_show_available_bikes")(ctx);
  }
  booking.scenario = "date_first";
  return nav.showStartDateCalendar(ctx, booking, lang);
};
