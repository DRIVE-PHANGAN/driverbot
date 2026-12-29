<script setup lang="ts">
import { ref } from 'vue';
import { useLocale } from '@/composables/useLocale';
defineProps<{ photos: Array<{ id: number; url: string; alt: string }> }>();
const { t } = useLocale();
const failed = ref(new Set<number>());
</script>
<template>
    <!-- Phone: big swipeable photos, cropped from the top so the bike stays large. -->
    <div
        class="-mx-4 flex min-w-0 snap-x snap-mandatory gap-3 overflow-x-auto px-4 pb-1 sm:mx-0 sm:grid sm:grid-cols-3 sm:overflow-visible sm:px-0 sm:pb-0"
        data-booking-vehicle-photos
    >
        <figure
            v-for="photo in photos"
            :key="photo.id"
            class="relative min-w-0 shrink-0 snap-center overflow-hidden rounded-xl border bg-muted/30 sm:w-auto"
            :class="photos.length === 1 ? 'w-full' : 'w-[88%]'"
        >
            <img
                v-if="!failed.has(photo.id)"
                :src="photo.url"
                :alt="photo.alt"
                loading="lazy"
                decoding="async"
                class="aspect-[4/3] w-full object-cover object-[50%_80%]"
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
