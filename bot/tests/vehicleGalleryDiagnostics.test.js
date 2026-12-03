// Owned by pricing_photos_dec02. Rejections must be diagnosable without logging media or customer data.
const {test} = require("node:test");
const assert = require("node:assert/strict");
const {BotScreenRenderer} = require("../services/botScreenRenderer");

function fixture({rejectPhoto = () => null, rejectAlbum = () => ({error_code: 400})} = {}) {
  let nextId = 1;
  const warnings = [], photos = [], albums = [], texts = [];
  const ctx = {chat: {id: 123456789}, session: {}, api: {
    async sendMediaGroup(_, media) {
      albums.push(media.map(item => item.media));
      const error = rejectAlbum(media);
      if (error) throw error;
      return media.map(() => ({message_id: nextId++}));
    },
    async sendPhoto(_, photo) {
      photos.push(photo);
      const error = rejectPhoto(photo);
      if (error) throw error;
      return {message_id: nextId++};
    },
    async sendMessage(_, text) {texts.push(text); return {message_id: nextId++};},
  }};
  const renderer = new BotScreenRenderer({logger: {warn(message, context) {warnings.push({message, context});}}});
  return {ctx, renderer, warnings, photos, albums, texts};
}

test("logs rejected photo positions/reasons while preserving primary-first order and booking controls", async () => {
  const ordered = ["https://example.test/primary.jpg?token=secret", "https://example.test/second.jpg", "https://example.test/third.jpg"];
  const f = fixture({rejectPhoto: photo => photo === ordered[2] ? null : {
    error_code: 400, description: "Bad Request: IMAGE_PROCESS_FAILED https://example.test/private?token=secret",
    payload: {chat_id: 123456789, customer: "Customer Private Name"},
  }});
  await f.renderer.renderGallery(f.ctx, {screen: "booking_bike_summary", photos: ordered, text: "Continue booking"});
  assert.deepEqual(f.albums, [ordered]);
  assert.deepEqual(f.photos, ordered);
  assert.deepEqual(f.texts, ["Continue booking"]);
  assert.equal(f.warnings.length, 2);
  assert.deepEqual(f.warnings.map(w => w.context), [1, 2].map(photoIndex => ({
    screen: "booking_bike_summary", photoIndex, photoCount: 3, errorCode: 400, reason: "IMAGE_PROCESS_FAILED",
  })));
  const logged = JSON.stringify(f.warnings);
  for (const secret of ["https://", "token", "secret", "123456789", "Customer Private Name", "payload"]) assert.equal(logged.includes(secret), false);
  assert.equal(f.ctx.session.uiAttachmentIds.length, 1);
});

test("photo position remains global across album batches", async () => {
  const ordered = Array.from({length: 12}, (_, i) => `photo-${i + 1}`);
  const f = fixture({rejectPhoto: photo => photo === ordered[11] ? {error_code: 400, description: "Bad Request: PHOTO_INVALID_DIMENSIONS"} : null});
  await f.renderer.renderGallery(f.ctx, {screen: "vehicle", photos: ordered, text: "Book"});
  assert.deepEqual(f.albums, [ordered.slice(0, 10), ordered.slice(10)]);
  assert.deepEqual(f.photos, ordered);
  assert.deepEqual(f.warnings[0].context, {screen: "vehicle", photoIndex: 12, photoCount: 12, errorCode: 400, reason: "PHOTO_INVALID_DIMENSIONS"});
  assert.equal(f.ctx.session.uiAttachmentIds.length, 11);
});

for (const [description, expected] of [
  ["Bad Request: failed to get HTTP URL content", "HTTP_CONTENT_FETCH_FAILED"],
  ["Bad Request: wrong file identifier/HTTP URL specified", "WRONG_FILE_IDENTIFIER_OR_HTTP_URL"],
  ["Bad Request: wrong type of the web page content", "WRONG_WEBPAGE_CONTENT_TYPE"],
  ["Bad Request: file is too big", "FILE_TOO_BIG"],
  ["Bad Request: unusual failure Customer Private Name https://secret.invalid/?token=private", "UNKNOWN_BAD_REQUEST"],
]) {
  test(`single-photo rejection is sanitized and classified as ${expected}`, async () => {
    const f = fixture({rejectPhoto: () => ({error_code: 400, response: {description}})});
    await f.renderer.renderGallery(f.ctx, {screen: "vehicle", photos: ["https://media.invalid/private?token=private"], text: "Book"});
    assert.deepEqual(f.warnings[0].context, {screen: "vehicle", photoIndex: 1, photoCount: 1, errorCode: 400, reason: expected});
    assert.deepEqual(f.texts, ["Book"]);
    assert.equal(JSON.stringify(f.warnings).includes("private"), false);
    assert.equal(f.photos.length, 1);
  });
}

test("uncertain album failure keeps controls without retrying or logging request data", async () => {
  const f = fixture({rejectAlbum: () => new Error("fetch failed https://secret.invalid/botToken Customer Private Name")});
  await f.renderer.renderGallery(f.ctx, {screen: "vehicle", photos: ["first", "second"], text: "Book"});
  assert.deepEqual(f.photos, []);
  assert.deepEqual(f.texts, ["Book"]);
  assert.deepEqual(f.warnings[0].context, {screen: "vehicle", photoIndex: null, photoCount: 2, errorCode: null, reason: "UNKNOWN_GALLERY_ERROR"});
  assert.equal(JSON.stringify(f.warnings).includes("secret"), false);
});
