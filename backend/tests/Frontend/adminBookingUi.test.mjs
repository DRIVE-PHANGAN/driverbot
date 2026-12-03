import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { stripTypeScriptTypes } from 'node:module';
import test from 'node:test';
import { runInNewContext } from 'node:vm';
import { computed } from 'vue';
import {
    dialogViewportStyle,
    focusedFieldScrollDelta,
} from '../../resources/js/lib/dialogViewport.ts';

const source = (path) =>
    readFile(new URL(`../../resources/${path}`, import.meta.url), 'utf8');

test('dialog follows keyboard-sized visual viewport and its offset', () => {
    assert.deepEqual(dialogViewportStyle({ height: 360, offsetTop: 120 }), {
        top: '300px',
        maxHeight: '328px',
    });
    assert.deepEqual(dialogViewportStyle({ height: 1024, offsetTop: 0 }), {
        top: '512px',
        maxHeight: '992px',
    });
    assert.equal(
        dialogViewportStyle({ height: 20, offsetTop: 0 }).maxHeight,
        '0px',
    );
});

test('focus reveal only scrolls enough to expose a field within the modal', () => {
    assert.equal(focusedFieldScrollDelta(100, 400, 130, 180), 0);
    assert.equal(focusedFieldScrollDelta(100, 400, 350, 420), 36);
    assert.equal(focusedFieldScrollDelta(100, 400, 90, 130), -26);
});

test('viewport dialog is opt-in, preserves modal primitives and cleans up listeners', async () => {
    const dialog = await source('js/components/ui/dialog/DialogContent.vue');
    const management = await source(
        'js/components/bookings/BookingManagement.vue',
    );
    assert.match(dialog, /viewportScroll: false/);
    assert.match(dialog, /onBeforeUnmount/);
    assert.match(dialog, /rootContext\.open\.value/);
    assert.match(dialog, /onCleanup/);
    assert.match(dialog, /removeEventListener\('resize', updateViewport\)/);
    assert.match(dialog, /prefers-reduced-motion: reduce/);
    assert.match(dialog, /<DialogPortal>/);
    assert.match(dialog, /<DialogOverlay/);
    assert.doesNotMatch(
        dialog,
        /document\.body|overflow\s*=|trapFocus:\s*false|modal:\s*false/,
    );
    assert.match(
        management,
        /<Dialog v-model:open="priceOpen">\s*<DialogContent viewport-scroll>/,
    );
});

test('all approved capabilities fail closed and reviewer never mounts management', async () => {
    const capabilities = await source('js/composables/useAdminCapabilities.ts');
    const show = await source('js/pages/bookings/Show.vue');
    const review = await source('js/components/bookings/BookingReview.vue');
    const flags = {
        canManage: 'manage',
        canReviewBookings: 'review_bookings',
        canOverrideRentalPolicy: 'override_rental_policy',
        canCreateBookings: 'create_bookings',
        canQuoteForAdmin: 'quote_for_admin',
        canManualPriceOnCreate: 'manual_price_on_create',
        canExtendBookings: 'extend_bookings',
    };
    const page = { props: {} };
    const initialize = runInNewContext(
        `${stripTypeScriptTypes(capabilities.replace(/^import[^\n]*\n/gm, '').replace('export function', 'function'))}; useAdminCapabilities;`,
        { computed, usePage: () => page },
    );
    const readFlags = (adminCapabilities) => {
        page.props.adminCapabilities = adminCapabilities;
        const result = initialize();

        return Object.fromEntries(
            Object.keys(flags).map((name) => [name, result[name].value]),
        );
    };
    const denied = Object.fromEntries(
        Object.keys(flags).map((name) => [name, false]),
    );
    assert.deepEqual(readFlags(undefined), denied);
    assert.deepEqual(readFlags(null), denied);
    assert.deepEqual(readFlags({}), denied);

    for (const [name, flag] of Object.entries(flags)) {
        assert.deepEqual(readFlags({ [flag]: true }), {
            ...denied,
            [name]: true,
        });

        for (const value of [false, null, undefined, 0, 1, 'true', {}, []]) {
            assert.deepEqual(
                readFlags({ [flag]: value }),
                denied,
                `${flag} requires literal true`,
            );
        }
    }

    assert.deepEqual(
        readFlags({
            review_bookings: true,
            create_bookings: true,
            quote_for_admin: true,
            manual_price_on_create: true,
            extend_bookings: true,
        }),
        {
            ...denied,
            canReviewBookings: true,
            canCreateBookings: true,
            canQuoteForAdmin: true,
            canManualPriceOnCreate: true,
            canExtendBookings: true,
        },
    );
    assert.ok(
        /canManage\.value\s*\?\s*\(props\.booking as BookingDetail\)\s*:\s*null/.test(
            show,
        ),
        'only manage can supply the management component',
    );
    assert.ok(/<BookingManagement\s+v-if="managedBooking"/.test(show));
    assert.ok(/v-else-if="canReviewBookings"/.test(show));
    assert.ok(/booking\.actions\.complete/.test(review));
    assert.ok(/\/complete`/.test(review));
    assert.ok(/booking\.admin_note/.test(review));
    assert.ok(!/booking\.price|formatMoney|BookingExtension/.test(review));
    assert.ok(
        !/\/cancel|\/customers\/|BookingDetailsEditor|price_snapshots|paymentsSummary|documents/.test(
            review,
        ),
        'review does not expose management-only writes or private sections',
    );
});

test('existing-rental owner exceptions stay explicit while admin creation permits historical dates', async () => {
    const create = await source('js/pages/bookings/Create.vue');
    const management = await source(
        'js/components/bookings/BookingManagement.vue',
    );
    const override = await source(
        'js/components/bookings/RentalPolicyOverride.vue',
    );
    const timeline = await source(
        'js/components/timeline/TimelineBookingSheet.vue',
    );

    for (const page of [create, management, timeline]) {
        assert.ok(/rental_policy_override: false/.test(page));
        assert.ok(/rental_policy_override_reason\.trim\(\)/.test(page));
    }

    assert.ok(
        /v-if="canOverrideRentalPolicy"/.test(management),
        'existing-rental exception remains manage-only',
    );

    for (const page of [create, timeline]) {
        assert.ok(
            !/<RentalPolicyOverride\b/.test(page),
            'admin creation does not require the old owner-exception switch',
        );
        const pickup = [...page.matchAll(/<AdminDateInput\b[\s\S]*?\/>/g)].find(
            ([control]) => /v-model="form\.starts_on"/.test(control),
        );
        assert.ok(pickup, 'admin pickup field exists');
        assert.ok(
            !/\s(?::)?min=/.test(pickup[0]),
            'admin pickup is not clamped to the public tomorrow minimum',
        );
        assert.ok(
            /historical_reason\.trim\(\)/.test(page),
            'historical entry keeps an explicit trimmed reason',
        );
    }

    assert.ok(/type="checkbox"/.test(override));
    assert.ok(/required\s+maxlength="1000"/.test(override));
});

test('numeric CSS removes only browser spinners, preserving accessible numeric controls', async () => {
    const css = await source('css/app.css');
    const workbench = await source(
        'js/components/pricing/PricingWorkbench.vue',
    );
    const presets = await source('js/pages/pricing-presets/Index.vue');
    assert.match(css, /input\[type='number'\]::\-webkit-inner-spin-button/);
    assert.match(css, /-moz-appearance: textfield/);
    assert.match(
        workbench,
        /type="number"\s+min="1"\s+max="100000000"\s+step="1"\s+inputmode="numeric"/,
    );
    assert.match(workbench, /font-size: 16px/);
    assert.match(workbench, /@click="reorder\(index, index - 1\)"/);
    assert.match(workbench, /@click="reorder\(index, index \+ 1\)"/);
    assert.match(presets, /min-w-\[1000px\]/);
});
