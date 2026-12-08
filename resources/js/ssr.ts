import { createInertiaApp } from '@inertiajs/vue3';
import createServer from '@inertiajs/vue3/server';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createSSRApp, DefineComponent, h } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { resolveTemplatePage } from './lib/resolveTemplatePage.ssr';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createServer(
    (page) =>
        createInertiaApp({
            page,
            render: renderToString,
            title: (title) => (title ? `${title} - ${appName}` : appName),
            resolve: (name) => {
                if (name.startsWith('themes/')) {
                    name = name
                        .replace(/^themes\//, 'templates/')
                        .replace(/^templates\/([^/]+)\/resources\/views\//, 'templates/$1/');
                }

                // Prebuilt extension/theme bundles are browser-only (they resolve Vue and the SDK
                // through the import map), so SSR renders from the core bundle; pages missing
                // there make SSR fail and Inertia falls back to client-side rendering.
                if (name.startsWith('Extensions/')) {
                    const componentPath = name.slice('Extensions/'.length);
                    const pages = import.meta.glob<DefineComponent>('../../extension/*/src/Resources/js/pages/**/*.vue');
                    const entry = Object.entries(pages).find(([key]) => key.endsWith(`/pages/${componentPath}.vue`));
                    if (entry) return entry[1]();
                    throw new Error(`Extension page not found: ${name}`);
                }

                if (name.startsWith('templates/')) {
                    return resolveTemplatePage(name);
                }

                return resolvePageComponent(
                    `./pages/${name}.vue`,
                    import.meta.glob<DefineComponent>('./pages/**/*.vue'),
                );
            },
            setup: ({ App, props, plugin }) =>
                createSSRApp({ render: () => h(App, props) }).use(plugin),
        }),
    { cluster: true },
);
