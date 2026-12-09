/**
 * Server-side product lookup for the invoice forms' product picker
 * (GET get_Products_by_warehouse/{id} with `search` + `limit`). The forms used
 * to download every row of the branch and filter in the browser; now they ask
 * the server for at most `limit` ranked rows (exact code/barcode first).
 */
import http from './http';
import { resolveScan } from './scanMatch';

export const PICKER_LIMIT = 30;

/** Stable option key for a picker row: product + variant. */
export function productKey(p) {
    return `${p.id}:${p.product_variant_id ?? 0}`;
}

export async function searchWarehouseProducts(warehouseId, params = {}, search = '', limit = PICKER_LIMIT) {
    if (!warehouseId) return [];
    const rows = await http.get(`get_Products_by_warehouse/${warehouseId}`, {
        ...params,
        search: String(search ?? '').trim(),
        limit,
    });
    return Array.isArray(rows) ? rows : [];
}

/** True when the typed text equals a row's own code (or its barcode). */
export function isExactCode(p, code) {
    const c = String(code ?? '').trim();
    return !!c && (String(p.code ?? '') === c || String(p.barcode ?? '') === c);
}

/**
 * Resolve a scanned/typed code against the server, mirroring the legacy
 * forms' search(): exact code first; for weighing forms a 13-digit scale
 * barcode falls back to its first 7 digits as the product code and digits
 * 7–12 (grams) as the weight; otherwise a single code/barcode match.
 * Returns { product, weight, packId? } or null.
 */
export async function lookupScan(warehouseId, params, rawCode, { weighing = false } = {}) {
    const code = String(rawCode ?? '').trim();
    if (!code || !warehouseId) return null;

    let rows = await searchWarehouseProducts(warehouseId, params, code, 10);

    const exact = rows.filter(p => String(p.code ?? '') === code);
    if (exact.length === 1) return { product: exact[0], weight: null };
    // A box / carton barcode (sale forms): that item, starting on the pack.
    const packs = rows.filter(p => p.scan_pack_id);
    if (!exact.length && packs.length === 1) return { product: packs[0], weight: null, packId: packs[0].scan_pack_id };

    if (weighing && code.length === 13 && !Number.isNaN(Number(code))) {
        const prefixRows = await searchWarehouseProducts(warehouseId, params, code.substring(0, 7), 10);
        rows = rows.concat(prefixRows);
    }

    const hit = resolveScan(rows, code, { weighing });
    return hit ? { product: rows[hit.idx], weight: hit.weight } : null;
}
