<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    Bike,
    Bot,
    CalendarRange,
    ClipboardList,
    Coins,
    LayoutDashboard,
    Users,
    Wallet,
    Globe,
    Palette,
} from '@lucide/vue';
import { computed, watch } from 'vue';
import AppLogo from '@/components/AppLogo.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarTrigger,
} from '@/components/ui/sidebar';
import { useSidebar } from '@/components/ui/sidebar/utils';
import { dashboard } from '@/routes';
import type { NavItem } from '@/types';
import { useWebsiteCms } from '@/composables/useWebsiteCms';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';

const mainNavItems: NavItem[] = [
    {
        title: 'Dashboard',
        href: dashboard(),
        icon: LayoutDashboard,
    },
    {
        title: 'Timeline',
        href: '/timeline',
        icon: CalendarRange,
    },
    {
        title: 'Bookings',
        href: '/bookings',
        icon: ClipboardList,
    },
    {
        title: 'Fleet',
        href: '/vehicles',
        icon: Bike,
    },
    {
        title: 'Pricing presets',
        href: '/pricing-presets',
        icon: Coins,
    },
    {
        title: 'Customers',
        href: '/customers',
        icon: Users,
    },
    {
        title: 'Bot texts',
        href: '/settings/bot-texts',
        icon: Bot,
    },
];
const page = usePage();
const { isMobile, setOpenMobile } = useSidebar();
watch(
    () => page.url,
    () => setOpenMobile(false),
);
watch(isMobile, (mobile) => {
    if (!mobile) {
        setOpenMobile(false);
    }
});
const {
    canManage,
    canReviewBookings,
    canViewTimeline,
    canViewFinance,
    canMaintainFleet,
} = useAdminCapabilities();
const visibleNavItems = computed<NavItem[]>(() => [
    ...mainNavItems.filter(
        (item) =>
            canManage.value ||
            (canReviewBookings.value && item.href === '/bookings') ||
            (canViewTimeline.value && item.href === '/timeline'),
    ),
    // Operators get the Fleet without the catalog: service log and mileage only.
    ...(!canManage.value && canMaintainFleet.value
        ? [{ title: 'Fleet', href: '/fleet-maintenance', icon: Bike }]
        : []),
    // Private owner area: listed only for the account holding the finance right.
    ...(canViewFinance.value
        ? [{ title: 'Finance', href: '/finance', icon: Wallet }]
        : []),
]);
const homeHref = computed(() => (canManage.value ? dashboard() : '/bookings'));
const { ct } = useWebsiteCms();
const websiteCms = computed(
    () =>
        (page.props.websiteCms as { can_manage?: boolean } | undefined)
            ?.can_manage === true,
);
// The public website's content and its look sit together under "Website".
const websiteNav = computed<NavItem[]>(() => [
    ...(websiteCms.value
        ? [{ title: ct('Website'), href: '/website/cards', icon: Globe }]
        : []),
    {
        title: 'Website design',
        href: '/settings/website-design',
        icon: Palette,
    },
]);
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton
                        size="lg"
                        class="h-auto py-2 group-data-[collapsible=icon]:h-8 group-data-[collapsible=icon]:py-0"
                        as-child
                    >
                        <Link :href="homeHref">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
            <SidebarTrigger v-if="isMobile" class="justify-start" />
        </SidebarHeader>

        <SidebarContent id="app-sidebar-navigation">
            <NavMain :items="visibleNavItems" />
            <NavMain
                v-if="canManage"
                :items="websiteNav"
                :label="ct('Website')"
            />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
