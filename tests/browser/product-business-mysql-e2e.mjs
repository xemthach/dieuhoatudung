import { chromium } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const run = (command, ...args) => execFileSync('php', ['tests/browser/product-business-mysql-fixture.php', command, ...args], { encoding: 'utf8' });
const variant = ['single', 'unchanged', 'five'].includes(process.env.PRODUCT_E2E_VARIANT) ? process.env.PRODUCT_E2E_VARIANT : 'multi';
run(variant === 'five' ? 'setup-five' : 'setup');
const state = JSON.parse(readFileSync('storage/framework/testing/product-edit-mysql-state.json', 'utf8'));
const before = JSON.parse(run('snapshot'));
const browser = await chromium.launch({ executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe', headless: true });
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
const assert = (condition, message) => { if (!condition) throw new Error(message); };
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
    await dialog.locator('select[id$=".export_intent"]').waitFor();
    await dialog.locator('select[id$=".export_intent"]').selectOption('business_edit');
    const downloadPromise = page.waitForEvent('download', { timeout: 15000 }).catch(() => null);
    await dialog.locator('button[type=submit]').click();
    const download = await downloadPromise;
    if (!download) {
        console.error('Export dialog:', await dialog.innerText().catch(() => 'closed'));
        throw new Error('Export did not download');
    }
    const file = resolve('storage/framework/testing/product-edit-mysql-e2e.xlsx');
    await download.saveAs(file);
    if (variant !== 'unchanged') execFileSync('powershell.exe', ['-NoProfile', '-File', 'tests/browser/product-business-edit-excel.ps1', '-WorkbookPath', file, '-Variant', variant === 'five' ? 'single' : variant], { stdio: 'pipe' });
    await page.getByRole('button', { name: /Import Dữ liệu/ }).click();
    dialog = page.getByRole('dialog').filter({ hasText: 'Import Dữ liệu' }).last();
    await dialog.locator('select[id$=".module"]').selectOption('product');
    await dialog.locator('select[id$=".import_intent"]').waitFor();
    await dialog.locator('select[id$=".import_intent"]').selectOption('business');
    await page.waitForFunction(() => document.querySelector('select[id$=".mode"]')?.value === 'update');
    await dialog.locator('select[id$=".mode"]').selectOption('update');
    await dialog.locator('input[type=file]').setInputFiles(file);
    await page.waitForTimeout(2000);
    await dialog.getByRole('button', { name: /Xem trước dữ liệu/ }).click();
    try { await page.waitForURL(/import-preview-page/, { timeout: 15000 }); }
    catch (error) {
        console.error('Import dialog:', await dialog.innerText().catch(() => 'closed'));
        console.error('Notifications:', await page.locator('.fi-no-notification').allTextContents());
        throw error;
    }
    await page.getByText('E2E Old Product Name', { exact: true }).first().waitFor();
    if (variant !== 'unchanged') await page.getByText('E2E New Product Name', { exact: true }).first().waitFor();
    else await page.getByText(/Không đổi: 1/).waitFor();
    if (variant === 'five') await page.getByText(/Không đổi: 4/).waitFor();
    if (variant === 'multi') {
        for (const value of ['E2E Original Short Description', 'E2E New Short Description', 'E2E Original SEO', 'E2E New SEO', 'E2E Original SEO Description', 'E2E New SEO Description']) {
            await page.getByText(value, { exact: true }).first().waitFor();
        }
    }
    await page.getByRole('button', { name: /Import/i }).first().click();
    await page.getByRole('button', { name: /và Import/i }).click();
    await page.waitForURL(/import-result-page/, { timeout: 30000 });
    const afterSnapshot = JSON.parse(run('snapshot'));
    if (variant === 'five') {
        assert(before.products.length === 5 && afterSnapshot.products.length === 5, 'Expected five products with no duplicates');
        assert(JSON.stringify(before.products.slice(1)) === JSON.stringify(afterSnapshot.products.slice(1)), 'Unchanged products were modified');
        const result = afterSnapshot.latest_import;
        assert(result.status === 'completed' && result.updated_rows === 1 && result.skipped_rows === 4
            && result.created_rows === 0 && result.failed_rows === 0, 'Unexpected import result');
    }
    const after = afterSnapshot.product;
    const original = before.product;
    const changed = variant === 'unchanged' ? [] : ['name', 'updated_at', ...(variant === 'multi' ? ['short_description', 'seo_title', 'seo_description'] : [])];
    assert(after.name === (variant === 'unchanged' ? 'E2E Old Product Name' : 'E2E New Product Name'), 'Unexpected product name');
    if (variant === 'multi') {
        assert(after.short_description === 'E2E New Short Description', 'Short description did not update');
        assert(after.seo_title === 'E2E New SEO' && after.seo_description === 'E2E New SEO Description', 'SEO did not update');
    }
    for (const key of Object.keys(original)) if (!changed.includes(key)) assert(JSON.stringify(original[key]) === JSON.stringify(after[key]), `Unrelated field changed: ${key}`);
    assert(JSON.stringify(before.tag_ids) === JSON.stringify(afterSnapshot.tag_ids), 'Product relationships changed');
    assert(JSON.stringify(before.catalog_source) === JSON.stringify(afterSnapshot.catalog_source), 'Catalog source changed');
    assert(JSON.stringify(before.catalog_model) === JSON.stringify(afterSnapshot.catalog_model), 'Catalog model changed');
    await page.goto('http://127.0.0.1:8099/admin/data-transfer-page');
    await page.getByRole('button', { name: /Export Dữ liệu/ }).click();
    dialog = page.getByRole('dialog').filter({ hasText: 'Export Dữ liệu' }).last();
    await dialog.locator('select[id$=".module"]').selectOption('product');
    await dialog.locator('select[id$=".export_intent"]').selectOption('business_edit');
    const reexportPromise = page.waitForEvent('download');
    await dialog.locator('button[type=submit]').click();
    const reexport = await reexportPromise;
    const reexportFile = resolve('storage/framework/testing/product-edit-mysql-reexport.xlsx');
    await reexport.saveAs(reexportFile);
    run('verify-export', reexportFile, variant);
    if (variant === 'five') console.log('Updated: 1 | Unchanged: 4 | Duplicates: 0 | Technical data changed: 0');
    console.log(`PASS: MySQL browser export, ${variant} edit, preview old/new, confirm, unrelated product columns preserved, re-export verified.`);
} finally { await browser.close(); }
