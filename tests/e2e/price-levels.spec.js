import { test, expect } from '@playwright/test';
import { openPos, cartRows, scan } from './helpers.js';

// Price levels (E2eSeeder): «سلمى ياسر» is a «جملة» customer and the piece
// IQ-TEE-CRM-L has its own «جملة» price, 280 (the formula would give its 299 wholesale; the walk-in customer pays 349).
const PIECE = 'IQ-TEE-CRM-L';
const CUSTOMER = 'سلمى ياسر';

test("picking a customer with a level re-prices the cart at the item's level price", async ({ page }) => {
    await openPos(page);
    await scan(page, PIECE);
    const row = cartRows(page).first();
    await expect(row).toContainText('349');

    await page.locator('.pos-cust-trigger').click();
    await page.locator('.cust-drawer-search input').fill(CUSTOMER);
    await page.locator('.cust-drawer-card').filter({ hasText: CUSTOMER }).click();
    await expect(row).toContainText('280');
    await expect(row).not.toContainText('349');

    // Back to no customer: the normal price again.
    await page.locator('.pos-cust-trigger').click();
    await page.locator('.cust-drawer-card-clear').click();
    await expect(row).toContainText('349');
});
