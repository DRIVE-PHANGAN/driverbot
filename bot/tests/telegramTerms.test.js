const assert = require("node:assert/strict");
const test = require("node:test");
const {createHash} = require("node:crypto");
const dictionaries = require("../langs");
const {renderTelegramTerms} = require("../utils/telegramTerms");
const {renderBotText} = require("../services/botTexts");
const {sendConditions} = require("../handlers/conditions");

test("bundled conditions are the exact approved PR 28 texts at commit 779bdbee", () => {
  const hashes = {
    ru: "909a0b4fb184ca1cc40a77f867caae3194005e5eced1b36c5517018f02c14b81",
    ua: "df52b87c88701a47d04df20fd57fb07a0ff783b8f24dbd284011524496877c8f",
    en: "cec84abcade3bd09248e75e19329bdb1ee99fc8f567ce4272447d6a2c7a80426",
  };
  for (const [lang, hash] of Object.entries(hashes)) {
    assert.equal(createHash("sha256").update(dictionaries[lang].conditions_info).digest("hex"), hash, lang);
  }
});

test("all three terms have a short summary, seven native sections and Telegram-safe parsed length", () => {
  const hints = {ru: /минимум за 3 суток.*5 дней/, ua: /щонайменше за 3 доби.*5 днів/, en: /at least 3 days ahead.*5-day minimum/};
  for (const [lang, dictionary] of Object.entries(dictionaries)) {
    const text = dictionary.conditions_info;
    const parsed = renderTelegramTerms(text);
    assert.ok(parsed, lang);
    assert.equal((text.match(/<blockquote expandable>/g) || []).length, 7, lang);
    assert.equal((text.match(/<\/blockquote>/g) || []).length, 7, lang);
    assert.ok(parsed.plain.length <= 4096, lang);
    assert.equal((text.split("<blockquote expandable>")[0].match(/\n(?:🪪|💵|💳|📍|🔧|⏱)/gu) || []).length, 6, lang);
    assert.match(text, hints[lang]);
    assert.match(text, /<b>5 (?:days|дней|днів)<\/b>/);
    for (let number = 1; number <= 7; number++) assert.ok(text.includes(`<blockquote expandable><b>${number}.`));
    const overridden = renderBotText(lang, "conditions_info", {configuration: {bot_texts: {[lang]: {conditions_info: text}}}});
    assert.equal(overridden.valid, true);
    assert.equal(overridden.text, parsed.html);
    assert.equal((overridden.text.match(/<blockquote expandable>/g) || []).length, 7);
  }
});

test("terms preserve only allowed Telegram entities and reject broken nesting or decoded controls", () => {
  assert.deepEqual(renderTelegramTerms('<blockquote expandable><b>A &amp; B</b> <i>&#128512;</i></blockquote>'), {
    html: '<blockquote expandable><b>A &amp; B</b> <i>😀</i></blockquote>', plain: 'A & B 😀',
  });
  assert.deepEqual(renderTelegramTerms('<img src=x onerror=alert(1)> & exact'), {
    html: '&lt;img src=x onerror=alert(1)&gt; &amp; exact', plain: '<img src=x onerror=alert(1)> & exact',
  });
  for (const broken of ['<b>Unclosed', '<i><b>Wrong</i></b>', '<blockquote expandable><blockquote expandable>N</blockquote></blockquote>', '<b>&#1;</b>']) {
    assert.equal(renderTelegramTerms(broken), null);
    assert.equal(renderBotText('en', 'conditions_info', {configuration: {bot_texts: {en: {conditions_info: broken}}}}).valid, false);
  }
  const exact = '<blockquote expandable>' + '😀'.repeat(2048) + '</blockquote>';
  assert.equal(renderBotText('en', 'conditions_info', {configuration: {bot_texts: {en: {conditions_info: exact}}}}).valid, true);
  assert.equal(renderBotText('en', 'conditions_info', {configuration: {bot_texts: {en: {conditions_info: exact + 'a'}}}}).valid, false);
});

test("menu and booking terms entry points keep the draft and render native sections without the old policy prefix", async () => {
  const original = process.env.BOT_DATA_MODE;
  try {
    process.env.BOT_DATA_MODE = 'laravel';
    for (const lang of ['ru', 'en', 'ua']) for (const origin of ['main_menu', 'booking_confirmation']) {
      const booking = {selectedBikeId: 9};
      const cart = [{bike_id: 9}];
      const ctx = {from: {id: 1}, session: {lang, booking, bookingCart: cart}};
      let rendered;
      await sendConditions(ctx, lang, {origin,
        gateway: {async getConfiguration() {return {terms_version: 'published-terms'};}, async getProfile() {return {terms: {current: false}};}},
        renderer: {async renderText(_ctx, payload) {rendered = payload;}},
      });
      // From the booking the terms start with one bold «last step» line; from the menu they don't.
      assert.ok(rendered.text.endsWith(dictionaries[lang].conditions_info));
      assert.equal(rendered.text.length > dictionaries[lang].conditions_info.length, origin === 'booking_confirmation');
      assert.equal(rendered.parseMode, 'HTML');
      assert.equal(ctx.session.booking, booking);
      assert.equal(ctx.session.bookingCart, cart);
      assert.equal(ctx.session.viewedTermsVersion, 'published-terms');
      assert.match(rendered.replyMarkup.inline_keyboard[0][0].callback_data, /^conditions:accept:[a-f0-9]{24}$/);
    }
  } finally {
    if (original === undefined) delete process.env.BOT_DATA_MODE;
    else process.env.BOT_DATA_MODE = original;
  }
});
