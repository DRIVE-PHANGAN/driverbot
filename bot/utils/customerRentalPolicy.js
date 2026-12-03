const dayjs = require("dayjs");
dayjs.extend(require("dayjs/plugin/utc"));
dayjs.extend(require("dayjs/plugin/timezone"));

let serverPolicy = {};

function configureCustomerRentalPolicy(configuration = {}) {
  serverPolicy = configuration;
}

function earliestPickupDate(now = undefined) {
  const tomorrow = dayjs(now).tz("Asia/Bangkok").startOf("day").add(1, "day").format("YYYY-MM-DD");
  // A cached server response must never keep yesterday selectable after midnight.
  return serverPolicy.earliest_start_date > tomorrow ? serverPolicy.earliest_start_date : tomorrow;
}

function minimumRentalDays(vehicleMinimum = 0) {
  const categoryMinimum = Number(vehicleMinimum);
  if (Number.isSafeInteger(categoryMinimum) && categoryMinimum > 0) return categoryMinimum;
  const globalMinimum = Number(serverPolicy.minimum_rental_days);
  return Number.isSafeInteger(globalMinimum) && globalMinimum > 0 ? globalMinimum : 5;
}

function earliestReturnDate(startDate, vehicleMinimum = 0) {
  return dayjs(startDate).add(minimumRentalDays(vehicleMinimum), "day").format("YYYY-MM-DD");
}

module.exports = {configureCustomerRentalPolicy, earliestPickupDate, earliestReturnDate, minimumRentalDays};
