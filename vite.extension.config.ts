/**
 * Vite config for prebuilt extension/theme frontends. Driven by scripts/build-extension.mjs
 * and scripts/build-theme.mjs (npm run build:extension -- <code>, npm run build:theme -- <slug>).
 *
 * The bundle shares core's runtime: Vue, Inertia, Pinia, vue-i18n, axios and the SDK modules in
 * resources/js/sdk/registry.json stay external and resolve through core's import map at runtime.
 * See docs/EXTENSION_FRONTEND.md.
 */
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import { createHash } from 'node:crypto';
import { mkdirSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import postcss from 'postcss';
import { defineConfig, type Plugin, type Rollup } from 'vite';
import * as vueCompiler from 'vue/compiler-sfc';

const CORE_ROOT = path.dirname(fileURLToPath(import.meta.url));
const SDK_PREFIX = '@cartxis/sdk/';
const CSS_ENTRY = 'cartxis-bundle.css';

type BundleKind = 'extension' | 'theme';

const kind = process.env.CARTXIS_BUNDLE_KIND as BundleKind | undefined;
const bundleRoot = process.env.CARTXIS_BUNDLE_ROOT;
const bundleName = process.env.CARTXIS_BUNDLE_NAME;

if ((kind !== 'extension' && kind !== 'theme') || ! bundleRoot || ! bundleName) {
    throw new Error('vite.extension.config.ts is driven by npm run build:extension -- <code> or npm run build:theme -- <slug>.');
}

const root = path.resolve(bundleRoot);
const outDir = path.resolve(process.env.CARTXIS_BUNDLE_OUT || path.join(root, 'build'));
const base = kind === 'extension' ? `/extension/${bundleName}/build/` : `/templates/${bundleName}/build/`;

const registry = JSON.parse(readFileSync(path.join(CORE_ROOT, 'resources/js/sdk/registry.json'), 'utf8')) as {
    runtime: Record<string, string>;
    modules: Record<string, string>;
    bundled: string[];
};

const runtimeSpecifiers = new Set(Object.keys(registry.runtime));
const sdkModules = new Set(Object.keys(registry.modules));

// Packages whose internals would create a second Vue/Inertia instance if bundled.
const REDIRECTS: Record<string, string> = {
    '@vue/runtime-core': 'vue',
    '@vue/runtime-dom': 'vue',
    '@vue/reactivity': 'vue',
};
const FORBIDDEN_PACKAGES: Record<string, string> = {
    '@inertiajs/core': "import from '@inertiajs/vue3' instead",
    '@vue/server-renderer': 'server rendering is not supported in prebuilt bundles',
};

function walk(dir: string, accept: (file: string) => boolean, out: string[] = []): string[] {
    let entries: string[];

    try {
        entries = readdirSync(dir);
    } catch {
        return out;
    }

    for (const entry of entries) {
        if (entry.startsWith('.') || entry.startsWith('._') || ['node_modules', 'build', '__MACOSX'].includes(entry)) {
            continue;
        }

        const full = path.join(dir, entry);

        if (statSync(full).isDirectory()) {
            walk(full, accept, out);
        } else if (accept(full)) {
            out.push(full);
        }
    }

    return out;
}

const isVue = (file: string) => file.endsWith('.vue');
const sourceDirs = kind === 'extension'
    ? [path.join(root, 'src/Resources/js')]
    : [path.join(root, 'resources'), path.join(root, 'blocks')];
const pageInputs = kind === 'extension'
    ? walk(path.join(root, 'src/Resources/js/pages'), isVue)
    : [...walk(path.join(root, 'resources/views'), isVue), ...walk(path.join(root, 'blocks'), isVue)];

if (pageInputs.length === 0) {
    throw new Error(`No Vue pages found in ${root} (${kind === 'extension' ? 'src/Resources/js/pages' : 'resources/views, blocks'}).`);
}

/** "@/components/ui/button/index.ts" -> "components/ui/button" */
function sdkKey(specifier: string): string {
    return specifier.replace(/\.(vue|ts|js|mjs)$/, '').replace(/\/index$/, '');
}

function sdkKeyForCoreFile(file: string): string | null {
    const relative = path.relative(CORE_ROOT, file).split(path.sep).join('/');

    for (const [key, src] of Object.entries(registry.modules)) {
        if (src === relative) {
            return key;
        }
    }

    return null;
}

function isInside(file: string, dir: string): boolean {
    const relative = path.relative(dir, file);

    return relative !== '' && ! relative.startsWith('..') && ! path.isAbsolute(relative);
}

/**
 * Core's app.css minus its @source globs (a referenced stylesheet still contributes its sources,
 * which would pull every core utility into the bundle). Relative imports are made absolute.
 */
function writeCoreCssReference(): string {
    const appCssDir = path.join(CORE_ROOT, 'resources/css');
    const css = readFileSync(path.join(appCssDir, 'app.css'), 'utf8')
        .replace(/^\s*@source\s[^;]*;\s*$/gm, '')
        .replace(/@import\s+(['"])(\.{1,2}\/[^'"]+)\1/g, (_match, quote: string, file: string) => `@import ${quote}${path.join(appCssDir, file)}${quote}`);
    const target = path.join(CORE_ROOT, 'node_modules/.cache/cartxis-bundles/core-reference.css');

    mkdirSync(path.dirname(target), { recursive: true });
    writeFileSync(target, css);

    return target;
}

const supportedList = () => [
    ...runtimeSpecifiers,
    ...[...sdkModules].map((key) => (key.startsWith('templates/') ? SDK_PREFIX + key : `@/${key}`)),
].join(', ');

function unsupported(specifier: string, importer: string | undefined, reason: string): never {
    const file = importer ? path.relative(root, importer.split('?')[0]) : null;

    throw new Error(
        `[cartxis] Unsupported core import "${specifier}"${file ? ` in ${file}` : ''}: ${reason}\n`
        + `Prebuilt ${kind}s may import from core only: ${supportedList()}, and @/${registry.bundled.join('**, @/')}** (bundled).\n`
        + 'Copy anything else into your own sources, or ask for it to be added to resources/js/sdk/registry.json.',
    );
}

/**
 * Keeps the shared runtime + SDK external, bundles stateless helpers, rejects everything else from core,
 * and records which SDK modules each chunk imports (manifest `sdkImports`) so the loader can add their CSS.
 */
function cartxisSdk(): Plugin {
    const sdkImportsByFile = new Map<string, string[]>();
    const renamedFiles = new Map<string, string>();

    return {
        name: 'cartxis:sdk',
        enforce: 'pre',

        async resolveId(source, importer, options) {
            if (source === CSS_ENTRY) {
                return path.join(root, CSS_ENTRY);
            }

            if (runtimeSpecifiers.has(source)) {
                return { id: source, external: true };
            }

            if (REDIRECTS[source]) {
                return { id: REDIRECTS[source], external: true };
            }

            if (FORBIDDEN_PACKAGES[source]) {
                unsupported(source, importer, FORBIDDEN_PACKAGES[source]);
            }

            if (source.startsWith(SDK_PREFIX)) {
                const key = source.slice(SDK_PREFIX.length);

                return sdkModules.has(key)
                    ? { id: source, external: true }
                    : unsupported(source, importer, 'not part of the Cartxis SDK');
            }

            if (source.startsWith('@/')) {
                const subpath = source.slice(2);
                const key = sdkKey(subpath);

                if (sdkModules.has(key)) {
                    return { id: SDK_PREFIX + key, external: true };
                }

                if (registry.bundled.some((prefix) => subpath.startsWith(prefix) || `${subpath}/` === prefix)) {
                    return this.resolve(path.join(CORE_ROOT, 'resources/js', subpath), importer, { ...options, skipSelf: true });
                }

                unsupported(source, importer, 'not part of the Cartxis SDK');
            }

            if (source.startsWith('@admin/')) {
                unsupported(source, importer, 'admin internals are not exposed');
            }

            if (source.startsWith('@templates/')) {
                const match = source.match(/^@templates\/[^/]+\/([^/]+)\/resources\/views\/(.+)$/);

                if (match && kind === 'theme' && match[1] === bundleName) {
                    return this.resolve(path.join(root, 'resources/views', match[2]), importer, { ...options, skipSelf: true });
                }

                const key = match ? `templates/${match[1]}/${sdkKey(match[2])}` : null;

                return key && sdkModules.has(key)
                    ? { id: SDK_PREFIX + key, external: true }
                    : unsupported(source, importer, 'only the SDK-listed cartxis-default theme components are shared');
            }

            // Relative/absolute paths that escape into core sources must go through the SDK too.
            if (importer && (source.startsWith('.') || path.isAbsolute(source))) {
                const resolved = await this.resolve(source, importer, { ...options, skipSelf: true });
                const file = resolved?.id.split('?')[0];

                if (! file || isInside(file, root) || ! isInside(file, CORE_ROOT)) {
                    return resolved;
                }

                if (isInside(file, path.join(CORE_ROOT, 'resources/js')) || isInside(file, path.join(CORE_ROOT, 'templates'))) {
                    const key = sdkKeyForCoreFile(file);

                    if (key) {
                        return { id: SDK_PREFIX + key, external: true };
                    }

                    const coreRelative = path.relative(path.join(CORE_ROOT, 'resources/js'), file).split(path.sep).join('/');

                    if (registry.bundled.some((prefix) => coreRelative.startsWith(prefix))) {
                        return resolved;
                    }

                    unsupported(source, importer, `resolves to core file ${path.relative(CORE_ROOT, file)}`);
                }

                return resolved;
            }

            return null;
        },

        load(id) {
            if (id !== path.join(root, CSS_ENTRY)) {
                return null;
            }

            const sources = sourceDirs.map((dir) => `@source "${dir}";`).join('\n');

            // Core's theme tokens and custom variants by reference only; emit just the utilities this bundle uses.
            return [
                `@reference "${writeCoreCssReference()}";`,
                `@import "${path.join(CORE_ROOT, 'node_modules/tailwindcss/utilities.css')}" layer(utilities) source(none);`,
                sources,
            ].join('\n');
        },

        generateBundle: {
            order: 'post',
            handler(_options, bundle: Rollup.OutputBundle) {
                const coreUtilities = readCoreUtilitySignatures(this.warn.bind(this));

                for (const asset of Object.values(bundle)) {
                    if (coreUtilities && asset.type === 'asset' && asset.names.includes(CSS_ENTRY)) {
                        asset.source = demoteCoreUtilities(String(asset.source), coreUtilities);

                        // The file name was hashed before the rewrite; re-hash so caches see the new content.
                        const hash = createHash('sha256').update(asset.source).digest('base64url').slice(0, 8);
                        const fileName = asset.fileName.replace(/-[\w-]{8}\.css$/, `-${hash}.css`);

                        if (fileName !== asset.fileName) {
                            delete bundle[asset.fileName];
                            renamedFiles.set(asset.fileName, fileName);
                            asset.fileName = fileName;
                            bundle[fileName] = asset;
                        }
                    }
                }

                recordSdkImports(bundle);
            },
        },

        writeBundle(options) {
            const manifestPath = path.join(options.dir ?? outDir, 'manifest.json');
            const manifest = JSON.parse(readFileSync(manifestPath, 'utf8')) as Record<string, { file: string; sdkImports?: string[] }>;

            for (const entry of Object.values(manifest)) {
                entry.file = renamedFiles.get(entry.file) ?? entry.file;

                const sdkImports = sdkImportsByFile.get(entry.file);

                if (sdkImports) {
                    entry.sdkImports = sdkImports;
                }
            }

            writeFileSync(manifestPath, JSON.stringify(manifest, null, 2));
        },
    };

    function recordSdkImports(bundle: Rollup.OutputBundle): void {
        for (const chunk of Object.values(bundle)) {
            if (chunk.type === 'chunk') {
                const sdkImports = chunk.imports.filter((id) => id.startsWith(SDK_PREFIX));

                if (sdkImports.length > 0) {
                    sdkImportsByFile.set(chunk.fileName, sdkImports);
                }
            }
        }
    }
}

/** Identity of a utility rule: its selector (plus wrapping at-rules), not its declarations. */
function utilitySignature(node: postcss.ChildNode): string {
    if (node.type === 'rule') {
        return `rule:${node.selector}`;
    }

    if (node.type === 'atrule') {
        return `@${node.name} ${node.params}{${(node.nodes ?? []).map(utilitySignature).join(',')}}`;
    }

    return node.type;
}

/** Utility rules in core's built stylesheet (public/build), or null when core has not been built. */
function readCoreUtilitySignatures(warn: (message: string) => void): Set<string> | null {
    const manifestPath = path.join(CORE_ROOT, 'public/build/manifest.json');
    let cssFiles: string[] = [];

    try {
        cssFiles = JSON.parse(readFileSync(manifestPath, 'utf8'))['resources/js/app.ts']?.css ?? [];
    } catch {
        // handled below
    }

    if (cssFiles.length === 0) {
        warn('Core bundle not built (public/build/manifest.json); utilities shared with core will not be de-duplicated. Run npm run build first.');

        return null;
    }

    const signatures = new Set<string>();

    for (const file of cssFiles) {
        postcss.parse(readFileSync(path.join(CORE_ROOT, 'public/build', file), 'utf8')).walkAtRules('layer', (layer) => {
            if (layer.params === 'utilities') {
                layer.each((node) => {
                    signatures.add(utilitySignature(node));
                });
            }
        });
    }

    return signatures;
}

/**
 * Both stylesheets put utilities in @layer utilities and the bundle loads last, so a utility it
 * repeats (e.g. `.hidden`) would beat core's responsive variants (`lg:flex`) on core components.
 * Utilities core already ships move to @layer components: they only apply if a future core stops
 * shipping them. Bundle-only utilities stay in @layer utilities.
 */
function demoteCoreUtilities(css: string, coreUtilities: Set<string>): string {
    const root = postcss.parse(css);

    root.walkAtRules('layer', (layer) => {
        if (layer.params !== 'utilities' || layer.parent?.type !== 'root') {
            return;
        }

        const fallback = postcss.atRule({ name: 'layer', params: 'components' });

        layer.each((node) => {
            if (coreUtilities.has(utilitySignature(node))) {
                fallback.append(node.clone());
                node.remove();
            }
        });

        if (fallback.nodes?.length) {
            layer.before(fallback);
        }
    });

    return root.toString();
}

export default defineConfig({
    root,
    base,
    envDir: CORE_ROOT,
    publicDir: false,
    clearScreen: false,
    plugins: [
        cartxisSdk(),
        tailwindcss(),
        vue({
            compiler: vueCompiler,
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
    ],
    build: {
        outDir,
        emptyOutDir: true,
        manifest: 'manifest.json',
        copyPublicDir: false,
        chunkSizeWarningLimit: 1000,
        rollupOptions: {
            input: [...pageInputs, CSS_ENTRY],
            // Page/block entry chunks must keep their default export for the runtime loader.
            preserveEntrySignatures: 'exports-only',
        },
    },
});
