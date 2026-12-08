#!/usr/bin/env node
/**
 * npm run build:theme -- <slug> [--no-publish] [--path <theme dir>]
 *
 * Builds templates/storefront/<category>/<slug>/{resources/views,blocks}/**.vue into
 * <theme>/build (manifest.json + assets, base /templates/<slug>/build/) and publishes it
 * to public/templates/<slug>/build.
 */
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { buildBundle, CORE_ROOT, fail, parseArgs } from './lib/build-bundle.mjs';

const args = parseArgs(process.argv.slice(2));

if (! args.name && ! args.path) {
    fail('Usage: npm run build:theme -- <slug> [--no-publish] [--path <theme dir>]');
}

function readThemeJson(dir) {
    const file = path.join(dir, 'theme.json');

    return existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) : null;
}

function findTheme(slug) {
    const storefront = path.join(CORE_ROOT, 'templates/storefront');

    for (const category of existsSync(storefront) ? readdirSync(storefront) : []) {
        const dir = path.join(storefront, category, slug);

        if (readThemeJson(dir)) {
            return dir;
        }
    }

    return null;
}

const root = args.path ? path.resolve(args.path) : findTheme(args.name);

if (! root || ! readThemeJson(root)) {
    fail(`Theme "${args.name ?? args.path}" not found (looked for templates/storefront/*/${args.name}/theme.json).`);
}

const slug = readThemeJson(root).slug || path.basename(root);

await buildBundle({
    kind: 'theme',
    name: slug,
    root,
    out: args.out,
    publishTo: path.join(CORE_ROOT, 'public/templates', slug, 'build'),
    publish: args.publish,
});
