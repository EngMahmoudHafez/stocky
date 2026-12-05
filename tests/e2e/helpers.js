import { expect } from '@playwright/test';

// Matches database/seeders/E2eSeeder.php (test-only account on the e2e DB).
export const CASHIER = { email: 'cashier@iraqi.example', password: 'e2e-cashier-only' };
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
export async function openPos(page) {
    await login(page);
    await page.goto('/next/pos');
    await expect(page.locator('.pos-shell-search-input')).toBeVisible();
    const picker = page.getByRole('button', { name: BRANCH });
    if (await picker.isVisible().catch(() => false)) await picker.click();
    else {
        await page.getByText('اختر الفرع أو المخزن').click();
        await page.getByRole('button', { name: BRANCH }).click();
    }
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
