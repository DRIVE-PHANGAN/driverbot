import test from 'node:test';
import assert from 'node:assert/strict';
import { calendarState, applyCalendarResponse } from '../../resources/js/website/calendarState.ts';

test('inline calendar and popup share one date-only cache per input pair', () => {
    const owner = {};
    assert.equal(calendarState(owner), calendarState(owner));
    assert.notEqual(calendarState(owner), calendarState({}));
    const state = calendarState(owner);
    let changed = 0;
    state.subscribers.add(() => changed++);
    applyCalendarResponse(state,'2026-11-01','2026-11-03',[{ starts_on:'2026-11-01', ends_on:'2026-11-03' }],{'2026-11-02':'low'},1);
    assert.equal(changed,1);
    assert.deepEqual(state.busy,[{starts_on:'2026-11-01',ends_on:'2026-11-03'}]);
    applyCalendarResponse(state,'2026-11-02','2026-11-02',[],{'2026-11-02':'high'},2);
    assert.deepEqual(state.busy,[{starts_on:'2026-11-01',ends_on:'2026-11-01'},{starts_on:'2026-11-03',ends_on:'2026-11-03'}]);
    assert.equal(state.seasons['2026-11-02'],'high');
});

test('late overlapping responses cannot overwrite fresh free/busy or seasons', () => {
    const state = calendarState({});
    applyCalendarResponse(state,'2026-12-31','2027-01-01',[],{'2026-12-31':'low','2027-01-01':'high'},8);
    applyCalendarResponse(state,'2026-12-30','2027-01-02',[{starts_on:'2026-12-30',ends_on:'2027-01-02'}],{'2026-12-31':'middle'},7);
    assert.equal(state.days.get('2026-12-31').busy,false);
    assert.equal(state.seasons['2026-12-31'],'low');
    assert.equal(state.seasons['2027-01-01'],'high');
    assert.equal(state.days.get('2026-12-30').busy,true);
    assert.equal(state.days.get('2027-01-02').busy,true);
});
