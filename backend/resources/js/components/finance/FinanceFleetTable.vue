<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ChevronDown, Plus, Trash2 } from '@lucide/vue';
import { reactive, ref } from 'vue';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useLocale } from '@/composables/useLocale';
import { formatDate } from '@/lib/bookings';
import {
    financeCategoryLabels,
    financeMoney,
    financePlain,
} from '@/lib/finance';

export type ServiceRecord = {
    id: number;
    date: string;
    description: string;
    category: string;
    cost: number;
};

export type VehicleRow = {
    id: number;
    name: string;
    code: string;
    icon_url: string | null;
    type: string;
    is_active: boolean;
    revenue: number;
    upcoming_revenue: number;
    rented_days: number;
    bookings: number;
    maintenance_days: number;
    incidents: number;
    utilization: number;
    average_per_day: number;
    service_cost: number;
    net: number;
    purchase_price: number | null;
    purchased_on: string | null;
    purchased_in_period: boolean;
    lifetime_revenue: number;
    lifetime_service_cost: number;
    payback: number | null;
    service_records: ServiceRecord[];
};

const props = defineProps<{
    vehicles: VehicleRow[];
    totals: {
        revenue: number;
        service_cost: number;
        purchase_total: number;
        payback: number | null;
    };
    today: string;
}>();

const { t, locale } = useLocale();
const { canDeleteRecords } = useAdminCapabilities();

const money = (value: number): string => financeMoney(value, locale.value);
const plain = (value: number): string => financePlain(value, locale.value);

function paybackTone(payback: number): string {
    if (payback >= 100) {
        return 'income';
    }

    return payback >= 50 ? 'warm' : 'accent';
}

// ---- Vehicle drill-in
const openId = ref<number | null>(null);
const purchase = reactive({ price: '', date: '' });
const service = reactive({ date: '', description: '', cost: '' });
const formErrors = ref<Record<string, string>>({});
const saving = ref(false);

function toggle(vehicle: VehicleRow): void {
    formErrors.value = {};

    if (openId.value === vehicle.id) {
        openId.value = null;

        return;
    }

    openId.value = vehicle.id;
    purchase.price =
        vehicle.purchase_price === null ? '' : String(vehicle.purchase_price);
    purchase.date = vehicle.purchased_on ?? '';
    service.date = props.today;
    service.description = '';
    service.cost = '';
}

const requestOptions = {
    preserveScroll: true,
    preserveState: true,
    onStart: () => {
        saving.value = true;
        formErrors.value = {};
    },
    onError: (errors: Record<string, string>) => {
        formErrors.value = errors;
    },
    onFinish: () => {
        saving.value = false;
    },
};

function savePurchase(vehicle: VehicleRow): void {
    router.put(
        `/finance/vehicles/${vehicle.id}/purchase`,
        {
            purchase_price_thb:
                purchase.price === '' ? null : Number(purchase.price),
            purchased_on: purchase.date === '' ? null : purchase.date,
        },
        requestOptions,
    );
}

function addService(vehicle: VehicleRow): void {
    router.post(
        `/finance/vehicles/${vehicle.id}/service-records`,
        {
            performed_on: service.date,
            description: service.description,
            cost_thb: service.cost === '' ? null : Number(service.cost),
        },
        {
            ...requestOptions,
            onSuccess: () => {
                service.description = '';
                service.cost = '';
            },
        },
    );
}

function removeService(record: ServiceRecord): void {
    if (!window.confirm(t('Delete this service record?'))) {
        return;
    }

    router.delete(`/finance/entries/${record.id}`, requestOptions);
}
</script>

<template>
    <section class="fin-card fin-wide" data-finance-vehicles>
        <h2>
            {{ t('Fleet') }}
            <small>{{ t('purchase · income · service') }}</small>
        </h2>
        <div class="fin-table">
            <div class="fin-row fin-head">
                <span>{{ t('Vehicle') }}</span>
                <span>{{ t('Purchase') }}</span>
                <span>{{ t('Income') }}</span>
                <span>{{ t('Service') }}</span>
                <span>{{ t('Net result') }}</span>
                <span>{{ t('Payback') }}</span>
            </div>
            <template v-for="vehicle in vehicles" :key="vehicle.id">
                <button
                    type="button"
                    class="fin-row fin-vehicle"
                    :class="{
                        'fin-inactive': !vehicle.is_active,
                        'fin-open': openId === vehicle.id,
                    }"
                    :aria-expanded="openId === vehicle.id"
                    :data-finance-vehicle="vehicle.id"
                    @click="toggle(vehicle)"
                >
                    <span class="fin-name">
                        <i
                            v-if="vehicle.icon_url"
                            class="vehicle-icon-glow vehicle-icon-glow--grow-right fin-icon"
                            ><img :src="vehicle.icon_url" alt="" loading="lazy"
                        /></i>
                        <b v-else />
                        <span
                            >{{ vehicle.name
                            }}<small>{{ vehicle.code }}</small></span
                        >
                        <ChevronDown class="fin-chevron" />
                    </span>
                    <span :data-label="t('Purchase')">{{
                        vehicle.purchase_price === null
                            ? '—'
                            : plain(vehicle.purchase_price)
                    }}</span>
                    <span :data-label="t('Income')" class="fin-income">{{
                        plain(vehicle.revenue)
                    }}</span>
                    <span :data-label="t('Service')" class="fin-expense">{{
                        plain(vehicle.service_cost)
                    }}</span>
                    <span
                        :data-label="t('Net result')"
                        :class="vehicle.net < 0 ? 'fin-expense' : 'fin-income'"
                        >{{ plain(vehicle.net) }}</span
                    >
                    <span :data-label="t('Payback')" class="fin-payback">
                        <template v-if="vehicle.payback !== null">
                            <span class="fin-bar"
                                ><i
                                    :class="`fin-bg-${paybackTone(vehicle.payback)}`"
                                    :style="{
                                        width: `${Math.min(100, vehicle.payback)}%`,
                                    }"
                            /></span>
                            <em>{{
                                vehicle.payback >= 100
                                    ? t('paid off')
                                    : `${Math.round(vehicle.payback)}%`
                            }}</em>
                        </template>
                        <em v-else>{{ t('not set') }}</em>
                    </span>
                </button>

                <div
                    v-if="openId === vehicle.id"
                    class="fin-detail"
                    data-finance-detail
                >
                    <dl class="fin-facts">
                        <div>
                            <dt>{{ t('Rental days') }}</dt>
                            <dd>{{ vehicle.rented_days }}</dd>
                        </div>
                        <div>
                            <dt>{{ t('Utilisation') }}</dt>
                            <dd>{{ vehicle.utilization }}%</dd>
                        </div>
                        <div>
                            <dt>{{ t('Per day') }}</dt>
                            <dd>{{ money(vehicle.average_per_day) }}</dd>
                        </div>
                        <div>
                            <dt>{{ t('Bookings') }}</dt>
                            <dd>{{ vehicle.bookings }}</dd>
                        </div>
                        <div>
                            <dt>{{ t('Income for all time') }}</dt>
                            <dd class="fin-income">
                                {{ money(vehicle.lifetime_revenue) }}
                            </dd>
                        </div>
                        <div>
                            <dt>{{ t('Service for all time') }}</dt>
                            <dd class="fin-expense">
                                {{ money(vehicle.lifetime_service_cost) }}
                            </dd>
                        </div>
                    </dl>

                    <form
                        class="fin-form"
                        @submit.prevent="savePurchase(vehicle)"
                    >
                        <label>
                            {{ t('Purchase price, THB') }}
                            <input
                                v-model="purchase.price"
                                type="number"
                                min="0"
                                step="1"
                                inputmode="numeric"
                                data-finance-purchase-price
                            />
                        </label>
                        <label>
                            {{ t('Purchase date') }}
                            <input v-model="purchase.date" type="date" />
                        </label>
                        <button
                            type="submit"
                            class="fin-button"
                            :disabled="saving"
                        >
                            {{ t('Save purchase') }}
                        </button>
                    </form>

                    <h3>{{ t('Service history') }}</h3>
                    <ul
                        v-if="vehicle.service_records.length"
                        class="fin-history"
                    >
                        <li
                            v-for="record in vehicle.service_records"
                            :key="record.id"
                        >
                            <time>{{ formatDate(record.date) }}</time>
                            <span>{{
                                record.description ||
                                t(
                                    financeCategoryLabels[record.category] ??
                                        record.category,
                                )
                            }}</span>
                            <strong class="fin-expense">{{
                                money(record.cost)
                            }}</strong>
                            <button
                                v-if="canDeleteRecords"
                                type="button"
                                :title="t('Delete')"
                                :disabled="saving"
                                @click="removeService(record)"
                            >
                                <Trash2 /><span class="sr-only">{{
                                    t('Delete')
                                }}</span>
                            </button>
                        </li>
                    </ul>
                    <p v-else class="fin-note">
                        {{ t('No service records yet.') }}
                    </p>

                    <form
                        class="fin-form"
                        @submit.prevent="addService(vehicle)"
                    >
                        <label>
                            {{ t('Date') }}
                            <input
                                v-model="service.date"
                                type="date"
                                required
                            />
                        </label>
                        <label class="fin-grow">
                            {{ t('What was done') }}
                            <input
                                v-model="service.description"
                                type="text"
                                maxlength="255"
                                required
                                data-finance-service-description
                            />
                        </label>
                        <label>
                            {{ t('Cost, THB') }}
                            <input
                                v-model="service.cost"
                                type="number"
                                min="0"
                                step="1"
                                inputmode="numeric"
                                required
                                data-finance-service-cost
                            />
                        </label>
                        <button
                            type="submit"
                            class="fin-button"
                            :disabled="saving"
                        >
                            <Plus />{{ t('Add record') }}
                        </button>
                    </form>
                    <p
                        v-for="(message, field) in formErrors"
                        :key="field"
                        class="fin-error"
                        role="alert"
                    >
                        {{ message }}
                    </p>
                </div>
            </template>

            <p v-if="!vehicles.length" class="fin-note">
                {{ t('No vehicles of this type.') }}
            </p>

            <div v-else class="fin-row fin-foot">
                <span>{{ t('Total') }}</span>
                <span :data-label="t('Purchase')">{{
                    plain(totals.purchase_total)
                }}</span>
                <span :data-label="t('Income')" class="fin-income">{{
                    plain(totals.revenue)
                }}</span>
                <span :data-label="t('Service')" class="fin-expense">{{
                    plain(totals.service_cost)
                }}</span>
                <span
                    :data-label="t('Net result')"
                    :class="
                        totals.revenue - totals.service_cost < 0
                            ? 'fin-expense'
                            : 'fin-income'
                    "
                    >{{ plain(totals.revenue - totals.service_cost) }}</span
                >
                <span :data-label="t('Payback')">{{
                    totals.payback === null
                        ? '—'
                        : `${Math.round(totals.payback)}%`
                }}</span>
            </div>
        </div>
    </section>
</template>

<style scoped>
.fin-table {
    margin-top: 10px;
}
.fin-row {
    display: grid;
    width: 100%;
    grid-template-columns:
        minmax(200px, 2.4fr) repeat(4, minmax(80px, 1fr))
        minmax(150px, 1.4fr);
    align-items: center;
    gap: 12px;
    border-bottom: 1px solid var(--fin-line);
    padding: 10px 6px;
    font-size: 14px;
    text-align: right;
}
.fin-row > :first-child,
.fin-row > :last-child {
    text-align: left;
}
.fin-head {
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-foot {
    border-bottom: 0;
    font-weight: 700;
}
.fin-vehicle {
    cursor: pointer;
    color: inherit;
}
.fin-vehicle:hover,
.fin-open {
    background: color-mix(in srgb, var(--fin-accent) 10%, transparent);
}
.fin-inactive {
    opacity: 0.6;
}
.fin-name {
    display: flex;
    min-width: 0;
    align-items: center;
    gap: 10px;
    font-weight: 600;
}
.fin-name img,
.fin-name b {
    width: 81px;
    height: 54px;
    flex: none;
    object-fit: contain;
    border-radius: 6px;
    background: #000;
}
.fin-name .fin-icon {
    position: relative;
    display: grid;
    width: 81px;
    height: 54px;
    flex: none;
    place-items: center;
    overflow: hidden;
    border: 1px solid transparent;
    border-radius: 6px;
    background: #000;
}
.fin-name .fin-icon img {
    border-radius: 0;
}
.fin-name > span {
    min-width: 0;
    flex: 1;
}
.fin-name small {
    display: block;
    overflow: hidden;
    color: var(--fin-muted);
    font-size: 11px;
    font-weight: 400;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.fin-chevron {
    width: 16px;
    height: 16px;
    flex: none;
    color: var(--fin-muted);
    transition: transform 200ms ease;
}
.fin-open .fin-chevron {
    transform: rotate(180deg);
}
.fin-payback {
    display: flex;
    align-items: center;
    gap: 8px;
}
.fin-payback .fin-bar {
    flex: 1;
}
.fin-payback em {
    min-width: 64px;
    color: var(--fin-muted);
    font-size: 12px;
    font-style: normal;
}
.fin-detail {
    display: grid;
    gap: 14px;
    border-bottom: 1px solid var(--fin-line);
    background: color-mix(in srgb, var(--fin-accent) 5%, transparent);
    padding: 16px;
}
.fin-detail h3 {
    font-size: 14px;
    font-weight: 700;
}
.fin-facts {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
    gap: 12px;
}
.fin-facts dt {
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-facts dd {
    font-size: 16px;
    font-weight: 700;
}
.fin-history {
    display: grid;
}
.fin-history li {
    display: grid;
    grid-template-columns: 110px 1fr auto 28px;
    align-items: center;
    gap: 10px;
    border-bottom: 1px solid var(--fin-line);
    padding: 8px 0;
    font-size: 14px;
}
.fin-history time {
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-history button {
    color: var(--fin-muted);
}
.fin-history button:hover {
    color: var(--fin-expense);
}
.fin-history button :deep(svg) {
    width: 16px;
    height: 16px;
}
@media (max-width: 767px) {
    .fin-head {
        display: none;
    }
    .fin-row {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 6px 12px;
        border: 1px solid var(--fin-line);
        border-radius: 12px;
        margin-bottom: 8px;
        padding: 12px;
        text-align: left;
    }
    .fin-row > :first-child,
    .fin-row > :last-child {
        grid-column: 1 / -1;
    }
    .fin-row > [data-label]::before {
        display: block;
        color: var(--fin-muted);
        content: attr(data-label);
        font-size: 11px;
        font-weight: 400;
    }
    .fin-payback {
        flex-wrap: wrap;
    }
    .fin-payback::before {
        width: 100%;
    }
    .fin-detail {
        border: 1px solid var(--fin-line);
        border-radius: 12px;
        margin-bottom: 8px;
    }
    .fin-history li {
        grid-template-columns: 1fr auto 28px;
    }
    .fin-history time {
        grid-column: 1 / -1;
    }
}
</style>
