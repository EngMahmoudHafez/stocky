import { test, expect } from '@playwright/test';
import { login, MANAGER } from './helpers.js';

// A shop that sells something other than clothes: it defines its own
// attribute («السعة»), builds a product's variants from it in the product
// form, and the online product page offers that attribute as the choice.

const visibleDropdown = (page) => page.locator('.ant-select-dropdown:not(.ant-select-dropdown-hidden)');

test('custom attribute → variant product → online product page', async ({ page }) => {
    const stamp = Date.now().toString().slice(-6);
    const attribute = `السعة ${stamp}`;
    const product = `فلاشة اختبار ${stamp}`;

    await login(page, MANAGER);

    // 1. The attribute and two of its values.
    await page.goto('/next/product-attributes');
    await page.locator('.page button.ant-btn-primary').first().click();
    const modal = page.locator('.ant-modal');
    await modal.getByPlaceholder('مثلًا: السعة، النكهة، الحجم').fill(attribute);
    await modal.getByPlaceholder(/اكتب قيمة واضغط Enter/).fill('64 جيجا، 128 جيجا');
    await modal.getByPlaceholder(/اكتب قيمة واضغط Enter/).press('Enter');
    await modal.locator('.ant-modal-footer .ant-btn-primary').click();
    const row = page.locator('.ant-table-row').filter({ hasText: attribute });
    await expect(row).toContainText('64 جيجا');
    await expect(row).toContainText('128 جيجا');

    // 2. A variant product that varies by it, built with "generate combinations".
    await page.goto('/next/products/create');
    await page.getByLabel('إسم المنتج').fill(product);
    await page.getByText('توليد', { exact: true }).click();
    await page.locator('.ant-select').filter({ hasText: 'اختر الفئة' }).click();
    await visibleDropdown(page).locator('.ant-select-item-option').first().click();
    await page.getByText('المنتج بيختلف في إيه؟').click();

    await page.locator('.ant-select').filter({ hasText: 'اختار الخصائص' }).click();
    await visibleDropdown(page).locator('.ant-select-item-option').filter({ hasText: attribute }).click();
    await page.getByText('المنتج بيختلف في إيه؟').click();

    await page.getByRole('button', { name: /توليد كل التركيبات/ }).click();
    const grid = page.locator('.variant-grid');
    await grid.locator('.ant-select').first().click();
    await visibleDropdown(page).locator('.ant-select-item-option').filter({ hasText: '64 جيجا' }).click();
    await visibleDropdown(page).locator('.ant-select-item-option').filter({ hasText: '128 جيجا' }).click();
    await grid.locator('.variant-grid-hint').click();
    await grid.locator('.ant-input-number-input').nth(0).fill('150');
    await grid.locator('.ant-input-number-input').nth(1).fill('220');
    await grid.getByRole('button', { name: /إضافة 2/ }).click();

    const variantRows = page.locator('.ant-table-tbody tr.ant-table-row');
    await expect(variantRows).toHaveCount(2);

    // A value typed in the quick-add box wins over the highlighted suggestion.
    const quick = page.locator('.variant-quick input').first();
    await quick.fill('256 جيجا');
    await quick.press('Enter');
    await expect(variantRows).toHaveCount(3);
    await expect(variantRows.nth(2).getByRole('combobox')).toHaveValue('256 جيجا');

    await page.getByRole('button', { name: 'تأكيد' }).first().click();
    await page.waitForURL(/\/next\/products(\?|$)/);

    // 3. The online product page offers «السعة» as the choice.
    const productId = await page.evaluate(async (name) => {
        const xsrf = decodeURIComponent((document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/) || [])[1] || '');
        const res = await fetch('/api/products?limit=10&page=1&search=' + encodeURIComponent(name), {
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf }, credentials: 'same-origin',
        });
        return (await res.json()).products.find((p) => p.name === name)?.id;
    }, product);
    expect(productId).toBeTruthy();
    await page.goto(`/online_store/product/${productId}`);
    const axis = page.locator('.pdp-axis');
    await expect(axis).toHaveCount(1);
    await expect(axis.locator('.pdp-opt')).toHaveText(['64 جيجا', '128 جيجا', '256 جيجا']);
});

test('an existing colour/size product opens on «اللون» × «المقاس» and saves unchanged', async ({ page }) => {
    await login(page, MANAGER);
    // The seeded T-shirt has colour/size columns but no attribute links yet
    // (like a product synced from WooCommerce).
    await page.goto('/next/products/1/edit');
    const axesBox = page.locator('.ant-select').filter({ has: page.locator('.ant-select-selection-item', { hasText: 'اللون' }) });
    await expect(axesBox.locator('.ant-select-selection-item')).toHaveText(['اللون', 'المقاس']);
    await expect(page.locator('.ant-table-tbody tr.ant-table-row')).toHaveCount(8);

    await page.getByRole('button', { name: 'تأكيد' }).first().click();
    await page.waitForURL(/\/next\/products(\?|$)/);

    await page.goto('/online_store/product/1');
    const axes = page.locator('.pdp-axis');
    await expect(axes).toHaveCount(2);
    await expect(axes.nth(1).locator('.pdp-opt')).toHaveText(['S', 'M', 'L', 'XL']);
    await expect(axes.nth(0).locator('.pdp-opt')).toHaveCount(2);

    // The seeded pack (E2eSeeder) kept its barcode through the save.
    await page.goto('/next/products/1/edit');
    await page.getByRole('button', { name: 'إعدادات إضافية' }).click();
    const packBlock = page.locator('.variant-pack-block').filter({ hasText: 'أوف وايت / L' });
    await expect(packBlock.getByRole('textbox', { name: 'باركود العبوة' })).toHaveValue('IQ-TEE-CRM-L-PK3');
});
