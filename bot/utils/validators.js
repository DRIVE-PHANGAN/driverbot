const NAME_REGEX = /^[a-zA-Zа-яА-ЯёЁ\s\-]{2,}$/;
const PHONE_REGEX = /^\+\d{10,15}$/;

// Remove presentation characters only. Never infer a country or discard letters,
// extensions, punctuation, or an extra plus sign from a pasted number.
function normalizePhone(value = "", {contact = false} = {}) {
  if (typeof value !== "string") return "";
  const compact = value.replace(/[\s()\-]/gu, "");
  // Telegram contact numbers may omit the leading +, but already include the
  // international country code. Typed numbers must include it explicitly.
  return contact && /^\d+$/.test(compact) ? "+" + compact : compact;
}

const isValidName = (value = "") => NAME_REGEX.test(value.trim());
const isValidPhone = (value = "") => PHONE_REGEX.test(normalizePhone(value));

module.exports = {isValidName, isValidPhone, normalizePhone, NAME_REGEX, PHONE_REGEX};
