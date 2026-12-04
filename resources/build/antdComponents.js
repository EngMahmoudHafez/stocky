/**
 * Vite plugin: import Ant Design Vue components where they are used.
 *
 * `app.use(Antd)` registered every Ant component globally, so all of them
 * (Table, DatePicker, Select, Form, Calendar, Transfer, ...) sat in the entry
 * bundle and loaded before any page. Instead, each SFC now imports the Ant
 * components its own template uses, and Rollup puts them in the page chunks
 * (shared chunks when several pages use them). The entry keeps only what the
 * shell (App.vue, AdminLayout and its components) renders.
 *
 * How: in a compiled .vue module, Vue emits `_resolveComponent("a-button")`
 * for a tag it cannot resolve locally. This rewrites each such call to a
 * named import from 'ant-design-vue' (a-button -> Button, a-form-item ->
 * FormItem, a-select-option -> SelectOption, ...) — the same mapping
 * unplugin-vue-components' AntDesignVueResolver uses, without the package.
 *
 * Guards (the build FAILS rather than shipping a silent unknown element,
 * since nothing registers Ant components globally any more):
 *   - an <a-*> tag that is not an ant-design-vue export;
 *   - any `resolveComponent("a-...")` left in a module after the rewrite.
 * Ant components referenced only from JS (h('a-tag'), :is="'a-tag'") are NOT
 * handled — import those by name, e.g. `import { Tag } from 'ant-design-vue'`.
 */
import { readFileSync } from 'node:fs';
import { join, relative } from 'node:path';

// Every name ant-design-vue exports from its components barrel.
function antdExportNames(root) {
    const src = readFileSync(join(root, 'node_modules/ant-design-vue/es/components.js'), 'utf8');
    const names = new Set();
    for (const m of src.matchAll(/export \{ default as (\w+)((?:, \w+)*) \} from '\.\/[\w-]+'/g)) {
        names.add(m[1]);
        m[2].split(',').map(s => s.trim()).filter(Boolean).forEach(n => names.add(n));
    }
    return names;
}

const pascal = tag => tag.split('-').map(s => s[0].toUpperCase() + s.slice(1)).join('');

export default function antdComponents({ root, srcDir }) {
    let exportNames = null;
    return {
        name: 'stocky-antd-components',
        // After @vitejs/plugin-vue has compiled the template to a render function.
        enforce: 'post',
        transform(code, id) {
            if (id.includes('?') || !id.endsWith('.vue') || !id.startsWith(srcDir)) return null;
            exportNames ??= antdExportNames(root);
            const used = new Set();
            const out = code.replace(/\b_resolveComponent\("a-([a-z0-9-]+)"(?:, true)?\)/g, (m, tag) => {
                const name = pascal(tag);
                if (!exportNames.has(name)) {
                    this.error(`<a-${tag}> in ${relative(root, id)} is not an ant-design-vue export`);
                }
                used.add(name);
                return `__antd_${name}`;
            });
            if (/resolveComponent\(\s*["']a-/.test(out)) {
                this.error(`${relative(root, id)}: an <a-*> component was left to global resolution`);
            }
            if (!used.size) return null;
            const imports = [...used].map(n => `${n} as __antd_${n}`).join(', ');
            return { code: `import { ${imports} } from 'ant-design-vue';\n${out}`, map: null };
        },
    };
}
