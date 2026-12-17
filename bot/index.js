const bot = require("./bot");
const {isLaravelMode} = require("./config/runtime");
const {closeRedisSession} = require("./middlewares/redisSessionStorage");

let shuttingDown = false;

function describe(error) {
  const code = error?.error?.code ?? error?.code;
  return [error?.name, code].filter(Boolean).join(" ") || "unknown error";
}

async function shutdown(signal, exitCode = 0) {
  if (shuttingDown) return;
  shuttingDown = true;

  console.log(`Stopping Telegram bot (${signal})...`);

  // A requested stop must end with exit code 0 even when Telegram or Redis drops the
  // connection while we close it: the release script requires the unit to end
  // "inactive", and an exit code of 1 turns a routine stop into a failed release.
  // Only the error code is logged, because grammY errors carry the request URL,
  // and that URL contains the bot token.
  try {
    await bot.stop();
  } catch (error) {
    console.warn(`Telegram polling did not stop cleanly (${describe(error)}); exiting anyway.`);
  }

  if (isLaravelMode()) {
    try {
      await closeRedisSession();
    } catch (error) {
      console.warn(`Redis session client did not close cleanly (${describe(error)}); exiting anyway.`);
    }
  }

  process.exit(exitCode);
}

process.once("SIGINT", () => void shutdown("SIGINT"));
process.once("SIGTERM", () => void shutdown("SIGTERM"));

bot.start().catch(async (error) => {
  console.error("Telegram bot startup failed:", error);
  await shutdown("startup failure", 1);
});
