const {registerUser, getUserByTelegramId} = require("../services/userService");
const {isLaravelMode} = require("../config/runtime");
const {setUserCommands} = require("../utils/setCommands");
const {getMainMenuKeyboard} = require("../utils/mainMenu");
const {botScreenRenderer} = require("../services/botScreenRenderer");
const {getBotText} = require("../services/botTexts");
const {showMainMenu} = require("../handlers/main_menu");
const {
  t,
  getLanguageKeyboard,
  isSupportedLang,
  normalizeLang,
} = require("../utils/i18n");

module.exports = async (ctx) => {
  const bindingCode = startBindingCode(ctx);
  if (bindingCode !== null) {
    return require("./bind").handleBind(ctx, bindingCode);
  }

  const telegramId = ctx.from.id;
  let user = null;
  try {
    user = await getUserByTelegramId(telegramId);
  } catch (error) {
    if (!isLaravelMode() || error.code !== "CUSTOMER_NOT_SYNCED") throw error;
  }
  let isNewUser = false;

  if (!user) {
    user = await registerUser(ctx.from);
    isNewUser = true;
  } else if (isLaravelMode()) {
    user = await registerUser(ctx.from);
  }

  if (isNewUser) {
    ctx.session.justRegistered = true;
  }

  if (isNewUser || !isSupportedLang(user.lang)) {
    await ctx.reply(t("ru", "lang_prompt"), {
      reply_markup: getLanguageKeyboard(),
    });
    return;
  }

  const lang = normalizeLang(user.lang);
  ctx.session.lang = lang;

  await setUserCommands(user, ctx, lang);

  const isFirstVisit = Boolean(ctx.session.justRegistered);
  if (isFirstVisit) {
    ctx.session.justRegistered = null;
  }

  const name = (!isFirstVisit && user.name) || ctx.from.first_name || t(lang, "user_default_name");
  const welcome = await getBotText(lang, isFirstVisit ? "welcome_new" : "welcome_back", {
    name,
    html: false,
  });
  await ctx.reply(welcome, {reply_markup: getMainMenuKeyboard(lang)});
  ctx.session.pricesShortcutRemoved = true;

  const isNameOk = !!user.name;
  const isPhoneOk = !!user.phone;

  if (!isNameOk) {
    ctx.session.step = "waiting_for_name";
    ctx.session.scenario = "registration";
    return botScreenRenderer.renderText(ctx, {
      screen: "registration_name",
      text: t(lang, "enter_name"),
      navigationMode: "reset",
      forceNewMessage: true,
    });
  }

  if (!isPhoneOk) {
    ctx.session.step = "waiting_for_phone";
    ctx.session.scenario = "registration";
    return botScreenRenderer.renderText(ctx, {
      screen: "registration_phone",
      text: t(lang, "enter_phone"),
      navigationMode: "reset",
      forceNewMessage: true,
    });
  }

  if (ctx.session.scenario === 'registration') {
    ctx.session.step = null;
    ctx.session.scenario = null;
  }

  return showMainMenu(ctx, lang, {
    navigationMode: "reset",
    forceNewMessage: true,
  });
};

function startBindingCode(ctx) {
  let payload = typeof ctx.match === "string" ? ctx.match.trim() : "";

  if (!payload) {
    const match = /^\/start(?:@[A-Za-z0-9_]+)?(?:\s+(.+))?\s*$/.exec(
      ctx.message?.text || ""
    );
    payload = match?.[1]?.trim() || "";
  }

  const binding = /^bind_(.*)$/i.exec(payload);
  return binding ? binding[1].trim() : null;
}

module.exports.startBindingCode = startBindingCode;
