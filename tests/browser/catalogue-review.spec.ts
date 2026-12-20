import { execFileSync } from 'node:child_process';
import { expect, test } from '@playwright/test';

const fixture = (mode = 'setup') => JSON.parse(execFileSync('php', ['tests/browser/catalogue-review-fixture.php', mode], { encoding: 'utf8' }));

test('catalogue review shows a field error for a stale candidate selection and permits correcting the form', async ({ page }) => {
    const state = fixture();
    const failures: string[] = [];
    page.on('pageerror', error => failures.push(error.message));
    page.on('response', response => {
        if (response.url().includes('livewire') && response.status() >= 400) failures.push(String(response.status()));
    });
    await page.goto('/admin/login');
    await page.locator('[id="form.email"]').fill(state.email);
    await page.locator('[id="form.password"]').fill(state.password);
    await page.locator('button[type=submit]').click();
    await expect(page).toHaveURL(/\/admin\/?$/);
    await page.goto('/admin/catalogue-dossier');
    const model = page.getByLabel('Model catalogue', { exact: true });
    await expect(model.locator(`option[value="${state.candidate}"]`)).toHaveCount(0);
    // Simulate a form opened before the options were filtered.
    await model.evaluate((el, id) => (el as HTMLSelectElement).add(new Option('Stale candidate', String(id))), state.candidate);
    await model.selectOption(String(state.candidate));
    await page.getByLabel('Product', { exact: true }).selectOption(String(state.product));
    const reason = page.getByRole('textbox', { name: 'Lý do đối chiếu', exact: true });
    await reason.fill('Đối chiếu mã model trên trang catalogue');
    await page.getByRole('button', { name: 'Lưu liên kết chờ duyệt', exact: true }).click();
    await expect(page.locator('#dossier-model-error')).toContainText('Chọn model đã được xác định vai trò');
    await expect(reason).toHaveValue('Đối chiếu mã model trên trang catalogue');
    expect(fixture('snapshot').review_count).toBe(0);
    await model.selectOption(String(state.resolved));
    await page.getByRole('button', { name: 'Lưu liên kết chờ duyệt', exact: true }).click();
    await expect.poll(() => fixture('snapshot').resolved_product).toBe(state.product);
    expect(fixture('snapshot').candidate_product).toBeNull();
    await expect(page.locator('#dossier-model-error')).toHaveCount(0);
    await reason.fill('Đối chiếu nội dung trước khi duyệt');
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Duyệt liên kết', exact: true }).click();
    await expect(page.locator('#dossier-reason-error')).toContainText('Nguồn PDF chưa có đường dẫn');
    expect(fixture('snapshot').review_count).toBe(1);
    expect(failures).toEqual([]);
    await page.screenshot({ path: 'storage/framework/testing/catalogue-review-feedback.png', fullPage: true });
});
