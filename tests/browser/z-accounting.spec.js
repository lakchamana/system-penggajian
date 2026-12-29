const {test,expect}=require('@playwright/test');

// app.spec.js creates this isolated QA account and employee first. Never reset a
// database here or create a fallback account against an unexpected server.
const QA_NIP='000000000000001';
const QA_DEPARTMENT='TQA01';
const income=['gapok','t_jabatan','t_harian','t_konsumsi','ulembur','uinfal','uovertime','lain_lain','kelebihan','lain1'];
const deductions=['makan','cash_bon','pinjaman_lunak','absensi','tabungan','arisan','pinjaman_bsm','p_anak','plain'];
const attendance=['hefektif','hmasuk','hijin','halpha','lembur','infal','overtime'];
const baseInput=overrides=>({...Object.fromEntries([...income,...deductions,...attendance].map(field=>[field,'0'])),id:'0',nip:QA_NIP,bagian:QA_DEPARTMENT,bulan:'4',tahun:'2033',calculation_mode:'manual',hefektif:'21',hmasuk:'21',gapok:'100000',...overrides});
const modal=page=>page.locator('#feedback-modal');
const csrf=page=>page.locator('meta[name="csrf-token"]').getAttribute('content');

async function dismissFeedback(page){
 if(await modal(page).isVisible()){
  await modal(page).getByRole('button',{name:'Mengerti',exact:true}).click();
  await expect(modal(page)).toBeHidden();
 }
}
async function calculate(page,overrides={}){
 return page.request.post('/api/hitung',{form:{...baseInput(overrides),_csrf:await csrf(page)}});
}
async function masterForm(page,month='4',gross=2420000){
 await page.goto(`/transaksi/form?bulan=${month}&tahun=2033&bagian=${QA_DEPARTMENT}`);
 await page.locator('#employee-nip').fill(QA_NIP);
 await page.locator('#employee-nip').press('Tab');
 await page.locator('#payroll-hefektif').fill('21');
 await page.locator('#payroll-hmasuk').fill('21');
 const display='Rp '+gross.toLocaleString('id-ID');
 await expect(page.locator('[data-total="tpenghasilan"]')).toHaveText(display);
 await expect(page.locator('[data-payroll-subtotal="tpenghasilan"]')).toHaveText(display);
 await expect(page.locator('[data-payroll-subtotal="tpotongan"]')).toHaveText(await page.locator('[data-total="tpotongan"]').innerText());
 expect(await page.locator('.payroll-ratio').evaluate(meter=>meter.max)).toBe(gross);
}
async function transactionCount(page,month='4'){
 const response=await page.request.get(`/transaksi?bulan=${month}&tahun=2033&bagian=${QA_DEPARTMENT}&q=${QA_NIP}`);
 expect(response.status()).toBe(200);
 const html=await response.text();
 const match=html.match(/class="stat-value"[^>]*>\s*(\d+)\s*<\/strong>/);
 expect(match,'Transaction list exposes its filtered count').not.toBeNull();
 return Number(match[1]);
}
async function removeTestPayroll(page,month='4'){
 await page.goto(`/transaksi?bulan=${month}&tahun=2033&bagian=${QA_DEPARTMENT}&q=${QA_NIP}`);
 const button=page.getByRole('button',{name:`Hapus transaksi ${QA_NIP}`,exact:true});
 if(await button.count()){
  await button.click();await expect(modal(page)).toBeVisible();
  await modal(page).getByRole('button',{name:'Ya, hapus',exact:true}).click();
  await expect(modal(page)).toBeVisible();await expect(modal(page).locator('.feedback-message')).toContainText('dihapus');
  await dismissFeedback(page);
 }
 expect(await transactionCount(page,month)).toBe(0);
}

test.describe.serial('Accounting validation, confirmation and feedback',()=>{
 test.beforeEach(async({page,baseURL})=>{
  expect(new URL(baseURL).hostname).toBe('127.0.0.1');
  expect(new URL(baseURL).origin).toBe(new URL(process.env.PAYROLL_TEST_URL||'http://127.0.0.1:8018').origin);
  await page.goto('/admin/login');
  await page.getByLabel('ID pengguna',{exact:true}).fill('qa_penggajian');
  await page.getByLabel('Kata sandi',{exact:true}).fill('Qa!Payroll-2026-Local');
  await page.getByRole('button',{name:'Masuk ke ruang kerja',exact:true}).click();
  await expect(page.getByRole('heading',{name:'Dashboard Penggajian.'})).toBeVisible();
  await expect(modal(page)).toBeHidden();
  const fixture=await page.request.get('/api/karyawan?q='+QA_NIP);
  expect(fixture.status()).toBe(200);
  expect((await fixture.json()).employees.some(employee=>employee.nip===QA_NIP&&employee.kd_bagian===QA_DEPARTMENT),'Use only the reserved QA employee').toBe(true);
 });

 test('API accepts the manual deduction and ignores client rates and totals',async({page})=>{
  const response=await calculate(page,{calculation_mode:'manual',load_defaults:'0',gapok:'-1000',t_jabatan:'not-a-number',plain:'50',arisan:'500',lain1:'900',tpenghasilan:'tampered',tpotongan:'999999',tbersih:'999999'});
  expect(response.status()).toBe(200);const result=await response.json();
  expect(result.values).toMatchObject({gapok:'2000000',t_konsumsi:'0',lain1:'0',plain:'50',arisan:'0',tpenghasilan:'2420000',tpotongan:'50',tbersih:'2419950'});
  expect(result.calculation_version).toBe('accounting_v4');
  expect(result.issues).toEqual([]);
  expect(result.confirmation_token).toMatch(/^[a-f0-9]{48}$/);
  const blanks=await calculate(page,{hijin:'',halpha:'',lembur:'',infal:'',overtime:''});
  expect(blanks.status()).toBe(200);
  expect((await blanks.json()).values).toMatchObject({hijin:'0',halpha:'0',lembur:'0',infal:'0',overtime:'0'});
  const cases=[
   [{hefektif:''},'effective_days_required','hefektif'],
   [{lembur:'-1'},'negative_attendance','lembur'],
   [{hefektif:'29',hmasuk:'29',bulan:'2',tahun:'2025'},'effective_days_exceed_calendar','hefektif'],
   [{hmasuk:'22'},'attendance_exceeds_effective','hmasuk'],
   [{bulan:'2.5'},'invalid_period','bulan'],
   [{infal:'1'},'missing_required_rate','uinfal'],
   [{plain:'-1'},'negative_amount','plain'],
   [{plain:'1234567890123456789'},'invalid_number','plain'],
   [{lain_lain:'-1'},'negative_amount','lain_lain'],
   [{lain_lain:'1234567890123456789'},'invalid_number','lain_lain'],
  ];
  for(const [input,code,field] of cases){
   const rejected=await calculate(page,input);expect(rejected.status()).toBe(422);
   expect((await rejected.json()).issues).toEqual(expect.arrayContaining([expect.objectContaining({code,field,severity:'error'})]));
  }
 });

 test('warning acknowledgement is required and becomes invalid after input changes',async({page})=>{
  expect(await transactionCount(page,'3')).toBe(0);
  const input=baseInput({bulan:'3',hmasuk:'20'});const preview=await calculate(page,input);expect(preview.status()).toBe(200);
  const token=(await preview.json()).confirmation_token;expect(token).toMatch(/^[a-f0-9]{48}$/);
  for(const payload of [input,{...input,hmasuk:'19',confirmation_token:token,warnings_accepted:'1'}]){
   const rejected=await page.request.post('/transaksi/form',{form:{...payload,_csrf:await csrf(page)},maxRedirects:0});
   expect(rejected.status()).toBe(422);
   expect(await rejected.text()).toContain('Lanjutkan Simpan');
   expect(await transactionCount(page,'3')).toBe(0);
  }
 });

 test('warning cancellation retains input and success follows a real commit; delete needs confirmation',async({page})=>{
  await removeTestPayroll(page);await masterForm(page);
  await page.locator('#payroll-hmasuk').fill('20');
  let writes=0;page.on('request',request=>{if(new URL(request.url()).pathname==='/transaksi/form'&&request.method()==='POST')writes++;});
  await page.getByRole('button',{name:'Simpan penghasilan',exact:true}).click();
  await expect(modal(page)).toBeVisible();await expect(modal(page)).toContainText('belum diklasifikasikan');
  expect(writes).toBe(0);expect(await transactionCount(page)).toBe(0);
  await modal(page).getByRole('button',{name:'Kembali Periksa',exact:true}).click();
  await expect(modal(page)).toBeHidden();await expect(page.locator('#payroll-hmasuk')).toHaveValue('20');
  expect(writes).toBe(0);
  await page.getByRole('button',{name:'Simpan penghasilan',exact:true}).click();
  await expect(modal(page)).toBeVisible();
  await modal(page).getByRole('button',{name:'Lanjutkan Simpan',exact:true}).click();
  await expect(page).toHaveURL(/\/transaksi\/form\?id=\d+$/);
  await expect(modal(page)).toBeVisible();await expect(modal(page).locator('.feedback-message')).toContainText('disimpan');
  expect(writes).toBe(1);expect(await transactionCount(page)).toBe(1);
  await dismissFeedback(page);
  await removeTestPayroll(page);
 });

 test('mobile error modal and keyboard navigation preserve attendance values',async({page})=>{
  await page.setViewportSize({width:390,height:844});await masterForm(page,'5');
  await page.locator('#payroll-hmasuk').fill('22');
  await page.getByRole('button',{name:'Simpan penghasilan',exact:true}).click();
  await expect(modal(page)).toBeVisible();
  await expect(modal(page)).toHaveAttribute('aria-modal','true');
  await expect(modal(page)).toContainText('hari efektif');
  await expect(modal(page).getByRole('button',{name:'Perbaiki data',exact:true})).toBeFocused();
  const bounds=await modal(page).locator('.modal-dialog').boundingBox();
  expect(bounds.x).toBeGreaterThanOrEqual(0);expect(bounds.x+bounds.width).toBeLessThanOrEqual(390);
  await page.keyboard.press('Tab');
  await expect(modal(page).locator(':focus')).toHaveCount(1);
  await page.keyboard.press('Escape');await expect(modal(page)).toBeHidden();
  await expect(page.locator('#payroll-hmasuk')).toHaveValue('22');
  expect(await transactionCount(page,'5')).toBe(0);
 });

 test('a failed calculation never submits payroll automatically or clears entered data',async({page})=>{
  await masterForm(page,'6');let writes=0;
  page.on('request',request=>{if(new URL(request.url()).pathname==='/transaksi/form'&&request.method()==='POST')writes++;});
  await page.route('**/api/hitung',route=>route.fulfill({status:500,contentType:'application/json',body:JSON.stringify({error:'Layanan perhitungan sementara tidak tersedia.'})}));
  await page.locator('#payroll-hmasuk').fill('20');
  await page.getByRole('button',{name:'Simpan penghasilan',exact:true}).click();
  await expect(modal(page)).toBeVisible();await expect(modal(page).locator('.feedback-message')).toContainText('tidak tersedia');
  await modal(page).getByRole('button',{name:'Perbaiki data',exact:true}).click();
  await expect(modal(page)).toBeHidden();await expect(page.locator('#payroll-hmasuk')).toHaveValue('20');
  expect(writes).toBe(0);expect(await transactionCount(page,'6')).toBe(0);
 });

 test('savings and the manual deduction flow from the form to persisted payroll and reports',async({page})=>{
  expect((await page.request.get('/master/p_bank')).status()).toBe(404);
  expect((await page.request.get('/master/p_lain')).status()).toBe(404);
  await page.goto('/master/tabungan?new=1');
  await page.locator('#master-nip-toggle').click();
  await page.locator(`#master-nip-options [data-select-value="${QA_NIP}"]`).click();
  await page.locator('#master-jumlah').fill('12000');
  await page.getByRole('button',{name:'Simpan data',exact:true}).click();
  await expect(modal(page)).toBeVisible();await dismissFeedback(page);
  try{
   await masterForm(page,'7');
   await expect(page.locator('#payroll-tabungan')).toHaveValue('12.000');
   await expect(page.locator('#payroll-arisan')).toHaveCount(0);
   await expect(page.getByLabel('Pot. BPJSTK',{exact:true})).toBeVisible();
   await page.getByLabel('Potongan lain-lain',{exact:true}).fill('5000');
   await expect(page.locator('[data-total="tpotongan"]')).toHaveText('Rp 17.000');
   await expect(page.locator('#payroll-plain')).toHaveValue('5.000');
   expect(await page.locator('#payroll-form').evaluate(form=>new FormData(form).get('plain'))).toBe('5000');
   await page.getByRole('button',{name:'Simpan penghasilan',exact:true}).click();
   await expect(page).toHaveURL(/\/transaksi\/form\?id=\d+/);
   await expect(page.locator('#payroll-plain')).toHaveValue('5.000');
   await expect(page.locator('#payroll-tabungan')).toHaveValue('12.000');
   await dismissFeedback(page);
   const transactionUrl = page.url();
   await page.goto('/master/tabungan?q='+QA_NIP);
   await page.getByRole('link',{name:'Ubah '+QA_NIP,exact:true}).click();
   await page.locator('#master-jumlah').fill('15000');
   await page.getByRole('button',{name:'Simpan data',exact:true}).click();
   await expect(modal(page)).toBeVisible();await dismissFeedback(page);
   expect((await (await calculate(page)).json()).values.tabungan).toBe('15000');
   await page.goto(transactionUrl);
   await expect(page.locator('#payroll-tabungan')).toHaveValue('12.000');
   await page.goto('/laporan?type=rekap_bagian&bulan=7&tahun=2033&view=1&rincian=1');
   await expect(page.locator('.detailed-screen thead [data-field="pinjaman_bsm"]')).toHaveText('Pot. BPJSTK');
   await expect(page.locator('.detailed-screen [data-field="arisan"]')).toHaveCount(0);
   await expect(page.locator('.detailed-screen tfoot [data-field="tpotongan"]')).toHaveText('Rp 17.000');
   await page.goto('/laporan?type=slip_karyawan&bulan=7&tahun=2033&nip='+QA_NIP+'&view=1');
   await page.getByRole('button',{name:/Lihat slip/}).click();
   const slip=page.getByRole('dialog',{name:'Pratinjau slip'});
   await expect(slip.locator('[data-slip-field="tpotongan"]')).toHaveText('Rp 17.000');
   await expect(slip.locator('[data-slip-field="arisan"]')).toHaveCount(0);
  }finally{
   await removeTestPayroll(page,'7');
   await page.goto('/master/tabungan?q='+QA_NIP);
   await page.getByRole('button',{name:'Hapus '+QA_NIP,exact:true}).click();
   await modal(page).getByRole('button',{name:'Ya, hapus',exact:true}).click();
   await expect(modal(page)).toBeVisible();await dismissFeedback(page);
  }
 });

 test('allowance master and manual income keep their positions and flow into payroll and slips',async({page})=>{
  await page.goto('/master/tunj_lain?new=1');
  await page.locator('#master-nip-toggle').click();
  await page.locator(`#master-nip-options [data-select-value="${QA_NIP}"]`).click();
  await page.locator('#master-jumlah').fill('45000');
  await page.getByRole('button',{name:'Simpan data',exact:true}).click();
  await expect(modal(page)).toBeVisible();await dismissFeedback(page);
  try {
   await masterForm(page,'8',2465000);
   const labels=page.locator('.payroll-income .payroll-field label').nth(5).locator('xpath=../following-sibling::div/label');
   for(const width of [1600,390]){
    await page.setViewportSize({width,height:844});
    await expect(labels).toHaveText(['T. Kelebihan Jam Mengajar / KJM','Tunjangan Overtime','Tunjangan Lain-lain','Penghasilan lain-lain']);
    expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy();
   }
   await expect(page.locator('#payroll-lain1')).toHaveValue('45.000');
   await page.getByLabel('Penghasilan lain-lain',{exact:true}).fill('5000');
   await page.getByLabel('Potongan lain-lain',{exact:true}).fill('1000');
   await expect(page.locator('[data-total="tbersih"]')).toHaveText('Rp 2.469.000');
   expect(await page.locator('#payroll-form').evaluate(form=>new FormData(form).get('lain_lain'))).toBe('5000');
   await page.getByRole('button',{name:'Simpan penghasilan',exact:true}).click();
   await expect(page).toHaveURL(/\/transaksi\/form\?id=\d+/);
   const transactionUrl=page.url();
   await dismissFeedback(page);
   await page.goto('/master/tunj_lain?q='+QA_NIP);
   await page.getByRole('link',{name:'Ubah '+QA_NIP,exact:true}).click();
   await page.locator('#master-jumlah').fill('50000');
   await page.getByRole('button',{name:'Simpan data',exact:true}).click();
   await expect(modal(page)).toBeVisible();await dismissFeedback(page);
   expect((await (await calculate(page)).json()).values.lain1).toBe('50000');
   await page.goto(transactionUrl);
   await expect(page.locator('#payroll-lain1')).toHaveValue('45.000');
   await expect(page.locator('#payroll-lain_lain')).toHaveValue('5.000');
   await page.goto('/laporan?type=slip_karyawan&bulan=8&tahun=2033&nip='+QA_NIP+'&view=1');
   await page.getByRole('button',{name:/Lihat slip/}).click();
   const slip=page.getByRole('dialog',{name:'Pratinjau slip'});
   await expect(slip.locator('[data-slip-field="lain1"]')).toHaveText('Rp 45.000');
   await expect(slip.locator('[data-slip-field="lain_lain"]')).toHaveText('Rp 5.000');
   await expect(slip.locator('[data-slip-field="tbersih"]')).toHaveText('Rp 2.469.000');
  }finally{
   await removeTestPayroll(page,'8');
   await page.goto('/master/tunj_lain?q='+QA_NIP);
   await page.getByRole('button',{name:'Hapus '+QA_NIP,exact:true}).click();
   await modal(page).getByRole('button',{name:'Ya, hapus',exact:true}).click();
   await expect(modal(page)).toBeVisible();await dismissFeedback(page);
  }
 });

 test('corrected attendance previews current rates and changes the record only after confirmation',async({page})=>{
  await page.goto(`/transaksi?bulan=10&tahun=2026&bagian=${QA_DEPARTMENT}&q=${QA_NIP}`);
  await page.getByRole('link',{name:`Ubah transaksi ${QA_NIP}`,exact:true}).click();
  await page.getByText('Dasar perhitungan & sumber tarif',{exact:true}).click();
  await expect(page.locator('#rate-sources')).toContainText('Tarif saat transaksi disimpan');
  await expect(page.locator('#rate-sources')).toContainText('Rp 20.000');
  let writes=0;page.on('request',request=>{if(new URL(request.url()).pathname==='/transaksi/form'&&request.method()==='POST')writes++;});
  for(const width of [1600,390]){
   await page.setViewportSize({width,height:844});
   await page.locator('#payroll-hmasuk').fill('20');
   await expect(page.locator('#payroll-gapok')).toHaveValue('2.000.000');
   await page.getByRole('button',{name:'Simpan penghasilan',exact:true}).click();
   await expect(modal(page)).toContainText('menghitung ulang transaksi');
   await modal(page).getByRole('button',{name:'Kembali Periksa',exact:true}).click();
   await expect(page.locator('#payroll-hmasuk')).toHaveValue('20');
   expect(writes).toBe(0);
   await page.reload();
   await expect(page.locator('#payroll-gapok')).toHaveValue('1.000.000');
   await expect(page.locator('#payroll-hmasuk')).toHaveValue('21');
  }
  await page.locator('#payroll-hmasuk').fill('20');
  await page.getByRole('button',{name:'Simpan penghasilan',exact:true}).click();
  await modal(page).getByRole('button',{name:'Lanjutkan Simpan',exact:true}).click();
  await expect(modal(page).locator('.feedback-message')).toContainText('disimpan');
  expect(writes).toBe(1);
  await dismissFeedback(page);
  await page.reload();
  await expect(page.locator('#payroll-gapok')).toHaveValue('2.000.000');
  await expect(page.locator('#payroll-hmasuk')).toHaveValue('20');
 });
});
