<?php
$labels = ['validating'=>'Memeriksa file', 'ready'=>'File terverifikasi', 'queued'=>'Menunggu pemulihan',
    'safety'=>'Membuat backup pengaman', 'restoring'=>'Memulihkan database', 'auditing'=>'Memeriksa hasil',
    'completed'=>'Pemulihan selesai', 'failed'=>'Pemulihan dihentikan', 'rolling_back'=>'Mengembalikan backup pengaman',
    'rolled_back'=>'Backup pengaman dikembalikan', 'recovery_required'=>'Pemulihan pengaman tertunda',
    'expired'=>'Pemeriksaan kedaluwarsa', 'cancelled'=>'Pemulihan dibatalkan'];
$active = in_array($job['state'], ['validating','queued','safety','restoring','auditing','rolling_back'], true);
$login = in_array($job['state'], ['completed','rolled_back','recovery_required'], true);
?>
<!doctype html>
<html lang="id"><head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Pemulihan Database</title>
    <link rel="stylesheet" href="<?=e(url('public/assets/vendor/bootstrap.min.css'))?>">
    <link rel="stylesheet" href="<?=e(url('public/assets/app.css'))?>">
</head><body>
<main class="backup-progress surface">
    <h1>Pemulihan Database</h1>
    <p class="h5" role="status"><?=e($labels[$job['state']] ?? 'Status belum tersedia')?></p>
    <?php if ($source): ?><p class="muted-small">Cadangan <?=e(date('d/m/Y H:i', (int)$source['created']))?> WIB</p><?php endif; ?>
    <?php if ($job['message']): ?><p><?=e($job['message'])?></p><?php endif; ?>
    <?php if ($job['state'] === 'ready'): ?>
        <p>Pemulihan mengganti data karyawan, transaksi gaji, akun, pengaturan, dan riwayat dengan isi cadangan.</p>
        <form method="post" action="<?=e(url('backup'))?>">
            <?=csrf_field()?>
            <div class="form-check mb-3">
                <input class="form-check-input" id="restore-understood" type="checkbox" name="understood" value="1" required>
                <label class="form-check-label" for="restore-understood">Saya setuju mengganti seluruh data Penggajian.</label>
            </div>
            <label class="form-label" for="restore-confirmation">Ketik PULIHKAN DATABASE</label>
            <input class="form-control mb-3" id="restore-confirmation" name="confirmation" required pattern="PULIHKAN DATABASE" autocomplete="off">
            <div class="backup-progress-actions">
                <button class="btn btn-danger" name="action" value="confirm">Pulihkan Database</button>
                <button class="btn btn-light" name="action" value="cancel" formnovalidate>Batal</button>
            </div>
        </form>
    <?php elseif ($active || $job['state'] === 'recovery_required'): ?>
        <div class="backup-progress-actions">
            <form method="post" action="<?=e(url('backup/progres'))?>">
                <?=csrf_field()?>
                <input type="hidden" name="action" value="<?=$job['state'] === 'recovery_required' ? 'recover' : 'retry'?>">
                <button class="btn btn-outline-secondary" type="submit"><?=$job['state'] === 'recovery_required' ? 'Lanjutkan Pemulihan Pengaman' : 'Lanjutkan Proses'?></button>
            </form>
            <a class="btn btn-light" href="<?=e(url('backup/progres'))?>">Perbarui Progres</a>
        </div>
        <script src="<?=e(url('public/assets/backup-progress.js'))?>" data-status-url="<?=e(url('api/backup/progres'))?>" data-state="<?=e($job['state'])?>" data-updated="<?=e($job['updated'])?>" defer></script>
    <?php else: ?>
        <a class="btn btn-primary" href="<?=e(url($login ? 'admin/login' : 'backup'))?>"><?=$login ? 'Masuk Kembali' : 'Kembali ke Backup & Restore'?></a>
    <?php endif; ?>
</main>
</body></html>
