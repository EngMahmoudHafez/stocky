// Rebuilds the throwaway e2e database before the test server starts:
// drop + create, migrate, then seed the demo data plus E2eSeeder.
// Run by playwright.config.js (webServer command) with DB_DATABASE set.
import { execFileSync } from 'node:child_process';
import { existsSync } from 'node:fs';

const db = process.env.DB_DATABASE || '';
if (!/^[A-Za-z0-9_]+_e2e$/.test(db)) {
    console.error(`[e2e] refusing to rebuild database "${db}": the name must end in _e2e.`);
    process.exit(1);
}
if (existsSync('bootstrap/cache/config.php')) {
    console.error('[e2e] bootstrap/cache/config.php exists: a cached config would ignore DB_DATABASE. Run php artisan config:clear first.');
    process.exit(1);
}

const mysqlArgs = ['-h', process.env.DB_HOST || '127.0.0.1', '-P', String(process.env.DB_PORT || 3306)];
if (process.env.DB_USERNAME) mysqlArgs.push('-u', process.env.DB_USERNAME);
const mysqlEnv = { ...process.env };
if (process.env.DB_PASSWORD) mysqlEnv.MYSQL_PWD = process.env.DB_PASSWORD;

const run = (cmd, args, opts = {}) => {
    try {
        return execFileSync(cmd, args, { stdio: ['ignore', 'pipe', 'inherit'], env: process.env, maxBuffer: 256 * 1024 * 1024, ...opts }).toString();
    } catch (e) {
        console.error(`[e2e] ${cmd} ${args.join(' ')} failed (exit ${e.status}).`);
        if (e.stdout) console.error(e.stdout.toString().slice(-4000));
        process.exit(1);
    }
};

run('mysql', [...mysqlArgs, '-e', `DROP DATABASE IF EXISTS \`${db}\`; CREATE DATABASE \`${db}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`], { env: mysqlEnv });

const shown = JSON.parse(run('php', ['artisan', 'db:show', '--json']));
if (shown.platform?.config?.database !== db && shown.database !== db) {
    console.error(`[e2e] artisan sees database "${shown.platform?.config?.database ?? shown.database}", expected "${db}". Stopping.`);
    process.exit(1);
}

run('php', ['artisan', 'migrate', '--force']);
run('php', ['artisan', 'db:seed', '--class=Database\\Seeders\\E2eSeeder', '--force']);
console.log(`[e2e] database ${db} ready`);
