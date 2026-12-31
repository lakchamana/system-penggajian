<div class="admin-slip-results no-print" data-slip-list hidden>
    <table class="admin-slip-table">
        <caption class="visually-hidden">Daftar slip gaji</caption>
        <colgroup span="2"></colgroup>
        <colgroup></colgroup><colgroup></colgroup><colgroup></colgroup><colgroup></colgroup>
        <thead>
            <tr class="report-column-groups">
                <th scope="col" rowspan="2">Karyawan</th>
                <th scope="col" rowspan="2" class="admin-slip-secondary">Bagian</th>
                <th scope="colgroup" class="admin-slip-secondary">PENGHASILAN</th>
                <th scope="colgroup" class="admin-slip-secondary">POTONGAN</th>
                <th scope="colgroup">GAJI BERSIH</th>
                <th scope="col" rowspan="2"><span class="visually-hidden">Aksi</span></th>
            </tr>
            <tr>
                <th scope="col" class="admin-slip-secondary admin-slip-money">Bruto</th>
                <th scope="col" class="admin-slip-secondary admin-slip-money">Total</th>
                <th scope="col" class="admin-slip-money">Bersih</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $row): ?>
                <tr data-slip-summary>
                    <th scope="row" class="admin-slip-person">
                        <span><?=e($row['nama'])?></span>
                        <small><?=e($row['nip'])?></small>
                    </th>
                    <td class="admin-slip-secondary"><?=e($row['nama_bagian'])?></td>
                    <td class="admin-slip-secondary admin-slip-money"><?=e(money($row['tpenghasilan']))?></td>
                    <td class="admin-slip-secondary admin-slip-money"><?=e(money($row['tpotongan']))?></td>
                    <td class="admin-slip-money admin-slip-net"><?=e(money($row['tbersih']))?></td>
                    <td class="admin-slip-action">
                        <button type="button" class="btn btn-light" data-slip-open="<?=(int)$row['id']?>"
                                aria-controls="admin-slip-viewer" aria-label="Lihat slip <?=e($row['nama'])?>, SG-<?=(int)$row['id']?>" hidden>
                            Lihat slip
                        </button>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (count($rows) > 10): ?>
        <nav class="admin-slip-pagination" aria-label="Halaman daftar slip" data-slip-pagination hidden>
            <p role="status" data-slip-range></p>
            <div>
                <button class="btn btn-light" type="button" data-slip-previous>Sebelumnya</button>
                <button class="btn btn-light" type="button" data-slip-next>Berikutnya</button>
            </div>
        </nav>
    <?php endif; ?>
</div>

<aside class="offcanvas offcanvas-end admin-slip-viewer no-print" id="admin-slip-viewer" tabindex="-1" aria-labelledby="admin-slip-viewer-title">
    <div class="offcanvas-header">
        <h2 class="offcanvas-title" id="admin-slip-viewer-title">Pratinjau slip</h2>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Tutup pratinjau"></button>
    </div>
    <div class="offcanvas-body" data-slip-viewer-body></div>
</aside>

<div class="admin-slip-print" data-slip-print>
    <?php foreach ($rows as $row) require __DIR__.'/slip.php'; ?>
</div>
