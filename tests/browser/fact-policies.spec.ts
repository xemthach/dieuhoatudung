import {execFileSync} from 'node:child_process';
import {test,expect} from '@playwright/test';
test('Owner saves global and module fact policies and verifies effective fixture behavior',async({page})=>{
    test.setTimeout(120000);
    const state=JSON.parse(execFileSync('php',['tests/browser/import-governance-fixture.php','setup'],{encoding:'utf8'}));
    const errors:string[]=[];
    page.on('pageerror',e=>errors.push(e.message));
    await page.goto('/admin/login');
    await page.locator('[id="form.email"]').fill(state.email);
    await page.locator('[id="form.password"]').fill(state.password);
    await page.locator('button[type=submit]').click();
    await expect(page).toHaveURL(/\/admin\/?$/);
    expect((await page.goto('/admin/fact-check-policies'))?.status()).toBe(200);
    await page.getByLabel('Tìm rule').fill('btu_per_m2');
    await expect(page.getByRole('row').filter({hasText:'btu_per_m2'})).toBeVisible();
    await expect(page.getByRole('row').filter({hasText:'gia_tot_nhat'})).toHaveCount(0);
    await page.getByLabel('Tìm rule').clear();
    await page.getByLabel('Mode btu_per_m2',{exact:true}).selectOption('BLOCK');
    await page.getByLabel('Lý do thay đổi').fill('Block unsupported calculation fixture');
    await page.getByRole('button',{name:/Lưu thay đổi \(1\)/}).click();
    await expect(page.getByText('Đã lưu 1 chính sách')).toBeVisible();
    await page.reload();
    await expect(page.getByLabel('Mode btu_per_m2',{exact:true})).toHaveValue('BLOCK');
    await page.getByLabel('Phạm vi').selectOption('blog');
    await expect(page.getByLabel('Mode btu_per_m2',{exact:true})).toHaveValue('INHERIT');
    await page.getByLabel('Mode btu_per_m2',{exact:true}).selectOption('WARN');
    await page.getByLabel('Lý do thay đổi').fill('Educational Blog review warning');
    await page.getByRole('button',{name:/Lưu thay đổi \(1\)/}).click();
    await expect(page.locator('tr[wire\\:key="fact-policy-blog-btu_per_m2"]')).toContainText('WARN · MODULE');
    await page.getByRole('button',{name:'Test fixture BTU/m²',exact:true}).click();
    await expect(page.getByRole('status').filter({hasText:'fact_policy_warn'})).toBeVisible();
    for (const mode of ['REVIEW_REQUIRED', 'WARN']) {
        await page.getByLabel('Mode btu_per_m2', { exact: true }).selectOption(mode);
        await page.getByLabel('Lý do thay đổi').fill('Verify saved Blog policy: ' + mode);
        await page.getByRole('button', { name: /Lưu thay đổi \(1\)/ }).click();
        await expect(page.getByRole('row').filter({ hasText: 'btu_per_m2' })).toContainText(mode + ' · MODULE');
        await page.reload();
        await page.getByLabel('Phạm vi').selectOption('blog');
        await expect(page.getByLabel('Mode btu_per_m2', { exact: true })).toHaveValue(mode);
        const worker = JSON.parse(execFileSync('php', ['tests/browser/import-governance-fixture.php', 'fact-policy'], { encoding: 'utf8' }));
        expect(worker).toEqual({ stored: mode, effective: mode });
        await page.getByRole('button', { name: 'Test fixture BTU/m²', exact: true }).click();
        await expect(page.getByRole('status').filter({ hasText: 'fact_policy_' + mode.toLowerCase() })).toBeVisible();
    }
    for (const width of [375, 768, 1024, 1440, 1920]) {
        await page.setViewportSize({width, height:900});
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        expect(overflow).toBeLessThanOrEqual(1);
    }
    expect(errors).toEqual([]);
});
