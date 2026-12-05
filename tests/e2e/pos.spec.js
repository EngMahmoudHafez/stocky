import { test, expect } from '@playwright/test';
import { openPos, cartRows, scan, SKU, MANAGER } from './helpers.js';

// Smoke tests for the cashier's main POS paths. They share one seeded
// database and run in order (workers: 1), so each test only asserts what it
// changed itself.

test.describe('as the cashier', () => {
    test.beforeEach(async ({ page }) => {
        await openPos(page);
    });

    async function blurScanBox(page) {
        // Shortcuts ignore keys typed into fields; click an empty spot first.
        await page.locator('.pos-shell-cart-scroll').click({ position: { x: 20, y: 400 } });
    }

    test('scanning a code adds the item; a product card adds another line', async ({ page }) => {
        await scan(page);
        await expect(cartRows(page).first()).toContainText(SKU);
        await page.locator('.pos-shell-product-card').filter({ hasText: 'IQ-JKT-CHR-S' }).click();
        await expect(cartRows(page)).toHaveCount(2);
    });

    test('hold the sale with F6 and recall it with F7', async ({ page }) => {
        await scan(page);
        await blurScanBox(page);
        await page.keyboard.press('F6');
        await expect(cartRows(page)).toHaveCount(0);

        await page.keyboard.press('F7');
        const drafts = page.locator('.pos-drafts-table');
        await expect(drafts).toBeVisible();
        await drafts.locator('tbody tr').first().locator('button').first().click();
        await expect(cartRows(page)).toHaveCount(1);
        await expect(cartRows(page).first()).toContainText(SKU);
    });

    test('cash sale goes through and lands in the shift drawer', async ({ page }) => {
        await scan(page);
        await page.getByRole('button', { name: /ادفع الآن/ }).click();
        await expect(page.getByText('إتمام الدفع').first()).toBeVisible();
        await page.getByRole('button', { name: /إتمام الدفع/ }).click();
        await expect(cartRows(page)).toHaveCount(0, { timeout: 20_000 });

        // The seeded shift starts at zero, so the cash sale is the drawer's only sale.
        await page.locator('.pos-shell-register-status').click();
        const drawer = page.locator('.ant-drawer-content').filter({ hasText: 'الوردية' });
        await expect(drawer.locator('div, li, tr').filter({ hasText: /^\s*مبيعات نقدي/ }).first()).toContainText('999.00');
    });

    test('shift drawer opens from the register pill', async ({ page }) => {
        await page.locator('.pos-shell-register-status').click();
        const drawer = page.locator('.ant-drawer-content').filter({ hasText: 'الوردية' });
        await expect(drawer).toBeVisible();
        await expect(drawer).toContainText('مفتوحة');
        await expect(drawer.getByRole('button', { name: /إيداع في الدرج/ })).toBeVisible();
        await expect(drawer.getByRole('button', { name: /قفل الوردية/ })).toBeVisible();
    });

    test('F10 price check finds the item without adding it to the cart', async ({ page }) => {
        await blurScanBox(page);
        await page.keyboard.press('F10');
        const modal = page.locator('.ant-modal').filter({ hasText: 'استعلام سعر' });
        await expect(modal).toBeVisible();
        await modal.locator('input').first().fill(SKU);
        await expect(modal).toContainText('999', { timeout: 15_000 });
        await page.keyboard.press('Escape');
        await expect(modal).toBeHidden();
        await expect(cartRows(page)).toHaveCount(0);
    });

    test('calculator works (7 + 8 = 15)', async ({ page }) => {
        await page.locator('.pos-shell-calc-btn').click();
        const calc = page.locator('.pos-calc');
        await expect(calc).toBeVisible();
        await calc.getByRole('button', { name: '7', exact: true }).click();
        await calc.getByRole('button', { name: '+', exact: true }).click();
        await calc.getByRole('button', { name: '8', exact: true }).click();
        await calc.getByRole('button', { name: '=', exact: true }).click();
        await expect(calc.locator('.pos-calc-result')).toHaveText('15');
    });

    test('quick-add customer is hidden for a cashier without Customers_add', async ({ page }) => {
        // The demo cashier role has Customers_view only; the server would refuse.
        await expect(page.locator('.pos-shell-customer-trigger, .pos-shell-header').first()).toBeVisible();
        await expect(page.locator('.pos-shell-quickadd-btn')).toHaveCount(0);
    });

    test('last receipt reprints after a sale (F9)', async ({ page }) => {
        page.on('dialog', (d) => d.dismiss());
        await scan(page);
        await page.getByRole('button', { name: /ادفع الآن/ }).click();
        await page.getByRole('button', { name: /إتمام الدفع/ }).click();
        await expect(cartRows(page)).toHaveCount(0, { timeout: 20_000 });
        await page.keyboard.press('Escape');
        await blurScanBox(page);
        const reprint = page.waitForResponse((r) => /\/api\/sales_print_invoice\/\d+/.test(r.url()) && r.ok());
        await page.keyboard.press('F9');
        const body = await (await reprint).json();
        expect(JSON.stringify(body)).toContain(SKU);
    });

});

test.describe('as the manager', () => {
    test.beforeEach(async ({ page }) => {
        await openPos(page, MANAGER);
    });

    test('quick-add customer creates and selects the customer', async ({ page }) => {
        const name = `عميل اختبار ${Date.now() % 100000}`;
        await page.locator('.pos-shell-quickadd-btn').click();
        const modal = page.locator('.modal-content').filter({ hasText: 'إضافة عميل بسرعة' });
        await expect(modal).toBeVisible();
        await modal.getByPlaceholder('اسم العميل').fill(name);
        await modal.getByPlaceholder('الهاتف').fill('0100000' + String(Date.now() % 10000).padStart(4, '0'));
        await modal.getByRole('button', { name: 'تأكيد' }).click();
        await expect(modal).toBeHidden({ timeout: 15_000 });
        await expect(page.locator('.pos-shell-header')).toContainText(name);
    });
});
