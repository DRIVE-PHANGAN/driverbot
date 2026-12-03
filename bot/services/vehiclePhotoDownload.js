const {readLimited} = require("./fileService");

const MAX_PHOTO_BYTES = 4_000_000;
const PHOTO_TIMEOUT_MS = 10_000;
const PHOTO_PATH = /^\/storage\/vehicles\/[1-9][0-9]*\/telegram-v1\/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\.jpg$/;

function unavailable() {
  const error = new Error("Vehicle photo download unavailable");
  error.code = "vehicle_photo_download_unavailable";
  return error;
}

async function downloadVehiclePhoto(photo, {
  apiUrl = process.env.BOT_API_URL, fetchImpl = globalThis.fetch, timeoutMs = PHOTO_TIMEOUT_MS,
} = {}) {
  let url;
  try {
    const api = new URL(apiUrl);
    url = new URL(photo);
    if (typeof photo !== "string" || photo.length > 512 || /[\x00-\x20\x7f]/.test(photo)
      || api.protocol !== "https:" || api.username || api.password || api.search || api.hash
      || ! /^\/api\/v1\/bot\/?$/.test(api.pathname)
      || url.protocol !== "https:" || url.origin !== api.origin || url.username || url.password || url.search || url.hash
      || url.href !== photo || ! PHOTO_PATH.test(url.pathname)
      || typeof fetchImpl !== "function" || !Number.isInteger(timeoutMs) || timeoutMs < 1 || timeoutMs > PHOTO_TIMEOUT_MS) {
      throw unavailable();
    }
  } catch (_) {
    throw unavailable();
  }
  const controller = new AbortController();
  let timer;
  try {
    // Keep the deadline active through body consumption, not just response headers.
    return await Promise.race([
      (async () => {
        const response = await fetchImpl(url.href, {method: "GET", redirect: "manual", credentials: "omit", signal: controller.signal,
          headers: {Accept: "image/jpeg"}});
        if (response.status !== 200 || response.redirected
          || (response.url && response.url !== url.href)
          || response.headers.get("content-type")?.split(";")[0].trim().toLowerCase() !== "image/jpeg") {
          throw unavailable();
        }
        const buffer = await readLimited(response, MAX_PHOTO_BYTES);
        if (buffer.length < 4 || buffer[0] !== 0xff || buffer[1] !== 0xd8 || buffer[2] !== 0xff) throw unavailable();
        return buffer;
      })(),
      new Promise((_, reject) => {
        timer = setTimeout(() => {controller.abort(); reject(unavailable());}, timeoutMs);
      }),
    ]);
  } catch (_) {
    // Never propagate fetch errors, URLs, response content or credentials into logs.
    throw unavailable();
  } finally {
    clearTimeout(timer);
    controller.abort();
  }
}

module.exports = {downloadVehiclePhoto};
