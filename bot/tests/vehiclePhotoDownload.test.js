const test = require("node:test");
const assert = require("node:assert/strict");
const {downloadVehiclePhoto} = require("../services/vehiclePhotoDownload");

const apiUrl = "https://admin.drive.test/api/v1/bot";
const photo = "https://admin.drive.test/storage/vehicles/22/telegram-v1/ba672124-389a-4c49-b00c-a2cfedf3bdfb.jpg";
const jpeg = Buffer.from([0xff, 0xd8, 0xff, 0xe0, 1, 2, 3, 0xff, 0xd9]);

test("downloads exact JPEG bytes without credentials and enforces manual redirects", async () => {
  let captured;
  const buffer = await downloadVehiclePhoto(photo, {apiUrl, fetchImpl: async (url, options) => {
    captured = {url, options};
    return new Response(jpeg, {headers: {"content-type": "image/jpeg", "content-length": String(jpeg.length)}});
  }});
  assert.deepEqual(buffer, jpeg);
  assert.equal(captured.url, photo);
  assert.equal(captured.options.method, "GET");
  assert.equal(captured.options.redirect, "manual");
  assert.equal(captured.options.credentials, "omit");
  assert.deepEqual(captured.options.headers, {Accept: "image/jpeg"});
  assert.equal(captured.options.signal.aborted, true);
});

test("untrusted origins, credentials, query, fragments and non-vehicle paths fail before network", async () => {
  let calls = 0;
  for (const invalid of [photo.replace("admin.drive.test", "127.0.0.1"), photo.replace("admin.drive.test", "admin.drive.test.evil.invalid"),
    photo.replace("https:", "http:"), photo.replace("https://", "https://user:secret@"), photo + "?token=secret", photo + "#fragment",
    photo.replace("/storage/vehicles/22/telegram-v1/", "/api/v1/bot/documents/"), photo.replace("/storage/vehicles/22/", "/storage/private/"),
    photo.replace("telegram-v1", "../../private"), photo.replace(".jpg", "%2ejpg"), "file:///etc/passwd", "data:image/jpeg;base64,abc", photo + "\n"]) {
    await assert.rejects(downloadVehiclePhoto(invalid, {apiUrl, fetchImpl: async () => {calls++;}}), error => {
      assert.equal(error.code, "vehicle_photo_download_unavailable");
      assert.equal(error.message.includes("secret"), false);
      return true;
    });
  }
  for (const invalidApi of ["http://admin.drive.test/api/v1/bot", "https://user:secret@admin.drive.test/api/v1/bot",
    apiUrl + "?token=secret", "https://admin.drive.test/other", null]) {
    await assert.rejects(downloadVehiclePhoto(photo, {apiUrl: invalidApi, fetchImpl: async () => {calls++;}}));
  }
  assert.equal(calls, 0);
});

test("redirect and mismatched final origin are rejected without another fetch", async () => {
  for (const response of [new Response(null, {status: 302, headers: {location: "http://127.0.0.1/private"}}),
    {status: 200, redirected: true}, {status: 200, url: "https://other.invalid/private"}]) {
    let calls = 0;
    await assert.rejects(downloadVehiclePhoto(photo, {apiUrl, fetchImpl: async () => {calls++; return response;}}));
    assert.equal(calls, 1);
  }
});

test("wrong MIME, HTML, empty body and unsuccessful HTTP responses are rejected", async () => {
  for (const response of [new Response(jpeg, {headers: {"content-type": "text/html"}}),
    new Response("<html>private-token</html>", {headers: {"content-type": "image/jpeg"}}),
    new Response(null, {headers: {"content-type": "image/jpeg"}}), new Response(jpeg, {status: 403})]) {
    await assert.rejects(downloadVehiclePhoto(photo, {apiUrl, fetchImpl: async () => response}), error => {
      assert.equal(error.message, "Vehicle photo download unavailable");
      return true;
    });
  }
});

test("declared oversize is rejected before reading the body", async () => {
  let read = false;
  await assert.rejects(downloadVehiclePhoto(photo, {apiUrl, fetchImpl: async () => ({status: 200,
    headers: new Headers({"content-type": "image/jpeg", "content-length": "4000001"}),
    body: {getReader() {read = true; throw new Error("must not read");}},
  })}));
  assert.equal(read, false);
});

test("chunked body overflow is capped and cancelled despite a missing content length", async () => {
  let cancelled = false;
  const body = new ReadableStream({start(controller) {
    controller.enqueue(jpeg);
    controller.enqueue(new Uint8Array(4_000_000));
  }, cancel() {cancelled = true;}});
  await assert.rejects(downloadVehiclePhoto(photo, {apiUrl, fetchImpl: async () => new Response(body, {headers: {"content-type": "image/jpeg"}})}));
  assert.equal(cancelled, true);
});

test("deadline covers waiting for headers and a stalled response body", async () => {
  let signal;
  await assert.rejects(downloadVehiclePhoto(photo, {apiUrl, timeoutMs: 20, fetchImpl: async (_, options) => {
    signal = options.signal; return new Promise(() => {});
  }}));
  assert.equal(signal.aborted, true);
  let controller;
  const body = new ReadableStream({start(value) {controller = value; value.enqueue(jpeg);}});
  try {
    await assert.rejects(downloadVehiclePhoto(photo, {apiUrl, timeoutMs: 20,
      fetchImpl: async () => new Response(body, {headers: {"content-type": "image/jpeg"}})}));
  } finally {controller.close();}
});

test("download errors do not expose URLs or provider/request details", async () => {
  await assert.rejects(downloadVehiclePhoto(photo, {apiUrl, fetchImpl: async () => {
    throw new Error("https://secret.invalid/?token=private Customer Name");
  }}), error => {
    assert.equal(error.message, "Vehicle photo download unavailable");
    assert.equal(error.cause, undefined);
    return true;
  });
});
