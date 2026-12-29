'use strict';

async function updateBackupHistory() {
    const history = document.querySelector('[data-backup-history]');
    if (!history?.hasAttribute('data-backup-active')) return;

    try {
        const response = await fetch(window.location.href, { cache: 'no-store' });
        if (response.ok && !response.redirected && !history.contains(document.activeElement)) {
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const latest = page.querySelector('[data-backup-history]');
            if (latest && latest.innerHTML !== history.innerHTML) history.replaceWith(latest);
        }
    } catch {
        // The manual refresh remains available during a network interruption.
    }
    window.setTimeout(updateBackupHistory, 4000);
}

window.setTimeout(updateBackupHistory, 4000);
