import { createInertiaApp, router } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import type { DefineComponent } from 'vue';
import { createApp, h } from 'vue';
import VueApexCharts from 'vue3-apexcharts';
import '../css/app.css';
import { initializeTheme } from '@/composables/useAppearance';
import i18n from '@/plugins/i18n';

const appName = import.meta.env.VITE_APP_NAME || 'SociaMart POS';

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    resolve: (name) =>
        resolvePageComponent(
            `./pages/${name}.vue`,
            import.meta.glob<DefineComponent>('./pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(i18n)
            .use(VueApexCharts)
            .mount(el);
    },
    progress: {
        color: '#525252',
    },
});

// This will set light / dark mode on page load...
initializeTheme();

// Keep the colour palette (SMART-63) in step with the signed-in user after sign-in and when they change it.
router.on('navigate', (event) => {
    const palette = (event.detail.page.props as { auth?: { user?: { color_palette?: string } | null } }).auth?.user
        ?.color_palette;
    if (palette) {
        document.documentElement.dataset.palette = palette;
    }
});
