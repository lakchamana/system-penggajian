<?php
declare(strict_types=1);
namespace App\Domain;
final class MasterModules {
    public const EMPLOYEE_DETAIL_LENGTHS = ['no_rek'=>32, 'email'=>254];

    public static function all(): array {
        $m = [
            'bagian'=>['title'=>'Data Bagian','singular'=>'bagian','group'=>'master','key'=>'kd_bagian','table'=>'bagian','fields'=>['kd_bagian'=>'Kode bagian','nama_bagian'=>'Nama bagian']],
            'karyawan'=>['title'=>'Data Karyawan','singular'=>'karyawan','group'=>'master','key'=>'nip','table'=>'karyawan','fields'=>['nip'=>'NIP','nama'=>'Nama lengkap','kd_bagian'=>'Bagian','gapok'=>'Gaji pokok','t_jabatan'=>'Tunjangan jabatan','t_harian'=>'Tarif harian','t_lembur'=>'Tarif lembur','no_rek'=>'No. Rek','email'=>'Email']],
        ];
        foreach (['lembur'=>'Lembur','infal'=>'Infal','overtime'=>'Overtime'] as $key=>$label) {
            $m['tunj_'.$key]=['title'=>'Tunjangan '.$label,'singular'=>'tarif tunjangan','group'=>'tunjangan','key'=>'kd_bagian','table'=>'tunj_'.$key,'fields'=>['kd_bagian'=>'Bagian','jumlah'=>'Nominal tarif']];
        }
        $m['tunj_jam']=['title'=>'Kelebihan Mengajar','singular'=>'kelebihan mengajar','group'=>'tunjangan','key'=>'nip','table'=>'tunj_jam','fields'=>['nip'=>'Karyawan','jumlah'=>'Kelebihan jam','tarip'=>'Tarif']];
        $m['tunj_lain']=['title'=>PayrollFields::INCOME['lain1'],'singular'=>'tunjangan lain-lain','group'=>'tunjangan','key'=>'nip','table'=>'tunj_lain','fields'=>['nip'=>'Karyawan','jumlah'=>'Nominal tunjangan']];
        foreach (['p_anak'=>'Potongan Pendidikan Anak','p_bjbs'=>PayrollFields::BPJSTK_LABEL,'p_lunak'=>'Potongan Pinjaman Lunak','tabungan'=>'Tabungan'] as $table=>$label) {
            $m[$table]=['title'=>$label,'singular'=>$table==='tabungan'?'tabungan':'potongan','group'=>'potongan','key'=>'nip','table'=>$table,'fields'=>['nip'=>'Karyawan','jumlah'=>'Nominal potongan']];
        }
        return $m;
    }
    public static function get(string $key): array { return self::all()[$key] ?? throw new \InvalidArgumentException('Modul tidak ditemukan.'); }
    public static function monetary(string $field): bool { return in_array($field,['gapok','t_jabatan','t_harian','t_lembur','jumlah','tarip'],true); }
}
