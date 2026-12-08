import '../css/app.css';

import axios from 'axios';
import { createInertiaApp, router } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import type { DefineComponent } from 'vue';
import { createApp, h } from 'vue';
import { createPinia } from 'pinia';
import { initializeTheme } from './composables/useAppearance';
import { setCartxisBundles } from './lib/cartxisBundles';
import { resolveExtensionPage } from './lib/resolveExtensionPage';
import { resolveTemplatePage } from './lib/resolveTemplatePage';
import { createCartxisI18n, syncI18nFromPageProps } from './plugins/i18n';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';
const pinia = createPinia();

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    resolve: (name) => {
        // Legacy Theme:: / themes/ component names → templates/{slug}/pages/...
        if (name.startsWith('themes/')) {
            name = name
                .replace(/^themes\//, 'templates/')
                .replace(/^templates\/([^/]+)\/resources\/views\//, 'templates/$1/');
        }

        // Extension pages (e.g. "Extensions/SalesChat/Settings") — loaded from the
        // extension's prebuilt bundle (extension/{code}/build), else the core bundle.
        if (name.startsWith('Extensions/')) {
            return resolveExtensionPage(name.slice('Extensions/'.length))
        }

        // Storefront template pages — the theme's prebuilt bundle, then the core bundle.
        if (name.startsWith('templates/')) {
            return resolveTemplatePage(name)
        }

        // Default — main app pages directory
        return resolvePageComponent(
            `./pages/${name}.vue`,
            import.meta.glob<DefineComponent>('./pages/**/*.vue'),
        )
    },
    setup({ el, App, props, plugin }) {
        const pageProps = (props.initialPage?.props || {}) as Record<string, unknown>;
        const i18nProps = (pageProps.i18n || {}) as {
            locale?: string;
            fallbackLocale?: string;
            messages?: Record<string, unknown>;
        };

        const i18n = createCartxisI18n({
            locale: i18nProps.locale || 'en',
            fallbackLocale: i18nProps.fallbackLocale || 'en',
            messages: i18nProps.locale && i18nProps.messages
                ? { [i18nProps.locale]: i18nProps.messages }
                : undefined,
        });

        syncI18nFromPageProps(pageProps);

        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(pinia)
            .use(i18n)
            .mount(el);
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on page load...
const forceLightStorefront = typeof document !== 'undefined'
    && document.body?.dataset?.forceLight === '1';

if (forceLightStorefront) {
    document.documentElement.classList.remove('dark');
} else {
    initializeTheme();
}

// Sync locale + CSRF after every Inertia navigation.
router.on('navigate', (event) => {
    const pageProps = event.detail.page.props as Record<string, unknown>;
    syncI18nFromPageProps(pageProps);
    setCartxisBundles(pageProps.cartxisBundles);

    const token = pageProps.csrf_token as string | undefined;
    if (token) {
        const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
        if (meta) meta.content = token;
        axios.defaults.headers.common['X-CSRF-TOKEN'] = token;
    }
});