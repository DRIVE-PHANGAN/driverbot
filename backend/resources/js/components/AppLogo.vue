<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';

const name = usePage().props.name;
// One brand image (583×154): the round emblem on the left, the wordmark on the right.
const logoSrc = '/website/images/v2/brand-logo-2x.webp';
</script>

<template>
    <img
        :src="logoSrc"
        alt=""
        width="40"
        height="40"
        class="aspect-square size-10 shrink-0 object-cover object-left group-data-[collapsible=icon]:size-8"
        data-admin-logo-emblem
    />
    <div class="ml-1 flex min-w-0 flex-1 items-center">
        <img
            :src="logoSrc"
            :alt="String(name)"
            width="109"
            height="40"
            class="h-10 w-[109px] object-cover object-right"
            data-admin-logo-wordmark
        />
    </div>
</template>
