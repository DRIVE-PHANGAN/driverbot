<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';

const name = usePage().props.name;
// One brand image (583×154): the round emblem on the left, the wordmark on the right.
const logoSrc = '/website/images/v2/brand-logo@2x.webp';
</script>

<template>
    <!-- Folded sidebar: the round emblem only. -->
    <img
        :src="logoSrc"
        alt=""
        width="32"
        height="32"
        class="hidden aspect-square size-8 shrink-0 object-cover object-left group-data-[collapsible=icon]:block"
        data-admin-logo-emblem
    />
    <!-- Open sidebar: the whole logo, large; the menu starts below it. -->
    <img
        :src="logoSrc"
        :alt="String(name)"
        width="583"
        height="154"
        class="block h-auto w-full max-w-[220px] object-contain object-left group-data-[collapsible=icon]:hidden"
        data-admin-logo-wordmark
    />
</template>
