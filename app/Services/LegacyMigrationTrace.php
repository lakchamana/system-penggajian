<?php
declare(strict_types=1);
namespace App\Services;

use App\Domain\{LegacyMapping, MasterModules, PayrollFields};
use PDO;

/** Read-only evidence for the migration page; never runs a migration on a web request. */
final class LegacyMigrationTrace
{
    private array $tables = [];
    private array $targets = [];
    private array $targetRowsById = [];
    private array $targetRowsByFirstKey = [];
    private array $ledger = [];
    private array $runs = [];
    private array $audit = [];
    private array $specifications = [];
    private array $rowIssues = [];
    private array $tableIssues = [];
    private int $uncataloguedRecords = 0;

    public function __construct(private readonly PDO $db)
    {
        $this->specifications = LegacyMapping::tables();
        $this->runs = $db->query("SELECT id,source_sha256,source_database,status,created_at,
            CASE WHEN JSON_VALID(summary) THEN JSON_REMOVE(summary,'$.mapped_rows') ELSE '{}' END AS summary
            FROM migration_runs ORDER BY id DESC LIMIT 10")->fetchAll();
        $hash = $this->runs[0]['source_sha256'] ?? '';
        if ($hash !== '') {
            $q = $db->prepare('SELECT setting_value FROM app_settings WHERE setting_key=?');
            $q->execute(['legacy_migration_state:'.$hash]);
            $this->ledger = json_decode((string)($q->fetchColumn() ?: '{}'), true) ?: [];
        }
        foreach ($db->query('SELECT entity,record_key,action FROM audit_log ORDER BY id') as $audit) {
            $this->audit[$audit['entity']][(string)$audit['record_key']] = strtolower((string)$audit['action']);
        }
        foreach ($db->query('SELECT * FROM legacy_tables ORDER BY table_name') as $table) {
            $name = strtolower($table['table_name']);
            $schema = json_decode($table['schema_data'], true) ?: [];
            $table['columns'] = [];
            foreach ($schema['columns'] ?? [] as $column) $table['columns'][strtolower($column['name'])] = $column;
            $table['specification'] = $this->specifications[$name] ?? null;
            $table['records'] = [];
            $this->tables[$name] = $table;
        }
        foreach ($db->query('SELECT table_name,source_ordinal,payload,row_sha256 FROM legacy_records ORDER BY table_name,source_ordinal') as $record) {
            $name = strtolower($record['table_name']);
            if (!isset($this->tables[$name])) {
                $this->uncataloguedRecords++;
                continue;
            }
            $decoded=json_decode($record['payload'],true);
            $record['archive_valid']=is_array($decoded) && hash_equals($record['row_sha256'],hash('sha256',$record['payload']));
            $record['canonical_digest']=hash('sha256',LegacyMigration::canonical($decoded));
            $record['values'] = array_change_key_case(is_array($decoded)?$decoded:[], CASE_LOWER);
            foreach ($this->tables[$name]['columns'] as $field => $column) {
                $value = $record['values'][$field] ?? null;
                if ($value !== null && in_array(strtolower($column['sql_type']), ['numeric','decimal','money','smallmoney','int','smallint','bigint','tinyint','bit'], true)
                    && (!is_scalar($value) || !preg_match('/^-?\d+(?:\.\d+)?$/D', (string)$value))) {
                    $record['archive_valid'] = false;
                    break;
                }
            }
            $this->tables[$name]['records'][] = $record;
        }
        $this->indexIssues();
    }

    private function indexIssues(): void
    {
        $summary = json_decode((string)($this->runs[0]['summary'] ?? '{}'), true) ?: [];
        $ordinals = [];
        $byDigest = [];
        $bySignature = [];
        foreach ($this->tables as $name => $table) {
            foreach ($table['records'] as $record) {
                $ordinal = (int)$record['source_ordinal'];
                $ordinals[$name][$ordinal] = true;
                if ($record['archive_valid']) $byDigest[$name][$record['canonical_digest']][] = $ordinal;
            }
        }
        foreach ($this->ledger['exceptions'] ?? [] as $issue) {
            if (!is_array($issue)) continue;
            $table = strtolower((string)($issue['table'] ?? ''));
            $signature = LegacyMigration::canonical([$issue['code'] ?? '', $issue['message'] ?? '']);
            $digest = $issue['source_row_hash'] ?? null;
            if ($digest === null) {
                $this->tableIssues[$table][$signature] = $issue;
                continue;
            }
            $bySignature[$table][$signature] = true;
            $matches = $byDigest[$table][$digest] ?? [];
            if (!$matches) {
                $this->tableIssues[$table]['untraceable:'.$signature.':'.$digest] = [
                    'table' => $table, 'code' => 'untraceable_exception',
                    'message' => 'Catatan rekonsiliasi tidak cocok dengan baris sumber yang terarsip.',
                ];
            }
            foreach ($matches as $ordinal) {
                $this->rowIssues[$table][$ordinal][$signature] = [...$issue, 'source_ordinal' => $ordinal];
            }
        }
        foreach ($summary['exceptions'] ?? [] as $issue) {
            if (!is_array($issue)) continue;
            $table = strtolower((string)($issue['table'] ?? ''));
            $signature = LegacyMigration::canonical([$issue['code'] ?? '', $issue['message'] ?? '']);
            $ordinal = (int)($issue['source_ordinal'] ?? 0);
            if ($ordinal && isset($bySignature[$table][$signature])) continue;
            if ($ordinal && isset($ordinals[$table][$ordinal])) {
                $this->rowIssues[$table][$ordinal][$signature] = $issue;
            } else {
                $this->tableIssues[$table][$signature] = $issue;
            }
        }
    }

    public static function isSourceException(string $code): bool
    {
        return in_array($code, ['invalid_key', 'source_orphan_reference'], true);
    }

    public function overview(?int $exceptionCutoff = null): array
    {
        $tables = [];
        $emptyCounts = ['mapped'=>0,'preserved'=>0,'problems'=>0,'archive_only'=>0,'source_exceptions'=>0,'structural_problems'=>0];
        $totals = ['source_rows'=>0, ...$emptyCounts];
        $exceptionScope = ['earlier'=>0,'in_period'=>0,'unknown'=>0];
        $unrepresentedIssues = [];
        foreach (array_diff_key($this->tableIssues, $this->tables) as $issues) {
            array_push($unrepresentedIssues, ...array_values($issues));
        }
        if ($this->runs || $this->tables) {
            foreach ($this->specifications as $source => $spec) {
                if ($spec['target'] !== null && !isset($this->tables[$source]) && empty($this->tableIssues[$source])) {
                    $unrepresentedIssues[] = ['table'=>$source, 'code'=>'missing_source_table',
                        'message'=>'Tabel operasional tidak tersedia pada inventaris sumber.'];
                }
            }
        }
        if ($this->uncataloguedRecords) {
            $unrepresentedIssues[] = ['code'=>'archive_integrity', 'message'=>'Ada baris arsip tanpa metadata tabel.'];
        }
        foreach ($this->tables as $name => $table) {
            $spec = $table['specification'];
            $target = $spec['target'] ?? null;
            $counts = $emptyCounts;
            $issues = [];
            foreach ($table['records'] as $record) {
                $trace = $this->trace($name, $record, false);
                $bucket = match ($trace['status']) {
                    'mapped'=>'mapped', 'local_changed','local_deleted'=>'preserved',
                    'archive_only','source_exception'=>'archive_only', default=>'problems'
                };
                $counts[$bucket]++;
                if ($trace['status'] === 'source_exception') {
                    $counts['source_exceptions']++;
                    if ($exceptionCutoff !== null) {
                        $scope = $this->exceptionPeriodScope($name, $trace['source'], $exceptionCutoff);
                        $exceptionScope[$scope]++;
                        if ($scope === 'earlier') continue;
                    }
                }
                $rowIssues = $trace['issues'];
                if ($bucket === 'problems') {
                    $rowIssues[] = ['code'=>$trace['status'], 'message'=>self::statusLabel($trace['status'])];
                }
                foreach ($rowIssues as $issue) {
                    $issues[] = [...$issue, 'source_ordinal'=>$trace['ordinal'], 'archive_url'=>$trace['archive_url']];
                }
            }
            $sourceRows = count($table['records']);
            $orderedDigests=array_column($table['records'],'row_sha256');$canonicalDigests=array_column($table['records'],'canonical_digest');sort($canonicalDigests,SORT_STRING);
            $canonicalHash=hash('sha256',implode("\n",$canonicalDigests));
            $ledgerHash=$this->ledger['source_tables'][$name]['sha256'] ?? $canonicalHash;
            $archiveVerified=$sourceRows===(int)$table['row_count'] && !array_filter($table['records'],static fn($record)=>!$record['archive_valid']) &&
                hash_equals($ledgerHash,$canonicalHash) &&
                (hash_equals($table['content_sha256'],hash('sha256',implode("\n",$orderedDigests))) || hash_equals($table['content_sha256'],$canonicalHash));
            $structural = array_values($this->tableIssues[$name] ?? []);
            if(!$archiveVerified)$structural[]=['code'=>'archive_integrity','message'=>'Jumlah baris atau checksum arsip berbeda. Jalankan pemeriksaan lokal terhadap backup sumber sebelum memakai arsip ini.'];
            if(!$spec && !$structural)$structural[]=['code'=>'unknown_table','message'=>'Tabel sumber belum dipetakan.'];
            if($spec){
                if (!in_array('missing_column', array_column($structural, 'code'), true)) {
                    $optional = $target ? ['id'] : [];
                    foreach(array_diff(array_keys($spec['columns']),array_keys($table['columns']),$optional) as $column)$structural[]=['code'=>'missing_source_column','message'=>"Kolom wajib $column tidak tersedia pada struktur arsip sumber."];
                }
                if (!in_array('unknown_column', array_column($structural, 'code'), true)) {
                    foreach(array_diff(array_keys($table['columns']),array_keys($spec['columns'])) as $column)$structural[]=['code'=>'unmapped_source_column','message'=>"Kolom sumber $column belum memiliki pemetaan yang terverifikasi."];
                }
            }
            $counts['structural_problems'] = count($structural);
            $status = match (true) {
                $counts['problems'] + $counts['structural_problems'] > 0 => 'problems',
                $sourceRows === 0 => 'source_empty',
                !$target => 'archive_only',
                $counts['preserved'] > 0 => 'preserved',
                $counts['source_exceptions'] > 0 => 'source_exception',
                default => 'mapped'
            };
            $tables[] = [...$table, 'records'=>[], 'target'=>$target, 'target_url'=>$target ? $this->targetUrl($target, [], '') : null,
                'status'=>$status, 'counts'=>$counts,
                'column_count'=>count($table['columns']), 'reason'=>$spec['reason'] ?? 'Tabel belum memiliki pemetaan operasional; seluruh nilai dipertahankan pada arsip.',
                'runtime_note'=>$this->runtimeNote($target),'issues'=>[...$structural, ...$issues],'archive_verified'=>$archiveVerified];
            $totals['source_rows'] += $sourceRows;
            foreach ($counts as $key=>$count) $totals[$key] += $count;
        }
        $reconciled=($this->ledger['mapping_version'] ?? null)===LegacyMapping::VERSION;
        $ledgerStatus=$this->ledger['status'] ?? null;
        if($reconciled && $ledgerStatus!=='verified' && !$totals['source_exceptions'] && !$totals['problems'] &&
            !$totals['structural_problems'] && !$totals['preserved'] && !$unrepresentedIssues) {
            $unrepresentedIssues[]=['code'=>'reconciliation_unverified','message'=>'Status rekonsiliasi belum terverifikasi. Jalankan kembali pemeriksaan lokal untuk memperbarui hasil pemeriksaan.'];
        }
        $totals['structural_problems']+=count($unrepresentedIssues);
        $employees = [];
        foreach ($this->targets('karyawan') as $employee) {
            $employees[(string)$employee['nip']] = ['nip'=>$employee['nip'],'nama'=>$employee['nama'],'kd_bagian'=>$employee['kd_bagian'],'origin'=>'local'];
        }
        foreach ($this->tables['dbo.karyawan']['records'] ?? [] as $record) {
            if (!$record['archive_valid']) continue;
            $source = $this->normalized('dbo.karyawan', $record['values']);
            $nip = (string)($source['nip'] ?? '');
            if ($nip === '') continue;
            $employees[$nip] = ['nip'=>$nip,'nama'=>$source['nama'] ?? $nip,'kd_bagian'=>$source['kd_bagian'] ?? '', 'origin'=>'source'];
        }
        $departments = [];
        foreach ($this->targets('bagian') as $department) $departments[(string)$department['kd_bagian']] = $department['nama_bagian'];
        foreach ($employees as &$employee) $employee['nama_bagian'] = $departments[(string)$employee['kd_bagian']] ?? $employee['kd_bagian'];
        unset($employee);
        uasort($employees, static fn($a,$b)=>strnatcasecmp((string)$a['nama'],(string)$b['nama']) ?: strcmp((string)$a['nip'],(string)$b['nip']));
        return ['tables'=>$tables,'totals'=>$totals,'employees'=>array_values($employees),'runs'=>$this->runs,
            'exception_scope'=>$exceptionCutoff === null ? null : $exceptionScope,
            'mapping_version'=>$this->ledger['mapping_version'] ?? null,'source_sha256'=>$this->runs[0]['source_sha256'] ?? null,
            'unrepresented_issues'=>$unrepresentedIssues,'reconciled'=>$reconciled,
            'complete'=>$totals['problems']===0 && $totals['structural_problems']===0 && $totals['preserved']===0 &&
                $reconciled && ($ledgerStatus==='verified' || ($ledgerStatus==='needs_attention' && $totals['source_exceptions']>0))];
    }

    private function exceptionPeriodScope(string $table, array $source, int $cutoff): string
    {
        $year = (string)($source['tahun'] ?? '');
        if ($table !== 'dbo.penghasilan' || !preg_match('/^[0-9]{4}$/D', $year) || (int)$year < 1900) return 'unknown';
        if ((int)$year < intdiv($cutoff, 100)) return 'earlier';

        $month = (string)($source['bulan'] ?? '');
        if (!preg_match('/^(?:0?[1-9]|1[0-2])$/D', $month)) return 'unknown';
        return (int)$year * 100 + (int)$month < $cutoff ? 'earlier' : 'in_period';
    }

    public function employee(string $nip): ?array
    {
        $sourceEmployees = $this->matching('dbo.karyawan', 'nip', $nip);
        $current = array_values(array_filter($this->targets('karyawan'), static fn($row)=>(string)$row['nip'] === $nip));
        if (!$sourceEmployees && !$current) return null;
        $employee = $sourceEmployees[0] ?? null;
        $source = $employee ? $this->normalized('dbo.karyawan',$employee['values']) : [];
        $department = (string)($source['kd_bagian'] ?? $current[0]['kd_bagian'] ?? '');
        $master = [];
        foreach (['dbo.bagian','dbo.karyawan','dbo.tunj_harian','dbo.tunj_konsumsi','dbo.tunj_lembur','dbo.tunj_infal','dbo.tunj_overtime','dbo.tunj_jam','dbo.p_anak','dbo.p_bjbs','dbo.p_lunak','dbo.p_bank','dbo.p_lain','dbo.tabungan'] as $name) {
            $table = $this->tables[$name] ?? null;
            $target = $table['specification']['target'] ?? substr($name,4);
            $key = in_array($target,['bagian','tunj_harian','tunj_konsumsi','tunj_lembur','tunj_infal','tunj_overtime'],true) ? 'kd_bagian' : 'nip';
            $value = $key === 'nip' ? $nip : $department;
            $rows = $this->matching($name,$key,$value);
            $traces = array_map(fn($record)=>$this->trace($name,$record),$rows);
            $local = array_values(array_filter($this->targets($target),static fn($row)=>(string)($row[$key] ?? '')===$value));
            $title = MasterModules::all()[$target]['title'] ?? (['tunj_konsumsi'=>'Data Konsumsi','p_bank'=>'Pinjaman Bank (histori)','p_lain'=>'Potongan Lain-lain (histori)'][$target] ?? $target);
            $status=$table === null ? 'source_absent' : ((int)$table['row_count'] === 0 ? 'source_empty' : ($rows ? 'available' : 'no_employee_row'));
            $states=array_column($traces,'status');
            if($states)$status=array_intersect($states,['problems','conflict','missing','ambiguous','invalid_archive'])?'problems':(in_array('local_deleted',$states,true)?'local_deleted':(in_array('local_changed',$states,true)?'local_changed':(in_array('source_exception',$states,true)?'source_exception':'mapped')));
            $master[] = ['name'=>$table['table_name'] ?? $name,'title'=>$title,'target'=>$target,'key'=>$key,'key_value'=>$value,'traces'=>$traces,'local_rows'=>$local,
                'status'=>$status,
                'runtime_note'=>$this->runtimeNote($target), 'archive_url'=>$table ? $this->archiveUrl($table['table_name']) : null,
                'target_url'=>$this->targetUrl($target,$local[0] ?? [],$value)];
        }
        $history = [];
        foreach ($this->matching('dbo.penghasilan','nip',$nip) as $record) {
            $trace = $this->trace('dbo.penghasilan',$record);
            $values = $trace['source'];
            $trace['period'] = ['bulan'=>$values['bulan'] ?? '', 'tahun'=>$values['tahun'] ?? ''];
            // Always show all payroll components, including absent, NULL and zero values.
            $components = [];
            foreach (PayrollFields::numeric() as $field=>$label) {
                $components[] = $trace['fields'][$field] ?? ['source_column'=>$field,'target_column'=>$field,'label'=>$label,'source'=>null,'current'=>$trace['current'][$field] ?? null,'status'=>'source_absent'];
            }
            $trace['components'] = $components;
            $history[] = $trace;
        }
        usort($history,static fn($a,$b)=>[(int)$b['period']['tahun'],(int)$b['period']['bulan'],$b['ordinal']] <=> [(int)$a['period']['tahun'],(int)$a['period']['bulan'],$a['ordinal']]);
        foreach ($master as &$item) {
            $field = match($item['target']) {
                'tunj_harian'=>'t_harian','tunj_konsumsi'=>'t_konsumsi','tunj_lembur'=>'ulembur','tunj_infal'=>'uinfal','tunj_overtime'=>'uovertime','tunj_jam'=>'kelebihan',
                'p_anak'=>'p_anak','p_bjbs'=>'pinjaman_bsm','p_lunak'=>'pinjaman_lunak','p_bank'=>'arisan','p_lain'=>'plain','tabungan'=>'tabungan',default=>null
            };
            $item['history_field']=$field;$item['history_rows']=0;$item['history_nonzero']=0;
            if($field)foreach($history as $transaction)if(array_key_exists($field,$transaction['source'])) {
                $item['history_rows']++;
                $amount=$transaction['source'][$field];
                if($amount!==null && bccomp((string)$amount,'0',4)!==0)$item['history_nonzero']++;
            }
        }
        unset($item);
        $references=[];
        foreach (['dbo.pgw$','dbo.sheet1$'] as $name) foreach ($this->matching($name,'nip',$nip) as $record) $references[]=$this->trace($name,$record);
        return ['nip'=>$nip,'name'=>$source['nama'] ?? $current[0]['nama'] ?? $nip,'department'=>$department,'source_employees'=>count($sourceEmployees),'current_employee'=>$current[0] ?? null,
            'identity'=>$employee ? $this->trace('dbo.karyawan',$employee) : null,'masters'=>$master,'history'=>$history,'references'=>$references,'source_only'=>!$current];
    }

    public static function statusLabel(string $status): string
    {
        return match($status) {
            'mapped'=>'Berhasil dipetakan','source_empty'=>'Kosong pada sumber','archive_only'=>'Hanya arsip','problems'=>'Bermasalah',
            'source_exception'=>'Pengecualian sumber', 'invalid_archive'=>'Payload arsip rusak atau tidak sesuai skema',
            'preserved'=>'Perubahan lokal dipertahankan','local_changed'=>'Perubahan lokal dipertahankan','local_deleted'=>'Penghapusan lokal dipertahankan',
            'missing'=>'Belum tersedia di tujuan','ambiguous'=>'Identitas ambigu','conflict'=>'Nilai berbeda','source_absent'=>'Tidak ada pada sumber',
            'no_employee_row'=>'Tidak ada baris terkait','available'=>'Tersedia pada sumber','same'=>'Cocok','different'=>'Berbeda','target_absent'=>'Tujuan tidak tersedia',
            default=>$status
        };
    }

    public static function displayValue(mixed $value): string
    {
        if ($value === null) return 'NULL';
        if ($value === '') return '""';
        if (is_bool($value)) return $value ? 'true' : 'false';
        return is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string)$value;
    }

    private function trace(string $name,array $record,bool $includeFields = true): array
    {
        $table = $this->tables[$name];$spec=$table['specification'];$target=$spec['target'] ?? null;
        $ordinal = (int)$record['source_ordinal'];
        $valid = $record['archive_valid'];
        $source = $valid ? $this->normalized($name, $record['values']) : [];
        $current=null;$status=$valid ? 'archive_only' : 'invalid_archive';$ledger=null;
        $issues = array_values($this->rowIssues[$name][$ordinal] ?? []);
        if ($valid && $target === 'penghasilan') {
            foreach ($issues as &$issue) {
                if (($issue['code'] ?? '') !== 'invalid_key') continue;
                $issue['message'] = match (true) {
                    trim((string)($source['nip'] ?? '')) === '' => 'NIP kosong pada backup sumber.',
                    !ctype_digit((string)($source['bulan'] ?? '')) || !ctype_digit((string)($source['tahun'] ?? ''))
                        || (int)$source['bulan'] < 1 || (int)$source['bulan'] > 12
                        || (int)$source['tahun'] < 1900 || (int)$source['tahun'] > 9999 => 'Periode penghasilan tidak valid pada backup sumber.',
                    default => $issue['message']
                };
            }
            unset($issue);
        }
        if ($valid && $target) {
            $ledger=$this->ledgerRow($name,$record,$source);
            $sourceIssues = array_filter($issues, static fn(array $issue): bool => self::isSourceException($issue['code'] ?? ''));
            if ($sourceIssues && count($sourceIssues) === count($issues) && !isset($ledger['target_id'])) {
                $status = 'source_exception';
            } else {
                $id = $ledger['target_id'] ?? null;
                if ($id !== null) $current = $this->targetById($target, (string)$id);
                $candidates = $this->targetCandidates($target, $spec['key'], $source);
                if (isset($source['id']) && $this->mappedColumn($spec, 'id') === 'legacy_id') {
                    array_push($candidates, ...$this->targetCandidates($target, ['legacy_id'], ['legacy_id'=>$source['id']]));
                }
                if ($current !== null) $candidates[] = $current;
                $candidates = array_column($candidates, null, 'id');
                $deleted = in_array($ledger['outcome'] ?? '', ['local_deleted','preserved_deletion'], true)
                    || ($id !== null && ($this->audit[$target][(string)$id] ?? '') === 'delete');
                if (count($candidates) > 1) {
                    $status = 'ambiguous';
                    $current = null;
                } elseif ($id !== null && $current === null) {
                    $status = $deleted && !$candidates ? 'local_deleted' : ($candidates ? 'conflict' : 'missing');
                } elseif ($current ??= (reset($candidates) ?: null)) {
                    $status = $this->sameMapped($name,$source,$current) ? 'mapped'
                        : ($this->locallyChanged($target,$current,$ledger ?? []) ? 'local_changed' : 'conflict');
                } else {
                    $status = $deleted ? 'local_deleted' : 'missing';
                }
                $blocking = array_diff(array_column($issues, 'code'), ['preserved_local_difference','preserved_deletion']);
                if ($status === 'mapped' && $blocking) $status = 'problems';
            }
        }
        $fields=[];
        foreach($includeFields && $valid ? $table['columns'] : [] as $field=>$column) {
            $mapped=$this->mappedColumn($spec,$field);$value=$record['values'][$field] ?? null;
            $actual=$mapped!==null && $current!==null && array_key_exists($mapped,$current) ? $current[$mapped] : null;
            $fieldStatus=!$target?'archive_only':($mapped===null?'source_absent':($current===null || !array_key_exists($mapped,$current)?'target_absent':($this->sameValue($source[$field] ?? null,$actual,$column)?'same':'different')));
            $fields[$field]=['source_column'=>$field,'target_column'=>$mapped,'label'=>PayrollFields::numeric()[$field] ?? MasterModules::all()[$target ?? '']['fields'][$field] ?? $column['name'],'source'=>$value,'current'=>$actual,'status'=>$fieldStatus];
        }
        return ['table'=>$table['table_name'],'target'=>$target,'ordinal'=>$ordinal,'status'=>$status,'issues'=>$issues,
            'source'=>$source,'current'=>$current,'fields'=>$fields,'archive_url'=>$this->archiveUrl($table['table_name'],$ordinal),
            'target_url'=>$includeFields && $target ? $this->targetUrl($target,$current ?? [],(string)($source['nip'] ?? $source['kd_bagian'] ?? '')) : null];
    }

    private function targets(string $target): array
    {
        if(isset($this->targets[$target]))return $this->targets[$target];
        $allowed=array_column($this->specifications, 'target');
        if(!in_array($target,$allowed,true))return [];
        return $this->targets[$target]=$this->db->query("SELECT * FROM `$target` ORDER BY id")->fetchAll();
    }

    private function targetById(string $target, string $id): ?array
    {
        $this->targetRowsById[$target] ??= array_column($this->targets($target), null, 'id');
        return $this->targetRowsById[$target][$id] ?? null;
    }

    private function targetCandidates(string $target, array $keys, array $source): array
    {
        if ($keys === []) return [];
        foreach ($keys as $field) {
            $value = $source[$field] ?? null;
            if ($value === null || $value === '' || (in_array($field, ['bulan','tahun'], true) && !ctype_digit((string)$value))) return [];
        }

        $firstKey = $keys[0];
        $rows = $this->targets($target);
        if (!in_array($firstKey, ['bulan', 'tahun'], true)) {
            if (!isset($this->targetRowsByFirstKey[$target][$firstKey])) {
                $index = [];
                foreach ($rows as $row) {
                    $index[(string)($row[$firstKey] ?? '')][] = $row;
                }
                $this->targetRowsByFirstKey[$target][$firstKey] = $index;
            }
            $rows = $this->targetRowsByFirstKey[$target][$firstKey][(string)($source[$firstKey] ?? '')] ?? [];
        }

        return array_values(array_filter($rows, static function (array $row) use ($keys, $source): bool {
            foreach ($keys as $field) {
                $sourceValue = $source[$field] ?? null;
                $targetValue = $row[$field] ?? null;
                if (in_array($field, ['bulan', 'tahun'], true) && $targetValue !== null && ctype_digit((string)$targetValue)) {
                    $sourceValue = (int)$sourceValue;
                    $targetValue = (int)$targetValue;
                }
                if ((string)$sourceValue !== (string)$targetValue) return false;
            }
            return true;
        }));
    }

    private function matching(string $name,string $field,string $value): array
    {
        return array_values(array_filter($this->tables[$name]['records'] ?? [],fn($record)=>$record['archive_valid']
            && (string)($this->normalized($name,$record['values'])[$field] ?? '')===$value));
    }

    private function normalized(string $name,array $row): array
    {
        foreach($this->tables[$name]['columns'] ?? [] as $field=>$column) {
            if(!array_key_exists($field,$row) || $row[$field]===null)continue;
            if(in_array(strtolower((string)$column['sql_type']),['char','nchar'],true))$row[$field]=rtrim((string)$row[$field],' ');
            elseif(in_array(strtolower((string)$column['sql_type']),['numeric','decimal','money','smallmoney'],true))$row[$field]=bcadd((string)$row[$field],'0',(int)($column['scale'] ?? 0));
        }
        return $row;
    }

    private function mappedColumn(?array $spec,string $field): ?string
    {
        if(!$spec || empty($spec['target']))return null;
        $columns=$spec['columns'] ?? [];
        if(array_key_exists($field,$columns))return is_string($columns[$field])?$columns[$field]:($columns[$field]['target'] ?? null);
        if(in_array($field,$columns,true))return $field;
        return null;
    }

    private function sameMapped(string $name,array $source,array $current): bool
    {
        $table=$this->tables[$name];
        foreach($table['columns'] as $field=>$column) {
            $mapped=$this->mappedColumn($table['specification'],$field);
            if($mapped===null || !array_key_exists($mapped,$current) || !$this->sameValue($source[$field] ?? null,$current[$mapped],$column))return false;
        }
        return true;
    }

    private function sameValue(mixed $source,mixed $current,array $column): bool
    {
        if($source===null || $current===null)return $source===$current;
        if(in_array(strtolower((string)$column['sql_type']),['numeric','decimal','money','smallmoney','int','smallint','bigint','tinyint','bit'],true))return bccomp((string)$source,(string)$current,(int)($column['scale'] ?? 0))===0;
        return (string)$source===(string)$current;
    }

    private function ledgerRow(string $name,array $record,array $source): ?array
    {
        $spec=$this->tables[$name]['specification'];$mapped=[];
        foreach($source as $field=>$value)if(($target=$this->mappedColumn($spec,$field))!==null)$mapped[$target]=$value;
        $parts=[];
        foreach($spec['key'] ?? [] as $field) {
            $value=$mapped[$field] ?? null;
            if($value!==null && in_array($field,['bulan','tahun'],true))$value=(string)(int)$value;
            $parts[$field]=$value;
        }
        $identity=isset($mapped['legacy_id'])?'id:'.$mapped['legacy_id']:'key:'.LegacyMigration::canonical($parts);
        $state=$this->ledger['rows'][$name.':'.hash('sha256',$identity)] ?? null;
        return is_array($state)?$state:null;
    }

    private function locallyChanged(string $target,array $current,array $ledger): bool
    {
        return in_array($ledger['outcome'] ?? '',['local_changed','preserved_local','preserved_local_change'],true) || in_array($this->audit[$target][(string)$current['id']] ?? '',['update','edit'],true);
    }

    private function archiveUrl(string $table,?int $ordinal=null): string
    {
        return url('arsip',$ordinal === null ? ['table'=>$table] : ['table'=>$table,'baris'=>$ordinal]).($ordinal === null ? '' : '#baris-'.$ordinal);
    }

    private function targetUrl(string $target,array $row,string $key): ?string
    {
        if($target==='penghasilan')return !empty($row['id'])?url('transaksi/form',['id'=>$row['id']]):url('transaksi');
        if($target==='tunj_konsumsi')return url('master/tunj_konsumsi').($key !== '' ? '#tarif-per-bagian' : '');
        if(!isset(MasterModules::all()[$target]))return null;
        return url('master/'.$target,!empty($row['id'])?['edit'=>$row['id']]:['q'=>$key]);
    }

    private function runtimeNote(?string $target): string
    {
        return match($target) {
            'tunj_harian'=>'Tarif harian untuk perhitungan aplikasi berasal dari karyawan.t_harian; tabel ini tetap dipertahankan sesuai sumber.',
            'tunj_konsumsi'=>'Tarif per bagian dipakai selama pengaturan konsumsi terpusat belum diaktifkan.',
            'tunj_lembur'=>'Tarif lembur untuk perhitungan aplikasi berasal dari karyawan.t_lembur; tabel ini tetap dipertahankan sesuai sumber.',
            'tabungan'=>'Master Tabungan mengisi transaksi baru. Transaksi tersimpan memakai nominal yang tercatat pada transaksi.',
            'p_bank'=>'Pinjaman bank tersedia pada data historis yang mencatat nominalnya.',
            'p_lain'=>'Potongan lain-lain diisi langsung pada transaksi. Data master lama tetap tersedia untuk penelusuran.',
            'penghasilan'=>'Seluruh komponen transaksi dipertahankan sebagai nilai historis, tanpa dihitung ulang.',
            default=>''
        };
    }
}
