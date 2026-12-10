import { chromium, expect } from '@playwright/test';
import { execFileSync, spawn } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync, openSync, closeSync } from 'node:fs';

const phase = process.argv[2];
if (!['before', 'after'].includes(phase)) throw new Error('Use before or after around a controlled Sail restart.');
const folder = 'storage/framework/testing/local-audit';
mkdirSync(folder, { recursive: true });
if (phase === 'before') execFileSync('php', ['tests/Browser/seed.php', 'visual'], { stdio: 'pipe' });
const snapshot = () => JSON.parse(execFileSync('php', ['-r', `
require 'tests/Browser/bootstrap.php';
$tables = ['users','integrations','tickets','qa_reports','reminder_rules','deliveries','proposals','daily_entries','daily_reviews'];
$result = [];
foreach ($tables as $table) {
    $rows = Illuminate\\Support\\Facades\\DB::table($table)->orderBy($table === 'integrations' ? 'name' : ($table === 'daily_reviews' ? 'day' : 'id'))->get()->all();
    $result[$table] = hash('sha256', json_encode($rows));
}
$result['credential_decrypts'] = App\\Models\\Integration::findOrFail('youtrack')->secrets['token'] === 'synthetic-browser-token';
echo json_encode($result);
`], { encoding: 'utf8' }));
if (phase === 'after') expect(snapshot()).toEqual(JSON.parse(readFileSync(`${folder}/restart-records.json`, 'utf8')));
const log = openSync(`${folder}/restart-server-${phase}.log`, 'w');
const server = spawn('php', ['-S', '127.0.0.1:8097', '-t', 'public', 'tests/Browser/router.php'], { stdio: ['ignore', log, log] });
let browser;
try {
    await expect.poll(async () => {
        try { return (await fetch('http://127.0.0.1:8097/login')).status; }
        catch { return 0; }
    }, { timeout: 15000 }).toBe(200);
    browser = await chromium.launch({ headless: true, channel: 'chromium', args: ['--no-sandbox', '--single-process', '--no-zygote', '--js-flags=--max-old-space-size=256'] });
    const context = await browser.newContext({ baseURL: 'http://127.0.0.1:8097', storageState: phase === 'after' ? `${folder}/restart-browser.json` : undefined });
    await context.route(url => !['127.0.0.1', 'localhost'].includes(url.hostname), route => route.abort('blockedbyclient'));
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', message => { if (message.type() === 'error') errors.push(message.text()); });
    page.on('response', response => { if (response.status() >= 400) errors.push(`${response.status()} ${response.url()}`); });
    await page.goto('/dashboard');
    if (phase === 'before') {
        await page.getByLabel('Owner email').fill('owner@example.test');
        await page.getByLabel('Password', { exact: true }).fill('browser-test-password');
        await page.getByRole('button', { name: 'Log in', exact: true }).click();
    }
    await expect(page).toHaveURL(/dashboard/);
    await page.goto('/desk/tickets');
    await page.getByRole('button', { name: 'Open REQ-E2E-1', exact: true }).click();
    const ticket = page.locator('.ticket-drawer');
    await ticket.getByRole('button', { name: 'Manage ticket', exact: true }).click();
    const notes = ticket.getByRole('textbox', { name: 'Private notes', exact: true });
    if (phase === 'before') {
        await notes.fill('Saved before the controlled container restart.');
        await ticket.getByRole('button', { name: 'Save notes & next step', exact: true }).click();
        await expect(ticket.getByRole('status')).toContainText('saved locally');
    }
    await expect(notes).toContainText('Saved before the controlled container restart.');
    await ticket.getByRole('button', { name: 'Close ticket', exact: true }).click();
    await page.goto('/dashboard?view=day');
    const summary = page.getByRole('textbox', { name: 'Daily summary', exact: true });
    if (phase === 'before') {
        await summary.fill('Saved daily review before restart.');
        await page.getByRole('button', { name: 'Save daily review', exact: true }).click();
        await expect(page.getByRole('status').filter({hasText:'Daily review saved locally.'})).toBeVisible();
    }
    await expect(summary).toContainText('Saved daily review before restart.');
    await expect(page.locator('.daily-ticket-group').filter({hasText:'Clarified accessory acceptance'})).toBeVisible();
    await page.goto('/desk/qa');
    await expect(page.locator('.investigation-list-row').filter({hasText:'Accessory invoice investigation'})).toBeVisible();
    await page.goto('/desk/reminders');
    const reminder=page.locator('.reminder-table tbody tr').filter({hasText:'REQ-E2E-1'});
    await expect(reminder).toHaveCount(1);
    await expect(reminder.locator('td').nth(3).locator('.badge')).toHaveText('Not sent');
    await page.screenshot({ path: `${folder}/restart-${phase}.png`, fullPage: true });
    expect(errors).toEqual([]);
    if (phase === 'before') {
        await context.storageState({ path: `${folder}/restart-browser.json` });
        writeFileSync(`${folder}/restart-records.json`, JSON.stringify(snapshot(), null, 2));
    }
    writeFileSync(`${folder}/restart-${phase}.json`, JSON.stringify({ phase, passed: true, credential_decrypts: true, external_requests_allowed: false }, null, 2));
    await context.close();
} finally {
    if (browser) await browser.close();
    server.kill('SIGTERM');
    await new Promise(resolve => server.exitCode !== null ? resolve() : server.once('exit', resolve));
    closeSync(log);
}
