'use strict';
const {chromium,expect}=require('@playwright/test');
const {spawn,execFileSync}=require('node:child_process');
const {randomBytes,createHash}=require('node:crypto');
const net=require('node:net'),path=require('node:path'),fs=require('node:fs');
const root=path.resolve(__dirname,'..'),database='penggajian_employee_test_'+randomBytes(4).toString('hex');
const php=process.env.PHP_PATH||'php';
const fixture=(command,...args)=>execFileSync(php,['tests/employee-portal-fixtures.php',database,command,...args],{cwd:root,encoding:'utf8',windowsHide:true});
const initial='Mutiara@2026!',adminPassword='Qa!Portal-2026-Admin',output=path.join(root,'storage/qa/employee-portal');
const personal=['Baru2026','Kedua888','Ketiga88'];
async function freePort(){const server=net.createServer();await new Promise(r=>server.listen(0,'127.0.0.1',r));const port=server.address().port;await new Promise(r=>server.close(r));return port;}
async function ready(base){for(let i=0;i<80;i++){try{if((await fetch(base+'/login')).ok)return;}catch{}await new Promise(r=>setTimeout(r,100));}throw new Error('Server uji belum siap.');}
async function closeFeedback(page){await page.waitForLoadState('load');const modal=page.locator('#feedback-modal'),events=page.locator('#feedback-events');const count=await events.count()?JSON.parse(await events.textContent()).length:0;for(let i=0;i<count;i++){await expect(modal).toBeVisible();await page.locator('#feedback-accept').click();}if(!count&&await modal.isVisible())await page.locator('#feedback-accept').click();await expect(modal).toBeHidden();await expect(page.locator('.modal-backdrop')).toHaveCount(0);}
async function later(page){await expect(page.locator('#feedback-title')).toHaveText('Ubah Password Awal');await page.getByRole('button',{name:'Nanti',exact:true}).click();await expect(page.locator('#feedback-modal')).toBeHidden();await expect(page.locator('.modal-backdrop')).toHaveCount(0);}
async function login(page,base,username,password,portal='karyawan'){await page.goto(base+'/'+portal+'/login');await closeFeedback(page);await page.getByLabel(portal==='admin'?'ID pengguna':'NIP',{exact:true}).fill(username);await page.getByLabel('Kata sandi',{exact:true}).fill(password);await page.getByRole('button',{name:'Masuk ke ruang kerja'}).click();}
async function changePassword(page,current,password){await closeFeedback(page);await page.getByLabel('Kata sandi saat ini',{exact:true}).fill(current);await page.getByLabel('Kata sandi baru',{exact:true}).fill(password);await page.getByLabel('Konfirmasi kata sandi baru',{exact:true}).fill(password);await page.getByRole('button',{name:'Simpan Password Baru'}).click();}
async function noOverflow(page){expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)).toBe(true);}
async function verifyPasswordToggle(page, id) {
 const input=page.locator('#'+id),toggle=page.locator('[aria-controls="'+id+'"][data-password-toggle]');
 const fieldLabel=(await page.locator('label[for="'+id+'"]').innerText()).toLocaleLowerCase('id');
 const bounds=await toggle.boundingBox();
 expect(bounds.width).toBeGreaterThanOrEqual(44);
 expect(bounds.height).toBeGreaterThanOrEqual(44);
 await expect(toggle.locator('.password-eye-closed')).toBeVisible();
 await expect(toggle.locator('.password-eye-open')).toBeHidden();
 await toggle.focus();
 await page.keyboard.press('Space');
 await expect(input).toHaveAttribute('type','text');
 await expect(toggle).toHaveAccessibleName('Sembunyikan '+fieldLabel);
 await expect(toggle.locator('.password-eye-closed')).toBeHidden();
 await expect(toggle.locator('.password-eye-open')).toBeVisible();
 await page.keyboard.press('Enter');
 await expect(input).toHaveAttribute('type','password');
 await expect(toggle).toHaveAccessibleName('Tampilkan '+fieldLabel);
 await expect(toggle.locator('.password-eye-closed')).toBeVisible();
}
async function verifyModalOnPhone(page) {
 const spacer=await page.addStyleTag({content:'body{min-height:1400px}'});
 const dialog=page.locator('#feedback-modal'),panel=dialog.locator('.modal-content'),body=dialog.locator('.modal-body');
 const scrollY=await page.evaluate(()=>{
  document.querySelector('[data-print]').focus({preventScroll:true});
  window.scrollTo({top:120,behavior:'instant'});
  const before=scrollY;
  void window.payrollFeedback.show({
   title:'Periksa isian formulir',confirmation:true,message:'Periksa data.',
   issues:Array.from({length:35},(_,i)=>({message:'Periksa isian nomor '+(i+1)})),
  });
  return before;
 });
 expect(scrollY).toBe(120);
 await expect(dialog).toBeVisible();
 await expect(page.locator('body')).toHaveClass(/modal-viewport-locked/);
 const first=await panel.boundingBox();
 expect(first.y).toBeGreaterThanOrEqual(0);
 expect(first.y+first.height).toBeLessThanOrEqual(page.viewportSize().height+1);
 await body.hover();
 await page.mouse.wheel(0,500);
 await expect.poll(()=>body.evaluate(el=>el.scrollTop)).toBeGreaterThan(0);
 await page.mouse.move(2,2);
 await page.mouse.wheel(0,500);
 expect((await panel.boundingBox()).y).toBeCloseTo(first.y);
 expect(await dialog.evaluate(el=>el.scrollTop)).toBe(0);
 await dialog.locator('#feedback-cancel').click();
 await expect(dialog).toBeHidden();
 await expect.poll(()=>page.evaluate(()=>window.scrollY)).toBe(scrollY);
 await expect(page.locator('[data-print]')).toBeFocused();
 await spacer.evaluate(el=>el.remove());
}
async function csrf(page){return page.locator('meta[name=csrf-token]').getAttribute('content');}
async function downloadPdf(page,filename){
 const downloaded=page.waitForEvent('download');await page.getByRole('link',{name:'Unduh PDF',exact:true}).click();const file=await downloaded;
 expect(file.suggestedFilename()).toMatch(/^slip-gaji-\d{4}-\d{2}\.pdf$/);await file.saveAs(path.join(output,filename));
 expect(fs.readFileSync(path.join(output,filename)).subarray(0,5).toString()).toBe('%PDF-');
}
async function choose(page,id,value){
 const navigation=page.waitForNavigation();
 await page.locator('#'+id+'-toggle').click();await page.locator('#'+id+'-options [data-select-value="'+value+'"]').click();
 await navigation;await expect(page.locator('#'+id)).toHaveValue(String(value));
 expect(await page.evaluate(()=>window.employeePrintCalls)).toBe(0);
}
async function verifySlipSharing(page,base){
 await page.addInitScript(() => {
  const mode = new URLSearchParams(location.search).get('qa-share');
  window.sharedSlips = [];
  if (mode === 'insecure') Object.defineProperty(window,'isSecureContext',{value:false});
  navigator.canShare = ({files}) => mode !== 'unsupported' && files.length === 1
   && files[0].type === 'application/pdf' && (mode !== 'probe-only' || files[0].size === 5);
  navigator.share = async ({files}) => {
   if (!navigator.userActivation.isActive) throw new Error('Expected a tap to share the file.');
   const [file] = files;
   window.sharedSlips.push({name:file.name,signature:await file.slice(0,5).text()});
  };
 });
 const address = base+'/karyawan/slip?bulan=10&tahun=2026';
 const pdfRoute = '**/karyawan/slip/pdf?*';
 const share = page.getByRole('button',{name:'Bagikan',exact:true});
 const download = page.getByRole('link',{name:'Unduh PDF',exact:true});
 const print = page.getByRole('button',{name:'Cetak',exact:true});
 const fallback = async () => {
  await expect(share).toHaveCount(0);
  await expect(download).toBeVisible();
  await expect(print).toBeVisible();
 };

 await page.goto(address);
 await share.click();
 await expect.poll(() => page.evaluate(() => window.sharedSlips)).toEqual([{name:'slip-gaji-2026-10.pdf',signature:'%PDF-'}]);
 await choose(page,'slip-month','11');
 await expect(page.locator('.employee-slip-export')).toHaveCount(0);
 await page.goto(base+'/karyawan/slip?bulan=1&tahun=2027');
 await share.click();
 await expect.poll(() => page.evaluate(() => window.sharedSlips)).toEqual([{name:'slip-gaji-2027-01.pdf',signature:'%PDF-'}]);

 let requests = 0;
 const rejectPdf = route => {
  requests++;
  return route.fulfill({status:503,contentType:'text/plain',body:'PDF unavailable'});
 };
 await page.route(pdfRoute,rejectPdf);
 const failedPdf = page.waitForResponse(response => response.url().includes('/karyawan/slip/pdf?') && response.status()===503);
 await page.goto(address);
 await failedPdf;
 await fallback();
 for(const mode of ['unsupported','insecure']){
  await page.goto(address+'&qa-share='+mode);
  await fallback();
 }
 expect(requests).toBe(1);
 await page.unroute(pdfRoute,rejectPdf);
 const fetchedPdf = page.waitForResponse(response => response.url().includes('/karyawan/slip/pdf?') && response.ok());
 await page.goto(address+'&qa-share=probe-only');
 await (await fetchedPdf).finished();
 await fallback();
}
async function verifyLoginGates({start,extraServers,newPage,base,employeePassword}){
 const protectedServer=async allowed=>{
  const port=await freePort();
  const address=`http://127.0.0.1:${port}/${path.basename(root)}`;
  extraServers.push(start(port,path.dirname(root),{ADMIN_ALLOWED_IPS:allowed}));
  await ready(address);
  return address;
 };
 const allowed=await protectedServer('192.0.2.10, 127.0.0.1');
 const rejected=await protectedServer('192.0.2.10');
 const malformed=await protectedServer('127.0.0.1, bukan-ip');
 const page=await newPage(390);
 for(const origin of [base,allowed,rejected,malformed]){
  for(const route of ['/karyawan','/karyawan/']){
   const response=await page.request.get(origin+route,{maxRedirects:0});
   expect(response.status(),origin+route).toBe(303);
   expect(response.headers().location).toBe(new URL(origin).pathname.replace(/\/$/,'')+'/karyawan/login');
   const post=await page.request.post(origin+route,{maxRedirects:0});
   expect(post.status(),origin+route).toBe(405);
   expect(post.headers().allow).toBe('GET');
  }
 }
 await page.goto(base+'/karyawan/');
 await expect(page).toHaveURL(base+'/karyawan/login');
 await expect(page.getByRole('heading',{name:'Masuk Karyawan.'})).toBeVisible();
 await page.goto(base);
 await expect(page).toHaveURL(base+'/karyawan/login');
 await expect(page.getByRole('heading',{name:'Masuk Karyawan.'})).toBeVisible();
 await expect(page.getByRole('link',{name:'Lupa kata sandi?'})).toHaveCount(0);
 await noOverflow(page);
 for(const width of [320,360,390,1440]){
  await page.setViewportSize({width,height:width<761?640:900});
  for(const [route,heading,label] of [
   ['/karyawan/login','Masuk Karyawan.','NIP'],
   ['/admin/login','Masuk Admin Penggajian.','ID pengguna'],
  ]){
   await page.goto(base+route);
   await expect(page.getByRole('heading',{name:heading,exact:true})).toBeVisible();
   const identifier=page.getByLabel(label,{exact:true});
   await expect(identifier).not.toBeFocused();
   await expect(identifier).toHaveAttribute('autocomplete','username');
   const submit=page.getByRole('button',{name:'Masuk ke ruang kerja',exact:true});
   await expect(submit).toBeVisible();
   if(width<761){
    await expect(page.locator('.auth-story-content')).toBeHidden();
    const bounds=await submit.boundingBox();
    expect(bounds.height).toBeGreaterThanOrEqual(44);
    expect(bounds.y+bounds.height).toBeLessThanOrEqual(640);
   }
   await page.getByRole('button',{name:'Tampilkan kata sandi',exact:true}).click();
   await expect(page.locator('#password')).toHaveAttribute('type','text');
   await page.getByRole('button',{name:'Sembunyikan kata sandi',exact:true}).click();
   await expect(page.locator('#password')).toHaveAttribute('type','password');
   await verifyPasswordToggle(page,'password');
   await noOverflow(page);
   if(route==='/karyawan/login'&&(width===320||width===1440)){
    await page.screenshot({path:path.join(output,'login-'+width+'.png'),fullPage:true});
   }
  }
 }
 await page.setViewportSize({width:390,height:1000});
 await login(page,allowed,'qa_employee_admin',adminPassword,'karyawan');
 await expect(page.locator('#feedback-message')).toHaveText('ID pengguna atau kata sandi tidak sesuai.');
 await expect(page).toHaveURL(allowed+'/karyawan/login');
 await login(page,allowed,'DUMMY003',employeePassword,'admin');
 await expect(page.locator('#feedback-message')).toHaveText('ID pengguna atau kata sandi tidak sesuai.');
 await expect(page).toHaveURL(allowed+'/admin/login');
 await noOverflow(page);
 await login(page,allowed,'qa_employee_admin',adminPassword,'admin');
 await expect(page).toHaveURL(allowed+'/admin');
 const token=await csrf(page);
 const deniedRoutes=['/admin/login','/admin','/admin/setup','/admin/forgot-password','/admin/reset-password',
  '/setup','/forgot-password','/reset-password','/master/karyawan','/master/tunj_konsumsi',
  '/laporan','/transaksi','/akun-karyawan','/migrasi','/arsip','/profil','/api/bagian','/api/karyawan'];
 for (const route of deniedRoutes) {
  expect((await page.request.get(rejected+route,{maxRedirects:0})).status(),route).toBe(403);
 }
 for (const route of ['/admin/login','/admin/setup','/admin/forgot-password','/admin/reset-password','/reset-password',
  '/admin/logout','/akun-karyawan/password','/master/tunj_konsumsi','/transaksi/form','/api/hitung']) {
  const response=await page.request.post(rejected+route,{
   form:{_csrf:token},headers:{'X-Requested-With':'XMLHttpRequest'},maxRedirects:0,
  });
  expect(response.status(),route).toBe(403);
 }
 expect((await page.request.get(malformed+'/admin/login',{maxRedirects:0})).status()).toBe(403);
 await login(page,rejected,'DUMMY003',employeePassword);
 await expect(page).toHaveURL(rejected+'/karyawan/slip');
 const pdf=await page.request.get(rejected+'/karyawan/slip/pdf?bulan=10&tahun=2026');
 expect(pdf.status()).toBe(200);
 expect(pdf.headers()['content-type']).toBe('application/pdf');
 await page.goto(allowed+'/admin');
 await expect(page).toHaveURL(allowed+'/admin');
 await page.getByRole('button',{name:'Buka navigasi',exact:true}).click();
 await page.getByRole('button',{name:'Keluar akun',exact:true}).click();
 await expect(page).toHaveURL(allowed+'/admin/login');
 await page.goto(rejected+'/karyawan/slip');
 await expect(page).toHaveURL(rejected+'/karyawan/slip');
 await page.getByRole('button',{name:'Buka navigasi',exact:true}).click();
 await page.getByRole('button',{name:'Keluar akun',exact:true}).click();
 await expect(page).toHaveURL(rejected+'/karyawan/login');
 expect((await page.request.post(base+'/login',{maxRedirects:0})).status()).toBe(405);
 console.log('PASS: dua login dan sesi terpisah; daftar IP benar, salah, dan tidak valid; rute lama dan sesi admin yang aktif tetap dibatasi.');
}
(async()=>{
 let server,rootServer,browser,created=false;
 const errors=[],externalRequests=[],extraServers=[];
 try{
  const state=JSON.parse(fixture('create'));created=true;console.log(fixture('unit'));
  const port=await freePort(),origin=`http://127.0.0.1:${port}`,base=origin+'/'+path.basename(root);
  const testEnv={...process.env,DB_DATABASE:database,ADMIN_ALLOWED_IPS:'',PAYSLIP_ADMIN_USERNAME:'',EMPLOYEE_PASSWORD_KEY:createHash('sha256').update('employee-portal-synthetic-test-key').digest('base64'),EMPLOYEE_INITIAL_PASSWORD:initial};
  const start=(port,documentRoot,overrides={})=>spawn(php,['-d','variables_order=EGPCS','-S',`127.0.0.1:${port}`,'-t',documentRoot,path.join(root,'scripts/router.php')],{cwd:root,env:{...testEnv,...overrides},stdio:'ignore',windowsHide:true});
  server=start(port,path.dirname(root));await ready(base);
  browser=await chromium.launch({channel:'chrome',headless:true});fs.mkdirSync(output,{recursive:true});
  const newPage=async(width=1440)=>{const context=await browser.newContext({viewport:{width,height:1000}});await context.route('**/*',route=>{
   const url=new URL(route.request().url());
   if(url.hostname==='127.0.0.1')return route.continue();
   externalRequests.push(url.href);return route.abort();
  });await context.addInitScript(()=>{window.employeePrintCalls=0;window.print=()=>{window.employeePrintCalls++;};});const page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));return page;};
  const pages=[];
  for(let i=1;i<=3;i++){
   const page=await newPage(i===1?360:1440);pages.push(page);await login(page,base,`DUMMY00${i}`,initial);await expect(page).toHaveURL(base+'/karyawan/slip');
   await expect(page.locator('#feedback-title')).toHaveText('Ubah Password Awal');
   if(i===1){
    await noOverflow(page);
    const primary=await page.getByRole('button',{name:'Ubah Sekarang',exact:true}).boundingBox();
    const cancel=await page.getByRole('button',{name:'Nanti',exact:true}).boundingBox();
    expect(primary.height).toBe(cancel.height);
    await page.screenshot({path:path.join(output,'reminder-360.png')});
    await page.setViewportSize({width:1440,height:1000});
   }
   await later(page);await page.goto(base+'/karyawan/slip');await page.waitForLoadState('load');expect(JSON.parse(await page.locator('#employee-portal-state').textContent()).remind).toBe(false);await expect(page.locator('#feedback-modal')).toBeHidden();
   await expect(page.locator('.page-heading,.employee-welcome,.employee-summary,.employee-slip-list,.employee-notice,.employee-slip-screen,.sidebar-note,.page-footer')).toHaveCount(0);
   await expect(page.getByRole('button',{name:'Tampilkan',exact:true})).toHaveCount(0);await expect(page.getByRole('link',{name:/Lihat Slip|Periode terbaru/})).toHaveCount(0);
   await expect(page.locator('script[src*="chart.umd"]')).toHaveCount(0);await expect(page.locator('#slip-month')).toHaveValue(String(state.current_month));await expect(page.locator('#slip-year')).toHaveValue(String(state.current_year));await expect(page.locator('#slip-month option[value=""],#slip-year option[value=""]')).toHaveCount(0);
   const currentSlip=state.slips.some(row=>row.nip===`DUMMY00${i}`&&Number(row.bulan)===state.current_month&&Number(row.tahun)===state.current_year);
   await expect(page.locator('[data-print]')).toHaveCount(currentSlip?1:0);expect(await page.evaluate(()=>window.employeePrintCalls)).toBe(0);
   if(currentSlip)await expect(page.locator('.employee-print-document')).toBeVisible();else await expect(page.locator('.employee-slip-placeholder')).toContainText('belum tersedia.');
   await page.goto(base+'/karyawan/slip?bulan=10&tahun=2026');await expect(page.locator('.salary-slip')).toHaveCount(1);await expect(page.locator('.employee-print-document')).toBeVisible();expect(await page.evaluate(()=>window.employeePrintCalls)).toBe(0);
   await page.getByRole('button',{name:'Cetak',exact:true}).click();expect(await page.evaluate(()=>window.employeePrintCalls)).toBe(1);
   if(i===1){await page.pdf({path:path.join(output,'employee-slip-a4.pdf'),preferCSSPageSize:true,printBackground:true});await downloadPdf(page,'employee-slip-download.pdf');await page.evaluate(()=>dispatchEvent(new Event('afterprint')));await expect(page.locator('.employee-print-document')).toBeVisible();}
   await page.goto(base+'/karyawan/ubah-password');await expect(page.locator('.employee-notice,.sidebar-note')).toHaveCount(0);await expect(page.getByLabel('Kata sandi baru',{exact:true})).toHaveAttribute('minlength','8');
   if(i===1){
    const token=await csrf(page);const post=(password,confirmation=password)=>page.request.post(base+'/karyawan/ubah-password',{headers:{'X-Requested-With':'XMLHttpRequest'},form:{_csrf:token,current_password:initial,new_password:password,password_confirmation:confirmation}});
    expect((await post('Baru202')).status()).toBe(422);expect((await post(initial)).status()).toBe(422);expect((await post('Baru2026','Berbeda8')).status()).toBe(422);
    const input=page.getByLabel('Kata sandi baru',{exact:true});await input.fill('Baru202');expect(await input.evaluate(e=>e.validity.valid)).toBe(false);await input.fill('Baru2026');expect(await input.evaluate(e=>e.validity.valid)).toBe(true);
    const missing=await page.request.post(base+'/karyawan/ubah-password',{form:{current_password:initial,new_password:'Baru2026',password_confirmation:'Baru2026'}});expect(missing.status()).toBe(419);
   }
   await changePassword(page,initial,personal[i-1]);await expect(page).toHaveURL(base+'/karyawan/slip');await closeFeedback(page);expect(JSON.parse(await page.locator('#employee-portal-state').textContent()).remind).toBe(false);
  }
  console.log('PASS: initial login opens slip; dismissible per-session reminder; minimal page; inline preview; manual print; 7 rejected and 8 accepted; password encryption preserved.');
  const page=pages[0],first=state.slips.find(s=>s.nip==='DUMMY001'),other=state.slips.find(s=>s.nip==='DUMMY002');
  const old=await newPage();await login(old,base,'DUMMY001',personal[0]);await expect(old).toHaveURL(base+'/karyawan/slip');await old.waitForLoadState('load');await expect(old.locator('#feedback-modal')).toBeHidden();
  await page.goto(base+'/karyawan/ubah-password');await changePassword(page,personal[0],'Secret88');await expect(page).toHaveURL(base+'/karyawan/slip');await closeFeedback(page);
  await old.goto(base+'/karyawan/slip');await expect(old).toHaveURL(base+'/karyawan/login');await login(old,base,'DUMMY001','Secret88');await expect(old).toHaveURL(base+'/karyawan/slip');await old.waitForLoadState('load');await expect(old.locator('#feedback-modal')).toBeHidden();fixture('seed');
  const token=await csrf(page);
  for(const route of ['/laporan?view=1','/master/karyawan','/migrasi','/arsip','/profil','/transaksi','/akun-karyawan','/api/karyawan','/api/bagian'])expect((await page.request.get(base+route,{headers:{'X-Requested-With':'XMLHttpRequest'}})).status(),route).toBe(401);
  for(const route of ['/api/hitung','/transaksi','/akun-karyawan/password'])expect((await page.request.post(base+route,{headers:{'X-Requested-With':'XMLHttpRequest'},form:{_csrf:token}})).status(),route).toBe(401);
  expect((await page.request.get(base+'/karyawan/slip/detail?id='+other.id)).status()).toBe(404);
  await page.goto(base+'/karyawan/slip/detail?id='+first.id);await expect(page).toHaveURL(base+'/karyawan/slip?bulan=10&tahun=2026');expect(await page.evaluate(()=>window.employeePrintCalls)).toBe(0);await expect(page.locator('[data-slip-field=tbersih]')).toHaveText('Rp 3.000.000');
  await page.goto(base+'/karyawan/slip?bulan=1&tahun=2026&view=1');await expect(page.getByText('Slip gaji Januari 2026 belum tersedia.',{exact:true})).toBeVisible();await expect(page.locator('[data-print]')).toHaveCount(0);await expect(page.locator('.employee-slip-export')).toHaveCount(0);expect(await page.evaluate(()=>window.employeePrintCalls)).toBe(0);
  for(const bad of ['bulan=13&tahun=2026','bulan=&tahun=2026','bulan=10&tahun=abc']){const response=await page.goto(base+'/karyawan/slip?'+bad+'&view=1');expect(response.status()).toBe(422);await closeFeedback(page);await expect(page.locator('.employee-filters')).toBeVisible();expect(await page.evaluate(()=>window.employeePrintCalls)).toBe(0);}
  await page.goto(base+'/karyawan/slip?bulan=10&tahun=2026&nip=DUMMY002&view=1');expect(await page.evaluate(()=>window.employeePrintCalls)).toBe(0);await expect(page.locator('.salary-slip')).toHaveAttribute('data-slip-nip','DUMMY001');
  const fields=['gapok','t_jabatan','t_harian','t_konsumsi','ulembur','uinfal','uovertime','lain_lain','kelebihan','lain1','makan','cash_bon','pinjaman_lunak','absensi','tabungan','pinjaman_bsm','p_anak','plain','tpenghasilan','tpotongan','tbersih'];
  await expect(page.locator('[data-slip-field="arisan"]')).toHaveCount(0);
  for(const field of fields)await expect(page.locator(`[data-slip-field="${field}"]`)).toHaveText(['gapok','tpenghasilan','tbersih'].includes(field)?'Rp 3.000.000':'Rp 0');
  // The attachment endpoint always resolves the authenticated employee, never a browser NIP.
  const attachment=await page.request.get(base+'/karyawan/slip/pdf?bulan=10&tahun=2026&nip=DUMMY002');expect(attachment.status()).toBe(200);expect(attachment.headers()['content-type']).toBe('application/pdf');expect(attachment.headers()['cache-control']).toContain('no-store');expect(attachment.headers()['content-disposition']).toContain('attachment');
  expect((await page.request.get(base+'/karyawan/slip/pdf?bulan=11&tahun=2026&nip=DUMMY002')).status()).toBe(404);
  expect((await page.request.get(base+'/karyawan/slip/pdf?bulan=13&tahun=2026')).status()).toBe(422);
  // Both controls update the visible document immediately without a submit button.
  await choose(page,'slip-month','11');await expect(page.locator('.employee-slip-placeholder')).toContainText('November 2026 belum tersedia.');await expect(page.locator('[data-print]')).toHaveCount(0);
  await choose(page,'slip-month','10');await expect(page.locator('.employee-print-document')).toBeVisible();await expect(page.locator('[data-print]')).toBeEnabled();
  const extreme=JSON.parse(fixture('extremes'));fs.writeFileSync(path.join(output,'slip-expected.json'),JSON.stringify(extreme));await page.goto(base+'/karyawan/slip?bulan=1&tahun=2027&view=1');expect(await page.evaluate(()=>window.employeePrintCalls)).toBe(0);await expect(page.locator('.employee-print-document')).toBeVisible();
  await expect(page.locator('[data-slip-field="arisan"]')).toHaveText('Rp 1.000.000.000.000.001');
  await expect(page.getByText('Pot. BPJSTK',{exact:true})).toHaveCount(1);
  await page.pdf({path:path.join(output,'employee-slip-a4-long.pdf'),preferCSSPageSize:true,printBackground:true});await downloadPdf(page,'employee-slip-download-long.pdf');expect(await page.evaluate(()=>window.employeePrintCalls)).toBe(0);
  await choose(page,'slip-year','2026');await expect(page.locator('.employee-slip-placeholder')).toContainText('Januari 2026 belum tersedia.');await choose(page,'slip-year','2027');await expect(page.locator('.employee-print-document')).toContainText(extreme.name);
  // A future history entry must not replace the current calendar default.
  await page.goto(base+'/karyawan/slip');await expect(page.locator('#slip-year')).toHaveValue(String(state.current_year));await expect(page.locator('#slip-month')).toHaveValue(String(state.current_month));await expect(page.locator(`#slip-year option[value="${state.current_year}"]`)).toHaveCount(1);
  await verifySlipSharing(page,base);
  for(const width of [1440,430,390,360,320]){
   await page.setViewportSize({width,height:1000});await page.goto(base+'/karyawan/slip?bulan=10&tahun=2026');await noOverflow(page);await page.screenshot({path:path.join(output,`preview-${width}.png`),fullPage:true});
   const filterBottoms=await page.locator('.employee-filters > .field').evaluateAll(fields=>fields.map(field=>field.getBoundingClientRect().bottom));
   expect(Math.max(...filterBottoms)-Math.min(...filterBottoms)).toBeLessThan(2);
   if(width<761){
    await page.setViewportSize({width,height:480});
    await verifyModalOnPhone(page);
    await page.setViewportSize({width,height:1000});
    const details=page.locator('.salary-slip-details'),toggle=page.getByRole('button',{name:'Rincian gaji',exact:true});
    await expect(details).toBeHidden();
    await toggle.focus();await page.keyboard.press('Enter');
    await expect(details).toBeVisible();
    await noOverflow(page);
    await page.keyboard.press('Space');
    await expect(details).toBeHidden();
   }
   await page.getByRole('button',{name:'Cetak',exact:true}).click();expect(await page.evaluate(()=>window.employeePrintCalls)).toBe(1);
   if(width===360){await page.getByRole('button',{name:'Buka navigasi'}).click();await expect(page.locator('body')).toHaveClass(/sidebar-open/);await expect(page.locator('.sidebar').getByRole('link',{name:'Ubah Password',exact:true})).toBeVisible();await page.getByRole('button',{name:'Tutup navigasi',exact:true}).click({position:{x:350,y:50}});await expect(page.locator('body')).not.toHaveClass(/sidebar-open/);}
   await page.goto(base+'/karyawan/slip?bulan=1&tahun=2027');
   await page.getByRole('button',{name:'Rincian gaji',exact:true}).click();
   const totalLines=await page.locator('[data-slip-field=tbersih]').evaluate(amount=>{
    const range=document.createRange();
    range.selectNodeContents(amount);
    return range.getClientRects().length;
   });
   expect(totalLines).toBe(1);
   await noOverflow(page);await page.screenshot({path:path.join(output,`preview-long-${width}.png`),fullPage:true});
   for(const amount of await page.locator('[data-slip-field]').all())expect(await amount.evaluate(e=>e.scrollWidth<=e.clientWidth+1)).toBe(true);
   await page.goto(base+'/karyawan/slip?bulan=2&tahun=2026');
   await expect(page.locator('.employee-slip-placeholder')).toContainText('Februari 2026 belum tersedia.');
   await expect(page.locator('.employee-slip-export')).toHaveCount(0);
   if(width<761){
    await page.setViewportSize({width,height:480});
    expect(await page.evaluate(()=>document.scrollingElement.scrollHeight<=innerHeight)).toBe(true);
    await page.setViewportSize({width,height:1000});
   }
   await noOverflow(page);await page.screenshot({path:path.join(output,`empty-${width}.png`),fullPage:true});
   await page.goto(base+'/karyawan/ubah-password');await noOverflow(page);for(const id of ['employee-current_password','employee-new_password','employee-password_confirmation'])await verifyPasswordToggle(page,id);await page.screenshot({path:path.join(output,`password-${width}.png`),fullPage:true});
  }
  console.log('PASS: period selection, ownership, conditional PDF sharing, portrait fixtures, mobile modal scroll lock, and keyboard password toggles.');
  const admin=await newPage();await login(admin,base,'qa_employee_admin',adminPassword,'admin');await expect(admin).toHaveURL(base+'/admin');
  await page.setViewportSize({width:1440,height:1000});
  await page.goto(base+'/karyawan/slip?bulan=10&tahun=2026');
  await admin.goto(base+'/laporan?type=slip_karyawan&bulan=10&tahun=2026&nip=DUMMY001&view=1');
  const slipMarkup=page=>page.locator('.salary-slip').evaluate(element=>{
   const copy=element.cloneNode(true);
   copy.querySelector('time').textContent='';
   copy.querySelector('.salary-slip-toggle').remove();
   return copy.outerHTML;
  });
  expect(await slipMarkup(page)).toBe(await slipMarkup(admin));
  await admin.pdf({path:path.join(output,'admin-reference-slip.pdf'),preferCSSPageSize:true,printBackground:true});
  await admin.goto(base+'/profil');
  for(const id of ['profile-current','profile-new','profile-confirm'])await verifyPasswordToggle(admin,id);
  await admin.goto(base+'/akun-karyawan');
  await expect(admin.getByRole('heading',{name:'Buat akun karyawan'})).toHaveCount(0);await expect(admin.locator('#account-employee,#reveal-admin-password,#reveal-password-form')).toHaveCount(0);
  const actor=state.accounts.find(a=>a.username==='DUMMY001'),row=admin.locator(`[data-account-id="${actor.id}"]`),modal=admin.locator('#employee-password-modal');
  const closePassword=async()=>{await modal.locator('.modal-footer').getByRole('button',{name:'Tutup',exact:true}).click();await expect(modal).toBeHidden();await expect(admin.locator('.modal-backdrop')).toHaveCount(0);await expect(admin.locator('#reveal-password-value')).toBeEmpty();};
  for(const width of [1440,390,360]){
   await admin.setViewportSize({width,height:1000});await admin.evaluate(()=>scrollTo(0,0));await noOverflow(admin);if(width<760)expect((await admin.locator('.employee-account-heading').boundingBox()).height).toBeLessThan(300);await admin.screenshot({path:path.join(output,`accounts-${width}.png`),fullPage:true});
   await row.getByRole('button',{name:'Lihat Password',exact:true}).click();await expect(admin.locator('#reveal-password-value')).toHaveText('Secret88');await expect(modal.locator('.modal-footer button')).toBeFocused();await noOverflow(admin);await admin.screenshot({path:path.join(output,`password-direct-${width}.png`)});await closePassword();
  }
  const adminToken=await csrf(admin),postReveal=(id=actor.id,csrfValue=adminToken)=>admin.request.post(base+'/akun-karyawan/password',{headers:{'X-Requested-With':'XMLHttpRequest'},form:{_csrf:csrfValue,id}});
  expect((await postReveal(actor.id,'bad')).status()).toBe(419);expect((await postReveal(1)).status()).toBe(404);expect((await admin.request.get(base+'/akun-karyawan/password')).status()).toBe(404);
  for(let i=0;i<6;i++)expect((await postReveal()).status()).toBe(200);
  fixture('corrupt');expect((await postReveal()).status()).toBe(503);fixture('restore');const revealed=await postReveal();expect(revealed.headers()['cache-control']).toContain('no-store');expect((await revealed.json()).password).toBe('Secret88');
  await require('./employee-onboarding')({admin,base,newPage,fixture,output,start,extraServers,freePort,ready,login,later,changePassword,closeFeedback,noOverflow,csrf});
  const lockFixture=(nip,mode)=>spawn(php,['tests/employee-portal-fixtures.php',database,'deletion_lock',nip,mode],{cwd:root,windowsHide:true});
  await require('./employee-deletion')({admin,base,newPage,fixture,lockFixture,login,later,closeFeedback,csrf,initial});
  const createdAccount=await admin.request.post(base+'/akun-karyawan',{headers:{'X-Requested-With':'XMLHttpRequest'},form:{_csrf:adminToken,action:'create',employee_id:state.new_employee_id}});expect(createdAccount.ok()).toBe(true);
  const leading=await newPage();await login(leading,base,'00042',initial);await expect(leading).toHaveURL(base+'/karyawan/slip');await later(leading);await expect(leading.locator('.employee-slip-placeholder')).toContainText('belum tersedia.');await expect(leading.locator('[data-print]')).toHaveCount(0);
  const leadToken=await csrf(leading);await leading.request.post(base+'/karyawan/logout',{headers:{'X-Requested-With':'XMLHttpRequest'},form:{_csrf:leadToken}});await login(leading,base,'00042',initial);await expect(leading.locator('#feedback-title')).toHaveText('Ubah Password Awal');await leading.getByRole('button',{name:'Ubah Sekarang',exact:true}).click();await expect(leading).toHaveURL(base+'/karyawan/ubah-password');await changePassword(leading,initial,'Nol00042');await expect(leading).toHaveURL(base+'/karyawan/slip');await closeFeedback(leading);await expect(leading.locator('#feedback-modal')).toBeHidden();
  const setActive=value=>admin.request.post(base+'/akun-karyawan',{headers:{'X-Requested-With':'XMLHttpRequest'},form:{_csrf:adminToken,action:'set_active',id:actor.id,is_active:value}});
  expect((await setActive('0')).ok()).toBe(true);await page.goto(base+'/karyawan/slip');await expect(page).toHaveURL(base+'/karyawan/login');expect((await setActive('1')).ok()).toBe(true);await login(page,base,'DUMMY001','Secret88');await expect(page).toHaveURL(base+'/karyawan/slip');
  await admin.goto(base+'/akun-karyawan');await closeFeedback(admin);await admin.getByLabel('Cari nama atau nomor induk').fill('00042');await admin.getByRole('button',{name:'Cari akun',exact:true}).click();await expect(admin.locator('.employee-account-row')).toHaveCount(1);await expect(admin.locator('.employee-account-row')).toContainText('00042');
  fixture('invalidate_admin');expect((await postReveal()).status()).toBe(401);
  const unauth=await newPage();expect((await unauth.request.get(base+'/karyawan/slip/pdf?bulan=10&tahun=2026',{headers:{'X-Requested-With':'XMLHttpRequest'}})).status()).toBe(401);expect((await unauth.request.post(base+'/akun-karyawan/password',{headers:{'X-Requested-With':'XMLHttpRequest'},form:{_csrf:adminToken,id:actor.id}})).status()).toBe(401);
  const rootPort=await freePort(),rootOrigin=`http://127.0.0.1:${rootPort}`;rootServer=start(rootPort,root);await ready(rootOrigin);const rootPage=await newPage();await login(rootPage,rootOrigin,'DUMMY003',personal[2]);await expect(rootPage).toHaveURL(rootOrigin+'/karyawan/slip');await rootPage.goto(rootOrigin+'/karyawan/slip?bulan=10&tahun=2026&view=1');expect(await rootPage.evaluate(()=>window.employeePrintCalls)).toBe(0);await expect(rootPage.locator('.employee-print-document')).toBeVisible();await rootPage.getByRole('button',{name:'Cetak',exact:true}).click();expect(await rootPage.evaluate(()=>window.employeePrintCalls)).toBe(1);
  await verifyLoginGates({start,extraServers,newPage,base,employeePassword:personal[2]});
  const signed=JSON.parse(fixture('officers'));
  await page.goto(base+'/karyawan/slip?bulan=5&tahun=2027');
  await expect(page.locator('.salary-slip-accounting')).toContainText(signed.name);
  await downloadPdf(page,'employee-slip-download-signed.pdf');
  await login(admin,base,'qa_employee_admin',adminPassword,'admin');
  await expect(admin).toHaveURL(base+'/admin');
  await admin.goto(base+'/laporan?type=slip_karyawan&bulan=5&tahun=2027&nip=DUMMY001&view=1');
  expect(await slipMarkup(page)).toBe(await slipMarkup(admin));
  const fallbackPort=await freePort(),fallbackBase='http://127.0.0.1:'+fallbackPort;
  extraServers.push(start(fallbackPort,root,{PAYSLIP_ADMIN_USERNAME:'qa_payslip_admin'}));
  await ready(fallbackBase);
  const fallbackPage=await newPage();
  await login(fallbackPage,fallbackBase,'DUMMY001','Secret88');
  await expect(fallbackPage).toHaveURL(fallbackBase+'/karyawan/slip');
  await fallbackPage.goto(fallbackBase+'/karyawan/slip?bulan=10&tahun=2026');
  await expect(fallbackPage.locator('.salary-slip-accounting')).toContainText(signed.fallback);
  fixture('batch-slip');
  await page.goto(base+'/karyawan/slip?bulan=6&tahun=2027');
  await expect(page.locator('[data-slip-field=tbersih]')).toHaveText(['Rp 100.000','Rp 200.000']);
  await downloadPdf(page,'employee-slip-download-batch.pdf');
  const after=JSON.parse(fixture('status'));expect(after.reveal_audit).toBe(11);expect(externalRequests).toEqual([]);expect(errors).toEqual([]);
  console.log('PASS: direct password reveal without reauthentication; CSRF/role/session checks; audit; encrypted-data failure; account activation; leading zeroes; reminder after relogin; root/subfolder print; no JS errors.');
  const temporary=JSON.parse(fixture('temporary_onboarding'));
  const employee=await newPage();
  await login(employee,base,'QATEMP',initial);
  await expect(employee).toHaveURL(base+'/karyawan/slip');
  await expect(employee.locator('#feedback-title')).toHaveText('Ubah Password Awal');
  await later(employee);
  await employee.goto(base+'/karyawan/slip/detail?id='+temporary.slip_id);
  await expect(employee).toHaveURL(base+'/karyawan/slip?bulan=11&tahun=2026');
  await expect(employee.locator('.salary-slip')).toHaveCount(1);
  await expect(employee.locator('#feedback-modal')).toBeHidden();
  const pdfRoute=base+'/karyawan/slip/pdf?bulan=11&tahun=2026';
  const attachmentWithInitialPassword=await employee.request.get(pdfRoute);
  expect(attachmentWithInitialPassword.status()).toBe(200);
  expect(attachmentWithInitialPassword.headers()['content-type']).toBe('application/pdf');

  const reLogin=await newPage();
  await login(reLogin,base,'QATEMP',initial);
  await expect(reLogin.locator('#feedback-title')).toHaveText('Ubah Password Awal');
  await reLogin.getByRole('button',{name:'Ubah Sekarang',exact:true}).click();
  await expect(reLogin).toHaveURL(base+'/karyawan/ubah-password');
  await changePassword(reLogin,initial,'Qa!Temporary-Replaced');
  await expect(reLogin).toHaveURL(base+'/karyawan/slip');
  await closeFeedback(reLogin);
  await expect(reLogin.locator('#feedback-modal')).toBeHidden();
  expect(JSON.parse(fixture('status')).accounts.find(account=>account.id===temporary.account_id).must_change_password).toBe(0);
  expect(errors).toEqual([]);
  console.log('PASS: accounts carrying the former flag can defer the reminder and open their slip and PDF.');
 }finally{if(browser)await browser.close();for(const child of [server,rootServer,...extraServers]){if(child&&child.exitCode===null){const stopped=new Promise(r=>child.once('exit',r));child.kill();await stopped;}}if(created)fixture('cleanup');}
})().catch(error=>{console.error(error);process.exitCode=1;});
