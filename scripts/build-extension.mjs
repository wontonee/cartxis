#!/usr/bin/env node
/**
 * npm run build:extension -- <code> [--no-publish] [--path <dir>]
 *
 * Builds extension/<code>/src/Resources/js/pages/** into extension/<code>/build (manifest.json + assets,
 * base /extension/<code>/build/) and publishes it to public/extension/<code>/build.
 */
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { buildBundle, CORE_ROOT, fail, parseArgs } from './lib/build-bundle.mjs';

const args = parseArgs(process.argv.slice(2));

if (! args.name && ! args.path) {
    fail('Usage: npm run build:extension -- <code> [--no-publish] [--path <extension dir>]');
}

function readManifest(dir) {
    const file = path.join(dir, 'extension.json');

    return existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) : null;
}

function findExtension(code) {
    const extensionsDir = path.join(CORE_ROOT, 'extension');
    const direct = path.join(extensionsDir, code);

    if (readManifest(direct)) {
        return direct;
    }

    for (const entry of existsSync(extensionsDir) ? readdirSync(extensionsDir) : []) {
        const dir = path.join(extensionsDir, entry);

        if (readManifest(dir)?.code === code) {
            return dir;
        }
    }

    return null;
}

const root = args.path ? path.resolve(args.path) : findExtension(args.name);

if (! root || ! readManifest(root)) {
    fail(`Extension "${args.name ?? args.path}" not found (looked for extension/*/extension.json).`);
}

const code = readManifest(root).code || path.basename(root);

if (! existsSync(path.join(root, 'src/Resources/js/pages'))) {
    fail(`Extension "${code}" has no src/Resources/js/pages directory — nothing to build.`);
}

await buildBundle({
    kind: 'extension',
    name: code,
    root,
    out: args.out,
    publishTo: path.join(CORE_ROOT, 'public/extension', code, 'build'),
    publish: args.publish,
});
