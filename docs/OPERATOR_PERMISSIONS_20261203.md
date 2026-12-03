# Operator permissions: local implementation and validation, 2026-12-03

Branch `codex/operator-permissions-20261203`, isolated worktree `C:/Users/user/Desktop/phangan/.tmp/operator-permissions-20261203`, base `5d35c7b034b6f9d48b04868abe30460d4147b1b2`. The relevant backend and UI source paths match the clean manual artifact `bb13747d56bdf1f5d93682e92488a95b9f47a032`. Root confirmed the actual origin merge `48db4dff4aa48f74ff9e93b17e64b51ca96c05a8` has the same tree as that artifact. No push, SSH, deployment, live-data write, or public message was performed by this executor.

## Accepted policy

Operator keeps booking/contact read access, manual creation including short rentals and agreed-price entry, customer lookup during creation, and security settings. A new capability permits only the locked `active -> completed` transition through the existing state machine. Completion keeps dates, saved prices and payments, records the actor, and releases occupancy. The dialog refreshes the current booking and shows the existing early-return warning before confirmation.

Approval/rejection of existing pending requests, extension and existing-booking quote, pickup, cancellation, no-show, restore completion, existing date/price/note edits, deposits, documents, incidents, timeline, fleet, pricing and CSV remain owner-only. A forged deposit note at manual creation is rejected in the domain service as well as being absent from the operator form.

The operator response uses an explicit allowlist. It includes the internal note verbatim and excludes prices, payment/deposit fields, documents, extension totals/context and financial history contexts/reasons. The same projection serves HTML page bootstrap and Inertia JSON. Amounts on the create form and creation quote are explicitly authorized; saved booking amounts are hidden afterward. Free-form note content is retained as authorized and is not semantically filtered.

Bound Telegram operator notifications mask the structured price at render time using the current database role. Owner/customer and legacy owner notifications retain their existing price behavior. No test sends a real notification.

## Runtime source inventory

Only the following source files are runtime changes. Types are build-time contracts; compiled assets must be generated from the accepted runtime baseline, rather than deploying this worktree's full R4 build.

- `backend/app/Domain/Administration/Services/AdminCapabilityAuthorizer.php`
- `backend/app/Domain/Bookings/Presenters/AdminBookingPresenter.php`
- `backend/app/Domain/Bookings/Services/BookingService.php`
- `backend/app/Domain/Notifications/Services/TelegramNotificationRenderer.php`
- `backend/app/Http/Middleware/HandleInertiaRequests.php`
- `backend/app/Http/Middleware/RequireAdminCapability.php`
- `backend/resources/js/components/bookings/BookingReview.vue`
- `backend/resources/js/pages/bookings/Index.vue`
- `backend/resources/js/types/bookings.ts`
- `backend/resources/js/types/global.d.ts`

SHA-256 of exact reviewed source bytes:

```json
{
  "backend/app/Domain/Administration/Services/AdminCapabilityAuthorizer.php": "7ed37f42e7a38f6d099583fe3c74f97dff86cddbd0c1d182102d5e7c1d9f3b95",
  "backend/app/Domain/Bookings/Presenters/AdminBookingPresenter.php": "894e56ec8ca2b69000bf19440ee74135c75059ba612fba880d51fc5f0910e0ac",
  "backend/app/Domain/Bookings/Services/BookingService.php": "683e6f2ed936ae1d4b406655c036fe42f4852303dc5a1aa4d2619a9e8edb3401",
  "backend/app/Domain/Notifications/Services/TelegramNotificationRenderer.php": "e417293c3573c719084e0093ff79955fe0518a4195f66e76f088d8e22dabd2cc",
  "backend/app/Http/Middleware/HandleInertiaRequests.php": "633f74e91c2be7fb915ac599059f2deb0fb455dfa9bc8f8af0f7447cd32c18dc",
  "backend/app/Http/Middleware/RequireAdminCapability.php": "844153385763b2c75a9d76d72379f0f968cf23bdab21a5e7d0e924623907059e",
  "backend/resources/js/components/bookings/BookingReview.vue": "5a291f7ba16cd4762125eb25673420848b274102bcc9bd119a692912da909a57",
  "backend/resources/js/pages/bookings/Index.vue": "fbb19bec407837c9ee9e3bd9f9eac681fbebb3c463841525e5d19d28d2be7e15",
  "backend/resources/js/types/bookings.ts": "7fda9107900cd9ed9f67da085dc370daf7434ffd3d3e0b3264db620bdf5e4e15",
  "backend/resources/js/types/global.d.ts": "fa4e67cf61d57bd56b0fc984c8b8e8539df2423adbec49fe9fffa955e1d7ff55"
}
```

## Validation

- PHP regression: **82 tests passed, 772 assertions** across `CustomerRentalPolicyAndReviewerTest`, `AdminBookingHistoryExtensionTest`, `AdminTelegramNotificationFanoutTest`, `CompletedBookingTimelineTest`, `BookingRestorationAndCancellationTest`, and `NotificationOutboxDeliveryTest`.
- Meaningful HTTP/domain coverage includes owner-only mutations (including malformed extension/quote requests), one-hour agreed-price creation followed by hidden stored amounts, HTML and Inertia JSON projections, customer contact lookup, saved extension/payment/history redaction, successful active completion, repeat/non-active rejection, unchanged financial/date snapshots, actor history, occupancy release, stale disabled actor rejection, and notification role demotion after queueing.
- Full frontend suite: **246 tests total: 245 passed, one optional Playwright test skipped**. Updated actual compiled Index SSR tests now assert zero amount/average output in both operator layouts even with stale price props. An actual compiled BookingReview SSR test verifies the internal note and completion action while stale amount props remain hidden.
- `npm run types:check`: pass after generating local ignored Wayfinder actions/routes with `php artisan wayfinder:generate --with-form`.
- Targeted ESLint, Prettier and Pint: pass. Full PHPStan: pass, zero errors. `git diff --check`: pass.
- `npm run build`: pass. Existing CSS optimization warning and missing external public-site media/font references were observed; these are outside this operator UI patch. This full R4 build is local verification only.

PHP checks used `C:/OSPanel/modules/PHP-8.3/PHP/php.exe`, a copied isolated `vendor` from the reconciled candidate, a synthetic APP_KEY, in-memory SQLite, and explicit local `sys_temp_dir`. This vendor baseline is usable on PHP 8.3 and differs from the R4 source lock. These checks do not prove R4 dependency rollout or the production runtime. Node dependencies were shared read-only by a directory junction to the existing reconciled candidate, without lock/dependency edits.

The broader frontend run first revealed three obsolete reviewer amount expectations. They were replaced by compiled-template assertions that amounts are hidden. The first PHP run also exposed a missing disposable APP_KEY and a missing Inertia asset-version header in the new JSON test after a local build; final checks use a synthetic key and the actual middleware version. No production setting was changed.

## Root integration and TEST checks

The timeline executor is assembling the retained-baseline combined frontend candidate. Overlay only the four runtime UI/type paths listed above, together with the reviewed timeline files, then build with the accepted baseline dependencies and inspect the changed asset graph. Transfer only the six PHP runtime sources and the reviewed compiled UI graph. There are no migrations, route additions, dependency/lock changes, cache-config changes or service-unit changes in this patch.

On isolated TEST, use both real roles: verify operator desktop/mobile lists and detail omit amounts; create a short rental with agreed price and inspect the following stored detail/response; verify internal note verbatim and client absence; verify pending approve/reject, extension/quotes, dates/prices/deposit/documents and CSV fail closed; verify an active return confirmation and early-return warning release occupancy once while preserving financial snapshots; confirm owner access. Inspect HTML bootstrap and Inertia/JSON network data, not only visible controls. Test queued notification rendering without sending new public messages. Test current PHP 8.5/accepted runtime dependencies before production activation. Root owns these server actions and release approval.

The customer-facing guide is `docs/OPERATOR_ROLES_RU.md`; `ADMIN_GUIDE_RU.md` has the matching role section and corrected internal-note visibility. A copy is saved at `C:/Users/user/Desktop/phangan/output/docs/Drive-Phangan-права-администраторов-20261203.md`. The previous PDF was preserved.
