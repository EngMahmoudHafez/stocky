import { test, expect } from '@playwright/test';
import { openPos, cartRows, scan } from './helpers.js';

// A pack barcode (E2eSeeder: «باكت 3» of IQ-TEE-CRM-L, 990) sells the whole pack.
const PACK = 'IQ-TEE-CRM-L-PK3';
const PIECE = 'IQ-TEE-CRM-L';

test('scanning a pack barcode adds the pack; the piece code adds its own line', async ({ page }) => {
    await openPos(page);

    await scan(page, PACK);
    const packRow = cartRows(page).first();
    await expect(packRow).toContainText(PIECE);
    const packPicker = (row) => row.getByRole('combobox', { name: 'عبوة' });
    await expect(packPicker(packRow).locator('option:checked')).toHaveText(/باكت 3/);
    await expect(packRow).toContainText('990');

    // Same pack again: the same line goes to 2 packs. The POS ignores a scan
    // within 300 ms of the last add ("wait until the product is loaded").
    await page.waitForTimeout(400);
    const box = page.locator('.pos-shell-search-input');
    await box.fill(PACK);
    await box.press('Enter');
    await expect(cartRows(page)).toHaveCount(1);
    await expect(packRow.locator('.pos-qty-input')).toHaveValue('2');

    // The piece's own code: a separate one-piece line.
    await page.waitForTimeout(400);
    await scan(page, PIECE);
    await expect(cartRows(page)).toHaveCount(2);
    await expect(packPicker(cartRows(page).first()).locator('option:checked')).not.toHaveText(/باكت 3/);
});
