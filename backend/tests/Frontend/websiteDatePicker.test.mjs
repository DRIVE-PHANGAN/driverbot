import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { calendarKeyboardTarget } from '../../resources/js/website/domain.ts';
const picker = await readFile(
    new URL('../../resources/js/website/datePicker.ts', import.meta.url),
    'utf8',
);
const card = await readFile(
    new URL(
        '../../resources/views/website/partials/card.blade.php',
        import.meta.url,
    ),
    'utf8',
);

test('custom date UI hides but retains ISO inputs and stops native validation popups', () => {
    assert.match(picker, /input\.hidden = true/);
    assert.match(picker, /button\.type = 'button'/);
    assert.match(picker, /calendarDateLabel\(input\.value, locale\)/);
    assert.match(picker, /input\.addEventListener\('invalid'/);
    assert.match(picker, /event\.preventDefault\(\)/);
    assert.match(picker, /aria-haspopup/);
    // Native top-layer modal supersedes the old focusout/pointerdown popover.
    assert.match(picker, /popup\.showModal\(\)/);
    assert.match(picker, /popup\.addEventListener\('cancel'/);
    assert.match(picker, /prefers-reduced-motion/);
});

test('card titles use structured values without parsing instance names; full name remains accessible', () => {
    assert.match(card, /\$vehicle\['model'\]/);
    assert.match(card, /\$presentation\['title'\]/);
    assert.match(card, /aria-label="\{\{ \$vehicle\['name'\] \}\}"/);
    assert.match(card, /title="\{\{ \$vehicle\['name'\] \}\}"/);
    assert.doesNotMatch(card, /card-instance-name|card-focus-name/);
    assert.doesNotMatch(card, /explode\(|preg_match\(/);
});

test('calendar keyboard targets clamp month ends and preserve UTC date semantics', () => {
    assert.deepEqual(calendarKeyboardTarget('2026-11-10', 'Home'), {
        day: '2026-11-09',
        direction: 1,
    });
    assert.deepEqual(calendarKeyboardTarget('2026-11-10', 'End'), {
        day: '2026-11-15',
        direction: -1,
    });
    assert.deepEqual(calendarKeyboardTarget('2026-03-31', 'PageUp'), {
        day: '2026-02-28',
        direction: -1,
    });
    assert.deepEqual(calendarKeyboardTarget('2028-03-31', 'PageUp'), {
        day: '2028-02-29',
        direction: -1,
    });
    assert.deepEqual(calendarKeyboardTarget('2026-12-31', 'PageDown'), {
        day: '2027-01-31',
        direction: 1,
    });
    assert.deepEqual(calendarKeyboardTarget('2026-11-10', 'ArrowDown'), {
        day: '2026-11-17',
        direction: 1,
    });
    assert.equal(calendarKeyboardTarget('2026-11-31', 'ArrowDown'), null);
    assert.equal(calendarKeyboardTarget('2026-11-10', 'Escape'), null);
});
