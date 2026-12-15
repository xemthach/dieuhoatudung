import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import { expect, test } from '@playwright/test';

test('catalogue pagination stays proportional at supported viewport widths', async ({ page }) => {
    // This scenario loads and captures 50 route and viewport combinations.
    test.setTimeout(300_000);
    const state = JSON.parse(execFileSync('php', ['tests/browser/ui-pagination-fixture.php'], { encoding: 'utf8' }));
    const evidence = 'storage/framework/testing/ui-pagination';
    fs.mkdirSync(evidence, { recursive: true });
    await page.goto('/admin/login');
    await page.locator('[id="form.email"]').fill(state.email);
    await page.locator('[id="form.password"]').fill(state.password);
    await page.locator('button[type=submit]').click();
    await expect(page).toHaveURL(/\/admin\/?$/);
    const results: any[] = [];
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('response', response => {
        if ((response.url().includes('/build/') || response.url().includes('/livewire/')) && response.status() >= 400) errors.push(`${response.status()} ${response.url()}`);
    });
    for (const width of [375, 768, 1024, 1440, 1920]) {
        await page.setViewportSize({ width, height: 1000 });
        await page.goto('/admin/catalogue-dossier');
        const nav = page.locator('main nav').last();
        await nav.scrollIntoViewIfNeeded();
        await page.screenshot({ path: `${evidence}/${process.env.UI_CAPTURE_PHASE ?? 'after'}-${width}.png` });
        const measured = await nav.evaluate(el => ({
            html: el.outerHTML,
            width: el.getBoundingClientRect().width,
            height: el.getBoundingClientRect().height,
            svgs: Array.from(el.querySelectorAll('svg')).map(svg => ({
                width: svg.getBoundingClientRect().width, height: svg.getBoundingClientRect().height,
                class: svg.getAttribute('class'), cssWidth: getComputedStyle(svg).width,
                cssHeight: getComputedStyle(svg).height,
            })),
            overflow: document.documentElement.scrollWidth > innerWidth + 2,
            stylesheets: Array.from(document.styleSheets).map(s => s.href),
            matchedSizingRules: Array.from(document.styleSheets).flatMap(sheet => {
                try {
                    const rules: any[] = [];
                    const scan = (items: CSSRuleList) => Array.from(items).forEach((rule: any) => {
                        if (rule.selectorText && rule.style && (rule.style.width || rule.style.height || rule.style.maxWidth)) {
                            const svg = el.querySelector('svg');
                            if (svg && svg.matches(rule.selectorText)) rules.push({ file: sheet.href, selector: rule.selectorText, width: rule.style.width, height: rule.style.height });
                        }
                        if (rule.cssRules) scan(rule.cssRules);
                    });
                    scan(sheet.cssRules);
                    return rules;
                } catch { return [{ file: sheet.href, inaccessible: true }]; }
            }),
        }));
        results.push({ viewport: width, ...measured });
    }
    fs.writeFileSync(`${evidence}/${process.env.UI_CAPTURE_PHASE ?? 'after'}.json`, JSON.stringify(results, null, 2));
    for (const result of results) {
        expect(result.height, `pagination at ${result.viewport}px`).toBeLessThan(180);
        expect(result.overflow, `page overflow at ${result.viewport}px`).toBe(false);
        for (const svg of result.svgs) expect(svg.width).toBeLessThanOrEqual(32);
    }
    await page.setViewportSize({ width: 1440, height: 1000 });
    const firstModel = await page.locator('article').first().innerText();
    await page.locator('main nav').last().locator('button[wire\\:click*="nextPage"], button[wire\\:click*="gotoPage(2"]').last().click();
    await expect(page.locator('article').first()).not.toHaveText(firstModel);
    const routes = ['/admin/products', '/admin/ai-product-jobs', '/admin/data-transfer-page',
        '/admin/product-data-governance', '/admin/dealers', '/admin/manage-settings',
        '/admin/r2-sync-manager', '/san-pham', '/dai-ly', '/so-sanh-san-pham'];
    const smoke: any[] = [];
    for (const width of [375, 768, 1024, 1440, 1920]) {
        await page.setViewportSize({ width, height: 1000 });
        for (const route of routes) {
            const response = await page.goto(route);
            expect(response?.status(), route).toBe(200);
            const measured = await page.evaluate(() => ({
                overflow: document.documentElement.scrollWidth > innerWidth + 2,
                paginationIcons: Array.from(document.querySelectorAll('nav.fi-pagination svg')).map(el => ({
                    width: el.getBoundingClientRect().width, height: el.getBoundingClientRect().height,
                })),
                stylesheets: Array.from(document.styleSheets).map(s => s.href),
            }));
            smoke.push({ route, width, ...measured });
            await page.screenshot({ path: `${evidence}/smoke-${route.replaceAll('/', '_')}-${width}.png` });
            expect(measured.overflow, `${route} at ${width}`).toBe(false);
            for (const svg of measured.paginationIcons) expect(svg.width).toBeLessThanOrEqual(32);
        }
    }
    fs.writeFileSync(`${evidence}/system-smoke.json`, JSON.stringify({ pages: smoke, errors }, null, 2));
    expect(errors).toEqual([]);
});
