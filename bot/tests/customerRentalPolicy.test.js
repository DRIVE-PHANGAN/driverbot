const test = require("node:test");
const assert = require("node:assert/strict");
const {earliestPickupDate, earliestReturnDate, minimumRentalDays, configureCustomerRentalPolicy} = require("../utils/customerRentalPolicy");

test("Bangkok midnight advances admission independently from UTC or host timezone", () => {
  configureCustomerRentalPolicy({});
  assert.equal(earliestPickupDate("2026-11-04T16:59:59Z"), "2026-11-05");
  assert.equal(earliestPickupDate("2026-11-04T17:00:00Z"), "2026-11-06");
  assert.equal(earliestPickupDate("2028-02-28T17:00:00Z"), "2028-03-01");
});

test("default five days and editable global/category minima preserve exclusive rental-day semantics", () => {
  configureCustomerRentalPolicy({});
  assert.equal(minimumRentalDays(), 5);
  assert.equal(earliestReturnDate("2026-11-10"), "2026-11-15");
  configureCustomerRentalPolicy({minimum_rental_days: 3, earliest_start_date: "2026-11-05"});
  assert.equal(minimumRentalDays(), 3);
  assert.equal(minimumRentalDays(2), 2);
  assert.equal(earliestReturnDate("2026-11-10", 7), "2026-11-17");
  assert.equal(earliestReturnDate("2026-11-10", 1), "2026-11-11");
  assert.equal(earliestPickupDate("2026-11-05T18:00:00Z"), "2026-11-07");
});
