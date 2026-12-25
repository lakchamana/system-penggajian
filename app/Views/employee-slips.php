<?php
$periodLabel = month_name($month).' '.$year;
?>
<div class="employee-slip-page">
    <h1 class="employee-slip-heading no-print">Slip Gaji Saya</h1>
    <section class="employee-slip-period no-print" aria-label="Periode slip gaji">
        <form class="employee-filters" method="get" action="<?=e(url('karyawan/slip'))?>">
            <div class="field">
                <label class="form-label" for="slip-month">Bulan</label>
                <select class="form-select" name="bulan" id="slip-month" data-auto-submit required>
                    <?php for ($option = 1; $option <= 12; $option++): ?>
                        <option value="<?=$option?>"<?=selected($month, $option)?>><?=e(month_name($option))?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="field">
                <label class="form-label" for="slip-year">Tahun</label>
                <select class="form-select" name="tahun" id="slip-year" data-auto-submit required>
                    <?php foreach ($years as $option): ?>
                        <option value="<?=e($option)?>"<?=selected($year, $option)?>><?=e($option)?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <noscript><button class="btn btn-primary" type="submit">Tampilkan</button></noscript>
        </form>
    </section>

    <?php if ($error): ?>
        <div class="alert alert-danger no-print" role="alert"><?=e($error)?></div>
    <?php elseif ($rows): ?>
        <?php
        $pdfUrl = url('karyawan/slip/pdf', ['bulan' => $month, 'tahun' => $year]);
        $pdfFilename = sprintf('slip-gaji-%04d-%02d.pdf', $year, $month);
        ?>
        <div class="employee-print-document slips-document" role="region" aria-label="Slip gaji <?=e($periodLabel)?>">
            <?php foreach ($rows as $row) require __DIR__.'/slip.php'; ?>
        </div>
        <section class="employee-slip-export no-print" aria-label="Tindakan slip gaji">
            <div class="employee-slip-actions">
                <button class="btn btn-primary" type="button" data-slip-share hidden><?=icon('share')?> Bagikan</button>
                <a class="btn btn-light" href="<?=e($pdfUrl)?>" download="<?=e($pdfFilename)?>" data-slip-download><?=icon('download')?> Unduh PDF</a>
                <button class="btn btn-light" type="button" data-print><?=icon('print')?> Cetak</button>
            </div>
            <p class="employee-share-status" role="status" data-slip-share-status></p>
        </section>
    <?php else: ?>
        <section class="employee-slip-placeholder no-print" aria-labelledby="employee-slip-empty-title">
            <div class="employee-skeleton-heading" aria-hidden="true"><span></span><span></span></div>
            <div role="status">
                <h2 id="employee-slip-empty-title">Slip gaji <?=e($periodLabel)?> belum tersedia.</h2>
                <p>Coba pilih bulan atau tahun lain.</p>
            </div>
            <div class="employee-skeleton-lines" aria-hidden="true">
                <span></span><span></span>
                <span></span><span></span>
            </div>
        </section>
    <?php endif; ?>
</div>
<script type="application/json" id="employee-portal-state"><?=json_encode(['remind'=>$remind,'passwordUrl'=>url('karyawan/ubah-password')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?></script>
