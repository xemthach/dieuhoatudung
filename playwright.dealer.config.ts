import { resolve } from 'node:path';
import { defineConfig } from '@playwright/test';

const stamp = process.env.DEALER_BROWSER_STAMP ?? new Date().toISOString().replace(/[-:TZ.]/g, '').slice(0, 14);
const sqliteName = `dealer-browser-isolated-${stamp}.sqlite`;
const browserDatabase = resolve('storage/framework/testing', sqliteName);
const browserEnvironment = {
    ...process.env,
    DEALER_BROWSER_STAMP: stamp,
    DEALER_BROWSER_SQLITE: sqliteName,
    APP_ENV: 'testing',
    APP_LOCALE: 'vi',
    APP_FALLBACK_LOCALE: 'vi',
    BROWSER_ALLOW_REAL_PROVIDER: '0',
    AI_PRODUCT_REAL_PROVIDER_TEST: '0',
    AI_GUARD_REAL_PROVIDER_TEST: '0',
    APP_CONFIG_CACHE: 'storage/framework/testing/dealer-browser-config.php',
    APP_ROUTES_CACHE: 'storage/framework/testing/dealer-browser-routes.php',
    APP_DEBUG: 'false',
    APP_URL: 'http://127.0.0.1:8142',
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
    testMatch: 'dealer-onboarding.spec.ts',
    fullyParallel: false,
    workers: 1,
    retries: 0,
    timeout: 90_000,
    expect: { timeout: 15_000 },
    use: {
        baseURL: process.env.DEALER_BROWSER_BASE_URL ?? 'http://127.0.0.1:8142',
        browserName: 'chromium',
        channel: 'chrome',
        headless: true,
        ignoreHTTPSErrors: true,
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
        video: 'retain-on-failure',
        viewport: { width: 1440, height: 900 },
    },
    globalSetup: './tests/browser/dealer-global-setup.ts',
    webServer: {
        command: 'php artisan serve --host=127.0.0.1 --port=8142 --no-reload',
        url: 'http://127.0.0.1:8142/up',
        timeout: 180_000,
        reuseExistingServer: false,
        env: browserEnvironment,
    },
    reporter: [['list'], ['html', { outputFolder: 'storage/framework/testing/dealer-playwright-report', open: 'never' }]],
    outputDir: 'storage/framework/testing/dealer-playwright-results',
});
