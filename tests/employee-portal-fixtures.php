<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$database=$argv[1]??'';$command=$argv[2]??'create';
if(!preg_match('/^penggajian_employee_test_[a-f0-9]{8}$/D',$database)){fwrite(STDERR,"Nama database uji tidak valid.\n");exit(1);}
$_ENV['DB_DATABASE']=$database;
$_ENV['EMPLOYEE_PASSWORD_KEY']=base64_encode(hash('sha256','employee-portal-synthetic-test-key',true));
$_ENV['EMPLOYEE_INITIAL_PASSWORD']='Mutiara@2026!';
require dirname(__DIR__).'/app/bootstrap.php';
use App\Core\Database;
use App\Services\{AuthSchema,EmployeeAccounts,EmployeePasswordVault};
try {
    $server=Database::connection(false);
    if($command==='create'){
        $q=$server->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name=?');$q->execute([$database]);
        if($q->fetchColumn())throw new RuntimeException('Database uji sudah ada; tidak ditimpa.');
        $server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");$db=Database::connection();
        // Start with the old account schema and an existing administrator.
        $db->exec('CREATE TABLE app_users(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,username VARCHAR(50) NOT NULL UNIQUE,name VARCHAR(150) NOT NULL,password_hash VARCHAR(255) NOT NULL,session_version INT UNSIGNED NOT NULL DEFAULT 1,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
        $db->prepare('INSERT INTO app_users(username,name,password_hash) VALUES(?,?,?)')->execute(['qa_employee_admin','QA Superadmin',password_hash('Qa!Portal-2026-Admin',PASSWORD_DEFAULT)]);
        ob_start();require BASE_PATH.'/scripts/install.php';require BASE_PATH.'/scripts/seed-employee-portal.php';require BASE_PATH.'/scripts/seed-employee-portal.php';ob_end_clean();
        AuthSchema::migrate($db);
        if($db->query("SELECT role FROM app_users WHERE username='qa_employee_admin'")->fetchColumn()!=='superadmin')throw new RuntimeException('Migrasi akun lama gagal.');
        $db->exec("INSERT INTO app_settings(setting_key,setting_value) VALUES('employee_portal_test_fixture','1')");
        $db->exec("INSERT INTO karyawan(nip,nama,kd_bagian,gapok) VALUES('00042','QA Karyawan Baru','DMY',3500000)");
        // A later payroll belonging to another account must not select the first account's period.
        $db->exec("INSERT INTO penghasilan(nip,bulan,tahun,gapok,tpenghasilan,tpotongan,tbersih,hefektif,hmasuk) VALUES('DUMMY002','11','2026',3500000,3500000,0,3500000,22,22)");
    } else {
        $db=Database::connection();
        if($db->query("SELECT setting_value FROM app_settings WHERE setting_key='employee_portal_test_fixture'")->fetchColumn()!=='1')throw new RuntimeException('Identitas database uji tidak sesuai.');
    }
    switch($command){
        case 'create':
        case 'status':
            $fingerprints=[];
            foreach($db->query('SELECT * FROM app_users ORDER BY id')->fetchAll() as $account)$fingerprints[$account['id']]=hash('sha256',json_encode($account,JSON_THROW_ON_ERROR));
            echo json_encode(['current_month'=>(int)date('n'),'current_year'=>(int)date('Y'),'accounts'=>$db->query('SELECT id,username,role,employee_id,is_active,must_change_password,session_version FROM app_users ORDER BY id')->fetchAll(),'account_fingerprints'=>$fingerprints,'employees'=>$db->query('SELECT * FROM karyawan ORDER BY id')->fetchAll(),'creation_audit'=>$db->query("SELECT action,entity,record_key FROM audit_log WHERE action='create_employee_account' OR (action='create' AND entity='karyawan') ORDER BY id")->fetchAll(),'slips'=>$db->query('SELECT id,nip,bulan,tahun FROM penghasilan ORDER BY id')->fetchAll(),'new_employee_id'=>$db->query("SELECT id FROM karyawan WHERE nip='00042'")->fetchColumn(),'reveal_audit'=>(int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action='view_employee_password'")->fetchColumn()],JSON_THROW_ON_ERROR);break;
        case 'cleanup':$server->exec("DROP DATABASE `$database`");break;
        case 'temporary_onboarding':
            $db->exec("INSERT INTO karyawan(nip,nama,kd_bagian,gapok) VALUES('QATEMP','QA Password Sementara','DMY',1000000)");
            $id=(new EmployeeAccounts($db))->create((int)$db->lastInsertId());
            // A backup may still contain the former forced-change flag.
            $db->prepare('UPDATE app_users SET must_change_password=2 WHERE id=?')->execute([$id]);
            $db->exec("INSERT INTO penghasilan(nip,bulan,tahun,gapok,tpenghasilan,tpotongan,tbersih) VALUES('QATEMP','11','2026',1000000,1000000,0,1000000)");
            echo json_encode(['account_id'=>$id,'slip_id'=>(int)$db->lastInsertId()],JSON_THROW_ON_ERROR);
            break;
        case 'username_collision':
            $db->prepare("INSERT INTO app_users(username,name,password_hash,role) VALUES('QACOLLISION','QA Collision',?,'superadmin')")->execute([password_hash('Qa!Synthetic-Collision',PASSWORD_DEFAULT)]);break;
        case 'fail_account_audit':
            $db->exec("CREATE TRIGGER qa_fail_account_audit BEFORE INSERT ON audit_log FOR EACH ROW BEGIN IF NEW.action='create_employee_account' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic account audit failure'; END IF; END");break;
        case 'restore_account_audit':$db->exec('DROP TRIGGER qa_fail_account_audit');break;
        case 'fail_delete_audit':
            $db->exec("CREATE TRIGGER qa_fail_delete_audit BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
                IF (NEW.action='delete' AND NEW.entity='karyawan')
                    OR (NEW.action='employee_account_status' AND JSON_EXTRACT(NEW.after_data,'$.reason') IS NOT NULL)
                THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic employee removal audit failure'; END IF;
            END");
            break;
        case 'restore_delete_audit':$db->exec('DROP TRIGGER qa_fail_delete_audit');break;
        case 'deletion_setup':
        case 'deletion_state':
        case 'deletion_lock':
            $nip=$argv[3]??'';
            if(!preg_match('/^QADEL[1-9]$/D',$nip))throw new RuntimeException('NIP penghapusan uji tidak valid.');
            $query=static function(string $sql)use($db,$nip): PDOStatement {
                $statement=$db->prepare($sql);
                $statement->execute([$nip]);
                return $statement;
            };
            $mode=$argv[4]??'';
            if($command==='deletion_setup'){
                switch($mode){
                    case 'legacy':
                        $query("INSERT INTO karyawan(nip,nama,kd_bagian) VALUES(?,'QA Pegawai Lama','DMY')");
                        break;
                    case 'payroll':
                        $query("INSERT INTO penghasilan(nip,bulan,tahun,gapok,tpenghasilan,tbersih) VALUES(?,'09','2026',3250000,3250000,3250000)");
                        break;
                    case 'component':
                        $query('INSERT INTO p_anak(nip,jumlah) VALUES(?,0)');
                        break;
                    case 'token':
                        $query('INSERT INTO password_reset_tokens(user_id,token_hash,expires_at)
                            SELECT id,SHA2(username,256),DATE_ADD(NOW(),INTERVAL 30 MINUTE) FROM app_users WHERE username=?');
                        break;
                    default:throw new RuntimeException('Persiapan hapus uji tidak dikenal.');
                }
            } elseif($command==='deletion_state'){
                echo json_encode([
                    'employee'=>$query('SELECT id,nip,nama FROM karyawan WHERE nip=?')->fetch(),
                    'account'=>$query('SELECT id,is_active,session_version FROM app_users WHERE username=?')->fetch(),
                    'tokens'=>(int)$db->query('SELECT COUNT(*) FROM password_reset_tokens')->fetchColumn(),
                    'payroll'=>$query('SELECT * FROM penghasilan WHERE nip=?')->fetchAll(),
                    'components'=>$query('SELECT * FROM p_anak WHERE nip=?')->fetchAll(),
                    'audit'=>$db->query("SELECT action,entity,record_key,before_data,after_data FROM audit_log
                        WHERE action IN ('delete','delete_employee_account','employee_account_status') ORDER BY id")->fetchAll(),
                ],JSON_THROW_ON_ERROR);
            } else {
                $db->beginTransaction();
                if($mode==='component'){
                    $query('SELECT id FROM karyawan WHERE nip=? FOR SHARE')->fetchColumn();
                    $query('INSERT INTO p_anak(nip,jumlah) VALUES(?,0)');
                }elseif($mode==='delete'){
                    $query('SELECT id FROM karyawan WHERE nip=? FOR UPDATE')->fetchColumn();
                    $query("DELETE FROM app_users WHERE role='karyawan' AND username=?");
                    $query('DELETE FROM karyawan WHERE nip=?');
                }else throw new RuntimeException('Jenis kunci uji tidak dikenal.');
                echo "ready\n";
                fflush(STDOUT);
                if(trim((string)fgets(STDIN))==='commit')$db->commit();
                else $db->rollBack();
            }
            break;
        case 'invalidate_admin':$db->exec("UPDATE app_users SET session_version=session_version+1 WHERE username='qa_employee_admin'");break;
        case 'officers':
            $db->exec("INSERT INTO app_users(username,name,password_hash,role) VALUES('qa_payslip_admin','Admin QA Kedua','unused','superadmin')");
            $second=(int)$db->lastInsertId();
            $first=(int)$db->query("SELECT id FROM app_users WHERE username='qa_employee_admin'")->fetchColumn();
            $existing=(int)$db->query("SELECT id FROM penghasilan WHERE nip='DUMMY001' AND bulan='10' AND tahun='2026'")->fetchColumn();
            if(!$existing)throw new RuntimeException('Slip historis uji tidak ditemukan.');
            $resolver=new App\Services\PayslipOfficers($db);
            $requireName=static function(int $id,string $expected)use($resolver):void{
                if(($resolver->forRows([['id'=>$id]])[$id]??null)!==$expected)throw new RuntimeException('Nama petugas tidak sesuai: '.$expected);
            };
            foreach(['qa_payslip_admin'=>'Admin QA Kedua','DUMMY001'=>'QA Superadmin','missing'=>'QA Superadmin',''=>'QA Superadmin'] as $username=>$name){
                $_ENV['PAYSLIP_ADMIN_USERNAME']=$username;
                $requireName($existing,$name);
            }
            $oldAudit=$db->prepare("INSERT INTO audit_log(user_id,action,entity,record_key) VALUES(?,'create','penghasilan',?)");
            $oldAudit->execute([$second,(string)$existing]);
            $oldAuditId=$db->lastInsertId();
            $requireName($existing,'Admin QA Kedua');
            $db->prepare('DELETE FROM audit_log WHERE id=?')->execute([$oldAuditId]);

            $db->exec("UPDATE karyawan SET t_jabatan=0,t_harian=30000,t_lembur=25000 WHERE nip='DUMMY001'");
            App\Services\ConsumptionPolicy::save($db,['rate'=>'0','departments'=>[]]);
            $input=['nip'=>'DUMMY001','bagian'=>'DMY','bulan'=>'5','tahun'=>'2027','hefektif'=>'22','hmasuk'=>'22'];
            $workflow=new App\Services\PayrollWorkflow();
            $_SESSION=['user'=>['id'=>$first,'name'=>'QA Superadmin','role'=>'superadmin']];
            $id=$workflow->save($input)['saved'];
            if(!$id)throw new RuntimeException('Pembuatan slip uji gagal.');
            $requireName($id,'QA Superadmin');
            $_SESSION['user']=['id'=>$second,'name'=>'Admin QA Kedua','role'=>'superadmin'];
            $input+=['id'=>$id];
            $workflow->save($input);
            $requireName($id,'QA Superadmin');
            $input['hmasuk']='21';$input['hijin']='1';
            $preview=$workflow->preview($input);
            $saved=$workflow->save($input+['confirmation_token'=>$preview['confirmation_token'],'warnings_accepted'=>'1']);
            if($saved['saved']!==$id)throw new RuntimeException('Perubahan slip uji gagal.');
            $requireName($id,'Admin QA Kedua');
            $db->exec("UPDATE app_users SET name='Admin QA Setelah Ganti Nama' WHERE username='qa_payslip_admin'");
            $requireName($id,'Admin QA Kedua');
            $db->exec("UPDATE app_users SET is_active=0 WHERE role='superadmin'");
            if($resolver->forRows([['id'=>$existing]])!==null)throw new RuntimeException('Slip tanpa petugas seharusnya belum tersedia.');
            $requireName($id,'Admin QA Kedua');
            $db->exec("UPDATE app_users SET is_active=1 WHERE role='superadmin'");
            echo json_encode(['name'=>'Admin QA Kedua','fallback'=>'Admin QA Setelah Ganti Nama'],JSON_THROW_ON_ERROR);break;
        case 'extremes':
            $numbers=array_fill_keys(array_keys(App\Domain\PayrollFields::numeric()),'0');
            foreach(App\Domain\PayrollFields::INCOME as $field=>$label)$numbers[$field]='12345678901234567';
            foreach(App\Domain\PayrollFields::DEDUCTIONS as $field=>$label)$numbers[$field]='1000000000000001';
            $numbers['gapok']='700000000000000000';$numbers['hefektif']='22';$numbers['hmasuk']='22';
            $numbers=(new App\Services\PayrollCalculator())->totals($numbers);
            $name=str_repeat('Nama Karyawan Sangat Panjang ',5);$department=str_repeat('Bagian Pengujian ',5);
            $record=['nip'=>'DUMMY001','bulan'=>'01','tahun'=>'2027',...$numbers,'source'=>'manual','employee_name'=>$name,'department_code'=>'DMY','department_name'=>$department];
            $columns=implode('`,`',array_keys($record));$marks=implode(',',array_fill(0,count($record),'?'));
            $db->prepare("INSERT INTO penghasilan(`$columns`) VALUES($marks)")->execute(array_values($record));
            echo json_encode(['id'=>(int)$db->lastInsertId(),'name'=>$name,'department'=>$department,'numbers'=>$numbers],JSON_THROW_ON_ERROR);break;
        case 'batch-slip':
            $insert=$db->prepare("INSERT INTO penghasilan(nip,bulan,tahun,gapok,tpenghasilan,tbersih,employee_name,department_code,department_name)
                SELECT nip,'06','2027',?,?,?,nama,kd_bagian,'Bagian Dummy' FROM karyawan WHERE nip='DUMMY001'");
            foreach (['100000','200000'] as $amount) $insert->execute([$amount,$amount,$amount]);
            break;
        case 'seed':ob_start();require BASE_PATH.'/scripts/seed-employee-portal.php';ob_end_clean();echo 'Seeder idempoten.';break;
        case 'corrupt':
            $value=$db->query("SELECT password_encrypted FROM app_users WHERE username='DUMMY001'")->fetchColumn();
            $db->prepare("INSERT INTO app_settings(setting_key,setting_value) VALUES('qa_encrypted_backup',?)")->execute([$value]);
            $db->exec("UPDATE app_users SET password_encrypted='corrupted' WHERE username='DUMMY001'");break;
        case 'restore':
            $value=$db->query("SELECT setting_value FROM app_settings WHERE setting_key='qa_encrypted_backup'")->fetchColumn();
            $db->prepare("UPDATE app_users SET password_encrypted=? WHERE username='DUMMY001'")->execute([$value]);$db->exec("DELETE FROM app_settings WHERE setting_key='qa_encrypted_backup'");break;
        case 'unit':
            $vault=new EmployeePasswordVault();$key=$_ENV['EMPLOYEE_PASSWORD_KEY'];$first=$vault->encrypt(2,'Qa!Employee-Unit-Password');$second=$vault->encrypt(2,'Qa!Employee-Unit-Password');
            if($first===$second || $vault->decrypt(2,$first)!=='Qa!Employee-Unit-Password')throw new RuntimeException('Enkripsi atau nonce gagal.');
            $mustFail=static function(callable $fn):void{try{$fn();}catch(RuntimeException $e){return;}throw new LogicException('Operasi seharusnya ditolak.');};
            $mustFail(fn()=>$vault->decrypt(3,$first));$mustFail(fn()=>$vault->decrypt(2,'bad-envelope'));
            $_ENV['EMPLOYEE_PASSWORD_KEY']=base64_encode(random_bytes(32));$mustFail(fn()=>$vault->decrypt(2,$first));
            $_ENV['EMPLOYEE_PASSWORD_KEY']='';$mustFail(fn()=>$vault->encrypt(2,'Qa!Employee-Unit-Password'));
            $before=$db->query("SELECT * FROM app_users WHERE username='DUMMY001'")->fetch();
            $service=new EmployeeAccounts($db);$mustFail(fn()=>$service->changePassword((int)$before['id'],1,'Mutiara@2026!','Qa!Employee-Unit-New','Qa!Employee-Unit-New'));
            if($db->query("SELECT * FROM app_users WHERE username='DUMMY001'")->fetch()!==$before)throw new RuntimeException('Kegagalan kunci mengubah akun.');
            $newEmployee=(int)$db->query("SELECT id FROM karyawan WHERE nip='00042'")->fetchColumn();$mustFail(fn()=>$service->create($newEmployee));
            if($db->query("SELECT COUNT(*) FROM app_users WHERE username='00042'")->fetchColumn())throw new RuntimeException('Kegagalan kunci meninggalkan akun parsial.');
            $_ENV['EMPLOYEE_PASSWORD_KEY']=$key;
            $token=str_repeat('a',64);
            $db->prepare('INSERT INTO password_reset_tokens(user_id,token_hash,expires_at) VALUES(?,?,DATE_ADD(NOW(),INTERVAL 30 MINUTE))')->execute([$before['id'],hash('sha256',$token)]);
            $reset=new App\Services\PasswordReset($db,new App\Services\SmtpMailer());
            if($reset->valid($token) || $reset->reset($token,'Qa!Should-Not-Reset'))throw new RuntimeException('Token email tidak boleh memulihkan akun karyawan.');
            $db->prepare('DELETE FROM password_reset_tokens WHERE user_id=?')->execute([$before['id']]);
            // A collision must roll back the entire seed, never overwrite existing data.
            $db->exec("UPDATE karyawan SET nama='QA Konflik' WHERE nip='DUMMY003'");
            ob_start();$mustFail(static function(){require BASE_PATH.'/scripts/seed-employee-portal.php';});ob_end_clean();
            $db->exec("UPDATE karyawan SET nama='Dummy Karyawan 3' WHERE nip='DUMMY003'");
            if((int)$db->query('SELECT COUNT(*) FROM app_users')->fetchColumn()!==4)throw new RuntimeException('Seeder benturan mengubah akun.');
            echo 'Migrasi lama, enkripsi, isolasi identitas, kegagalan kunci atomik, penolakan reset email karyawan, dan benturan seeder lolos.';break;
        default:throw new RuntimeException('Perintah fixture tidak dikenal.');
    }
}catch(Throwable $exception){fwrite(STDERR,$exception->getMessage().PHP_EOL);exit(1);}
