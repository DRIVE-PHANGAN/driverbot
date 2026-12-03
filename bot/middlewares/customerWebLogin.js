const {randomBytes} = require("crypto");
const {getBotApiClient} = require("../services/botApiClient");
const {t, isSupportedLang, normalizeLang} = require("../utils/i18n");

const CHALLENGE = /^[A-Za-z0-9_-]{43}$/;
const CODE = /^[A-F0-9]{6}$/;
const CALLBACK = /^webauth:(confirm|cancel):([A-Za-z0-9_-]{16})$/;
const ORIGINS = new Set([
  "https://drivephangan.com",
  "https://drive-preview.2-26-60-62.sslip.io",
]);

function startChallenge(ctx) {
  const match = /^\/start(?:@[A-Za-z0-9_]+)?(?:\s+([\s\S]*))?$/i.exec(String(ctx.message?.text || "").trim());
  const payload = match?.[1] || "";
  return /^web_/i.test(payload) ? payload.slice(4) : null;
}

function preferredLanguage(ctx) {
  if (isSupportedLang(ctx.session?.lang)) return normalizeLang(ctx.session.lang);
  const code = String(ctx.from?.language_code || "").toLowerCase().split("-")[0];
  return normalizeLang(code === "uk" ? "ua" : code);
}

function privateActor(ctx) {
  return Number.isSafeInteger(ctx.from?.id) && ctx.from.id > 0 &&
    ctx.chat?.type === "private" && String(ctx.chat.id) === String(ctx.from.id);
}

function failureKey(error) {
  if (Number(error?.status) === 429) return "web_login_rate_limited";
  if ([400, 403, 409, 410, 422].includes(Number(error?.status))) return "web_login_invalid";
  return "web_login_unavailable";
}

async function answer(ctx, text) {
  try { await ctx.answerCallbackQuery({text, show_alert: Boolean(text)}); } catch { /* Old Telegram callbacks may no longer be answerable. */ }
}

async function replacePrompt(ctx, text, replyMarkup = {inline_keyboard: []}) {
  // Edit only the auth prompt; the booking renderer and its navigation state are untouched.
  try { return await ctx.editMessageText(text, {reply_markup: replyMarkup, link_preview_options: {is_disabled: true}}); }
  catch {
    try { return await ctx.reply(text, {reply_markup: replyMarkup, link_preview_options: {is_disabled: true}}); }
    catch { throw new Error("Could not deliver website login response"); }
  }
}

function createCustomerWebLogin({clientFactory = getBotApiClient, now = Date.now, randomKey = () => randomBytes(12).toString("base64url")} = {}) {
  return async (ctx, next) => {
    const challenge = startChallenge(ctx);
    const callbackData = String(ctx.callbackQuery?.data || "");
    const isCallback = callbackData.startsWith("webauth:");
    if (challenge === null && !isCallback) return next();

    const lang = preferredLanguage(ctx);
    if (!privateActor(ctx)) {
      if (isCallback) return answer(ctx, t(lang, "web_login_private_only"));
      return ctx.reply(t(lang, "web_login_private_only"));
    }
    ctx.session ||= {};
    const telegramId = String(ctx.from.id);

    if (challenge !== null) {
      // A fresh link replaces only the prior login prompt, never a booking or registration draft.
      delete ctx.session.webAuth;
      if (!CHALLENGE.test(challenge)) return ctx.reply(t(lang, "web_login_invalid"));
      let data;
      try {
        const payload = await clientFactory().post("/customer-auth/inspect", {
          body: {challenge, telegram_id: telegramId},
        });
        data = payload?.data;
        if (!data || typeof data.confirmation_code !== "string" || !CODE.test(data.confirmation_code) || !["ru", "en", "uk"].includes(data.locale) ||
            !ORIGINS.has(data.origin) || !Number.isInteger(data.expires_in) || data.expires_in < 1 || data.expires_in > 300) {
          throw new Error("Invalid auth inspection response");
        }
      } catch (error) {
        // Do not log challenge, code, backend messages, user fields or service credentials.
        return ctx.reply(t(lang, failureKey(error)));
      }
      const promptLang = data.locale === "uk" ? "ua" : data.locale;
      const state = {key: randomKey(), challenge, telegramId, confirmationCode: data.confirmation_code,
        locale: data.locale, origin: data.origin, expiresAt: now() + data.expires_in * 1000};
      if (!/^[A-Za-z0-9_-]{16}$/.test(state.key)) throw new Error("Invalid login session key");
      let message;
      try { message = await ctx.reply(t(promptLang, "web_login_prompt", {code: state.confirmationCode, origin: state.origin}), {
        link_preview_options: {is_disabled: true},
        reply_markup: {inline_keyboard: [[
          {text: t(promptLang, "web_login_confirm"), callback_data: "webauth:confirm:" + state.key},
          {text: t(promptLang, "web_login_cancel"), callback_data: "webauth:cancel:" + state.key},
        ]]},
      }); } catch {
        // Telegram errors can include the entire outbound prompt. Keep codes out of bot.catch logs.
        throw new Error("Could not deliver website login prompt");
      }
      if (!Number.isSafeInteger(message?.message_id) || message.message_id < 1) throw new Error("Missing login prompt message ID");
      ctx.session.webAuth = {...state, messageId: message.message_id};
      return;
    }

    const match = CALLBACK.exec(callbackData);
    const state = ctx.session.webAuth;
    if (!match || !state || state.key !== match[2] || state.telegramId !== telegramId ||
        state.messageId !== ctx.callbackQuery?.message?.message_id || !CHALLENGE.test(state.challenge) ||
        typeof state.confirmationCode !== "string" || !CODE.test(state.confirmationCode) || !["ru", "en", "uk"].includes(state.locale) || !ORIGINS.has(state.origin)) {
      return answer(ctx, t(lang, "web_login_invalid"));
    }
    const promptLang = state.locale === "uk" ? "ua" : state.locale;
    delete ctx.session.webAuth;
    if (!Number.isFinite(state.expiresAt) || state.expiresAt <= now()) {
      await answer(ctx);
      return replacePrompt(ctx, t(promptLang, "web_login_invalid"));
    }
    await answer(ctx);
    if (match[1] === "cancel") return replacePrompt(ctx, t(promptLang, "web_login_cancelled"));

    let data;
    try {
      const payload = await clientFactory().post("/customer-auth/confirm", {
        body: {challenge: state.challenge, telegram_id: telegramId, confirmation_code: state.confirmationCode},
      });
      data = payload?.data;
      if (data?.confirmed !== true || data.origin !== state.origin) throw new Error("Invalid auth confirmation response");
    } catch (error) {
      return replacePrompt(ctx, t(promptLang, failureKey(error)));
    }
    return replacePrompt(ctx, t(promptLang, "web_login_confirmed"), {inline_keyboard: [[
      {text: t(promptLang, "web_login_return"), url: state.origin + "/" + state.locale + "/account"},
    ]]});
  };
}

module.exports = createCustomerWebLogin();
module.exports.createCustomerWebLogin = createCustomerWebLogin;
module.exports.startChallenge = startChallenge;
