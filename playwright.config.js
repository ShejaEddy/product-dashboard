import { defineConfig } from '@playwright/test';

const suite=process.env.BROWSER_TEST_SUITE || '';
if(suite && !/^[a-z0-9-]{1,50}$/.test(suite)) throw new Error('Invalid disposable browser suite name');
const testRoot='storage/framework/testing'+(suite ? '/'+suite : '');
const port=Number(process.env.BROWSER_TEST_PORT || 8097);

export default defineConfig({
    testDir: './tests/Browser/specs',
    fullyParallel: false,
    workers: 1,
    timeout: 90000,
    expect: { timeout: 10000 },
    use: { baseURL: `http://127.0.0.1:${port}`, headless: true, actionTimeout: 10000, navigationTimeout: 30000, channel: 'chromium', launchOptions: { args: ['--no-sandbox', '--single-process', '--no-zygote', '--js-flags=--max-old-space-size=256'] }, trace: 'retain-on-failure', screenshot: 'only-on-failure' },
    outputDir: `${testRoot}/browser-results`,
    reporter: [['list'], ['html', { outputFolder: `${testRoot}/browser-report`, open: 'never' }], ['json', {outputFile:`${testRoot}/browser-results.json`}]],
    webServer: {
        command: `php tests/Browser/seed.php && php -S 127.0.0.1:${port} -t public tests/Browser/router.php 2> ${testRoot}/browser-server.log`,
        url: `http://127.0.0.1:${port}/login`,
        reuseExistingServer: false,
        timeout: 30000,
    },
});
