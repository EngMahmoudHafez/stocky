import { test, expect } from '@playwright/test';
import { login, MANAGER } from './helpers.js';

// E2eSeeder adds «مياه معدنية 600 مل» (IQ-WTR-600) right after the demo
// seed's five products: a single product with specs, a carton of 12 with its
// own barcode, and its own «جملة» price (5.25).
const WATER_ID = 6;

test('the admin product page shows specs, stock per branch, the carton and level prices', async ({ page }) => {
    await login(page, MANAGER);
    await page.goto(`/next/products/${WATER_ID}`);
    await expect(page.locator('.pd-title')).toHaveText('مياه معدنية 600 مل');

    const specs = page.getByTestId('pd-specs');
    await expect(specs).toContainText('الحجم');
    await expect(specs).toContainText('600 مل');

    const stock = page.getByTestId('pd-stock');
    await expect(stock.locator('thead th')).toContainText(['الصنف', 'فرع الزرقا', 'الإجمالي']);
    await expect(stock.locator('tbody tr.ant-table-row').first()).toContainText('336');

    const packs = page.getByTestId('pd-packs');
    await expect(packs.locator('tbody tr.ant-table-row')).toHaveCount(1); // the bottle itself is not listed
    await expect(packs).toContainText('IQ-WTR-600-CTN');
    await expect(packs).toContainText('5.42'); // 65 / 12 per piece

    const levels = page.getByTestId('pd-levels');
    await expect(levels).toContainText('5.25');
    await expect(levels).toContainText('سعر خاص');
});

test('a variant product shows its price range and stock as variants × branches', async ({ page }) => {
    await login(page, MANAGER);
    await page.goto('/next/products/1');
    await expect(page.locator('.pd-stat-value').first()).toContainText('349');
    await expect(page.locator('.pd-stat-value').first()).not.toContainText('0.00');

    const stock = page.getByTestId('pd-stock');
    await expect(stock.locator('tbody tr.ant-table-row')).toHaveCount(9); // 8 variants + the totals row
    await expect(stock.locator('tbody tr.ant-table-row').last()).toContainText('الإجمالي');
    await expect(page.getByTestId('pd-variants').locator('thead th')).toContainText(['اللون', 'المقاس']);
});

test('the store page of a non-clothing item shows its sale unit and specs', async ({ page }) => {
    await page.goto(`/online_store/product/${WATER_ID}`);
    await expect(page.locator('.pdp-unit')).toHaveText('/ قطعة');
    await page.locator('.pdp-tab[data-tab="specification"]').click();
    await expect(page.locator('#pdpTabs')).toContainText('بلد المنشأ');
    await expect(page.locator('#pdpTabs')).toContainText('600 مل');
});
