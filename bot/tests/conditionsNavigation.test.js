const assert = require("node:assert/strict");
const test = require("node:test");
const {t} = require("../utils/i18n");
const {
  conditionsKeyboard,
  handleConditionsActionWithDeps,
  normalizeTermsOrigin,
  sendConditions,
} = require("../handlers/conditions");

const acceptedGateway = {
  async getProfile() { return {terms: {current: true, version: "v2"}}; },
  async getConfiguration() { return {terms_version: "v2"}; },
};

async function inLaravelMode(callback) {
  const original = process.env.BOT_DATA_MODE;
  process.env.BOT_DATA_MODE = "laravel";
  try {
    return await callback();
  } finally {
    if (original === undefined) delete process.env.BOT_DATA_MODE;
    else process.env.BOT_DATA_MODE = original;
  }
}

test("conditions screen records a supported origin and has accept/back controls", async () => {
  await inLaravelMode(async () => {
    let rendered;
    const ctx = {
      from: {id: 1},
      session: {lang: "en", acceptTerms: true, acceptedTermsVersion: "v2"},
    };
    await sendConditions(ctx, "en", {
      origin: "booking_confirmation",
      gateway: acceptedGateway,
      renderer: {async renderText(_ctx, payload) { rendered = payload; }},
    });

    assert.equal(ctx.session.termsOrigin, "booking_confirmation");
    assert.deepEqual(rendered.returnContext, {termsOrigin: "booking_confirmation"});
    assert.deepEqual(
      conditionsKeyboard("en", false).inline_keyboard.flat().map((button) => button.callback_data),
      ["conditions:accept", "conditions:contract", "conditions:back"]
    );
    assert.equal(normalizeTermsOrigin("untrusted"), "main_menu");
  });
});

test("accepting terms returns to the same booking draft without clearing it", async () => {
  await inLaravelMode(async () => {
    const draft = {startDate: "2026-09-01", selectedBikeId: 12};
    const cart = [{bike_id: 12}];
    const ctx = {
      callbackQuery: {data: "conditions:accept"},
      from: {id: 1},
      session: {
        lang: "ru",
        acceptTerms: true,
        acceptedTermsVersion: "v2",
        termsOrigin: "booking_confirmation",
        booking: draft,
        bookingCart: cart,
      },
    };
    const bookDraft = require("../handlers/book_draft");
    const original = bookDraft.showBookingDraft;
    let returned = 0;
    bookDraft.showBookingDraft = async (_ctx, options) => {
      returned += 1;
      assert.equal(options.navigationMode, "back");
    };

    try {
      await handleConditionsActionWithDeps(ctx, {
        gateway: acceptedGateway,
        renderer: {async renderText() {}},
      });
    } finally {
      bookDraft.showBookingDraft = original;
    }

    assert.equal(returned, 1);
    assert.equal(ctx.session.booking, draft);
    assert.equal(ctx.session.bookingCart, cart);
    assert.equal(ctx.session.termsOrigin, null);
  });
});

test("stale terms buttons display the current version without accepting unseen terms", async () => {
  await inLaravelMode(async () => {
    const ctx = {from: {id: 1}, callbackQuery: {data: "conditions:accept"},
      session: {lang: "en", viewedTermsVersion: "v1", termsOrigin: "booking_confirmation"}};
    let accepted = 0;
    let rendered;
    await handleConditionsActionWithDeps(ctx, {
      gateway: {
        async getProfile() { return {terms: {current: false, version: "v1"}}; },
        async getConfiguration() { return {terms_version: "v2"}; },
        async acceptTerms() { accepted += 1; },
      },
      renderer: {async renderText(_ctx, payload) { rendered = payload; }},
    });
    assert.equal(accepted, 0);
    assert.equal(ctx.session.viewedTermsVersion, "v2");
    assert.equal(rendered.screen, "conditions");
  });
});

test("only the button for the displayed published terms can accept that version", async () => {
  await inLaravelMode(async () => {
    let configuration = {terms_version: "v1", bot_texts: {en: {conditions_info: "First copy"}}};
    const accepted = [];
    const gateway = {
      async getConfiguration() { return configuration; },
      async getProfile() { return {terms: {current: false, version: null}}; },
      async acceptTerms(telegramId, version) { accepted.push({telegramId, version}); },
    };
    let rendered;
    const renderer = {async renderText(_ctx, payload) { rendered = payload; }};
    const ctx = {from: {id: 1}, session: {lang: "en", termsOrigin: "booking_confirmation"}};
    const deps = {renderer, gateway};
    await sendConditions(ctx, "en", deps);
    const oldButton = rendered.replyMarkup.inline_keyboard[0][0].callback_data;
    assert.match(oldButton, /^conditions:accept:[a-f0-9]{24}$/);
    // From «Подтвердить» the terms start with one bold line saying why.
    assert.ok(rendered.text.startsWith("<b>Last step:"));
    assert.ok(rendered.text.endsWith("\n\nFirst copy"));

    configuration = {terms_version: "v2", bot_texts: {en: {conditions_info: "<Updated> & exact"}}};
    ctx.callbackQuery = {data: oldButton};
    await handleConditionsActionWithDeps(ctx, deps);
    assert.deepEqual(accepted, []);
    assert.match(rendered.text, /&lt;Updated&gt; &amp; exact$/);
    const currentButton = rendered.replyMarkup.inline_keyboard[0][0].callback_data;
    assert.notEqual(currentButton, oldButton);

    await handleConditionsActionWithDeps(ctx, deps);
    assert.deepEqual(accepted, []);
    // Accepting from the booking sends the request right away (book_confirm), not back to the draft.
    const confirmPath = require.resolve("../handlers/book_confirm");
    require(confirmPath);
    const confirm = require.cache[confirmPath].exports;
    let submitted = 0;
    require.cache[confirmPath].exports = async () => { submitted += 1; };
    try {
      ctx.callbackQuery = {data: currentButton};
      await handleConditionsActionWithDeps(ctx, deps);
      assert.deepEqual(accepted, [{telegramId: 1, version: "v2"}]);
      assert.equal(submitted, 1);
    } finally {
      require.cache[confirmPath].exports = confirm;
    }
  });
});

test("a failed configuration shows bundled conditions without a consent button", async () => {
  await inLaravelMode(async () => {
    const ctx = {from: {id: 1}, session: {lang: "en", viewedTermsVersion: "v1"}};
    let rendered;
    await sendConditions(ctx, "en", {
      gateway: {
        async getConfiguration() { throw new Error("synthetic configuration outage"); },
        async getProfile() { throw new Error("profile should not be needed"); },
      },
      renderer: {async renderText(_ctx, payload) { rendered = payload; }},
    });
    assert.equal(rendered.text, t("en", "conditions_info"));
    assert.equal(ctx.session.viewedTermsVersion, null);
    assert.deepEqual(rendered.replyMarkup.inline_keyboard.flat().map((button) => button.callback_data), [
      "conditions:contract", "conditions:back",
    ]);
  });
});

test("a publication during the accept request displays the new terms and keeps the draft", async () => {
  await inLaravelMode(async () => {
    const booking = {startDate: "2026-09-01", selectedBikeId: 12};
    const ctx = {from: {id: 1}, session: {lang: "en", termsOrigin: "booking_confirmation", booking}};
    let configuration = {terms_version: "v1", bot_texts: {en: {conditions_info: "Before"}}};
    let rendered;
    const dependencies = {
      gateway: {
        async getConfiguration() { return configuration; },
        async getProfile() { return {terms: {current: false, version: null}}; },
        async acceptTerms() {
          configuration = {terms_version: "v2", bot_texts: {en: {conditions_info: "After"}}};
          throw Object.assign(new Error("Terms changed"), {code: "TERMS_VERSION_OUTDATED"});
        },
      },
      renderer: {async renderText(_ctx, payload) { rendered = payload; }},
    };
    await sendConditions(ctx, "en", dependencies);
    const oldButton = rendered.replyMarkup.inline_keyboard[0][0].callback_data;
    ctx.callbackQuery = {data: oldButton};
    await handleConditionsActionWithDeps(ctx, dependencies);

    assert.equal(ctx.session.viewedTermsVersion, "v2");
    assert.equal(ctx.session.acceptTerms, null);
    assert.equal(ctx.session.booking, booking);
    assert.equal(ctx.session.termsOrigin, "booking_confirmation");
    assert.ok(rendered.text.endsWith("\n\nAfter"));
    assert.notEqual(rendered.replyMarkup.inline_keyboard[0][0].callback_data, oldButton);
  });
});

test("back from main-menu conditions returns to main menu", async () => {
  const ctx = {
    callbackQuery: {data: "conditions:back"},
    session: {lang: "en", termsOrigin: "main_menu"},
  };
  const mainMenu = require("../handlers/main_menu");
  const original = mainMenu.showMainMenu;
  let returned = 0;
  mainMenu.showMainMenu = async () => { returned += 1; };
  try {
    await handleConditionsActionWithDeps(ctx, {
      renderer: {async renderText() {}},
    });
  } finally {
    mainMenu.showMainMenu = original;
  }
  assert.equal(returned, 1);
  assert.equal(ctx.session.termsOrigin, null);
});
