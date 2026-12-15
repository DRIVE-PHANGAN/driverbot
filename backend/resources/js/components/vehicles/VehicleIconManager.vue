<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import FileDropZone from '@/components/FileDropZone.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useLocale } from '@/composables/useLocale';

const props = defineProps<{
    vehicleId: number;
    iconUrl: string | null;
}>();

const { t } = useLocale();
const { canDeleteRecords } = useAdminCapabilities();
const form = useForm<{ icon: File | null }>({ icon: null });

function upload(files: File[]): void {
    const file = files[0];

    if (!file || form.processing) {
        return;
    }

    form.icon = file;
    form.post(`/vehicles/${props.vehicleId}/icon`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

function dropOnPreview(event: DragEvent): void {
    const file = Array.from(event.dataTransfer?.files ?? []).find((item) =>
        ['image/jpeg', 'image/png', 'image/webp'].includes(item.type),
    );

    if (file) {
        upload([file]);
    }
}

function remove(): void {
    if (!window.confirm(t('Delete this icon from the vehicle?'))) {
        return;
    }

    router.delete(`/vehicles/${props.vehicleId}/icon`, {
        preserveScroll: true,
    });
}
</script>

<template>
    <section id="icon" class="border-t px-4 py-6 sm:px-6 lg:px-8">
        <p class="text-sm text-muted-foreground">{{ t('Media') }}</p>
        <h2 class="text-lg font-semibold">{{ t('Admin icon') }}</h2>
        <p class="mt-1 text-sm text-muted-foreground">
            {{ t('Shown in the bookings list only. Customers never see it.') }}
        </p>

        <div class="mt-5 flex flex-wrap items-stretch gap-4">
            <div
                class="relative flex h-36 w-54 shrink-0 items-center justify-center overflow-hidden rounded-md border bg-black"
                :class="{
                    'vehicle-icon-glow vehicle-icon-glow--grow-right': iconUrl,
                }"
                data-vehicle-icon-preview
                @dragover.prevent
                @drop.prevent="dropOnPreview"
            >
                <img
                    v-if="iconUrl"
                    :src="iconUrl"
                    alt=""
                    class="h-full w-full object-contain p-1"
                    data-vehicle-icon
                />
                <span v-else class="text-xs text-muted-foreground">{{
                    t('No icon yet.')
                }}</span>
            </div>
            <div class="min-w-56 flex-1">
                <FileDropZone
                    id="vehicle_icon"
                    :busy="form.processing"
                    :hint="t('A new icon replaces the current one.')"
                    @files="upload"
                />
                <InputError class="mt-1" :message="form.errors.icon" />
            </div>
            <div v-if="iconUrl && canDeleteRecords" class="flex items-end">
                <Button type="button" variant="outline" @click="remove"
                    ><Trash2 />{{ t('Delete icon') }}</Button
                >
            </div>
        </div>
    </section>
</template>
