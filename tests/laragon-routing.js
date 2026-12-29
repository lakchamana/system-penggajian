'use strict';
// Run after the browser suite has prepared the isolated penggajian_test database.
const { chromium, expect } = require('@playwright/test');
const { spawn } = require('node:child_process');
const net = require('node:net');
const path = require('node:path');
const fs = require('node:fs');
const root = path.resolve(__dirname, '..');
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
const masterItems = [
  ['bagian', 'Data Bagian'],
  ['tunj_konsumsi', 'Data Konsumsi'], ['tunj_infal', 'Data Infal'],
  ['tunj_overtime', 'Data Overtime'], ['tunj_jam', 'Data Kelebihan Mengajar'], ['tunj_lain', 'Tunjangan Lain-lain'],
  ['p_anak', 'Potongan Anak'], ['p_bjbs', 'Pot. BPJSTK'],
  ['p_lunak', 'Potongan Pinjaman Lunak'], ['tabungan', 'Tabungan']
];
const reportItems = [
  ['slip_karyawan', 'Slip Gaji'], ['slip_bagian', 'Slip Gaji per Bagian'],
  ['rekap_bagian', 'Rekap Gaji per Bagian'], ['rekap_periode', 'Rekap Gaji per Periode'],
  ['rekap_periode_bagian', 'Rekap Gaji per Periode per Bagian'],
  ['absensi', 'Rekap Absensi'], ['gapok', 'Rekap Gapok']
];

async function verifySidebar(page, base, folder) {
  const workspace = page.getByRole('navigation', { name: 'Ruang kerja', exact: true });
  const master = workspace.locator('[data-nav-group=master]');
  const transactions = workspace.locator('[data-nav-group=transaksi]');
  const reports = workspace.locator('[data-nav-group=laporan]');
  await expect(workspace.locator(':scope > a, :scope > details > summary')).toHaveText(['Dashboard', 'Master', 'Transaksi', 'Laporan']);
  await expect(master.locator('.nav-submenu a')).toHaveText(masterItems.map(item => item[1]));
  await expect(transactions.locator('.nav-submenu a')).toHaveText(['Karyawan', 'Penggajian']);
  await expect(reports.locator('.nav-submenu a')).toHaveText(reportItems.map(item => item[1]));
  await expect(workspace.locator('a[href$="/master/tunj_lembur"]')).toHaveCount(0);
  await master.locator('summary').focus();
  await page.keyboard.press('Enter');
  await expect(master).toHaveJSProperty('open', true);
  await page.keyboard.press('Space');
  await expect(master).toHaveJSProperty('open', false);
  await master.locator('summary').click();
  await transactions.locator('summary').click();
  await expect(master).toHaveJSProperty('open', true);
  await expect(transactions).toHaveJSProperty('open', true);
  for (const [key, label] of masterItems) {
    await master.getByRole('link', { name: label, exact: true }).click();
    await expect(page).toHaveURL(base + '/master/' + key);
    await expect(master).toHaveJSProperty('open', true);
    await expect(workspace.locator('a[aria-current=page]')).toHaveText(label);
    await expect(page.locator('.breadcrumb-area strong')).toHaveText('Master');
  }
  await transactions.locator('summary').click();
  await transactions.getByRole('link', { name: 'Karyawan', exact: true }).click();
  await expect(page).toHaveURL(base + '/master/karyawan');
  await expect(transactions).toHaveJSProperty('open', true);
  await expect(page.locator('.breadcrumb-area strong')).toHaveText('Transaksi');
  for (const suffix of ['?new=1', '?edit=1']) {
    await page.goto(base + '/master/karyawan' + suffix);
    await expect(transactions).toHaveJSProperty('open', true);
    await expect(workspace.locator('a[aria-current=page]')).toHaveText('Karyawan');
  }
  await reports.locator('summary').click();
  for (const [type, label] of reportItems) {
    await reports.getByRole('link', { name: label, exact: true }).click();
    await expect(page).toHaveURL(base + '/laporan?type=' + type);
    await expect(page.locator('.filter-bar input[name=type]')).toHaveValue(type);
    await expect(page.locator('.report-types,.report-type')).toHaveCount(0);
    await expect(page.getByRole('navigation', { name: 'Jenis laporan', exact: true })).toHaveCount(0);
    await expect(page.locator('.page-heading .eyebrow,.page-heading p')).toHaveCount(0);
    await expect(reports).toHaveJSProperty('open', true);
    await expect(workspace.locator('a[aria-current=page]')).toHaveText(label);
    await expect(page.locator('.breadcrumb-area strong')).toHaveText('Laporan');
    await expect(page.locator('.report-document')).toHaveCount(0);
    await page.getByRole('button', { name: 'Tampilkan', exact: true }).click();
    await expect(workspace.locator('a[aria-current=page]')).toHaveText(label);
    await expect(page.locator('.report-toolbar')).toBeVisible();
    await expect(page.locator('.report-toolbar h2')).toHaveText('Pratinjau');
  }
  for (const suffix of ['', '?type=tidak_valid']) {
    await page.goto(base + '/laporan' + suffix);
    await expect(workspace.locator('a[aria-current=page]')).toHaveText('Slip Gaji');
  }
  await page.goto(base + '/master/tunj_lembur');
  await expect(page.locator('h1')).toContainText('Lembur');
  const settings = page.getByRole('navigation', { name: 'Pengaturan', exact: true });
  for (const [label, route] of [['Data & Migrasi', '/migrasi'], ['Profil Saya', '/profil']]) {
    await settings.getByRole('link', { name: label, exact: true }).click();
    await expect(page).toHaveURL(base + route);
  }
  const qaPath = path.join(root, 'storage/qa');
  fs.mkdirSync(qaPath, { recursive: true });
  for (const width of [1600, 768, 390]) {
    await page.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
    await page.goto(base + '/master/p_lunak');
    if (width === 390) await page.getByRole('button', { name: 'Buka navigasi', exact: true }).click();
    await transactions.locator('summary').click();
    await reports.locator('summary').click();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
    expect(await page.locator('.sidebar').evaluate(element => element.scrollWidth <= element.clientWidth)).toBeTruthy();
    for (const link of await workspace.locator('.nav-submenu a').all()) {
      expect(await link.evaluate(element => element.scrollWidth <= element.clientWidth && element.scrollHeight <= element.clientHeight)).toBeTruthy();
    }
    await page.locator('.sidebar').evaluate(element => { element.scrollTop = 0; });
    await page.screenshot({ path: path.join(qaPath, `sidebar-${folder ? 'folder' : 'root'}-${width}.png`) });
    await workspace.getByRole('link', { name: 'Rekap Gaji per Periode per Bagian', exact: true }).scrollIntoViewIfNeeded();
    await expect(workspace.getByRole('link', { name: 'Rekap Gaji per Periode per Bagian', exact: true })).toBeInViewport();
    if (width === 390) await page.screenshot({ path: path.join(qaPath, `sidebar-${folder ? 'folder' : 'root'}-mobile-reports.png`) });
    if (width === 390) {
      await page.keyboard.press('Escape');
      await expect(page.locator('body')).not.toHaveClass(/sidebar-open/);
      await expect(page.getByRole('button', { name: 'Buka navigasi', exact: true })).toHaveAttribute('aria-expanded', 'false');
    }
  }
  await page.setViewportSize({ width: 1600, height: 1000 });
  await page.goto(base + '/admin');
  await transactions.locator('summary').click();
  await transactions.getByRole('link', { name: 'Penggajian', exact: true }).click();
  await expect(page).toHaveURL(base + '/transaksi');
  await expect(workspace.locator('a[aria-current=page]')).toHaveText('Penggajian');
}

async function availablePort() {
  const server = net.createServer();
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const port = server.address().port;
  await new Promise(resolve => server.close(resolve));
  return port;
}

async function verifyFavicons(page, base, prefix, verifyAssets = false) {
  for (const size of [16, 32]) {
    const asset = `/public/assets/favicon-${size}.png`;
    await expect(page.locator(`link[rel=icon][sizes="${size}x${size}"]`)).toHaveAttribute('href', prefix + asset);
    if (verifyAssets) {
      const response = await page.request.get(base + asset);
      expect(response.ok()).toBeTruthy();
      expect(response.headers()['content-type']).toContain('image/png');
      const png = await response.body();
      expect(png.readUInt32BE(16)).toBe(size);
      expect(png.readUInt32BE(20)).toBe(size);
    }
  }
}

async function verifySearchAndReportLayout(page, base, folder) {
  const qaPath = path.join(root, 'storage/qa');
  await page.goto(base + '/master/karyawan');
  const search = page.locator('#master-search');
  await search.focus();
  await expect(page.locator('#master-search-options')).toBeVisible();
  const firstChoice = page.locator('#master-search-options .dropdown-item').first();
  const employeeCode = await firstChoice.getAttribute('data-select-value');
  const employeeName = await firstChoice.locator('.employee-option-name').textContent();
  await search.fill(employeeName);
  await expect(firstChoice).toBeVisible();
  await search.fill('tidak-ada-hasil-qa-routing');
  await expect(page.locator('#master-search-options .select-dropdown-empty')).toBeVisible();
  await search.fill(employeeName);
  await search.press('ArrowDown');
  await expect(firstChoice).toBeFocused();
  await firstChoice.press('Enter');
  await expect(search).toHaveValue(employeeCode);
  await expect(page.locator('#master-search-options')).toBeHidden();
  await search.fill(employeeName);
  await page.getByRole('button', { name: 'Cari', exact: true }).click();
  await expect(page.locator('tbody')).toContainText(employeeName);
  await page.goto(base + '/master/p_anak?new=1');
  await page.locator('#master-nip-toggle').click();
  const employeeSearch = page.locator('#master-nip-options input[type=search]');
  await expect(employeeSearch).toBeVisible();
  await employeeSearch.fill(employeeName);
  await expect(page.locator(`#master-nip-options [data-select-value="${employeeCode}"]`)).toBeVisible();
  for (const [type] of reportItems) {
    await page.goto(base + '/laporan?type=' + type);
    const dimensions = await page.locator('.report-filters .field').evaluateAll(fields => fields.map(field => {
      const control = field.querySelector('input.form-control,button.select-dropdown-toggle');
      const rect = control.getBoundingClientRect();
      return { width: rect.width, height: rect.height };
    }));
    expect(Math.max(...dimensions.map(item => item.height)) - Math.min(...dimensions.map(item => item.height))).toBeLessThan(1);
    for (const item of dimensions) expect(item.height).toBe(48);
    const actionBounds=await page.locator('.report-actions').boundingBox();
    const formBounds=await page.locator('.report-filters').boundingBox();
    expect(Math.abs(actionBounds.x+actionBounds.width-(formBounds.x+formBounds.width-24))).toBeLessThan(2);
    await expect(page.locator('.report-actions').getByRole('link',{name:'Reset',exact:true})).toBeVisible();
  }
  await page.goto(base + '/laporan?type=rekap_periode');
  const reportEmployee = page.locator('#report-employee');
  await reportEmployee.focus();
  await expect(page.locator('#report-employee-options')).toBeVisible();
  await reportEmployee.fill(employeeName);
  await expect(page.locator(`#report-employee-options [data-select-value="${employeeCode}"]`)).toBeVisible();
  await page.locator(`#report-employee-options [data-select-value="${employeeCode}"]`).click();
  await expect(reportEmployee).toHaveValue(employeeCode);
  await expect(page.locator('#report-employee-options')).toBeHidden();
  await page.screenshot({ path: path.join(qaPath, `report-filters-${folder ? 'folder' : 'root'}-1600.png`) });
  for (const width of [1024, 390, 320]) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto(base + '/laporan?type=rekap_periode');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
    await page.screenshot({ path: path.join(qaPath, `report-filters-${folder ? 'folder' : 'root'}-${width}.png`), fullPage: true });
    if (width < 761) await page.getByRole('button', { name: 'Buka navigasi', exact: true }).click();
    await page.locator('[data-nav-group=master] > summary').click();
    const workspace = page.getByRole('navigation', { name: 'Ruang kerja', exact: true });
    for (const link of await workspace.locator('.nav-submenu a').all()) {
      expect(await link.evaluate(element => {
        return element.scrollWidth <= element.clientWidth && element.scrollHeight <= element.clientHeight;
      })).toBeTruthy();
    }
    expect(await page.locator('.sidebar').evaluate(element => element.getBoundingClientRect().width)).toBe(width < 761 ? 240 : 260);
    expect(await page.locator('.app-main').evaluate(element => parseFloat(getComputedStyle(element).marginLeft))).toBe(width < 761 ? 0 : 260);
    await page.locator('.sidebar').evaluate(element => { element.scrollTop = 0; });
    await page.screenshot({ path: path.join(qaPath, `sidebar-compact-${folder ? 'folder' : 'root'}-${width}.png`) });
    if (width < 761) await page.keyboard.press('Escape');
    await page.goto(base + '/transaksi');
    const payrollDimensions = await page.locator('.payroll-filters .field').evaluateAll(fields => fields.map(field => {
      const control = field.querySelector('input.form-control,button.select-dropdown-toggle');
      const rect = control.getBoundingClientRect();
      return { width: rect.width, height: rect.height };
    }));
    expect(Math.max(...payrollDimensions.map(item => item.width)) - Math.min(...payrollDimensions.map(item => item.width))).toBeLessThan(1);
    for (const item of payrollDimensions) expect(item.height).toBe(48);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
    await page.screenshot({ path: path.join(qaPath, `payroll-filters-${folder ? 'folder' : 'root'}-${width}.png`), fullPage: true });
  }
  await page.setViewportSize({ width: 1600, height: 1000 });
  await page.goto(base + '/transaksi');
  const desktopDimensions = await page.locator('.payroll-filters .field').evaluateAll(fields => fields.map(field => {
    const rect = field.querySelector('input.form-control,button.select-dropdown-toggle').getBoundingClientRect();
    return { width: rect.width, height: rect.height, y: rect.y };
  }));
  for (const item of desktopDimensions) { expect(item.height).toBe(48); expect(item.y).toBe(desktopDimensions[0].y); }
  expect(desktopDimensions[3].width).toBeGreaterThan(desktopDimensions[0].width*1.8);
  const payrollAction=await page.locator('.payroll-filters').getByRole('button',{name:'Tampilkan',exact:true}).boundingBox();
  const payrollForm=await page.locator('.payroll-filters').boundingBox();
  expect(payrollAction.width).toBe(260);expect(Math.abs(payrollAction.x+payrollAction.width-(payrollForm.x+payrollForm.width-23))).toBeLessThan(1);
  await page.screenshot({ path: path.join(qaPath, `payroll-filters-${folder ? 'folder' : 'root'}-1600.png`), fullPage: true });
  await page.goto(base + '/transaksi/form');
  await page.locator('#employee-nip').focus();
  await expect(page.locator('#employee-nip-options')).toBeVisible();
  await page.locator('#employee-nip').fill(employeeName);
  await page.locator(`#employee-nip-options [data-select-value="${employeeCode}"]`).click();
  await expect(page.locator('#employee-nip')).toHaveValue(employeeCode);
  await expect(page.locator('#employee-name')).toHaveValue(employeeName);
  await page.goto(base + '/transaksi');
  await page.locator('#list-search').focus();
  await expect(page.locator('#list-search-options')).toBeVisible();
  await page.locator('#list-search').fill(employeeName);
  await expect(page.locator(`#list-search-options [data-select-value="${employeeCode}"]`)).toBeVisible();
  await page.goto(base + '/transaksi');
}

async function verify(browser, folder) {
  const port = await availablePort();
  const prefix = folder ? '/' + path.basename(root) : '';
  const base = `http://127.0.0.1:${port}${prefix}`;
  const server = spawn('php', ['-d', 'variables_order=EGPCS', '-S', `127.0.0.1:${port}`, '-t', folder ? path.dirname(root) : root, path.join(root, 'scripts/router.php')], {
    cwd: root, env: { ...process.env, DB_DATABASE: 'penggajian_test' }, stdio: 'ignore', windowsHide: true
  });
  let context;
  try {
    let ready = false;
    for (let attempt = 0; attempt < 50; attempt++) {
      try { ready = (await fetch(base + '/admin/login')).ok; } catch {}
      if (ready) break;
      if (server.exitCode !== null) throw new Error('The isolated PHP test server exited.');
      await delay(100);
    }
    if (!ready) throw new Error('The isolated login page is unavailable.');
    context = await browser.newContext({ viewport: { width: 1600, height: 1000 } });
    const page = await context.newPage();
    const failures = [];
    page.on('pageerror', error => failures.push(error.message));
    page.on('response', response => { if (response.status() >= 400 && !(response.status() === 422 && new URL(response.url()).pathname === prefix + '/api/hitung')) failures.push(`${response.status()} ${response.url()}`); });
    page.on('request', request => {
      const address = new URL(request.url());
      if (address.origin === new URL(base).origin && !address.pathname.startsWith(prefix + '/')) failures.push('Request escaped the application folder: ' + address.pathname);
    });
    await page.goto(base + '/');
    await expect(page).toHaveURL(base + '/karyawan/login');
    await expect(page.getByLabel('NIP', { exact: true })).toBeVisible();
    await verifyFavicons(page, base, prefix, true);
    await page.goto(base + '/admin');
    await expect(page).toHaveURL(base + '/admin/login');
    await verifyFavicons(page, base, prefix);
    await expect(page.locator('.auth-form')).toHaveAttribute('action', prefix + '/admin/login');
    await page.getByLabel('ID pengguna', { exact: true }).fill('qa_penggajian');
    await page.getByLabel('Kata sandi', { exact: true }).fill('Qa!Payroll-2026-Local');
    await page.getByRole('button', { name: 'Masuk ke ruang kerja' }).click();
    await expect(page).toHaveURL(base + '/admin');
    await expect(page.getByRole('heading', { name: 'Dashboard Penggajian.' })).toBeVisible();
    await verifyFavicons(page, base, prefix);
    await expect(page.locator('.main-nav > .nav-item-link.active')).toHaveAttribute('href', prefix + '/admin');
    await verifySidebar(page, base, folder);
    await verifySearchAndReportLayout(page, base, folder);
    await expect(page).toHaveURL(base + '/transaksi');
    const listUrl = base + '/transaksi?bulan=1&tahun=2098';
    await page.goto(listUrl);
    const dialog = page.getByRole('dialog', { name: 'Transaksi Baru', exact: true });
    const launch = page.getByRole('link', { name: 'Transaksi baru', exact: true });
    await expect(page.locator('#payroll-form')).toHaveCount(0);
    let documents = 0, formRequests = 0, listRequests = 0, saveRequests = 0;
    const record = request => {
      if (request.resourceType() === 'document') documents++;
      const url = new URL(request.url());
      if (url.searchParams.get('fragment') === 'form') formRequests++;
      if (url.searchParams.get('fragment') === 'list') listRequests++;
      if (url.pathname === prefix + '/transaksi/form' && request.method() === 'POST') saveRequests++;
    };
    page.on('request', record);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.getByRole('link', { name: 'Buat transaksi', exact: true }).click();
    await expect(dialog.getByRole('heading', { name: 'Transaksi Baru', exact: true })).toBeVisible();
    await expect(page.locator('#form-year')).toHaveValue('2098');
    expect(await dialog.evaluate(element => element.scrollWidth <= element.clientWidth)).toBeTruthy();
    await dialog.getByRole('button', { name: 'Batal', exact: true }).click();
    await expect(page.locator('#payroll-form')).toHaveCount(0);
    await expect(page).toHaveURL(listUrl);
    expect(listRequests).toBe(0);
    expect(saveRequests).toBe(0);
    if (!folder) await page.setViewportSize({ width: 1600, height: 1000 });
    await page.locator('#list-year').fill('2099');
    await launch.click();
    await expect(dialog).toBeVisible();
    await expect(page.locator('#payroll-form')).toHaveAttribute('action', prefix + '/transaksi/form');
    await expect(page.locator('#form-year')).toHaveValue('2098');
    await expect(page.locator('[name=calculation_mode]')).toHaveCount(0);
    await dialog.getByLabel('Hari efektif', { exact: true }).fill('21');
    await dialog.getByLabel('Masuk kerja', { exact: true }).fill('20');
    await page.locator('#employee-nip').focus();
    await expect(page.locator('#employee-nip-options')).toBeVisible();
    await page.locator('#employee-nip-options [data-select-value="000000000000001"]').click();
    await expect(page.locator('#employee-name')).not.toHaveValue('');
    const feedback = dialog.locator('#feedback-modal');
    await dialog.getByRole('button', { name: 'Simpan penghasilan', exact: true }).click();
    await feedback.getByRole('button', { name: 'Kembali Periksa', exact: true }).click();
    await expect(dialog.getByLabel('Masuk kerja', { exact: true })).toHaveValue('20');
    expect(listRequests).toBe(0);
    expect(saveRequests).toBe(0);
    await dialog.getByLabel('Masuk kerja', { exact: true }).fill('21');
    await dialog.getByRole('button', { name: 'Simpan penghasilan', exact: true }).click();
    await expect(page.locator('#payroll-form')).toHaveCount(0);
    await expect(page).toHaveURL(listUrl);
    const edit = page.getByRole('link', { name: 'Ubah transaksi 000000000000001', exact: true });
    const savedId = new URL(await edit.getAttribute('href'), base).searchParams.get('id');
    try {
      const success = page.locator('#feedback-modal');
      await expect(success).toContainText('Penghasilan berhasil disimpan.');
      await success.getByRole('button', { name: 'Mengerti', exact: true }).click();
      await expect(page.locator('#list-year')).toHaveValue('2099');
      expect(documents).toBe(0);
      expect(formRequests).toBe(2);
      expect(listRequests).toBe(1);
      expect(saveRequests).toBe(1);
      page.off('request', record);
      await page.setViewportSize({ width: 1600, height: 1000 });
      await edit.click();
      await expect(page.getByRole('heading', { name: 'Rincian Penghasilan', exact: true })).toBeVisible();
      await page.getByRole('link', { name: 'Kembali ke daftar transaksi', exact: true }).click();
      await expect(page.locator('[data-nav-group=transaksi]')).toHaveJSProperty('open', true);
      await expect(page.getByRole('navigation', { name: 'Ruang kerja', exact: true }).locator('a[aria-current=page]')).toHaveText('Penggajian');
      await expect(page.locator('.breadcrumb-area strong')).toHaveText('Transaksi');
    } finally {
      const token = await page.locator('meta[name=csrf-token]').getAttribute('content');
      const deleted = await page.request.post(base + '/transaksi', { form: { _csrf: token, id: savedId } });
      expect(deleted.ok()).toBeTruthy();
    }
    await page.goto(base + '/master/karyawan?new=1');
    await expect(page.locator('.master-form-panel form')).toHaveAttribute('action', prefix + '/master/karyawan');
    await page.getByRole('link', { name: 'Batal', exact: true }).click();
    await expect(page).toHaveURL(base + '/master/karyawan');
    await page.locator('[data-nav-group=laporan] > summary').click();
    await page.getByRole('navigation', { name: 'Ruang kerja', exact: true }).getByRole('link', { name: 'Slip Gaji', exact: true }).click();
    await expect(page).toHaveURL(base + '/laporan?type=slip_karyawan');
    const csrf = await page.request.post(base + '/api/hitung', { form: { hefektif: '21' } });
    expect(csrf.status()).toBe(419);
    expect(csrf.headers()['content-type']).toContain('application/json');
    const archive = await page.request.get(base + '/storage/legacy/export.json');
    expect(archive.status()).toBe(403);
    await page.getByRole('button', { name: 'Keluar akun', exact: true }).click();
    await expect(page).toHaveURL(base + '/admin/login');
    expect(failures).toEqual([]);
    console.log(`PASS: ${folder ? 'folder' : 'domain root'} login, assets, navigation, forms, API, CSRF, archive protection, and logout.`);
  } finally {
    await context?.close();
    server.kill();
    if (server.exitCode === null) await new Promise(resolve => server.once('exit', resolve));
  }
}

(async () => {
  const browser = await chromium.launch({ executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe', args: ['--disable-gpu'] });
  try { await verify(browser, false); await verify(browser, true); }
  finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
