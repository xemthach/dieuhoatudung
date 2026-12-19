import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';

export default function globalSetup(): void {
    const sqliteName = process.env.DEALER_BROWSER_SQLITE ?? '';
    const browserDatabase = resolve('storage/framework/testing', sqliteName);
    if (!sqliteName.startsWith('dealer-browser-isolated-') || !sqliteName.endsWith('.sqlite')) {
        throw new Error('Dealer browser tests refuse any SQLite name outside dealer-browser-isolated-*.sqlite');
    }
    if (!browserDatabase.replace(/\\/g, '/').includes('/storage/framework/testing/')) {
        throw new Error('Dealer browser tests refuse any database path outside storage/framework/testing.');
    }

    const browserEnvironment = {
        ...process.env,
        APP_ENV: 'testing',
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

    mkdirSync(dirname(browserDatabase), { recursive: true });
    mkdirSync(resolve('storage/framework/testing/dealer-browser-shots'), { recursive: true });
    rmSync(resolve(browserEnvironment.APP_CONFIG_CACHE), { force: true });
    rmSync(resolve(browserEnvironment.APP_ROUTES_CACHE), { force: true });
    if (existsSync(browserDatabase)) {
        throw new Error('Refusing to reuse an existing Dealer browser SQLite file.');
    }
    writeFileSync(browserDatabase, '');
    if (statSync(browserDatabase).isDirectory()) {
        throw new Error('Isolated SQLite path is a directory.');
    }

    execFileSync('php', ['artisan', 'migrate', '--force', '--no-ansi'], {
        cwd: process.cwd(),
        env: browserEnvironment,
        stdio: 'inherit',
    });
    execFileSync('php', ['tests/browser/dealer-isolated-fixture.php'], {
        cwd: process.cwd(),
        env: browserEnvironment,
        stdio: 'inherit',
    });
    execFileSync('php', ['tests/browser/dealer-configure-http-runtime.php'], {
        cwd: process.cwd(),
        env: browserEnvironment,
        stdio: 'inherit',
    });
}
