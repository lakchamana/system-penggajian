'use strict';

const { chromium, expect } = require('@playwright/test');
const { execFileSync, spawn } = require('node:child_process');
const { randomBytes, createHash } = require('node:crypto');
const fs = require('node:fs');
const net = require('node:net');
const path = require('node:path');

const root = path.resolve(__dirname, '..');
const database = 'penggajian_employee_test_' + randomBytes(4).toString('hex');
const php = process.env.PHP_PATH || 'php';
const mysqlDir = process.env.PAYROLL_BACKUP_MYSQL_BIN ||
    path.join(path.dirname(path.dirname(root)), 'bin', 'mysql', fs.readdirSync(path.join(path.dirname(path.dirname(root)), 'bin', 'mysql'))[0], 'bin');
const env = {
    ...process.env,
    DB_DATABASE: database,
    ADMIN_ALLOWED_IPS: '',
    EMPLOYEE_PASSWORD_KEY: createHash('sha256').update('employee-portal-synthetic-test-key').digest('base64'),
    EMPLOYEE_INITIAL_PASSWORD: 'Mutiara@2026!',
    PAYROLL_BACKUP_MYSQL_BIN: mysqlDir,
};
delete env.PAYROLL_BACKUP_ROOT;

function run(...args) {
    return execFileSync(php, ['-d', 'variables_order=EGPCS', ...args], { cwd: root, env, encoding: 'utf8', windowsHide: true }).trim();
}

async function freePort() {
    const socket = net.createServer();
    await new Promise(resolve => socket.listen(0, '127.0.0.1', resolve));
    const port = socket.address().port;
    await new Promise(resolve => socket.close(resolve));
    return port;
}

async function login(page, base, portal, user, password) {
    await page.goto(base + '/' + portal + '/login');
    await page.locator('input[name=username]').fill(user);
    await page.locator('input[name=password]').fill(password);
    await page.getByRole('button', { name: 'Masuk ke ruang kerja' }).click();
}

async function main() {
    const fixture = 'tests/employee-portal-fixtures.php';
    const runner = 'scripts/payroll-backup.php';
    const backupRoot = path.resolve(run(runner, '--root'));
    const appData = path.join(path.dirname(path.dirname(root)), 'data', 'payroll-backup');
    if (path.dirname(backupRoot) !== appData || path.basename(backupRoot) !== database) {
        throw new Error('Unexpected isolated fixture storage');
    }
    fs.mkdirSync(backupRoot, { recursive: true });
    let server, browser;
    let passed = false;
    try {
        run(fixture, database, 'create');
        run(runner, '--setup');
        const port = await freePort();
        const base = 'http://127.0.0.1:' + port + '/' + path.basename(root);
        server = spawn(php, ['-d', 'variables_order=EGPCS', '-S', '127.0.0.1:' + port, '-t',
            path.dirname(root), path.join(root, 'scripts/router.php')], { cwd: root, env, stdio: 'ignore', windowsHide: true });
        await expect.poll(async () => {
            try { return (await fetch(base + '/admin/login')).status; } catch { return 0; }
        }).toBe(200);

        browser = await chromium.launch({ executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe', headless: true });
        const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
        await login(page, base, 'admin', 'qa_employee_admin', 'Qa!Portal-2026-Admin');
        await expect(page).toHaveURL(/\/admin$/);
        await page.getByRole('link', { name: 'Backup & Restore' }).click();
        await expect(page.getByRole('heading', { name: 'Backup & Restore.' })).toBeVisible();

        const employee = await browser.newPage();
        await login(employee, base, 'karyawan', 'DUMMY001', 'Mutiara@2026!');
        await expect(employee).toHaveURL(/\/karyawan\/slip/);
        const denied = await employee.request.get(base + '/backup', { maxRedirects: 0 });
        expect(denied.status()).toBe(303);
        expect(denied.headers().location).toMatch(/\/admin\/login$/);
        const csrfDenied = await page.request.post(base + '/backup', { form: { action: 'settings' } });
        expect(csrfDenied.status()).toBe(419);

        await page.getByLabel('Jam backup (WIB)').fill('17:15');
        await page.getByLabel('Masa simpan (hari)').fill('45');
        await page.getByRole('button', { name: 'Simpan Pengaturan' }).click();
        await expect(page.getByLabel('Jam backup (WIB)')).toHaveValue('17:15');
        await expect(page.getByLabel('Masa simpan (hari)')).toHaveValue('45');
        await page.getByRole('button', { name: 'Buat Backup Sekarang' }).click();
        const downloadLink = page.getByRole('link', { name: 'Unduh SQL' });
        await expect(downloadLink).toBeVisible({ timeout: 75000 });
        const lostSession = await employee.request.get(new URL(await downloadLink.getAttribute('href'), base).href, { maxRedirects: 0 });
        expect(lostSession.status()).toBe(303);
        const downloadEvent = page.waitForEvent('download');
        await downloadLink.click();
        const download = await downloadEvent;
        expect(download.suggestedFilename()).toMatch(/^Penggajian_.+\.sql$/);
        const sql = path.join(backupRoot, 'test-download.sql');
        await download.saveAs(sql);

        await page.setViewportSize({ width: 390, height: 844 });
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
        await page.getByLabel('File cadangan SQL', { exact: false }).setInputFiles(sql);
        await page.getByRole('button', { name: 'Periksa File' }).click();
        await expect(page.getByRole('status')).toHaveText('File terverifikasi', { timeout: 75000 });
        await page.getByLabel('Saya setuju mengganti seluruh data Penggajian.').check();
        await page.getByLabel('Ketik PULIHKAN DATABASE').fill('PULIHKAN DATABASE');
        await page.getByRole('button', { name: 'Pulihkan Database' }).click();
        await expect(page.getByRole('status')).toHaveText('Pemulihan selesai', { timeout: 90000 });
        await employee.goto(base + '/karyawan/slip');
        await expect(employee).toHaveURL(/\/karyawan\/login$/);
        await page.getByRole('link', { name: 'Masuk Kembali' }).click();
        await expect(page).toHaveURL(/\/admin\/login$/);
        console.log('PASS: sidebar, role checks, CSRF, persistent settings, detached backup, automatic refresh, SQL download, mobile upload and restore, both sessions invalidated.');
        passed = true;
    } finally {
        if (browser) await browser.close();
        if (server && server.exitCode === null) {
            const stopped = new Promise(resolve => server.once('exit', resolve));
            server.kill();
            await stopped;
        }
        if (passed) {
            run(fixture, database, 'cleanup');
            if (fs.realpathSync(backupRoot).toLowerCase() === backupRoot.toLowerCase()) {
                fs.rmSync(backupRoot, { recursive: true, maxRetries: 10, retryDelay: 150 });
            }
        } else {
            console.error('Isolated fixture retained for diagnosis: ' + database);
        }
    }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
