const {createHash, randomUUID} = require("crypto");
const {getBotApiClient, idempotencyKey} = require("./botApiClient");

function stableKey(prefix, telegramId, value) {
  const hash = createHash("sha256").update(JSON.stringify(value)).digest("hex").slice(0, 24);
  return `telegram:${telegramId}:${prefix}:${hash}`;
}

function mutationKey(prefix, telegramId) {
  return `telegram:${telegramId}:${prefix}:${randomUUID()}`;
}

function telegramLocale(locale) {
  const base = String(locale || "").trim().toLowerCase().split("-")[0];
  if (base === "uk") return "ua";
  return ["ru", "en", "ua"].includes(base) ? base : null;
}

function api() {
  return getBotApiClient();
}

function normalizeVehicle(vehicle) {
  if (!vehicle) return null;
  return {
    ...vehicle,
    vehicle_type: vehicle.type,
    category_id: vehicle.category?.id || null,
    category_code: vehicle.category?.code || null,
    category_name: vehicle.category?.name || null,
    image_url: vehicle.primary_photo?.url || (vehicle.primary_photo?.original_url ? null : vehicle.primary_photo?.thumbnail_url) || null,
  };
}

function profileAsLegacyUser(profile) {
  if (!profile) return null;
  return {
    id: profile.id,
    telegram_id: profile.telegram?.id,
    telegram_name: profile.telegram?.username?.replace(/^@/, "") || null,
    name: profile.name,
    phone: profile.phone,
    lang: profile.locale,
    passport_photo_file_id: profile.passport?.has_document ? "stored-in-laravel" : null,
    meta: {passport_number: profile.passport?.number || null},
    profile_complete: profile.profile_complete,
    terms: profile.terms,
    is_admin: false,
  };
}

function dateTime(date, time) {
  return time ? `${date}T${time}:00` : null;
}

function normalizeBooking(booking) {
  if (!booking) return null;
  return {
    ...booking,
    id: booking.public_id,
    booking_public_id: booking.public_id,
    bike_id: booking.vehicle?.id,
    bike_name: booking.vehicle?.name,
    bike_desc: booking.vehicle?.description,
    start_date: booking.starts_on,
    end_date: booking.ends_on,
    start_at: dateTime(booking.starts_on, booking.pickup_time),
    end_at: dateTime(booking.ends_on, booking.return_time),
    total_price: booking.price?.final_total ?? null,
    currency: booking.price?.currency || "THB",
    helmets_qty: booking.options?.helmets_quantity || 0,
    delivery_required: Boolean(booking.options?.delivery_required),
    delivery_address: booking.options?.delivery_address || null,
    comment: booking.options?.client_comment || null,
    can_cancel: Boolean(booking.can_cancel),
    cancellation: booking.cancellation || null,
  };
}

async function syncTelegramUser(user) {
  const body = {
    telegram_id: String(user.id),
    username: user.username || null,
    first_name: user.first_name || null,
    last_name: user.last_name || null,
    locale: telegramLocale(user.language_code),
  };
  const payload = await api().post("/customers/sync", {
    body,
    idempotencyKey: mutationKey("sync", user.id),
  });
  return profileAsLegacyUser(payload.data);
}

async function bindAdminTelegram(ctx, code) {
  const user = ctx.from || {};
  const chat = ctx.chat || ctx.message?.chat || {};
  const payload = await api().post("/admin-telegram-bindings", {
    telegramId: String(user.id),
    idempotencyKey: idempotencyKey(ctx, "admin-telegram-binding"),
    body: {
      code: String(code || "").trim(),
      chat_id: String(chat.id),
      chat_type: String(chat.type || ""),
      username: user.username || null,
      first_name: user.first_name || null,
      last_name: user.last_name || null,
      locale: telegramLocale(user.language_code),
    },
  });

  return payload.data;
}

async function revokeExposedAdminTelegramBindingCode(ctx, code) {
  const payload = await api().post("/admin-telegram-binding-codes/revoke", {
    telegramId: String(ctx.from?.id || ""),
    idempotencyKey: idempotencyKey(ctx, "admin-telegram-binding-code-revoke"),
    body: {code: String(code || "").trim()},
  });

  return payload.data;
}

async function getProfile(telegramId) {
  const payload = await api().get("/customers/me", {telegramId});
  return profileAsLegacyUser(payload.data);
}

async function acceptTerms(telegramId, version, ctx) {
  const body = {terms_version: version, accepted: true};
  const key = ctx ? idempotencyKey(ctx, "terms-accept") : mutationKey("terms-accept", telegramId);
  const response = await api().post("/customers/me/terms", {
    telegramId, body, idempotencyKey: key,
  });
  return profileAsLegacyUser(response.data);
}

async function updateProfile(telegramId, changes) {
  const payload = await api().patch("/customers/me", {
    telegramId,
    body: changes,
    idempotencyKey: mutationKey("profile", telegramId),
  });
  return profileAsLegacyUser(payload.data);
}

async function uploadPassport(telegramId, {buffer, filename, mimeType}) {
  const formData = new FormData();
  formData.set("type", "passport");
  formData.set("document", new Blob([buffer], {type: mimeType || "image/jpeg"}), filename);
  const fileHash = createHash("sha256").update(buffer).digest("hex").slice(0, 32);
  const payload = await api().post("/customers/me/documents", {
    telegramId,
    formData,
    idempotencyKey: `telegram:${telegramId}:passport:${fileHash}`,
  });
  return payload.data;
}

let configurationCache;
let configurationExpiresAt = 0;

async function getConfiguration({refresh = false} = {}) {
  if (!refresh && configurationCache && Date.now() < configurationExpiresAt) {
    return configurationCache;
  }
  const payload = await api().get("/configuration");
  configurationCache = payload.data;
  require("../utils/customerRentalPolicy").configureCustomerRentalPolicy(configurationCache);
  configurationExpiresAt = Date.now() + 5 * 60 * 1000;
  return configurationCache;
}

async function listCategories() {
  const payload = await api().get("/categories");
  return payload.data || [];
}

async function listVehicles(filters = {}) {
  const payload = await api().get("/vehicles", {query: filters});
  return (payload.data || []).map(normalizeVehicle);
}

function quoteTiming(options = {}) {
  const complete = /^\d{2}:\d{2}$/.test(options.pickupTime || "") && /^\d{2}:\d{2}$/.test(options.returnTime || "");
  const mode = options.mode || (complete ? "final" : "provisional");
  if (!["final", "provisional"].includes(mode) || mode === "final" && !complete) {
    const error = new Error("Actual pickup and return times are required"); error.code = "booking_times_required"; throw error;
  }
  return {quote_mode: mode, ...(mode === "final" ? {pickup_time: options.pickupTime, return_time: options.returnTime} : {})};
}
async function listAvailableVehicles(filters) {
  const timing = quoteTiming({pickupTime: filters.startTime, returnTime: filters.endTime});
  const payload = await api().get("/vehicles/available", {query: {start_date: filters.startDate, end_date: filters.endDate, category_id: filters.categoryId, type: filters.vehicleType, ...timing}});
  const result = (payload.data || []).map(normalizeVehicle);
  result.provisionalTimes = payload.meta?.provisional_times ?? timing.quote_mode === "provisional";
  return result;
}

async function getVehicle(vehicleId) {
  const payload = await api().get(`/vehicles/${vehicleId}`);
  return normalizeVehicle(payload.data);
}

async function calendarAvailability(vehicleId, startDate, endDate, options = {}) {
  const timing = quoteTiming(options);
  const payload = await api().get(`/vehicles/${vehicleId}/availability`, {query: {start_date: startDate, end_date: endDate, ...(options.selectedStart ? {selected_starts_on: options.selectedStart} : {}), ...timing}});
  return payload.data;
}
async function unavailableDates(vehicleId, startDate, endDate, options = {}) {
  const data = await calendarAvailability(vehicleId, startDate, endDate, options);
  const result = [...(data?.unavailable_dates || [])];
  if (!Array.isArray(data?.day_availability) || typeof data.provisional_times !== "boolean" || data.selected_starts_on !== (options.selectedStart || null)) throw new Error("Invalid selected-start calendar response");
  result.dayAvailability = data.day_availability;
  result.provisionalTimes = data.provisional_times;
  return result;
}
async function quote(vehicleId, startDate, endDate, options = {mode: "final"}) {
  const timing = quoteTiming(options);
  const payload = await api().post("/quotes", {body: {vehicle_id: vehicleId, starts_on: startDate, ends_on: endDate, ...timing}, safeRetry: true});
  return payload.data;
}

async function createBookings(ctx, items, confirmationKey) {
  const termsVersion = String(ctx.session?.acceptedTermsVersion || "");
  if (!termsVersion) {
    throw new Error("Accepted rental terms version is required");
  }
  const payload = await api().post("/bookings", {
    telegramId: ctx.from.id,
    idempotencyKey: confirmationKey || idempotencyKey(ctx, "bookings-create"),
    body: {
      terms_accepted: true,
      terms_version: termsVersion,
      items,
    },
  });
  return (payload.data || []).map((entry) => ({
    client_reference: entry.client_reference,
    booking: normalizeBooking(entry.booking),
  }));
}

function nonNegativeInteger(value) {
  const parsed = Number(value);
  return Number.isSafeInteger(parsed) && parsed >= 0 ? parsed : null;
}

function bookingPagination(payload, fallback) {
  const meta = payload?.meta?.pagination || payload?.meta || {};
  const total = nonNegativeInteger(
    meta.total ?? meta.total_count ?? meta.count
  );
  const limit = nonNegativeInteger(meta.limit ?? meta.per_page) ?? fallback.limit;
  const offset = nonNegativeInteger(meta.offset) ?? fallback.offset;
  const explicitHasMore = meta.has_more ?? meta.hasMore;
  const hasMore = typeof explicitHasMore === "boolean"
    ? explicitHasMore
    : total !== null
    ? offset + fallback.itemsLength < total
    : fallback.itemsLength >= limit;

  return {total, limit, offset, hasMore};
}

async function listBookingsPage(telegramId, scope, {limit = 50, offset = 0} = {}) {
  const payload = await api().get("/customers/me/bookings", {
    telegramId,
    query: {scope, limit, offset},
  });
  const items = (payload.data || []).map(normalizeBooking);
  return {
    items,
    ...bookingPagination(payload, {limit, offset, itemsLength: items.length}),
  };
}

async function listBookings(telegramId, scope, options = {}) {
  return (await listBookingsPage(telegramId, scope, options)).items;
}

async function getBooking(telegramId, publicId) {
  const payload = await api().get(`/bookings/${publicId}`, {telegramId});
  return normalizeBooking(payload.data);
}

async function cancelBooking(ctx, publicId, reason = null) {
  const body = reason ? {reason} : {};
  const payload = await api().post(`/bookings/${publicId}/cancel`, {
    telegramId: ctx.from.id,
    idempotencyKey: stableKey(`booking-cancel:${publicId}`, ctx.from.id, body),
    body,
  });
  return normalizeBooking(payload.data);
}

/** Moves the customer's booking to new dates; with preview true only the new quote comes back. */
async function changeBookingDates(ctx, publicId, {starts_on, ends_on, time, preview = false}) {
  const body = {starts_on, ends_on, time, ...(preview ? {preview: true} : {})};
  const payload = await api().post(`/bookings/${publicId}/dates`, {
    telegramId: ctx.from.id,
    idempotencyKey: mutationKey(`booking-dates:${publicId}`, ctx.from.id),
    body,
  });
  return preview ? payload.data.quote : normalizeBooking(payload.data);
}

/** Changes helmets and delivery of the customer's booking. */
async function updateBookingOptions(ctx, publicId, body) {
  const payload = await api().post(`/bookings/${publicId}/options`, {
    telegramId: ctx.from.id,
    idempotencyKey: mutationKey(`booking-options:${publicId}`, ctx.from.id),
    body,
  });
  return normalizeBooking(payload.data);
}

module.exports = {
  bindAdminTelegram,
  cancelBooking,
  changeBookingDates,
  updateBookingOptions,
  createBookings,
  getBooking,
  getConfiguration,
  getProfile,
  getVehicle,
  listAvailableVehicles,
  listBookings,
  listBookingsPage,
  listCategories,
  listVehicles,
  normalizeBooking,
  normalizeVehicle,
  bookingPagination,
  profileAsLegacyUser,
  acceptTerms,
  syncTelegramUser,
  unavailableDates,
  calendarAvailability,
  quoteTiming,
  updateProfile,
  uploadPassport,
  quote,
  revokeExposedAdminTelegramBindingCode,
};
