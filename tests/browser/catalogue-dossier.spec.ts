import { execFileSync } from 'node:child_process';
import { expect, test } from '@playwright/test';

const fixture = (mode: string) => JSON.parse(execFileSync('php',
    ['tests/browser/product-export-selection-fixture.php', mode], { encoding: 'utf8' }));

test('catalogue admin downloads, previews and imports an empty dossier through Livewire', async ({ page }) => {
    test.setTimeout(120_000);
    const state = fixture('setup');
    try {
        await page.goto('/admin/login');
        await page.locator('[id="form.email"]').fill(state.email);
        await page.locator('[id="form.password"]').fill(state.password);
        await page.locator('button[type=submit]').click();
        await expect(page).toHaveURL(/\/admin\/?$/);
        await page.goto('/admin/catalogue-dossier');
        await expect(page.getByRole('heading', { name: 'Hồ sơ catalogue sản phẩm' })).toBeVisible();
        for (const format of ['CSV', 'XLSX', 'JSON']) {
            const downloading = page.waitForEvent('download');
            await page.getByRole('button', { name: `Xuất ${format}`, exact: true }).click();
            const download = await downloading;
            expect(await download.failure()).toBeNull();
            // Keep the extension used by the upload validator.
            const { readFileSync } = await import('node:fs');
            await page.locator('input[type=file]').setInputFiles({
                name: download.suggestedFilename(),
                mimeType: format === 'XLSX' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                    : format === 'JSON' ? 'application/json' : 'text/csv',
                buffer: readFileSync((await download.path())!),
            });
            await page.getByRole('button', { name: 'Tải lên và xem trước', exact: true }).click();
            await expect(page.getByText('Preview hợp lệ', { exact: true })).toBeVisible();
            page.once('dialog', dialog => dialog.accept());
            await page.getByRole('button', { name: 'Xác nhận nhập', exact: true }).click();
            await expect(page.getByRole('status').filter({ hasText: 'Đã nhập hồ sơ catalogue · Lô #' })).toBeVisible();
            await page.reload();
        }
    } finally {
        fixture('cleanup');
    }
});
