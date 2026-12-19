import { devices, expect, test } from '@playwright/test';

const { defaultBrowserType, ...iphone } = devices['iPhone 13'];
test.skip(process.env.HVAC_MYSQL_E2E !== '1', 'Uses the dedicated HVAC MySQL fixture.');

for (const viewport of ['desktop', 'mobile'] as const) {
    test.describe(viewport, () => {
        test.use(viewport === 'mobile' ? iphone : { viewport: { width: 1440, height: 900 } });

        test('a selected remote adds its verified receiver to the quote', async ({ page }) => {
            const response = await page.goto('/san-pham/test-cassette');
            expect(response?.status()).toBe(200);
            const section = page.getByRole('region', { name: 'Thành phần và tương thích' });
            await expect(section.getByRole('link', { name: 'TEST-PANEL', exact: true })).toBeVisible();
            await expect(section.getByText('Bắt buộc mua riêng')).toBeVisible();
            await section.getByRole('checkbox', { name: 'Thêm TEST-REMOTE' }).check();
            await section.getByRole('button', { name: 'Xem cấu hình và yêu cầu báo giá' }).click();
            const quote = page.getByRole('region', { name: 'Cấu hình báo giá' });
            await expect(quote.getByText('TEST-REMOTE × 1')).toBeVisible();
            await expect(quote.getByText('TEST-RECEIVER × 1')).toBeVisible();
            await expect(quote.getByText('TEST-PANEL × 1')).toBeVisible();
            await page.getByLabel('Anh/chị đang cần tư vấn cho').getByRole('button', { name: /Tiếp theo/ }).click();
            await page.getByLabel('Thông tin giúp tư vấn sát hơn').getByRole('button', { name: /Tiếp theo/ }).click();
            await page.locator('[name=full_name]').fill('HVAC Browser Fixture');
            await page.locator('[name=phone]').fill('0900000000');
            await page.getByRole('button', { name: 'Gửi yêu cầu báo giá' }).click();
            await expect(page.getByText('Yêu cầu đã được lưu', { exact: false })).toBeVisible();
        });
    });
}
