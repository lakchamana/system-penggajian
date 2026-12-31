'use strict';
const { chromium, expect } = require('@playwright/test');
const { spawn, spawnSync } = require('node:child_process');
const { randomBytes } = require('node:crypto');
const net = require('node:net');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..');
const output = path.join(root, 'storage/qa/print');
const database = 'penggajian_print_test_' + randomBytes(4).toString('hex');
const fixtureScript = path.join(__dirname, 'print-fixtures.php');
const currency = value => {
  const text = String(value);return (text.startsWith('-') ? '-' : '') + text.replace('-', '').replace(/\B(?=(\d{3})+(?!\d))/g, '.');
};
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));

(async () => {
  let browser, server, created = false;
  fs.mkdirSync(output, { recursive: true });
  try {
    const setup = spawnSync('php', [fixtureScript, database], { cwd: root, encoding: 'utf8', windowsHide: true });
    if (setup.status !== 0) throw new Error(setup.stderr || setup.stdout);
    created = true;
    const fixture = JSON.parse(setup.stdout);
    fs.writeFileSync(path.join(output, 'fixture.json'), JSON.stringify(fixture, null, 2));
    const portServer = net.createServer();await new Promise(resolve => portServer.listen(0, '127.0.0.1', resolve));
    const port = portServer.address().port;await new Promise(resolve => portServer.close(resolve));
    server = spawn('php', ['-d', 'variables_order=EGPCS', '-S', `127.0.0.1:${port}`, '-t', root, path.join(root, 'scripts/router.php')], { cwd: root, env: { ...process.env, DB_DATABASE: database }, stdio: 'ignore', windowsHide: true });
    const base = `http://127.0.0.1:${port}`;
    let ready = false;
    for (let attempt = 0; attempt < 60; attempt++) { try { ready = (await fetch(base + '/admin/login')).ok; } catch {} if (ready) break; await delay(100); }
    if (!ready) throw new Error('Server uji cetak belum siap.');
    browser = await chromium.launch({ executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe', args: ['--disable-gpu'] });
    const page = await browser.newPage({ viewport: { width: 1600, height: 1000 } });
    const errors = [];page.on('pageerror', error => errors.push(error.message));
    await page.clock.setFixedTime(new Date('2026-10-31T09:30:25Z'));
    await page.goto(base + '/admin/login');
    const loginLogo = page.locator('.auth-story img.brand-mark');
    await expect(loginLogo).toHaveAttribute('src', '/public/assets/mutiara-hikmah-slip.jpg');
    await expect.poll(() => loginLogo.evaluate(img => img.naturalWidth)).toBeGreaterThan(0);
    await page.getByLabel('ID pengguna', { exact: true }).fill('qa_print');
    await page.getByLabel('Kata sandi', { exact: true }).fill('Qa!Print-2026-Local');
    await page.getByRole('button', { name: 'Masuk ke ruang kerja', exact: true }).click();
    await expect(page).toHaveURL(base + '/admin');
    await page.goto(base + '/master/bagian?new=1');
    await expect(page.locator('.master-form-panel')).toBeVisible();
    await page.locator('#master-kd_bagian').fill('QA999');
    await page.locator('#master-nama_bagian').fill('Bagian QA sinkronisasi');
    await page.getByRole('button', { name: 'Simpan data', exact: true }).click();
    await expect(page.locator('.alert-success')).toContainText('disimpan');
    await page.locator('#feedback-accept').click();await expect(page.locator('#feedback-modal')).toBeHidden();
    await page.getByRole('link', { name: 'Ubah QA999', exact: true }).click();
    const masterId = await page.locator('.master-form-panel input[name=id]').inputValue();
    await page.locator('#master-nama_bagian').fill('Bagian QA diubah');
    await page.getByRole('button', { name: 'Simpan data', exact: true }).click();
    await expect(page.locator('tbody')).toContainText('Bagian QA diubah');
    await page.locator('#feedback-accept').click();await expect(page.locator('#feedback-modal')).toBeHidden();
    const csrf = await page.locator('meta[name=csrf-token]').getAttribute('content');
    const deleted = await page.request.post(base + '/master/bagian', { form: { _csrf: csrf, id: masterId, action: 'delete' } });
    expect(deleted.ok()).toBeTruthy();
    await page.goto(base + '/master/bagian?q=QA999');
    await expect(page.locator('tbody')).not.toContainText('Bagian QA diubah');
    await require('./layout-refinement')(page,base,fixture,output);
    await require('./page-heading-cleanup')(page, base, fixture, output);
    const salaryGroups = ['PENGHASILAN', 'POTONGAN', 'GAJI BERSIH'];
    const expectGroups = async (table, groups) => {
      const headings = table.locator('thead .report-column-groups th[scope="colgroup"]');
      await expect(headings).toHaveText(groups);
      expect(await table.evaluate(element => {
        const heading = element.querySelector('.report-column-groups');
        const span = Array.from(heading.cells).reduce((total, cell) => total + cell.colSpan, 0);
        return span === element.tBodies[0].rows[0].cells.length;
      })).toBe(true);
    };
    const report = async (query, filename, checkScreen = async () => {}) => {
      await page.goto(base + '/laporan?' + new URLSearchParams({ bulan: '10', tahun: '2026', view: '1', ...query }));
      await expect(page.getByRole('button', { name: 'Cetak / Simpan PDF', exact: true })).toBeVisible();
      await expect(page.locator('[data-print-timestamp]').first()).toContainText(/\d{2}-[A-Z][a-z]{2}-\d{4}, \d{2}:\d{2}:\d{2} WIB/);
      const isSlip = query.type.startsWith('slip_');
      if (isSlip) {
        const list = page.getByRole('table', {name:'Daftar slip gaji'});
        await expect(list).toBeVisible();
        await expectGroups(list, salaryGroups);
        await expect(page.locator('[data-slip-print]')).toBeHidden();
        await expect(page.locator('#admin-slip-viewer')).toBeHidden();
      } else {
        const groups = query.type === 'absensi' ? ['KEHADIRAN']
          : query.type === 'gapok' ? ['PENGHASILAN', 'TARIF', 'TOTAL TETAP']
            : query.rincian === '1' ? ['KEHADIRAN', ...salaryGroups] : salaryGroups;
        await expectGroups(page.locator('.report-table:visible'), groups);
      }
      await checkScreen();
      await page.evaluate(() => {
        window.printCalls = 0;
        window.print = () => { window.printCalls++; window.dispatchEvent(new Event('beforeprint')); };
      });
      await page.getByRole('button', { name: 'Cetak / Simpan PDF', exact: true }).click();
      expect(await page.evaluate(() => window.printCalls)).toBe(1);
      for (const stamp of await page.locator('[data-print-timestamp]').all()) await expect(stamp).toHaveText('31-Oct-2026, 16:30:25 WIB');
      await page.emulateMedia({media:'print'});
      if (isSlip) {
        await expect(page.locator('[data-slip-print] .salary-slip-details').first()).toBeVisible();
        const logo = page.locator('.salary-slip-logo').first();
        await expect(logo).toHaveAttribute('src', /\/mutiara-hikmah-slip\.jpg$/);
        await expect.poll(() => logo.evaluate(image => [image.naturalWidth, image.naturalHeight])).toEqual([447, 447]);
        await expect(page.locator('[data-slip-list]')).toBeHidden();
        const slip = page.locator('[data-slip-print] .salary-slip').first();
        await expect(slip.locator('.salary-slip-net span')).toHaveText('GAJI BERSIH');
        await expect(slip.locator('.salary-slip-breakdown h3')).toHaveText(['PENGHASILAN', 'POTONGAN']);
      } else if (query.rincian === '1') {
        const tables = page.locator('.print-report-section .report-table');
        const sections = [['PENGHASILAN'], ['POTONGAN'], ['KEHADIRAN'], salaryGroups];
        for (const [index, groups] of sections.entries()) await expectGroups(tables.nth(index), groups);
      } else {
        await expect(page.locator('.report-table .report-column-groups')).toBeVisible();
      }
      await page.pdf({ path: path.join(output, filename + '.pdf'), preferCSSPageSize: true, printBackground: true, displayHeaderFooter: false, scale: 1 });
      await page.emulateMedia({media:'screen'});
      await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
      if (isSlip) {
        await expect(page.locator('[data-slip-list]')).toBeVisible();
      }
    };
    await report({ type: 'slip_karyawan', nip: fixture.reference.nip, bulan:'9' }, 'reference-slip');
    await page.screenshot({path:path.join(output,'reference-slip-screen.png'),fullPage:true});
    await report({ type: 'slip_karyawan', nip: fixture.first.nip }, 'single-slip');
    await expect(page.locator('.slip')).toHaveCount(1);
    const opener = page.getByRole('button', {name:/Lihat slip Karyawan Pengujian Nama/});
    const viewer = page.getByRole('dialog', {name:'Pratinjau slip'});
    await opener.focus();
    await page.keyboard.press('Enter');
    await expect(viewer).toBeVisible();
    await expect(viewer.locator('.salary-slip-details')).toBeVisible();
    await expect(viewer.locator('.salary-slip-accounting')).toContainText(fixture.officer);
    await expect(viewer.locator('.salary-slip-identity')).toContainText(fixture.first.name);
    for (const [field, value] of Object.entries(fixture.first.numbers)) {
      if (field === 'arisan' && BigInt(value) === 0n) {
        await expect(viewer.locator('[data-slip-field="arisan"]')).toHaveCount(0);
        continue;
      }
      const attendance = ['hefektif','hmasuk','hijin','halpha','lembur','infal','overtime'].includes(field);
      const attribute = attendance ? 'data-slip-quantity' : 'data-slip-field';
      const expected = attendance ? value : value.startsWith('-') ? '-Rp ' + currency(value).slice(1) : 'Rp ' + currency(value);
      await expect(viewer.locator(`[${attribute}="${field}"]`)).toHaveText(expected);
    }
    await expect(viewer.locator('[data-slip-field=lain1]')).toHaveText('Rp 23.456');
    await expect(viewer.locator('[data-slip-field=kelebihan]')).toHaveText('Rp 7.890');
    await page.screenshot({ path: path.join(output, 'slip-screen.png'), fullPage: true });
    for (const width of [430, 390, 320]) {
      await page.setViewportSize({ width, height: 844 });
      await expect.poll(() => page.locator('#sidebar').evaluate(sidebar => sidebar.getBoundingClientRect().right)).toBeLessThanOrEqual(1);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
      await expect.poll(async () => (await viewer.boundingBox()).width).toBe(width);
      await page.screenshot({ path: path.join(output, `slip-screen-${width}.png`) });
    }
    await page.keyboard.press('Escape');
    await expect(viewer).toBeHidden();
    await expect(opener).toBeFocused();
    await page.setViewportSize({ width: 1600, height: 1000 });
    await report({ type: 'slip_karyawan' }, 'all-slips');await expect(page.locator('.slip')).toHaveCount(2);
    await expect(page.locator('.slip').nth(1).locator('[data-slip-field=tbersih]')).toHaveText('-Rp 1.000');
    await report({ type: 'slip_bagian', bagian: 'PA001' }, 'department-slips');await expect(page.locator('.slip')).toHaveCount(1);
    await report({ type: 'slip_bagian' }, 'all-department-slips');await expect(page.locator('.slip')).toHaveCount(2);
    for (const width of [430, 390, 320]) {
      await page.setViewportSize({ width, height: 844 });
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
    }
    await page.setViewportSize({ width: 1600, height: 1000 });
    await page.goto(base + '/laporan?type=slip_karyawan&bulan=7&tahun=2026&view=1');
    await expect(page.locator('[data-slip-summary]:visible')).toHaveCount(8);
    await expect(page.getByRole('navigation', {name:'Halaman daftar slip'})).toHaveCount(0);
    await page.locator('.report-surface').screenshot({path:path.join(output,'eight-slips-screen.png')});
    await report({type:'slip_bagian', bagian:'PA001', bulan:'8'}, 'paginated-slips', async () => {
      await expect(page.locator('[data-slip-summary]:visible')).toHaveCount(10);
      await expect(page.locator('[data-slip-range]')).toHaveText('Slip 1–10 dari 13');
      await page.getByRole('button', {name:'Berikutnya', exact:true}).click();
      await expect(page.locator('[data-slip-summary]:visible')).toHaveCount(3);
      await expect(page.locator('[data-slip-range]')).toHaveText('Slip 11–13 dari 13');
      const last = page.getByRole('button', {name:/Lihat slip Karyawan Batch 13/});
      await last.click();
      await expect(viewer.locator('.salary-slip-identity')).toContainText('Karyawan Batch 13');
      await viewer.getByRole('button', {name:'Tutup pratinjau'}).click();
      await expect(last).toBeFocused();
      await page.setViewportSize({width:320,height:844});
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
      await page.setViewportSize({width:1600,height:1000});
    });
    for (const type of ['rekap_bagian', 'rekap_periode', 'rekap_periode_bagian', 'absensi', 'gapok']) {
      await report({ type, dari_bulan: '1', dari_tahun: '2010', sampai_bulan: '10', sampai_tahun: '2026' }, type);
      await expect(page.locator('.report-table')).toBeVisible();
      if (type.startsWith('rekap_')) {
        const totals = type === 'rekap_bagian' ? fixture.monthly_totals : fixture.range_totals;
        for (const value of Object.values(totals)) await expect(page.locator('.report-table tfoot')).toContainText('Rp ' + currency(value));
      }
    }
    await report({ type: 'rekap_periode', dari_bulan: '1', dari_tahun: '2010', sampai_bulan: '10', sampai_tahun: '2026', rincian: '1' }, 'detailed');
    await expect(page.locator('.detailed-print .print-report-section')).toHaveCount(4);
    expect(await page.locator('.detailed-screen thead th[data-field]').evaluateAll(cells =>
      cells.map(cell => cell.dataset.field).filter(field => ['tpenghasilan', 'tpotongan', 'tbersih'].includes(field))
    )).toEqual(['tpenghasilan', 'tpotongan', 'tbersih']);
    await page.goto(base + '/transaksi?bulan=10&tahun=2026');
    await page.getByRole('link', { name: 'Slip ' + fixture.first.nip, exact: true }).click();
    await expect(page.locator('.slip')).toHaveCount(1);
    await page.goto(base + '/transaksi/form?id=' + fixture.first.id);
    await page.getByRole('link', { name: 'Pratinjau slip', exact: true }).click();
    await expect(page.locator('.slip')).toHaveCount(1);
    await page.goto(base + '/laporan?type=slip_karyawan&bulan=1&tahun=2099&view=1');
    await expect(page.getByRole('button', { name: 'Cetak / Simpan PDF', exact: true })).toHaveCount(0);
    expect(errors).toEqual([]);
    console.log('PASS: CRUD Master, tujuh laporan, kedua slip dan batch A4 portrait; pratinjau kembali ke tampilan layar; pintasan slip, nominal, petugas, jam WIB, data kosong dan mobile.');
  } finally {
    await browser?.close();
    if (server) { server.kill();if (server.exitCode === null) await new Promise(resolve => server.once('exit', resolve)); }
    if (created) {
      const cleanup = spawnSync('php', [fixtureScript, database, 'cleanup'], { cwd: root, encoding: 'utf8', windowsHide: true });
      if (cleanup.status !== 0) throw new Error('Pembersihan database uji gagal: ' + cleanup.stderr);
    }
  }
})().catch(error => { console.error(error);process.exitCode = 1; });
