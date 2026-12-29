'use strict';
document.addEventListener('DOMContentLoaded', function () {
 const payrollDialog=document.getElementById('payroll-dialog');
 const openDialogs=new Set();
 let scrollPosition=null;
 document.addEventListener('show.bs.modal',event=>{
  if(event.defaultPrevented)return;
  const element=event.target;
  const parent=element.id==='feedback-modal'&&payrollDialog?.open?payrollDialog:document.body;
  if(element.parentElement!==parent)parent.append(element);
  if(parent===payrollDialog)return;
  openDialogs.add(element);
  if(scrollPosition||!matchMedia('(max-width: 767px), (pointer: coarse)').matches)return;
  scrollPosition={x:window.scrollX,y:window.scrollY};
  document.body.style.setProperty('--modal-scroll-top',-scrollPosition.y+'px');
  document.body.classList.add('modal-viewport-locked');
 });
 document.addEventListener('hidden.bs.modal',event=>{
  openDialogs.delete(event.target);
  if(openDialogs.size||!scrollPosition)return;
  document.body.classList.remove('modal-viewport-locked');
  document.body.style.removeProperty('--modal-scroll-top');
  window.scrollTo({left:scrollPosition.x,top:scrollPosition.y,behavior:'instant'});
  scrollPosition=null;
 },true);
 const dialog=document.getElementById('feedback-modal');
 if(!dialog||!window.bootstrap?.Modal)return;
 const modal=bootstrap.Modal.getOrCreateInstance(dialog,{backdrop:'static'});
 const title=dialog.querySelector('#feedback-title'),message=dialog.querySelector('.feedback-message'),list=dialog.querySelector('[data-feedback-issues]');
 const accept=dialog.querySelector('#feedback-accept'),cancel=dialog.querySelector('#feedback-cancel');
 const queue=[];let active=false;
 dialog.addEventListener('keydown',event=>{
  if(event.key==='Escape'&&payrollDialog?.open)event.preventDefault();
  if(event.key!=='Tab'||!dialog.classList.contains('show'))return;
  const controls=Array.from(dialog.querySelectorAll('button,a[href],input,select,textarea,[tabindex]')).filter(control=>!control.disabled&&!control.closest('[hidden]')&&control.tabIndex>=0&&control.getClientRects().length>0);
  if(!controls.length){event.preventDefault();dialog.focus();return;}
  const first=controls[0],last=controls[controls.length-1],focused=document.activeElement;
  if(event.shiftKey&&(focused===first||!dialog.contains(focused))){event.preventDefault();last.focus();}
  else if(!event.shiftKey&&(focused===last||focused===dialog||!dialog.contains(focused))){event.preventDefault();first.focus();}
 });
 const showFeedback=event=>new Promise(resolve=>{queue.push({event,resolve});runQueue();});
 const runQueue=()=>{
  if(active||!queue.length)return;
  active=true;const item=queue.shift(),event=item.event;const previous=document.activeElement;
  let accepted=false;
  dialog.dataset.severity=event.severity||'info';dialog.setAttribute('role',event.severity==='error'?'alertdialog':'dialog');
  title.textContent=event.title||'Pemberitahuan';message.textContent=event.message||'Periksa rincian berikut.';
  list.replaceChildren();
  const shownMessages=new Set([message.textContent.trim()]);
  for(const issue of event.issues||[]){
   const text=typeof issue.message==='string'?issue.message.trim():'';
   if(!text||shownMessages.has(text))continue;
   shownMessages.add(text);
   const li=document.createElement('li');li.textContent=text;list.append(li);
  }
  list.hidden=!list.children.length;cancel.hidden=!event.confirmation;cancel.textContent=event.cancelLabel||'Kembali Periksa';
  accept.textContent=event.primaryLabel||(event.confirmation?'Lanjutkan Simpan':event.severity==='error'?'Perbaiki data':'Mengerti');
  accept.onclick=()=>{accepted=true;modal.hide();};
  dialog.addEventListener('shown.bs.modal',()=>{(event.confirmation?cancel:accept).focus({preventScroll:true});},{once:true});
  dialog.addEventListener('hidden.bs.modal',()=>{
   accept.onclick=null;active=false;
   const first=event.severity==='error'?(event.issues||[]).find(issue=>issue.field):null;
   const field=first?(document.getElementById('payroll-form')??document).querySelector('[name="'+CSS.escape(first.field)+'"]'):null;
   const target=field?.hidden?document.getElementById(field.id+'-toggle'):field;
   if(dialog.contains(document.activeElement)||document.activeElement===document.body){
    if(target&&!target.disabled)target.focus();else if(previous?.isConnected)previous.focus({preventScroll:true});
   }
   item.resolve(accepted);runQueue();
  },{once:true});
  document.querySelectorAll('[data-bs-toggle="dropdown"].show').forEach(toggle=>bootstrap.Dropdown.getInstance(toggle)?.hide());
  modal.show();
 };
 window.payrollFeedback={show:showFeedback};
 const fail=async(error,fallback)=>{
  const status=error.status;
  return showFeedback({severity:'error',title:status===401||status===419?'Sesi perlu diperbarui':status===503?'Gagal menyimpan':'Data belum dapat diproses',message:error.error||(error instanceof TypeError?fallback:error.message)||fallback,issues:error.issues||[],primaryLabel:status===503?'Tutup':undefined});
 };
 const readResponse=async response=>{
  try{return await response.json();}catch{throw {status:response.status,error:'Belum bisa membaca hasil dari server. Periksa data sebelum mencoba lagi.'};}
 };
 const headers={'Accept':'application/json','X-Requested-With':'XMLHttpRequest'};
 const submitting=new WeakSet();
 document.addEventListener('submit',async event=>{
   const form=event.target;
   if(event.defaultPrevented||form.method!=='post'||form.id==='payroll-form'||form.hasAttribute('data-custom-submit'))return;
   event.preventDefault();if(submitting.has(form))return;submitting.add(form);
   try{
    if(form.dataset.confirm&&!await showFeedback({severity:'warning',title:form.dataset.confirmTitle||'Konfirmasi penghapusan',message:form.dataset.confirm,confirmation:true,primaryLabel:form.dataset.confirmLabel||'Ya, hapus',cancelLabel:'Batal'}))return;
    const body=new FormData(form);form.inert=true;
    const response=await fetch(form.getAttribute('action')||location.href,{method:'POST',body,headers});const data=await readResponse(response);
    if(!response.ok||data.error)throw {...data,status:response.status};
    if(data.redirect){location.assign(data.redirect);return;}
    await showFeedback({severity:'success',title:'Berhasil',message:data.message||'Perubahan berhasil disimpan.'});
   }catch(error){
    form.inert=false;
    event.submitter?.focus({preventScroll:true});
    await fail(error,'Belum bisa memastikan data tersimpan. Periksa daftar sebelum mencoba lagi.');
   }
   finally{form.inert=false;submitting.delete(form);}
 });
 let invalidTimer,invalidIssues=[];
 document.addEventListener('invalid',event=>{
  event.preventDefault();const input=event.target;
  const label=(input.labels?.[0]?.textContent||input.name||'Isian').replace(/\*/g,'').trim();
  invalidIssues.push({code:'client_validation',severity:'error',field:input.name,message:input.validity.valueMissing?label+' wajib diisi.':input.validationMessage||label+' belum valid.'});
  clearTimeout(invalidTimer);invalidTimer=setTimeout(()=>{const issues=invalidIssues;invalidIssues=[];showFeedback({severity:'error',title:'Periksa isian formulir',message:'Lengkapi atau perbaiki isian sebelum melanjutkan.',issues});},0);
 },true);
 function initializePayrollForm(form,employeeSelection,onSaved){
  const tokenInput=form.querySelector('[name=confirmation_token]');
  const acceptedInput=form.querySelector('[name=warnings_accepted]');
  const status=form.querySelector('#calculation-status');
  const inline=form.querySelector('#calculation-message');
  const saveButton=form.querySelector('[type=submit]');
  const effective=form.querySelector('[name=hefektif]');
  const resultFields=[...form.querySelectorAll('[data-payroll-result]')];
  const totals=[...form.querySelectorAll('[data-total],[data-payroll-subtotal]')];
  const storedTotals=totals.map(output=>output.textContent);
  const ratio=form.querySelector('.payroll-ratio');
  const storedRatio={max:ratio.max,value:ratio.value};
  const rateSummary=form.querySelector('[data-rate-summary]');
  const rateRows=[...form.querySelectorAll('[data-rate-table]')];
  const storedRates=rateRows.map(row=>({hidden:row.hidden,amount:row.querySelector('span').textContent}));
  const storedRateSummary=rateSummary.textContent;
  let timer,abortController,revision=0,busy=false;

  const restoreResults=()=>{
   for(const field of resultFields)field.value=field.defaultValue;
   totals.forEach((output,index)=>{output.textContent=storedTotals[index];});
   ratio.max=storedRatio.max;
   ratio.value=storedRatio.value;
   rateRows.forEach((row,index)=>{row.hidden=storedRates[index].hidden;row.querySelector('span').textContent=storedRates[index].amount;});
   rateSummary.textContent=storedRateSummary;
  };
  const rateMasterLinks=new Map([
   ['t_konsumsi',['master/tunj_konsumsi#tarif-per-bagian','Buka Data Konsumsi']],
   ['uinfal',['master/tunj_infal','Buka Master Infal']],
   ['uovertime',['master/tunj_overtime','Buka Master Overtime']],
  ]);
  const showInline=(message,issues=[])=>{
   inline.hidden=!message;
   inline.textContent=message;
   const missing=issues.find(issue=>issue.code==='missing_required_rate'&&rateMasterLinks.has(issue.field));
   if(missing){
    const [path,label]=rateMasterLinks.get(missing.field);
    const link=document.createElement('a');
    link.href=appUrl(path);
    link.target='_blank';
    link.rel='noopener';
    link.className='alert-link';
    link.textContent=label;
    inline.append(' ',link);
   }
  };
  const apply=data=>{
   for(const field of resultFields){
    const value=data.values[field.dataset.payrollResult];
    field.value=value===null||String(value)==='0'?'':groupInteger(String(value));
   }
   for(const output of totals)output.textContent=rupiah(data.values[output.dataset.total??output.dataset.payrollSubtotal]);
   const gross=Number(data.values.tpenghasilan);
   ratio.max=gross>0?gross:1;
   ratio.value=gross>0?Number(data.values.tbersih):1;
   const sources=data.snapshot?.sources;
   const hasRates=Boolean(sources&&Object.keys(sources).length);
   rateSummary.textContent=hasRates
    ? (data.unchanged||data.snapshot?.mode==='manual_adjustment'?'Tarif saat transaksi disimpan':'Tarif Master untuk perhitungan ini')
    : storedRateSummary;
   for(const row of rateRows){
    const value=sources?.[row.dataset.rateTable]?.[row.dataset.rateField];
    row.hidden=!hasRates||(row.hasAttribute('data-rate-optional')&&!sources?.[row.dataset.rateTable]);
    row.querySelector('span').textContent=value==null?'Belum diatur':rupiah(value);
   }
   tokenInput.value=data.confirmation_token||'';
   acceptedInput.value=data.acknowledged?'1':'0';
   status.textContent=data.unchanged?'Data tersimpan':'Hasil perhitungan';
   showInline((data.issues||[]).map(issue=>issue.message).join(' '));
  };
  const calculate=async (explicit=false)=>{
   clearTimeout(timer);
   abortController?.abort();
   const controller=new AbortController();
   abortController=controller;
   const current=++revision;
   status.textContent='Sedang menghitung…';
   try{
    const body=new FormData(form);
    const response=await fetch(appUrl('api/hitung'),{method:'POST',body,headers,signal:controller.signal});
    const data=await readResponse(response);
    if(current!==revision)return null;
    if(!response.ok)throw {...data,status:response.status};
    apply(data);
    return data;
   }catch(error){
    if(current!==revision||error.name==='AbortError')return null;
    restoreResults();
    showInline(error.error||error.message||'Perhitungan belum berhasil.',error.issues||[]);
    status.textContent='Periksa isian';
    if(explicit)await fail(error,'Perhitungan belum berhasil.');
    return null;
   }
  };
  const warning=data=>({
   severity:'warning',title:'Periksa sebelum menyimpan',
   message:'Bruto '+rupiah(data.values.tpenghasilan)+', potongan '+rupiah(data.values.tpotongan)+', bersih '+rupiah(data.values.tbersih)+'.',
   issues:data.issues||[],confirmation:true,
  });
  form.addEventListener('input',event=>{
   if(!event.target.matches('[data-payroll-quantity],[data-payroll-manual],[name=bulan],[name=tahun],[name=nip],[name=bagian]'))return;
   clearTimeout(timer);
   revision++;
   abortController?.abort();
   tokenInput.value='';
   acceptedInput.value='0';
   showInline('');
   if(employeeSelection&&!employeeSelection.isValid()){
    restoreResults();
    status.textContent='Pilih karyawan';
    return;
   }
   if(form.querySelector('[data-payroll-manual]:invalid')){
    restoreResults();
    status.textContent='Periksa nominal manual';
    return;
   }
   if(!/[1-9]/.test(effective.value)||form.querySelector('[data-payroll-quantity]:invalid,#form-year:invalid')){
    restoreResults();
    status.textContent='Periksa kehadiran';
    return;
   }
   status.textContent='Sedang menghitung…';
   timer=setTimeout(calculate,450);
  });
  form.addEventListener('submit',async event=>{
   event.preventDefault();
   if(busy)return;
   busy=true;
   form.setAttribute('data-payroll-saving','');
   saveButton.disabled=true;
   try{
    let calculation=await calculate(true);
    if(!calculation)return;
    if(calculation.issues?.length&&!calculation.acknowledged){
     if(!await showFeedback(warning(calculation)))return;
     acceptedInput.value='1';
    }
    while(true){
     const body=new FormData(form);
     form.inert=true;
     let response,data;
     try{
      response=await fetch(form.getAttribute('action')||location.href,{method:'POST',body,headers});
      data=await readResponse(response);
     }finally{form.inert=false;}
     if(response.ok&&data.saved){
      if(onSaved)await onSaved();
      else location.assign(data.redirect);
      return;
     }
     if(data.requires_confirmation){
      calculation=data.calculation||data;
      apply(calculation);
      if(!await showFeedback(warning(calculation)))return;
      acceptedInput.value='1';
      continue;
     }
     throw {...data,status:response.status};
    }
   }catch(error){await fail(error,'Penghasilan belum berhasil disimpan. Periksa daftar transaksi sebelum mencoba lagi.');}
   finally{busy=false;saveButton.disabled=false;form.inert=false;form.removeAttribute('data-payroll-saving');}
  });
  return ()=>{clearTimeout(timer);revision++;abortController?.abort();};
 }
 const form=document.getElementById('payroll-form');
 if(form)initializePayrollForm(form,payrollEmployeeSelection);

 if(payrollDialog&&typeof payrollDialog.showModal==='function'){
  const content=payrollDialog.querySelector('[data-payroll-dialog-content]');
  const loadingTemplate=payrollDialog.querySelector('[data-payroll-loading]');
  let launcher,loading,disposeForm,disposeDropdowns,refreshing=false;
  const loadFragment=async(url,kind,signal)=>{
   const address=new URL(url,location.href);
   address.searchParams.set('fragment',kind);
   const response=await fetch(address,{headers:{...headers,Accept:'text/html'},signal});
   if(!response.ok||response.redirected){
    const error=response.headers.get('content-type')?.includes('application/json')?await readResponse(response):{};
    throw {...error,status:response.status};
   }
   const fragment=document.createElement('template');
   fragment.innerHTML=await response.text();
   return fragment.content;
  };
  const saved=async()=>{
   refreshing=true;
   payrollDialog.close();
   let message='Penghasilan berhasil disimpan.';
   try{
    const updates=await loadFragment(payrollDialog.dataset.payrollResultsUrl,'list');
    const regions=['payroll-list-summary','payroll-list-table'];
    if(regions.some(id=>!updates.getElementById(id)))throw new Error('Daftar transaksi belum tersedia.');
    for(const id of regions)document.getElementById(id).replaceWith(updates.getElementById(id));
   }catch{
    message+=' Daftar belum dapat diperbarui. Muat ulang halaman untuk melihat transaksi terbaru.';
   }
   await showFeedback({severity:'success',title:'Berhasil disimpan',message});
   refreshing=false;
  };
  document.addEventListener('click',async event=>{
   const link=event.target.closest('a[data-payroll-new]');
   if(!link||event.defaultPrevented||event.button!==0||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
   event.preventDefault();
   if(launcher||refreshing||active)return;
   launcher=link;
   loading=new AbortController();
   const {signal}=loading;
   content.replaceChildren(loadingTemplate.content.cloneNode(true));
   payrollDialog.showModal();
   try{
    const fragment=await loadFragment(link.href,'form',signal);
    if(signal.aborted||!payrollDialog.open)return;
    const mountedForm=fragment.getElementById('payroll-form');
    if(!mountedForm)throw new Error('Formulir transaksi belum tersedia.');
    content.replaceChildren(fragment);
    initializeNumericControls(content);
    const employeeSelection=initializePayrollEmployee(content);
    disposeDropdowns=initializeDropdowns(content,employeeSelection);
    disposeForm=initializePayrollForm(mountedForm,employeeSelection,saved);
    payrollDialog.setAttribute('aria-labelledby','payroll-form-title');
    mountedForm.querySelector('h1').focus({preventScroll:true});
   }catch(error){
    if(signal.aborted||!payrollDialog.open)return;
    payrollDialog.close();
    await fail(error,'Formulir belum dapat dimuat. Coba buka kembali Transaksi Baru.');
   }
  });
  payrollDialog.addEventListener('click',event=>{
   if(event.target.closest('[data-payroll-close]')&&!content.querySelector('[data-payroll-saving]'))payrollDialog.close();
  });
  payrollDialog.addEventListener('cancel',event=>{
   if(active||content.querySelector('[data-payroll-saving]'))event.preventDefault();
  });
  payrollDialog.addEventListener('close',()=>{
   loading?.abort();
   disposeForm?.();disposeDropdowns?.();
   disposeForm=disposeDropdowns=null;
   content.replaceChildren();
   payrollDialog.removeAttribute('aria-labelledby');
   launcher?.focus({preventScroll:true});
   launcher=null;
  });
 }
 const events=document.getElementById('feedback-events');
 if(events){try{for(const event of JSON.parse(events.textContent))showFeedback(event).then(accepted=>{if(accepted&&event.confirmation&&form){form.querySelector('[name=warnings_accepted]').value='1';form.requestSubmit();}});}catch{}}
});
