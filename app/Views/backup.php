<?php
$kinds = ['scheduled'=>'Terjadwal', 'catchup'=>'Susulan', 'manual'=>'Manual', 'safety'=>'Pengaman'];
$states = ['queued'=>'Menunggu', 'dumping'=>'Mencadangkan', 'verifying'=>'Memverifikasi',
    'verified'=>'Terverifikasi', 'failed'=>'Gagal', 'expiring'=>'Kedaluwarsa', 'expired'=>'Kedaluwarsa'];
?>
<div class="page-heading"><div><h1>Backup &amp; Restore<span class="heading-dot">.</span></h1></div>
    <?php if ($settings): ?>
        <form method="post" action="<?=e(url('backup'))?>">
            <?=csrf_field()?>
            <input type="hidden" name="action" value="backup">
            <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(16)))?>">
            <button class="btn btn-primary" type="submit">Buat Backup Sekarang</button>
        </form>
    <?php endif; ?>
</div>

<?php if (!$settings): ?>
    <section class="surface panel-body">
        <h2 class="h5">Layanan backup belum dipasang</h2>
        <p class="mb-0">Jalankan pemasang backup di PC server Penggajian untuk mengaktifkannya.</p>
    </section>
<?php else: ?>
    <div class="backup-sections">
        <section class="surface" aria-labelledby="backup-settings-title">
            <div class="panel-header"><h2 id="backup-settings-title">Pengaturan Backup Harian</h2></div>
            <div class="panel-body pt-0">
                <?php if (!$settings['heartbeat'] || time() - $settings['heartbeat'] > 300): ?>
                    <p class="muted-small">Task harian belum terdeteksi. Backup manual tetap tersedia.</p>
                <?php else: ?>
                    <p class="muted-small"><?=$nextSchedule->getTimestamp() < time() ? 'Backup terjadwal menunggu worker.' : 'Jadwal berikutnya ' . e($nextSchedule->format('d/m/Y H:i')) . ' WIB'?></p>
                <?php endif; ?>
                <form class="backup-settings-form" method="post" action="<?=e(url('backup'))?>">
                    <?=csrf_field()?>
                    <input type="hidden" name="action" value="settings">
                    <input type="hidden" name="version" value="<?=e($settings['version'])?>">
                    <div><label class="form-label" for="backup-time">Jam backup (WIB)</label>
                        <input class="form-control" id="backup-time" type="time" required name="daily_time" value="<?=e($settings['daily_time'])?>"></div>
                    <div><label class="form-label" for="backup-retention">Masa simpan (hari)</label>
                        <input class="form-control" id="backup-retention" type="number" min="1" max="365" required name="retention_days" value="<?=e($settings['retention_days'])?>"></div>
                    <button class="btn btn-outline-secondary" type="submit">Simpan Pengaturan</button>
                </form>
            </div>
        </section>
        <section class="surface" aria-labelledby="backup-history-title" data-backup-history <?=$backupActive ? 'data-backup-active' : ''?>>
            <div class="panel-header">
                <h2 id="backup-history-title">Riwayat Backup</h2>
                <?php if ($backupActive): ?><a class="btn btn-light" href="<?=e(url('backup'))?>">Perbarui Riwayat</a><?php endif; ?>
            </div>
            <?php if (!$jobs): ?><p class="panel-body pt-0 mb-0">Belum ada cadangan. Buat backup manual dari halaman ini.</p>
            <?php else: ?>
                <div class="table-responsive"><table class="table app-table">
                    <thead><tr><th scope="col">Waktu (WIB)</th><th scope="col">Jenis</th><th scope="col">Status</th><th scope="col"><span class="visually-hidden">Unduhan</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($jobs as $backup): ?>
                        <tr>
                            <td><?=e(date('d/m/Y H:i', (int)$backup['created']))?></td>
                            <td><?=e($kinds[$backup['kind']])?></td>
                            <td><span class="<?=$backup['state'] === 'verified' ? 'badge-verified' : ''?>"><?=e($states[$backup['state']])?></span>
                                <?php if ($backup['message']): ?><small class="cell-subtitle"><?=e($backup['message'])?></small><?php endif; ?></td>
                            <td class="text-end"><?php if ($backup['state'] === 'verified'): ?>
                                <a class="btn btn-light" href="<?=e(url('backup/unduh',['id'=>$backup['id']]))?>">Unduh SQL</a>
                            <?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endif; ?>
        </section>
        <section class="surface" aria-labelledby="backup-restore-title">
            <div class="panel-header"><h2 id="backup-restore-title">Pulihkan Database</h2></div>
            <div class="panel-body pt-0">
                <?php if ($restoreActive): ?>
                    <a class="btn btn-outline-secondary" href="<?=e(url('backup/progres'))?>">Lihat Progres Pemulihan</a>
                <?php else: ?>
                    <p>Pilih file SQL dari cadangan terverifikasi di atas. Periksa file sebelum mengganti data.</p>
                    <form method="post" enctype="multipart/form-data" action="<?=e(url('backup'))?>">
                        <?=csrf_field()?>
                        <input type="hidden" name="action" value="inspect">
                        <label class="form-label" for="restore-file">File cadangan SQL (maks. 100 MiB)</label>
                        <input id="restore-file" class="form-control backup-file mb-3" type="file" name="sql" accept=".sql" required>
                        <button class="btn btn-outline-secondary" type="submit">Periksa File</button>
                    </form>
                <?php endif; ?>
            </div>
        </section>
    </div>
    <?php if ($backupActive): ?><script src="<?=e(url('public/assets/backup-history.js'))?>" defer></script><?php endif; ?>
<?php endif; ?>
