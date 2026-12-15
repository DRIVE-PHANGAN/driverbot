<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import {
    ArrowDown,
    ArrowUp,
    ExternalLink,
    Save,
    Star,
    Trash2,
} from '@lucide/vue';
import { ref, watch } from 'vue';
import FileDropZone from '@/components/FileDropZone.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useLocale } from '@/composables/useLocale';
import type { VehiclePhoto } from '@/types';

const props = defineProps<{
    vehicleId: number;
    photos: VehiclePhoto[];
}>();

const ordered = ref<VehiclePhoto[]>([...props.photos]);
const primaryId = ref<number | null>(
    props.photos.find((photo) => photo.is_primary)?.id ??
        props.photos[0]?.id ??
        null,
);
const { t } = useLocale();
const { canDeleteRecords } = useAdminCapabilities();

watch(
    () => props.photos,
    (photos) => {
        ordered.value = [...photos];
        primaryId.value =
            photos.find((photo) => photo.is_primary)?.id ??
            photos[0]?.id ??
            null;
    },
);

const altText = ref('');
const uploading = ref(false);
const progress = ref('');
const uploadErrors = ref<string[]>([]);
const arrangeForm = useForm<{
    ordered_ids: number[];
    primary_id: number | null;
}>({
    ordered_ids: ordered.value.map((photo) => photo.id),
    primary_id: primaryId.value,
});

function uploadOne(file: File): Promise<string | null> {
    return new Promise((resolve) => {
        let failure: string | null = null;
        router.post(
            `/vehicles/${props.vehicleId}/photos`,
            { photo: file, alt_text: altText.value },
            {
                forceFormData: true,
                preserveScroll: true,
                preserveState: true,
                onError: (errors) => {
                    failure = `${file.name}: ${Object.values(errors).join(' ')}`;
                },
                onFinish: () => resolve(failure),
            },
        );
    });
}

// Files are sent one by one, the same way as uploading them separately.
async function upload(files: File[]): Promise<void> {
    if (uploading.value || !files.length) {
        return;
    }

    uploading.value = true;
    uploadErrors.value = [];

    for (const [index, file] of files.entries()) {
        progress.value = t(':current of :total', {
            current: index + 1,
            total: files.length,
        });
        const failure = await uploadOne(file);

        if (failure) {
            uploadErrors.value.push(failure);
        }
    }

    uploading.value = false;
    progress.value = '';

    if (!uploadErrors.value.length) {
        altText.value = '';
    }
}

function move(index: number, direction: -1 | 1): void {
    const destination = index + direction;

    if (destination < 0 || destination >= ordered.value.length) {
        return;
    }

    const copy = [...ordered.value];
    const [photo] = copy.splice(index, 1);

    if (!photo) {
        return;
    }

    copy.splice(destination, 0, photo);
    ordered.value = copy;
}

function saveArrangement(): void {
    arrangeForm.ordered_ids = ordered.value.map((photo) => photo.id);
    arrangeForm.primary_id = primaryId.value;
    arrangeForm.patch(`/vehicles/${props.vehicleId}/photos`, {
        preserveScroll: true,
    });
}

function remove(photo: VehiclePhoto): void {
    if (!window.confirm(t('Delete this photo from the vehicle?'))) {
        return;
    }

    router.delete(`/vehicles/${props.vehicleId}/photos/${photo.id}`, {
        preserveScroll: true,
    });
}
</script>

<template>
    <section id="photos" class="border-t px-4 py-6 sm:px-6 lg:px-8">
        <div
            class="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between"
        >
            <div>
                <p class="text-sm text-muted-foreground">{{ t('Media') }}</p>
                <h2 class="text-lg font-semibold">{{ t('Photos') }}</h2>
            </div>
            <p class="text-sm text-muted-foreground">
                {{ t('Uploaded: :count', { count: photos.length }) }}
            </p>
        </div>

        <div class="mt-5 grid gap-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
            <FileDropZone
                id="vehicle_photo"
                multiple
                :busy="uploading"
                :hint="progress || t('You can drop several photos at once.')"
                @files="upload"
            />
            <div>
                <Label for="photo_alt">{{ t('Alt text') }}</Label>
                <Input
                    id="photo_alt"
                    v-model="altText"
                    class="mt-2"
                    :disabled="uploading"
                />
            </div>
        </div>
        <p
            v-for="error in uploadErrors"
            :key="error"
            role="alert"
            class="mt-1 text-sm text-destructive"
        >
            {{ error }}
        </p>

        <div
            v-if="ordered.length"
            class="mt-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-3"
        >
            <article
                v-for="(photo, index) in ordered"
                :key="photo.id"
                class="overflow-hidden rounded-md border bg-background"
            >
                <a
                    :href="photo.url"
                    target="_blank"
                    rel="noopener"
                    class="relative block aspect-[3/2] overflow-hidden bg-muted"
                >
                    <img
                        :src="photo.thumbnail_url"
                        :alt="photo.alt_text ?? 'Vehicle photo'"
                        class="h-full w-full object-cover"
                    />
                    <span
                        v-if="primaryId === photo.id"
                        class="absolute top-2 left-2 inline-flex items-center gap-1 rounded bg-background/95 px-2 py-1 text-xs font-medium shadow-sm"
                        ><Star class="size-3 fill-current" />{{
                            t('Primary')
                        }}</span
                    >
                </a>
                <div class="flex items-center justify-between gap-2 px-2 py-2">
                    <div class="flex items-center gap-1">
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            :title="t('Move up')"
                            :disabled="index === 0"
                            @click="move(index, -1)"
                            ><ArrowUp /><span class="sr-only">{{
                                t('Move up')
                            }}</span></Button
                        >
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            :title="t('Move down')"
                            :disabled="index === ordered.length - 1"
                            @click="move(index, 1)"
                            ><ArrowDown /><span class="sr-only">{{
                                t('Move down')
                            }}</span></Button
                        >
                        <Button
                            type="button"
                            :variant="
                                primaryId === photo.id ? 'secondary' : 'ghost'
                            "
                            size="icon-sm"
                            :title="t('Set as primary')"
                            @click="primaryId = photo.id"
                            ><Star
                                :class="
                                    primaryId === photo.id ? 'fill-current' : ''
                                "
                            /><span class="sr-only">{{
                                t('Set as primary')
                            }}</span></Button
                        >
                    </div>
                    <div class="flex items-center gap-1">
                        <Button
                            as-child
                            variant="ghost"
                            size="icon-sm"
                            :title="t('Open original')"
                            ><a :href="photo.url" target="_blank" rel="noopener"
                                ><ExternalLink /><span class="sr-only">{{
                                    t('Open original')
                                }}</span></a
                            ></Button
                        >
                        <Button
                            v-if="canDeleteRecords"
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            :title="t('Delete photo')"
                            class="text-destructive"
                            @click="remove(photo)"
                            ><Trash2 /><span class="sr-only">{{
                                t('Delete photo')
                            }}</span></Button
                        >
                    </div>
                </div>
            </article>
        </div>
        <div
            v-else
            class="mt-6 grid min-h-36 place-items-center rounded-md border border-dashed text-sm text-muted-foreground"
        >
            {{ t('No photos') }}
        </div>

        <div v-if="ordered.length" class="mt-4 flex justify-end">
            <Button
                type="button"
                variant="outline"
                :disabled="arrangeForm.processing || !primaryId"
                @click="saveArrangement"
                ><Save />{{ t('Save photo order') }}</Button
            >
        </div>
        <InputError
            class="mt-2"
            :message="
                arrangeForm.errors.ordered_ids || arrangeForm.errors.primary_id
            "
        />
    </section>
</template>
