import { onMounted, ref } from 'vue';
import { updateTheme } from '@/composables/useAppearance';
import type { AdminStyle } from '@/lib/adminStyles';
import { readAdminStyle, storeAdminStyle } from '@/lib/adminStyles';
import type { Appearance } from '@/types';

const adminStyle = ref<AdminStyle>('classic');

export function useAdminStyle() {
    onMounted(() => {
        adminStyle.value = readAdminStyle();
    });

    function updateAdminStyle(value: AdminStyle): void {
        adminStyle.value = value;
        storeAdminStyle(value);

        const appearance =
            (localStorage.getItem('appearance') as Appearance | null) ??
            'system';
        updateTheme(appearance);
    }

    return { adminStyle, updateAdminStyle };
}
