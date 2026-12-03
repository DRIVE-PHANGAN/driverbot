import assert from 'node:assert/strict';
import { readFile, stat } from 'node:fs/promises';
import test from 'node:test';

const read = (path) =>
    readFile(new URL(`../../${path}`, import.meta.url), 'utf8');

test('provider controls use explicit server flags, official local asset and CSRF POST linking', async () => {
    const provider = await read(
        'resources/views/website/partials/customer-providers.blade.php',
    );
    assert.match(provider, /\(\$provider\['enabled'\] \?\? false\) === true/);
    assert.match(
        provider,
        /method="post" action="\{\{ \$provider\['link_url'\] \}\}">@csrf/,
    );
    assert.match(provider, /type="button" disabled/);
    assert.match(provider, /src="\/website\/auth\/google-g\.png"/);
    assert.doesNotMatch(
        provider,
        /<svg|href="#"|accounts\.google\.com|oauth\.telegram\.org/,
    );
    const officialImage = await stat(
        new URL('../../public/website/auth/google-g.png', import.meta.url),
    );
    assert.ok(officialImage.size > 0 && officialImage.size < 65536);
});

test('account actions are explicit POSTs and claim requires both server eligibility and URL', async () => {
    const account = await read(
        'resources/views/website/customer-account.blade.php',
    );
    const claim = await read(
        'resources/views/website/partials/customer-claim.blade.php',
    );
    assert.match(
        account,
        /method="post" action="\{\{ \$accountLinks\['logout'\] \}\}">@csrf/,
    );
    assert.match(
        account,
        /method="post" action="\{\{ \$accountLinks\['revoke'\] \}\}">@csrf/,
    );
    assert.match(claim, /\(\$booking\['can_claim'\] \?\? false\) === true/);
    assert.match(claim, /!empty\(\$booking\['claim_url'\]\)/);
    assert.match(claim, /@csrf/);
    assert.doesNotMatch(
        account,
        /admin_note|contact_snapshot|customer_id|identity_subject/,
    );
});

test('auth remains optional with guest paths and generic errors', async () => {
    const login = await read(
        'resources/views/website/customer-login.blade.php',
    );
    assert.match(login, /\$a\('failed'\)/);
    assert.match(login, /customer-guest-path/);
    assert.match(login, /\$navigation\['scooters'\]/);
    assert.match(login, /\$navigation\['cars'\]/);
    assert.doesNotMatch(login, /\{\{\s*\$authError\s*\}\}/);

    for (const locale of ['en', 'ru', 'uk']) {
        const copy = await read(`lang/${locale}/customer_auth.php`);
        assert.match(copy, /'providers_unavailable'/);
        assert.match(copy, /'guest_heading'/);
        assert.match(copy, /'revoke_help'/);
    }
});

test('provider motion and focus are accessible, fonts and official artwork stay local', async () => {
    const css = await read('resources/css/auth.css');
    assert.match(css, /350ms/);
    assert.match(css, /prefers-reduced-motion: reduce/);
    assert.match(css, /:focus-visible/);
    assert.match(css, /GoogleSans-Medium-latin\.woff2/);
    assert.match(css, /GoogleSans-Medium-cyrillic\.woff2/);
    assert.doesNotMatch(css, /url\(['"]?https?:/);
});

test('closed requests never promise sending or saving, while navigation remains available', async () => {
    const access = await read(
        'resources/views/website/partials/customer-access.blade.php',
    );
    const login = await read(
        'resources/views/website/customer-login.blade.php',
    );

    for (const source of [access, login]) {
        assert.match(
            source,
            /\(\$website\['accepting_requests'\] \?\? false\) === true/,
        );
    }

    assert.match(
        access,
        /\$acceptingRequests \? 'booking_account_linked' : 'booking_account_available'/,
    );
    assert.match(
        access,
        /\$acceptingRequests \? 'booking_guest_allowed' : 'booking_guest_browse'/,
    );
    assert.match(
        login,
        /\$acceptingRequests \? 'guest_body' : 'guest_browse_body'/,
    );
    assert.match(login, /\$navigation\['scooters'\]/);
    assert.match(login, /\$navigation\['cars'\]/);

    for (const locale of ['en', 'ru', 'uk']) {
        const copy = await read(`lang/${locale}/customer_auth.php`);
        assert.match(copy, /'booking_account_available'/);
        assert.match(copy, /'booking_guest_browse'/);
        assert.match(copy, /'guest_browse_body'/);
    }
});
