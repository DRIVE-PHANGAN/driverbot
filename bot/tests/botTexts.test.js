const assert = require("node:assert/strict");
const test = require("node:test");
const dictionaries = require("../langs");
const {getBotText, loadBotTextConfiguration, renderBotText} = require("../services/botTexts");
const {t} = require("../utils/i18n");

test("the three admin defaults match the bundled bot dictionaries exactly", () => {
  const snapshot = require("../../backend/resources/bot-text-defaults.json");
  const keys = [
    "welcome_new", "welcome_back", "menu_title", "conditions_info", "about_info",
    "support_info", "support_call_text", "support_faq_text", "support_find_text", "booking_request_policy",
  ];
  assert.deepEqual(Object.keys(snapshot).sort(), Object.keys(dictionaries).sort());
  for (const [lang, dictionary] of Object.entries(dictionaries)) {
    assert.deepEqual(snapshot[lang], Object.fromEntries(keys.map((key) => [key, dictionary[key]])));
  }
});

test("greetings use a literal name and escape operator text on HTML screens", () => {
  const configuration = {bot_texts: {en: {welcome_new: "<b>Hi {name}!</b>"}}};
  const options = {configuration, name: "<Alex> & $& {name}"};
  assert.deepEqual(renderBotText("en", "welcome_new", {...options, html: false}), {
    text: "<b>Hi <Alex> & $& {name}!</b>",
    valid: true,
  });
  assert.deepEqual(renderBotText("en", "welcome_new", options), {
    text: "&lt;b&gt;Hi &lt;Alex&gt; &amp; $&amp; {name}!&lt;/b&gt;",
    valid: true,
  });
  assert.equal(renderBotText("ua", "welcome_new", options).text, t("ua", "welcome_new", {name: options.name}));
});

test("malformed and oversized overrides use bundled defaults without affecting other messages", () => {
  const configuration = {bot_texts: {en: {
    welcome_new: "{unknown}",
    conditions_info: "😀".repeat(2048),
    about_info: "New about & contact",
  }}};
  assert.deepEqual(renderBotText("en", "welcome_new", {configuration, name: "Alex"}), {
    text: t("en", "welcome_new", {name: "Alex"}),
    valid: false,
  });
  assert.deepEqual(renderBotText("en", "conditions_info", {configuration, prefix: "Policy\n\n"}), {
    text: "Policy\n\n" + t("en", "conditions_info"),
    valid: false,
  });
  assert.equal(renderBotText("en", "about_info", {configuration}).text, "New about &amp; contact");
  assert.equal(renderBotText("ru", "about_info", {configuration}).text, t("ru", "about_info"));
});

test("legacy mode and a failed Laravel configuration use the original texts", async () => {
  const original = process.env.BOT_DATA_MODE;
  const gateway = require("../services/laravelGateway");
  const originalGetConfiguration = gateway.getConfiguration;
  let attempted = 0;
  gateway.getConfiguration = async () => {
    attempted += 1;
    throw new Error("synthetic configuration failure");
  };
  try {
    process.env.BOT_DATA_MODE = "legacy";
    assert.equal(await loadBotTextConfiguration(), null);
    assert.equal(attempted, 0);
    process.env.BOT_DATA_MODE = "laravel";
    assert.equal(await getBotText("en", "support_info"), t("en", "support_info"));
    assert.equal(attempted, 1);
  } finally {
    gateway.getConfiguration = originalGetConfiguration;
    if (original === undefined) delete process.env.BOT_DATA_MODE;
    else process.env.BOT_DATA_MODE = original;
  }
});

test("the menu, about and support screens use the matching published locale", async () => {
  const originalMode = process.env.BOT_DATA_MODE;
  const gateway = require("../services/laravelGateway");
  const originalGetConfiguration = gateway.getConfiguration;
  const {botScreenRenderer} = require("../services/botScreenRenderer");
  const originalRender = botScreenRenderer.renderText;
  const {showMainMenu, handleMainMenuAction} = require("../handlers/main_menu");
  const {sendSupportMenu, handleSupportAction} = require("../handlers/support");
  const messages = {
    menu_title: "Menu text",
    about_info: "About <our team>",
    support_info: "Support text",
    support_call_text: "Phone text",
    support_faq_text: "FAQ text",
    support_find_text: "Find us at https://example.test/map",
  };
  const screens = [];
  const ctx = {session: {lang: "en"}};
  try {
    process.env.BOT_DATA_MODE = "laravel";
    gateway.getConfiguration = async () => ({
      manager_telegram: "@example_manager",
      bot_texts: {en: messages, ru: {menu_title: "Другое меню"}},
    });
    botScreenRenderer.renderText = async (_ctx, payload) => screens.push(payload);
    await showMainMenu(ctx);
    await handleMainMenuAction(ctx, "about");
    await sendSupportMenu(ctx);
    for (const action of ["support:call", "support:faq", "support:find"]) {
      ctx.callbackQuery = {data: action};
      await handleSupportAction(ctx);
    }
    assert.deepEqual(screens.map(({screen, text}) => [screen, text]), [
      ["main_menu", messages.menu_title],
      ["about", "About &lt;our team&gt;"],
      ["support", messages.support_info],
      ["support_call", messages.support_call_text],
      ["support_faq", messages.support_faq_text],
      ["support_find", messages.support_find_text],
    ]);
    assert.equal(
      screens[2].replyMarkup.inline_keyboard.flat().find((button) => button.url)?.url,
      "https://t.me/example_manager"
    );
  } finally {
    botScreenRenderer.renderText = originalRender;
    gateway.getConfiguration = originalGetConfiguration;
    if (originalMode === undefined) delete process.env.BOT_DATA_MODE;
    else process.env.BOT_DATA_MODE = originalMode;
  }
});
