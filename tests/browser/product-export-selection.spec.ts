import { execFileSync } from 'node:child_process';
import { expect, test } from '@playwright/test';

const fixture = (mode: string) => JSON.parse(execFileSync('php',
    ['tests/browser/product-export-selection-fixture.php', mode], { encoding: 'utf8' }));
let state: any;
test.describe.serial('Product export real checkbox selection', () => {
    test.use({ viewport: { width: 1440, height: 1000 }, actionTimeout: 15_000 });
    test.beforeAll(() => { state = fixture('setup'); });
    test.afterAll(() => { fixture('cleanup'); });
    test('header exports 372 selected, respects two exclusions, and keeps page/filter scopes independent', async ({ page }) => {
        test.setTimeout(240_000);
        await page.goto('/admin/login');
        await page.locator('[id="form.email"]').fill(state.email);
        await page.locator('[id="form.password"]').fill(state.password);
        await page.locator('button[type=submit]').click();
        await expect(page).toHaveURL(/\/admin\/?$/);
        const openList = async () => {
            await page.goto('/admin/products');
            await page.locator('.fi-ta-search-field input').first().fill('E2EExportSelection');
            await expect(page.locator('.fi-pagination-overview')).toContainText('372');
        };
        const selectAll = async () => {
            await page.locator('thead input[type=checkbox]').first().check();
            await page.getByText(/Chọn tất cả 372|Select all 372/).click();
            await expect(page.getByText(/Đã chọn 372 bản ghi/)).toBeVisible();
        };
        const exportFile = async (scope: string, expectedCount: number) => {
            await page.getByRole('button', { name: 'Data', exact: true }).click();
            await page.getByText('Export', { exact: true }).click();
            const modal = page.getByRole('dialog').filter({ hasText: 'Export' }).last();
            await expect(modal.locator('select[id$=".export_intent"]')).toHaveValue('business_edit');
            await modal.locator('select[id$=".export_intent"]').selectOption('normal');
            await modal.locator('select[id$=".export_scope"]').selectOption(scope);
            await modal.locator('select[id$=".file_type"]').selectOption('json');
            if (scope === 'filter') await modal.getByRole('checkbox', { name: /Tôi xác nhận/ }).check();
            const download = page.waitForEvent('download');
            await modal.getByRole('button', { name: 'Export', exact: true }).click();
            await download;
            await expect.poll(() => fixture('snapshot').jobs.at(-1)?.rows).toBe(expectedCount);
            expect(fixture('snapshot').jobs.at(-1).status).toBe('completed');
        };
        await openList();
        await selectAll();
        await exportFile('selected', 372);
        await openList();
        await selectAll();
        const excluded = await page.locator('input.fi-ta-record-checkbox').evaluateAll(
            els => els.slice(0, 2).map(el => Number((el as HTMLInputElement).value)));
        for (const id of excluded) await page.locator('input.fi-ta-record-checkbox[value="'+id+'"]').uncheck();
        await exportFile('selected', 370);
        const selected = fixture('snapshot').jobs.at(-1).ids.map(Number);
        for (const id of excluded) expect(selected).not.toContain(id);
        await exportFile('current_page', 10);
        await exportFile('filter', 372);
        await openList();
        const firstId = await page.locator('input.fi-ta-record-checkbox').first().getAttribute('value');
        await page.locator('input.fi-ta-record-checkbox').first().check();
        await page.locator('.fi-pagination button[wire\\:click^="gotoPage(2,"]').click();
        await expect(page.locator('input.fi-ta-record-checkbox').first()).not.toHaveAttribute('value', firstId!);
        const secondId = await page.locator('input.fi-ta-record-checkbox').first().getAttribute('value');
        await page.locator('input.fi-ta-record-checkbox').first().check();
        await exportFile('selected', 2);
        expect(fixture('snapshot').jobs.at(-1).ids.map(Number).sort((a: number, b: number) => a-b))
            .toEqual([Number(firstId), Number(secondId)].sort((a, b) => a-b));
        await openList();
        await page.getByRole('button', { name: 'Data', exact: true }).click();
        await page.getByText('Export', { exact: true }).click();
        const modal = page.getByRole('dialog').filter({ hasText: 'Export' }).last();
        await modal.getByRole('button', { name: 'Export', exact: true }).click();
        await expect(page.getByText('Chưa chọn sản phẩm để export', { exact: true })).toBeVisible();
        expect(fixture('snapshot').jobs).toHaveLength(5);
    });
});
