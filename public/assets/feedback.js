'use strict';
document.addEventListener('DOMContentLoaded', function () {
 const openDialogs=new Set();
 let scrollPosition=null;
 document.addEventListener('show.bs.modal',event=>{
  if(event.defaultPrevented)return;
  const element=event.target;
  if(element.parentElement!==document.body)document.body.append(element);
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
   const field=first?document.querySelector('[name="'+CSS.escape(first.field)+'"]'):null;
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
 document.querySelectorAll('form[method=post],form[method=POST]').forEach(form=>{
  if(form.getAttribute('id')==='payroll-form'||form.hasAttribute('data-custom-submit'))return;
  form.addEventListener('submit',async event=>{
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
 });
 let invalidTimer,invalidIssues=[];
 document.addEventListener('invalid',event=>{
  event.preventDefault();const input=event.target;
  const label=(input.labels?.[0]?.textContent||input.name||'Isian').replace(/\*/g,'').trim();
  invalidIssues.push({code:'client_validation',severity:'error',field:input.name,message:input.validity.valueMissing?label+' wajib diisi.':input.validationMessage||label+' belum valid.'});
  clearTimeout(invalidTimer);invalidTimer=setTimeout(()=>{const issues=invalidIssues;invalidIssues=[];showFeedback({severity:'error',title:'Periksa isian formulir',message:'Lengkapi atau perbaiki isian sebelum melanjutkan.',issues});},0);
 },true);
 const form=document.getElementById('payroll-form');
 if(form){
  const tokenInput=form.querySelector('[name=confirmation_token]');
  const acceptedInput=form.querySelector('[name=warnings_accepted]');
  const status=document.getElementById('calculation-status');
  const inline=document.getElementById('calculation-message');
  const saveButton=form.querySelector('[type=submit]');
  const effective=form.querySelector('[name=hefektif]');
  const resultFields=[...form.querySelectorAll('[data-payroll-result]')];
  const totals=[...form.querySelectorAll('[data-total]')];
  const storedTotals=totals.map(output=>output.textContent);
  const rateSummary=form.querySelector('[data-rate-summary]');
  const rateRows=[...form.querySelectorAll('[data-rate-table]')];
  const storedRates=rateRows.map(row=>({hidden:row.hidden,amount:row.querySelector('span').textContent}));
  const storedRateSummary=rateSummary.textContent;
  let timer,abortController,revision=0,busy=false;

  const restoreResults=()=>{
   for(const field of resultFields)field.value=field.defaultValue;
   totals.forEach((output,index)=>{output.textContent=storedTotals[index];});
   rateRows.forEach((row,index)=>{row.hidden=storedRates[index].hidden;row.querySelector('span').textContent=storedRates[index].amount;});
   rateSummary.textContent=storedRateSummary;
  };
  const showInline=message=>{
   inline.hidden=!message;
   inline.textContent=message;
  };
  const apply=data=>{
   for(const field of resultFields){
    const value=data.values[field.dataset.payrollResult];
    field.value=value===null||String(value)==='0'?'':groupInteger(String(value));
   }
   for(const output of totals)output.textContent=rupiah(data.values[output.dataset.total]);
   const sources=data.snapshot?.sources;
   const hasRates=Boolean(sources&&Object.keys(sources).length);
   rateSummary.textContent=hasRates
    ? (data.unchanged?'Tarif saat transaksi disimpan':'Tarif Master untuk perhitungan ini')
    : storedRateSummary;
   for(const row of rateRows){
    const value=sources?.[row.dataset.rateTable]?.[row.dataset.rateField];
    row.hidden=!hasRates;
    row.querySelector('span').textContent=value==null?'Belum diatur':rupiah(value);
   }
   tokenInput.value=data.confirmation_token||'';
   acceptedInput.value=data.acknowledged?'1':'0';
   status.textContent=data.unchanged?'Menampilkan nominal tersimpan.':'Hasil dari Master, siap diperiksa.';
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
    showInline(error.error||error.message||'Perhitungan belum berhasil.');
    status.textContent='Periksa isian untuk memperbarui hasil.';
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
   if(!event.target.matches('[data-payroll-quantity],[name=bulan],[name=tahun],[name=nip],[name=bagian]'))return;
   clearTimeout(timer);
   revision++;
   abortController?.abort();
   tokenInput.value='';
   acceptedInput.value='0';
   showInline('');
   if(payrollEmployeeSelection&&!payrollEmployeeSelection.isValid()){
    restoreResults();
    status.textContent='Pilih karyawan untuk melihat hasil.';
    return;
   }
   if(!/[1-9]/.test(effective.value)||form.querySelector('[data-payroll-quantity]:invalid,#form-year:invalid')){
    restoreResults();
    status.textContent='Isi kehadiran yang valid untuk melihat hasil terbaru.';
    return;
   }
   status.textContent='Sedang menghitung…';
   timer=setTimeout(calculate,450);
  });
  form.addEventListener('submit',async event=>{
   event.preventDefault();
   if(busy)return;
   busy=true;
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
     if(response.ok&&data.saved){location.assign(data.redirect);return;}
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
   finally{busy=false;saveButton.disabled=false;form.inert=false;}
  });
 }
 const events=document.getElementById('feedback-events');
 if(events){try{for(const event of JSON.parse(events.textContent))showFeedback(event).then(accepted=>{if(accepted&&event.confirmation&&form){form.querySelector('[name=warnings_accepted]').value='1';form.requestSubmit();}});}catch{}}
});
