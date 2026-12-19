import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, rmSync, statSync } from 'node:fs';
import { dirname, resolve } from 'node:path';

const browserDatabase = resolve('storage/framework/testing/faq-browser-isolated.sqlite');
const expectedBasename = 'faq-browser-isolated.sqlite';

export default function globalSetup(): void {
    if (!browserDatabase.replace(/\\/g, '/').endsWith(`/storage/framework/testing/${expectedBasename}`)) {
        throw new Error('FAQ browser tests refuse any database path outside storage/framework/testing.');
    }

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

    mkdirSync(dirname(browserDatabase), { recursive: true });
    rmSync(resolve(browserEnvironment.APP_CONFIG_CACHE), { force: true });
    rmSync(resolve(browserEnvironment.APP_ROUTES_CACHE), { force: true });

    const connection = String(browserEnvironment.DB_CONNECTION);
    const database = String(browserEnvironment.DB_DATABASE);
    if (connection !== 'sqlite' || !database.endsWith(expectedBasename)) {
        throw new Error('Refusing migrate:fresh: FAQ browser tests only use isolated SQLite.');
    }
    if (existsSync(database) && statSync(database).isDirectory()) {
        throw new Error('Refusing migrate:fresh: isolated SQLite path is a directory.');
    }

    execFileSync('php', ['artisan', 'migrate:fresh', '--force', '--no-ansi'], {
        cwd: process.cwd(),
        env: browserEnvironment,
        stdio: 'inherit',
    });
    execFileSync('php', ['tests/browser/faq-isolated-seeder.php'], {
        cwd: process.cwd(),
        env: browserEnvironment,
        stdio: 'inherit',
    });
    execFileSync('php', ['tests/browser/faq-configure-http-runtime.php'], {
        cwd: process.cwd(),
        env: browserEnvironment,
        stdio: 'inherit',
    });
}
