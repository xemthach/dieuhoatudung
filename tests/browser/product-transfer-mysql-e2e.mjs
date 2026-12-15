import { chromium } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const run = (command, ...args) => execFileSync('php', ['tests/browser/product-business-mysql-fixture.php', command, ...args], { encoding: 'utf8' });
run('setup');
const state = JSON.parse(readFileSync('storage/framework/testing/product-edit-mysql-state.json', 'utf8'));
const before = JSON.parse(run('snapshot'));
const browser = await chromium.launch({ executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe', headless: true });
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
try {
    await page.goto('http://127.0.0.1:8099/admin/login');
    await page.locator('[id="form.email"]').fill(state.email);
    await page.locator('[id="form.password"]').fill(state.password);
    await page.locator('button[type=submit]').click();
    await page.waitForURL(/\/admin\/?$/);
    await page.goto('http://127.0.0.1:8099/admin/data-transfer-page');
    await page.getByRole('button', { name: /Export Dữ liệu/ }).click();
    let dialog = page.getByRole('dialog').filter({ hasText: 'Export Dữ liệu' }).last();
    await dialog.locator('select[id$=".module"]').selectOption('product');
    await dialog.locator('select[id$=".export_intent"]').selectOption('product_transfer');
    const promised = page.waitForEvent('download');
    await dialog.locator('button[type=submit]').click();
    const file = resolve('storage/framework/testing/product-transfer-mysql-tampered.xlsx');
    await (await promised).saveAs(file);
    run('edit', file, 'single');
    for (const intent of ['business', 'product_transfer']) {
        await page.goto('http://127.0.0.1:8099/admin/data-transfer-page');
        await page.getByRole('button', { name: /Import Dữ liệu/ }).click();
        dialog = page.getByRole('dialog').filter({ hasText: 'Import Dữ liệu' }).last();
        await dialog.locator('select[id$=".module"]').selectOption('product');
        await dialog.locator('select[id$=".import_intent"]').selectOption(intent);
        await dialog.locator('input[type=file]').setInputFiles(file);
        await page.waitForTimeout(2000);
        const responsePromise = page.waitForResponse(response => response.url().includes('/update') && (response.request().postData() ?? '').includes('callMountedAction'));
        await dialog.getByRole('button', { name: /Xem trước dữ liệu/ }).click();
        const responseText = await (await responsePromise).text();
        const decodedResponse = responseText.replace(/\\u([0-9a-fA-F]{4})/g, (_, code) => String.fromCharCode(parseInt(code, 16)));
        const expected = intent === 'business' ? 'không phải file chỉnh sửa nghiệp vụ' : 'Checksum nội dung không khớp';
        if (!decodedResponse.includes(expected)) console.error('Response dispatches:', JSON.stringify(JSON.parse(responseText).components?.[0]?.effects?.dispatches ?? []));
        if (decodedResponse.includes(expected)) continue;
        try {
            await page.getByText(intent === 'business' ? /không phải file chỉnh sửa nghiệp vụ/ : /Checksum nội dung không khớp/).first().waitFor({ timeout: 10000 });
        } catch (error) {
            console.error('Dialog state:', await dialog.isVisible() ? await dialog.innerText() : 'closed');
            console.error('Notifications:', await page.locator('.fi-no-notification').allTextContents());
            console.error('URL:', page.url());
            console.error('Page text:', (await page.locator('main').innerText().catch(() => '')).slice(-3000));
            throw error;
        }
        const cancel = dialog.getByRole('button', { name: /Huỷ thao tác/ });
        if (await cancel.isVisible()) await cancel.click();
    }
    const after = JSON.parse(run('snapshot'));
    if (JSON.stringify(before.products) !== JSON.stringify(after.products)
        || JSON.stringify(before.catalog_source) !== JSON.stringify(after.catalog_source)
        || JSON.stringify(before.catalog_model) !== JSON.stringify(after.catalog_model)
        || JSON.stringify(before.tag_ids) !== JSON.stringify(after.tag_ids)) throw new Error('Tampered transfer changed product data');
    console.log('PASS: MySQL browser blocks wrong contract and tampered Transfer checksum; product remains unchanged.');
} finally { await browser.close(); }
