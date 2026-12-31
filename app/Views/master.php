<?php $feedbackErrorInline = !empty($error); ?>
<div class="page-heading"><div><h1><?=e($title)?><span class="heading-dot">.</span></h1></div><a href="<?=e(url('master/'.$module,['new'=>1]))?>" class="btn btn-primary"><?=icon('plus')?> Tambah <?=e(ucfirst($meta['singular']))?></a></div>
<?php if($module==='tunj_lembur'):?>
    <p class="muted-small">Lembur dihitung memakai tarif di Data Karyawan. Tarif bagian di sini berasal dari aplikasi lama.</p>
<?php elseif($module==='tabungan'):?>
    <p class="muted-small">Nominal tabungan per karyawan digunakan pada transaksi baru.</p>
<?php elseif($module==='tunj_lain'):?>
    <p class="muted-small">Nominal tunjangan lain-lain per karyawan digunakan pada transaksi baru.</p>
<?php endif;?>
<?php if($error):?><div class="alert alert-danger" role="alert"><?=e($error)?></div><?php endif;?>
<div class="master-layout <?=$showForm?'with-form':''?>"><section class="surface"><div class="panel-header"><div><h2>Daftar <?=e(preg_replace('/^Data /','',$title))?></h2><p><?=number_format($total,0,',','.')?> data tersimpan</p></div><form class="search-form" method="get"><?=icon('search')?><input class="form-control" type="search" id="master-search" <?=$meta['key']==='nip'?'data-employee-dropdown':''?> list="master-search-data" name="q" value="<?=e($search)?>" placeholder="Cari kode atau nama…" aria-label="Cari data"><button class="btn btn-light btn-sm" type="submit">Cari</button></form></div>
<div class="table-responsive"><table class="table app-table"><thead><tr><th>No.</th>
    <?php foreach ($meta['fields'] as $field => $label): ?>
        <th scope="col" class="<?=App\Domain\MasterModules::monetary($field)?'text-end':''?>"><?=e($label)?></th>
    <?php endforeach; ?>
    <th scope="col" class="text-end">Aksi</th>
</tr></thead><tbody>
<?php foreach ($rows as $idx => $row): ?>
    <tr><td class="text-muted"><?=($page-1)*25+$idx+1?></td>
    <?php foreach ($meta['fields'] as $field => $label): ?>
        <td class="<?=App\Domain\MasterModules::monetary($field)?'text-end amount':''?>">
            <?php if (App\Domain\MasterModules::monetary($field)): ?>
                <?=money($row[$field])?>
            <?php elseif ($field === $meta['key']): ?>
                <strong class="code-text"><?=e($row[$field])?></strong>
                <?php if (isset($row['reference_name']) && $module !== 'karyawan'): ?><small class="cell-subtitle"><?=e($row['reference_name'])?></small><?php endif; ?>
            <?php elseif ($field === 'kd_bagian'): ?>
                <span class="department-tag"><?=e($row['reference_name']??$row[$field])?></span>
            <?php elseif ($field === 'email'): ?>
                <span class="master-email"><?=e($row[$field]??'')?></span>
            <?php else: ?>
                <?=e($row[$field]??'')?>
            <?php endif; ?>
        </td>
    <?php endforeach; ?>
    <td><div class="row-actions"><a class="icon-button" href="<?=e(url('master/'.$module,['edit'=>$row['id']]))?>" aria-label="Ubah <?=e($row[$meta['key']])?>"><?=icon('edit')?></a><form method="post"
    <?php if($module==='karyawan'):?>
        data-confirm-title="Hapus karyawan" data-confirm-label="Lanjutkan"
        data-confirm="<?=e('Hapus '.$row['nama'].' (NIP '.$row['nip'].')? Data karyawan dan akun dihapus jika belum ada transaksi atau komponen gaji. Jika ada, data disimpan dan akses akun dinonaktifkan.')?>"
    <?php else:?>
        data-confirm="Hapus data <?=e($row[$meta['key']])?>? Data yang masih digunakan tidak dapat dihapus."
    <?php endif;?>
><?=csrf_field()?><input type="hidden" name="id" value="<?=$row['id']?>"><input type="hidden" name="action" value="delete"><button class="icon-button danger" aria-label="Hapus <?=e($row[$meta['key']])?>"><?=icon('trash')?></button></form></div></td></tr><?php endforeach;?><?php if(!$rows):?><tr><td colspan="<?=count($meta['fields'])+2?>"><div class="empty-state"><?=icon($module==='karyawan'?'users':'building')?><strong><?=$search!==''?'Tidak ada hasil pencarian':'Belum ada data di sini'?></strong><p><?=$search!==''?'Coba kata pencarian yang berbeda.':'Tambahkan data pertama atau impor database lama.'?></p><a href="<?=e(url('master/'.$module,['new'=>1]))?>" class="btn btn-primary btn-sm"><?=icon('plus')?> Tambah data</a></div></td></tr><?php endif;?></tbody></table></div><?php if($total>25):?><div class="table-pagination"><span>Halaman <?=$page?> dari <?=(int)ceil($total/25)?></span><div><?php if($page>1):?><a class="btn btn-light btn-sm" href="<?=url('master/'.$module,['page'=>$page-1,'q'=>$search])?>">Sebelumnya</a><?php endif;?><?php if($page*25<$total):?><a class="btn btn-light btn-sm" href="<?=url('master/'.$module,['page'=>$page+1,'q'=>$search])?>">Berikutnya</a><?php endif;?></div></div><?php endif;?></section>
<?php if($showForm):?><section class="surface master-form-panel"><div class="panel-header"><h2><?=!empty($edit['id'])?'Ubah':'Tambah'?> <?=e(ucfirst($meta['singular']))?></h2><a href="<?=e(url('master/'.$module))?>" class="icon-button" aria-label="Batalkan perubahan"><?=icon('close')?></a></div><form method="post" class="panel-body" action="<?=e(url('master/'.$module))?>"><?=csrf_field()?><input type="hidden" name="id" value="<?=e($edit['id']??0)?>">
<?php foreach ($meta['fields'] as $field => $label):
    $value = $edit[$field]??'';
    $detailLength = App\Domain\MasterModules::EMPLOYEE_DETAIL_LENGTHS[$field]??null;
?>
<div class="mb-3"><label class="form-label" for="master-<?=e($field)?>"><?=e($label)?><?php if ($detailLength === null): ?> <span class="required" aria-hidden="true">*</span><?php endif; ?></label>
<?php if(($field==='kd_bagian' && $module!=='bagian')||($field==='nip' && $module!=='karyawan')):$isDept=$field==='kd_bagian';$options=$isDept?$departments:$employees;?><select name="<?=e($field)?>" id="master-<?=e($field)?>" class="form-select" <?=!$isDept?'data-employee-dropdown':''?> required <?=!empty($edit['id']) && $field===$meta['key']?'disabled':''?>><option value="">Pilih <?=$isDept?'bagian':'karyawan'?></option><?php foreach($options as $option):?><option value="<?=e($option[$field])?>"<?=selected($value,$option[$field])?><?php if(!$isDept):?> data-employee-name="<?=e($option['nama'])?>" data-department-name="<?=e($option['nama_bagian']??$option['kd_bagian'])?>"<?php endif;?>><?=e($option[$field].' · '.($isDept?$option['nama_bagian']:$option['nama']))?></option><?php endforeach;?></select><?php if(!empty($edit['id']) && $field===$meta['key']):?><input type="hidden" name="<?=e($field)?>" value="<?=e($value)?>"><?php endif;?>
<?php elseif(App\Domain\MasterModules::monetary($field)):?><div class="input-group"><span class="input-group-text"><?=$field==='jumlah' && $module==='tunj_jam'?'Jam':'Rp'?></span><input class="form-control text-end" type="text" inputmode="numeric" pattern="[0-9]{1,18}" maxlength="18" name="<?=e($field)?>" id="master-<?=e($field)?>" value="<?=e($value!==''?$value:'0')?>" required></div>
<?php elseif ($detailLength !== null): ?>
    <input class="form-control" id="master-<?=e($field)?>" name="<?=e($field)?>" value="<?=e(is_string($value) ? $value : '')?>"
           maxlength="<?=$detailLength?>" autocomplete="off"
           <?php if ($field === 'no_rek'): ?>type="text" inputmode="numeric" pattern="[0-9]{1,<?=$detailLength?>}"<?php else: ?>type="email"<?php endif; ?>>
<?php else:?><input class="form-control" id="master-<?=e($field)?>" name="<?=e($field)?>" value="<?=e($value)?>" maxlength="<?=$field==='nip'?15:($field==='kd_bagian'?5:($field==='nama'?150:100))?>" required <?=!empty($edit['id']) && $field===$meta['key']?'readonly':''?>><?php endif;?></div><?php endforeach;?>
<?php if($module==='karyawan' && empty($edit['id'])):?><p class="muted-small">Karyawan masuk dengan NIP.</p><?php endif;?>
<button type="submit" class="btn btn-primary w-100"><?=icon('save')?> <?=e($module==='karyawan' && empty($edit['id'])?'Simpan Karyawan & Akun':'Simpan data')?></button><a class="btn btn-light w-100 mt-2" href="<?=e(url('master/'.$module))?>">Batal</a></form></section><?php endif;?></div>
<datalist id="master-search-data"><?php foreach($searchOptions as $option):?><option value="<?=e($option['code'])?>"<?php if($meta['key']==='nip'):?> data-department-name="<?=e($option['nama_bagian']??$option['kd_bagian']??'')?>"<?php endif;?>><?=e($option['name']??$option['code'])?></option><?php endforeach;?></datalist>
