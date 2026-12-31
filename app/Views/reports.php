<div class="page-heading"><div><h1><?=e($reportTitle)?><span class="heading-dot">.</span></h1></div></div>
<section class="surface no-print"><div class="panel-header"><div><h2>Filter laporan</h2><p><?=$isRange?'Setiap baris rincian mewakili satu transaksi bulanan.':($type==='gapok'?'Struktur gaji master saat ini, termasuk tarif harian dan lembur.':'Pilih periode dan cakupan untuk menampilkan pratinjau.')?></p></div><span class="panel-icon"><?=icon('calendar')?></span></div><?php require __DIR__.'/report-filters.php'; ?></section>
<?php if($error):?><div class="alert alert-danger mt-4" role="alert"><?=e($error)?></div><?php elseif($view):?>
<section class="surface report-surface"><div class="report-toolbar"><div><h2>Pratinjau</h2><span class="muted-small"><?=count($rows)?> <?=$type==='gapok'?'karyawan':'transaksi'?> ditampilkan</span></div><?php if($rows):?><button class="btn btn-primary btn-sm" type="button" data-print><?=icon('print')?> Cetak / Simpan PDF</button><?php endif;?></div><?php if(!$rows):?><div class="empty-state"><?=icon('receipt')?><strong>Tidak ada data pada cakupan ini</strong><p>Periksa kembali periode, karyawan, atau bagian yang dipilih.</p></div><?php else:?><div class="report-document <?=$isSlip?'slips-document':''?>">
<?php if($isSlip):?>
<?php require __DIR__.'/report-slips.php'; ?>
<?php else:?>
<?php $printHeadingTitle=$reportTitle; ?><div class="report-title"><?php require __DIR__.'/print-heading.php'; ?></div>
<?php
$identity = ['nip'=>'NIP', 'nama'=>'Nama', 'nama_bagian'=>'Bagian'];
if ($type !== 'gapok') $identity += ['bulan'=>'Bulan', 'tahun'=>'Tahun'];
$income = App\Domain\PayrollFields::INCOME;
$deductions = App\Domain\PayrollFields::visibleDeductions(App\Domain\PayrollFields::DEDUCTIONS, $rows);
$attendance = ['KEHADIRAN'=>App\Domain\PayrollFields::ATTENDANCE];
$totalFields = App\Domain\PayrollFields::TOTALS;
$summary = [
    'PENGHASILAN'=>['tpenghasilan'=>$totalFields['tpenghasilan']],
    'POTONGAN'=>['tpotongan'=>$totalFields['tpotongan']],
    'GAJI BERSIH'=>['tbersih'=>'Bersih'],
];
$groups = match (true) {
    $type === 'gapok' => [
        'PENGHASILAN'=>['gapok'=>'Gaji pokok (Rp/bulan)', 't_jabatan'=>'T. jabatan (Rp/bulan)'],
        'TARIF'=>['t_harian'=>'Harian (Rp/hari)', 't_lembur'=>'Lembur (Rp/satuan)'],
        'TOTAL TETAP'=>['total_tetap'=>'Total (Rp/bulan)'],
    ],
    $type === 'absensi' => $attendance,
    $detailed => [
        ...$attendance,
        'PENGHASILAN'=>$income + $summary['PENGHASILAN'],
        'POTONGAN'=>$deductions + $summary['POTONGAN'],
        'GAJI BERSIH'=>$summary['GAJI BERSIH'],
    ],
    default => $summary,
};
$isNumber=static fn($f)=>isset(App\Domain\PayrollFields::numeric()[$f])||in_array($f,['t_lembur','total_tetap'],true);
$isSummable=static fn($f)=>array_key_exists($f,$totals);
$isMoney=static fn($f)=>isset(App\Domain\PayrollFields::INCOME[$f])||isset(App\Domain\PayrollFields::DEDUCTIONS[$f])||isset(App\Domain\PayrollFields::TOTALS[$f])||in_array($f,['t_lembur','total_tetap'],true);
?>
<div class="<?= $detailed?'detailed-screen':'' ?>"><?php require __DIR__.'/report-table.php'; ?></div>
<?php if ($detailed):
    $incomePrintLabels = array_replace($income, [
        't_jabatan'=>'T. jabatan',
        't_harian'=>'T. harian',
        't_konsumsi'=>'T. konsumsi',
        'ulembur'=>'T. lembur',
        'uinfal'=>'T. infal',
        'kelebihan'=>'T. KJM',
        'uovertime'=>'T. overtime',
        'lain1'=>'T. lain-lain',
        'lain_lain'=>'Penghasilan lain',
    ]);
    $printSections = [
        'Penghasilan'=>['PENGHASILAN'=>$incomePrintLabels],
        'Potongan'=>['POTONGAN'=>$deductions],
        'Kehadiran dan Jumlah Kegiatan'=>$attendance,
        'Ringkasan Penghasilan'=>$summary,
    ];
?>
<div class="print-only detailed-print">
    <?php foreach ($printSections as $partTitle => $groups): $printHeadingTitle = $reportTitle.' - '.$partTitle; ?>
        <section class="print-report-section"><?php require __DIR__.'/report-table.php'; ?></section>
    <?php endforeach; ?>
</div>
<?php endif;?><p class="legacy-report-footer">Accounting: <?=e($print['officer'])?> · Dicetak <time data-print-timestamp><?=e($print['timestamp'])?></time><?php if($type==='gapok'):?> · Total tetap adalah gaji pokok + tunjangan jabatan per bulan. Tarif harian dan tarif per satuan lembur tidak dijumlahkan.<?php elseif($type==='absensi'||$detailed):?> · Kehadiran per baris dalam hari; subtotal dan jumlah kehadiran dalam orang-hari. Lembur, infal, dan overtime dalam jumlah kegiatan.<?php endif;?></p>
<?php endif;?></div><?php endif;?></section><?php else:?><div class="empty-state"><?=icon('print')?><strong>Pratinjau laporan Anda akan tampil di sini</strong><p>Pilih jenis laporan, tentukan cakupan, lalu klik Tampilkan.</p></div><?php endif;?>
