import { execFileSync } from 'node:child_process';
import { test, expect } from '@playwright/test';

const fixture = (mode = 'snapshot') => JSON.parse(execFileSync('php', ['tests/browser/dealer-fixture.php', mode], { encoding: 'utf8' }));
test.use({ actionTimeout: 15000 });

test('Dealer AI uses named fields, reviews a template honestly, applies and persists selected content', async ({ page }) => {
    test.setTimeout(120000);
    const state = fixture('vnext');
    const dealer = fixture().dealers.find((d: any) => d.name === 'Dealer Nearby');
    await page.goto('/admin/login');
    await page.locator('[id="form.email"]').fill(state.email);
    await page.locator('[id="form.password"]').fill(state.password);
    await page.locator('button[type=submit]').click();
    await expect(page).toHaveURL(/\/admin\/?$/);
    expect((await page.goto(`/admin/dealers/${dealer.id}/edit`))?.status()).toBe(200);
    await page.getByRole('button', { name: 'Tạo nội dung AI', exact: true }).click();
    const generate = page.getByRole('alertdialog').last();
    for (const label of ['Giới thiệu ngắn', 'Giới thiệu đầy đủ', 'SEO Title', 'SEO Description']) {
        await expect(generate.getByRole('checkbox', { name: label, exact: true })).toBeChecked();
    }
    await generate.getByRole('button', { name: /Gửi|Xác nhận/ }).last().click();
    await expect.poll(() => fixture().ai_jobs.at(-1)?.status).toBe('completed_with_warnings');
    expect(fixture().dealers.find((d: any) => d.id === dealer.id).description).toBe(dealer.description);
    await page.reload();
    await page.getByRole('button', { name: 'Duyệt bản nháp AI', exact: true }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: /Xác nhận/ }).click();
    await page.getByRole('button', { name: 'Duyệt & Apply AI', exact: true }).click();
    await page.getByRole('dialog').getByRole('button', { name: /Gửi|Xác nhận/ }).last().click();
    await expect.poll(() => fixture().ai_jobs.at(-1)?.input_payload.applied_at).toBeTruthy();
    await page.reload();
    const after = fixture().dealers.find((d: any) => d.id === dealer.id);
    expect(after.code).toBe(dealer.code);
    expect(after.slug).toBe(dealer.slug);
    expect(after.description).toContain(dealer.name);
    await page.getByRole('tab', { name: 'SEO', exact: true }).click();
    await expect(page.locator('[id="form.seo_title"]')).toHaveValue(after.seo_title);
});
