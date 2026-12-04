/**
 * Vite plugin: register only the Ant Design Vue components the admin app uses.
 *
 * `app.use(Antd)` pulls every Ant component (Calendar, Cascader, Transfer,
 * Mentions, Tour, QRCode, Watermark, ...) into the entry bundle, used or not.
 * This plugin scans every .vue file under resources/src for `<a-*>` tags at
 * build time and serves `virtual:antd-components`: an array of exactly the
 * Ant components those tags need, which main.js installs with app.use().
 *
 * Registration stays GLOBAL (same as before), so templates and runtime
 * behaviour are unchanged; only components no template uses are dropped.
 * Sub-components (a-form-item, a-select-option, a-tab-pane, ...) are installed
 * by their parent's install(), so the parent is what gets registered.
 *
 * Guard: an `<a-*>` tag that does not map to an Ant export FAILS the build,
 * instead of rendering silently as an unknown element in production. Ant
 * components referenced from JS (h('a-...'), :is="'a-...'") are not supported
 * and would not be found by the scan — import them by name instead.
 */
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';

const VIRTUAL_ID = 'virtual:antd-components';
const RESOLVED_ID = '\0' + VIRTUAL_ID;

// Separate bundles with their own entries — not part of the admin app.
const SKIP_DIRS = new Set(['portal', 'customer-display']);

function vueFiles(dir, out = []) {
    for (const name of readdirSync(dir)) {
        const p = join(dir, name);
        if (statSync(p).isDirectory()) {
            if (!SKIP_DIRS.has(name)) vueFiles(p, out);
        } else if (name.endsWith('.vue')) {
            out.push(p);
        }
    }
    return out;
}

// export name -> the default export (parent component) of the same module,
// parsed from ant-design-vue/es/components.js, e.g. FormItem -> Form.
function antdExportParents(root) {
    const src = readFileSync(join(root, 'node_modules/ant-design-vue/es/components.js'), 'utf8');
    const parentOf = new Map();
    const re = /export \{ default as (\w+)((?:, \w+)*) \} from '\.\/[\w-]+'/g;
    for (const m of src.matchAll(re)) {
        const names = [m[1], ...m[2].split(',').map(s => s.trim()).filter(Boolean)];
        for (const n of names) parentOf.set(n, m[1]);
    }
    return parentOf;
}

const pascal = tag => tag.split('-').map(s => s[0].toUpperCase() + s.slice(1)).join('');

export function scanAntdComponents(root, srcDir) {
    const parentOf = antdExportParents(root);
    const files = vueFiles(srcDir);
    const parents = new Set();
    const unknown = [];
    for (const file of files) {
        const text = readFileSync(file, 'utf8');
        for (const m of text.matchAll(/<a-([a-z][a-z0-9-]*)/g)) {
            const name = pascal(m[1]);
            const parent = parentOf.get(name);
            if (parent) parents.add(parent);
            else unknown.push(`<a-${m[1]}> in ${relative(root, file)}`);
        }
    }
    return { parents: [...parents].sort(), unknown, files };
}

export default function antdComponents({ root, srcDir }) {
    return {
        name: 'stocky-antd-components',
        resolveId(id) {
            return id === VIRTUAL_ID ? RESOLVED_ID : null;
        },
        load(id) {
            if (id !== RESOLVED_ID) return null;
            const { parents, unknown, files } = scanAntdComponents(root, srcDir);
            if (unknown.length) {
                this.error(`Unknown Ant Design Vue tag(s) — not an ant-design-vue export:\n  ${[...new Set(unknown)].join('\n  ')}`);
            }
            // Watch mode: a template gaining a new <a-*> tag regenerates the list.
            files.forEach(f => this.addWatchFile(f));
            return `import { ${parents.join(', ')} } from 'ant-design-vue';\n`
                + `export default [${parents.join(', ')}];\n`;
        },
    };
}
