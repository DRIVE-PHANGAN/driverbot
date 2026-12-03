const {escapeHtml} = require("./html");

const TAGS = /<\/?(?:b|i)>|<blockquote expandable>|<\/blockquote>/g;

function decodeEntities(value) {
  return value.replace(/&(?:amp|lt|gt|quot|#\d+|#x[\da-f]+);/gi, (entity) => {
    const named = {"&amp;": "&", "&lt;": "<", "&gt;": ">", "&quot;": '"'};
    if (named[entity]) return named[entity];
    const code = entity[2].toLowerCase() === "x"
      ? parseInt(entity.slice(3, -1), 16) : Number(entity.slice(2, -1));
    return Number.isInteger(code) && code > 0 && code <= 0x10ffff
      && !(code >= 0xd800 && code <= 0xdfff) ? String.fromCodePoint(code) : entity;
  });
}

// Terms alone support these Telegram entities. Everything else stays literal
// operator text, with no links, attributes, or executable HTML passed through.
function renderTelegramTerms(source) {
  const stack = [];
  let html = "";
  let plain = "";
  let index = 0;
  const appendText = (value) => {
    const decoded = decodeEntities(value);
    html += escapeHtml(decoded);
    plain += decoded;
  };
  for (const match of source.matchAll(TAGS)) {
    appendText(source.slice(index, match.index));
    const tag = match[0];
    const name = tag.includes("blockquote") ? "blockquote" : tag.replace(/[<>/]/g, "");
    if (tag.startsWith("</")) {
      if (stack.pop() !== name) return null;
    } else {
      if (name === "blockquote" && stack.length) return null;
      stack.push(name);
    }
    html += tag;
    index = match.index + tag.length;
  }
  appendText(source.slice(index));
  return stack.length || /[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/u.test(plain)
    ? null : {html, plain};
}

module.exports = {renderTelegramTerms};
