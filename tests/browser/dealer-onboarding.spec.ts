import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { expect, test, type Page } from '@playwright/test';

const shots = resolve('storage/framework/testing/dealer-browser-shots');
mkdirSync(shots, { recursive: true });

const fixture = (mode = 'snapshot') =>
    JSON.parse(execFileSync('php', ['tests/browser/dealer-isolated-fixture.php', mode], { encoding: 'utf8' }));

async function login(page: Page) {
    const state = fixture();
    await page.goto('/admin/login');
    await page.locator('[id="form.email"]').fill(state.email);
    await page.locator('[id="form.password"]').fill(state.password);
    await page.locator('button[type=submit]').click();
    await expect(page).toHaveURL(/\/admin\/?$/);
    return state;
}

async function shot(page: Page, name: string) {
    await page.screenshot({ path: resolve(shots, `${name}-1440.png`), fullPage: true });
    await page.setViewportSize({ width: 375, height: 812 });
    await page.screenshot({ path: resolve(shots, `${name}-375.png`), fullPage: true });
    await page.setViewportSize({ width: 1440, height: 900 });
}

test.describe.configure({ mode: 'serial' });

test('admin can create inactive dealer with code/slug preview and address', async ({ page }) => {
    const state = await login(page);
    await page.goto('/admin/dealers/create');
    await expect(page.getByLabel('Tên đại lý')).toBeVisible();
    await page.getByLabel('Tên đại lý').fill('Đại lý Browser Minh');
    await expect(page.locator('[id="form.slug"]')).toHaveValue(/dai-ly-browser-minh|dai-ly/, { timeout: 8000 });
    await expect(page.locator('[id="form.code"]')).not.toHaveValue('');
    await expect(page.getByText('Mã được giữ ổn định')).toBeVisible();
    await page.getByRole('tab', { name: 'Địa chỉ' }).click();
    await page.locator('[id="form.address_line"]').fill('12 Đường Thử');
    await page.locator('[id="form.province_id"]').click();
    await page.getByRole('option', { name: state.province_label }).click();
    await page.locator('[id="form.ward_id"]').click();
    await page.getByRole('option', { name: state.ward_label }).click();
    await page.getByRole('tab', { name: 'Thông tin' }).click();
    const logoMode = page.locator('[id="form._logo_mode"]');
    if (await logoMode.count()) {
        await logoMode.selectOption('INITIALS_LOGO').catch(() => {});
    }
    const generateLogo = page.getByRole('button', { name: 'Tạo / tạo lại logo chữ' });
    if (await generateLogo.isVisible()) {
        await generateLogo.click();
        const confirm = page.getByRole('button', { name: /Xác nhận/ }).last();
        if (await confirm.isVisible().catch(() => false)) {
            await confirm.click();
        }
    }
    const active = page.getByLabel('Công khai');
    if (await active.isVisible()) {
        await active.check().catch(async () => {
            await active.click();
        });
    }
    await shot(page, 'create-dealer');
    await page.getByRole('button', { name: /^Tạo$/ }).click();
    await expect(page).toHaveURL(/\/admin\/dealers\/\d+\/edit/, { timeout: 20000 });
    const after = fixture().dealers.find((d: { name: string }) => d.name === 'Đại lý Browser Minh');
    expect(after).toBeTruthy();
    expect(after.is_active).toBeFalsy();
    expect(after.slug).toBeTruthy();
    expect(after.code).toBeTruthy();
});

test('edit keeps stable code/slug and settings/library pages load', async ({ page }) => {
    await login(page);
    const dealer = fixture().dealers.find((d: { name: string }) => d.name === 'Đại lý Browser Minh')
        ?? fixture().dealers[0];
    expect(dealer).toBeTruthy();
    await page.goto(`/admin/dealers/${dealer.id}/edit`);
    await expect(page.locator('[id="form.code"]')).toHaveValue(dealer.code);
    await expect(page.locator('[id="form.slug"]')).toHaveValue(dealer.slug);
    await shot(page, 'edit-dealer');
    const settings = await page.goto('/admin/dealer-onboarding-settings-page');
    expect(settings?.ok() || page.url().includes('dealer-onboarding')).toBeTruthy();
    await expect(page.locator('body')).toContainText(/onboarding|đại lý/i);
    await shot(page, 'onboarding-settings');
    const library = await page.goto('/admin/dealer-cover-library');
    expect(library?.ok() || page.url().includes('dealer-cover')).toBeTruthy();
    await expect(page.locator('body')).toContainText(/ảnh bìa|cover/i);
    await shot(page, 'cover-library');
    const still = fixture().dealers.find((d: { id: number }) => d.id === dealer.id);
    expect(still.code).toBe(dealer.code);
    expect(still.slug).toBe(dealer.slug);
});

test('AI draft action opens internal-template modal without live provider', async ({ page }) => {
    await login(page);
    const dealer = fixture().dealers.find((d: { name: string }) => d.name === 'Đại lý Browser Minh')
        ?? fixture().dealers[0];
    await page.goto(`/admin/dealers/${dealer.id}/edit`);
    const generate = page.getByRole('button', { name: /Tạo nội dung AI|Hoàn thiện nội dung bằng AI/ });
    await expect(generate).toBeVisible();
    await generate.click();
    const heading = page.getByRole('heading', { name: 'Tạo bản nháp nội dung Đại lý' });
    await expect(heading).toBeVisible({ timeout: 20000 });
    await expect(page.getByText(/AI chỉ tạo bản nháp|search adapter|dữ liệu nội bộ/i).first()).toBeVisible();
    await shot(page, 'ai-generate-modal');
    await page.keyboard.press('Escape');
});
