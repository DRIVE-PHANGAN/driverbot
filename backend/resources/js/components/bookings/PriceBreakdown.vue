<script setup lang="ts">
import { formatDate, formatMoney } from '@/lib/bookings';
import { useLocale } from '@/composables/useLocale';
import type { PriceBreakdownItem } from '@/types';

defineProps<{
    items: PriceBreakdownItem[];
    currency: string;
}>();

const { t } = useLocale();
</script>

<template>
    <div class="overflow-hidden rounded-md border">
        <table class="block w-full text-sm sm:table">
            <thead
                class="hidden bg-muted/60 text-left text-xs text-muted-foreground sm:table-header-group"
            >
                <tr>
                    <th class="px-3 py-2 font-medium">{{ t('Season') }}</th>
                    <th class="px-3 py-2 text-right font-medium">
                        {{ t('Days') }}
                    </th>
                    <th class="px-3 py-2 text-right font-medium">
                        {{ t('Daily rate') }}
                    </th>
                    <th class="px-3 py-2 text-right font-medium">
                        {{ t('Subtotal') }}
                    </th>
                </tr>
            </thead>
            <tbody class="block divide-y sm:table-row-group">
                <tr
                    v-for="(item, index) in items"
                    :key="`${item.season}-${item.tier}-${index}`"
                    :data-price-block="item.calculation ? index : undefined"
                    class="grid min-w-0 grid-cols-2 sm:table-row"
                >
                    <td class="col-span-2 min-w-0 px-3 py-2 capitalize">
                        {{ t(`${item.season} season`) }}
                        <span
                            v-if="item.calculation"
                            class="block text-xs text-muted-foreground normal-case"
                        >
                            {{ formatDate(item.calculation.start_date) }} –
                            {{ formatDate(item.calculation.end_date) }} ·
                            {{
                                item.calculation.months === 0
                                    ? t('Additional days')
                                    : item.calculation.months === 1
                                      ? t('1 month')
                                      : t(':count months', {
                                            count: item.calculation.months,
                                        })
                            }}
                            <template
                                v-if="
                                    item.calculation.months > 0 &&
                                    item.calculation.remainder_days
                                "
                            >
                                + {{ item.calculation.remainder_days }}
                                {{ t('days') }}</template
                            >
                        </span>
                        <span
                            v-if="
                                index === 0 &&
                                item.calculation?.total_override != null
                            "
                            class="block text-xs text-muted-foreground normal-case"
                        >
                            {{ t('Manual total override') }}:
                            {{
                                formatMoney(
                                    item.calculation.total_override,
                                    currency,
                                )
                            }}
                        </span>
                        <span
                            v-for="(block, blockIndex) in item.calculation
                                ?.automatic_blocks ?? []"
                            :key="blockIndex"
                            class="block text-xs text-muted-foreground normal-case"
                            :data-price-basis-block="blockIndex"
                        >
                            {{ t('Automatic calculation before override') }} ·
                            {{ formatDate(block.start_date) }} –
                            {{ formatDate(block.end_date) }} ·
                            {{
                                block.months === 1
                                    ? t('1 month')
                                    : t('Additional days')
                            }}
                            · {{ block.days }} {{ t('days') }} ·
                            {{ t(`${block.season} season`) }}:
                            {{ formatMoney(block.subtotal, currency) }}
                        </span>
                    </td>
                    <td
                        class="min-w-0 px-3 py-2 break-words tabular-nums sm:text-right"
                    >
                        <span
                            class="block text-xs text-muted-foreground sm:hidden"
                            >{{ t('Days') }}</span
                        >
                        {{ item.days }}
                    </td>
                    <td
                        class="min-w-0 px-3 py-2 break-words tabular-nums sm:text-right"
                    >
                        <span
                            class="block text-xs text-muted-foreground sm:hidden"
                            >{{ t('Daily rate') }}</span
                        >{{ formatMoney(item.daily_rate, currency) }}
                    </td>
                    <td
                        class="col-span-2 min-w-0 px-3 py-2 font-medium break-words tabular-nums sm:text-right"
                    >
                        <span
                            class="block text-xs font-normal text-muted-foreground sm:hidden"
                            >{{ t('Subtotal') }}</span
                        >
                        {{ formatMoney(item.subtotal, currency) }}
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
