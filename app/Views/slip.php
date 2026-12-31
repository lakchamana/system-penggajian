<?php
use App\Domain\{PayrollFields, PrintLayout};

$slipId = (int)$row['id'];
$detailsId = 'slip-details-'.$slipId;
$periodLabel = month_name((int)$row['bulan']).' '.$row['tahun'];
$net = money($row['tbersih']);
$logo = $slipLogoUrl ?? url('public/assets/mutiara-hikmah-slip.jpg');
?>
<article class="slip salary-slip" aria-label="Slip gaji <?=e($row['nama'])?>, SG-<?=$slipId?>" data-slip-id="<?=$slipId?>" data-slip-nip="<?=e($row['nip'])?>">
    <img class="salary-slip-print-watermark" src="<?=e($logo)?>" alt="" aria-hidden="true">
    <header class="salary-slip-header">
        <img class="salary-slip-logo" src="<?=e($logo)?>" width="56" height="56" alt="">
        <h2>SLIP GAJI</h2>
        <p class="salary-slip-company">Yayasan Mutiara Hikmah</p>
        <dl class="salary-slip-meta">
            <div><dt>Periode</dt><dd><?=e($periodLabel)?></dd></div>
            <div><dt>Nomor slip</dt><dd>SG-<?=$slipId?></dd></div>
        </dl>
    </header>

    <div class="salary-slip-body">
        <div class="salary-slip-net<?=strlen($net) > 20 ? ' salary-slip-net-long' : ''?>">
            <span>GAJI BERSIH</span>
            <strong data-slip-field="tbersih"><?=e($net)?></strong>
        </div>

        <dl class="salary-slip-totals salary-slip-lines">
            <?php foreach (['tpenghasilan'=>'Penghasilan bruto', 'tpotongan'=>'Total potongan'] as $field => $label): ?>
                <?php $amount = money($row[$field]); ?>
                <div<?=strlen($amount) > 20 ? ' class="salary-slip-wide-amount"' : ''?>>
                    <dt><?=e($label)?></dt><dd data-slip-field="<?=e($field)?>"><?=e($amount)?></dd>
                </div>
            <?php endforeach; ?>
        </dl>

        <section class="salary-slip-receiver">
            <h3>Identitas penerima</h3>
            <dl class="salary-slip-identity">
                <div><dt>Nama</dt><dd><?=e($row['nama'])?></dd></div>
                <div><dt>NIP</dt><dd><?=e($row['nip'])?></dd></div>
                <div><dt>Bagian</dt><dd><?=e($row['nama_bagian'])?></dd></div>
            </dl>
        </section>

        <button type="button" class="salary-slip-toggle no-print" aria-controls="<?=e($detailsId)?>" hidden>
            <span>Rincian gaji</span>
            <?=icon('chevron-down')?>
        </button>
        <div class="salary-slip-details" id="<?=e($detailsId)?>">
            <div class="salary-slip-breakdown">
                <?php foreach (['PENGHASILAN' => PrintLayout::INCOME, 'POTONGAN' => PayrollFields::visibleDeductions(PrintLayout::DEDUCTIONS, [$row])] as $label => $fields): ?>
                    <section class="salary-slip-components">
                        <h3><?=e($label)?></h3>
                        <dl class="salary-slip-lines">
                            <?php foreach ($fields as $field => $component): ?>
                                <?php $amount = money($row[$field]); ?>
                                <div<?=strlen($amount) > 20 ? ' class="salary-slip-wide-amount"' : ''?>>
                                    <dt><?=e($component)?></dt>
                                    <dd data-slip-field="<?=e($field)?>"><?=e($amount)?></dd>
                                </div>
                            <?php endforeach; ?>
                        </dl>
                    </section>
                <?php endforeach; ?>
            </div>

            <section class="salary-slip-attendance">
                <h3>Kehadiran dan kegiatan</h3>
                <dl class="salary-slip-lines">
                    <?php foreach (PayrollFields::ATTENDANCE as $field => $label): ?>
                        <div>
                            <dt><?=e($label)?></dt>
                            <dd data-slip-quantity="<?=e($field)?>"><?=e($row[$field] ?? '')?></dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
            </section>

            <footer class="salary-slip-footer">
                <p class="salary-slip-print-time"><?=e($print['location'])?>, <time data-print-timestamp><?=e($print['timestamp'])?></time></p>
                <div class="salary-slip-signatures">
                    <div class="salary-slip-accounting">
                        <span>Accounting</span>
                        <strong><?=e($officers[$slipId])?></strong>
                    </div>
                    <div class="salary-slip-recipient">
                        <span>Penerima</span>
                        <strong><?=e($row['nama'])?></strong>
                    </div>
                </div>
            </footer>
        </div>
    </div>
</article>
