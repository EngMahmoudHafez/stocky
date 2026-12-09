import { test, expect } from '@playwright/test';
import { openPos, cartRows, scan, MANAGER } from './helpers.js';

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

// «فرع المنصورة» sells at «VIP» (349 − 5 % = 331.55) to customers without a level.
test('a branch level prices the walk-in customer at that branch only', async ({ page }) => {
    await openPos(page, MANAGER);
    const switchBranch = async (name) => {
        await page.locator('.pos-wh-trigger').first().click();
        await page.getByRole('button', { name }).click();
        await expect(page.locator('.pos-shell-product-card').first()).toBeVisible();
    };

    await switchBranch(/فرع المنصورة/);
    await scan(page, PIECE);
    const row = cartRows(page).first();
    await expect(row).toContainText('331.55');

    // A customer's own level wins over the branch's.
    await page.locator('.pos-cust-trigger').click();
    await page.locator('.cust-drawer-search input').fill(CUSTOMER);
    await page.locator('.cust-drawer-card').filter({ hasText: CUSTOMER }).click();
    await expect(row).toContainText('280');

    // Opening the POS again on that branch: the walk-in customer gets it from the start.
    await page.reload();
    await expect(page.locator('.pos-shell-search-input')).toBeVisible();
    await page.waitForTimeout(300);
    if (!(await page.locator('.pos-wh-trigger').first().textContent()).includes('المنصورة')) {
        await switchBranch(/فرع المنصورة/);
    }
    await page.waitForTimeout(400);
    await scan(page, PIECE);
    await expect(cartRows(page).first()).toContainText('331.55');

    // Another branch: normal prices.
    await switchBranch(/فرع الزرقا/);
    await page.waitForTimeout(400);
    await scan(page, PIECE);
    await expect(cartRows(page).first()).toContainText('349');
});
