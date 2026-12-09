<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { ImagePlus, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useLocale } from '@/composables/useLocale';

const props = defineProps<{
    vehicleId: number;
    iconUrl: string | null;
}>();

const fileInput = ref<HTMLInputElement | null>(null);
const { t } = useLocale();
const form = useForm<{ icon: File | null }>({ icon: null });

function selectFile(event: Event): void {
    form.icon = (event.target as HTMLInputElement).files?.[0] ?? null;
}

function upload(): void {
    form.post(`/vehicles/${props.vehicleId}/icon`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            form.reset();

            if (fileInput.value) {
                fileInput.value.value = '';
            }
        },
    });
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

        <div class="mt-5 flex flex-wrap items-end gap-4">
            <div
                class="flex h-24 w-36 items-center justify-center rounded-md border bg-muted/40"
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
            <form
                class="flex flex-1 flex-wrap items-end gap-3"
                @submit.prevent="upload"
            >
                <div class="min-w-56 flex-1">
                    <Label for="vehicle_icon">{{ t('Image') }}</Label>
                    <Input
                        id="vehicle_icon"
                        ref="fileInput"
                        type="file"
                        accept="image/jpeg,image/png,image/webp"
                        class="mt-2"
                        @change="selectFile"
                    />
                    <InputError class="mt-1" :message="form.errors.icon" />
                </div>
                <Button type="submit" :disabled="!form.icon || form.processing"
                    ><ImagePlus />{{ t('Upload') }}</Button
                >
                <Button
                    v-if="iconUrl"
                    type="button"
                    variant="outline"
                    @click="remove"
                    ><Trash2 />{{ t('Delete icon') }}</Button
                >
            </form>
        </div>
    </section>
</template>
