<?php
declare(strict_types=1);
namespace App\Controllers;
use App\Core\{Controller,Database};
use App\Domain\MasterModules;
use App\Services\{ConsumptionPolicy,EmployeeAccounts,PayrollRepository};
use PDO;
final class MasterController extends Controller {
    public function index(string $module): void {
        $meta=MasterModules::get($module);$table=$meta['table'];$db=Database::connection();$error=null;$edit=null;
        if($_SERVER['REQUEST_METHOD']==='POST') {
            $this->validateCsrf();$id=max(0,(int)($_POST['id']??0));$submittedId=$id;$action=$_POST['action']??'save';
            try {
                $db->beginTransaction();
                if($action==='delete') {
                    $before=$this->find($meta,$id);if(!$before)throw new \InvalidArgumentException('Data tidak ditemukan.');
                    if($module==='bagian') {
                        $consumption = ConsumptionPolicy::load($db, true);
                        if (in_array($before['kd_bagian'], $consumption['departments'] ?? [], true)) {
                            throw new \InvalidArgumentException('Bagian ini masih menerima tunjangan konsumsi. Hapus pilihannya di Data Konsumsi dulu.');
                        }
                        foreach(['karyawan','tunj_harian','tunj_konsumsi','tunj_lembur','tunj_infal','tunj_overtime'] as $t){$q=$db->prepare("SELECT COUNT(*) FROM `$t` WHERE kd_bagian=?");$q->execute([$before['kd_bagian']]);if($q->fetchColumn())throw new \InvalidArgumentException('Bagian masih digunakan. Perbarui data terkait sebelum menghapus.');}
                    }
                    if($module==='karyawan'){
                        [$type,$message]=$this->deleteEmployee($db,$before);
                    }else{
                        $db->prepare("DELETE FROM `$table` WHERE id=?")->execute([$id]);
                        $this->audit('delete',$module,(string)$id,$before);
                        [$type,$message]=['success','Data berhasil dihapus.'];
                    }
                    $db->commit();
                    flash($type,$message,showModal:$module!=='karyawan');
                    redirect('/master/'.$module);
                }
                $data=[];
                foreach($meta['fields'] as $field=>$label) {
                    if (isset(MasterModules::EMPLOYEE_DETAIL_LENGTHS[$field])) {
                        if (!array_key_exists($field, $_POST)) continue;
                        $value = $_POST[$field];
                        if (!is_string($value)) throw new \InvalidArgumentException("Isian $label tidak valid.");
                        $value = trim($value);
                        $maxLength = MasterModules::EMPLOYEE_DETAIL_LENGTHS[$field];
                        if ($value !== '' && $field === 'no_rek' && (!ctype_digit($value) || strlen($value) > $maxLength)) {
                            throw new \InvalidArgumentException("No. Rek harus berisi angka, maksimal $maxLength digit.");
                        }
                        if ($value !== '' && $field === 'email' && (strlen($value) > $maxLength || !filter_var($value, FILTER_VALIDATE_EMAIL))) {
                            throw new \InvalidArgumentException('Masukkan alamat email yang valid.');
                        }
                        $data[$field] = $value === '' ? null : $value;
                        continue;
                    }
                    $v=trim((string)($_POST[$field]??''));
                    if(MasterModules::monetary($field)) {if(!preg_match('/^\d{1,18}$/',$v))throw new \InvalidArgumentException("$label harus berupa bilangan bulat positif atau nol, maksimal 18 digit.");$v=bcadd($v,'0',0);}
                    else {if($v==='')throw new \InvalidArgumentException("$label wajib diisi.");$max=match($field){'nip'=>15,'kd_bagian'=>5,'nama'=>150,default=>100};if(mb_strlen($v)>$max)throw new \InvalidArgumentException("$label maksimal $max karakter.");}
                    $data[$field]=$v;
                }
                if($module!=='bagian' && isset($data['kd_bagian'])) {$q=$db->prepare('SELECT COUNT(*) FROM bagian WHERE kd_bagian=?');$q->execute([$data['kd_bagian']]);if(!$q->fetchColumn())throw new \InvalidArgumentException('Bagian tidak ditemukan.');}
                if($module!=='karyawan' && isset($data['nip'])) {$q=$db->prepare('SELECT id FROM karyawan WHERE nip=? FOR SHARE');$q->execute([$data['nip']]);if($q->fetchColumn()===false)throw new \InvalidArgumentException('Karyawan tidak ditemukan.');}
                $columns=array_keys($data);$set=implode(',',array_map(static fn($f)=>"`$f`=?",$columns));$cols=implode('`,`',$columns);$marks=implode(',',array_fill(0,count($columns),'?'));
                if($id){$before=$this->find($meta,$id);if(!$before)throw new \InvalidArgumentException('Data tidak ditemukan.');if($before[$meta['key']]!==$data[$meta['key']])throw new \InvalidArgumentException('Identitas data tidak dapat diganti saat mengubah data.');$q=$db->prepare("UPDATE `$table` SET $set WHERE id=?");$q->execute([...array_values($data),$id]);}
                else {$before=null;$q=$db->prepare("INSERT INTO `$table` (`$cols`) VALUES($marks)");$q->execute(array_values($data));$id=(int)$db->lastInsertId();}
                $createdAccount=$module==='karyawan' && $before===null;
                if($createdAccount){
                    $accountId=(new EmployeeAccounts($db))->create($id);
                    $this->audit('create_employee_account','app_users',(string)$accountId);
                }
                $details = MasterModules::EMPLOYEE_DETAIL_LENGTHS;
                $this->audit($before?'update':'create',$module,(string)$id,
                    $before === null ? null : array_diff_key($before, $details), array_diff_key($data, $details));
                $db->commit();
                flash('success',$createdAccount?'Karyawan dan akun sudah dibuat. Lihat kata sandi awal di menu Akun Karyawan.':'Data berhasil disimpan.');redirect('/master/'.$module);
            } catch(\Throwable $e){
                if($db->inTransaction())$db->rollBack();
                if($e instanceof \PDOException)$error=$action==='delete'?'Data belum berhasil dihapus. Silakan coba lagi.':($e->getCode()==='23000'?'Kode atau NIP sudah digunakan pada modul ini.':'Data belum berhasil disimpan. Periksa isian lalu coba kembali.');
                elseif($e instanceof \InvalidArgumentException)$error=$e->getMessage();
                elseif ($e instanceof \RuntimeException && $module === 'karyawan' && $submittedId === 0 && $action === 'save') {
                    error_log(sprintf('Pembuatan akun karyawan gagal di %s:%d. Periksa konfigurasi kata sandi dan enkripsi portal.', basename($e->getFile()), $e->getLine()));
                    http_response_code(503);
                    $error = 'Karyawan belum tersimpan. Hubungi pengelola aplikasi.';
                }
                else throw $e;
                if($action!=='delete')$edit=[...$_POST,'id'=>$submittedId];
            }
        }
        $editId=filter_var($_GET['edit']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$edit && $editId)$edit=$this->find($meta,$editId);
        $search=trim((string)($_GET['q']??''));$page=max(1,(int)($_GET['page']??1));$offset=($page-1)*25;
        $join=$module==='karyawan'?' LEFT JOIN bagian b ON b.kd_bagian=m.kd_bagian':($module==='bagian'?'':($meta['key']==='nip'?' LEFT JOIN karyawan k ON k.nip=m.nip':' LEFT JOIN bagian b ON b.kd_bagian=m.kd_bagian'));
        $extra=$module==='bagian'?'':($meta['key']==='nip' && $module!=='karyawan'?',k.nama AS reference_name':',b.nama_bagian AS reference_name');
        $searchCols=['m.'.$meta['key']];if($module==='bagian')$searchCols[]='m.nama_bagian';elseif($module==='karyawan')$searchCols[]='m.nama';else $searchCols[]=($meta['key']==='nip'?'k.nama':'b.nama_bagian');
        $where=$search!==''?' WHERE ('.implode(' OR ',array_map(static fn($c)=>"$c LIKE ?",$searchCols)).')':'';$params=$search!==''?array_fill(0,count($searchCols),'%'.$search.'%'):[];
        $q=$db->prepare("SELECT COUNT(*) FROM `$table` m $join $where");$q->execute($params);$total=(int)$q->fetchColumn();
        $q=$db->prepare("SELECT m.* $extra FROM `$table` m $join $where ORDER BY m.`{$meta['key']}` LIMIT 25 OFFSET $offset");$q->execute($params);
        $suggestionName=match(true){$module==='bagian'=>'m.nama_bagian',$module==='karyawan'=>'m.nama',$meta['key']==='nip'=>'k.nama',default=>'b.nama_bagian'};
        $suggestionJoin=$join;$suggestionDepartment='';
        if($meta['key']==='nip'){
            $employeeAlias=$module==='karyawan'?'m':'k';$departmentAlias=$module==='karyawan'?'b':'employee_bagian';
            if($module!=='karyawan')$suggestionJoin.=' LEFT JOIN bagian employee_bagian ON employee_bagian.kd_bagian=k.kd_bagian';
            $suggestionDepartment=",$employeeAlias.kd_bagian,$departmentAlias.nama_bagian";
        }
        $searchOptions=$db->query("SELECT m.`{$meta['key']}` AS code,$suggestionName AS name $suggestionDepartment FROM `$table` m $suggestionJoin ORDER BY $suggestionName,m.`{$meta['key']}`")->fetchAll();
        $this->view('master',['title'=>$meta['title'],'section'=>ucfirst($meta['group']),'module'=>$module,'meta'=>$meta,'rows'=>$q->fetchAll(),'total'=>$total,'page'=>$page,'search'=>$search,'edit'=>$edit,'error'=>$error,'searchOptions'=>$searchOptions,'showForm'=>$edit || isset($_GET['new']),'departments'=>$db->query('SELECT kd_bagian,nama_bagian FROM bagian ORDER BY kd_bagian')->fetchAll(),'employees'=>(new PayrollRepository())->employeeOptions()]);
    }

    /** @return array{string, string} Flash type and message. */
    private function deleteEmployee(PDO $db, array $employee): array
    {
        $id = (int)$employee['id'];
        $query = $db->prepare('SELECT id,role,is_active FROM app_users WHERE employee_id=? FOR UPDATE');
        $query->execute([$id]);
        $account = $query->fetch();
        if ($account && $account['role'] !== 'karyawan') {
            throw new \InvalidArgumentException('Data pegawai terhubung ke akun pengelola. Hubungi pengelola aplikasi.');
        }

        // A payroll or component writer must lock this employee before inserting a reference.
        foreach (['penghasilan','tunj_jam','tunj_lain','p_anak','p_bjbs','p_bank','p_lunak','p_lain','tabungan'] as $table) {
            $query = $db->prepare("SELECT 1 FROM `$table` WHERE nip=? LIMIT 1 FOR SHARE");
            $query->execute([$employee['nip']]);
            if ($query->fetchColumn() === false) continue;

            $reason = 'Data karyawan dipertahankan karena memiliki transaksi atau komponen gaji.';
            if (!$account) return ['warning', $reason.' Karyawan ini belum memiliki akun.'];
            if (!(int)$account['is_active']) return ['warning', $reason.' Akun sudah nonaktif.'];

            $accountId = (int)$account['id'];
            $previous = (new EmployeeAccounts($db))->setActive($accountId,false);
            $this->audit('employee_account_status','app_users',(string)$accountId,
                ['is_active'=>$previous],['is_active'=>0,'reason'=>'employee_has_payroll_data']);
            return ['success', $reason.' Akses akun telah dinonaktifkan.'];
        }

        if ($account) {
            $db->prepare("DELETE FROM app_users WHERE id=? AND employee_id=? AND role='karyawan'")
                ->execute([$account['id'],$id]);
            $this->audit('delete_employee_account','app_users',(string)$account['id'],
                ['employee_id'=>$id,'is_active'=>(int)$account['is_active']]);
        }
        $db->prepare('DELETE FROM karyawan WHERE id=?')->execute([$id]);
        $this->audit('delete','karyawan',(string)$id,array_diff_key($employee, MasterModules::EMPLOYEE_DETAIL_LENGTHS));
        return ['success', $account ? 'Data karyawan dan akun berhasil dihapus.' : 'Data karyawan berhasil dihapus.'];
    }

    public function consumption(): void
    {
        $db = Database::connection();
        $departmentQuery = 'SELECT kd_bagian,nama_bagian FROM bagian ORDER BY kd_bagian';
        $error = null;
        $submitted = null;
        $departmentInput = ['department'=>'', 'rate'=>''];

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->validateCsrf();
            $rate = $_POST['rate'] ?? null;
            $selected = $_POST['departments'] ?? [];
            $department = $_POST['department'] ?? null;
            $action = $_POST['action'] ?? 'save_policy';
            if ($action === 'complete_department_rate') {
                $departmentInput = ['department'=>is_string($department) ? $department : '', 'rate'=>is_string($rate) ? $rate : ''];
            } else {
                $submitted = ['rate'=>is_string($rate) ? $rate : '', 'departments'=>array_values(array_filter((array)$selected, 'is_string'))];
            }
            $db->beginTransaction();
            try {
                $codes = $db->query($departmentQuery . ' FOR UPDATE')->fetchAll(\PDO::FETCH_COLUMN);
                if (!is_string($rate) || !preg_match('/^[0-9]{1,18}$/D', $rate)) {
                    throw new \InvalidArgumentException('Masukkan tarif konsumsi dalam rupiah, maksimal 18 digit.');
                }
                $previous = ConsumptionPolicy::load($db, true);
                $rate = bcadd($rate, '0', 0);
                if ($action === 'complete_department_rate') {
                    if ($previous !== null) throw new \InvalidArgumentException('Tarif konsumsi terpusat sudah aktif.');
                    if (!is_string($department) || !in_array($department, $codes, true)) {
                        throw new \InvalidArgumentException('Pilih bagian yang tersedia di daftar.');
                    }
                    $this->completeConsumptionRate($db, $department, $rate);
                } elseif ($action === 'save_policy') {
                    if (!is_array($selected) || array_filter($selected, 'is_string') !== $selected || array_diff($selected, $codes)) {
                        throw new \InvalidArgumentException('Pilih bagian yang tersedia di daftar.');
                    }
                    $next = ['rate'=>$rate, 'departments'=>array_values(array_intersect($codes, $selected))];
                    if ($previous !== $next) {
                        ConsumptionPolicy::save($db, $next);
                        $this->audit('update', 'app_settings', ConsumptionPolicy::KEY, $previous, $next);
                    }
                } else {
                    throw new \InvalidArgumentException('Tindakan pengaturan tarif tidak dikenal.');
                }
                $db->commit();
                flash('success', 'Tarif konsumsi sudah disimpan.');
                redirect('/master/tunj_konsumsi');
            } catch (\Throwable $exception) {
                if ($db->inTransaction()) $db->rollBack();
                if (!$exception instanceof \InvalidArgumentException) throw $exception;
                $error = $exception->getMessage();
            }
        }

        $policy = ConsumptionPolicy::load($db);
        $rates = $policy === null
            ? $db->query('SELECT b.kd_bagian,b.nama_bagian,t.jumlah FROM bagian b LEFT JOIN tunj_konsumsi t ON t.kd_bagian=b.kd_bagian ORDER BY b.kd_bagian')->fetchAll()
            : [];
        $this->view('consumption', [
            'title' => 'Data Konsumsi',
            'section' => 'Master',
            'error' => $error,
            'form' => $submitted ?? $policy ?? ['rate' => '', 'departments' => []],
            'departmentForm' => $departmentInput,
            'departments' => $db->query($departmentQuery)->fetchAll(),
            'legacyRates' => $rates,
            'missingRates' => array_filter($rates, static fn(array $row): bool => $row['jumlah'] === null),
        ]);
    }

    private function completeConsumptionRate(PDO $db, string $department, string $rate): void
    {
        $statement = $db->prepare('SELECT * FROM tunj_konsumsi WHERE kd_bagian=? FOR UPDATE');
        $statement->execute([$department]);
        $before = $statement->fetch();
        if ($before && $before['jumlah'] !== null) {
            if ((string)$before['jumlah'] === $rate) return;
            throw new \InvalidArgumentException('Bagian ini sudah memiliki tarif. Muat ulang Data Konsumsi.');
        }
        if ($before) {
            $id = (string)$before['id'];
            $db->prepare('UPDATE tunj_konsumsi SET jumlah=? WHERE id=?')->execute([$rate, $id]);
        } else {
            $db->prepare('INSERT INTO tunj_konsumsi(kd_bagian,jumlah) VALUES(?,?)')->execute([$department, $rate]);
            $id = $db->lastInsertId();
        }
        $this->audit($before ? 'update' : 'create', 'tunj_konsumsi', $id, $before ?: null, ['kd_bagian'=>$department, 'jumlah'=>$rate]);
    }

    private function find(array $meta,int $id): array|false {if(!isset($meta['table']))throw new \InvalidArgumentException('Modul tidak valid.');$table=$meta['table'];$q=Database::connection()->prepare("SELECT * FROM `$table` WHERE id=? FOR UPDATE");$q->execute([$id]);return $q->fetch();}
}
