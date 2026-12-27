import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const source = (path) =>
    readFile(new URL(`../../resources/${path}`, import.meta.url), 'utf8');

test('operators see Timeline in the sidebar next to Bookings', async () => {
    const sidebar = await source('js/components/AppSidebar.vue');

    assert.match(
        sidebar,
        /canViewTimeline\.value && item\.href === '\/timeline'/,
    );
});

test('timeline keeps owner-only controls behind manage', async () => {
    const page = await source('js/pages/timeline/Index.vue');

    for (const marker of [
        /<Button v-if="canManage" variant="outline" as-child>\s*<Link\s+href="\/settings\/appearance#timeline-colors"/,
        /v-if="canManage"\s+type="button"[\s\S]{0,200}data-maintenance-mode/,
        /v-if="canManage"\s+:href="`\/vehicles\/\$\{row\.id\}\/edit`"/,
        /v-else-if="canManage"[\s\S]{0,2000}@click="openMaintenance\(row, occupancy\)"/,
        /data-maintenance-readonly/,
    ]) {
        assert.match(page, marker);
    }

    assert.equal((page.match(/:can-edit="canManage"/g) ?? []).length, 2);
    assert.match(
        page,
        /function openMaintenance\([\s\S]{0,120}if \(!canManage\.value\) \{\s+return;/,
    );
});

test('vehicle info hides the edit link when editing is not allowed', async () => {
    const info = await source('js/components/timeline/TimelineVehicleInfo.vue');

    assert.match(info, /canEdit: true/);
    assert.match(
        info,
        /v-if="canEdit"\s+:href="`\/vehicles\/\$\{vehicle\.id\}\/edit`"/,
    );
});
