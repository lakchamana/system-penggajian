<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
use App\Core\{BackupAccess,Database,Portal};
use App\Controllers\{AuthController,BackupController,DashboardController,MasterController,PayrollController,ReportController,EmployeeController,EmployeeAccountController};
$path=app_request_path();
$method=$_SERVER['REQUEST_METHOD']??'GET';
$portal = Portal::forPath($path);
if ($portal === null) {
    http_response_code(404);
    $errorMessage = 'Halaman yang Anda cari tidak ditemukan.';
    require __DIR__.'/app/Views/error.php';
    exit;
}
$adminIps = $_ENV['ADMIN_ALLOWED_IPS'] ?? getenv('ADMIN_ALLOWED_IPS');
if (!$portal->allowsAddress((string)$adminIps, $_SERVER['REMOTE_ADDR'] ?? '')) {
    $errorMessage = 'Akses admin tidak diizinkan dari perangkat ini.';
    if (expects_json()) json_response(['error'=>$errorMessage], 403);
    http_response_code(403);
    require __DIR__.'/app/Views/error.php';
    exit;
}
if ($path === '/' || $path === '/login' || $path === '/karyawan') {
    if ($method === 'GET') redirect(Portal::Employee->loginPath());
    http_response_code(405);
    header('Allow: GET');
    exit;
}
if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
$portal->startSession();
if (in_array($path, ['/backup/progres', '/api/backup/progres'], true)) {
    (new BackupController())->progress($path === '/api/backup/progres');
    exit;
}
try {
    $generation = BackupAccess::enter();
} catch (Throwable $error) {
    error_log('Akses Penggajian tertunda: ' . $error->getMessage());
    $errorMessage = 'Database sedang dalam pemeliharaan. Coba kembali setelah proses selesai.';
    header('Retry-After: 30');
    if (expects_json()) json_response(['error'=>$errorMessage], 503);
    http_response_code(503);
    require __DIR__.'/app/Views/error.php';
    exit;
}
if (isset($_SESSION['user']) && ($_SESSION['backup_generation'] ?? '0') !== $generation) {
    $_SESSION = [];
    session_regenerate_id(true);
}
$_SESSION['backup_generation'] = $generation;
if($path==='/setup' || $path==='/admin/setup'){(new AuthController())->setup();exit;}
if($path===$portal->loginPath()){(new AuthController())->login($portal);exit;}
if($path==='/forgot-password' || $path==='/admin/forgot-password'){(new AuthController())->forgotPassword();exit;}
if($path==='/reset-password' || $path==='/admin/reset-password'){(new AuthController())->resetPassword();exit;}
if(empty($_SESSION['user'])){if(expects_json())json_response(['error'=>'Silakan masuk kembali.'],401);redirect($portal->loginPath());}
$q=Database::connection()->prepare('SELECT u.*,k.nip,k.nama AS employee_name FROM app_users u LEFT JOIN karyawan k ON k.id=u.employee_id WHERE u.id=?');$q->execute([$_SESSION['user']['id']]);$user=$q->fetch();
if(!$user || !$user['is_active'] || $user['role']!==$portal->value || (int)$user['session_version']!==(int)$_SESSION['user']['session_version'] || ($portal===Portal::Employee && ($user['nip']===null || $user['username']!==$user['nip']))){$_SESSION=[];if(expects_json())json_response(['error'=>'Sesi berakhir. Silakan masuk kembali.'],401);redirect($portal->loginPath());}
$_SESSION['user']=account_session($user);
unset($user);
if($path===$portal->logoutPath() && $method==='POST'){(new AuthController())->logout($portal);exit;}
if($portal===Portal::Employee){
    if($path==='/karyawan/ubah-password'){(new EmployeeController())->password();exit;}
    if($path==='/karyawan/slip' && $method==='GET'){(new EmployeeController())->index();exit;}
    if($path==='/karyawan/slip/pdf' && $method==='GET'){(new EmployeeController())->pdf();exit;}
    if($path==='/karyawan/slip/detail' && $method==='GET'){(new EmployeeController())->detail();exit;}
    if(expects_json())json_response(['error'=>'Anda tidak memiliki akses ke halaman ini.'],403);
    http_response_code(403);$errorMessage='Halaman ini hanya dapat diakses superadmin.';require __DIR__.'/app/Views/error.php';exit;
}
if($path==='/akun-karyawan'){(new EmployeeAccountController())->index();exit;}
if($path==='/akun-karyawan/password' && $method==='POST'){(new EmployeeAccountController())->reveal();exit;}
if($path==='/profil'){(new AuthController())->profile();exit;}
if($path==='/admin'){(new DashboardController())->index();exit;}
if($path==='/migrasi'){(new DashboardController())->migration();exit;}
if($path==='/arsip'){(new DashboardController())->archive();exit;}
if($path==='/backup'){(new BackupController())->index();exit;}
if($path==='/backup/unduh'){(new BackupController())->download();exit;}
if($path==='/master/tunj_konsumsi'){(new MasterController())->consumption();exit;}
if(preg_match('~^/master/([a-z_]+)$~',$path,$m) && isset(App\Domain\MasterModules::all()[$m[1]])){(new MasterController())->index($m[1]);exit;}
if($path==='/transaksi'){(new PayrollController())->index();exit;}
if($path==='/transaksi/form'){(new PayrollController())->form();exit;}
if($path==='/api/karyawan'){(new PayrollController())->employees();exit;}
if($path==='/api/bagian'){(new PayrollController())->departments();exit;}
if($path==='/api/hitung' && $method==='POST'){(new PayrollController())->calculate();exit;}
if($path==='/laporan'){(new ReportController())->index();exit;}
http_response_code(404);$errorMessage='Halaman yang Anda cari tidak ditemukan.';require __DIR__.'/app/Views/error.php';
