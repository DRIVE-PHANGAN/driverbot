# Finance: tables and rental statistics — plan

Status: research and plan only, nothing built yet. Date: 2026-12-16. Base: `origin/origin` @ `f37f309`.
Revision 2: after the owner showed his Excel workbook (sheets `2024`, `2025`, `2026`,
`DRIVE BALANCE`, a few working copies and a partner company sheet,
`Balance Sheet Total`).

## 0. Owner's answers and new requests (2026-12-16)

- **He has the full history** in Excel (2022–2026, per bike, per month). It must be loaded and
  attached to the existing bikes.
- **Finance groups**: some bikes belong to partners and must **not** count in his own balance.
- **The main view must look like his Excel**: bikes down the left, months (one year) or years
  across the top, income/expenses pairs, totals on the right and at the bottom. This is in
  addition to the other features (years/months summary, statistics, km/oil).
- **Themes and design settings** for these sheets.

## 1. What the owner's Excel looks like (what we must reproduce)

**Year sheet (`2024`, `2025`, `2026`)**
- Rows: one per bike, with a fleet number (col. B), a coloured name cell (each bike has its own
  colour), sold bikes stay with "SOLD" in the name and a pale row. Last row **EXTRA** = costs not
  tied to a bike (shop costs, ads, other).
- Columns: 12 months, each split into **income** and **service**; month headers in different
  colours; below the totals a coloured band marks the seasons.
- A cell can hold **several amounts** (two lines inside one cell), and many
  cells carry a **comment** (red corner) — i.e. each cell is a list of entries with notes.
- Right side: `"+"` (income for the year), `"-"` (expenses), `"="` (net).
- Bottom: per month totals of income and service, and the month net under them; grand totals.
- Some bikes have the same amount every month —
  looks like instalments/leasing.
- Purchases are written as an expense of the bike in the month it was bought
  (bikes and cars alike).

**Balance sheet (`DRIVE BALANCE`)**
- Same bikes down the left; across the top **years 2022…2033**, each split into
  income/expenses; right side `"+"`, `"-"`, `TOTAL`, **`APPR. PRICE`** (estimated current value
  of the bike).
- Bottom: per year totals and the year net; overall total.
- Not every row is a bike in the fleet today: cars (Mazda 2, Honda HR-V), sold bikes
  (GPX Legend), motocross KLX 125/250, KTM Duke, `EXTRA`.

## 2. What already exists in the system

| Part | Where | What it does |
|---|---|---|
| Access flag | `admin_users.can_view_finance`, `php artisan admin:finance-access {email}` | Finance needs `full_admin` **and** the flag. |
| Capability | `AdminCapabilityAuthorizer` `view_finance`; `RequireAdminCapability` maps every `finance.*` route to it | `booking_reviewer` can never reach `finance.*`. |
| Purchase facts | `vehicle_finance_profiles` (vehicle_id, purchase_price_thb, purchased_on) | Typed by the owner. |
| Service log | `vehicle_service_records` (vehicle_id, performed_on, description, cost_thb, created_by_admin_id) | Typed by the owner. No km, no type of work. |
| Report | `app/Domain/Finance/Queries/VehicleFinanceReport.php` | Income = latest `booking_price_snapshots.final_total` of approved/active/completed bookings, spread over rental days; utilisation, maintenance days, damage, payback, income by months with seasons. |
| Page | `resources/js/pages/finance/Index.vue` (~1500 lines) | Summary, cash flow, expense structure, month bars (hand-made SVG), vehicle table. |
| Colours | `admin_display_preferences` keys `finance_palette`, `finance_palette_schemes` (`resources/js/lib/displayPreferences.ts`) | Per-admin colour scheme of the Finance page, with saved schemes. Reuse for themes. |
| Excel reader | `phpoffice/phpspreadsheet` ^5.9 already in `composer.json`, used by `InspectPricingWorkbook` | Lets us import the owner's `.xlsx` without new dependencies. |

The old branches `feature/finance-dashboard`, `-pr`, `-v2`, `tmp/finance-base` contain nothing
that is not already merged (#56); nothing to carry over.

Booking data we can count automatically: `bookings` (`starts_on`, `ends_on`, `status`, `source`,
`vehicle_id`, `incident_amount_thb`), `booking_price_snapshots` (`final_total`, `total_days`,
`tier_key`), `pricing_seasons` + `pricing_season_months`, maintenance blocks in
`vehicle_occupancies`. No km anywhere today.

## 3. Libraries (checked against `backend/package.json` and the CSP)

Installed and enough: Vue 3.5, `reka-ui`, `@vueuse/core`, `@lucide/vue`, Tailwind 4. No chart or
grid library. Admin CSP (`AddSecurityHeaders`): scripts and `<style>` only with the nonce, no
`unsafe-inline`, no `style-src-attr`. Vue `:style` bindings are fine (CSSOM).

| Option | Verdict |
|---|---|
| **Own SVG charts in Vue** (bar, line, calendar heat-map) | **Recommended.** No dependency, CSP-safe, theme colours via CSS variables. The dashboard already does this since #83 (`components/dashboard/DashboardCharts.vue`, `Domain/Operations/Queries/DashboardCharts.php`) — extract shared chart pieces from there instead of starting from zero. |
| Chart.js 4 + vue-chartjs | Fallback if we ever need zoom/legends for free. Canvas, CSP-friendly, ~65 KB gz. |
| ApexCharts | Injects `<style>` → breaks under our CSP. Reject. ECharts: too heavy. |
| **Own grid component** (sticky first column and header, native `<input>` editing, keyboard Tab/Enter/arrows) | **Recommended.** Largest sheet ≈ 30 rows × 24–26 columns ≈ 800 cells — fine for plain Vue. |
| AG Grid / Handsontable / RevoGrid / Tabulator | Heavy, style injection or paid licence. Reject. |
| `phpoffice/phpspreadsheet` (server) | Already installed → import from `.xlsx`, and later export to `.xlsx`. |

## 4. Data model

### 4.1 `finance_groups` — whose bikes
| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| name | string(80) | "My fleet", "Partner company", … |
| in_owner_balance | bool | `true` only for the owner's own group(s). Partner groups = `false`. |
| owner_share_percent | unsigned tinyint, default 100 | Owner's share of the group's net in his balance. 100 = own bikes, 0 = partner bikes fully excluded, e.g. 30 = only 30 % counts. Used only when `in_owner_balance` is `true`. |
| color | string(16) nullable | Header colour of the group. |
| sort_order | int | |
| timestamps | | |

Seed: one group "My fleet" with `in_owner_balance = true`.

### 4.2 `finance_assets` — the rows of the sheets
A row in the owner's sheets is not always a bike of today's fleet (sold bikes, cars, EXTRA). So
the sheet rows get their own table, optionally linked to a fleet vehicle.

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| finance_group_id | FK finance_groups | Which balance it belongs to. |
| vehicle_id | nullable FK vehicles, unique | Link to the fleet bike → automatic income, km, service. Null for sold bikes, cars not in the bot, EXTRA. |
| kind | `vehicle` / `general` | `general` = EXTRA-type row (shop rent, salaries, ads…). |
| label | string(120) | Name as in Excel ("PCX Silver, 150cc, 2018"). |
| fleet_number | string(16) nullable | Col. B in Excel. |
| row_color | string(16) nullable | Colour of the name cell / row, like Excel. |
| purchase_price_thb, purchased_on | nullable | Moved here from `vehicle_finance_profiles` (migration copies the data). |
| appraised_value_thb | nullable | `APPR. PRICE`. |
| sold_on, sold_price_thb | nullable | Sold bikes stay in history, greyed. |
| oil_interval_km | nullable | For the "oil due" badge. |
| sort_order | int | Row order as in Excel. |
| timestamps | | |

`vehicle_finance_profiles` is kept read-only for one release, then dropped (safe rollback).

### 4.3 `finance_entries` — every amount in every cell
| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| finance_asset_id | FK finance_assets | The row. |
| entry_on | date | Day of the payment; imported month cells get the 1st of the month. |
| direction | `income` / `expense` | |
| category | string(32) | Expense: `service`, `oil`, `tires`, `repair`, `purchase`, `instalment`, `insurance_tax`, `rent`, `salary`, `ads`, `other`. Income: `rental`, `rental_offline`, `sale`, `deposit_kept`, `other`. PHP enum + CHECK. |
| amount_thb | unsigned int | |
| odometer_km | unsigned int nullable | For oil/service entries. |
| note | text nullable | = the Excel cell comment. |
| recurring_id | nullable FK finance_recurring | Created by a monthly repeat (instalments). |
| source | `manual` / `import` | |
| import_run_id | nullable FK | To undo an import. |
| created_by_admin_id | nullable FK admin_users | |
| timestamps | | |

Index `(finance_asset_id, entry_on)`, `(entry_on)`.

`vehicle_service_records` are moved into `finance_entries` (category `service`, direction
`expense`) by a migration; the old table is kept read-only for one release.

### 4.4 `finance_recurring` — monthly repeats (instalments)
asset, direction, category, amount, day of month, starts_on, ends_on (nullable), note.
A daily scheduled command creates the entry on that day; editing the plan never rewrites past
entries.

### 4.5 No separate km table
**Decided by the owner (2026-12-16): km is written only with service and oil changes**
(`finance_entries.odometer_km`). No km at pick-up/return, no extra work for the operator.

### 4.6 Nothing stored as totals
Every total is computed on request. Data is small (~30 rows × 12 months × a few entries × 5
years).

## 5. Where income comes from (important)

Today the Excel income is typed by hand. The system also knows income from bookings. Both
must never be added twice. **Decided by the owner (2026-12-16): automatic income starts
January 2027.** It is stored as a setting **"automatic income from"** = `2027-01`, editable in
Finance → Settings:
- before that month: only typed/imported entries (Excel history);
- from that month: the bike's `rental` income in the sheet = bookings automatically
  (shown grey, click → list of bookings), plus anything typed on top (cash rentals outside the
  system, `rental_offline`);
- a check view shows, per bike and month, "typed" vs "from bookings" so the owner can see
  missing bookings before switching.

## 6. Automatic vs typed

| Number | Source |
|---|---|
| Rental income per bike/month (from the switch month) | **Automatic** from bookings |
| Rentals, rental days, average price/day, utilisation, seasons, channels | **Automatic** |
| Damage paid by clients | **Automatic** (`incident_amount_thb`, by return date) |
| Days in repair | **Automatic** (maintenance blocks) |
| All history 2022 → switch month | **Imported** from the owner's `.xlsx`, then editable |
| Service, oil, tyres, purchases, instalments, EXTRA costs | Owner types (instalments repeat themselves) |
| Appraised value, sold date/price, group of each bike | Owner types |
| Km | Owner types with service and oil changes only |

Every change is written to `audit_logs` with who did it.

## 7. Import of the Excel history

- Admin page **Finance → Import**: upload the `.xlsx` (stays on the server in private storage,
  never in git), choose the sheets (`2024`, `2025`, `2026`; `DRIVE BALANCE` for 2022–2023 that
  have no month sheet).
- Step 1 — rows: the importer lists every row label ("PCX Black, 160cc, abs, 2023", "EXTRA",
  "GPX Legend… SOLD") with a suggested match to a fleet vehicle (by name/year/fleet number); the
  owner confirms or picks "new row without a bike" and the group.
- Step 2 — preview: per sheet, totals per month as read from Excel next to the totals the
  system will have; must match the `"+"`/`"-"` columns of the workbook.
- Step 3 — load: each amount becomes one entry (two lines in a cell → two entries), the cell
  comment becomes the note, colours of name cells become `row_color`, `#######` cells are read as
  values, not as text. One import run can be undone as a whole.
- 2022–2023 come from `DRIVE BALANCE` as one entry per bike per year (dated 1 Jan / 31 Dec) unless
  month sheets for those years exist.
- Tested on a synthetic workbook in tests; the real file is never committed.

## 8. Screens

Mockup: [`docs/mockups/finance-tables.html`](mockups/finance-tables.html) (static HTML, invented
numbers).

Finance tabs: **Year sheet** · **Balance** · **Overview** (today's page) · **Statistics** ·
**Bikes** · **Import** · **Settings**.
A **group switch** on top of every tab: *My balance* (all groups with `in_owner_balance`) /
each partner group separately / *Everything*.

### 8.1 Year sheet (like sheets `2024`…`2026`)
- Rows = bikes of the selected group(s), sorted like Excel, with fleet number and coloured
  name cell; sold bikes pale with "SOLD"; EXTRA row last.
- Columns = 12 months × (income, expenses); month headers coloured; season band under the
  header (from pricing seasons).
- Right: `+`, `−`, `=`, and (optional) appraised value.
- Bottom: totals per month and the month net, grand totals.
- A cell shows the sum; a small corner mark if it has notes; a small "2" badge if it has several
  entries. Click → side sheet with the entries (date, category, amount, km, note) and an "Add"
  line. Typing a number directly into an empty cell creates one entry for that month.
- Grey cells = automatic (bookings), click shows the bookings.
- Year arrows ◀ 2026 ▶; columns can collapse to "income only" / "net only" on a phone.

### 8.2 Balance (like `DRIVE BALANCE`)
Same rows; columns = years × (income, expenses), then `+`, `−`, `TOTAL`, `APPR. PRICE`. Click a
year header → Year sheet of that year; click a cell → the entries of that bike in that year.
Above: owner's totals per year and running balance (only groups in the owner's balance).

### 8.3 Overview
Today's Finance page, now respecting groups.

### 8.4 Statistics (from bookings only)
The dashboard (#83) already shows fleet load for the next 30 days, bookings and revenue for 12
months and booking sources for 90 days. Statistics reuse that query logic and add any period,
seasons, weekdays, rental length and year-over-year:
1. Bikes on rent per day (line) with fleet size.
2. Calendar heat-map of the year.
3. By season: rentals, days, income, average price/day, average length.
4. By weekday of pick-up.
5. Month by month, this year vs last year.
6. Rental length buckets (1, 2–6, 7–13, 14–20, 21+ days).
7. Channels (bot / site / WhatsApp / Instagram / phone / manual).

### 8.5 Bikes (km and oil)
Last km, last oil change (date, km), next oil due badge (ok / soon / late), service this year,
income this year. Click → the bike's entries and km log.

### 8.6 Settings (themes and design)
- **Theme presets** built on the existing `finance_palette` / `finance_palette_schemes`
  preferences: "Excel colours" (bright month headers like the workbook), "Calm", "Dark",
  plus saved own schemes.
- Per row colour (name cell) and per group colour; month header colours; season band colours;
  colour of positive/negative numbers.
- Density: compact / comfortable; font size; show/hide columns (expenses, appraised value,
  fleet number); show "฿" or not; thousands separator.
- Groups (set up by the owner himself): create, rename, colour, "count in my balance" switch,
  owner's share in %, drag bikes between groups, row order.
- "Automatic income from" month (section 5).

## 9. Roles

- All new routes under `finance.*` → `view_finance` (full_admin + flag). `booking_reviewer` gets
  403 and no menu item; tests assert 403 on every new route and no money keys in any Inertia
  prop a reviewer receives.
- The whole finance area asks for the password (or a passkey) again and stays open for 15
  minutes (`RequireFinancePassword`, added in stage 1, PR #88). This also applies to admins
  with shared access (9.1).
- Partner groups are visible only to finance users and to admins the owner shares them with
  (9.1).
- Operator statistics without money: **not in this plan by default** (safest). Can be added
  later as a money-free page under `view_timeline`.
- The operator does not type km (km only with service).

### 9.1 Sharing finance with other admins (owner request, 2026-12-16)

Owner: he creates groups of bikes and opens their finance statistics to other admins, either a
whole group or single bikes. Example: a partner admin sees only the partner's bikes.

**Two kinds of finance users**
- **Finance owner**: `full_admin` + `can_view_finance` (today's flag). Sees everything,
  edits, imports, manages groups and grants. Unchanged.
- **Shared viewer**: any other active admin with at least one active grant. **View only.**
  Sees only the rows granted to them. No editing, import, settings, groups or grants (403 on
  every write route, buttons hidden). **Nothing is visible by default**: no grant means no
  Finance menu item and 403, as today.

**`finance_grants`**

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| admin_user_id | FK admin_users | Who receives access. |
| finance_group_id | nullable FK finance_groups | Grant for a whole group; bikes added to the group later are included, bikes moved out are no longer included. |
| finance_asset_id | nullable FK finance_assets | Grant for one bike (row). Exactly one of the two is set (CHECK). |
| can_see_money | bool, default false | `false` = only counts (rentals, rental days, utilisation, seasons, km/oil); every money field is left out on the server. `true` = income, costs, net of the granted rows. |
| granted_by_admin_id | FK admin_users | |
| revoked_at, revoked_by_admin_id | nullable | Revoking keeps the row for history; nothing is deleted. |
| timestamps | | |

Unique active grant per (admin, group) and per (admin, asset). The flag `can_see_money` on two
grants that cover the same bike: the stronger one wins (money visible if any grant allows it).

**Server enforcement (not just hiding buttons)**
- One resolver, `FinanceScope::for($admin)`: `all` for the finance owner, else the list of
  visible asset ids, each with its money flag.
- Every finance query (year sheet, balance, statistics, cell details, exports) takes the scope:
  rows outside it are never loaded; totals are sums of the visible rows only; with
  `can_see_money = false` the payload has no money keys at all (tests check the JSON keys).
- Owner balance, "count in my balance", owner share % and appraised value are owner-only and
  never part of a shared view.
- `booking_reviewer` (operator) can receive only money-free grants; the owner screen does not
  offer the money switch for them, and the server refuses it.
- Partner admins (`can_delete_records = false`, `requires_two_factor = true`, PR #82, re-landed
  as #89) work with grants like any other admin; the forced 2FA plus the finance password make
  them a good fit for this.

**Audit**
- Every grant, change of `can_see_money` and revoke writes `audit_logs`: who did it, for whom,
  which group or bike, money yes/no, time.
- Finance → Settings → **Access** lists active grants per admin and the history (granted by,
  revoked by, dates).
- Optional later: log when a shared viewer opens a finance screen (who looked at what).

**Screens for the owner**
- Settings → Access: pick an admin → tick groups and/or single bikes → "money visible"
  switch → save. A "preview as this admin" button shows exactly what they will see.
- Group settings show "shared with: N admins".

**Screens for a shared viewer**
- Finance menu item appears. Tabs: Year sheet, Balance, Statistics (as built), read-only,
  only granted rows, a banner "Shared with you by …, view only".

## 10. Build stages (each a separate PR; test first, release only with the owner's OK)

1. **Groundwork** — *in PR #88*: Finance tabs, split `Index.vue`, shared grid, read-only
   Year sheet from bookings and service records, finance password (15 min). Chart components
   moved to stage 10, where they are first used.
2. **Groups, rows, entries:** `finance_groups`, `finance_assets`, `finance_entries`,
   `finance_recurring`; data migration from `vehicle_finance_profiles` and
   `vehicle_service_records`; CRUD under `finance.*`; audit log; reviewer 403 tests.
   The queries already take a `FinanceScope` (always "all" for now), so stage 6 does not
   have to rewrite them.
3. **Year sheet** (8.1) with editing and group switch.
4. **Excel import** (section 7) → the owner loads 2022–2026 and checks totals against the
   workbook.
5. **Balance sheet** (8.2) with appraised value and running balance.
6. **Sharing with other admins** (9.1): `finance_grants`, Settings → Access, read-only
   shared views of the Year sheet and Balance, money on/off, audit, preview as admin.
7. **Automatic income** from bookings + "from month" switch + typed-vs-bookings check view
   (before January 2027).
8. **Themes and design settings** (8.6).
9. **Km and oil** (8.5): km from service/oil entries, "oil due" badge.
10. **Statistics** (8.4), built on `FinanceScope` from the start, so shared viewers see
    statistics of their granted bikes only (money-free when the grant says so).
11. **Export** of Year sheet / Balance to `.xlsx` (PhpSpreadsheet), with colours; shared
    viewers export only what they can see.

## 11. Decisions still open

1. ~~Automatic income~~ — **decided: from January 2027** bookings give rental income by
   themselves; 2022 – December 2026 come only from the Excel history.
2. ~~Km~~ — **decided: only with service and oil changes**, typed by the owner.
3. ~~Partner bikes~~ — **decided: the owner sets up the groups himself** in Finance → Settings:
   creates groups, moves bikes between them, switches "count in my balance" and, if needed, sets
   his share in percent. Nothing is hard-coded. A second trusted administrator with finance
   access can do the same.

Finance access: every person who edits finance gets their own admin account (`full_admin` +
`php artisan admin:finance-access {email}`), not a shared login, so the audit log shows who
changed what. The operator sees nothing of Finance.
