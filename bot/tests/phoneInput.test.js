const assert = require("node:assert/strict");
const test = require("node:test");
const {isValidPhone, normalizePhone} = require("../utils/validators");
const gateway = require("../services/laravelGateway");
const {botScreenRenderer} = require("../services/botScreenRenderer");
const messageHandler = require("../handlers/message_handler");
const userService = require("../services/userService");

test("phone presentation characters normalize without inferring a country or swallowing junk", () => {
  for (const value of ["+66 97 181 99 46", "+66 (97) 181-99-46", " +66\u00a097\u202f181\u00a099\u00a046 ", "+66971819946"]) {
    assert.equal(normalizePhone(value), "+66971819946");
    assert.equal(isValidPhone(value), true);
  }
  for (const value of ["0971819946", "66971819946", "+66-call-971819946", "+66971819946 ext 1", "+66/971819946", "++66971819946", "+66971819946📞", "+123456789", "+1234567890123456", "", null]) {
    assert.equal(isValidPhone(value), false, String(value));
  }
  assert.equal(normalizePhone("66 (97) 181-99-46", {contact: true}), "+66971819946");
  assert.equal(isValidPhone("+1234567890"), true);
  assert.equal(isValidPhone("+123456789012345"), true);
});

test("registration, book, add_tel and profile messages save the normalized phone through the real shared handler", async () => {
  const originalMode = process.env.BOT_DATA_MODE;
  const original = {getProfile: gateway.getProfile, updateProfile: gateway.updateProfile,
    syncTelegramUser: gateway.syncTelegramUser, getConfiguration: gateway.getConfiguration,
    renderText: botScreenRenderer.renderText};
  let profile;
  const saved = [];
  const screens = [];
  try {
    process.env.BOT_DATA_MODE = "laravel";
    gateway.getProfile = gateway.syncTelegramUser = async () => profile;
    gateway.getConfiguration = async () => ({});
    gateway.updateProfile = async (_id, changes) => {
      saved.push(changes.phone);
      profile.phone = changes.phone;
    };
    botScreenRenderer.renderText = async (_ctx, payload) => screens.push(payload);
    for (const entry of ["start", "book", "add_tel", "profile", "contact"]) {
      profile = {id: 1, telegram_id: 1, name: "Alex", lang: "en", phone: null};
      const ctx = {from: {id: 1, first_name: "Alex"}, session: {lang: "en"},
        api: {async setMyCommands() {}, async deleteMyCommands() {}},
        replies: [], async reply(text) { this.replies.push(text); }};
      if (["profile", "contact"].includes(entry)) {
        ctx.session.step = "waiting_for_phone";
        ctx.session.returnToProfile = true;
      } else {
        await require("../commands/" + entry)(ctx);
      }
      assert.equal(ctx.session.step, "waiting_for_phone", entry);
      ctx.message = entry === "contact"
        ? {contact: {phone_number: "66 (97) 181-99-46"}}
        : {text: "+66\u00a097 181-99-46"};
      await messageHandler(ctx);
      assert.equal(saved.at(-1), "+66971819946", entry);
      assert.equal(profile.phone, "+66971819946", entry);
      assert.ok(ctx.replies.includes("Phone saved successfully."), entry);
      assert.equal(screens.at(-1).screen, ["profile", "contact"].includes(entry) ? "account" : "main_menu");
    }
    const before = saved.length;
    const ctx = {from: {id: 1}, session: {lang: "en", step: "waiting_for_phone"},
      replies: [], async reply(text) {this.replies.push(text);}};
    for (const message of [{text: "+66 rubbish 971819946"}, {text: "0971819946"}, {contact: {phone_number: "rubbish"}}]) {
      ctx.message = message;
      await messageHandler(ctx);
      assert.equal(ctx.session.step, "waiting_for_phone");
    }
    assert.equal(saved.length, before);
    assert.equal(await userService.updateUserPhone(1, "+66 (97) 181-99-46"), true);
    assert.equal(saved.at(-1), "+66971819946");
    assert.equal(await userService.updateUserPhone(1, "call +66971819946"), false);
    assert.equal(saved.length, before + 1);
  } finally {
    Object.assign(gateway, {getProfile: original.getProfile, updateProfile: original.updateProfile,
      syncTelegramUser: original.syncTelegramUser, getConfiguration: original.getConfiguration});
    botScreenRenderer.renderText = original.renderText;
    if (originalMode === undefined) delete process.env.BOT_DATA_MODE;
    else process.env.BOT_DATA_MODE = originalMode;
  }
});
