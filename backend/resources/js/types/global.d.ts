import type { Auth } from '@/types/auth';

// Extend ImportMeta interface for Vite...
declare module 'vite/client' {
    interface ImportMetaEnv {
        readonly VITE_APP_NAME: string;
        [key: string]: string | boolean | undefined;
    }

    interface ImportMeta {
        readonly env: ImportMetaEnv;
        readonly glob: <T>(pattern: string) => Record<string, () => Promise<T>>;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            adminCapabilities?: {
                manage: boolean;
                create_bookings?: boolean;
                quote_for_admin?: boolean;
                manual_price_on_create?: boolean;
                complete_rentals?: boolean;
                extend_bookings?: boolean;
                view_timeline?: boolean;
                view_finance?: boolean;
                delete_records?: boolean;
                maintain_fleet?: boolean;
                review_bookings: boolean;
                override_rental_policy: boolean;
            };
            [key: string]: unknown;
        };
    }
}

declare module 'vue' {
    interface ComponentCustomProperties {
        $inertia: typeof Router;
        $page: Page;
        $headManager: ReturnType<typeof createHeadManager>;
    }
}
