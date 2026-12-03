<script setup lang="ts">
import { ref } from 'vue';
import { useLocale } from '@/composables/useLocale';
defineProps<{ photos: Array<{ id: number; url: string; alt: string }> }>();
const { t } = useLocale();
const failed = ref(new Set<number>());
</script>
<template>
    <div class="grid min-w-0 gap-3 sm:grid-cols-3" data-booking-vehicle-photos>
        <figure
            v-for="photo in photos"
            :key="photo.id"
            class="flex min-w-0 items-center justify-center rounded-lg border bg-muted/30 p-2"
        >
            <img
                v-if="!failed.has(photo.id)"
                :src="photo.url"
                :alt="photo.alt"
                class="h-48 w-full object-contain sm:h-40"
                @error="failed.add(photo.id)"
            />
            <p v-else class="p-5 text-sm text-muted-foreground" role="status">
                {{ t('Vehicle photo unavailable') }}
            </p>
        </figure>
        <p v-if="!photos.length" class="text-sm text-muted-foreground">
            {{ t('No vehicle photos added') }}
        </p>
    </div>
</template>
