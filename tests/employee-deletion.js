'use strict';
const {once}=require('node:events');
const {setTimeout:delay}=require('node:timers/promises');
const {expect}=require('@playwright/test');

module.exports=async function verifyEmployeeDeletion({admin,base,newPage,fixture,lockFixture,login,later,closeFeedback,csrf,initial}){
 const master=base+'/master/karyawan';
 const headers={'X-Requested-With':'XMLHttpRequest'};
 const token=await csrf(admin);
 const post=(route,form,page=admin)=>page.request.post(base+route,{headers,form:{_csrf:token,...form}});
 const state=nip=>JSON.parse(fixture('deletion_state',nip));
 const setup=(nip,mode)=>fixture('deletion_setup',nip,mode);
 const create=async nip=>{
  const response=await post('/master/karyawan',{nip,nama:'QA '+nip,kd_bagian:'DMY',gapok:'3250000',t_jabatan:'0',t_harian:'0',t_lembur:'0'});
  expect(response.ok(),await response.text()).toBe(true);
  await admin.goto(master);
  await closeFeedback(admin);
  return state(nip);
 };
 const remove=id=>post('/master/karyawan',{id,action:'delete'});
 const feedback=admin.locator('#feedback-modal');
 const result=async(response,message)=>{
  expect(response.ok(),await response.text()).toBe(true);
  const {redirect}=await response.json();
  await admin.goto(new URL(redirect,base).href);
  await expect(admin.locator('.alert[role="status"]').filter({hasText:message})).toBeVisible();
  await closeFeedback(admin);
 };
 const employeeSession=async nip=>{
  const page=await newPage();
  await login(page,base,nip,initial);
  await expect(page).toHaveURL(base+'/karyawan/slip');
  await later(page);
  return page;
 };
 const verifyFailedAudit=async nip=>{
  const before=state(nip);
  fixture('fail_delete_audit');
  try{
   const response=await remove(before.employee.id);
   expect(response.ok()).toBe(false);
   expect((await response.json()).error).toMatch(/belum berhasil dihapus/);
   expect(state(nip)).toEqual(before);
  }finally{fixture('restore_delete_audit');}
 };
 const protectedReason='Data karyawan dipertahankan karena memiliki transaksi atau komponen gaji.';

 await create('QADEL1');
 const activePage=await employeeSession('QADEL1');
 setup('QADEL1','token');
 const active=state('QADEL1');
 expect((await post('/master/karyawan',{id:active.employee.id,action:'delete'},activePage)).status()).toBe(401);
 expect((await post('/master/karyawan',{id:active.employee.id,action:'delete',_csrf:'salah'})).status()).toBe(419);
 await verifyFailedAudit('QADEL1');
 await admin.goto(master);
 const deleteButton=admin.getByRole('button',{name:'Hapus QADEL1',exact:true});
 await deleteButton.click();
 await expect(feedback.locator('#feedback-title')).toHaveText('Hapus karyawan');
 await expect(feedback.locator('.feedback-message')).toContainText('QA QADEL1 (NIP QADEL1)');
 await feedback.getByRole('button',{name:'Batal',exact:true}).click();
 await expect(feedback).toBeHidden();
 expect(state('QADEL1')).toEqual(active);
 await deleteButton.click();
 await feedback.getByRole('button',{name:'Lanjutkan',exact:true}).click();
 await expect(admin.locator('.alert[role="status"]')).toContainText('Data karyawan dan akun berhasil dihapus.');
 await expect(feedback).toBeHidden();
 const deleted=state('QADEL1');
 expect(deleted.employee).toBe(false);
 expect(deleted.account).toBe(false);
 expect(deleted.tokens).toBe(active.tokens-1);
 const accountAudit=deleted.audit.find(row=>row.action==='delete_employee_account'&&row.record_key===String(active.account.id));
 expect(JSON.parse(accountAudit.before_data)).toEqual({employee_id:Number(active.employee.id),is_active:1});
 const employeeAudit=deleted.audit.find(row=>row.action==='delete'&&row.entity==='karyawan'&&row.record_key===String(active.employee.id));
 expect(JSON.parse(employeeAudit.before_data).nip).toBe('QADEL1');
 await activePage.goto(base+'/karyawan/slip');
 await expect(activePage).toHaveURL(base+'/karyawan/login');

 const reused=await create('QADEL1');
 expect(reused.employee.id).not.toBe(active.employee.id);
 await result(await post('/akun-karyawan',{id:reused.account.id,action:'set_active',is_active:'0'}),'Akun dinonaktifkan.');
 expect(Number(state('QADEL1').account.is_active)).toBe(0);
 await result(await remove(reused.employee.id),'Data karyawan dan akun berhasil dihapus.');
 expect(state('QADEL1').account).toBe(false);
 expect(state('QADEL1').employee).toBe(false);

 setup('QADEL2','legacy');
 await result(await remove(state('QADEL2').employee.id),'Data karyawan berhasil dihapus.');
 expect(state('QADEL2').employee).toBe(false);

 await create('QADEL3');
 setup('QADEL3','payroll');
 setup('QADEL3','token');
 const protectedPage=await employeeSession('QADEL3');
 const protectedBefore=state('QADEL3');
 await verifyFailedAudit('QADEL3');
 await result(await remove(protectedBefore.employee.id),protectedReason+' Akses akun telah dinonaktifkan.');
 const protectedAfter=state('QADEL3');
 expect(protectedAfter.employee).toEqual(protectedBefore.employee);
 expect(protectedAfter.payroll).toEqual(protectedBefore.payroll);
 expect(Number(protectedAfter.account.is_active)).toBe(0);
 expect(Number(protectedAfter.account.session_version)).toBe(Number(protectedBefore.account.session_version)+1);
 expect(protectedAfter.tokens).toBe(protectedBefore.tokens-1);
 await protectedPage.goto(base+'/karyawan/slip');
 await expect(protectedPage).toHaveURL(base+'/karyawan/login');
 await result(await remove(protectedAfter.employee.id),protectedReason+' Akun sudah nonaktif.');
 expect(state('QADEL3')).toEqual(protectedAfter);
 const retained=await admin.request.get(base+'/api/karyawan?q=QADEL3');
 expect(retained.ok()).toBe(true);
 expect((await retained.json()).employees).toEqual([expect.objectContaining({nip:'QADEL3'})]);

 const componentOnly=await create('QADEL4');
 setup('QADEL4','component');
 const componentBefore=state('QADEL4').components;
 await result(await remove(componentOnly.employee.id),protectedReason+' Akses akun telah dinonaktifkan.');
 expect(state('QADEL4').components).toEqual(componentBefore);
 expect(Number(state('QADEL4').account.is_active)).toBe(0);
 setup('QADEL5','legacy');
 setup('QADEL5','component');
 const withoutAccount=state('QADEL5');
 await result(await remove(withoutAccount.employee.id),protectedReason+' Karyawan ini belum memiliki akun.');
 expect(state('QADEL5')).toEqual(withoutAccount);

 const race=async(nip,mode,operation)=>{
  const worker=lockFixture(nip,mode);
  const finished=once(worker,'exit');
  let errors='';
  worker.stderr.on('data',data=>{errors+=String(data);});
  try{
   const ready=await Promise.race([once(worker.stdout,'data').then(([chunk])=>String(chunk).trim()),finished.then(()=>errors)]);
   expect(ready).toBe('ready');
   let pending=true;
   const response=operation().finally(()=>{pending=false;});
   await delay(250);
   const didWait=pending;
   worker.stdin.end('commit\n');
   const [code]=await finished;
   expect(code,errors).toBe(0);
   expect(didWait).toBe(true);
   return await response;
  }finally{
   if(worker.exitCode===null){worker.stdin.end();await finished;}
  }
 };
 const incoming=await create('QADEL6');
 const racedDelete=await race('QADEL6','component',()=>remove(incoming.employee.id));
 expect(state('QADEL6').components).toHaveLength(1);
 await result(racedDelete,protectedReason+' Akses akun telah dinonaktifkan.');
 expect(Number(state('QADEL6').account.is_active)).toBe(0);
 await create('QADEL7');
 const lostPayroll=await race('QADEL7','delete',()=>post('/transaksi/form',{
  id:'0',nip:'QADEL7',bagian:'DMY',bulan:'9',tahun:'2026',hefektif:'20',hmasuk:'20',
 }));
 expect(lostPayroll.status()).toBe(422);
 expect((await lostPayroll.json()).issues[0].code).toBe('employee_not_found');
 expect(state('QADEL7').payroll).toHaveLength(0);
 await create('QADEL8');
 const lostComponent=await race('QADEL8','delete',()=>post('/master/p_anak',{nip:'QADEL8',jumlah:'1'}));
 expect(lostComponent.status()).toBe(422);
 expect((await lostComponent.json()).error).toBe('Karyawan tidak ditemukan.');
 expect(state('QADEL8').components).toHaveLength(0);
 console.log('PASS: employee deletion confirmation, session and token revocation, history/component retention, rollback and concurrent writes.');
};
