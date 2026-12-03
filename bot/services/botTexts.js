const {isLaravelMode} = require("../config/runtime");
const {escapeHtml} = require("../utils/html");
const {normalizeLang, t} = require("../utils/i18n");
const gateway = require("./laravelGateway");
const {renderTelegramTerms} = require("../utils/telegramTerms");

const TELEGRAM_TEXT_LIMIT = 4096;
const NAME_LIMIT = 120;
const GREETINGS = new Set(["welcome_new", "welcome_back"]);

async function loadBotTextConfiguration(api = gateway, options) {
  if (!isLaravelMode()) return null;
  try {
    return await api.getConfiguration(options);
  } catch {
    return null;
  }
}

function renderBotText(lang, key, {configuration, name, html = true, prefix = ""} = {}) {
  const template = configuration?.bot_texts?.[normalizeLang(lang)]?.[key];
  const fallback = () => ({
    text: prefix + t(lang, key, {name: name ?? ""}),
    valid: template === undefined,
  });
  if (typeof template !== "string" || !template.trim() || /[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/u.test(template)) {
    return fallback();
  }

  const greeting = GREETINGS.has(key);
  const tokensRemoved = greeting ? template.replaceAll("{name}", "") : template;
  if (/[{}]/u.test(tokensRemoved)) return fallback();

  const safeName = [...String(name ?? "")].slice(0, NAME_LIMIT).join("");
  const text = greeting ? template.replaceAll("{name}", () => safeName) : template;
  if (key === "conditions_info") {
    const terms = renderTelegramTerms(text);
    if (!terms || !terms.plain.trim() || prefix.length + terms.plain.length > TELEGRAM_TEXT_LIMIT) return fallback();
    return {text: prefix + (html ? terms.html : terms.plain), valid: true};
  }
  if (!text.trim() || prefix.length + text.length > TELEGRAM_TEXT_LIMIT) return fallback();

  return {text: prefix + (html ? escapeHtml(text) : text), valid: true};
}

async function getBotText(lang, key, options = {}) {
  const configuration = await loadBotTextConfiguration();
  return renderBotText(lang, key, {...options, configuration}).text;
}

module.exports = {getBotText, loadBotTextConfiguration, renderBotText};
