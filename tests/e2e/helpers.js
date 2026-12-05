import { expect } from '@playwright/test';

// Matches database/seeders/E2eSeeder.php (test-only account on the e2e DB).
export const CASHIER = { email: 'cashier@iraqi.example', password: 'e2e-cashier-only' };
export const MANAGER = { email: 'manager@iraqi.example', password: 'e2e-manager-only' };
export const BRANCH = /فرع الزرقا/;
export const SKU = 'IQ-JKT-CHR-M';

export async function login(page, user = CASHIER) {
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(user.email);
    await page.locator('input[type="password"]').fill(user.password);
    await page.locator('form button[type="submit"]').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

/** Signs in as the cashier, opens the POS and picks the cashier's branch. */
export async function openPos(page, user = CASHIER) {
    await login(page, user);
    await page.goto('/next/pos');
    await expect(page.locator('.pos-shell-search-input')).toBeVisible();
    // A cashier with no default branch gets the branch picker open on load;
    // otherwise open it from the header and switch to the test branch.
    const picker = page.getByRole('button', { name: BRANCH });
    await page.waitForTimeout(300);
    if (!(await picker.isVisible().catch(() => false))) {
        await page.locator('.pos-wh-trigger').first().click();
    }
    await picker.click();
    await expect(page.locator('.pos-shell-product-card').first()).toBeVisible();
}

export const cartRows = (page) => page.locator('.pos-shell-cart-row');

/** Types a code in the scan box and presses Enter, like a barcode scanner. */
export async function scan(page, code = SKU) {
    const before = await cartRows(page).count();
    const box = page.locator('.pos-shell-search-input');
    await box.click();
    await box.fill(code);
    await box.press('Enter');
    await expect(cartRows(page)).toHaveCount(before + 1);
}
