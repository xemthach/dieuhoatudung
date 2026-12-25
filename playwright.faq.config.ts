import { resolve } from 'node:path';
import { defineConfig } from '@playwright/test';

const browserDatabase = resolve('storage/framework/testing/faq-browser-isolated.sqlite');
const browserEnvironment = {
    ...process.env,
    APP_ENV: 'testing',
    BROWSER_ALLOW_REAL_PROVIDER: '0',
    AI_PRODUCT_REAL_PROVIDER_TEST: '0',
    AI_GUARD_REAL_PROVIDER_TEST: '0',
    APP_CONFIG_CACHE: 'storage/framework/testing/faq-browser-config.php',
    APP_ROUTES_CACHE: 'storage/framework/testing/faq-browser-routes.php',
    APP_DEBUG: 'false',
    APP_URL: 'http://127.0.0.1:8140',
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: browserDatabase,
    DB_URL: '',
    QUEUE_CONNECTION: 'sync',
    CACHE_STORE: 'array',
    SESSION_DRIVER: 'database',
    MAIL_MAILER: 'array',
};

Object.assign(process.env, browserEnvironment);

export default defineConfig({
    testDir: './tests/browser',
    testMatch: ['faq-frontend.spec.ts', 'faq-bulk.spec.ts'],
    fullyParallel: false,
    workers: 1,
    retries: 0,
    timeout: 60_000,
    expect: { timeout: 10_000 },
    use: {
        baseURL: process.env.FAQ_BROWSER_BASE_URL ?? 'http://127.0.0.1:8140',
        browserName: 'chromium',
        channel: 'chrome',
        headless: true,
        ignoreHTTPSErrors: true,
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
        video: 'retain-on-failure',
    },
    globalSetup: './tests/browser/faq-global-setup.ts',
    webServer: {
        command: 'php artisan serve --host=127.0.0.1 --port=8140 --no-reload',
        url: 'http://127.0.0.1:8140/up',
        timeout: 120_000,
        reuseExistingServer: false,
        env: browserEnvironment,
    },
    reporter: [['list'], ['html', { outputFolder: 'storage/framework/testing/faq-playwright-report', open: 'never' }]],
    outputDir: 'storage/framework/testing/faq-playwright-results',
});
