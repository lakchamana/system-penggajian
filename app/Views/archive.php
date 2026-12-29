<div class="page-heading">
    <div><h1><?=e($title)?><span class="heading-dot">.</span></h1><p>Arsip hanya baca. Nilai ditampilkan sesuai ekspor database sumber.</p></div>
    <a href="<?=e($ordinal === null ? url('migrasi') : url('arsip', ['table'=>$metadata['table_name']]))?>" class="btn btn-light">
        <?=$ordinal === null ? 'Kembali ke migrasi' : 'Lihat tabel arsip'?>
    </a>
</div>
<section class="surface">
    <div class="panel-header">
        <h2><?=e($metadata['table_name'])?></h2>
        <span class="soft-badge"><?=$ordinal === null ? e($metadata['row_count']).' baris' : 'Baris '.e($ordinal)?></span>
    </div>
    <div class="table-responsive">
        <table class="table app-table">
            <thead><tr><th scope="col">Urutan sumber</th><th scope="col">Data asli</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row):
                $decoded = json_decode($row['payload'], true);
                $valid = is_array($decoded) && hash_equals($row['row_sha256'], hash('sha256', $row['payload']));
            ?>
                <tr id="baris-<?=e($row['source_ordinal'])?>">
                    <th scope="row"><?=e($row['source_ordinal'])?></th>
                    <td><?php if ($valid): ?>
                        <pre class="archive-json"><?=e(json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))?></pre>
                    <?php else: ?>
                        <span class="badge-pending">Payload arsip rusak</span>
                    <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="2" class="table-empty">Tabel sumber tidak memiliki baris arsip.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($ordinal === null): ?>
    <div class="table-pagination">
        <span>Halaman <?=$page?></span>
        <div>
            <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?=e(url('arsip', ['table'=>$metadata['table_name'],'page'=>$page-1]))?>">Sebelumnya</a><?php endif; ?>
            <?php if ($page*25 < (int)$metadata['row_count']): ?><a class="btn btn-light btn-sm" href="<?=e(url('arsip', ['table'=>$metadata['table_name'],'page'=>$page+1]))?>">Berikutnya</a><?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</section>
