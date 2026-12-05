import { execFileSync } from 'node:child_process';
import { expect, test } from '@playwright/test';

const fixture = (mode: string) => JSON.parse(execFileSync('php', ['tests/browser/hero-upload-settings-fixture.php', mode], { encoding: 'utf8' }));

test('Hero Slide accepts a 6.3 MB PNG when image settings allow 20 MB', async ({ page }) => {
    test.setTimeout(120_000);
    const state = fixture('setup');
    try {
        await page.goto('/admin/login');
        await page.locator('#form\\.email').fill(state.email);
        await page.locator('#form\\.password').fill(state.password);
        await page.locator('button[type=submit]').click();
        await expect(page).toHaveURL(/\/admin\/?$/);
        await page.goto('/admin/manage-settings');
        await page.getByRole('tab', { name: 'Display', exact: true }).click();
        const sizeInput = page.locator('input[id$="upload__image_max_size_kb"]');
        await expect(sizeInput).toHaveValue('5120');
        await sizeInput.fill('20480');
        const pending = page.waitForRequest(request => request.method() === 'POST' && (request.postData() ?? '').includes('saveSettings'));
        await page.locator('button[wire\\:click="saveSettings"]').last().click();
        const response = await (await pending).response();
        expect(response?.status()).toBe(200);
        const body = await response!.json();
        for (const component of body.components ?? []) expect(JSON.parse(component.snapshot).memo.errors).toEqual([]);
        await page.reload();
        await page.getByRole('tab', { name: 'Display', exact: true }).click();
        await expect(sizeInput).toHaveValue('20480');
        await page.goto('/admin/hero-slides/create');
        await page.getByRole('tab', { name: 'Background' }).click();
        await page.locator('select[id$="background_type"]').selectOption('image');
        await expect(page.getByText(/Giới hạn ảnh chung: 20 MB/)).toBeVisible();
        const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aN0AAAAASUVORK5CYII=', 'base64');
        const buffer = Buffer.concat([png, Buffer.alloc(6451 * 1024 - png.length)]);
        await page.locator('input[type=file]').setInputFiles({ name: 'hero.png', mimeType: 'image/png', buffer });
        await expect(page.locator('.filepond--item')).toHaveCount(1);
        await expect(page.locator('.filepond--item[data-filepond-item-state="processing-complete"]')).toHaveCount(1, { timeout: 60_000 });
        await page.getByRole('tab', { name: 'Nội dung' }).click();
        await page.locator('input[id$=".title"]').fill('E2E Hero Settings');
        await page.getByRole('button', { name: 'Tạo', exact: true }).click();
        await expect.poll(() => fixture('snapshot').count, { timeout: 30_000 }).toBe(1);
        expect(fixture('snapshot').path).toBeTruthy();
    } finally {
        fixture('cleanup');
    }
});
