import { chromium } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const run = (command, ...args) => execFileSync('php', ['tests/browser/product-business-mysql-fixture.php', command, ...args], { encoding: 'utf8' });
run('setup');
const state = JSON.parse(readFileSync('storage/framework/testing/product-edit-mysql-state.json', 'utf8'));
const browser = await chromium.launch({ executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe', headless: true });
const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
try {
    await page.goto('http://127.0.0.1:8099/admin/login');
    await page.locator('[id="form.email"]').fill(state.email);
    await page.locator('[id="form.password"]').fill(state.password);
    await page.locator('button[type=submit]').click();
    await page.waitForURL(/\/admin\/?$/);
    await page.goto('http://127.0.0.1:8099/admin/products');
    await page.locator('.fi-ta-search-field input').first().fill('E2E-BUSINESS-001');
    await page.locator(`input.fi-ta-record-checkbox[value="${state.id}"]`).check();
    await page.getByRole('button', { name: 'Data', exact: true }).click();
    await page.getByText('Export', { exact: true }).click();
    const dialog = page.getByRole('dialog').filter({ hasText: 'Export' }).last();
    if (await dialog.locator('select[id$=".export_intent"]').inputValue() !== 'business_edit') throw new Error('Product list did not default to Business Edit');
    await dialog.locator('select[id$=".export_scope"]').selectOption('selected');
    const promised = page.waitForEvent('download');
    await dialog.getByRole('button', { name: 'Export', exact: true }).click();
    const file = resolve('storage/framework/testing/product-list-business-mysql-e2e.xlsx');
    await (await promised).saveAs(file);
    run('verify-export', file, 'unchanged');
    console.log('PASS: Product List selected export defaults to Business Edit and contains the selected product.');
} finally { await browser.close(); }
