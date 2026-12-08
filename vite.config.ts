import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { readFileSync } from 'node:fs';
import { defineConfig } from 'vite';

const sdkRegistry = JSON.parse(readFileSync(new URL('./resources/js/sdk/registry.json', import.meta.url), 'utf8')) as {
    runtime: Record<string, string>;
    modules: Record<string, string>;
};

// Each SDK module is its own entry so extension/theme bundles can import it through the import map.
const sdkEntries = [...new Set([...Object.values(sdkRegistry.runtime), ...Object.values(sdkRegistry.modules)])];

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/js/app.ts',
                ...sdkEntries,
            ],
            ssr: 'resources/js/ssr.ts',
            refresh: true,
        }),
        tailwindcss(),
        wayfinder({
            formVariants: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
    ],
    resolve: {
        alias: [
            { find: '@admin', replacement: '/resources/admin' },
            { find: '@templates', replacement: '/templates/storefront' },
            { find: '@', replacement: '/resources/js' },
        ],
    },
    build: {
        chunkSizeWarningLimit: 1000,
        rollupOptions: {
            // SDK entry chunks must keep their export names; extension bundles import them by name.
            preserveEntrySignatures: 'exports-only',
        },
    },
});
