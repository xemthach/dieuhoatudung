import { expect, test, type Page } from '@playwright/test';

test.use({ actionTimeout: 12_000 });

async function bulkAction(page: Page, label: string, heading: string): Promise<void> {
    await page.getByRole('button', { name: /Tác vụ hàng loạt|Bulk actions/ }).click();
    await page.getByRole('menuitem', { name: label, exact: true }).click();
    const dialog = page.getByRole('alertdialog', { name: heading, exact: true });
    await expect(dialog.getByRole('heading', { name: heading, exact: true })).toBeVisible();
    await dialog.getByRole('button', { name: /^(Duyệt|Xuất bản)$/ }).click();
    await expect(dialog.getByRole('heading', { name: heading, exact: true })).toBeHidden();
}

test('FAQ bulk approval and publication respect select-all, exclusions and search', async ({ page }) => {
    test.setTimeout(120_000);
    await page.goto('/admin/login');
    await page.locator('[id="form.email"]').fill('faq-bulk@example.test');
    await page.locator('[id="form.password"]').fill('faq-browser-password');
    await page.locator('button[type=submit]').click();
    await expect(page).toHaveURL(/\/admin\/?$/);
    await page.goto('/admin/faqs');
    const search = page.getByRole('searchbox', { name: /Tìm kiếm|Search/ }).last();
    await search.fill('FAQ quản trị hàng loạt');
    const rows = page.getByRole('row', { name: /FAQ quản trị hàng loạt/ });
    await expect(rows).toHaveCount(10);
    const selectPage = page.getByRole('checkbox', { name: /Chọn\/bỏ chọn tất cả|Select\/deselect all/ });
    await selectPage.check();
    await page.getByRole('button', { name: /Chọn tất cả|Select all/ }).click();
    const excluded = rows.first();
    await excluded.getByRole('checkbox').uncheck();
    await bulkAction(page, 'Duyệt FAQ đã chọn', 'Duyệt 29 FAQ đã chọn');
    await expect(page.getByText('Đã duyệt 29 FAQ', { exact: true })).toBeVisible();
    await expect(excluded.getByText('draft', { exact: true })).toBeVisible();

    await selectPage.check();
    await page.getByRole('button', { name: /Chọn tất cả|Select all/ }).click();
    await bulkAction(page, 'Xuất bản FAQ đã chọn', 'Xuất bản 30 FAQ đã chọn');
    await expect(page.getByText('Đã xuất bản 29 FAQ', { exact: true })).toBeVisible();
    await expect(page.getByText('Bỏ qua 1 FAQ (1 Chưa duyệt). Lỗi 0 FAQ.', { exact: true })).toBeVisible();
    await page.screenshot({ path: 'storage/framework/testing/faq-bulk-desktop.png', fullPage: true });

    await page.setViewportSize({ width: 390, height: 844 });
    await page.reload();
    await search.fill('FAQ quản trị hàng loạt');
    await expect(rows).toHaveCount(10);
    await rows.first().getByRole('checkbox').check();
    await expect(page.getByRole('button', { name: /Tác vụ hàng loạt|Bulk actions/ })).toBeVisible();
    await page.screenshot({ path: 'storage/framework/testing/faq-bulk-mobile.png', fullPage: true });
});
