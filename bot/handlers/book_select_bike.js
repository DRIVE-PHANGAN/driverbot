const db = require("../connect");
const dayjs = require("dayjs");
const {earliestPickupDate} = require("../utils/customerRentalPolicy");
const {
  generateCalendarKeyboard,
  getCalendarBackAction,
  getCalendarDisplayRange,
} = require("../utils/calendar");
const {getBusyDatesForBike} = require("../utils/getBusyDatesForBike");
const {ensureBooking} = require("../services/bookingService");
const {t, getCtxLang, getCalendarLabels, getWeekdays} = require("../utils/i18n");
const {tHtml} = require("../utils/html");
const {
  calculateBikePricing,
  findOverlappingRental,
  getBookingDateTimes,
} = require("../services/rentalService");
const {getVehicleById} = require("../services/vehicleService");
const {isLaravelMode} = require("../config/runtime");
const {preview} = require("../utils/text");
const {vehicleEmoji} = require("../utils/vehicle");
const {vehicleDescription} = require("../utils/vehicleDescription");
const {botScreenRenderer} = require("../services/botScreenRenderer");

function calendarRange(booking) {
  return getCalendarDisplayRange(
    booking.calendarYear,
    booking.calendarMonth
  );
}

module.exports = async (ctx) => {
  const data = ctx.callbackQuery?.data;
  const parts = data.split(":");
  const bikeId = Number(parts[2]);
  if (!bikeId || isNaN(bikeId)) {
    const lang = getCtxLang(ctx);
    return ctx.answerCallbackQuery(t(lang, "booking_invalid_bike_id"));
  }

  const booking = ensureBooking(ctx);
  booking.selectedBikeId = bikeId;
  const lang = getCtxLang(ctx);

  if (!booking.startDate || !booking.endDate) {
    if (isLaravelMode()) {
      const bike = await getVehicleById(db, bikeId);
      booking.minimumRentalDays = bike?.minimum_rental_days || null;
    }
    booking.step = "select_start_date";
    booking.calendarMonth = dayjs(earliestPickupDate()).month() + 1;
    booking.calendarYear = dayjs(earliestPickupDate()).year();

    let blockedDays = [];
    if (booking.selectedBikeId) {
      blockedDays = await getBusyDatesForBike(booking.selectedBikeId, db, calendarRange(booking), booking);
    }

    const calendar = generateCalendarKeyboard(
      booking.calendarYear,
      booking.calendarMonth,
      blockedDays,
      {
        lang,
        labels: getCalendarLabels(lang),
        weekdays: getWeekdays(lang),
        disablePast: true,
        dateRole: booking.step === "select_end_date" ? "end" : "start",
        backAction: getCalendarBackAction(booking),
      }
    );
    return botScreenRenderer.renderText(ctx, {
      screen: "booking_start_date",
      text: t(lang, "booking_choose_start_date"),
      replyMarkup: calendar,
      returnContext: {
        scenario: booking.scenario,
        categoryId: booking.categoryId || null,
        selectedBikeId: bikeId,
      },
    });
  }

  return finalizeBikeSelection(ctx, booking, bikeId, lang);
};

async function finalizeBikeSelection(
  ctx,
  bookingOverride,
  bikeId,
  langOverride,
  options = {}
) {
  const booking = bookingOverride || ensureBooking(ctx);
  const lang = langOverride || getCtxLang(ctx);
  const renderer = options.renderer || botScreenRenderer;
  const bike = await getVehicleById(db, bikeId);
  booking.minimumRentalDays = bike?.minimum_rental_days || null;
  if (!bike || bike.is_active === false) {
    return renderer.renderText(ctx, {
      screen: "booking_bike_missing",
      text: t(lang, "booking_bike_not_found"),
      navigationMode: "replace",
    });
  }

  let conflict = null;
  if (!isLaravelMode()) {
    const {startAtIso, endAtIso} = getBookingDateTimes(booking);
    conflict = await findOverlappingRental(db, {
      bikeId,
      startAt: startAtIso,
      endAt: endAtIso,
      startDate: booking.startDate,
      endDate: booking.endDate,
    });
  }

  if (conflict) {
    booking.startDate = null;
    booking.startTime = null;
    booking.endDate = null;
    booking.endTime = null;
    booking.timeSource = null;
    booking.totalPrice = null;
    booking.pricePerDay = null;
    booking.priceUnknown = false;
    booking.step = "select_start_date";
    let blockedDays = [];
    try {
      blockedDays = await getBusyDatesForBike(booking.selectedBikeId, db, calendarRange(booking), booking);
    } catch (e) {
      blockedDays = [];
    }
    return renderer.renderText(ctx, {
      screen: "booking_start_date",
      text: t(lang, "booking_range_conflict_bike"),
      replyMarkup: generateCalendarKeyboard(
        booking.calendarYear,
        booking.calendarMonth,
        blockedDays,
        {
          lang,
          labels: getCalendarLabels(lang),
          weekdays: getWeekdays(lang),
          disablePast: true,
          dateRole: booking.step === "select_end_date" ? "end" : "start",
        backAction: getCalendarBackAction(booking),
        }
      ),
      returnContext: {
        scenario: booking.scenario,
        categoryId: booking.categoryId || null,
        selectedBikeId: booking.selectedBikeId,
      },
      navigationMode: "replace",
    });
  }

  let pricing;
  try {
    pricing = await calculateBikePricing(db, {
      bikeId,
      startDate: booking.startDate,
      endDate: booking.endDate,
      startTime: booking.startTime,
      endTime: booking.endTime,
    });
  } catch (error) {
    if (await require("../services/bookingErrorScreen").showBookingValidationError(ctx, error, "book:calendar_back_end")) return;
    if (error.code === "season_not_found") {
      return renderer.renderText(ctx, {
        screen: "booking_pricing_missing",
        text: t(lang, "booking_season_not_found"),
        navigationMode: "replace",
      });
    }
    throw error;
  }

  booking.totalPrice = pricing.totalPrice;
  booking.pricePerDay = pricing.pricePerDay;
  booking.priceUnknown = pricing.priceUnknown;
  booking.totalDays = pricing.days;
  booking.provisionalTimes = pricing.provisionalTimes === true;

  if (pricing.available === false && !pricing.provisionalTimes) {
    booking.totalPrice = null;
    booking.pricePerDay = null;
    // Never open the card of a taken bike: offer other dates for it, or another bike for these dates.
    return renderer.renderText(ctx, {
      screen: "booking_bike_unavailable",
      text: t(lang, "booking_bike_busy_choice", {name: preview(bike.name, 80)}),
      replyMarkup: {
        inline_keyboard: [
          [{text: t(lang, "booking_other_dates_btn"), callback_data: "book:calendar_back_start"}],
          [{text: t(lang, "booking_other_bike_btn"), callback_data: "book:back_to_bikes"}],
        ],
      },
      returnContext: {
        scenario: booking.scenario,
        categoryId: booking.categoryId || null,
      },
      navigationMode: "replace",
    });
  }

  return showBikeSummary(ctx, bike, booking, options);
}

async function showBikeSummary(ctx, bike, bookingOverride, options = {}) {
  const booking = bookingOverride || ensureBooking(ctx);
  const lang = getCtxLang(ctx);
  const renderer = options.renderer || botScreenRenderer;
  let startLabel = booking.startDate
    ? dayjs(booking.startDate).format("DD.MM.YYYY")
    : "-";
  let endLabel = booking.endDate
    ? dayjs(booking.endDate).format("DD.MM.YYYY")
    : "-";
  if (booking.startTime) startLabel += ` ${booking.startTime}`;
  if (booking.endTime) endLabel += ` ${booking.endTime}`;
  const days =
    booking.startDate && booking.endDate
      ? booking.totalDays ?? Math.max(1, dayjs(booking.endDate).diff(dayjs(booking.startDate), "day"))
      : 0;

  let text = tHtml(lang, "booking_bike_summary", {
    emoji: vehicleEmoji(bike),
    name: preview(bike.name, 80),
    start: startLabel,
    end: endLabel,
    days,
    days_label: t(lang, "days_label"),
    price: booking.priceUnknown ? t(lang, "booking_price_tbd") : booking.totalPrice || 0,
    price_per_day: booking.priceUnknown
      ? t(lang, "booking_price_tbd")
      : booking.pricePerDay || 0,
    desc: "",
  });

  // The card has no description: drop the empty lines left for it.
  text = text.trimEnd();
  // No «price is a preview» line: return is at the pickup time, so the price does not depend
  // on the hour; «Continue» still re-checks price and availability with the chosen time.
  // Always explain what «Options» are for, and the default time while none is chosen.
  if (isLaravelMode()) {
    text += "\n\n" + t(lang, !booking.startTime || !booking.endTime ? "booking_options_hint_default" : "booking_options_hint");
  }
  const replyMarkup = {
    inline_keyboard: [
      [
        {
          text: t(lang, "booking_continue_btn"),
          callback_data: "book:add_rental",
        },
      ],
      [
        {
          text: t(lang, "booking_options_btn"),
          callback_data: "book:options",
        },
      ],
      [{
        text: t(lang, "btn_back"),
        callback_data:
          booking.scenario === "bike_first"
            ? "book:calendar_back_end"
            : "book:back_to_bikes",
      }],
    ],
  };

  const photos = [...new Set([
    bike.primary_photo?.url || bike.image_url,
    ...(bike.photos || []).map(photo => photo.url),
  ].filter(Boolean))];

  const description = vehicleDescription(bike, lang);
  if (photos.length || description) {
    return renderer.renderGallery(ctx, {
      screen: "booking_bike_summary",
      photos,
      description,
      text,
      parseMode: "HTML",
      replyMarkup,
      returnContext: {
        scenario: booking.scenario,
        categoryId: booking.categoryId || null,
        selectedBikeId: bike.id,
      },
      navigationMode: options.navigationMode || "push",
    });
  }

  return renderer.renderText(ctx, {
    screen: "booking_bike_summary",
    text,
    parseMode: "HTML",
    replyMarkup,
    returnContext: {
      scenario: booking.scenario,
      categoryId: booking.categoryId || null,
      selectedBikeId: bike.id,
    },
    navigationMode: bike.image_url
      ? "replace"
      : options.navigationMode || "push",
  });
}

module.exports.showBikeSummary = showBikeSummary;
module.exports.finalizeBikeSelection = finalizeBikeSelection;
