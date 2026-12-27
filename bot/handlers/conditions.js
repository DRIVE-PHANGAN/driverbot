const {createHash} = require("node:crypto");
const db = require("../connect");
const {t, getCtxLang} = require("../utils/i18n");
const {isLaravelMode} = require("../config/runtime");
const {markTermsAccepted, restoreTermsAcceptance} = require("../services/sessionCartService");
const gateway = require("../services/laravelGateway");
const {botScreenRenderer} = require("../services/botScreenRenderer");
const {loadBotTextConfiguration, renderBotText} = require("../services/botTexts");
const {escapeHtml} = require("../utils/html");

const TELEGRAM_TEXT_LIMIT = 4096;

const TERMS_ORIGINS = new Set(["main_menu", "booking_confirmation"]);
const VERSIONED_ACCEPT_ACTION = /^conditions:accept:([a-f0-9]{24})$/;

function termsToken(version) {
  return createHash("sha256").update(version).digest("hex").slice(0, 24);
}

function normalizeTermsOrigin(value) {
  return TERMS_ORIGINS.has(value) ? value : "main_menu";
}

async function acceptCurrentTerms(ctx, api = gateway) {
  // Accept the version actually shown, never a newer unseen version.
  await api.acceptTerms(ctx.from.id, ctx.session.viewedTermsVersion, ctx);
  markTermsAccepted(ctx, ctx.session.viewedTermsVersion);
}

function conditionsKeyboard(lang, accepted, canAccept = true, version = null) {
  const acceptAction = version ? "conditions:accept:" + termsToken(version) : "conditions:accept";
  const acceptance = accepted || canAccept ? [[{
    text: accepted
      ? t(lang, "conditions_accepted_label")
      : t(lang, "conditions_accept_btn"),
    callback_data: accepted ? "noop" : acceptAction,
  }]] : [];
  return {
    inline_keyboard: [
      ...acceptance,
      [{text: t(lang, "rent_btn_contract"), callback_data: "conditions:contract"}],
      [{text: t(lang, "btn_back"), callback_data: "conditions:back"}],
    ],
  };
}

async function hasAcceptedTerms(ctx, api = gateway) {
  if (isLaravelMode()) {
    restoreTermsAcceptance(ctx, await api.getProfile(ctx.from.id));
    return Boolean(ctx.session?.acceptTerms && ctx.session?.acceptedTermsVersion);
  }
  if (ctx.session?.acceptTerms) return true;

  const user = await db("users").where({telegram_id: ctx.from.id}).first();
  if (!user) return false;
  const accepted = Boolean(await db("rentals")
    .where({user_id: user.id, status: "process", accept_terms: true})
    .first());
  if (accepted) ctx.session.acceptTerms = true;
  return accepted;
}

async function sendConditions(ctx, langOverride, options = {}) {
  const lang = langOverride || getCtxLang(ctx);
  const origin = normalizeTermsOrigin(
    options.origin || ctx.session?.termsOrigin || "main_menu"
  );
  if (ctx.session) ctx.session.termsOrigin = origin;
  const api = options.gateway || gateway;
  const laravel = isLaravelMode();
  const configuration = options.configuration === undefined
    ? await loadBotTextConfiguration(api, {refresh: true})
    : options.configuration;
  const {text, valid} = renderBotText(lang, "conditions_info", {
    configuration,
  });
  const version = valid && typeof configuration?.terms_version === "string"
    ? configuration.terms_version
    : null;
  const canAccept = !laravel || Boolean(version);
  const accepted = laravel
    ? canAccept && await hasAcceptedTerms(ctx, api).catch(() => false)
      && ctx.session.acceptedTermsVersion === version
    : await hasAcceptedTerms(ctx, api);

  // On «Подтвердить» the terms come with one line saying why, so the customer
  // reads and accepts on a single screen (asked once per terms version).
  const intro = origin === "booking_confirmation" && !accepted
    ? `<b>${escapeHtml(t(lang, "conditions_accept_required"))}</b>\n\n`
    : "";
  const result = await (options.renderer || botScreenRenderer).renderText(ctx, {
    screen: "conditions",
    text: intro && (intro + text).length <= TELEGRAM_TEXT_LIMIT ? intro + text : text,
    parseMode: "HTML",
    replyMarkup: conditionsKeyboard(lang, accepted, canAccept, version),
    returnContext: {termsOrigin: origin},
    navigationMode: options.navigationMode || "push",
  });
  if (laravel && ctx.session) {
    ctx.session.viewedTermsVersion = version || null;
  }
  return result;
}

async function persistTermsAcceptance(ctx, api = gateway) {
  if (isLaravelMode()) {
    await acceptCurrentTerms(ctx, api);
    return;
  }

  const user = await db("users").where({telegram_id: ctx.from.id}).first();
  if (user) {
    await db("rentals")
      .where({user_id: user.id, status: "process"})
      .update({accept_terms: true});
  }
  ctx.session.acceptTerms = true;
}

async function returnFromConditions(ctx, options = {}) {
  const origin = normalizeTermsOrigin(
    options.origin || ctx.session?.termsOrigin || "main_menu"
  );
  if (ctx.session) ctx.session.termsOrigin = null;

  if (origin === "booking_confirmation" && options.submit) {
    // Accepted from the booking: send the request right away, no second «Подтвердить».
    return require("./book_confirm")(ctx);
  }
  if (origin === "booking_confirmation") {
    return require("./book_draft").showBookingDraft(ctx, {
      renderer: options.renderer,
      origin: "conditions",
      navigationMode: "back",
    });
  }
  return require("./main_menu").showMainMenu(ctx, undefined, {
    renderer: options.renderer,
    navigationMode: "reset",
  });
}

async function handleConditionsActionWithDeps(ctx, dependencies = {}) {
  const action = ctx.callbackQuery?.data;
  const lang = getCtxLang(ctx);
  const renderer = dependencies.renderer || botScreenRenderer;
  const api = dependencies.gateway || gateway;

  if (action === "conditions:open") {
    return sendConditions(ctx, lang, {renderer, gateway: api});
  }
  if (action === "conditions:back") {
    return returnFromConditions(ctx, {renderer});
  }
  const token = VERSIONED_ACCEPT_ACTION.exec(action || "")?.[1];
  if (!token && !["conditions:accept", "conditions:accept_toggle"].includes(action)) {
    return undefined;
  }

  const origin = normalizeTermsOrigin(
    ctx.session?.termsOrigin ||
      (action === "conditions:accept_toggle"
        ? "booking_confirmation"
        : "main_menu")
  );
  const laravel = isLaravelMode();
  const accepted = laravel
    ? await hasAcceptedTerms(ctx, api).catch(() => false)
    : await hasAcceptedTerms(ctx, api);
  if (!accepted) {
    if (laravel) {
      const configuration = await loadBotTextConfiguration(api, {refresh: true});
      const version = configuration?.terms_version;
      if (typeof version !== "string" || !version
        || ctx.session.viewedTermsVersion !== version || token !== termsToken(version)) {
        return sendConditions(ctx, lang, {renderer, gateway: api, origin, configuration});
      }
    }
    try {
      await persistTermsAcceptance(ctx, api);
    } catch (error) {
      if (!laravel || error.code !== "TERMS_VERSION_OUTDATED") throw error;
      return sendConditions(ctx, lang, {renderer, gateway: api, origin});
    }
  }
  return returnFromConditions(ctx, {origin, renderer, submit: !accepted});
}

async function handleConditionsAction(ctx) {
  return handleConditionsActionWithDeps(ctx);
}

module.exports = {
  TERMS_ORIGINS,
  VERSIONED_ACCEPT_ACTION,
  conditionsKeyboard,
  handleConditionsAction,
  handleConditionsActionWithDeps,
  normalizeTermsOrigin,
  returnFromConditions,
  sendConditions,
};
