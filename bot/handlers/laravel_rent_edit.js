const dayjs = require("dayjs");
const {t, getCtxLang} = require("../utils/i18n");
const {escapeHtml, tHtml} = require("../utils/html");
const {rentalDailyAverageLine} = require("../utils/rentalPresentation");
const gateway = require("../services/laravelGateway");
const {BotApiError} = require("../services/botApiClient");
const {botScreenRenderer} = require("../services/botScreenRenderer");
const {generateCalendarKeyboard} = require("../utils/calendar");
const {getTimeSlots} = require("../utils/timeSlots");
const {earliestPickupDate, minimumRentalDays} = require("../utils/customerRentalPolicy");
const {preview} = require("../utils/text");

/*
 * The customer changes their own booking: dates (one time for pickup and return) on the same
 * terms as cancelling, helmets and delivery at any time. Options are collected first and sent
 * once with "Save", so the team gets one message, not one per tap.
 */

const day = (date, time) => `${dayjs(date).format("DD.MM.YYYY")}${time ? " " + time : ""}`;

function draftFrom(rental) {
  return {
    id: rental.booking_public_id,
    helmets: Number(rental.helmets_qty) || 0,
    delivery: Boolean(rental.delivery_required),
    address: rental.delivery_address || "",
  };
}

function isDirty(draft, rental) {
  const saved = draftFrom(rental);
  return draft.helmets !== saved.helmets || draft.delivery !== saved.delivery
    || (draft.delivery && draft.address.trim() !== saved.address.trim());
}

function datesRule(rental, lang) {
  const days = rental.changes?.cutoff_days ?? rental.cancellation?.cutoff_days ?? 17;
  if (rental.changes?.can_change_dates) return t(lang, "rent_edit_dates_rule", {days});
  const manager = rental.cancellation?.manager_telegram;
  return manager
    ? t(lang, "rent_edit_dates_manager", {days, manager})
    : t(lang, "rent_edit_dates_manager_no_contact", {days});
}

function buildEditMenu(rental, draft, lang, notice = "") {
  const canOptions = Boolean(rental.changes?.can_change_options);
  const lines = [
    notice ? `${escapeHtml(notice)}\n` : "",
    `<b>${escapeHtml(t(lang, "rent_edit_title"))}</b>`,
    tHtml(lang, "rent_details_model", {model: preview(rental.bike_name || "—", 60)}),
    tHtml(lang, "rent_details_dates", {
      start: day(rental.start_date, rental.pickup_time),
      end: day(rental.end_date, rental.return_time),
    }),
    tHtml(lang, "rent_details_helmets", {helmets: draft.helmets}),
    tHtml(lang, "rent_details_delivery", {
      delivery: t(lang, draft.delivery ? "booking_options_delivery_on" : "booking_options_delivery_off"),
    }),
    draft.delivery
      ? tHtml(lang, "rent_details_address", {address: preview(draft.address || "—", 300)})
      : "",
    "",
    escapeHtml(datesRule(rental, lang)),
    canOptions ? escapeHtml(t(lang, "rent_edit_options_rule")) : "",
    canOptions && draft.delivery ? `<b>${escapeHtml(t(lang, "booking_delivery_not_included"))}</b>` : "",
    canOptions && isDirty(draft, rental) ? `\n<b>${escapeHtml(t(lang, "rent_edit_unsaved"))}</b>` : "",
  ].filter((line, index, all) => line !== "" || (index > 0 && all[index - 1] !== ""));

  const keyboard = [];
  if (rental.changes?.can_change_dates) {
    keyboard.push([{text: t(lang, "rent_edit_dates_btn"), callback_data: "redit:dates"}]);
  }
  if (canOptions) {
    keyboard.push([
      {text: t(lang, "booking_options_helmets_dec"), callback_data: "redit:helm:-"},
      {text: t(lang, "booking_options_helmets_inc"), callback_data: "redit:helm:+"},
    ]);
    keyboard.push([{
      text: t(lang, draft.delivery ? "rent_edit_delivery_off_btn" : "rent_edit_delivery_on_btn"),
      callback_data: "redit:delivery",
    }]);
    if (draft.delivery) {
      keyboard.push([{text: t(lang, "rent_edit_address_btn"), callback_data: "redit:address"}]);
    }
    if (isDirty(draft, rental)) {
      keyboard.push([{text: t(lang, "rent_edit_save_btn"), callback_data: "redit:save"}]);
    }
  }
  keyboard.push([{text: t(lang, "rent_action_back"), callback_data: `rent:details:${rental.booking_public_id}`}]);
  return {text: lines.join("\n").trim(), replyMarkup: {inline_keyboard: keyboard}};
}

/** The shared calendar speaks "book:"; the edit flow has its own callbacks. */
function editCalendar(year, month, lang, options) {
  const keyboard = generateCalendarKeyboard(year, month, [], {lang, backAction: "redit:menu", ...options});
  for (const row of keyboard.inline_keyboard) {
    for (const button of row) {
      if (button.callback_data.startsWith("book:select_date:")) {
        button.callback_data = `redit:d:${button.callback_data.slice("book:select_date:".length)}`;
      } else if (button.callback_data === "book:calendar_prev") {
        button.callback_data = "redit:prev";
      } else if (button.callback_data === "book:calendar_next") {
        button.callback_data = "redit:next";
      }
    }
  }
  return keyboard;
}

function timeKeyboard(lang) {
  const slots = getTimeSlots();
  const rows = [];
  for (let i = 0; i < slots.length; i += 3) {
    rows.push(slots.slice(i, i + 3).map((time) => ({text: time, callback_data: `redit:t:${time}`})));
  }
  rows.push([{text: t(lang, "btn_back"), callback_data: "redit:menu"}]);
  return {inline_keyboard: rows};
}

function errorScreen(error, rental, lang) {
  const code = error instanceof BotApiError ? error.code : "";
  const back = [{text: t(lang, "btn_back"), callback_data: "redit:menu"}];
  if (code === "CLIENT_CHANGE_REQUIRES_MANAGER" || code === "BOOKING_REQUEST_EXPIRED") {
    return {text: datesRule({...rental, changes: {...rental.changes, can_change_dates: false}}, lang), keyboard: [back]};
  }
  if (code === "VEHICLE_UNAVAILABLE" || code === "BOOKING_CONFLICT") {
    return {text: t(lang, "rent_edit_busy"), keyboard: [[{text: t(lang, "booking_other_dates_btn"), callback_data: "redit:dates"}], back]};
  }
  if (error instanceof BotApiError && error.status === 422) {
    return {text: t(lang, "rent_edit_dates_invalid", {days: minimumRentalDays(rental.vehicle?.minimum_rental_days)}), keyboard: [[{text: t(lang, "booking_other_dates_btn"), callback_data: "redit:dates"}], back]};
  }
  throw error;
}

function createRentEditHandler(dependencies = {}) {
  const api = {
    getBooking: dependencies.getBooking || gateway.getBooking,
    changeDates: dependencies.changeDates || gateway.changeBookingDates,
    updateOptions: dependencies.updateOptions || gateway.updateBookingOptions,
  };
  const renderer = dependencies.renderer || botScreenRenderer;

  async function load(ctx) {
    const id = ctx.session.rentEdit?.id;
    return id ? api.getBooking(ctx.from.id, id) : null;
  }

  async function render(ctx, screen, text, inlineKeyboard) {
    return renderer.renderText(ctx, {screen, text, parseMode: "HTML", replyMarkup: {inline_keyboard: inlineKeyboard}, navigationMode: "replace"});
  }

  async function showMenu(ctx, rental, notice = "") {
    const lang = getCtxLang(ctx);
    const draft = ctx.session.rentEdit;
    const menu = buildEditMenu(rental, draft, lang, notice);
    return renderer.renderText(ctx, {screen: "rent_edit", text: menu.text, parseMode: "HTML", replyMarkup: menu.replyMarkup, navigationMode: "replace"});
  }

  async function showCalendar(ctx, rental) {
    const lang = getCtxLang(ctx);
    const edit = ctx.session.rentEdit;
    const pickingEnd = Boolean(edit.start);
    const minDate = pickingEnd
      ? dayjs(edit.start).add(minimumRentalDays(rental.vehicle?.minimum_rental_days), "day").format("YYYY-MM-DD")
      : earliestPickupDate();
    if (!edit.month) {
      const first = dayjs(pickingEnd ? minDate : (rental.start_date > minDate ? rental.start_date : minDate));
      edit.month = {year: first.year(), month: first.month() + 1};
    }
    const text = pickingEnd
      ? t(lang, "rent_edit_pick_end", {start: day(edit.start), days: minimumRentalDays(rental.vehicle?.minimum_rental_days)})
      : t(lang, "rent_edit_pick_start");
    const keyboard = editCalendar(edit.month.year, edit.month.month, lang, {minDate, dateRole: pickingEnd ? "end" : "start", selectedDate: edit.start});
    return renderer.renderText(ctx, {screen: "rent_edit_calendar", text: escapeHtml(text), parseMode: "HTML", replyMarkup: keyboard, navigationMode: "replace"});
  }

  return async function handleRentEdit(ctx) {
    const data = ctx.callbackQuery?.data || "";
    const lang = getCtxLang(ctx);
    await ctx.answerCallbackQuery?.().catch?.(() => {});

    if (data.startsWith("rent:edit:")) {
      const rental = await api.getBooking(ctx.from.id, data.slice("rent:edit:".length));
      if (!rental) return render(ctx, "rent_edit_missing", escapeHtml(t(lang, "rent_current_empty")), [[{text: t(lang, "btn_back"), callback_data: "rent:menu"}]]);
      ctx.session.rentEdit = draftFrom(rental);
      return showMenu(ctx, rental);
    }

    const edit = ctx.session.rentEdit;
    const rental = await load(ctx);
    if (!edit || !rental) {
      return render(ctx, "rent_edit_missing", escapeHtml(t(lang, "rent_edit_expired")), [[{text: t(lang, "rent_btn_current"), callback_data: "rent:current:0"}]]);
    }

    if (data === "redit:menu") {
      delete edit.start; delete edit.end; delete edit.time; delete edit.month;
      return showMenu(ctx, rental);
    }
    if (data === "redit:helm:+" || data === "redit:helm:-") {
      edit.helmets = Math.max(0, Math.min(4, edit.helmets + (data.endsWith("+") ? 1 : -1)));
      return showMenu(ctx, rental);
    }
    if (data === "redit:delivery") {
      edit.delivery = !edit.delivery;
      if (edit.delivery && !edit.address.trim()) {
        ctx.session.step = "waiting_for_rent_edit_address";
        return render(ctx, "rent_edit_address", escapeHtml(t(lang, "rent_edit_address_prompt")), [[{text: t(lang, "btn_back"), callback_data: "redit:menu"}]]);
      }
      return showMenu(ctx, rental);
    }
    if (data === "redit:address") {
      ctx.session.step = "waiting_for_rent_edit_address";
      return render(ctx, "rent_edit_address", escapeHtml(t(lang, "rent_edit_address_prompt")), [[{text: t(lang, "btn_back"), callback_data: "redit:menu"}]]);
    }
    if (data === "redit:save") {
      if (edit.delivery && !edit.address.trim()) {
        ctx.session.step = "waiting_for_rent_edit_address";
        return render(ctx, "rent_edit_address", escapeHtml(t(lang, "rent_edit_address_prompt")), [[{text: t(lang, "btn_back"), callback_data: "redit:menu"}]]);
      }
      const updated = await api.updateOptions(ctx, edit.id, {
        helmets_quantity: edit.helmets,
        delivery_required: edit.delivery,
        delivery_address: edit.delivery ? edit.address.trim() : null,
      });
      ctx.session.rentEdit = draftFrom(updated);
      return showMenu(ctx, updated, t(lang, "rent_edit_saved"));
    }

    if (data === "redit:dates") {
      if (!rental.changes?.can_change_dates) return showMenu(ctx, rental);
      delete edit.start; delete edit.end; delete edit.time; delete edit.month;
      return showCalendar(ctx, rental);
    }
    if (data === "redit:prev" || data === "redit:next") {
      const current = dayjs(`${edit.month.year}-${String(edit.month.month).padStart(2, "0")}-01`).add(data === "redit:next" ? 1 : -1, "month");
      edit.month = {year: current.year(), month: current.month() + 1};
      return showCalendar(ctx, rental);
    }
    if (data.startsWith("redit:d:")) {
      const date = data.slice("redit:d:".length);
      if (!edit.start) {
        edit.start = date;
        delete edit.month;
        return showCalendar(ctx, rental);
      }
      edit.end = date;
      return render(ctx, "rent_edit_time", escapeHtml(t(lang, "rent_edit_pick_time")), timeKeyboard(lang).inline_keyboard);
    }
    if (data.startsWith("redit:t:") && edit.start && edit.end) {
      edit.time = data.slice("redit:t:".length);
      try {
        const quote = await api.changeDates(ctx, edit.id, {starts_on: edit.start, ends_on: edit.end, time: edit.time, preview: true});
        edit.quote = quote;
      } catch (error) {
        const screen = errorScreen(error, rental, lang);
        return render(ctx, "rent_edit_error", escapeHtml(screen.text), screen.keyboard);
      }
      const text = [
        `<b>${escapeHtml(t(lang, "rent_edit_check_title"))}</b>`,
        tHtml(lang, "rent_edit_was", {period: `${day(rental.start_date, rental.pickup_time)} → ${day(rental.end_date, rental.return_time)}`}),
        tHtml(lang, "rent_edit_now", {period: `${day(edit.start, edit.time)} → ${day(edit.end, edit.time)}`}),
        tHtml(lang, "rent_edit_new_total", {price: `${edit.quote.final_total} ${edit.quote.currency || "THB"}`}),
        escapeHtml(rentalDailyAverageLine({price: edit.quote, start_date: edit.start, end_date: edit.end}, lang)
          || t(lang, "rent_details_days", {days: edit.quote.total_days})),
        rental.delivery_required ? `<b>${escapeHtml(t(lang, "booking_delivery_not_included"))}</b>` : "",
      ].filter(Boolean).join("\n");
      return render(ctx, "rent_edit_check", text, [
        [{text: t(lang, "rent_edit_confirm_btn"), callback_data: "redit:confirm"}],
        [{text: t(lang, "booking_other_dates_btn"), callback_data: "redit:dates"}],
        [{text: t(lang, "btn_back"), callback_data: "redit:menu"}],
      ]);
    }
    if (data === "redit:confirm" && edit.start && edit.end && edit.time) {
      let updated;
      try {
        updated = await api.changeDates(ctx, edit.id, {starts_on: edit.start, ends_on: edit.end, time: edit.time});
      } catch (error) {
        const screen = errorScreen(error, rental, lang);
        return render(ctx, "rent_edit_error", escapeHtml(screen.text), screen.keyboard);
      }
      ctx.session.rentEdit = draftFrom(updated);
      return showMenu(ctx, updated, t(lang, "rent_edit_dates_saved"));
    }
    return showMenu(ctx, rental);
  };
}

/** Text typed after "Delivery address" in the edit menu. */
async function handleRentEditAddress(ctx, dependencies = {}) {
  const text = ctx.message?.text?.trim();
  if (!text || !ctx.session.rentEdit) return;
  ctx.session.step = null;
  ctx.session.rentEdit.address = text.slice(0, 2000);
  ctx.session.rentEdit.delivery = true;
  const rental = await (dependencies.getBooking || gateway.getBooking)(ctx.from.id, ctx.session.rentEdit.id);
  if (!rental) return;
  const lang = getCtxLang(ctx);
  const menu = buildEditMenu(rental, ctx.session.rentEdit, lang, t(lang, "booking_options_address_saved"));
  return (dependencies.renderer || botScreenRenderer).renderText(ctx, {screen: "rent_edit", text: menu.text, parseMode: "HTML", replyMarkup: menu.replyMarkup});
}

module.exports = createRentEditHandler();
module.exports.createRentEditHandler = createRentEditHandler;
module.exports.buildEditMenu = buildEditMenu;
module.exports.handleRentEditAddress = handleRentEditAddress;
