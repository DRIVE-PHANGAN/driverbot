const test = require("node:test");
const assert = require("node:assert/strict");
const {InputFile} = require("grammy");
const {BotScreenRenderer} = require("../services/botScreenRenderer");

const first = "https://admin.drive.test/storage/vehicles/22/telegram-v1/ba672124-389a-4c49-b00c-a2cfedf3bdfb.jpg";
const second = first.replace("ba672124-389a-4c49-b00c-a2cfedf3bdfb", "74ece43a-8ee5-4738-b672-299300028cf6");
const third = first.replace("ba672124-389a-4c49-b00c-a2cfedf3bdfb", "f55cd7e0-4de1-4213-b59e-64113fc8d6c5");
const urlError = () => ({error_code: 400, description: "Bad Request: failed to get HTTP URL content https://secret.invalid/?token=private"});

function fixture({photo, downloader, album = async () => {throw {error_code: 400, description: "WEBPAGE_CURL_FAILED"};}}) {
  let id = 1;
  const calls = {albums: [], photos: [], downloads: [], texts: [], warnings: []};
  const ctx = {chat: {id: 7}, session: {}, api: {
    async sendMediaGroup(_, media) {calls.albums.push(media.map(item => item.media)); return album(media);},
    async sendPhoto(_, item) {calls.photos.push(item); await photo(item); return {message_id: id++};},
    async sendMessage(_, text) {calls.texts.push(text); return {message_id: id++};},
  }};
  const renderer = new BotScreenRenderer({logger: {warn(message, context) {calls.warnings.push({message, context});}},
    photoDownloader: async url => {calls.downloads.push(url); return downloader(url);}});
  return {ctx, renderer, calls};
}

test("URL-rejected album photos upload identical bytes and preserve primary-first order", async () => {
  const bytes = new Map([[first, Buffer.from("first exact bytes")], [second, Buffer.from("second exact bytes")]]);
  const uploaded = [];
  const f = fixture({downloader: async url => bytes.get(url), photo: async item => {
    if (item === first || item === second) throw urlError();
    if (item instanceof InputFile) uploaded.push(Buffer.from(await item.toRaw()));
  }});
  await f.renderer.renderGallery(f.ctx, {screen: "vehicle", photos: [first, second, third], text: "Continue booking"});
  assert.deepEqual(f.calls.albums, [[first, second, third]]);
  assert.deepEqual(f.calls.downloads, [first, second]);
  assert.deepEqual(uploaded, [bytes.get(first), bytes.get(second)]);
  assert.deepEqual(f.calls.photos.filter(item => typeof item === "string"), [first, second, third]);
  assert.equal(f.calls.photos[1] instanceof InputFile, true);
  assert.equal(f.calls.photos[3] instanceof InputFile, true);
  assert.equal(f.ctx.session.uiAttachmentIds.length, 3);
  assert.deepEqual(f.calls.texts, ["Continue booking"]);
  assert.deepEqual(f.calls.warnings.map(item => item.context.reason), ["HTTP_CONTENT_FETCH_FAILED", "HTTP_CONTENT_FETCH_FAILED"]);
  assert.equal(JSON.stringify(f.calls.warnings).includes("secret"), false);
});

test("a single gallery photo also falls back once to buffer upload", async () => {
  const bytes = Buffer.from("unchanged single-photo bytes");
  let uploaded;
  const f = fixture({downloader: async () => bytes, photo: async item => {
    if (typeof item === "string") throw urlError();
    uploaded = Buffer.from(await item.toRaw());
  }});
  await f.renderer.renderGallery(f.ctx, {screen: "vehicle", photos: [first], text: "Book"});
  assert.deepEqual(uploaded, bytes);
  assert.equal(f.calls.albums.length, 0);
  assert.equal(f.calls.photos.length, 2);
  assert.deepEqual(f.calls.downloads, [first]);
  assert.equal(f.ctx.session.uiAttachmentIds.length, 1);
});

for (const error of [{error_code: 400, description: "PHOTO_INVALID_DIMENSIONS"},
  {error_code: 500, description: "failed to get HTTP URL content"}, new Error("network timeout https://secret.invalid/token")]) {
  test(`does not download or retry a non-fetch-400 or uncertain photo failure ${error.error_code || "network"}`, async () => {
    const f = fixture({downloader: async () => assert.fail("must not download"), photo: async () => {throw error;}});
    await f.renderer.renderGallery(f.ctx, {screen: "vehicle", photos: [first], text: "Book"});
    assert.equal(f.calls.photos.length, 1);
    assert.deepEqual(f.calls.downloads, []);
    assert.deepEqual(f.calls.texts, ["Book"]);
    assert.equal(JSON.stringify(f.calls.warnings).includes("secret"), false);
  });
}

test("download failure skips only that photo, retains controls, and logs no request data", async () => {
  const f = fixture({downloader: async () => {throw new Error("https://secret.invalid/?token=private Customer Name");},
    photo: async item => {if (item === first) throw urlError();}});
  await f.renderer.renderGallery(f.ctx, {screen: "vehicle", photos: [first, second], text: "Book"});
  assert.deepEqual(f.calls.photos, [first, second]);
  assert.deepEqual(f.calls.downloads, [first]);
  assert.equal(f.ctx.session.uiAttachmentIds.length, 1);
  assert.deepEqual(f.calls.texts, ["Book"]);
  assert.deepEqual(f.calls.warnings.at(-1).context, {screen: "vehicle", photoIndex: 1, photoCount: 2, reason: "VEHICLE_PHOTO_DOWNLOAD_FAILED"});
  for (const secret of ["secret", "private", "Customer", "https://"]) assert.equal(JSON.stringify(f.calls.warnings).includes(secret), false);
});

test("uncertain upload stops without retrying its buffer or the remaining gallery", async () => {
  const f = fixture({downloader: async () => Buffer.from("original bytes"), photo: async item => {
    if (typeof item === "string") throw urlError();
    throw new Error("network timeout with secret payload");
  }});
  await f.renderer.renderGallery(f.ctx, {screen: "vehicle", photos: [first, second], text: "Book"});
  assert.equal(f.calls.photos.length, 2);
  assert.deepEqual(f.calls.downloads, [first]);
  assert.deepEqual(f.calls.texts, ["Book"]);
  assert.equal(JSON.stringify(f.calls.warnings).includes("secret"), false);
});

test("a rejected upload is attempted only once and keeps the single-photo booking screen", async () => {
  const f = fixture({downloader: async () => Buffer.from("original bytes"), photo: async item => {
    if (typeof item === "string") throw urlError();
    throw {error_code: 400, description: "PHOTO_INVALID_DIMENSIONS"};
  }});
  await f.renderer.renderGallery(f.ctx, {screen: "vehicle", photos: [first], text: "Book"});
  assert.equal(f.calls.photos.length, 2);
  assert.deepEqual(f.calls.downloads, [first]);
  assert.deepEqual(f.calls.texts, ["Book"]);
});
