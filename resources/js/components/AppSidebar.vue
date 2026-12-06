<script setup lang="ts">
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import {
    Activity,
    ArrowDownUp,
    ClipboardCheck,
    ClipboardPen,
    Download,
    FileCode,
    History,
    LayoutGrid,
    LifeBuoy,
    Map,
    MapPinned,
    Radar,
    RefreshCw,
    Users,
} from '@lucide/vue';
import { computed } from 'vue';
import { useInstallPrompt } from '@/composables/usePwa';
import AppLogo from './AppLogo.vue';

const page = usePage<SharedData>();
const { canInstall, install } = useInstallPrompt();

const coverageItem: NavItem = {
    title: 'Cek Coverage',
    href: '/coverage',
    icon: Radar,
};

const installRequestItem: NavItem = {
    title: 'Request Pemasangan',
    href: '/install-requests',
    icon: ClipboardPen,
};

const staffNavItems: NavItem[] = [
    {
        title: 'Peta Jaringan',
        href: '/map',
        icon: Map,
    },
    {
        title: 'Monitoring',
        href: '/monitoring',
        icon: Activity,
    },
    {
        title: 'Dashboard',
        href: '/dashboard',
        icon: LayoutGrid,
    },
    coverageItem,
    {
        title: 'Ekspor & Impor',
        href: '/data',
        icon: ArrowDownUp,
    },
];

const helpItem: NavItem = {
    title: 'Bantuan',
    href: '/bantuan',
    icon: LifeBuoy,
};

const activityItem: NavItem = {
    title: 'Riwayat Aktivitas',
    href: '/activity',
    icon: History,
};

// Approvers see requests waiting for them; technicians see their own requests and new decisions.
const approvalItem = computed<NavItem>(() => {
    const counts = page.props.approvals;
    return {
        title: page.props.auth.canApprove ? 'Approval' : 'Request Saya',
        href: '/approvals',
        icon: ClipboardCheck,
        badge: page.props.auth.canApprove ? counts?.pending : counts?.decided_unseen,
    };
});

// Sales accounts only use the coverage check; the history is for the admins who can delete data.
const mainNavItems = computed(() => {
    const role = page.props.auth.user.role;
    if (role === 'sales') return [coverageItem, installRequestItem];
    // Export & import is for the office only: the export holds customer data.
    const fieldNavItems = staffNavItems.filter((item) => item.href !== '/data');
    if (role === 'viewer') return [...fieldNavItems, installRequestItem, helpItem];
    const items =
        role === 'super_admin' || role === 'helpdesk' || role === 'admin_area'
            ? [...staffNavItems, approvalItem.value, activityItem]
            : [...fieldNavItems, approvalItem.value];
    return [...items, installRequestItem, helpItem];
});

const allAdminNavItems: NavItem[] = [
    {
        title: 'Area / POP',
        href: '/admin/areas',
        icon: MapPinned,
    },
    {
        title: 'Integrasi Ticketing',
        href: '/admin/ticketing',
        icon: RefreshCw,
    },
    {
        title: 'Dokumentasi API',
        href: '/admin/api-docs',
        icon: FileCode,
    },
    {
        title: 'Pengguna',
        href: '/admin/users',
        icon: Users,
    },
];

// Helpdesk gets the same admin menu as super admins, except user management.
const adminNavItems = computed(() =>
    page.props.auth.isSuperAdmin ? allAdminNavItems : allAdminNavItems.filter((item) => item.href !== '/admin/users'),
);
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="route('map')">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
            <NavMain v-if="page.props.auth.isAdministrator" :items="adminNavItems" label="Administrasi" />
        </SidebarContent>

        <SidebarFooter>
            <SidebarMenu v-if="canInstall">
                <SidebarMenuItem>
                    <SidebarMenuButton tooltip="Install aplikasi" @click="install">
                        <Download />
                        <span>Install aplikasi</span>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
