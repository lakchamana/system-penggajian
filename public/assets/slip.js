'use strict';

function enableSlipDetails(receipt, expanded = false) {
    const button = receipt.querySelector('.salary-slip-toggle');
    const label = button.querySelector('span');
    const setExpanded = visible => {
        button.setAttribute('aria-expanded', String(visible));
        label.textContent = visible ? 'Tutup rincian' : 'Rincian gaji';
    };
    setExpanded(expanded);
    button.hidden = false;
    button.addEventListener('click', () => setExpanded(button.getAttribute('aria-expanded') !== 'true'));
}

document.querySelectorAll('.employee-print-document .salary-slip').forEach(receipt => enableSlipDetails(receipt));

(function setupAdminSlips() {
    const list = document.querySelector('[data-slip-list]');
    const panel = document.getElementById('admin-slip-viewer');
    const printDocument = document.querySelector('[data-slip-print]');
    if (!list || !panel || !printDocument || !window.bootstrap?.Offcanvas) return;

    const panelBody = panel.querySelector('[data-slip-viewer-body]');
    const offcanvas = bootstrap.Offcanvas.getOrCreateInstance(panel);
    const printReceipts = new Map(Array.from(
        printDocument.querySelectorAll('[data-slip-id]'),
        slip => [slip.dataset.slipId, slip],
    ));
    let opener = null;

    for (const button of list.querySelectorAll('[data-slip-open]')) {
        const original = printReceipts.get(button.dataset.slipOpen);
        if (!original) continue;
        button.hidden = false;
        button.addEventListener('click', () => {
            const receipt = original.cloneNode(true);
            const details = receipt.querySelector('.salary-slip-details');
            details.id += '-preview';
            receipt.querySelector('.salary-slip-toggle').setAttribute('aria-controls', details.id);
            enableSlipDetails(receipt, true);
            panelBody.replaceChildren(receipt);
            panelBody.scrollTop = 0;
            opener = button;
            offcanvas.show(button);
        });
    }
    panel.addEventListener('hidden.bs.offcanvas', () => {
        panelBody.replaceChildren();
        opener?.focus({preventScroll: true});
        opener = null;
    });

    printDocument.classList.add('print-only');
    list.hidden = false;

    const pagination = list.querySelector('[data-slip-pagination]');
    if (!pagination) return;
    const rows = [...list.querySelectorAll('[data-slip-summary]')];
    const previous = pagination.querySelector('[data-slip-previous]');
    const next = pagination.querySelector('[data-slip-next]');
    const range = pagination.querySelector('[data-slip-range]');
    const pageSize = 10;
    let page = 0;

    const renderPage = () => {
        const start = page * pageSize;
        const end = Math.min(start + pageSize, rows.length);
        rows.forEach((row, index) => {row.hidden = index < start || index >= end;});
        previous.disabled = start === 0;
        next.disabled = end === rows.length;
        range.textContent = `Slip ${start + 1}–${end} dari ${rows.length}`;
    };
    previous.addEventListener('click', () => {
        page--;
        renderPage();
        if (previous.disabled) next.focus({preventScroll: true});
    });
    next.addEventListener('click', () => {
        page++;
        renderPage();
        if (next.disabled) previous.focus({preventScroll: true});
    });
    renderPage();
    pagination.hidden = false;
})();
