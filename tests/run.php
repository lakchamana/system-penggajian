<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
use App\Services\{PayrollCalculator,PayrollRepository,LegacyMigration,LegacyMigrationTrace};
set_exception_handler(static function(Throwable $error): void { fwrite(STDERR,$error->getMessage().PHP_EOL);exit(1); });
use App\Domain\PayrollFields;
use App\Core\Database;
$checks=0;
function check(bool $condition,string $label): void {global $checks;if(!$condition)throw new RuntimeException('FAIL: '.$label);$checks++;}
$calculator=new PayrollCalculator();
check(count(PayrollFields::columns())===32,'32 legacy fields covered');
check(count(array_unique(PayrollFields::columns()))===32,'No duplicate field mappings');
check(money('999999999999999999')==='Rp 999.999.999.999.999.999','18 digit money without float precision loss');
foreach(['0.5'=>'1','1.5'=>'2','2.49'=>'2','-0.5'=>'-1','-1.5'=>'-2','0'=>'0'] as $value=>$expected)check(PayrollCalculator::round((string)$value)===$expected,'SQL numeric rounding '.$value);
$base=array_fill_keys(array_keys(PayrollFields::numeric()),'0');$base['hefektif']='21';$base['hmasuk']='21';$base['gapok']='1000000';$base['cash_bon']='250000';$base['plain']='50000';$base['lain1']='100000';
$r=$calculator->fromInput($base);check($r['tpenghasilan']==='1100000'&&$r['tpotongan']==='300000'&&$r['tbersih']==='800000','Gross deductions and net together');
$invalid=$base;$invalid['hmasuk']='22';try{$calculator->fromInput($invalid);check(false,'Invalid attendance rejected');}catch(InvalidArgumentException){check(true,'Invalid attendance rejected');}
$invalid=$base;$invalid['gapok']='1e10';try{$calculator->fromInput($invalid);check(false,'Scientific notation rejected');}catch(InvalidArgumentException){check(true,'Scientific notation rejected');}
$file=$argv[1]??BASE_PATH.'/storage/legacy/export.json';
if(!is_file($file)){
    $files=glob(BASE_PATH.'/storage/legacy/*/*/export.json')?:[];
    usort($files,static fn($a,$b)=>filemtime($b)<=>filemtime($a));
    $file=$files[0]??'';
}
if(!is_file($file))throw new RuntimeException('Ekspor lokal belum tersedia. Jalankan migrasi otomatis atau berikan path ekspor sebagai argumen.');
$export=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
$source=[];foreach($export['tables'] as $t)$source[strtolower($t['schema'].'.'.$t['name'])]=$t;
check(isset($source['dbo.penghasilan']),'Payroll source table available');
$db=Database::connection();
$summary=(new LegacyMigration($db))->run($export,false);
$excluded = [];
$sourceReasons = [];
foreach ($summary['exceptions'] as $issue) {
    $table = $issue['table'];
    $ordinal = $issue['source_ordinal'];
    $code = $issue['code'];
    check(LegacyMigrationTrace::isSourceException($code) && $ordinal !== null && isset($source[$table]['rows'][$ordinal - 1]),
        'Unexpected reconciliation finding '.$code.' in '.$table);
    $excluded[$table][$ordinal] = true;
    $sourceReasons[$code] = ($sourceReasons[$code] ?? 0) + 1;
}
$excludedCount = array_sum(array_map('count', $excluded));
check($summary['status'] === ($excludedCount ? 'needs_attention' : 'verified'), 'Reconciliation status agrees with source exceptions');
check($summary['tables']===count($source),'Every source table classified');
check($summary['rows']===array_sum(array_column($export['tables'],'row_count')),'All source rows archived');
foreach ($summary['table_details'] as $table) {
    $tableName = strtolower($table['table']);
    check($table['archive_verified'], 'Archive checksum for '.$tableName);
    if ($table['operational']) {
        check($table['matched'] + count($excluded[$tableName] ?? []) === $table['rows'], 'All operational rows accounted for in '.$tableName);
    }
}
$ids = [];
foreach ($summary['mapped_rows'] as $row) {
    if ($row['target_table'] === 'penghasilan' && $row['outcome'] === 'matched') $ids[]=$row['target_id'];
}
$payrollRows = array_filter($source['dbo.penghasilan']['rows'], static fn(int $index): bool =>
    !isset($excluded['dbo.penghasilan'][$index + 1]), ARRAY_FILTER_USE_KEY);
check(count($ids) === count($payrollRows) && count($ids) === count(array_unique($ids)), 'Every eligible payroll row matched once');
$db->exec('SET TRANSACTION READ ONLY');
$db->beginTransaction();
try {
    $sums = array_fill_keys(array_keys(PayrollFields::TOTALS), '0');
    $matchedCount = 0;
    foreach (array_chunk($ids, 1000) as $batch) {
        $q=$db->prepare('SELECT calculation_version,tpenghasilan,tpotongan,tbersih FROM penghasilan WHERE id IN ('.implode(',', array_fill(0,count($batch),'?')).')');
        $q->execute($batch);
        foreach ($q as $row) {
            check($row['calculation_version'] === 'legacy_v1', 'Matched historical transaction retains legacy_v1');
            foreach ($sums as $field => $amount) $sums[$field] = bcadd($amount, (string)($row[$field] ?? '0'), 0);
            $matchedCount++;
        }
    }
    check($matchedCount === count($ids), 'Matched transactions remain available');
    foreach ($sums as $field => $actual) {
        $expected = '0';
        foreach ($payrollRows as $row) {
            $values = array_change_key_case($row, CASE_LOWER);
            $expected = bcadd($expected, (string)($values[$field] ?? '0'), 0);
        }
        check($actual === $expected, 'Matched source aggregate '.$field);
    }
    $last=(new PayrollRepository())->period();
    $latest=$db->query("SELECT CAST(bulan AS UNSIGNED) AS month,CAST(tahun AS UNSIGNED) AS year FROM penghasilan WHERE bulan REGEXP '^[0-9]+$' AND tahun REGEXP '^[0-9]+$' ORDER BY CAST(tahun AS UNSIGNED) DESC,CAST(bulan AS UNSIGNED) DESC LIMIT 1")->fetch();
    if($latest)check($last['bulan']===(int)$latest['month']&&$last['tahun']===(int)$latest['year'],'Default period follows actual latest transaction');
    $archiveChecks = 0;
    foreach ($db->query('SELECT payload,row_sha256 FROM legacy_records') as $row) {
        check(hash_equals($row['row_sha256'],hash('sha256',$row['payload'])), 'Archived row checksum');
        $archiveChecks++;
    }
    check($archiveChecks === $summary['rows'], 'Archived row count agrees with source');
} finally {
    $db->rollBack();
}
$referenceCount = $summary['rows'] - $summary['operational_rows'] - $excludedCount;
echo "PASS: $checks checks; $archiveChecks archive rows, ".$summary['operational_rows']." matched operational rows (".count($ids)." payroll), $referenceCount archive references, $excludedCount source exceptions.\n";
if ($sourceReasons) echo json_encode($sourceReasons, JSON_THROW_ON_ERROR).PHP_EOL;
echo 'Reconciliation status: '.$summary['status'].'; compared operational values: '.$summary['value_comparisons'].PHP_EOL;
