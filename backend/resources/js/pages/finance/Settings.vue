<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Plus, Save, Trash2 } from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import FinanceLayout from '@/components/finance/FinanceLayout.vue';
import { useLocale } from '@/composables/useLocale';
import {
    financeCategoryLabels,
    financeExpenseCategories,
    financeIncomeCategories,
} from '@/lib/finance';

type Group = {
    id: number;
    name: string;
    in_owner_balance: boolean;
    owner_share_percent: number;
    color: string | null;
    rows: number;
};
type Row = {
    id: number;
    group_id: number;
    vehicle: {
        id: number;
        name: string;
        code: string;
        type: string;
        active: boolean;
    } | null;
    kind: 'vehicle' | 'general';
    label: string;
    fleet_number: string | null;
    row_color: string | null;
    appraised_value_thb: number | null;
    sold_on: string | null;
    sold_price_thb: number | null;
    entries: number;
    plans: number;
};
type Plan = {
    id: number;
    row_id: number;
    category: string;
    amount_thb: number;
    day_of_month: number;
    starts_on: string;
    ends_on: string | null;
    note: string | null;
};
type PlanForm = {
    finance_asset_id: string;
    category: string;
    amount_thb: string;
    day_of_month: string;
    starts_on: string;
    ends_on: string;
    note: string;
};
type GroupForm = {
    name: string;
    in_owner_balance: boolean;
    owner_share_percent: string;
    color: string;
};
type RowForm = {
    finance_group_id: string;
    kind: 'vehicle' | 'general';
    label: string;
    fleet_number: string;
    row_color: string;
    appraised_value_thb: string;
    sold_on: string;
    sold_price_thb: string;
};

const props = defineProps<{
    groups: Group[];
    rows: Row[];
    recurring: Plan[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Finance', href: '/finance' },
            { title: 'Settings', href: '/finance/settings' },
        ],
    },
});

const { t } = useLocale();
const page = usePage();
const errors = computed(() =>
    Object.values((page.props.errors ?? {}) as Record<string, string>),
);
const busy = ref(false);
const options = {
    preserveScroll: true,
    onStart: () => (busy.value = true),
    onFinish: () => (busy.value = false),
};

// An empty colour means "no colour"; a colour input always needs a value to show.
const NO_COLOR = '#000000';
const text = (value: number | string | null): string =>
    value === null ? '' : String(value);
const numberOrNull = (value: string): number | null =>
    value.trim() === '' ? null : Number(value);
const colorOrNull = (value: string): string | null =>
    value === '' || value === NO_COLOR ? null : value;

// ---- Groups
const groupForms = reactive<Record<number, GroupForm>>({});
const newGroup = reactive<GroupForm>({
    name: '',
    in_owner_balance: false,
    owner_share_percent: '0',
    color: NO_COLOR,
});

function groupForm(group: Group): GroupForm {
    return {
        name: group.name,
        in_owner_balance: group.in_owner_balance,
        owner_share_percent: String(group.owner_share_percent),
        color: group.color ?? NO_COLOR,
    };
}

function groupPayload(form: GroupForm): {
    name: string;
    in_owner_balance: boolean;
    owner_share_percent: number;
    color: string | null;
} {
    return {
        name: form.name,
        in_owner_balance: form.in_owner_balance,
        owner_share_percent: Number(form.owner_share_percent || 0),
        color: colorOrNull(form.color),
    };
}

function saveGroup(group: Group): void {
    router.put(
        `/finance/groups/${group.id}`,
        groupPayload(groupForms[group.id]),
        options,
    );
}

function addGroup(): void {
    router.post('/finance/groups', groupPayload(newGroup), {
        ...options,
        onSuccess: () => {
            Object.assign(newGroup, {
                name: '',
                in_owner_balance: false,
                owner_share_percent: '0',
                color: NO_COLOR,
            });
        },
    });
}

function removeGroup(group: Group): void {
    if (window.confirm(t('Remove the group ":name"?', { name: group.name }))) {
        router.delete(`/finance/groups/${group.id}`, options);
    }
}

// ---- Rows
const rowForms = reactive<Record<number, RowForm>>({});
const newRow = reactive({
    finance_group_id: '',
    kind: 'general' as 'vehicle' | 'general',
    label: '',
});

function rowForm(row: Row): RowForm {
    return {
        finance_group_id: String(row.group_id),
        kind: row.kind,
        label: row.label,
        fleet_number: row.fleet_number ?? '',
        row_color: row.row_color ?? NO_COLOR,
        appraised_value_thb: text(row.appraised_value_thb),
        sold_on: row.sold_on ?? '',
        sold_price_thb: text(row.sold_price_thb),
    };
}

function saveRow(row: Row): void {
    const form = rowForms[row.id];
    router.put(
        `/finance/rows/${row.id}`,
        {
            finance_group_id: Number(form.finance_group_id),
            kind: form.kind,
            label: form.label,
            fleet_number: form.fleet_number.trim() || null,
            row_color: colorOrNull(form.row_color),
            appraised_value_thb: numberOrNull(form.appraised_value_thb),
            sold_on: form.sold_on || null,
            sold_price_thb: numberOrNull(form.sold_price_thb),
        },
        options,
    );
}

function moveRow(row: Row, step: -1 | 1): void {
    router.post(`/finance/rows/${row.id}/move`, { step }, options);
}

function removeRow(row: Row): void {
    if (window.confirm(t('Remove the row ":name"?', { name: row.label }))) {
        router.delete(`/finance/rows/${row.id}`, options);
    }
}

function addRow(): void {
    router.post(
        '/finance/rows',
        {
            finance_group_id: Number(newRow.finance_group_id),
            kind: newRow.kind,
            label: newRow.label,
        },
        {
            ...options,
            onSuccess: () => {
                newRow.label = '';
            },
        },
    );
}

// ---- Monthly payments (instalments and other repeats)
const planForms = reactive<Record<number, PlanForm>>({});
const today = new Date().toLocaleDateString('en-CA');
const blankPlan = (): PlanForm => ({
    finance_asset_id: String(props.rows[0]?.id ?? ''),
    category: 'instalment',
    amount_thb: '',
    day_of_month: '1',
    starts_on: today,
    ends_on: '',
    note: '',
});
const newPlan = reactive<PlanForm>(blankPlan());
const categoryOptions = computed(() => [
    {
        label: t('Expenses'),
        items: financeExpenseCategories.map((value) => ({
            value,
            label: t(financeCategoryLabels[value]),
        })),
    },
    {
        label: t('Income'),
        items: financeIncomeCategories.map((value) => ({
            value,
            label: t(financeCategoryLabels[value]),
        })),
    },
]);

function planForm(plan: Plan): PlanForm {
    return {
        finance_asset_id: String(plan.row_id),
        category: plan.category,
        amount_thb: String(plan.amount_thb),
        day_of_month: String(plan.day_of_month),
        starts_on: plan.starts_on,
        ends_on: plan.ends_on ?? '',
        note: plan.note ?? '',
    };
}

function planPayload(form: PlanForm): {
    finance_asset_id: number;
    category: string;
    amount_thb: number;
    day_of_month: number;
    starts_on: string;
    ends_on: string | null;
    note: string | null;
} {
    return {
        finance_asset_id: Number(form.finance_asset_id),
        category: form.category,
        amount_thb: Number(form.amount_thb),
        day_of_month: Number(form.day_of_month),
        starts_on: form.starts_on,
        ends_on: form.ends_on || null,
        note: form.note.trim() || null,
    };
}

function savePlan(plan: Plan): void {
    router.put(
        `/finance/recurring/${plan.id}`,
        planPayload(planForms[plan.id]),
        options,
    );
}

function addPlan(): void {
    router.post('/finance/recurring', planPayload(newPlan), {
        ...options,
        onSuccess: () => Object.assign(newPlan, blankPlan()),
    });
}

function removePlan(plan: Plan): void {
    if (
        window.confirm(
            t('Stop this monthly payment? Amounts already added stay.'),
        )
    ) {
        router.delete(`/finance/recurring/${plan.id}`, options);
    }
}

// Keep the forms in step with what the server sends back after every save.
watch(
    () => [props.groups, props.rows, props.recurring] as const,
    () => {
        for (const plan of props.recurring) {
            planForms[plan.id] = planForm(plan);
        }

        if (
            !props.rows.some(
                (row) => String(row.id) === newPlan.finance_asset_id,
            )
        ) {
            newPlan.finance_asset_id = String(props.rows[0]?.id ?? '');
        }

        for (const group of props.groups) {
            groupForms[group.id] = groupForm(group);
        }

        for (const row of props.rows) {
            rowForms[row.id] = rowForm(row);
        }

        if (
            !props.groups.some(
                (group) => String(group.id) === newRow.finance_group_id,
            )
        ) {
            newRow.finance_group_id = String(props.groups[0]?.id ?? '');
        }
    },
    { immediate: true },
);

const sections = computed(() =>
    props.groups.map((group) => ({
        group,
        rows: props.rows.filter((row) => row.group_id === group.id),
    })),
);
</script>

<template>
    <Head :title="t('Finance settings')" />

    <FinanceLayout :title="t('Finance settings')">
        <div v-if="errors.length" class="fin-card fin-error" role="alert">
            <p v-for="error in errors" :key="error">{{ t(error) }}</p>
        </div>

        <section class="fin-card" data-finance-groups>
            <h2>
                {{ t('Groups') }}
                <small>{{
                    t(
                        'Only groups counted in your balance appear under “My balance”. Partner bikes go to their own group.',
                    )
                }}</small>
            </h2>

            <div class="fin-settings-list">
                <form
                    v-for="group in groups"
                    :key="group.id"
                    class="fin-form fin-settings-item"
                    :data-finance-group="group.id"
                    @submit.prevent="saveGroup(group)"
                >
                    <template v-if="groupForms[group.id]">
                        <label class="fin-grow">
                            {{ t('Name') }}
                            <input
                                v-model="groupForms[group.id].name"
                                required
                                maxlength="80"
                            />
                        </label>
                        <label>
                            {{ t('Colour') }}
                            <input
                                v-model="groupForms[group.id].color"
                                type="color"
                            />
                        </label>
                        <label class="fin-check">
                            <input
                                v-model="groupForms[group.id].in_owner_balance"
                                type="checkbox"
                            />
                            {{ t('Count in my balance') }}
                        </label>
                        <label>
                            {{ t('My share, %') }}
                            <input
                                v-model="
                                    groupForms[group.id].owner_share_percent
                                "
                                type="number"
                                min="0"
                                max="100"
                                class="fin-short"
                                :disabled="
                                    !groupForms[group.id].in_owner_balance
                                "
                            />
                        </label>
                        <span class="fin-count">{{
                            t('Rows: :count', { count: group.rows })
                        }}</span>
                        <button
                            type="submit"
                            class="fin-button"
                            :disabled="busy"
                        >
                            <Save />{{ t('Save') }}
                        </button>
                        <button
                            v-if="group.rows === 0 && groups.length > 1"
                            type="button"
                            class="fin-button"
                            :disabled="busy"
                            :aria-label="t('Remove')"
                            @click="removeGroup(group)"
                        >
                            <Trash2 />
                        </button>
                    </template>
                </form>

                <form
                    class="fin-form fin-settings-item fin-settings-new"
                    data-finance-group-new
                    @submit.prevent="addGroup"
                >
                    <label class="fin-grow">
                        {{ t('New group') }}
                        <input
                            v-model="newGroup.name"
                            required
                            maxlength="80"
                            :placeholder="t('For example: partner bikes')"
                        />
                    </label>
                    <label>
                        {{ t('Colour') }}
                        <input v-model="newGroup.color" type="color" />
                    </label>
                    <label class="fin-check">
                        <input
                            v-model="newGroup.in_owner_balance"
                            type="checkbox"
                        />
                        {{ t('Count in my balance') }}
                    </label>
                    <label>
                        {{ t('My share, %') }}
                        <input
                            v-model="newGroup.owner_share_percent"
                            type="number"
                            min="0"
                            max="100"
                            class="fin-short"
                            :disabled="!newGroup.in_owner_balance"
                        />
                    </label>
                    <button type="submit" class="fin-button" :disabled="busy">
                        <Plus />{{ t('Add group') }}
                    </button>
                </form>
            </div>
        </section>

        <section class="fin-card" data-finance-rows>
            <h2>
                {{ t('Sheet rows') }}
                <small>{{
                    t(
                        'Every fleet vehicle has a row. Add rows for sold bikes, cars outside the bot and general costs (EXTRA).',
                    )
                }}</small>
            </h2>

            <div
                v-for="section in sections"
                :key="section.group.id"
                class="fin-settings-section"
            >
                <h3>
                    <i
                        v-if="section.group.color"
                        :style="{ background: section.group.color }"
                    />
                    {{ section.group.name }}
                </h3>
                <p v-if="!section.rows.length" class="fin-note">
                    {{ t('No rows in this group yet.') }}
                </p>

                <form
                    v-for="(row, index) in section.rows"
                    :key="row.id"
                    class="fin-form fin-settings-item"
                    :data-finance-row="row.id"
                    @submit.prevent="saveRow(row)"
                >
                    <template v-if="rowForms[row.id]">
                        <div class="fin-order">
                            <button
                                type="button"
                                class="fin-button"
                                :disabled="busy || index === 0"
                                :aria-label="t('Move up')"
                                @click="moveRow(row, -1)"
                            >
                                <ArrowUp />
                            </button>
                            <button
                                type="button"
                                class="fin-button"
                                :disabled="
                                    busy || index === section.rows.length - 1
                                "
                                :aria-label="t('Move down')"
                                @click="moveRow(row, 1)"
                            >
                                <ArrowDown />
                            </button>
                        </div>
                        <label class="fin-grow">
                            {{
                                row.vehicle
                                    ? t('Fleet vehicle: :name', {
                                          name: row.vehicle.name,
                                      })
                                    : row.kind === 'general'
                                      ? t('General row')
                                      : t('Bike outside the fleet')
                            }}
                            <input
                                v-model="rowForms[row.id].label"
                                required
                                maxlength="120"
                            />
                        </label>
                        <label>
                            №
                            <input
                                v-model="rowForms[row.id].fleet_number"
                                maxlength="16"
                                class="fin-short"
                            />
                        </label>
                        <label>
                            {{ t('Colour') }}
                            <input
                                v-model="rowForms[row.id].row_color"
                                type="color"
                            />
                        </label>
                        <label>
                            {{ t('Group') }}
                            <select v-model="rowForms[row.id].finance_group_id">
                                <option
                                    v-for="group in groups"
                                    :key="group.id"
                                    :value="String(group.id)"
                                >
                                    {{ group.name }}
                                </option>
                            </select>
                        </label>
                        <template v-if="row.kind === 'vehicle'">
                            <label>
                                {{ t('Appraised value') }}
                                <input
                                    v-model="
                                        rowForms[row.id].appraised_value_thb
                                    "
                                    type="number"
                                    min="0"
                                    class="fin-mid"
                                />
                            </label>
                            <label>
                                {{ t('Sold on') }}
                                <input
                                    v-model="rowForms[row.id].sold_on"
                                    type="date"
                                />
                            </label>
                            <label>
                                {{ t('Sold for') }}
                                <input
                                    v-model="rowForms[row.id].sold_price_thb"
                                    type="number"
                                    min="0"
                                    class="fin-mid"
                                />
                            </label>
                        </template>
                        <button
                            type="submit"
                            class="fin-button"
                            :disabled="busy"
                        >
                            <Save />{{ t('Save') }}
                        </button>
                        <button
                            v-if="
                                !row.vehicle &&
                                row.entries === 0 &&
                                row.plans === 0
                            "
                            type="button"
                            class="fin-button"
                            :disabled="busy"
                            :aria-label="t('Remove')"
                            @click="removeRow(row)"
                        >
                            <Trash2 />
                        </button>
                    </template>
                </form>
            </div>

            <form
                class="fin-form fin-settings-item fin-settings-new"
                data-finance-row-new
                @submit.prevent="addRow"
            >
                <label class="fin-grow">
                    {{ t('New row') }}
                    <input
                        v-model="newRow.label"
                        required
                        maxlength="120"
                        :placeholder="
                            t('For example: EXTRA or GPX Legend SOLD')
                        "
                    />
                </label>
                <label>
                    {{ t('Kind') }}
                    <select v-model="newRow.kind">
                        <option value="general">
                            {{ t('General row (EXTRA)') }}
                        </option>
                        <option value="vehicle">
                            {{ t('Bike outside the fleet') }}
                        </option>
                    </select>
                </label>
                <label>
                    {{ t('Group') }}
                    <select v-model="newRow.finance_group_id">
                        <option
                            v-for="group in groups"
                            :key="group.id"
                            :value="String(group.id)"
                        >
                            {{ group.name }}
                        </option>
                    </select>
                </label>
                <button type="submit" class="fin-button" :disabled="busy">
                    <Plus />{{ t('Add row') }}
                </button>
            </form>
        </section>

        <section class="fin-card" data-finance-recurring>
            <h2>
                {{ t('Monthly payments') }}
                <small>{{
                    t(
                        'Instalments and other amounts that repeat every month. On its day the payment is added to the row by itself. Earlier months are not filled in: type them or import them.',
                    )
                }}</small>
            </h2>

            <div class="fin-settings-list">
                <p v-if="!recurring.length" class="fin-note">
                    {{ t('No monthly payments yet.') }}
                </p>
                <form
                    v-for="plan in recurring"
                    :key="plan.id"
                    class="fin-form fin-settings-item"
                    :data-finance-plan="plan.id"
                    @submit.prevent="savePlan(plan)"
                >
                    <template v-if="planForms[plan.id]">
                        <label class="fin-grow">
                            {{ t('Row') }}
                            <select
                                v-model="planForms[plan.id].finance_asset_id"
                            >
                                <option
                                    v-for="row in rows"
                                    :key="row.id"
                                    :value="String(row.id)"
                                >
                                    {{ row.label }}
                                </option>
                            </select>
                        </label>
                        <label>
                            {{ t('Category') }}
                            <select v-model="planForms[plan.id].category">
                                <optgroup
                                    v-for="option in categoryOptions"
                                    :key="option.label"
                                    :label="option.label"
                                >
                                    <option
                                        v-for="item in option.items"
                                        :key="item.value"
                                        :value="item.value"
                                    >
                                        {{ item.label }}
                                    </option>
                                </optgroup>
                            </select>
                        </label>
                        <label>
                            {{ t('Amount, THB') }}
                            <input
                                v-model="planForms[plan.id].amount_thb"
                                type="number"
                                min="1"
                                required
                                class="fin-mid"
                            />
                        </label>
                        <label>
                            {{ t('Day of month') }}
                            <input
                                v-model="planForms[plan.id].day_of_month"
                                type="number"
                                min="1"
                                max="31"
                                required
                                class="fin-short"
                            />
                        </label>
                        <label>
                            {{ t('From') }}
                            <input
                                v-model="planForms[plan.id].starts_on"
                                type="date"
                                required
                            />
                        </label>
                        <label>
                            {{ t('Until (optional)') }}
                            <input
                                v-model="planForms[plan.id].ends_on"
                                type="date"
                            />
                        </label>
                        <label class="fin-grow">
                            {{ t('Note') }}
                            <input
                                v-model="planForms[plan.id].note"
                                maxlength="500"
                            />
                        </label>
                        <button
                            type="submit"
                            class="fin-button"
                            :disabled="busy"
                        >
                            <Save />{{ t('Save') }}
                        </button>
                        <button
                            type="button"
                            class="fin-button"
                            :disabled="busy"
                            :aria-label="t('Remove')"
                            @click="removePlan(plan)"
                        >
                            <Trash2 />
                        </button>
                    </template>
                </form>

                <form
                    v-if="rows.length"
                    class="fin-form fin-settings-item fin-settings-new"
                    data-finance-plan-new
                    @submit.prevent="addPlan"
                >
                    <label class="fin-grow">
                        {{ t('Row') }}
                        <select v-model="newPlan.finance_asset_id">
                            <option
                                v-for="row in rows"
                                :key="row.id"
                                :value="String(row.id)"
                            >
                                {{ row.label }}
                            </option>
                        </select>
                    </label>
                    <label>
                        {{ t('Category') }}
                        <select v-model="newPlan.category">
                            <optgroup
                                v-for="option in categoryOptions"
                                :key="option.label"
                                :label="option.label"
                            >
                                <option
                                    v-for="item in option.items"
                                    :key="item.value"
                                    :value="item.value"
                                >
                                    {{ item.label }}
                                </option>
                            </optgroup>
                        </select>
                    </label>
                    <label>
                        {{ t('Amount, THB') }}
                        <input
                            v-model="newPlan.amount_thb"
                            type="number"
                            min="1"
                            required
                            class="fin-mid"
                        />
                    </label>
                    <label>
                        {{ t('Day of month') }}
                        <input
                            v-model="newPlan.day_of_month"
                            type="number"
                            min="1"
                            max="31"
                            required
                            class="fin-short"
                        />
                    </label>
                    <label>
                        {{ t('From') }}
                        <input
                            v-model="newPlan.starts_on"
                            type="date"
                            required
                        />
                    </label>
                    <label>
                        {{ t('Until (optional)') }}
                        <input v-model="newPlan.ends_on" type="date" />
                    </label>
                    <label class="fin-grow">
                        {{ t('Note') }}
                        <input v-model="newPlan.note" maxlength="500" />
                    </label>
                    <button type="submit" class="fin-button" :disabled="busy">
                        <Plus />{{ t('Add monthly payment') }}
                    </button>
                </form>
            </div>
        </section>

        <p class="fin-note">
            {{
                t(
                    'Every change here is written to the audit log with your name. Importing the Excel history comes in the next stage.',
                )
            }}
        </p>
    </FinanceLayout>
</template>

<style scoped>
.fin-settings-list {
    display: grid;
    gap: 8px;
}
.fin-settings-item {
    border-bottom: 1px solid var(--fin-line);
    padding: 10px 0;
}
.fin-settings-new {
    border-bottom: 0;
}
.fin-settings-section h3 {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 14px 0 4px;
    font-size: 15px;
    font-weight: 700;
}
.fin-settings-section h3 i {
    width: 12px;
    height: 12px;
    border-radius: 3px;
}
.fin-form select {
    height: 36px;
    border: 1px solid var(--fin-line);
    border-radius: 8px;
    background: var(--fin-card);
    padding: 0 8px;
    color: var(--fin-text);
    font-size: 14px;
}
.fin-form input[type='color'] {
    width: 44px;
    padding: 2px 4px;
}
.fin-form .fin-check {
    display: flex;
    align-items: center;
    gap: 6px;
    height: 36px;
    color: var(--fin-text);
    font-size: 14px;
}
.fin-form .fin-check input {
    width: 18px;
    height: 18px;
}
.fin-short {
    width: 72px;
}
.fin-mid {
    width: 110px;
}
.fin-count {
    align-self: center;
    color: var(--fin-muted);
    font-size: 13px;
}
.fin-order {
    display: flex;
    gap: 4px;
}
.fin-order .fin-button {
    padding: 6px;
}
.fin-error p {
    margin: 0;
}
</style>
