const {t, getCtxLang} = require("../utils/i18n");
const {getBotText, loadBotTextConfiguration, renderBotText} = require("../services/botTexts");
const {telegramUsernameUrl} = require("../utils/constants");
const {botScreenRenderer} = require("../services/botScreenRenderer");

function supportKeyboard(lang, backTarget = "menu", managerTelegram = null) {
  const adminUrl = telegramUsernameUrl(managerTelegram);
  const rows = [
    [{text: t(lang, "support_btn_call"), callback_data: "support:call"}],
    [{text: t(lang, "support_btn_faq"), callback_data: "support:faq"}],
    [{text: t(lang, "support_btn_find"), callback_data: "support:find"}],
  ];
  if (adminUrl) {
    rows.push([{text: t(lang, "support_btn_admin"), url: adminUrl}]);
  }
  rows.push([
    {
      text:
        ["start", "main_menu"].includes(backTarget)
          ? t(lang, "btn_main_menu")
          : t(lang, "btn_back"),
      callback_data: `support:back:${backTarget}`,
    },
  ]);
  return {
    inline_keyboard: rows,
  };
}

async function sendSupportMenu(ctx, langOverride, options = {}) {
  const lang = langOverride || getCtxLang(ctx);
  const backTarget = options.backTarget ||
    (options.origin === "rent_menu" ? "rent_menu" : "main_menu");
  const configuration = await loadBotTextConfiguration();
  return (options.renderer || botScreenRenderer).renderText(ctx, {
    screen: "support",
    text: renderBotText(lang, "support_info", {configuration}).text,
    parseMode: "HTML",
    replyMarkup: supportKeyboard(lang, backTarget, configuration?.manager_telegram),
    returnContext: {origin: options.origin || "main_menu"},
    navigationMode: options.navigationMode || "push",
  });
}

async function handleSupportAction(ctx) {
  const lang = getCtxLang(ctx);
  const action = ctx.callbackQuery?.data;

  if (action?.startsWith("support:back")) {
    const parts = action.split(":");
    const target = parts[2] || "start";
    if (target === "menu") {
      return sendSupportMenu(ctx, lang, {navigationMode: "back"});
    }
    if (target === "rent_menu") {
      return require("./rent_menu").sendRentMenu(ctx, lang, {
        navigationMode: "back",
      });
    }
    return require("./main_menu").showMainMenu(ctx, lang);
  }

  if (action === "support:call") {
    return botScreenRenderer.renderText(ctx, {
      screen: "support_call",
      text: await getBotText(lang, "support_call_text"),
      parseMode: "HTML",
      replyMarkup: {
        inline_keyboard: [
          [
            {
              text: t(lang, "support_call_whatsapp_btn"),
              url: "https://wa.me/66971819946",
            },
          ],
          [{text: t(lang, "btn_back"), callback_data: "support:back:menu"}],
        ],
      },
    });
  }

  if (action === "support:faq" || action === "support:find") {
    const screen = action.replace(":", "_");
    const configuration = await loadBotTextConfiguration();
    return botScreenRenderer.renderText(ctx, {
      screen,
      text: renderBotText(lang, screen + "_text", {configuration}).text,
      parseMode: "HTML",
      replyMarkup: supportKeyboard(lang, "menu", configuration?.manager_telegram),
    });
  }
}

module.exports = {sendSupportMenu, handleSupportAction, supportKeyboard};
