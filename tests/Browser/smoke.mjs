import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { setTimeout as pause } from 'node:timers/promises';
import { chromium } from 'playwright';

const dir = mkdtempSync(join(tmpdir(), 'systema-smoke-'));
const origin = 'http://127.0.0.1:18763';
const env = {
    ...process.env, APP_ENV: 'testing', APP_URL: origin, APP_DEBUG: 'false',
    APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
    APP_CONFIG_CACHE: join(dir, 'config.php'), DB_CONNECTION: 'sqlite', DB_DATABASE: join(dir, 'test.sqlite'), DB_URL: '',
    CACHE_STORE: 'array', SESSION_DRIVER: 'file', SESSION_SECURE_COOKIE: 'false',
    QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'array', SRS_ENABLED: 'true',
};
let browser, server;
try {
    writeFileSync(env.DB_DATABASE, '');
    const php = (...args) => execFileSync('php', args, { env, encoding: 'utf8' });
    php('artisan', 'migrate', '--force', '--quiet');
    const fixture = php('-r', String.raw`
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== getenv('DB_DATABASE')) exit(2);
        $course = App\Models\Course::factory()->create(['slug' => 'browser-smoke']);
        $lesson = App\Models\Lesson::factory()->for($course)->create(['title' => 'PrivateSmokeLesson']);
        $tariff = App\Models\Tariff::factory()->for($course)->create(['title' => 'SmokeTariff']);
        echo json_encode([$lesson->id, $tariff->id]);
    `);
    const [lesson, tariff] = JSON.parse(fixture.trim().split('\n').at(-1));
    server = spawn('php', ['-S', new URL(origin).host, '-t', 'public'], { env, stdio: 'inherit' });
    browser = await chromium.launch({ executablePath: process.env.SMOKE_CHROME || undefined });
    const page = await browser.newPage();
    await page.route('**/*', route => new URL(route.request().url()).origin === origin
        ? route.continue() : route.abort());
    for (let i = 0; i < 50 && server.exitCode === null; i++) {
        if (await fetch(origin + '/login').catch(() => null)) break;
        await pause(100);
    }
    assert.equal(server.exitCode, null, 'local PHP server stopped');
    async function visit(path) {
        const response = await page.goto(origin + path, { waitUntil: 'domcontentloaded' });
        assert.equal(response.status(), 200, path);
        console.log(path, '→', new URL(page.url()).pathname);
    }
    await visit('/c/browser-smoke/u/' + lesson);
    assert.equal(new URL(page.url()).pathname, '/login');
    assert.ok(await page.locator('#password').isVisible());
    assert.ok(!(await page.content()).includes('PrivateSmokeLesson'));
    await visit('/checkout/' + tariff);
    assert.match(await page.locator('body').innerText(), /SmokeTariff/);
    await visit('/koloda');
    assert.equal(new URL(page.url()).pathname, '/koloda');
    assert.ok(await page.locator('h1').first().isVisible());
} finally {
    await browser?.close();
    if (server && server.exitCode === null) {
        const closed = new Promise(resolve => server.once('close', resolve));
        server.kill();
        await closed;
    }
    rmSync(dir, { recursive: true, force: true });
}
