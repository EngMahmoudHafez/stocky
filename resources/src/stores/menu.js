import { defineStore } from 'pinia';
import { MENU, resolveTarget } from '../config/menu';
import { applyMenuOrder } from '../lib/menuOrder';
import { useAuthStore } from './auth';

function filterDisabledPaths(entries, pathEnabled) {
    return entries.flatMap(entry => {
        if (entry.children) {
            const children = filterDisabledPaths(entry.children, pathEnabled);
            return children.length ? [{ ...entry, children }] : [];
        }
        const path = entry.href || resolveTarget(entry.to)?.path || '';
        return pathEnabled(path) ? [entry] : [];
    });
}

/**
 * Drops nested entries tagged with a `module` that is switched off (e.g. the
 * service reports under Reports while Service & Maintenance is disabled), and
 * any sub-group left empty by that.
 */
function filterDisabledModules(entries, moduleEnabled) {
    return entries.flatMap(entry => {
        if (entry.module && !moduleEnabled(entry.module)) return [];
        if (entry.children) {
            const children = filterDisabledModules(entry.children, moduleEnabled);
            return children.length ? [{ ...entry, children }] : [];
        }
        return [entry];
    });
}

/**
 * The navigation actually rendered by the sidebars: the default MENU arranged
 * per the admin-saved order (Settings → Sidebar Menu). The saved order arrives
 * with get_user_auth (auth.user.sidebar_menu_order), so this recomputes both at
 * boot and live when the manager saves a new arrangement.
 */
export const useMenuStore = defineStore('menu', {
    getters: {
        menu() {
            const auth = useAuthStore();
            const order = auth.user && auth.user.sidebar_menu_order;
            let arranged = MENU;
            if (Array.isArray(order) && order.length) {
                try {
                    arranged = applyMenuOrder(order);
                } catch (e) {
                    // A malformed saved order must never take the navigation down.
                    arranged = MENU;
                }
            }
            // Drop top-level groups whose module the admin switched off
            // (Settings → Modules). Recomputes live when the toggles save.
            const enabledGroups = filterDisabledModules(
                arranged.filter(entry => auth.moduleEnabled(entry.key)),
                auth.moduleEnabled,
            );
            return auth.user?.is_saas_tenant
                ? enabledGroups
                : filterDisabledPaths(enabledGroups, auth.adminPathEnabled);
        },
    },
});
