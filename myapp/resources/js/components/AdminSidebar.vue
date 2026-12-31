<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    Activity,
    BarChart3,
    Building2,
    CreditCard,
    FileText,
    LayoutDashboard,
    LogOut,
    MessageSquare,
    Settings,
    ShieldCheck,
    Megaphone,
    Ticket,
    Users,
    Users2,
} from 'lucide-vue-next';
import BrandMark from '@/components/BrandMark.vue';
import BrandWordmark from '@/components/BrandWordmark.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarGroup,
    SidebarGroupLabel,
    SidebarGroupContent,
} from '@/components/ui/sidebar';
import { useBrand } from '@/composables/useBrand';

const brand = useBrand();

const page = usePage();

const overviewItems = [
    { title: 'Dashboard', href: '/admin', icon: LayoutDashboard },
];

const managementItems = [
    { title: 'Tenants', href: '/admin/tenants', icon: Building2 },
    { title: 'Users', href: '/admin/users', icon: Users },
    { title: 'Plans', href: '/admin/plans', icon: CreditCard },
    { title: 'Subscriptions', href: '/admin/subscriptions', icon: FileText },
    { title: 'Promo Codes', href: '/admin/promo-codes', icon: Ticket },
    { title: 'Release Notes', href: '/admin/release-notes', icon: Megaphone },
    { title: 'Admins', href: '/admin/admins', icon: ShieldCheck },
    { title: 'Chat', href: '/admin/chat', icon: MessageSquare },
];

const reportItems = [
    { title: 'Revenue', href: '/admin/reports/revenue', icon: BarChart3 },
    { title: 'Tenants', href: '/admin/reports/tenants', icon: Building2 },
    { title: 'Users', href: '/admin/reports/users', icon: Users2 },
    { title: 'Subscriptions', href: '/admin/reports/subscriptions', icon: FileText },
];

const systemItems = [
    { title: 'Activity Log', href: '/admin/activity-log', icon: Activity },
    { title: 'Settings', href: '/admin/settings', icon: Settings },
];

function isActive(href: string): boolean {
    const url = page.url;
    if (href === '/admin') {
        return url === '/admin';
    }
    return url.startsWith(href);
}
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link href="/admin">
                            <BrandMark class="size-8" />
                            <div class="ml-1 grid flex-1 text-left text-sm">
                                <BrandWordmark class="mb-0.5 truncate text-base leading-tight" />
                                <span class="truncate text-xs text-muted-foreground">Admin Panel</span>
                            </div>
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <SidebarGroup>
                <SidebarGroupLabel>Overview</SidebarGroupLabel>
                <SidebarGroupContent>
                    <SidebarMenu>
                        <SidebarMenuItem v-for="item in overviewItems" :key="item.title">
                            <SidebarMenuButton as-child :is-active="isActive(item.href)">
                                <Link :href="item.href">
                                    <component :is="item.icon" />
                                    <span>{{ item.title }}</span>
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    </SidebarMenu>
                </SidebarGroupContent>
            </SidebarGroup>

            <SidebarGroup>
                <SidebarGroupLabel>Management</SidebarGroupLabel>
                <SidebarGroupContent>
                    <SidebarMenu>
                        <SidebarMenuItem v-for="item in managementItems" :key="item.title">
                            <SidebarMenuButton as-child :is-active="isActive(item.href)">
                                <Link :href="item.href">
                                    <component :is="item.icon" />
                                    <span>{{ item.title }}</span>
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    </SidebarMenu>
                </SidebarGroupContent>
            </SidebarGroup>

            <SidebarGroup>
                <SidebarGroupLabel>Reports</SidebarGroupLabel>
                <SidebarGroupContent>
                    <SidebarMenu>
                        <SidebarMenuItem v-for="item in reportItems" :key="item.title">
                            <SidebarMenuButton as-child :is-active="isActive(item.href)">
                                <Link :href="item.href">
                                    <component :is="item.icon" />
                                    <span>{{ item.title }}</span>
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    </SidebarMenu>
                </SidebarGroupContent>
            </SidebarGroup>

            <SidebarGroup>
                <SidebarGroupLabel>System</SidebarGroupLabel>
                <SidebarGroupContent>
                    <SidebarMenu>
                        <SidebarMenuItem v-for="item in systemItems" :key="item.title">
                            <SidebarMenuButton as-child :is-active="isActive(item.href)">
                                <Link :href="item.href">
                                    <component :is="item.icon" />
                                    <span>{{ item.title }}</span>
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    </SidebarMenu>
                </SidebarGroupContent>
            </SidebarGroup>
        </SidebarContent>

        <SidebarFooter>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton as-child>
                        <Link href="/admin/logout" method="post" as="button" class="w-full">
                            <LogOut />
                            <span>Logout</span>
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarFooter>
    </Sidebar>
</template>
