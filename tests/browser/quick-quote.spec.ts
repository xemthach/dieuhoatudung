import { devices, expect, test } from '@playwright/test';

const { defaultBrowserType, ...mobile } = devices['iPhone 13'];

const viewports = [
    ['desktop', { viewport: { width: 1440, height: 900 } }],
    ['mobile', mobile],
] as const;

for (const [name, device] of viewports) {
    test.describe(name, () => {
        test.use(device);

        test('quick quote accepts a product without display capacity once', async ({ page }) => {
            let requests = 0;
            let releaseRequest!: () => void;
            const gate = new Promise<void>(resolve => { releaseRequest = resolve; });
            await page.route('**/bao-gia/nhanh', async route => {
                requests++;
                await gate;
                await route.continue();
            });

            expect((await page.goto('/san-pham/boundary-9051'))?.status()).toBe(200);
            await page.getByRole('button', { name: 'Nhận báo giá', exact: true }).click();
            const dialog = page.getByRole('dialog', { name: 'Nhận báo giá nhanh' });
            await expect(dialog.locator('[name=product_capacity_btu]')).toHaveValue('');
            await dialog.getByLabel('Họ và tên').fill('Quick Quote Browser Test');
            await dialog.getByLabel('Số điện thoại').fill('0900000201');

            const responsePromise = page.waitForResponse(response =>
                response.url().endsWith('/bao-gia/nhanh') && response.request().method() === 'POST',
            );
            try {
                await dialog.getByRole('button', { name: 'Gửi yêu cầu báo giá' }).click();
                await expect(dialog.getByRole('button', { name: 'Đang gửi...' })).toBeDisabled();
                await dialog.locator('form').dispatchEvent('submit');
            } finally {
                releaseRequest();
            }
            const response = await responsePromise;
            expect(response.status()).toBe(200);
            expect(await response.json()).toMatchObject({ success: true, quote_id: expect.any(Number) });
            await expect(dialog.getByText('Đã gửi thành công!', { exact: true })).toBeVisible();
            expect(requests).toBe(1);
        });
    });
}