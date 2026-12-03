const {downloadTelegramFile} = require("../services/fileService");
const {
  updateUserName,
  updateUserPhone,
  updateUserPassportPhoto,
  uploadUserPassportDocument,
  getUserByTelegramId,
} = require("../services/userService");
const {isLaravelMode} = require("../config/runtime");
const {isValidName, isValidPhone, normalizePhone} = require("../utils/validators");
const {t, getCtxLang} = require("../utils/i18n");

async function finishProfileUpdate(ctx, lang) {
  const returnToProfile = Boolean(ctx.session?.returnToProfile);
  ctx.session.step = null;
  ctx.session.scenario = null;
  ctx.session.returnToProfile = null;

  if (returnToProfile) {
    const {sendAccountMenu} = require("./account_menu");
    await sendAccountMenu(ctx, lang);
    return true;
  }

  await require("../commands/start")(ctx);
  return true;
}

async function handleNameStep(ctx) {
  const name = ctx.message?.text?.trim() || "";
  const fromId = ctx.from.id;
  const lang = getCtxLang(ctx);

  if (!isValidName(name)) {
    await ctx.reply(t(lang, "name_invalid"));
    return true;
  }

  const success = await updateUserName(fromId, name);
  if (!success) {
    await ctx.reply(t(lang, "name_save_error"));
    return true;
  }

  await ctx.reply(t(lang, "name_saved"));

  const returnToProfile = Boolean(ctx.session?.returnToProfile);
  ctx.session.returnToProfile = null;

  if (ctx.session?.scenario === "registration") {
    ctx.session.step = "waiting_for_phone";
    ctx.session.scenario = "registration";
    await ctx.reply(t(lang, "enter_phone"));
    return true;
  }

  if (returnToProfile) {
    const {sendAccountMenu} = require("./account_menu");
    await sendAccountMenu(ctx, lang);
    return true;
  }

  await finishProfileUpdate(ctx, lang);
  return true;
}

async function handlePhoneStep(ctx) {
  const contact = Boolean(ctx.message?.contact);
  const phone = normalizePhone(
    contact ? ctx.message.contact.phone_number : ctx.message?.text,
    {contact}
  );
  const fromId = ctx.from.id;
  const lang = getCtxLang(ctx);

  if (!isValidPhone(phone)) {
    await ctx.reply(t(lang, "phone_invalid"));
    return true;
  }

  const success = await updateUserPhone(fromId, phone);
  if (!success) {
    await ctx.reply(t(lang, "phone_save_error"), {
      reply_markup: {remove_keyboard: true},
    });
    return true;
  }

  await ctx.reply(t(lang, "phone_saved"), {
    reply_markup: {remove_keyboard: true},
  });

  const returnToProfile = Boolean(ctx.session?.returnToProfile);
  ctx.session.returnToProfile = null;


  if (returnToProfile) {
    const {sendAccountMenu} = require("./account_menu");
    await sendAccountMenu(ctx, lang);
    return true;
  }

  await finishProfileUpdate(ctx, lang);
  return true;
}

async function handlePassportStep(ctx) {
  const photo = ctx.message?.photo?.pop();
  const passportNumber = ctx.message?.text?.trim();
  const fromId = ctx.from.id;
  const lang = getCtxLang(ctx);

  if (!photo && !passportNumber) {
    await ctx.reply(t(lang, "passport_missing"));
    return true;
  }

  if (passportNumber) {
    const {updateUserPassportNumber} = require("../services/userService");
    const success = await updateUserPassportNumber(fromId, passportNumber);
    if (!success) {
      await ctx.reply(t(lang, "passport_save_error"));
      return true;
    }

    await ctx.reply(t(lang, "passport_saved"));

    const returnToProfile = Boolean(ctx.session?.returnToProfile);
    ctx.session.returnToProfile = null;

    if (returnToProfile) {
      const {sendAccountMenu} = require("./account_menu");
      await sendAccountMenu(ctx, lang);
      return true;
    }

    await finishProfileUpdate(ctx, lang);
    return true;
  }

  try {
    const file = await downloadTelegramFile(
      ctx.api,
      photo.file_id,
      `${fromId}_passport`,
      {persist: !isLaravelMode()}
    );

    const success = isLaravelMode()
      ? await uploadUserPassportDocument(fromId, file)
      : await updateUserPassportPhoto(fromId, file.filename);
    if (!success) {
      await ctx.reply(t(lang, "passport_save_error"));
      return true;
    }

    await ctx.reply(t(lang, "passport_saved"));

    const returnToProfile = Boolean(ctx.session?.returnToProfile);
    ctx.session.returnToProfile = null;

    if (returnToProfile) {
      const {sendAccountMenu} = require("./account_menu");
      await sendAccountMenu(ctx, lang);
      return true;
    }

    await finishProfileUpdate(ctx, lang);
    return true;
  } catch (err) {
    console.error("Ошибка загрузки файла:", err);
    await ctx.reply(t(lang, "passport_download_error"));
    return true;
  }
}

module.exports = {handleNameStep, handlePhoneStep, handlePassportStep};
