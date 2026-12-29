<?php
use App\Domain\PayrollFields;

$periodQuery = ['bulan' => (int)$values['bulan'], 'tahun' => $values['tahun']];
$listUrl = url('transaksi', $periodQuery);
$inputValue = static fn($value): string => $value === null || (string)$value === '0' ? '' : (string)$value;
$rateFields = [
    ['karyawan', 't_harian', 'Tarif harian karyawan'],
    ['karyawan', 't_lembur', 'Tarif lembur karyawan'],
    ['tunj_konsumsi', 'jumlah', 'Tarif konsumsi bagian'],
    ['tunj_infal', 'jumlah', 'Tarif infal bagian'],
    ['tunj_overtime', 'jumlah', 'Tarif overtime bagian'],
    ['tunj_lain', 'jumlah', 'Tunjangan Lain-lain dari Master'],
    ['tabungan', 'jumlah', 'Tabungan dari Master'],
];
$optionalRateTables = ['tunj_lain', 'tabungan'];
$showRates = !empty($snapshot['sources']);
$periodYear = filter_var($values['tahun'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 9999]]);
$periodLabel = $periodYear && $periodQuery['bulan'] >= 1 && $periodQuery['bulan'] <= 12
    ? month_name($periodQuery['bulan']) . ' ' . $periodYear
    : 'Periode belum lengkap';
$selectedNip = $values['nip'] ?? '';
if (!$id && $selectedNip !== '') {
    foreach ($employees as $employee) {
        if ($employee['nip'] === $selectedNip && ($department === '' || $employee['kd_bagian'] === $department)) {
            $employeeName = $employee['nama'];
            break;
        }
    }
}
$gross = (float)($values['tpenghasilan'] ?? 0);
$net = (float)($values['tbersih'] ?? 0);
?>
<?php if ($error): ?><div class="alert alert-danger" role="alert"><?=e($error)?></div><?php endif; ?>

<form id="payroll-form" method="post" action="<?=e(url('transaksi/form'))?>" class="payroll-form">
    <?=csrf_field()?>
    <input type="hidden" name="id" value="<?=$id?>">
    <input type="hidden" name="confirmation_token" value="<?=e($confirmationToken)?>">
    <input type="hidden" name="warnings_accepted" value="0">
    <?php if ($inModal): ?><input type="hidden" name="presentation" value="modal"><?php endif; ?>

    <header class="page-heading payroll-context-bar">
        <?php if ($inModal): ?>
            <button type="button" class="payroll-back" data-payroll-close aria-label="Tutup formulir transaksi"><?=icon('close')?></button>
        <?php else: ?>
            <a href="<?=e($listUrl)?>" class="payroll-back" aria-label="Kembali ke daftar transaksi"><?=icon('arrow-left')?></a>
        <?php endif; ?>
        <div class="payroll-page-title">
            <span>Penggajian / Transaksi</span>
            <h1 id="payroll-form-title" tabindex="-1"><?=e($title)?></h1>
        </div>
        <div class="payroll-context-period"><?=icon('calendar')?><span data-context-period><?=e($periodLabel)?></span></div>
    </header>

    <div class="payroll-workspace">
        <section id="payroll-context" class="payroll-context" aria-labelledby="payroll-context-title">
            <div class="payroll-section-heading">
                <?=icon('user')?><h2 id="payroll-context-title">Konteks transaksi</h2>
            </div>
            <?php if ($before && $before['source'] === 'legacy'): ?><span class="soft-badge payroll-history">Transaksi historis</span><?php endif; ?>
            <div class="payroll-context-grid">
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

        <div class="payroll-main">
            <section class="payroll-attendance" aria-labelledby="payroll-attendance-title">
                <div class="payroll-section-heading">
                    <?=icon('calendar-check')?><h2 id="payroll-attendance-title">Kehadiran &amp; kegiatan</h2>
                </div>
                <div class="attendance-grid">
                    <?php foreach (PayrollFields::ATTENDANCE as $field => $label): ?>
                        <div>
                            <label class="form-label" for="payroll-<?=e($field)?>"><?=e($label)?></label>
                            <input class="form-control" id="payroll-<?=e($field)?>" name="<?=e($field)?>" type="text"
                                   inputmode="numeric" maxlength="18" pattern="[0-9]{1,18}" placeholder="0"
                                   value="<?=e($inputValue($values[$field] ?? null))?>" data-payroll-quantity <?=$field === 'hefektif' && !$id ? 'required' : ''?>>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <section id="payroll-results" aria-label="Hasil penghasilan dan potongan">
                <div id="calculation-message" class="alert alert-warning" role="status" hidden></div>
                <div class="payroll-columns">
                    <?php foreach ([
                        ['payroll-income', 'Penghasilan', 'plus', PayrollFields::INCOME, 'tpenghasilan'],
                        ['payroll-deductions', 'Potongan', 'minus', PayrollFields::visibleDeductions(PayrollFields::DEDUCTIONS, $before ? [$before] : []), 'tpotongan'],
                    ] as [$card, $heading, $symbol, $fields, $total]): ?>
                        <section class="<?=e($card)?>" aria-labelledby="<?=e($card)?>-title">
                            <div class="payroll-column-heading">
                                <span class="payroll-column-icon"><?=icon($symbol)?></span>
                                <h2 id="<?=e($card)?>-title"><?=e($heading)?></h2>
                                <span class="payroll-nominal-label">Nominal (Rp)</span>
                            </div>
                            <div class="payroll-amounts">
                                <?php foreach ($fields as $field => $label): ?>
                                    <?php $editableAmount = isset(PayrollFields::MANUAL_AMOUNTS[$field]); ?>
                                    <div class="payroll-field">
                                        <label for="payroll-<?=e($field)?>"><?=e($label)?></label>
                                        <div class="payroll-amount<?=$editableAmount ? ' payroll-amount-editable' : ''?>">
                                            <span aria-hidden="true">Rp</span>
                                            <?php if ($editableAmount): ?>
                                                <input class="form-control" id="payroll-<?=e($field)?>" name="<?=e($field)?>" type="text" inputmode="numeric"
                                                       pattern="[0-9]{1,18}" maxlength="18" data-payroll-manual
                                                       value="<?=e($values[$field] ?? '')?>" placeholder="0">
                                            <?php else: ?>
                                                <input class="form-control" id="payroll-<?=e($field)?>" data-payroll-result="<?=e($field)?>"
                                                       value="<?=e($inputValue($values[$field] ?? null) === '' ? '' : str_replace('Rp ', '', money($values[$field])))?>"
                                                       placeholder="0" readonly>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="payroll-subtotal">
                                <span><?=e(PayrollFields::TOTALS[$total])?></span>
                                <strong data-payroll-subtotal="<?=e($total)?>"><?=money($values[$total] ?? 0)?></strong>
                            </div>
                        </section>
                    <?php endforeach; ?>
                </div>
            </section>

            <div class="payroll-rates">
                <details>
                    <summary><?=icon('info')?><span>Dasar perhitungan &amp; sumber tarif</span></summary>
                    <div class="payroll-rate-details">
                        <p>Tunjangan harian dihitung dari hari efektif. Konsumsi dihitung dari hari masuk. Lembur, infal, dan overtime mengikuti jumlah kegiatan. Potongan absensi memakai tarif harian untuk izin/alpha dan setengah tarif untuk sakit.</p>
                        <div id="rate-sources">
                            <p data-rate-summary><?= $showRates ? ($confirmationToken && ($snapshot['mode'] ?? '') !== 'manual_adjustment' ? 'Tarif Master untuk perhitungan ini' : 'Tarif saat transaksi disimpan') : ($id ? 'Rincian tarif transaksi ini belum tercatat.' : 'Tarif tampil setelah kehadiran diisi.') ?></p>
                            <?php foreach ($rateFields as [$table, $field, $label]): ?>
                                <?php $rate = $snapshot['sources'][$table][$field] ?? null; $optional = in_array($table, $optionalRateTables, true); ?>
                                <div data-rate-table="<?=e($table)?>" data-rate-field="<?=e($field)?>" <?=$optional ? 'data-rate-optional' : ''?> <?=$showRates && (!$optional || isset($snapshot['sources'][$table])) ? '' : 'hidden'?>>
                                    <?=e($label)?> <span><?=$rate === null ? 'Belum diatur' : e(money($rate))?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </details>
                <span id="calculation-status" role="status"><?= $confirmationToken ? 'Periksa hasil' : ($id ? 'Data tersimpan' : 'Isi konteks dan kehadiran') ?></span>
            </div>
        </div>

        <aside class="total-panel" aria-labelledby="payroll-summary-title">
            <div class="payroll-section-heading"><?=icon('wallet')?><h2 id="payroll-summary-title">Ringkasan penghasilan</h2></div>
            <div class="net-total">
                <span>Penghasilan bersih</span>
                <strong data-total="tbersih"><?=money($values['tbersih'] ?? 0)?></strong>
            </div>
            <meter class="payroll-ratio" aria-hidden="true" max="<?=$gross > 0 ? $gross : 1?>" value="<?=$gross > 0 ? $net : 1?>"></meter>
            <div class="total-row"><span>Penghasilan bruto</span><strong data-total="tpenghasilan"><?=money($values['tpenghasilan'] ?? 0)?></strong></div>
            <div class="total-row"><span>Total potongan</span><strong data-total="tpotongan"><?=money($values['tpotongan'] ?? 0)?></strong></div>
            <div class="payroll-save-actions">
                <?php if ($id): ?>
                    <a class="btn payroll-cancel" href="<?=e(url('laporan', ['type'=>'slip_karyawan', 'nip'=>$values['nip'], ...$periodQuery, 'view'=>1]))?>"><?=icon('print')?> Pratinjau slip</a>
                <?php endif; ?>
                <?php if ($inModal): ?>
                    <button type="button" class="btn payroll-cancel" data-payroll-close>Batal</button>
                <?php else: ?>
                    <a class="btn payroll-cancel" href="<?=e($listUrl)?>">Batal</a>
                <?php endif; ?>
                <button type="submit" class="btn payroll-save"><?=icon('save')?> Simpan penghasilan</button>
            </div>
        </aside>
    </div>
</form>
<datalist id="payroll-employees">
    <?php foreach ($employees as $employee): ?>
        <option value="<?=e($employee['nip'])?>" data-department="<?=e($employee['kd_bagian'])?>" data-department-name="<?=e($employee['nama_bagian'] ?? $employee['kd_bagian'])?>"><?=e($employee['nama'])?></option>
    <?php endforeach; ?>
</datalist>
