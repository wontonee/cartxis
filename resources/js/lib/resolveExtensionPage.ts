import type { DefineComponent } from 'vue';
import { findExtensionBundle, importFromBundle, withBundleFallback } from './cartxisBundles';

type PageModule = { default: DefineComponent };

function coreBundleLoader(componentPath: string): (() => Promise<PageModule>) | null {
    // Transitional: extensions without their own build are still compiled into the core bundle.
    const pages = import.meta.glob<PageModule>('../../../extension/*/src/Resources/js/pages/**/*.vue');
    const entry = Object.entries(pages).find(([key]) => key.endsWith(`/pages/${componentPath}.vue`));

    return entry ? entry[1] : null;
}

/**
 * Resolve "Extensions/{componentPath}" from the extension's own prebuilt bundle,
 * falling back to the core bundle. In dev the source glob wins so HMR keeps working.
 */
export function resolveExtensionPage(componentPath: string): Promise<PageModule> {
    const name = `Extensions/${componentPath}`;
    const core = coreBundleLoader(componentPath);
    const fromCore = () => (core ? core() : Promise.reject(new Error(`Extension page not found: ${name}`)));

    if (import.meta.env.DEV && core) {
        return core();
    }

    const bundle = findExtensionBundle(componentPath);

    return withBundleFallback<PageModule>(
        () => (bundle ? importFromBundle<PageModule>(bundle, `src/Resources/js/pages/${componentPath}.vue`) : Promise.resolve(null)),
        fromCore,
        name,
    );
}
