'use strict';

const progress = document.currentScript.dataset;

async function refreshBackupProgress() {
    try {
        const response = await fetch(progress.statusUrl, { cache: 'no-store' });
        if (response.ok) {
            const status = await response.json();
            if (status.state !== progress.state || status.updated !== Number(progress.updated)) {
                window.location.reload();
                return;
            }
        }
    } catch {
        // Retain the last visible status until the next check.
    }
    window.setTimeout(refreshBackupProgress, 2500);
}

window.setTimeout(refreshBackupProgress, 2500);
