import { defineConfig } from '@playwright/test';
import { randomUUID } from 'node:crypto';

const database = process.env.HVAC_MYSQL_DATABASE;
if (!database || !/^hvac_catalogue_browser_[a-z0-9_]+$/.test(database)) {
    throw new Error('Set HVAC_MYSQL_DATABASE to a disposable hvac_catalogue_browser_* schema on localhost.');
}
process.env.HVAC_MYSQL_E2E = '1';

export default defineConfig({
    testDir: './tests/browser',
    testMatch: 'hvac-configurator.spec.ts',
    workers: 1,
    retries: 0,
    timeout: 50000,
    use: {
        baseURL: 'http://127.0.0.1:8136',
        browserName: 'chromium',
        channel: 'chrome',
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
    },
    outputDir: 'storage/framework/testing/hvac-browser-results',
    reporter: [['list'], ['junit', { outputFile: 'storage/framework/testing/hvac-browser.xml' }]],
    webServer: {
        command: 'php artisan migrate --force --no-ansi && php tests/browser/hvac-catalogue-fixture.php && php artisan serve --host=127.0.0.1 --port=8136 --no-reload',
        url: 'http://127.0.0.1:8136/up',
        reuseExistingServer: false,
        timeout: 120000,
        env: {
            ...process.env,
            APP_ENV: 'testing',
            APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            APP_DEBUG: 'false',
            APP_LOCALE: 'vi',
            APP_URL: 'http://127.0.0.1:8136',
            APP_CONFIG_CACHE: 'storage/framework/testing/hvac-browser-config.php',
            APP_ROUTES_CACHE: 'storage/framework/testing/hvac-browser-routes.php',
            DB_CONNECTION: 'mysql',
            DB_HOST: '127.0.0.1',
            DB_DATABASE: database,
            DB_URL: '',
            DB_USERNAME: process.env.HVAC_MYSQL_USERNAME ?? 'root',
            DB_PASSWORD: process.env.HVAC_MYSQL_PASSWORD ?? '',
            CACHE_STORE: 'database',
            CACHE_PREFIX: 'hvac-e2e-'+randomUUID(),
            SESSION_DRIVER: 'database',
            SESSION_SECURE_COOKIE: 'false',
            QUEUE_CONNECTION: 'database',
            MAIL_MAILER: 'array',
        },
    },
});
