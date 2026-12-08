import { cpSync, existsSync, mkdirSync, rmSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

export const CORE_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

/**
 * @param {string[]} argv
 * @returns {{ name: string | undefined, publish: boolean, path: string | undefined, out: string | undefined }}
 */
export function parseArgs(argv) {
    const options = { name: undefined, publish: true, path: undefined, out: undefined };

    for (let i = 0; i < argv.length; i++) {
        const arg = argv[i];

        if (arg === '--no-publish') {
            options.publish = false;
        } else if (arg === '--path' || arg === '--out') {
            options[arg.slice(2)] = argv[++i];
        } else if (arg.startsWith('--path=') || arg.startsWith('--out=')) {
            const [key, value] = arg.slice(2).split('=');
            options[key] = value;
        } else if (! arg.startsWith('-') && ! options.name) {
            options.name = arg;
        }
    }

    return options;
}

export function fail(message) {
    console.error(`\n✖ ${message}\n`);
    process.exit(1);
}

/**
 * Build an extension/theme frontend into {root}/build with vite.extension.config.ts and,
 * unless disabled, mirror it to the public path the runtime loads it from.
 *
 * @param {{ kind: 'extension' | 'theme', name: string, root: string, out?: string, publishTo: string, publish: boolean }} options
 */
export async function buildBundle({ kind, name, root, out, publishTo, publish }) {
    const outDir = out ? path.resolve(out) : path.join(root, 'build');

    process.env.CARTXIS_BUNDLE_KIND = kind;
    process.env.CARTXIS_BUNDLE_NAME = name;
    process.env.CARTXIS_BUNDLE_ROOT = root;
    process.env.CARTXIS_BUNDLE_OUT = outDir;

    const { build } = await import('vite');

    console.log(`Building ${kind} "${name}" from ${path.relative(CORE_ROOT, root) || root}`);

    try {
        await build({ configFile: path.join(CORE_ROOT, 'vite.extension.config.ts'), mode: 'production' });
    } catch (error) {
        fail(error instanceof Error ? error.message : String(error));
    }

    if (! existsSync(path.join(outDir, 'manifest.json'))) {
        fail(`Build finished without ${path.join(outDir, 'manifest.json')}.`);
    }

    console.log(`\n✔ Built ${path.relative(CORE_ROOT, outDir) || outDir}`);

    if (publish) {
        rmSync(publishTo, { recursive: true, force: true });
        mkdirSync(path.dirname(publishTo), { recursive: true });
        cpSync(outDir, publishTo, { recursive: true });
        console.log(`✔ Published to ${path.relative(CORE_ROOT, publishTo)}`);
    }
}
