<?php
$feedbackErrorInline = !empty($error);
$selectedCount = count(array_intersect(array_column($departments, 'kd_bagian'), $form['departments']));
?>
<div class="page-heading">
    <div><h1>Data Konsumsi<span class="heading-dot">.</span></h1></div>
</div>

<section class="surface consumption-panel" aria-labelledby="consumption-heading">
    <div class="panel-header"><h2 id="consumption-heading">Pengaturan tunjangan konsumsi</h2></div>
    <form method="post" action="<?=e(url('master/tunj_konsumsi'))?>" data-consumption-form>
        <?=csrf_field()?>
        <div class="panel-body">
            <?php if ($error): ?><p role="alert" class="alert alert-danger"><?=e($error)?></p><?php endif; ?>
            <div class="consumption-fields">
                <div class="consumption-rate">
                    <label class="form-label" for="master-rate">Tarif per hari masuk</label>
                    <div class="input-group">
                        <span class="input-group-text">Rp</span>
                        <input id="master-rate" name="rate" class="form-control" type="text" inputmode="numeric"
                               pattern="[0-9]{1,18}" maxlength="18" placeholder="0" value="<?=e($form['rate'])?>" required aria-describedby="consumption-rate-hint">
                    </div>
                    <p class="form-text" id="consumption-rate-hint">Tarif ini berlaku untuk semua bagian yang dicentang. Bagian lain mendapat Rp0.</p>
                </div>
                <fieldset class="consumption-departments">
                    <legend class="form-label">Bagian penerima</legend>
                    <?php if (!$departments): ?>
                        <p class="mb-0">Belum ada bagian. <a href="<?=e(url('master/bagian', ['new' => 1]))?>">Tambah bagian</a></p>
                    <?php else: ?>
                        <div class="consumption-tools">
                            <div data-consumption-search hidden>
                                <label class="visually-hidden" for="consumption-search">Cari bagian</label>
                                <input id="consumption-search" class="form-control" type="search" placeholder="Cari nama atau kode bagian" autocomplete="off">
                            </div>
                            <span class="muted-small" data-consumption-count role="status"><?=$selectedCount?> bagian dipilih</span>
                        </div>
                        <div class="consumption-options">
                            <?php foreach ($departments as $department): ?>
                                <label class="consumption-option" data-consumption-option>
                                    <input class="form-check-input" type="checkbox" name="departments[]" value="<?=e($department['kd_bagian'])?>"
                                           <?=in_array($department['kd_bagian'], $form['departments'], true) ? 'checked' : ''?>>
                                    <span><strong><?=e($department['nama_bagian'])?></strong><small><?=e($department['kd_bagian'])?></small></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p data-consumption-empty class="muted-small mb-0" role="status" hidden>Tidak ada bagian yang cocok.</p>
                    <?php endif; ?>
                </fieldset>
            </div>
        </div>
        <div class="consumption-actions">
            <button type="submit" class="btn btn-primary">Simpan tarif konsumsi</button>
        </div>
    </form>
</section>

<?php if ($legacyRates): ?>
    <details class="surface mt-3 consumption-legacy">
        <summary><h2>Tarif yang sedang berlaku</h2></summary>
        <p class="panel-body pt-0 mb-0">Tarif per bagian ini dipakai sampai pengaturan baru disimpan.</p>
        <div class="table-responsive">
            <table class="table app-table">
                <thead><tr><th scope="col">Bagian</th><th scope="col" class="text-end">Tarif per hari masuk</th></tr></thead>
                <tbody>
                <?php foreach ($legacyRates as $row): ?>
                    <tr>
                        <td><?=e($row['nama_bagian'] ?? $row['kd_bagian'])?></td>
                        <td class="text-end"><?=$row['jumlah'] === null ? 'Belum diatur' : e(money($row['jumlah']))?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </details>
<?php endif; ?>
