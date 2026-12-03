const assert = require("node:assert/strict");
const test = require("node:test");
const clientModule = require("../services/botApiClient");
const {generateCalendarKeyboard} = require("../utils/calendar");

test("Bot explicitly previews before time selection and sends actual selected times for final quotes", async () => {
  const calls = [];
  const original = clientModule.getBotApiClient;
  clientModule.getBotApiClient = () => ({
    async get(path, options) {
      calls.push({path, options});
      return {data: {unavailable_dates: ["2026-12-08"], selected_starts_on: options.query.selected_starts_on || null, provisional_times: options.query.quote_mode === "provisional", day_availability: [{date:"2026-12-07",state:"partial",can_start:false,can_end:null}]}, meta: {provisional_times: true}};
    },
    async post(path, options) { calls.push({path, options}); return {data:{total:1200,available:true,provisional_times:options.body.quote_mode === "provisional"}}; },
  });
  delete require.cache[require.resolve("../services/laravelGateway")];
  try {
    const gateway = require("../services/laravelGateway");
    await assert.rejects(() => gateway.quote(1,"2026-12-07","2026-12-10"), {code:"booking_times_required"});
    assert.equal(calls.length,0);
    await gateway.quote(1,"2026-12-07","2026-12-10",{mode:"provisional"});
    assert.deepEqual(calls.at(-1).options.body,{vehicle_id:1,starts_on:"2026-12-07",ends_on:"2026-12-10",quote_mode:"provisional"});
    await gateway.quote(1,"2026-12-07","2026-12-10",{mode:"final",pickupTime:"14:00",returnTime:"11:59"});
    assert.equal(calls.at(-1).options.body.pickup_time,"14:00");
    assert.equal(calls.at(-1).options.body.return_time,"11:59");
    const days=await gateway.unavailableDates(1,"2026-12-01","2026-12-31",{selectedStart:"2026-12-07"});
    assert.equal(calls.at(-1).options.query.selected_starts_on,"2026-12-07");
    assert.equal(days.provisionalTimes,true);
    assert.deepEqual([...days],["2026-12-08"]);
  } finally {clientModule.getBotApiClient=original;delete require.cache[require.resolve("../services/laravelGateway")];}
});

test("Provisional partial days remain candidates; final start/end capabilities distinguish the selected-start interval", () => {
  const days=[];
  days.dayAvailability=[{date:"2026-12-07",state:"partial",can_start:false,can_end:true}];
  const find=k=>k.inline_keyboard.flat().find(x=>x.callback_data==="book:select_date:2026-12-07");
  days.provisionalTimes=true;
  assert.ok(find(generateCalendarKeyboard(2026,12,days,{lang:"en"})));
  days.provisionalTimes=false;
  assert.equal(find(generateCalendarKeyboard(2026,12,days,{lang:"en"})),undefined);
  assert.ok(find(generateCalendarKeyboard(2026,12,days,{lang:"en",dateRole:"end"})));
  days.dayAvailability[0].can_end=false;
  assert.equal(find(generateCalendarKeyboard(2026,12,days,{lang:"en",dateRole:"end"})),undefined);
});
