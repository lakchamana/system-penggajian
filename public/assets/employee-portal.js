'use strict';
document.addEventListener('DOMContentLoaded',async()=>{
 const element=document.getElementById('employee-portal-state');
 if(!element)return;
 const state=JSON.parse(element.textContent);
 if(state.remind&&window.payrollFeedback){
  const change=await window.payrollFeedback.show({severity:'warning',title:'Ubah Password Awal',message:'Anda masih menggunakan password awal. Segera ubah password akun Anda.',confirmation:true,primaryLabel:'Ubah Sekarang',cancelLabel:'Nanti'});
  if(change){location.assign(state.passwordUrl);return;}
 }
});

(() => {
 const button = document.querySelector('[data-slip-share]');
 const download = document.querySelector('[data-slip-download]');
 const status = document.querySelector('[data-slip-share-status]');
 if (!button || !download || !status || !window.isSecureContext || typeof File !== 'function'
     || typeof navigator.share !== 'function' || typeof navigator.canShare !== 'function') return;

 const type = 'application/pdf';
 if (!navigator.canShare({files: [new File(['%PDF-'], download.download, {type})]})) return;

 let request;
 let file;

 // Prepare the file before the tap so the native share call retains user activation.
 const prepare = async () => {
  const controller = new AbortController();
  request = controller;
  try {
   const response = await fetch(download.href, {
    credentials: 'same-origin',
    cache: 'no-store',
    redirect: 'error',
    headers: {Accept: type},
    signal: controller.signal,
   });
   if (!response.ok || response.headers.get('content-type')?.split(';')[0] !== type) return;
   const pdf = await response.blob();
   if (request !== controller || !pdf.size) return;
   const prepared = new File([pdf], download.download, {type});
   if (navigator.canShare({files: [prepared]})) {
    file = prepared;
    button.hidden = false;
   }
  } catch {
   // Download and print remain available when preparing the share fails.
  } finally {
   if (request === controller) request = undefined;
  }
 };

 button.addEventListener('click', async () => {
  if (!file || button.disabled) return;
  button.disabled = true;
  status.textContent = '';
  try {
   await navigator.share({files: [file]});
  } catch (error) {
   if (error.name !== 'AbortError' && file) status.textContent = 'Menu berbagi belum bisa dibuka. Coba lagi.';
  } finally {
   button.disabled = false;
  }
 });

 window.addEventListener('pagehide', () => {
  request?.abort();
  request = undefined;
  file = undefined;
  button.hidden = true;
  status.textContent = '';
 });
 window.addEventListener('pageshow', event => {
  if (event.persisted) prepare();
 });
 prepare();
})();
