import { expect, test, type Page, type Route } from '@playwright/test';

const VIEWPORTS = [
    { width: 375, height: 812 },
    { width: 768, height: 1024 },
    { width: 1024, height: 768 },
    { width: 1440, height: 900 },
    { width: 1920, height: 1080 },
] as const;

async function blockExternal(page: Page): Promise<void> {
    await page.route('**/*', async (route: Route) => {
        const url = new URL(route.request().url());
        const host = url.hostname;
        const allowed = host === '127.0.0.1' || host === 'localhost' || host === '[::1]';
        if (!allowed) {
            await route.abort('blockedbyclient');
            return;
        }
        await route.continue();
    });
}

test.describe('FAQ hub isolated browser', () => {
    test('accordion keyboard, aria, hash, search debounce/race across viewports', async ({ page }) => {
        await blockExternal(page);

        await page.goto('/faq');
        await expect(page.locator('[data-faq-hub]')).toBeVisible();
        await expect(page.locator('[data-faq-item]')).toHaveCount(12);
        await expect(page.getByText('Bản nháp FAQ không được công khai')).toHaveCount(0);
        await expect(page.locator('[data-faq-hub]')).toHaveAttribute('data-debounce-ms', '300');

        const first = page.locator('[data-faq-item]').first();
        const trigger = first.locator('[data-faq-trigger]');
        const panel = first.locator('[data-faq-panel]');
        const itemId = await first.getAttribute('id');
        expect(itemId).toBeTruthy();

        await expect(trigger).toHaveAttribute('aria-expanded', 'false');
        await expect(panel).toBeHidden();

        await trigger.focus();
        await page.keyboard.press('Enter');
        await expect(trigger).toHaveAttribute('aria-expanded', 'true');
        await expect(panel).toBeVisible();
        await expect(page).toHaveURL(new RegExp(`#${itemId}$`));

        await page.keyboard.press('Space');
        await expect(trigger).toHaveAttribute('aria-expanded', 'false');
        await expect(panel).toBeHidden();

        await page.goto(`/faq#${itemId}`);
        await expect(first.locator('[data-faq-trigger]')).toHaveAttribute('aria-expanded', 'true');
        await expect(first.locator('[data-faq-panel]')).toBeVisible();

        const input = page.locator('[data-faq-search-input]');
        await input.fill('xyz-no-match-please');
        await expect(page.locator('[data-faq-status]')).toHaveText('Đang tải câu hỏi…');
        await input.fill('inverter');
        await expect(page.locator('[data-faq-item]')).toHaveCount(1, { timeout: 8_000 });
        await expect(page.locator('[data-faq-item]')).toContainText('inverter');
        await expect(page).toHaveURL(/q=inverter/i);
        await expect(page.getByText('Bản nháp FAQ không được công khai')).toHaveCount(0);

        const searchRequests: string[] = [];
        page.on('request', (request) => {
            if (request.method() === 'GET' && request.url().includes('/faq') && request.url().includes('q=')) {
                searchRequests.push(request.url());
            }
        });
        await input.fill('');
        await input.type('bao hanh', { delay: 20 });
        await page.waitForTimeout(400);
        await expect(page.locator('[data-faq-item]')).toContainText('Bảo hành', { timeout: 8_000 });
        expect(searchRequests.length).toBeGreaterThan(0);

        const resultItem = page.locator('[data-faq-item]').first();
        await resultItem.locator('[data-faq-trigger]').click();
        const feedback = resultItem.locator('form[action*="/feedback"]');
        await expect(feedback).toBeVisible();
        await Promise.all([
            page.waitForURL(/\/faq/),
            feedback.locator('button[name="helpful"][value="1"]').click(),
        ]);
        await expect(page.getByText(/Cảm ơn phản hồi|Câu Hỏi Thường Gặp/)).toBeVisible();

        await expect.poll(async () => (await page.locator('script[type="application/ld+json"]').allTextContents()).join('\n'))
            .toContain('FAQPage');

        for (const size of VIEWPORTS) {
            await page.setViewportSize(size);
            await page.goto('/faq');
            await expect(page.locator('[data-faq-hub]')).toBeVisible();
            await expect(page.locator('[data-faq-item]').first()).toBeVisible();
            const nav = page.locator('nav[aria-label="Phân trang câu hỏi"]');
            if (size.width < 640) {
                await expect(nav.filter({ visible: true })).toHaveCount(1);
            }
        }
    });

    test('search race, popstate, and FAQPage schema follow last query', async ({ page }) => {
        let holdSlow = true;
        await page.route('**/*', async (route) => {
            const url = new URL(route.request().url());
            const host = url.hostname;
            if (host !== '127.0.0.1' && host !== 'localhost' && host !== '[::1]') {
                await route.abort('blockedbyclient');
                return;
            }
            if (
                holdSlow
                && route.request().method() === 'GET'
                && url.pathname === '/faq'
                && url.searchParams.get('q') === 'xyz-no-match-please'
            ) {
                await new Promise((resolve) => setTimeout(resolve, 700));
            }
            await route.continue();
        });

        await page.goto('/faq');
        const initialCount = await page.locator('[data-faq-item]').count();
        expect(initialCount).toBe(12);

        const ldBefore = await page.locator('script[type="application/ld+json"]').allTextContents();
        expect(ldBefore.join('\n')).toContain('FAQPage');

        const input = page.locator('[data-faq-search-input]');
        await input.fill('xyz-no-match-please');
        await input.fill('inverter');
        await expect(page.locator('[data-faq-item]')).toHaveCount(1, { timeout: 8_000 });
        await expect(page.locator('[data-faq-item]')).toContainText('inverter');
        await expect(page.locator('[data-faq-results]')).not.toContainText('Không tìm thấy câu hỏi phù hợp.');
        await expect(page).toHaveURL(/q=inverter/i);

        const ldAfter = await page.locator('script[type="application/ld+json"]').allTextContents();
        expect(ldAfter.join('\n')).toContain('FAQPage');
        expect(ldAfter.join('\n')).toMatch(/inverter/i);
        await expect(page.locator('link[rel="canonical"]')).toHaveAttribute('href', /\/faq/);
        await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/);

        await page.goBack();
        await expect(page.locator('[data-faq-item]')).toHaveCount(12, { timeout: 8_000 });
        await expect(page.locator('[data-faq-search-input]')).toHaveValue('');
        holdSlow = false;
    });

    test('no-JS keeps answers visible and GET search works', async ({ browser }) => {
        const context = await browser.newContext({ javaScriptEnabled: false });
        const page = await context.newPage();
        await blockExternal(page);
        await page.goto('/faq');
        const first = page.locator('[data-faq-item]').first();
        await expect(first.locator('[data-faq-trigger]')).toHaveAttribute('aria-expanded', 'true');
        await expect(first.locator('[data-faq-panel]')).toBeVisible();
        await expect(first.locator('[data-faq-panel]')).not.toHaveAttribute('hidden');

        await page.locator('[data-faq-search-form]').evaluate((form: HTMLFormElement) => form.submit());
        await page.goto('/faq?q=inverter');
        await expect(page.locator('[data-faq-item]')).toContainText('inverter');
        await expect(page.getByText('Bản nháp FAQ không được công khai')).toHaveCount(0);
        await context.close();
    });
});
