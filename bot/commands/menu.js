const {t, getCtxLang} = require("../utils/i18n");
const {getMainMenuKeyboard} = require("../utils/mainMenu");

// Shows the main menu from any state.
module.exports = async (ctx) => {
  // Reset step/scenario so the user can freely navigate.
  if (ctx.session) {
    ctx.session.step = null;
    ctx.session.scenario = null;
    if (!ctx.session.pricesShortcutRemoved) {
      const lang = getCtxLang(ctx);
      await ctx.reply(t(lang, "quick_actions_ready"), {
        reply_markup: getMainMenuKeyboard(lang),
      });
      ctx.session.pricesShortcutRemoved = true;
    }
  }
  return require("../handlers/main_menu").showMainMenu(ctx, undefined, {
    navigationMode: "reset",
    forceNewMessage: true,
  });
};
