const assert = require("node:assert/strict");
const test = require("node:test");
const fs = require("node:fs");
const {Composer} = require("grammy");
const {createCustomerWebLogin, startChallenge} = require("../middlewares/customerWebLogin");
const {BotApiClient} = require("../services/botApiClient");
const {t} = require("../utils/i18n");

const NONCE = "a".repeat(43);
const KEY = "test_login_key12";
const ORIGIN = "https://drivephangan.com";
const NOW = 1795730000000;
const CODE = "ABC123";

function oldState() {
  return {lang: "en", step: "waiting_for_delivery_address", scenario: "booking", booking: {selectedBikeId: 7, startDate: "2026-12-01", notes: "saved"},
    navigation: {screen: "booking_options", stack: ["draft", "options"]}, uiMessageId: 44, uiAttachmentIds: [40, 41],
    optionsScope: "process", commentReturn: "book:draft", passwordState: {pending: true, opaque: "unchanged"},
    terms: {accepted: false}, phoneVerified: false, backendCustomerSyncedAt: 123};
}

function context({session = oldState(), actor = 12345, chatType = "private", language = "en", text = "/start web_" + NONCE} = {}) {
  const replies = [], edits = [], answers = [];
  const ctx = {
    from: {id: actor, first_name: "Not forwarded", username: "not_forwarded", language_code: language},
    chat: {id: chatType === "private" ? actor : -100500, type: chatType},
    message: {text}, session,
    async reply(text, options) { replies.push({text, options}); return {message_id: 101}; },
    async editMessageText(text, options) { edits.push({text, options}); return {message_id: 101}; },
    async answerCallbackQuery(options) { answers.push(options); },
  };
  return {ctx, replies, edits, answers};
}

function harness({locale = "en", inspectData = {}, inspectError, confirmData = {}, confirmError, now = () => NOW} = {}) {
  const calls = [];
  const middleware = createCustomerWebLogin({now, randomKey: () => KEY, clientFactory: () => ({
    async post(path, options) {
      calls.push({path, options});
      if (path.endsWith("/inspect")) {
        if (inspectError) throw inspectError;
        return {data: {confirmation_code: CODE, locale, origin: ORIGIN, expires_in: 300, ...inspectData}};
      }
      if (confirmError) throw confirmError;
      return {data: {confirmed: true, origin: ORIGIN, ...confirmData}};
    },
  })});
  return {middleware, calls};
}

function callback(ctx, action = "confirm", key = KEY, messageId = 101) {
  delete ctx.message;
  ctx.callbackQuery = {data: `webauth:${action}:${key}`, message: {message_id: messageId, chat: ctx.chat}};
}

function withoutAuth(session) { const value = {...session}; delete value.webAuth; return JSON.stringify(value); }

test("recognizes the exact web deep-link payload before ordinary start, including addressed commands", () => {
  assert.equal(startChallenge({message: {text: "/start web_" + NONCE}}), NONCE);
  assert.equal(startChallenge({message: {text: "/start@DrivePhanganBot web_" + NONCE}}), NONCE);
  assert.equal(startChallenge({message: {text: "/start campaign"}}), null);
  assert.equal(startChallenge({message: {text: "/start bind_ABCDEFGH"}}), null);
  assert.equal(startChallenge({message: {text: "/help web_" + NONCE}}), null);
  assert.equal(startChallenge({message: {text: "/start web_"}}), "");
});

test("inspect alone never authenticates, stores only a separate auth state and preserves the complete draft byte-for-byte", async () => {
  const {ctx, replies} = context();
  const before = JSON.stringify(ctx.session);
  const {middleware, calls} = harness();
  let normalStart = 0;
  await middleware(ctx, () => { normalStart++; });
  assert.equal(normalStart, 0);
  assert.deepEqual(calls, [{path: "/customer-auth/inspect", options: {body: {challenge: NONCE, telegram_id: "12345"}}}]);
  assert.equal(withoutAuth(ctx.session), before);
  assert.deepEqual(ctx.session.webAuth, {key: KEY, challenge: NONCE, telegramId: "12345", confirmationCode: CODE,
    locale: "en", origin: ORIGIN, expiresAt: NOW + 300000, messageId: 101});
  const buttons = replies[0].options.reply_markup.inline_keyboard.flat();
  assert.equal(buttons.length, 2);
  for (const button of buttons) {
    assert.ok(Buffer.byteLength(button.callback_data, "utf8") <= 64);
    assert.ok(!button.callback_data.includes(NONCE)); assert.ok(!button.callback_data.includes(CODE));
  }
  assert.equal(replies[0].text, t("en", "web_login_prompt", {code: CODE, origin: ORIGIN}));
});

test("new users and existing users reach login before customer sync, resets and normal registration", async () => {
  for (const session of [{}, oldState()]) {
    const {ctx} = context({session});
    const original = JSON.stringify(session);
    const {middleware, calls} = harness();
    let synced = 0, registered = 0;
    const composer = new Composer();
    composer.use(middleware);
    composer.use(async (ctx, next) => { synced++; await next(); });
    composer.use(require("../middlewares/resetFlow"));
    composer.use(async () => { registered++; });
    await composer.middleware()(ctx, async () => {});
    assert.equal(synced, 0); assert.equal(registered, 0); assert.equal(calls.length, 1);
    assert.equal(withoutAuth(ctx.session), original);
  }
  const source = fs.readFileSync(require.resolve("../bot"), "utf8");
  const session = source.indexOf('bot.use(require("./middlewares/redisSessionStorage"))');
  const auth = source.indexOf('bot.use(require("./middlewares/customerWebLogin"))');
  const sync = source.indexOf('bot.use(require("./middlewares/backendContext"))');
  const reset = source.indexOf("bot.use(resetFlow)");
  assert.ok(session < auth && auth < sync && sync < reset);
});

test("confirm uses the same trusted private actor, challenge and server-session code, with a safe return URL", async () => {
  const {ctx, edits} = context();
  const original = JSON.stringify(ctx.session);
  const {middleware, calls} = harness();
  await middleware(ctx, () => assert.fail("ordinary flow"));
  callback(ctx);
  await middleware(ctx, () => assert.fail("ordinary flow"));
  assert.deepEqual(calls[1], {path: "/customer-auth/confirm", options: {body: {challenge: NONCE, telegram_id: "12345", confirmation_code: CODE}}});
  assert.equal(JSON.stringify(ctx.session), original);
  assert.equal(edits[0].text, t("en", "web_login_confirmed"));
  assert.equal(edits[0].options.reply_markup.inline_keyboard[0][0].url, ORIGIN + "/en/account");
  assert.ok(!JSON.stringify(edits).includes(NONCE));
  assert.equal(ctx.session.terms.accepted, false); assert.equal(ctx.session.phoneVerified, false);
  await middleware(ctx, () => assert.fail("replay ordinary flow"));
  assert.equal(calls.length, 2, "local replay must not call confirm again");
});

test("cancel clears only webAuth and never calls confirmation", async () => {
  const {ctx, edits} = context();
  const original = JSON.stringify(ctx.session);
  const {middleware, calls} = harness();
  await middleware(ctx, () => {}); callback(ctx, "cancel"); await middleware(ctx, () => {});
  assert.equal(JSON.stringify(ctx.session), original); assert.equal(calls.length, 1);
  assert.equal(edits[0].text, t("en", "web_login_cancelled"));
  assert.deepEqual(edits[0].options.reply_markup, {inline_keyboard: []});
});

test("group, supergroup, missing actor and mismatched private chat never inspect or confirm", async () => {
  for (const chatType of ["group", "supergroup", "channel"]) {
    const {ctx} = context({chatType});
    const original = JSON.stringify(ctx.session);
    const {middleware, calls} = harness();
    await middleware(ctx, () => assert.fail("ordinary start"));
    callback(ctx); await middleware(ctx, () => assert.fail("ordinary callback"));
    assert.equal(calls.length, 0); assert.equal(JSON.stringify(ctx.session), original);
  }
  for (const actor of [undefined, -1, 0, "12345", Number.MAX_SAFE_INTEGER + 1]) {
    const {ctx} = context(); ctx.from.id = actor;
    const {middleware, calls} = harness(); await middleware(ctx, () => {}); assert.equal(calls.length, 0);
  }
  const {ctx} = context(); ctx.chat.id = 777;
  const {middleware, calls} = harness(); await middleware(ctx, () => {}); assert.equal(calls.length, 0);
});

test("different actor, message, key and lost session fail closed without clearing another valid pending request", async () => {
  for (const fault of ["actor", "message", "key", "lost", "malformed"]) {
    const {ctx, answers} = context();
    const {middleware, calls} = harness(); await middleware(ctx, () => {}); callback(ctx);
    if (fault === "actor") { ctx.from.id = 777; ctx.chat.id = 777; }
    if (fault === "message") ctx.callbackQuery.message.message_id = 999;
    if (fault === "key") ctx.callbackQuery.data = "webauth:confirm:" + "Z".repeat(16);
    if (fault === "lost") delete ctx.session.webAuth;
    if (fault === "malformed") ctx.callbackQuery.data += ":code:AAAAAA";
    const original = JSON.stringify(ctx.session);
    await middleware(ctx, () => assert.fail("callback must be intercepted"));
    assert.equal(calls.length, 1); assert.equal(JSON.stringify(ctx.session), original);
    assert.equal(answers.at(-1).text, t("en", "web_login_invalid"));
  }
});

test("expiry fails locally and a fresh start replaces only the old auth state", async () => {
  let clock = NOW;
  const {ctx} = context(); const original = JSON.stringify(ctx.session);
  const {middleware, calls} = harness({now: () => clock});
  await middleware(ctx, () => {}); callback(ctx); clock += 300000;
  await middleware(ctx, () => {}); assert.equal(calls.length, 1); assert.equal(JSON.stringify(ctx.session), original);
  delete ctx.callbackQuery; ctx.message = {text: "/start web_" + "b".repeat(43)};
  await middleware(ctx, () => {});
  assert.equal(calls.length, 2); assert.equal(ctx.session.webAuth.challenge, "b".repeat(43));
  assert.equal(withoutAuth(ctx.session), original);
});

test("fresh links rotate callbacks and old prompts cannot confirm the latest request", async () => {
  let counter = 0;
  const {ctx} = context();
  const calls = [];
  const middleware = createCustomerWebLogin({now: () => NOW, randomKey: () => (++counter).toString().padStart(16, "0"), clientFactory: () => ({
    async post(path) { calls.push(path); return {data: {confirmation_code: CODE, locale: "en", origin: ORIGIN, expires_in: 300}}; },
  })});
  await middleware(ctx, () => {}); const oldKey = ctx.session.webAuth.key;
  ctx.message.text = "/start web_" + "b".repeat(43); await middleware(ctx, () => {});
  callback(ctx, "confirm", oldKey); await middleware(ctx, () => {});
  assert.deepEqual(calls, ["/customer-auth/inspect", "/customer-auth/inspect"]);
  assert.equal(ctx.session.webAuth.challenge, "b".repeat(43));
});

test("malformed deep links are intercepted without normal registration or backend calls", async () => {
  for (const nonce of ["", "a".repeat(42), "a".repeat(44), NONCE + " extra", "!".repeat(43), "https://evil.invalid/"]) {
    const {ctx} = context({text: "/start web_" + nonce});
    const {middleware, calls} = harness(); await middleware(ctx, () => assert.fail("normal start")); assert.equal(calls.length, 0);
  }
});

test("inspect validates exact code, locale, TTL and canonical allowlisted origins", async () => {
  for (const inspectData of [{confirmation_code: "ABCG12"}, {confirmation_code: 123456}, {confirmation_code: "abc123"}, {locale: "ua"},
    {expires_in: 301}, {expires_in: 0}, {expires_in: "300"}, {origin: "https://evil.invalid"}, {origin: ORIGIN + "/"},
    {origin: ORIGIN + "@evil.invalid"}, {origin: ORIGIN + ":443"}, {origin: ORIGIN + "?redirect=https://evil.invalid"}]) {
    const {ctx, replies} = context(); const original = JSON.stringify(ctx.session);
    const {middleware, calls} = harness({inspectData}); await middleware(ctx, () => {});
    assert.equal(calls.length, 1); assert.equal(JSON.stringify(ctx.session), original);
    assert.equal(replies[0].text, t("en", "web_login_unavailable"));
  }
});

test("backend errors are localized without secrets and consume only auth state", async () => {
  for (const status of [400, 403, 409, 410, 422, 429, 500, 503, 0]) for (const stage of ["inspect", "confirm"]) {
    const key = status === 429 ? "web_login_rate_limited" : [400, 403, 409, 410, 422].includes(status) ? "web_login_invalid" : "web_login_unavailable";
    const error = {status, code: "customer_auth_failed", message: "SECRET " + NONCE};
    const {ctx, replies, edits} = context(); const original = JSON.stringify(ctx.session);
    const {middleware} = harness(stage === "inspect" ? {inspectError: error} : {confirmError: error});
    await middleware(ctx, () => {});
    if (stage === "confirm") { callback(ctx); await middleware(ctx, () => {}); }
    assert.equal((stage === "inspect" ? replies : edits).at(-1).text, t("en", key));
    assert.equal(JSON.stringify(ctx.session), original);
    assert.ok(!JSON.stringify({replies, edits}).includes("SECRET"));
  }
});

test("confirmation must return confirmed true and the inspected origin; redirects and unconfirmed replies fail closed", async () => {
  for (const confirmData of [{confirmed: false}, {confirmed: "true"}, {origin: "https://evil.invalid"}]) {
    const {ctx, edits} = context(); const {middleware} = harness({confirmData});
    await middleware(ctx, () => {}); callback(ctx); await middleware(ctx, () => {});
    assert.equal(edits.at(-1).text, t("en", "web_login_unavailable"));
    assert.deepEqual(edits.at(-1).options.reply_markup, {inline_keyboard: []});
  }
});

test("RU/EN/UK website locales use matching prompts and return paths without changing the user's bot language", async () => {
  for (const locale of ["ru", "en", "uk"]) {
    const lang = locale === "uk" ? "ua" : locale;
    const {ctx, replies, edits} = context(); const {middleware} = harness({locale});
    await middleware(ctx, () => {});
    assert.equal(replies[0].text, t(lang, "web_login_prompt", {code: CODE, origin: ORIGIN}));
    callback(ctx); await middleware(ctx, () => {});
    assert.equal(edits[0].text, t(lang, "web_login_confirmed"));
    assert.equal(edits[0].options.reply_markup.inline_keyboard[0][0].url, `${ORIGIN}/${locale}/account`);
    assert.equal(ctx.session.lang, "en");
  }
  const {ctx, replies} = context({session: {}, language: "uk-UA", text: "/start web_bad"});
  const {middleware} = harness(); await middleware(ctx, () => {});
  assert.equal(replies[0].text, t("ua", "web_login_invalid"));
});

test("safe preview origin is allowed but return URL never uses backend redirect/query fields", async () => {
  const preview = "https://drive-preview.2-26-60-62.sslip.io";
  const {ctx, edits} = context();
  const {middleware} = harness({inspectData: {origin: preview, redirect: "https://evil.invalid/?token=secret"}, confirmData: {origin: preview, redirect: "https://evil.invalid"}});
  await middleware(ctx, () => {}); callback(ctx); await middleware(ctx, () => {});
  assert.equal(edits[0].options.reply_markup.inline_keyboard[0][0].url, preview + "/en/account");
});

test("ordinary starts, booking callbacks and messages pass through without touching pending auth or drafts", async () => {
  for (const kind of ["start", "booking", "message"]) {
    const {ctx} = context({text: kind === "start" ? "/start" : "My address"});
    ctx.session.webAuth = {opaque: "pending"};
    if (kind === "booking") { delete ctx.message; ctx.callbackQuery = {data: "book:options"}; }
    const original = JSON.stringify(ctx.session); const {middleware, calls} = harness(); let next = 0;
    await middleware(ctx, async () => { next++; });
    assert.equal(next, 1); assert.equal(calls.length, 0); assert.equal(JSON.stringify(ctx.session), original);
  }
});

test("the existing bearer transport sends exact bodies without retries, user attributes or browser credentials", async () => {
  const requests = [];
  const client = new BotApiClient({baseUrl: "https://backend.test/api/v1/bot", token: "synthetic-service-token", maxAttempts: 3,
    fetchImpl: async (url, options) => {
      requests.push({url: String(url), options});
      return new Response(JSON.stringify({data: String(url).endsWith("/inspect") ? {confirmation_code: CODE, locale: "en", origin: ORIGIN, expires_in: 300} : {confirmed: true, origin: ORIGIN}}));
    }});
  const middleware = createCustomerWebLogin({clientFactory: () => client, now: () => NOW, randomKey: () => KEY});
  const {ctx} = context(); await middleware(ctx, () => {}); callback(ctx); await middleware(ctx, () => {});
  assert.equal(requests.length, 2);
  assert.equal(requests[0].url, "https://backend.test/api/v1/bot/customer-auth/inspect");
  assert.equal(requests[1].url, "https://backend.test/api/v1/bot/customer-auth/confirm");
  for (const request of requests) {
    assert.equal(request.options.headers.Authorization, "Bearer synthetic-service-token");
    assert.equal(request.options.headers["Idempotency-Key"], undefined);
    assert.equal(request.options.method, "POST");
  }
  assert.deepEqual(JSON.parse(requests[0].options.body), {challenge: NONCE, telegram_id: "12345"});
  assert.deepEqual(JSON.parse(requests[1].options.body), {challenge: NONCE, telegram_id: "12345", confirmation_code: CODE});
});

test("a failed Telegram reply after backend confirmation neither rolls it back nor retries the auth request", async () => {
  let confirmed = false;
  const {ctx} = context(); const original = JSON.stringify(ctx.session);
  const {middleware, calls} = harness();
  await middleware(ctx, () => {}); callback(ctx);
  const client = {async post(path) { assert.equal(path, "/customer-auth/confirm"); confirmed = true; return {data: {confirmed: true, origin: ORIGIN}}; }};
  const confirm = createCustomerWebLogin({clientFactory: () => client, now: () => NOW});
  ctx.editMessageText = async () => { throw new Error("Telegram error including " + CODE); };
  ctx.reply = async () => { throw new Error("Telegram payload including " + NONCE); };
  await assert.rejects(confirm(ctx, () => {}), error => error.message === "Could not deliver website login response" && !JSON.stringify(error).includes(NONCE));
  assert.equal(confirmed, true, "the independent backend/browser confirmation remains committed");
  assert.equal(JSON.stringify(ctx.session), original);
  await confirm(ctx, () => {});
  assert.equal(calls.length, 1, "inspect only; no second confirm after lost local state");
});

test("prompt delivery errors are sanitized before reaching the global bot logger", async () => {
  const {ctx} = context(); const {middleware} = harness();
  ctx.reply = async () => { const error = new Error("Prompt " + CODE); error.payload = {text: CODE, body: NONCE}; throw error; };
  await assert.rejects(middleware(ctx, () => {}), error => {
    assert.equal(error.message, "Could not deliver website login prompt");
    assert.equal(error.payload, undefined); assert.equal(error.cause, undefined);
    assert.ok(!JSON.stringify(error).includes(CODE)); assert.ok(!error.stack.includes(NONCE));
    return true;
  });
  assert.equal(ctx.session.webAuth, undefined);
});
