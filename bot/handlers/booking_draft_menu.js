const db = require("../connect");
const dayjs = require("dayjs");
const {t, getCtxLang} = require("../utils/i18n");
const {escapeHtml, tHtml} = require("../utils/html");
const {isLaravelMode} = require("../config/runtime");
const {getUserByTelegramId} = require("../services/userService");
const {getCart, restoreTermsAcceptance} = require("../services/sessionCartService");
const {preview} = require("../utils/text");
const {vehicleEmoji} = require("../utils/vehicle");
const {rentalDailyAverageLine} = require("../utils/rentalPresentation");

async function buildDraftMenuPayload(ctx, options = {}) {
  const lang = options.lang || getCtxLang(ctx);
  const backAction = options.backAction || "menu:main";
  const backText =
    options.backText ||
    (backAction === "rent:current"
      ? t(lang, "rent_current_back_btn")
      : ["home", "menu:main"].includes(backAction)
      ? t(lang, "btn_main_menu")
      : t(lang, "btn_back"));
  ctx.session.commentReturn =
    backAction === "rent:current" ? "rent:current" : "book:draft";

  const user = options.user || (isLaravelMode()
    ? await getUserByTelegramId(ctx.from.id)
    : await db("users").where({telegram_id: ctx.from.id}).first());
  if (!user) {
    return {error: t(lang, "not_registered")};
  }
  if (isLaravelMode()) restoreTermsAcceptance(ctx, user);

  const rentals = isLaravelMode()
    ? getCart(ctx)
    : await db("rentals")
        .join("bikes", "rentals.bike_id", "bikes.id")
        .where("rentals.user_id", user.id)
        .andWhere("rentals.status", "process")
        .select(
          "rentals.id",
          "rentals.accept_terms",
          "rentals.start_date",
          "rentals.end_date",
          "rentals.start_at",
          "rentals.end_at",
          "rentals.total_price",
          "rentals.helmets_qty",
          "rentals.delivery_required",
          "rentals.delivery_address",
          "rentals.comment",
          "bikes.name"
        );

  if (!rentals.length) {
    return {empty: true};
  }

  const accepted = isLaravelMode()
    ? Boolean(ctx.session.acceptTerms && ctx.session.acceptedTermsVersion)
    : Boolean(ctx.session.acceptTerms) ||
      rentals.some((rental) => rental.accept_terms === true);

  if (accepted) {
    ctx.session.acceptTerms = true;
  }

  let text = t(lang, "booking_current_title");

  for (const rental of rentals) {
    const days =
      rental.total_days ?? Math.max(1, dayjs(rental.end_date).diff(dayjs(rental.start_date), "day"));
    const startLabel = rental.start_at
      ? dayjs(rental.start_at).format("DD.MM.YYYY HH:mm")
      : dayjs(rental.start_date).format("DD.MM.YYYY");
    const endLabel = rental.end_at
      ? dayjs(rental.end_at).format("DD.MM.YYYY HH:mm")
      : dayjs(rental.end_date).format("DD.MM.YYYY");

    text += tHtml(lang, "booking_item", {
      emoji: vehicleEmoji(rental.vehicle || rental),
      name: preview(rental.name, 60),
      start: startLabel,
      end: endLabel,
      days,
      days_label: t(lang, "days_label"),
      price: rental.total_price || t(lang, "booking_price_tbd"),
      currency: rental.currency || "THB",
    });
    const dailyLine = rentalDailyAverageLine(rental, lang);
    if (dailyLine) text += `${escapeHtml(dailyLine)}\n\n`;
  }

  const rentalOptions = rentals[0];
  if (
    rentalOptions.helmets_qty ||
    rentalOptions.delivery_required ||
    rentalOptions.delivery_address ||
    rentalOptions.comment
  ) {
    text += `🪖 ${rentalOptions.helmets_qty || 0}; 🚚 ${
      rentalOptions.delivery_required
        ? t(lang, "booking_options_delivery_on")
        : t(lang, "booking_options_delivery_off")
    }`;
    if (rentalOptions.delivery_address) {
      text += `; 🏠 ${escapeHtml(preview(rentalOptions.delivery_address, 120))}`;
    }
    if (rentalOptions.comment) {
      text += `\n✏️ ${escapeHtml(preview(rentalOptions.comment, 120))}`;
    }
    if (rentalOptions.delivery_required) {
      text += `\n<b>${escapeHtml(t(lang, "booking_delivery_not_included"))}</b>`;
    }
    text += "\n\n";
  }

  // Terms are asked once, on «Подтвердить», not on the draft (owner, 2026-12-27).
  ctx.session.termsOrigin = "booking_confirmation";

  const keyboard = [
    [
      {
        text: t(lang, "booking_confirm_btn"),
        callback_data: "book:confirm_rental",
      },
    ],
    [{text: t(lang, ctx.session.draftMenuExpanded ? "booking_menu_hide" : "booking_menu_show"), callback_data: "book:menu"}],
    ...(ctx.session.draftMenuExpanded ? [[
      {
        text: t(lang, "booking_options_btn"),
        callback_data: "book:options:process",
      },
    ],
    [
      {text: t(lang, "booking_add_bike_btn"), callback_data: "book:start"},
      {text: t(lang, "booking_delete_bike_btn"), callback_data: "book:delete_bike"},
    ],
    [{text: t(lang, "booking_reset_btn"), callback_data: "book:reset_rental"}]] : []),
    // Right after «Continue» on a bike card: step back to that card.
    ...(options.undoAdd ? [[{text: t(lang, "btn_back"), callback_data: "book:undo_add"}]] : []),
    [{text: backText, callback_data: backAction}],
  ];

  return {text, reply_markup: {inline_keyboard: keyboard}};
}

module.exports = {buildDraftMenuPayload};
