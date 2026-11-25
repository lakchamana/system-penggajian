<?php
use App\Domain\PayrollFields;

$periodQuery = ['bulan' => (int)$values['bulan'], 'tahun' => $values['tahun']];
$inputValue = static fn($value): string => $value === null || (string)$value === '0' ? '' : (string)$value;
$rateFields = [
    ['karyawan', 't_harian', 'Tarif harian karyawan'],
    ['karyawan', 't_lembur', 'Tarif lembur karyawan'],
    ['tunj_konsumsi', 'jumlah', 'Tarif konsumsi bagian'],
    ['tunj_infal', 'jumlah', 'Tarif infal bagian'],
    ['tunj_overtime', 'jumlah', 'Tarif overtime bagian'],
];
$showRates = !empty($snapshot['sources']);
?>
<div class="page-heading">
    <div><h1><?=e($title)?><span class="heading-dot">.</span></h1></div>
    <a href="<?=e(url('transaksi', $periodQuery))?>" class="btn btn-light">Kembali ke daftar</a>
</div>
<?php if ($error): ?><div class="alert alert-danger" role="alert"><?=e($error)?></div><?php endif; ?>

<form id="payroll-form" method="post" action="<?=e(url('transaksi/form'))?>" class="payroll-form">
    <?=csrf_field()?>
    <input type="hidden" name="id" value="<?=$id?>">
    <input type="hidden" name="confirmation_token" value="<?=e($confirmationToken)?>">
    <input type="hidden" name="warnings_accepted" value="0">

    <section class="surface mb-4 payroll-context">
        <div class="panel-header"><h2>Konteks transaksi</h2>
            <?php if ($before && $before['source'] === 'legacy'): ?><span class="soft-badge">Transaksi historis</span><?php endif; ?>
        </div>
        <div class="panel-body payroll-context-grid">
            <div class="context-field context-month">
                <label class="form-label" for="form-month">Bulan</label>
                <select class="form-select" id="form-month" name="bulan" <?=$id ? 'disabled' : ''?>>
                    <?php for ($m = 1; $m <= 12; $m++): ?><option value="<?=$m?>"<?=selected((int)$values['bulan'], $m)?>><?=month_name($m)?></option><?php endfor; ?>
                </select>
                <?php if ($id): ?><input type="hidden" name="bulan" value="<?=(int)$values['bulan']?>"><?php endif; ?>
            </div>
            <div class="context-field context-year">
                <label class="form-label" for="form-year">Tahun</label>
                <?php $yearId = 'form-year'; $yearName = 'tahun'; $yearValue = $values['tahun']; $yearReadonly = (bool)$id; $yearNumber = true; require __DIR__.'/year-control.php'; ?>
            </div>
            <div class="context-field context-department">
                <label class="form-label" for="form-department">Bagian</label>
                <select class="form-select" id="form-department" name="bagian" required <?=$id ? 'disabled' : ''?>>
                    <option value="">Pilih bagian</option>
                    <?php foreach ($departments as $row): ?><option value="<?=e($row['kd_bagian'])?>"<?=selected($department, $row['kd_bagian'])?>><?=e($row['nama_bagian'])?></option><?php endforeach; ?>
                    <?php if ($id && !in_array($department, array_column($departments, 'kd_bagian'), true)): ?>
                        <option value="<?=e($department)?>" selected><?=e($before['nama_bagian'])?></option>
                    <?php endif; ?>
                </select>
                <?php if ($id): ?><input type="hidden" name="bagian" value="<?=e($department)?>"><?php endif; ?>
            </div>
            <div class="context-field context-employee">
                <label class="form-label" for="employee-nip">NIP karyawan</label>
                <input class="form-control" data-payroll-employee data-employee-dropdown id="employee-nip" list="payroll-employees"
                       placeholder="Cari nama atau NIP" name="nip" maxlength="15" required value="<?=e($values['nip'] ?? '')?>" <?=$id ? 'readonly' : ''?>>
            </div>
            <div class="context-field context-name">
                <label class="form-label" for="employee-name">Nama karyawan</label>
                <input class="form-control" id="employee-name" value="<?=e($employeeName)?>" readonly>
            </div>
        </div>
    </section>

    <div class="payroll-grid">
        <div>
            <section class="surface mb-4">
                <div class="panel-header"><h2>Kehadiran dan jumlah kegiatan</h2><span class="panel-icon"><?=icon('calendar')?></span></div>
                <div class="panel-body">
                    <div class="attendance-grid">
                        <?php foreach (PayrollFields::ATTENDANCE as $field => $label): ?>
                            <div>
                                <label class="form-label" for="payroll-<?=e($field)?>"><?=e($label)?></label>
                                <input class="form-control text-end" id="payroll-<?=e($field)?>" name="<?=e($field)?>" type="text"
                                       inputmode="numeric" maxlength="18" pattern="[0-9]{1,18}" placeholder="0"
                                       value="<?=e($inputValue($values[$field] ?? null))?>" data-payroll-quantity <?=$field === 'hefektif' && !$id ? 'required' : ''?>>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </section>
            <div id="calculation-message" class="alert alert-warning" role="status" hidden></div>
            <div class="payroll-columns">
                <?php foreach ([
                    ['Penghasilan', 'component-0', 'plus', PayrollFields::INCOME],
                    ['Potongan', 'component-2', 'minus', PayrollFields::DEDUCTIONS],
                ] as [$heading, $color, $symbol, $fields]): ?>
                    <section class="surface">
                        <div class="panel-header"><h2><?=e($heading)?></h2><span class="component-icon <?=e($color)?> mb-0"><?=icon($symbol)?></span></div>
                        <div class="panel-body">
                            <?php foreach ($fields as $field => $label): ?>
                                <div class="payroll-field">
                                    <label for="payroll-<?=e($field)?>"><?=e($label)?></label>
                                    <div class="input-group">
                                        <span class="input-group-text">Rp</span>
                                        <input class="form-control text-end" id="payroll-<?=e($field)?>" data-payroll-result="<?=e($field)?>"
                                               value="<?=e($inputValue($values[$field] ?? null) === '' ? '' : str_replace('Rp ', '', money($values[$field])))?>"
                                               placeholder="0" readonly>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            </div>
            <section class="surface mt-4">
                <details class="panel-body">
                    <summary class="fw-semibold">Dasar perhitungan dan sumber tarif</summary>
                    <p class="muted-small mt-3">Tunjangan harian dihitung dari hari efektif. Konsumsi dihitung dari hari masuk. Lembur, infal, dan overtime mengikuti jumlah kegiatan. Potongan absensi memakai tarif harian untuk izin/alpha dan setengah tarif untuk sakit.</p>
                    <div id="rate-sources" class="muted-small">
                        <p data-rate-summary><?= $showRates ? ($confirmationToken ? 'Tarif Master untuk perhitungan ini' : 'Tarif saat transaksi disimpan') : ($id ? 'Rincian tarif transaksi ini belum tercatat.' : 'Tarif tampil setelah kehadiran diisi.') ?></p>
                        <?php foreach ($rateFields as [$table, $field, $label]): ?>
                            <?php $rate = $snapshot['sources'][$table][$field] ?? null; ?>
                            <div data-rate-table="<?=e($table)?>" data-rate-field="<?=e($field)?>" <?=$showRates ? '' : 'hidden'?>>
                                <?=e($label)?> <span><?=$rate === null ? 'Belum diatur' : e(money($rate))?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </details>
            </section>
        </div>
        <aside class="surface total-panel">
            <div class="panel-header"><h2>Ringkasan penghasilan</h2><?=icon('wallet')?></div>
            <div class="panel-body">
                <p id="calculation-status" class="muted-small" role="status"><?= $confirmationToken ? 'Periksa hasil sebelum menyimpan.' : ($id ? 'Menampilkan nominal tersimpan.' : 'Pilih karyawan dan isi hari efektif untuk melihat hasil.') ?></p>
                <div class="total-row"><span>Penghasilan bruto</span><strong data-total="tpenghasilan"><?=money($values['tpenghasilan'] ?? 0)?></strong></div>
                <div class="total-row"><span>Total potongan</span><strong data-total="tpotongan"><?=money($values['tpotongan'] ?? 0)?></strong></div>
                <div class="net-total"><small>PENGHASILAN BERSIH</small><strong data-total="tbersih"><?=money($values['tbersih'] ?? 0)?></strong></div>
                <button type="submit" class="btn btn-primary"><?=icon('save')?> Simpan penghasilan</button>
                <?php if ($id): ?>
                    <a class="btn btn-light" href="<?=e(url('laporan', ['type'=>'slip_karyawan', 'nip'=>$values['nip'], ...$periodQuery, 'view'=>1]))?>"><?=icon('print')?> Pratinjau slip</a>
                <?php endif; ?>
                <a class="btn btn-light" href="<?=e(url('transaksi', $periodQuery))?>">Batal</a>
            </div>
        </aside>
    </div>
</form>
<datalist id="payroll-employees">
    <?php foreach ($employees as $employee): ?>
        <option value="<?=e($employee['nip'])?>" data-department="<?=e($employee['kd_bagian'])?>" data-department-name="<?=e($employee['nama_bagian'] ?? $employee['kd_bagian'])?>"><?=e($employee['nama'])?></option>
    <?php endforeach; ?>
</datalist>
