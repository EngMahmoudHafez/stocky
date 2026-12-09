import { defineConfig, devices } from '@playwright/test';

// POS smoke tests. They run against their own throwaway database
// (E2E_DB, default stocky_e2e), rebuilt by tests/e2e/prepare-db.mjs, and a
// `php artisan serve` started here with that database forced through the
// environment. Never point E2E_DB at a real or development database: the
// seeder refuses anything that does not end in "_e2e".
const PORT = Number(process.env.E2E_PORT || 8020);
export const E2E_DB = process.env.E2E_DB || 'stocky_e2e';
const env = {
    ...process.env,
    APP_ENV: 'local',
    APP_DEBUG: 'true',
    APP_URL: `http://127.0.0.1:${PORT}`,
    DB_CONNECTION: 'mysql',
    DB_DATABASE: E2E_DB,
    CACHE_DRIVER: 'array',
    CACHE_STORE: 'array',
    QUEUE_CONNECTION: 'sync',
    SESSION_DRIVER: 'file',
    MAIL_MAILER: 'log', // never send real mail from the tests
    // PHP's built-in server answers one request at a time by default; a few
    // workers let the page's parallel asset and API requests run together.
    // (Needs --no-reload, which the command below passes.)
    PHP_CLI_SERVER_WORKERS: '4',
};

export default defineConfig({
    testDir: './tests/e2e',
    timeout: 60_000,
    expect: { timeout: 10_000 },
    fullyParallel: false,
    workers: 1,
    retries: process.env.CI ? 1 : 0,
    reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
    use: {
        baseURL: `http://127.0.0.1:${PORT}`,
        locale: 'ar',
        viewport: { width: 1440, height: 900 },
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 900 } } }],
    webServer: {
        // The database is rebuilt first, so /login answers once it is ready.
        // --no-reload matters: without it `artisan serve` drops the inherited
        // environment and re-reads .env, i.e. the development database.
        command: `node tests/e2e/prepare-db.mjs && php artisan serve --no-reload --host=127.0.0.1 --port=${PORT}`,
        url: `http://127.0.0.1:${PORT}/login`,
        env,
        reuseExistingServer: false,
        timeout: 600_000,
        stdout: 'ignore',
        stderr: 'pipe',
    },
});
