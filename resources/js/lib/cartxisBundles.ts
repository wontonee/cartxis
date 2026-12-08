/**
 * Runtime loader for prebuilt extension/theme frontends.
 *
 * Extensions and themes ship their own Vite build (see docs/EXTENSION_FRONTEND.md),
 * published to public/extension/{code}/build and public/templates/{slug}/build.
 * Their chunks import Vue, Inertia, Pinia, vue-i18n, axios and `@cartxis/sdk/*`
 * through the import map rendered by resources/views/partials/cartxis-importmap.blade.php,
 * so they share core's single runtime and store instances.
 */

export interface CartxisBundle {
    base: string;
    manifest: string;
}

export interface CartxisExtensionBundle extends CartxisBundle {
    pages: string[];
}

export interface CartxisThemeBundle extends CartxisBundle {
    slug: string;
}

export interface CartxisBundles {
    extensions: Record<string, CartxisExtensionBundle>;
    theme: CartxisThemeBundle | null;
}

type ManifestChunk = {
    file: string;
    src?: string;
    isEntry?: boolean;
    imports?: string[];
    css?: string[];
    sdkImports?: string[];
};

type Manifest = Record<string, ManifestChunk>;

const EMPTY: CartxisBundles = { extensions: {}, theme: null };

let bundles: CartxisBundles | null = null;
let sdkCss: Record<string, string[]> | null = null;
const manifests = new Map<string, Promise<Manifest>>();
const stylesheets = new Map<string, Promise<void>>();

function readInitialBundles(): CartxisBundles | null {
    if (typeof document === 'undefined') {
        return null;
    }

    try {
        const page = document.querySelector<HTMLElement>('[data-page]')?.dataset.page;

        return (page ? JSON.parse(page)?.props?.cartxisBundles : null) ?? null;
    } catch {
        return null;
    }
}

export function setCartxisBundles(value: unknown): void {
    if (value && typeof value === 'object') {
        bundles = value as CartxisBundles;
    }
}

export function getCartxisBundles(): CartxisBundles {
    if (! bundles) {
        bundles = readInitialBundles();
    }

    return bundles ?? EMPTY;
}

/**
 * Bundle of the active extension serving "Extensions/{prefix}/..." pages.
 */
export function findExtensionBundle(componentPath: string): CartxisExtensionBundle | null {
    const prefix = componentPath.split('/')[0];

    return Object.values(getCartxisBundles().extensions ?? {}).find((bundle) => bundle.pages?.includes(prefix)) ?? null;
}

export function findThemeBundle(slug: string | null | undefined): CartxisThemeBundle | null {
    const theme = getCartxisBundles().theme;

    return slug && theme?.slug === slug ? theme : null;
}

function readSdkCss(): Record<string, string[]> {
    if (sdkCss === null) {
        try {
            sdkCss = JSON.parse(document.getElementById('cartxis-sdk-css')?.textContent || '{}');
        } catch {
            sdkCss = {};
        }
    }

    return sdkCss!;
}

function loadManifest(url: string): Promise<Manifest> {
    let pending = manifests.get(url);

    if (! pending) {
        pending = fetch(url, { credentials: 'same-origin' }).then((response) => {
            if (! response.ok) {
                throw new Error(`Bundle manifest ${url} returned ${response.status}`);
            }

            return response.json() as Promise<Manifest>;
        });
        pending.catch(() => manifests.delete(url));
        manifests.set(url, pending);
    }

    return pending;
}

function loadStylesheet(href: string): Promise<void> {
    const absolute = new URL(href, window.location.href).href;
    const existing = stylesheets.get(absolute);

    if (existing) {
        return existing;
    }

    const alreadyLinked = Array.from(document.querySelectorAll<HTMLLinkElement>('link[rel="stylesheet"]'))
        .some((link) => link.href === absolute);

    const pending = alreadyLinked
        ? Promise.resolve()
        : new Promise<void>((resolve) => {
            const link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = absolute;
            link.onload = () => resolve();
            link.onerror = () => resolve();
            document.head.appendChild(link);
        });

    stylesheets.set(absolute, pending);

    return pending;
}

function collectDependencies(manifest: Manifest, key: string, css: Set<string>, sdk: Set<string>, seen = new Set<string>()): void {
    const chunk = manifest[key];

    if (! chunk || seen.has(key)) {
        return;
    }

    seen.add(key);
    chunk.css?.forEach((file) => css.add(file));
    chunk.sdkImports?.forEach((specifier) => sdk.add(specifier));
    chunk.imports?.forEach((child) => collectDependencies(manifest, child, css, sdk, seen));
}

/**
 * Import a module from a prebuilt bundle by its manifest key (path relative to the
 * extension/theme root, e.g. "src/Resources/js/pages/SalesChat/Settings.vue").
 * Resolves to null when the bundle does not contain that key.
 */
export async function importFromBundle<T = unknown>(bundle: CartxisBundle, key: string): Promise<T | null> {
    const manifest = await loadManifest(bundle.manifest);
    const chunk = manifest[key];

    if (! chunk) {
        return null;
    }

    const css = new Set<string>();
    const sdk = new Set<string>();

    Object.values(manifest)
        .filter((entry) => entry.isEntry && entry.file.endsWith('.css'))
        .forEach((entry) => css.add(entry.file));

    collectDependencies(manifest, key, css, sdk);

    const sdkStyles = readSdkCss();
    const hrefs = [
        ...[...sdk].flatMap((specifier) => sdkStyles[specifier] ?? []),
        ...[...css].map((file) => bundle.base + file),
    ];

    await Promise.all(hrefs.map(loadStylesheet));

    return (await import(/* @vite-ignore */ bundle.base + chunk.file)) as T;
}

/**
 * Try a prebuilt bundle first and fall back to the core bundle when the bundle is
 * missing, lacks the module, or fails to load.
 */
export async function withBundleFallback<T>(
    load: () => Promise<T | null>,
    fallback: () => Promise<T>,
    label: string,
): Promise<T> {
    try {
        const loaded = await load();

        if (loaded) {
            return loaded;
        }
    } catch (error) {
        console.warn(`[cartxis] Could not load ${label} from its prebuilt bundle; using the core bundle.`, error);
    }

    return fallback();
}
